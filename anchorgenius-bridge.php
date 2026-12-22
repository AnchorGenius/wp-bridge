<?php

/**
 * Plugin Name: AnchorGenius Bridge
 * Plugin URI: https://anchorgenius.com/docs/integrations
 * Description: Least-privilege SEO bridge for AnchorGenius with SEO Proposals Inbox, one-click Connect, in-editor Search Console insights, Abilities API, and signed webhooks.
 * Version: 2.1.1
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: AnchorGenius / SPRQVNTRS
 * Author URI: https://anchorgenius.com
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: anchorgenius-bridge
 */
if (! defined('ABSPATH')) {
    exit;
}

if (! defined('ANCHORGENIUS_BRIDGE_VERSION')) {
    define('ANCHORGENIUS_BRIDGE_VERSION', '2.1.1');
}
if (! defined('ANCHORGENIUS_BRIDGE_FILE')) {
    define('ANCHORGENIUS_BRIDGE_FILE', __FILE__);
}
if (! defined('ANCHORGENIUS_BRIDGE_PATH')) {
    define('ANCHORGENIUS_BRIDGE_PATH', plugin_dir_path(__FILE__));
}

require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-auth.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-block-patcher.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-seo-meta.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-webhook.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-connect.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-insights.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-proposals-admin.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-rest-controller.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-abilities.php';

/**
 * Wires REST endpoints, Abilities API registrations, draft-publish guards, publish webhooks,
 * one-click Connect, in-editor Search Console insights, SEO Proposals Inbox, and admin settings.
 */
function anchorgenius_bridge_bootstrap(): void
{
    add_action('rest_api_init', [AnchorGenius_Bridge_Rest_Controller::class, 'register_routes']);
    AnchorGenius_Bridge_Block_Patcher::register_hooks();
    AnchorGenius_Bridge_Abilities::register();
    AnchorGenius_Bridge_Webhook::register();

    if (is_admin()) {
        if (function_exists('plugin_basename')) {
            add_filter('plugin_action_links_'.plugin_basename(ANCHORGENIUS_BRIDGE_FILE), 'anchorgenius_bridge_add_plugin_action_links');
        }
        add_action('add_meta_boxes', 'anchorgenius_bridge_register_review_meta_box');
        add_action('admin_footer', 'anchorgenius_bridge_render_apply_forms');
        add_action('admin_post_anchorgenius_apply_draft', 'anchorgenius_bridge_handle_apply_draft');
        add_action('admin_post_anchorgenius_apply_meta', 'anchorgenius_bridge_handle_apply_meta');
        add_action('admin_notices', 'anchorgenius_bridge_render_admin_notices');
        AnchorGenius_Bridge_Connect::register();
        AnchorGenius_Bridge_Insights::register();
        AnchorGenius_Bridge_Proposals_Admin::register();
    }
}
add_action('plugins_loaded', 'anchorgenius_bridge_bootstrap');

/**
 * Adds a direct Settings link on the WordPress Plugins screen.
 *
 * @param  array<int|string, string>  $links
 * @return array<int|string, string>
 */
function anchorgenius_bridge_add_plugin_action_links(array $links): array
{
    $settings_url = admin_url('admin.php?page='.AnchorGenius_Bridge_Proposals_Admin::SETTINGS_SUBMENU_SLUG);
    $settings_link = '<a href="'.esc_url($settings_url).'">'.esc_html__('Settings', 'anchorgenius-bridge').'</a>';
    array_unshift($links, $settings_link);

    return $links;
}

/**
 * Registers the wp-admin review meta box on linked SEO draft copies and posts with staged SEO metadata.
 */
function anchorgenius_bridge_register_review_meta_box(): void
{
    $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();

    foreach ($allowed_types as $post_type) {
        add_meta_box(
            'anchorgenius-bridge-review',
            'AnchorGenius SEO Proposal',
            'anchorgenius_bridge_render_review_meta_box',
            $post_type,
            'side',
            'high'
        );
    }
}

/**
 * Queues or retrieves standalone wp-admin apply forms to render in admin_footer
 * outside the outer post editor <form> (prevents invalid nested <form> HTML).
 *
 * @param  array<string, mixed>|null  $entry
 * @return list<array<string, mixed>>
 */
function anchorgenius_bridge_apply_form_queue(?array $entry = null, bool $reset = false): array
{
    static $queue = [];

    if ($reset) {
        $queue = [];
    }

    if ($entry !== null) {
        $queue[] = $entry;
    }

    return $queue;
}

/**
 * Renders standalone hidden apply forms in admin_footer, outside the post editor <form>.
 */
