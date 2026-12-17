<?php

/**
 * Plugin Name: AnchorGenius Bridge
 * Plugin URI: https://anchorgenius.com
 * Description: Least-privilege content inspection and draft bridge for AnchorGenius internal link and SEO metadata proposals, with REST API v2, WordPress Abilities API, wp-admin Apply workflow, and signed v2 publish webhooks.
 * Version: 2.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: AnchorGenius / SPRQVNTRS
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: anchorgenius-bridge
 */
if (! defined('ABSPATH')) {
    exit;
}

if (! defined('ANCHORGENIUS_BRIDGE_VERSION')) {
    define('ANCHORGENIUS_BRIDGE_VERSION', '2.0.0');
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
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-rest-controller.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-abilities.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-webhook.php';

/**
 * Wires REST endpoints, Abilities API registrations, draft-publish guards, publish webhooks,
 * wp-admin review meta boxes, and admin settings.
 */
function anchorgenius_bridge_bootstrap(): void
{
    add_action('rest_api_init', [AnchorGenius_Bridge_Rest_Controller::class, 'register_routes']);
    AnchorGenius_Bridge_Block_Patcher::register_hooks();
    AnchorGenius_Bridge_Abilities::register();
    AnchorGenius_Bridge_Webhook::register();

    if (is_admin()) {
        add_action('admin_menu', 'anchorgenius_bridge_register_settings_page');
        add_action('add_meta_boxes', 'anchorgenius_bridge_register_review_meta_box');
        add_action('admin_footer', 'anchorgenius_bridge_render_apply_forms');
        add_action('admin_post_anchorgenius_apply_draft', 'anchorgenius_bridge_handle_apply_draft');
        add_action('admin_post_anchorgenius_apply_meta', 'anchorgenius_bridge_handle_apply_meta');
        add_action('admin_notices', 'anchorgenius_bridge_render_admin_notices');
    }
}
add_action('plugins_loaded', 'anchorgenius_bridge_bootstrap');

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
        echo '<p><strong>'.esc_html__('Staged SEO Metadata', 'anchorgenius-bridge').'</strong></p>';

        if (! empty($staged_meta['meta_title'])) {
            echo '<p><strong>'.esc_html__('Proposed Title:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html((string) $staged_meta['meta_title']).'</code></p>';
        }

        if (! empty($staged_meta['meta_description'])) {
            echo '<p><strong>'.esc_html__('Proposed Description:', 'anchorgenius-bridge').'</strong><br /><code>'.esc_html((string) $staged_meta['meta_description']).'</code></p>';
        }

        if (current_user_can('edit_post', $post->ID)) {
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
    $draft_id = isset($_POST['draft_post_id']) ? absint($_POST['draft_post_id']) : 0;

    if ($draft_id <= 0) {
        wp_die(esc_html__('Invalid draft post ID.', 'anchorgenius-bridge'), 400);
    }

    check_admin_referer('anchorgenius_apply_draft_'.$draft_id, 'anchorgenius_apply_nonce');

    $result = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source($draft_id);

    if (! empty($result['ok'])) {
        $target_url = add_query_arg(
            ['post' => (int) $result['post_id'], 'action' => 'edit', 'agb_applied' => 'draft'],
            admin_url('post.php')
        );
        wp_safe_redirect($target_url);
        exit;
    }

    $error_url = add_query_arg(
        [
            'post' => $draft_id,
            'action' => 'edit',
            'agb_error' => sanitize_key((string) ($result['code'] ?? 'apply_failed')),
        ],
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
    $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;

    if ($post_id <= 0) {
        wp_die(esc_html__('Invalid post ID.', 'anchorgenius-bridge'), 400);
    }

    check_admin_referer('anchorgenius_apply_meta_'.$post_id, 'anchorgenius_apply_meta_nonce');

    $result = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta($post_id);
    $arg = ! empty($result['ok'])
        ? ['post' => $post_id, 'action' => 'edit', 'agb_applied' => 'meta']
        : ['post' => $post_id, 'action' => 'edit', 'agb_error' => sanitize_key((string) ($result['code'] ?? 'meta_apply_failed'))];

    wp_safe_redirect(add_query_arg($arg, admin_url('post.php')));
    exit;
}

/**
 * Displays status notices after applying a linked draft or staged SEO metadata in wp-admin.
 */
function anchorgenius_bridge_render_admin_notices(): void
{
    if (isset($_GET['agb_applied']) && is_string($_GET['agb_applied'])) {
        $which = sanitize_key($_GET['agb_applied']);
        $msg = $which === 'meta'
            ? __('AnchorGenius staged SEO metadata was applied and the publish webhook was sent.', 'anchorgenius-bridge')
            : __('AnchorGenius draft was applied to the original post (a WordPress revision was saved) and the draft copy was deleted.', 'anchorgenius-bridge');
        echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($msg).'</p></div>';
    }

    if (isset($_GET['agb_error']) && is_string($_GET['agb_error'])) {
        $code = sanitize_key($_GET['agb_error']);
        $msg = $code === 'source_modified_conflict'
            ? __('Conflict: the original post was edited after this draft was created. No changes were overwritten.', 'anchorgenius-bridge')
            : sprintf(__('Could not apply AnchorGenius proposal (%s).', 'anchorgenius-bridge'), $code);
        echo '<div class="notice notice-error is-dismissible"><p>'.esc_html($msg).'</p></div>';
    }
}

/**
 * Registers the Settings -> AnchorGenius Bridge admin page.
 */
function anchorgenius_bridge_register_settings_page(): void
{
    add_options_page(
        'AnchorGenius Bridge',
        'AnchorGenius Bridge',
        'manage_options',
        'anchorgenius-bridge',
        'anchorgenius_bridge_render_settings_page'
    );
}

/**
 * Processes settings POST submissions directly in memory so plaintext tokens and secrets
 * are rendered once in the immediate admin response and never persisted in transients.
 *
 * @return array{new_token: string, new_webhook_secret: string, notice: string, error: string}
 */
function anchorgenius_bridge_process_settings_post(): array
{
    $flash = [
        'new_token' => '',
        'new_webhook_secret' => '',
        'notice' => '',
        'error' => '',
    ];

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ! isset($_POST['agb_action'])) {
        return $flash;
    }

    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to manage AnchorGenius Bridge.', 'anchorgenius-bridge'), 403);
    }

    check_admin_referer('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');

    $action = sanitize_key(wp_unslash((string) $_POST['agb_action']));

    if ($action === 'generate_token') {
        $generated = AnchorGenius_Bridge_Auth::generate_token(get_current_user_id());
        $flash['new_token'] = $generated['token'];

        return $flash;
    }

    if ($action === 'revoke_token') {
        AnchorGenius_Bridge_Auth::revoke_token();
        $flash['notice'] = 'Bearer token revoked.';

        return $flash;
    }

    if ($action === 'generate_webhook_secret') {
        $flash['new_webhook_secret'] = AnchorGenius_Bridge_Webhook::generate_secret();

        return $flash;
    }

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
        $requested_user_id = absint($_POST['service_user_id']);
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
    $form_action = admin_url('options-general.php?page=anchorgenius-bridge');

    $token_hint = (string) get_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_HINT, '');
    $has_token = AnchorGenius_Bridge_Auth::has_token();
    $service_user_id = (int) get_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 0);
    $integration_id = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '');
    $webhook_url = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '');
    $webhook_set = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '') !== '';
    $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();
    $public_types = get_post_types(['public' => true], 'objects');
    $seo_plugin = AnchorGenius_Bridge_Seo_Meta::detect_active_plugin();
    $abilities_on = function_exists('wp_register_ability');

    echo '<div class="wrap">';
    echo '<h1>'.esc_html__('AnchorGenius Bridge', 'anchorgenius-bridge').'</h1>';
    echo '<p>'.esc_html__('Connect AnchorGenius to inspect published content and stage safe link and SEO metadata drafts without granting administrator access.', 'anchorgenius-bridge').'</p>';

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

    echo '<h2>'.esc_html__('Bearer Token', 'anchorgenius-bridge').'</h2>';
    echo '<p>';
    if ($has_token) {
        echo esc_html(sprintf('Active token configured (%s). Stored hashed with constant-time verification over HTTPS.', $token_hint));
    } else {
        echo esc_html__('No bearer token is configured. REST endpoints stay locked until you generate one.', 'anchorgenius-bridge');
    }
    echo '</p>';

    echo '<form method="post" action="'.esc_url($form_action).'" style="display:inline-block;margin-right:8px;">';
    echo '<input type="hidden" name="agb_action" value="generate_token" />';
    wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
    submit_button($has_token ? 'Rotate Bearer Token' : 'Generate Bearer Token', 'primary', 'submit', false);
    echo '</form>';

    if ($has_token) {
        echo '<form method="post" action="'.esc_url($form_action).'" style="display:inline-block;">';
        echo '<input type="hidden" name="agb_action" value="revoke_token" />';
        wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
        submit_button('Revoke Token', 'secondary', 'submit', false);
        echo '</form>';
    }

    echo '<hr />';
    echo '<h2>'.esc_html__('Draft Scope and Publish Webhook', 'anchorgenius-bridge').'</h2>';
    echo '<form method="post" action="'.esc_url($form_action).'">';
    echo '<input type="hidden" name="agb_action" value="save" />';
    wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');

    echo '<table class="form-table"><tbody>';
    echo '<tr><th scope="row">'.esc_html__('Allowed Post Types', 'anchorgenius-bridge').'</th><td>';
    foreach ($public_types as $slug => $type_obj) {
        if ($slug === 'attachment') {
            continue;
        }
        $checked = in_array($slug, $allowed_types, true) ? ' checked="checked"' : '';
        $label = isset($type_obj->labels->singular_name) ? (string) $type_obj->labels->singular_name : (string) $slug;
        echo '<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="post_types[]" value="'.esc_attr((string) $slug).'"'.$checked.' /> '.esc_html($label).' (<code>'.esc_html((string) $slug).'</code>)</label>';
    }
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_service_user_id">'.esc_html__('Draft Service User ID', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="number" min="1" id="agb_service_user_id" name="service_user_id" class="small-text" value="'.esc_attr($service_user_id > 0 ? (string) $service_user_id : '').'" />';
    echo '<p class="description">'.esc_html__('WordPress user whose edit_post capability authorizes bearer draft creation (defaults to the admin who generated the token).', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_integration_id">'.esc_html__('AnchorGenius Integration ID', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="number" min="1" id="agb_integration_id" name="integration_id" class="small-text" value="'.esc_attr($integration_id).'" />';
    echo '<p class="description">'.esc_html__('Numeric integration ID from AnchorGenius. Enables v2 webhook signatures bound to this integration.', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_webhook_url">'.esc_html__('Webhook URL (HTTPS)', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="url" id="agb_webhook_url" name="webhook_url" class="regular-text" value="'.esc_attr($webhook_url).'" placeholder="https://anchorgenius.com/api/v1/webhooks/wordpress/1" />';
    echo '<p class="description">'.esc_html__('Receives a signed non-blocking HTTPS POST via wp_safe_remote_post when a draft is applied or a post is published.', 'anchorgenius-bridge').'</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="agb_webhook_secret">'.esc_html__('Webhook HMAC Secret', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="password" id="agb_webhook_secret" name="webhook_secret" class="regular-text" value="" placeholder="'.esc_attr($webhook_set ? 'Configured (leave blank to keep)' : 'Enter 16+ ASCII chars or generate below').'" autocomplete="new-password" />';
    echo '</td></tr>';
    echo '</tbody></table>';

    submit_button('Save Settings');
    echo '</form>';

    echo '<form method="post" action="'.esc_url($form_action).'" style="margin-top:8px;">';
    echo '<input type="hidden" name="agb_action" value="generate_webhook_secret" />';
    wp_nonce_field('anchorgenius_bridge_settings', 'anchorgenius_bridge_nonce');
    submit_button('Generate Random Webhook Secret', 'secondary', 'submit', false);
    echo '</form>';

    echo '<hr />';
    echo '<h2>'.esc_html__('Status', 'anchorgenius-bridge').'</h2>';
    echo '<ul>';
    echo '<li>'.esc_html('Protocol version: 2.0 (plugin '.ANCHORGENIUS_BRIDGE_VERSION.')').'</li>';
    echo '<li>'.esc_html('REST base: '.rest_url(AnchorGenius_Bridge_Rest_Controller::NAMESPACE)).'</li>';
    echo '<li>'.esc_html('Bound service user ID: '.($service_user_id > 0 ? (string) $service_user_id : 'not configured')).'</li>';
    echo '<li>'.esc_html('Detected SEO plugin: '.$seo_plugin).'</li>';
    echo '<li>'.esc_html('WordPress Abilities API: '.($abilities_on ? 'available' : 'not detected (requires WP 6.9+ or Abilities plugin)')).'</li>';
    echo '</ul>';
    echo '</div>';
}
