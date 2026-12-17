<?php

/**
 * Signed non-blocking publish webhook notifications with replay-protected HMAC-SHA256 headers
 * (v2 binding integration_id when configured, with v1 compatibility) and WordPress SSRF-safe
 * transport (wp_safe_remote_post).
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Webhook
{
    public const OPTION_WEBHOOK_URL = 'anchorgenius_bridge_webhook_url';

    public const OPTION_WEBHOOK_SECRET = 'anchorgenius_bridge_webhook_secret';

    public const OPTION_INTEGRATION_ID = 'anchorgenius_bridge_integration_id';

    /**
     * Suppresses transition_post_status while apply_draft_to_source() updates the live post
     * so exactly one explicit patch_id-tagged webhook fires (H5).
     */
    private static bool $suppress_transition_hook = false;

    public static function suppress_transition_hook(bool $suppress): void
    {
        self::$suppress_transition_hook = $suppress;
    }

    /**
     * Registers the post status transition hook.
     */
    public static function register(): void
    {
        add_action('transition_post_status', [self::class, 'on_transition_post_status'], 10, 3);
    }

    /**
     * Generates and persists a 32-byte HMAC signing secret.
     */
    public static function generate_secret(): string
    {
        $secret = bin2hex(random_bytes(32));
        update_option(self::OPTION_WEBHOOK_SECRET, $secret, false);

        return $secret;
    }

    /**
     * Validates a manual webhook secret as printable non-whitespace ASCII without mutating characters.
     */
    public static function is_valid_secret(string $secret): bool
    {
        return preg_match('/^[\x21-\x7E]{16,256}$/', $secret) === 1;
    }

    /**
     * Validates a webhook destination URL, enforcing HTTPS unless explicitly opted out for local dev.
     */
    public static function is_valid_webhook_url(string $url): bool
    {
        $clean = esc_url_raw(trim($url));

        if ($clean === '') {
            return false;
        }

        $scheme = wp_parse_url($clean, PHP_URL_SCHEME);

        if ($scheme === 'https') {
            return true;
        }

        $allow_insecure = function_exists('apply_filters')
            ? (bool) apply_filters('anchorgenius_bridge_allow_insecure_http', false)
            : false;

        return $allow_insecure && $scheme === 'http';
    }

    /**
     * Computes a legacy v1 canonical HMAC-SHA256 header signature:
     * sha256=HMAC-SHA256("{timestamp}.{delivery_id}.{body}", secret).
     */
    public static function sign_payload(string $body, string $secret, string $timestamp, string $delivery_id): string
    {
        $canonical = $timestamp.'.'.$delivery_id.'.'.$body;

        return 'sha256='.hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Computes a v2 canonical HMAC-SHA256 header signature binding integration_id:
     * sha256=HMAC-SHA256("{integration_id}.{timestamp}.{delivery_id}.{body}", secret).
     */
    public static function sign_payload_v2(
        string $integration_id,
        string $body,
        string $secret,
        string $timestamp,
        string $delivery_id
    ): string {
        $canonical = $integration_id.'.'.$timestamp.'.'.$delivery_id.'.'.$body;

        return 'sha256='.hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Fires a non-blocking SSRF-safe webhook when a supported post first transitions to publish.
     *
     * Never fires patch_id-tagged merge events on unrelated publish->publish edits or from
     * META_LAST_DRAFT audit metadata; patch_id webhooks are emitted exclusively from
     * apply_draft_to_source() and apply_staged_meta() (H5 / Fable A4).
     */
    public static function on_transition_post_status(string $new_status, string $old_status, mixed $post): void
    {
        if (self::$suppress_transition_hook) {
            return;
        }

        if ($new_status !== 'publish' || $old_status === 'publish' || ! $post instanceof WP_Post) {
            return;
        }

        if (! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return;
        }

        // First-time publication of a non-bridge post emits patch_id = '' (never reads META_LAST_DRAFT).
        self::send_publish_event($post, '');
    }

    /**
     * Sends a signed publish notification for an applied draft, staged SEO meta, or post publication.
     */
    public static function send_publish_event(WP_Post $post, string $patch_id = ''): bool
    {
        $webhook_url = get_option(self::OPTION_WEBHOOK_URL, '');
        $secret = get_option(self::OPTION_WEBHOOK_SECRET, '');

        if (! is_string($webhook_url) || trim($webhook_url) === '') {
            return false;
        }

        if (! is_string($secret) || trim($secret) === '') {
            return false;
        }

        $url = esc_url_raw(trim($webhook_url));

        if (! self::is_valid_webhook_url($url)) {
            return false;
        }

        $payload = [
            'event' => 'post_published',
            'post_id' => (int) $post->ID,
            'document_id' => (string) $post->ID,
            'url' => (string) get_permalink($post->ID),
            'revision' => AnchorGenius_Bridge_Block_Patcher::compute_revision((string) $post->post_content),
            'modified_gmt' => (string) $post->post_modified_gmt,
            'patch_id' => $patch_id !== '' ? $patch_id : null,
        ];

        $body = wp_json_encode($payload);

        if (! is_string($body) || $body === '') {
            return false;
        }

        $timestamp = (string) time();
        $delivery_id = self::generate_delivery_id();
        $integration_id = self::resolve_integration_id($url);

        $headers = [
            'Content-Type' => 'application/json',
            'X-Webhook-Timestamp' => $timestamp,
            'X-Webhook-Delivery' => $delivery_id,
        ];

        if ($integration_id !== '') {
            $headers['X-Webhook-Version'] = '2';
            $headers['X-Webhook-Signature'] = self::sign_payload_v2($integration_id, $body, $secret, $timestamp, $delivery_id);
        } else {
            $headers['X-Webhook-Signature'] = self::sign_payload($body, $secret, $timestamp, $delivery_id);
        }

        wp_safe_remote_post(
            $url,
            [
                'timeout' => 5,
                'blocking' => false,
                'redirection' => 0,
                'headers' => $headers,
                'body' => $body,
            ]
        );

        return true;
    }

    /**
     * Resolves the numeric integration ID from explicit settings or the webhook URL suffix.
     */
    public static function resolve_integration_id(string $webhook_url): string
    {
        $configured = get_option(self::OPTION_INTEGRATION_ID, '');

        if ((is_int($configured) || (is_string($configured) && ctype_digit(trim($configured)))) && (int) $configured > 0) {
            return (string) (int) $configured;
        }

        $path = wp_parse_url($webhook_url, PHP_URL_PATH);

        if (is_string($path) && preg_match('/\/webhooks\/wordpress\/(\d+)\/?$/', $path, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * Generates a unique delivery identifier (UUID v4).
     */
    private static function generate_delivery_id(): string
    {
        if (function_exists('wp_generate_uuid4')) {
            return (string) wp_generate_uuid4();
        }

        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