function anchorgenius_bridge_render_apply_forms(): void
{
    $forms = anchorgenius_bridge_apply_form_queue();

    if ($forms === []) {
        return;
    }

    foreach ($forms as $form) {
        $form_id = (string) ($form['id'] ?? '');
        $action = (string) ($form['action'] ?? '');
        $field_name = (string) ($form['field_name'] ?? '');
        $field_value = (string) ($form['field_value'] ?? '');
        $nonce_action = (string) ($form['nonce_action'] ?? '');
        $nonce_name = (string) ($form['nonce_name'] ?? '');

        if ($form_id === '' || $action === '' || $field_name === '') {
            continue;
        }

        echo '<form id="'.esc_attr($form_id).'" method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:none;">';
        echo '<input type="hidden" name="action" value="'.esc_attr($action).'" />';
        echo '<input type="hidden" name="'.esc_attr($field_name).'" value="'.esc_attr($field_value).'" />';
        wp_nonce_field($nonce_action, $nonce_name);
        echo '</form>';
    }

    anchorgenius_bridge_apply_form_queue(null, true);
}

/**
 * Renders the wp-admin review panel allowing editors to apply a linked draft or staged SEO meta back
 * to the original published post with nonce and capability enforcement.
 *
 * Never renders a <form> inside the meta box (HTML forbids nested forms inside #post).
 */
