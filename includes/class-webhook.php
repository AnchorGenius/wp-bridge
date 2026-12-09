<?php

/**
 * Signed non-blocking publish webhook notifications with replay-protected HMAC headers
 * and WordPress SSRF-safe transport (wp_safe_remote_post).
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Webhook
{
    public const OPTION_WEBHOOK_URL = 'anchorgenius_bridge_webhook_url';

    public const OPTION_WEBHOOK_SECRET = 'anchorgenius_bridge_webhook_secret';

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
     * Computes the canonical replay-protected HMAC-SHA256 header signature:
     * sha256=HMAC-SHA256("{timestamp}.{delivery_id}.{body}", secret).
     */
    public static function sign_payload(string $body, string $secret, string $timestamp, string $delivery_id): string
    {
        $canonical = $timestamp.'.'.$delivery_id.'.'.$body;

        return 'sha256='.hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Fires a non-blocking SSRF-safe webhook when a supported post publishes or merges a staged draft.
     */
    public static function on_transition_post_status(string $new_status, string $old_status, mixed $post): void
    {
        if ($new_status !== 'publish' || ! $post instanceof WP_Post) {
            return;
        }

        if (! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return;
        }

        $patch_id = self::resolve_patch_id((int) $post->ID);
        $is_publish = $old_status !== 'publish';

        if (! $is_publish && $patch_id === '') {
            return;
        }

        $webhook_url = get_option(self::OPTION_WEBHOOK_URL, '');
        $secret = get_option(self::OPTION_WEBHOOK_SECRET, '');

        if (! is_string($webhook_url) || trim($webhook_url) === '') {
            return;
        }

        if (! is_string($secret) || trim($secret) === '') {
            return;
        }

        $url = esc_url_raw(trim($webhook_url));

        if (! self::is_valid_webhook_url($url)) {
            return;
        }

        $payload = [
            'event' => 'post_published',
            'post_id' => (int) $post->ID,
            'url' => (string) get_permalink($post->ID),
            'modified_gmt' => (string) $post->post_modified_gmt,
            'patch_id' => $patch_id !== '' ? $patch_id : null,
        ];

        $body = wp_json_encode($payload);

        if (! is_string($body) || $body === '') {
            return;
        }

        $timestamp = (string) time();
        $delivery_id = self::generate_delivery_id();
        $signature = self::sign_payload($body, $secret, $timestamp, $delivery_id);

        wp_safe_remote_post(
            $url,
            [
                'timeout' => 5,
                'blocking' => false,
                'redirection' => 0,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Webhook-Timestamp' => $timestamp,
                    'X-Webhook-Delivery' => $delivery_id,
                    'X-Webhook-Signature' => $signature,
                ],
                'body' => $body,
            ]
        );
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

    /**
     * Resolves the patch ID associated with a post, if any.
     */
    private static function resolve_patch_id(int $post_id): string
    {
        $direct = get_post_meta($post_id, AnchorGenius_Bridge_Block_Patcher::META_PATCH_ID, true);

        if (is_string($direct) && trim($direct) !== '') {
            return sanitize_text_field($direct);
        }

        $audit = get_post_meta($post_id, AnchorGenius_Bridge_Auth::META_LAST_DRAFT, true);

        if (is_array($audit) && isset($audit['patch_id']) && is_string($audit['patch_id'])) {
            return sanitize_text_field($audit['patch_id']);
        }

        return '';
    }
}
