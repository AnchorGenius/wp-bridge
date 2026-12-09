<?php

/**
 * Plugin Name: AnchorGenius Bridge
 * Plugin URI: https://github.com/AnchorGenius/wp-bridge
 * Description: Least-privilege draft bridge for AnchorGenius internal link and SEO metadata proposals, with REST API, WordPress Abilities API, and signed publish webhooks.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: AnchorGenius (SPARQ VENTURES UG)
 * Author URI: https://anchorgenius.com
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: anchorgenius-bridge
 */
if (! defined('ABSPATH')) {
    exit;
}

define('ANCHORGENIUS_BRIDGE_VERSION', '1.0.0');
define('ANCHORGENIUS_BRIDGE_FILE', __FILE__);
define('ANCHORGENIUS_BRIDGE_PATH', plugin_dir_path(__FILE__));

require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-auth.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-block-patcher.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-seo-meta.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-rest-controller.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-abilities.php';
require_once ANCHORGENIUS_BRIDGE_PATH.'includes/class-webhook.php';

/**
 * Wires REST endpoints, Abilities API registrations, publish webhooks, and admin settings.
 */
function anchorgenius_bridge_bootstrap(): void
{
    add_action('rest_api_init', [AnchorGenius_Bridge_Rest_Controller::class, 'register_routes']);
    AnchorGenius_Bridge_Abilities::register();
    AnchorGenius_Bridge_Webhook::register();

    if (is_admin()) {
        add_action('admin_menu', 'anchorgenius_bridge_register_settings_page');
    }
}
add_action('plugins_loaded', 'anchorgenius_bridge_bootstrap');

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
    $webhook_url = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '');
    $webhook_set = (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '') !== '';
    $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();
    $public_types = get_post_types(['public' => true], 'objects');
    $seo_plugin = AnchorGenius_Bridge_Seo_Meta::detect_active_plugin();
    $abilities_on = function_exists('wp_register_ability');

    echo '<div class="wrap">';
    echo '<h1>'.esc_html__('AnchorGenius Bridge', 'anchorgenius-bridge').'</h1>';
    echo '<p>'.esc_html__('Connect AnchorGenius to create safe link and SEO metadata drafts without granting administrator access.', 'anchorgenius-bridge').'</p>';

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

    echo '<tr><th scope="row"><label for="agb_webhook_url">'.esc_html__('Webhook URL (HTTPS)', 'anchorgenius-bridge').'</label></th><td>';
    echo '<input type="url" id="agb_webhook_url" name="webhook_url" class="regular-text" value="'.esc_attr($webhook_url).'" placeholder="https://app.anchorgenius.com/api/v1/webhooks/wordpress/1" />';
    echo '<p class="description">'.esc_html__('Receives a signed non-blocking HTTPS POST via wp_safe_remote_post when a post is published.', 'anchorgenius-bridge').'</p>';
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
    echo '<li>'.esc_html('REST base: '.rest_url(AnchorGenius_Bridge_Rest_Controller::NAMESPACE)).'</li>';
    echo '<li>'.esc_html('Bound service user ID: '.($service_user_id > 0 ? (string) $service_user_id : 'not configured')).'</li>';
    echo '<li>'.esc_html('Detected SEO plugin: '.$seo_plugin).'</li>';
    echo '<li>'.esc_html('WordPress Abilities API: '.($abilities_on ? 'available' : 'not detected (requires WP 6.9+ or Abilities plugin)')).'</li>';
    echo '</ul>';
    echo '</div>';
}