function anchorgenius_bridge_render_review_meta_box(WP_Post $post): void
{
    $source_id = (int) get_post_meta($post->ID, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, true);

    if ($source_id > 0 && in_array((string) $post->post_status, ['draft', 'pending'], true)) {
        $diff = get_post_meta($post->ID, AnchorGenius_Bridge_Block_Patcher::META_DIFF, true);
        $source_url = get_edit_post_link($source_id);

        echo '<p><strong>'.esc_html__('Linked SEO Draft Copy', 'anchorgenius-bridge').'</strong></p>';
        echo '<p>'.esc_html__('Direct publishing is blocked on this copy so it cannot create a duplicate URL. Review the change and apply it back to the original post.', 'anchorgenius-bridge').'</p>';

        if (is_array($diff)) {
            $op = isset($diff['operation']) && is_string($diff['operation']) ? $diff['operation'] : 'insert';
            echo '<p><strong>'.esc_html__('Operation:', 'anchorgenius-bridge').'</strong> <code>'.esc_html($op).'</code></p>';
            if (! empty($diff['before_excerpt'])) {
                echo '<p><strong>'.esc_html__('Before:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html((string) $diff['before_excerpt']).'</code></p>';
            }
            if (! empty($diff['after_excerpt'])) {
                echo '<p><strong>'.esc_html__('After:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html((string) $diff['after_excerpt']).'</code></p>';
            }
        }

        if (is_string($source_url) && $source_url !== '') {
            echo '<p><a href="'.esc_url($source_url).'">'.esc_html__('Open Original Post', 'anchorgenius-bridge').'</a></p>';
        }

        if (current_user_can('edit_post', $source_id) && current_user_can('edit_post', $post->ID)) {
            $form_id = 'agb-apply-draft-form-'.(int) $post->ID;
            anchorgenius_bridge_apply_form_queue([
                'id' => $form_id,
                'action' => 'anchorgenius_apply_draft',
                'field_name' => 'draft_post_id',
                'field_value' => (string) $post->ID,
                'nonce_action' => 'anchorgenius_apply_draft_'.$post->ID,
                'nonce_name' => 'anchorgenius_apply_nonce',
            ]);
            echo '<p><button type="submit" form="'.esc_attr($form_id).'" class="button button-primary">'.esc_html__('Apply to Original Post', 'anchorgenius-bridge').'</button></p>';
        }

        return;
    }

    $staged_meta = get_post_meta($post->ID, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true);

    if (is_array($staged_meta) && (! empty($staged_meta['meta_title']) || ! empty($staged_meta['meta_description']))) {
        $active_plugin = AnchorGenius_Bridge_Seo_Meta::detect_active_plugin();
        $current_raw = AnchorGenius_Bridge_Seo_Meta::read_raw_post_meta((int) $post->ID, $active_plugin);
        $has_conflict = AnchorGenius_Bridge_Seo_Meta::has_staged_meta_conflict((int) $post->ID, $staged_meta, $active_plugin);

        echo '<p><strong>'.esc_html__('Staged SEO Metadata', 'anchorgenius-bridge').'</strong></p>';

        if ($has_conflict) {
            echo '<p><span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fde8e8;color:#9b1c1c;font-weight:600;font-size:12px;">'.esc_html__('Conflict: Original Edited', 'anchorgenius-bridge').'</span></p>';
            echo '<p>'.esc_html__('Live SEO metadata was edited after this proposal was staged. Dismiss or re-propose so newer edits are not overwritten.', 'anchorgenius-bridge').'</p>';
        } elseif ($active_plugin === 'none') {
            echo '<p><span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fef3c7;color:#92400e;font-weight:600;font-size:12px;">'.esc_html__('SEO Plugin Required', 'anchorgenius-bridge').'</span></p>';
        }

        if (! empty($staged_meta['meta_title'])) {
            $cur_title = $current_raw['title'];
            echo '<p><strong>'.esc_html__('Current Title:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html($cur_title !== '' ? $cur_title : '(not set)').'</code><br />';
            echo '<strong>'.esc_html__('Proposed Title:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html((string) $staged_meta['meta_title']).'</code></p>';
        }

        if (! empty($staged_meta['meta_description'])) {
            $cur_desc = $current_raw['meta_description'];
            echo '<p><strong>'.esc_html__('Current Description:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html($cur_desc !== '' ? $cur_desc : '(not set)').'</code><br />';
            echo '<strong>'.esc_html__('Proposed Description:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html((string) $staged_meta['meta_description']).'</code></p>';
        }

        if (! $has_conflict && $active_plugin !== 'none' && current_user_can('edit_post', $post->ID)) {
            $form_id = 'agb-apply-meta-form-'.(int) $post->ID;
            anchorgenius_bridge_apply_form_queue([
                'id' => $form_id,
                'action' => 'anchorgenius_apply_meta',
                'field_name' => 'post_id',
                'field_value' => (string) $post->ID,
                'nonce_action' => 'anchorgenius_apply_meta_'.$post->ID,
                'nonce_name' => 'anchorgenius_apply_meta_nonce',
            ]);
            echo '<p><button type="submit" form="'.esc_attr($form_id).'" class="button button-primary">'.esc_html__('Apply Staged SEO Meta', 'anchorgenius-bridge').'</button></p>';
        }

        return;
    }

    echo '<p>'.esc_html__('No pending AnchorGenius proposals on this post.', 'anchorgenius-bridge').'</p>';
}

/**
 * Handles the wp-admin POST action to apply a linked SEO draft copy back to its original post.
 */
function anchorgenius_bridge_handle_apply_draft(): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ID is needed to verify the per-post nonce on the next line.
    $draft_id = isset($_POST['draft_post_id']) ? absint(wp_unslash($_POST['draft_post_id'])) : 0;

    if ($draft_id <= 0) {
        wp_die(esc_html__('Invalid draft post ID.', 'anchorgenius-bridge'), 400);
    }

    check_admin_referer('anchorgenius_apply_draft_'.$draft_id, 'anchorgenius_apply_nonce');

    $redirect_to = isset($_POST['redirect_to']) && is_string($_POST['redirect_to'])
        ? sanitize_key(wp_unslash($_POST['redirect_to']))
        : '';
    $result = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source($draft_id);

    if (! empty($result['ok'])) {
        $target_url = $redirect_to === 'inbox'
            ? add_query_arg(
                ['page' => AnchorGenius_Bridge_Proposals_Admin::MENU_SLUG, 'anchorgenius_applied' => 'draft'],
                admin_url('admin.php')
            )
            : add_query_arg(
                ['post' => (int) $result['post_id'], 'action' => 'edit', 'anchorgenius_applied' => 'draft'],
                admin_url('post.php')
            );
        wp_safe_redirect($target_url);
        exit;
    }

    $error_code = sanitize_key((string) ($result['code'] ?? 'apply_failed'));
    $error_url = $redirect_to === 'inbox'
        ? add_query_arg(
            ['page' => AnchorGenius_Bridge_Proposals_Admin::MENU_SLUG, 'anchorgenius_error' => $error_code],
            admin_url('admin.php')
        )
        : add_query_arg(
            ['post' => $draft_id, 'action' => 'edit', 'anchorgenius_error' => $error_code],
            admin_url('post.php')
        );
    wp_safe_redirect($error_url);
    exit;
}

/**
 * Handles the wp-admin POST action to apply staged SEO metadata onto a post.
 */
function anchorgenius_bridge_handle_apply_meta(): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ID is needed to verify the per-post nonce on the next line.
    $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;

    if ($post_id <= 0) {
        wp_die(esc_html__('Invalid post ID.', 'anchorgenius-bridge'), 400);
    }

    check_admin_referer('anchorgenius_apply_meta_'.$post_id, 'anchorgenius_apply_meta_nonce');

    $redirect_to = isset($_POST['redirect_to']) && is_string($_POST['redirect_to'])
        ? sanitize_key(wp_unslash($_POST['redirect_to']))
        : '';
    $result = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta($post_id);

    if ($redirect_to === 'inbox') {
        $arg = ! empty($result['ok'])
            ? ['page' => AnchorGenius_Bridge_Proposals_Admin::MENU_SLUG, 'anchorgenius_applied' => 'meta']
            : ['page' => AnchorGenius_Bridge_Proposals_Admin::MENU_SLUG, 'anchorgenius_error' => sanitize_key((string) ($result['code'] ?? 'meta_apply_failed'))];
        wp_safe_redirect(add_query_arg($arg, admin_url('admin.php')));
        exit;
    }

    $arg = ! empty($result['ok'])
        ? ['post' => $post_id, 'action' => 'edit', 'anchorgenius_applied' => 'meta']
        : ['post' => $post_id, 'action' => 'edit', 'anchorgenius_error' => sanitize_key((string) ($result['code'] ?? 'meta_apply_failed'))];

    wp_safe_redirect(add_query_arg($arg, admin_url('post.php')));
    exit;
}

/**
 * Displays status notices after applying or dismissing proposals and completing Connect handshakes.
 */
function anchorgenius_bridge_render_admin_notices(): void
{
    if (! current_user_can('edit_posts')) {
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag after admin-post handler.
    if (isset($_GET['anchorgenius_applied']) && is_string($_GET['anchorgenius_applied'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag after admin-post handler.
        $which = sanitize_key(wp_unslash($_GET['anchorgenius_applied']));
        $webhook_configured = trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '')) !== ''
            && trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '')) !== '';
        $msg = $which === 'meta'
            ? ($webhook_configured
                ? __('AnchorGenius staged SEO metadata was applied and the publish webhook was sent.', 'anchorgenius-bridge')
                : __('AnchorGenius staged SEO metadata was applied.', 'anchorgenius-bridge'))
            : __('AnchorGenius draft was applied to the original post (a WordPress revision was saved) and the draft copy was deleted.', 'anchorgenius-bridge');
        echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($msg).'</p></div>';
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag after dismiss handler.
    if (isset($_GET['anchorgenius_dismissed']) && is_string($_GET['anchorgenius_dismissed'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag after dismiss handler.
        $which = sanitize_key(wp_unslash($_GET['anchorgenius_dismissed']));
        $msg = $which === 'meta'
            ? __('AnchorGenius staged SEO metadata was dismissed.', 'anchorgenius-bridge')
            : __('AnchorGenius linked draft copy was dismissed and deleted.', 'anchorgenius-bridge');
        echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($msg).'</p></div>';
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag after admin-post handler.
    if (isset($_GET['anchorgenius_error']) && is_string($_GET['anchorgenius_error'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag after admin-post handler.
        $code = sanitize_key(wp_unslash($_GET['anchorgenius_error']));
        $msg = match ($code) {
            'source_modified_conflict' => __('Conflict: the original post was edited after this proposal was created. No changes were overwritten.', 'anchorgenius-bridge'),
            'post_locked' => __('Another editor currently has this post open. Try applying again once they finish.', 'anchorgenius-bridge'),
            'seo_plugin_unsupported' => __('No supported SEO plugin detected. Install and activate Yoast SEO, Rank Math, SEOPress, or The SEO Framework to manage SEO metadata.', 'anchorgenius-bridge'),
            'unsupported_builder' => __('This post is built with an unsupported page builder. Automatic content patching is disabled to protect builder layout data.', 'anchorgenius-bridge'),
            default => sprintf(
                /* translators: %s: machine-readable error code. */
                __('Could not complete AnchorGenius proposal action (%s).', 'anchorgenius-bridge'),
                $code
            ),
        };
        echo '<div class="notice notice-error is-dismissible"><p>'.esc_html($msg).'</p></div>';
    }

    if (! current_user_can('manage_options')) {
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect status flag after Connect handshake.
    if (isset($_GET['anchorgenius_connect_status']) && is_string($_GET['anchorgenius_connect_status'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect status flag after Connect handshake.
        $status = sanitize_key(wp_unslash($_GET['anchorgenius_connect_status']));
        if ($status === 'connected') {
            echo '<div class="notice notice-success is-dismissible"><p>'.esc_html__('Connected to AnchorGenius. Scoped bearer authentication, signed publish webhooks, and in-editor Search Console insights are now active.', 'anchorgenius-bridge').'</p></div>';
        }
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect error flag after Connect handshake.
    if (isset($_GET['anchorgenius_connect_error']) && is_string($_GET['anchorgenius_connect_error'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect error flag after Connect handshake.
        $connect_error = sanitize_key(wp_unslash($_GET['anchorgenius_connect_error']));
        echo '<div class="notice notice-error is-dismissible"><p>'.esc_html(AnchorGenius_Bridge_Connect::describe_error($connect_error)).'</p></div>';
    }
}

/**
 * Processes settings POST submissions directly in memory so plaintext tokens and secrets
 * are rendered once in the immediate admin response and never persisted in transients.
 *
 * @return array{new_token: string, new_webhook_secret: string, notice: string, error: string, open_manual: bool}
 */
function anchorgenius_bridge_process_settings_post(): array
{
    $flash = [
        'new_token' => '',
        'new_webhook_secret' => '',
        'notice' => '',
        'error' => '',
        'open_manual' => false,
    ];

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is checked via check_admin_referer immediately below.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ! isset($_POST['anchorgenius_action'])) {
        return $flash;
    }

    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to manage AnchorGenius Bridge.', 'anchorgenius-bridge'), 403);
    }

    check_admin_referer('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');

    $action = sanitize_key(wp_unslash((string) $_POST['anchorgenius_action']));

    if ($action === 'generate_token') {
        $generated = AnchorGenius_Bridge_Auth::generate_token(get_current_user_id());
        $flash['new_token'] = $generated['token'];
        $flash['open_manual'] = true;

        return $flash;
    }

    if ($action === 'revoke_token') {
        AnchorGenius_Bridge_Auth::revoke_token();
        $flash['notice'] = 'Bearer token revoked.';
        $flash['open_manual'] = true;

        return $flash;
    }

    if ($action === 'generate_webhook_secret') {
        $flash['new_webhook_secret'] = AnchorGenius_Bridge_Webhook::generate_secret();
        $flash['open_manual'] = true;

        return $flash;
    }

    if ($action === 'disconnect') {
        AnchorGenius_Bridge_Connect::disconnect();
        $flash['notice'] = 'Disconnected from AnchorGenius. Bearer token revoked and connection settings cleared.';

        return $flash;
    }

    if ($action === 'test_connection') {
        $test = AnchorGenius_Bridge_Connect::test_connection();
        if (! empty($test['ok'])) {
            $flash['notice'] = (string) $test['message'];
        } else {
            $flash['error'] = (string) $test['message'];
        }

        return $flash;
    }

    $flash['open_manual'] = true;

    $raw_types = isset($_POST['post_types']) && is_array($_POST['post_types']) ? wp_unslash($_POST['post_types']) : [];
    $clean_list = [];

    foreach ($raw_types as $post_type) {
        if (is_string($post_type)) {
            $slug = sanitize_key($post_type);
            if ($slug !== '' && $slug !== 'attachment') {
                $clean_list[] = $slug;
            }
        }
    }

    update_option(
        AnchorGenius_Bridge_Auth::OPTION_POST_TYPES,
        $clean_list !== [] ? array_values(array_unique($clean_list)) : ['post', 'page'],
        false
    );

    if (isset($_POST['service_user_id'])) {
        $requested_user_id = absint(wp_unslash($_POST['service_user_id']));
        if ($requested_user_id > 0 && (! function_exists('user_can') || user_can($requested_user_id, 'edit_posts'))) {
            update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, $requested_user_id, false);
        }
    }

    if (isset($_POST['integration_id'])) {
        $raw_integration_id = trim((string) wp_unslash($_POST['integration_id']));

        if ($raw_integration_id === '') {
            update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '', false);
        } elseif (ctype_digit($raw_integration_id) && (int) $raw_integration_id > 0) {
            update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, (string) (int) $raw_integration_id, false);
        } else {
            $flash['error'] = 'Integration ID must be a positive integer.';

            return $flash;
        }
    }

    $raw_url = isset($_POST['webhook_url']) ? trim((string) wp_unslash($_POST['webhook_url'])) : '';

    if ($raw_url === '') {
        update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '', false);
    } elseif (AnchorGenius_Bridge_Webhook::is_valid_webhook_url($raw_url)) {
        update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, esc_url_raw($raw_url), false);
    } else {
        $flash['error'] = 'Webhook URL must use https.';

        return $flash;
    }

    if (isset($_POST['webhook_secret'])) {
        // Do NOT pass secrets through sanitize_text_field(), which strips %xx and <...> sequences.
        $raw_secret = trim((string) wp_unslash($_POST['webhook_secret']));
        if ($raw_secret !== '') {
            if (! AnchorGenius_Bridge_Webhook::is_valid_secret($raw_secret)) {
                $flash['error'] = 'Webhook secret must be 16 to 256 printable ASCII characters with no whitespace.';

                return $flash;
            }

            update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, $raw_secret, false);
        }
    }

    if (isset($_POST['insights_enabled_present'])) {
        $raw_insights = isset($_POST['insights_enabled'])
            ? sanitize_key(wp_unslash((string) $_POST['insights_enabled']))
            : '0';
        $insights_flag = $raw_insights === '1' ? '1' : '0';
        update_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, $insights_flag, false);
    }

    $flash['notice'] = 'Settings saved.';

    return $flash;
}

/**
 * Renders the AnchorGenius Bridge settings page in wp-admin.
 */
function anchorgenius_bridge_render_settings_page(): void
{
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to view this page.', 'anchorgenius-bridge'), 403);
    }

    $flash = anchorgenius_bridge_process_settings_post();
    $form_action = admin_url('admin.php?page='.AnchorGenius_Bridge_Proposals_Admin::SETTINGS_SUBMENU_SLUG);

    $token_hint = (string) get_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_HINT, '');
    $has_token = AnchorGenius_Bridge_Auth::has_token();
    $service_user_id = (int) get_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 0);
    $integration_id = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '');
    $webhook_url = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '');
    $webhook_set = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '') !== '';
    $dashboard_url = (string) get_option(AnchorGenius_Bridge_Connect::OPTION_DASHBOARD_URL, '');
    $connected_domain = (string) get_option(AnchorGenius_Bridge_Connect::OPTION_CONNECTED_DOMAIN, '');
    $insights_enabled = (string) get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, '0') === '1';
    $is_connected = AnchorGenius_Bridge_Connect::is_connected();
    $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();
    $public_types = get_post_types(['public' => true], 'objects');
    $seo_plugin = AnchorGenius_Bridge_Seo_Meta::detect_active_plugin();
    $abilities_on = function_exists('wp_register_ability');
    $open_manual = ! empty($flash['open_manual']);

    echo '<div class="wrap">';
    echo '<h1>'.esc_html__('AnchorGenius Bridge', 'anchorgenius-bridge').'</h1>';
    echo '<p>'.esc_html__('Connect AnchorGenius to inspect published content, stage safe internal link and SEO metadata drafts, and view Search Console insights in the editor without granting administrator access.', 'anchorgenius-bridge').'</p>';

    if ($flash['error'] !== '') {
        echo '<div class="notice notice-error"><p>'.esc_html($flash['error']).'</p></div>';
    }

    if ($flash['notice'] !== '') {
        echo '<div class="notice notice-success"><p>'.esc_html($flash['notice']).'</p></div>';
    }

    if ($flash['new_token'] !== '') {
        echo '<div class="notice notice-success"><p><strong>'.esc_html__('Copy your new bearer token now. It is never stored in plaintext and will not be shown again:', 'anchorgenius-bridge').'</strong><br />';
        echo '<code>'.esc_html($flash['new_token']).'</code></p></div>';
    }

    if ($flash['new_webhook_secret'] !== '') {
        echo '<div class="notice notice-success"><p><strong>'.esc_html__('Copy your new webhook HMAC secret now. It will not be shown again:', 'anchorgenius-bridge').'</strong><br />';
        echo '<code>'.esc_html($flash['new_webhook_secret']).'</code></p></div>';
    }

    $card_border = $is_connected ? '#00a32a' : '#2271b1';
    echo '<div style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid '.esc_attr($card_border).';padding:16px 20px;max-width:780px;margin:16px 0;">';

    if ($is_connected) {
        echo '<h2 style="margin-top:0;">'.esc_html__('Connected to AnchorGenius', 'anchorgenius-bridge').'</h2>';
        echo '<p>';
        if ($connected_domain !== '') {
            echo esc_html(sprintf(
                /* translators: 1: connected domain, 2: numeric integration ID. */
                __('Connected site: %1$s (Integration #%2$s).', 'anchorgenius-bridge'),
                $connected_domain,
                $integration_id !== '' ? $integration_id : AnchorGenius_Bridge_Webhook::resolve_integration_id($webhook_url)
            ));
        } else {
            echo esc_html(sprintf(
                /* translators: %s: numeric integration ID. */
                __('Active AnchorGenius connection (Integration #%s).', 'anchorgenius-bridge'),
                $integration_id !== '' ? $integration_id : AnchorGenius_Bridge_Webhook::resolve_integration_id($webhook_url)
            ));
        }
        echo '</p>';
        echo '<p>';
        echo '<a href="'.esc_url(admin_url('admin.php?page='.AnchorGenius_Bridge_Proposals_Admin::MENU_SLUG)).'" class="button button-primary" style="margin-right:8px;">'.esc_html__('Open SEO Proposals Inbox', 'anchorgenius-bridge').'</a>';
        if ($dashboard_url !== '') {
            echo '<a href="'.esc_url($dashboard_url).'" target="_blank" rel="noopener noreferrer" class="button button-secondary" style="margin-right:8px;">'.esc_html__('Open AnchorGenius Dashboard', 'anchorgenius-bridge').'</a>';
        }
        echo '</p>';

        echo '<div style="margin-top:12px;">';
        echo '<form method="post" action="'.esc_url($form_action).'" style="display:inline-block;margin-right:8px;">';
        echo '<input type="hidden" name="anchorgenius_action" value="test_connection" />';
        wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
        submit_button(__('Test Connection', 'anchorgenius-bridge'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin-right:8px;">';
        echo '<input type="hidden" name="action" value="anchorgenius_start_connect" />';
        wp_nonce_field('anchorgenius_bridge_connect', 'anchorgenius_connect_nonce');
        submit_button(__('Reconnect', 'anchorgenius-bridge'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<form method="post" action="'.esc_url($form_action).'" style="display:inline-block;">';
        echo '<input type="hidden" name="anchorgenius_action" value="disconnect" />';
        wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
        submit_button(__('Disconnect', 'anchorgenius-bridge'), 'delete', 'submit', false);
        echo '</form>';
        echo '</div>';
    } else {
        echo '<h2 style="margin-top:0;">'.esc_html__('Quick Connect', 'anchorgenius-bridge').'</h2>';
        echo '<p>'.esc_html__('Connect this WordPress site to AnchorGenius in one click. Credentials are exchanged over HTTPS without placing secrets in browser URLs.', 'anchorgenius-bridge').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-bottom:8px;">';
        echo '<input type="hidden" name="action" value="anchorgenius_start_connect" />';
        wp_nonce_field('anchorgenius_bridge_connect', 'anchorgenius_connect_nonce');
        submit_button(__('Connect to AnchorGenius', 'anchorgenius-bridge'), 'primary', 'submit', false);
        echo '</form>';
        echo '<p class="description">'.esc_html__('Need a free account? Create one during connection.', 'anchorgenius-bridge').'</p>';
    }

    echo '</div>';

    echo '<details'.($open_manual ? ' open="open"' : '').' style="margin:20px 0;">';
    echo '<summary style="cursor:pointer;font-size:14px;font-weight:600;padding:8px 0;">'.esc_html__('Manual configuration (advanced)', 'anchorgenius-bridge').'</summary>';
    echo '<div style="padding-top:12px;">';

    echo '<h2>'.esc_html__('Bearer Token', 'anchorgenius-bridge').'</h2>';
    echo '<p>';
    if ($has_token) {
        echo esc_html(sprintf(
            /* translators: %s: masked bearer token prefix. */
            __('Active token configured (%s). Stored hashed with constant-time verification over HTTPS.', 'anchorgenius-bridge'),
            $token_hint
        ));
    } else {
        echo esc_html__('No bearer token is configured. REST endpoints stay locked until you connect or generate one.', 'anchorgenius-bridge');
    }
    echo '</p>';

    echo '<form method="post" action="'.esc_url($form_action).'" style="display:inline-block;margin-right:8px;">';
    echo '<input type="hidden" name="anchorgenius_action" value="generate_token" />';
    wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
    submit_button($has_token ? __('Rotate Bearer Token', 'anchorgenius-bridge') : __('Generate Bearer Token', 'anchorgenius-bridge'), 'primary', 'submit', false);
    echo '</form>';

    if ($has_token) {
        echo '<form method="post" action="'.esc_url($form_action).'" style="display:inline-block;">';
        echo '<input type="hidden" name="anchorgenius_action" value="revoke_token" />';
        wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
        submit_button(__('Revoke Token', 'anchorgenius-bridge'), 'secondary', 'submit', false);
        echo '</form>';
    }

    echo '<hr />';
    echo '<h2>'.esc_html__('Draft Scope, Editor Insights, and Publish Webhook', 'anchorgenius-bridge').'</h2>';
    echo '<form method="post" action="'.esc_url($form_action).'">';
    echo '<input type="hidden" name="anchorgenius_action" value="save" />';
    echo '<input type="hidden" name="insights_enabled_present" value="1" />';
    wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');

    echo '<table class="form-table"><tbody>';
    echo '<tr><th scope="row">'.esc_html__('Allowed Post Types', 'anchorgenius-bridge').'</th><td>';
    foreach ($public_types as $slug => $type_obj) {
        if ($slug === 'attachment') {
            continue;
        }
        $label = isset($type_obj->labels->singular_name) ? (string) $type_obj->labels->singular_name : (string) $slug;
        echo '<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="post_types[]" value="'.esc_attr((string) $slug).'"';
        if (in_array($slug, $allowed_types, true)) {
            echo ' checked="checked"';
        }
        echo ' /> '.esc_html($label).' (<code>'.esc_html((string) $slug).'</code>)</label>';
    }
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="anchorgenius_insights_enabled">'.esc_html__('In-Editor Search Insights', 'anchorgenius-bridge').'</label></th><td>';
    echo '<label><input type="checkbox" id="anchorgenius_insights_enabled" name="insights_enabled" value="1"'.($insights_enabled ? ' checked="checked"' : '').' /> '.esc_html__('Show on-demand Search Console and internal link insights in Gutenberg and Classic Editor.', 'anchorgenius-bridge').'</label>';
    echo '<p class="description">'.esc_html__('Zero external requests are made unless enabled and configured with an Integration ID and HMAC secret.', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_service_user_id">'.esc_html__('Draft Service User ID', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="number" min="1" id="agb_service_user_id" name="service_user_id" class="small-text" value="'.esc_attr($service_user_id > 0 ? (string) $service_user_id : '').'" />';
    echo '<p class="description">'.esc_html__('WordPress user whose edit_post capability authorizes bearer draft creation (defaults to the admin who generated the token).', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_integration_id">'.esc_html__('AnchorGenius Integration ID', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="number" min="1" id="agb_integration_id" name="integration_id" class="small-text" value="'.esc_attr($integration_id).'" />';
    echo '<p class="description">'.esc_html__('Numeric integration ID from AnchorGenius. Enables v2 webhook signatures and in-editor insights bound to this integration.', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_webhook_url">'.esc_html__('Webhook URL (HTTPS)', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="url" id="agb_webhook_url" name="webhook_url" class="regular-text" value="'.esc_attr($webhook_url).'" placeholder="https://anchorgenius.com/api/v1/webhooks/wordpress/1" />';
    echo '<p class="description">'.esc_html__('Receives a signed non-blocking HTTPS POST via wp_safe_remote_post when a draft is applied or a post is published.', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_webhook_secret">'.esc_html__('Webhook HMAC Secret', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="password" id="agb_webhook_secret" name="webhook_secret" class="regular-text" value="" placeholder="'.esc_attr($webhook_set ? 'Configured (leave blank to keep)' : 'Enter 16+ ASCII chars or generate below').'" autocomplete="new-password" />';
    echo '</td></tr>';
    echo '</tbody></table>';

    submit_button(__('Save Settings', 'anchorgenius-bridge'));
    echo '</form>';

    echo '<form method="post" action="'.esc_url($form_action).'" style="margin-top:8px;">';
    echo '<input type="hidden" name="anchorgenius_action" value="generate_webhook_secret" />';
    wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
    submit_button(__('Generate Random Webhook Secret', 'anchorgenius-bridge'), 'secondary', 'submit', false);
    echo '</form>';

    echo '</div></details>';

    echo '<hr />';
    echo '<h2>'.esc_html__('Status', 'anchorgenius-bridge').'</h2>';
    echo '<ul>';
    echo '<li>'.esc_html('Protocol version: 2.0 (plugin '.ANCHORGENIUS_BRIDGE_VERSION.')').'</li>';
    echo '<li>'.esc_html('REST base: '.rest_url(AnchorGenius_Bridge_Rest_Controller::NAMESPACE)).'</li>';
    echo '<li>'.esc_html('Bound service user ID: '.($service_user_id > 0 ? (string) $service_user_id : 'not configured')).'</li>';
    echo '<li>'.esc_html('Detected SEO plugin: '.$seo_plugin).'</li>';
    echo '<li>'.esc_html('In-editor Search Insights: '.(AnchorGenius_Bridge_Insights::is_enabled() ? 'enabled' : 'disabled or not configured')).'</li>';
    echo '<li>'.esc_html('WordPress Abilities API: '.($abilities_on ? 'available (WP 6.9+ MCP-ready)' : 'not detected (requires WP 6.9+ or Abilities plugin)')).'</li>';
    echo '</ul>';
    echo '</div>';
}
