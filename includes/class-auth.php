<?php

/**
 * Least-privilege bearer token authentication, post-type scoping, fixed-window rate limiting,
 * service-user capability binding, and audit trail.
 *
 * Never grants administrator, delete, or plugin-management capabilities.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Auth
{
    public const OPTION_TOKEN_HASH = 'anchorgenius_bridge_token_hash';

    public const OPTION_TOKEN_DIGEST = 'anchorgenius_bridge_token_digest';

    public const OPTION_TOKEN_SALT = 'anchorgenius_bridge_token_salt';

    public const OPTION_TOKEN_HINT = 'anchorgenius_bridge_token_hint';

    public const OPTION_SERVICE_USER_ID = 'anchorgenius_bridge_service_user_id';

    public const OPTION_POST_TYPES = 'anchorgenius_bridge_post_types';

    public const META_LAST_DRAFT = '_anchorgenius_last_draft';

    private const RATE_LIMIT_WINDOW_SECONDS = 60;

    private const AUTH_RATE_LIMIT_MAX_REQUESTS = 60;

    private const FAILED_AUTH_RATE_LIMIT_MAX_ATTEMPTS = 20;

    /**
     * Generates and stores a new 32-byte scoped bearer token and binds a service user ID.
     *
     * The plaintext token is returned once and never stored. Only the salted password
     * hash and a plugin-salted SHA-256 digest are persisted.
     *
     * @return array{token: string, hint: string, service_user_id: int}
     */
    public static function generate_token(?int $service_user_id = null): array
    {
        $token = 'agb_'.bin2hex(random_bytes(32));
        $hint = substr($token, 0, 12).'...';
        $digest = self::digest_token($token);
        $hash = function_exists('wp_hash_password')
            ? wp_hash_password($token)
            : password_hash($token, PASSWORD_DEFAULT);

        $bound_user_id = $service_user_id ?? (function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);

        update_option(self::OPTION_TOKEN_HASH, $hash, false);
        update_option(self::OPTION_TOKEN_DIGEST, $digest, false);
        update_option(self::OPTION_TOKEN_HINT, $hint, false);

        if ($bound_user_id > 0) {
            update_option(self::OPTION_SERVICE_USER_ID, $bound_user_id, false);
        }

        return [
            'token' => $token,
            'hint' => $hint,
            'service_user_id' => $bound_user_id,
        ];
    }

    /**
     * Revokes the currently configured bearer token.
     */
    public static function revoke_token(): void
    {
        delete_option(self::OPTION_TOKEN_HASH);
        delete_option(self::OPTION_TOKEN_DIGEST);
        delete_option(self::OPTION_TOKEN_HINT);
    }

    /**
     * Returns true when an active bearer token is configured.
     */
    public static function has_token(): bool
    {
        $digest = get_option(self::OPTION_TOKEN_DIGEST, '');
        $hash = get_option(self::OPTION_TOKEN_HASH, '');

        return (is_string($digest) && $digest !== '')
            || (is_string($hash) && $hash !== '');
    }

    /**
     * Returns the dedicated plugin salt persisted independently of WordPress AUTH_SALT rotation.
     */
    public static function plugin_salt(): string
    {
        $salt = get_option(self::OPTION_TOKEN_SALT, '');

        if (is_string($salt) && strlen($salt) >= 32) {
            return $salt;
        }

        $salt = bin2hex(random_bytes(32));
        update_option(self::OPTION_TOKEN_SALT, $salt, false);

        return $salt;
    }

    /**
     * Computes a plugin-salted SHA-256 digest for constant-time pre-verification.
     */
    public static function digest_token(string $token): string
    {
        return hash_hmac('sha256', $token, self::plugin_salt());
    }

    /**
     * Verifies a candidate bearer token in constant time against stored hashes.
     */
    public static function verify_token(string $provided): bool
    {
        $provided = trim($provided);

        if (strlen($provided) < 16 || strlen($provided) > 256) {
            return false;
        }

        $stored_digest = get_option(self::OPTION_TOKEN_DIGEST, '');
        $stored_hash = get_option(self::OPTION_TOKEN_HASH, '');

        $has_digest = is_string($stored_digest) && $stored_digest !== '';
        $has_hash = is_string($stored_hash) && $stored_hash !== '';

        if (! $has_digest && ! $has_hash) {
            return false;
        }

        if ($has_digest) {
            $candidate_digest = self::digest_token($provided);
            if (! hash_equals($stored_digest, $candidate_digest)) {
                return false;
            }
        }

        if ($has_hash) {
            if (function_exists('wp_check_password')) {
                return (bool) wp_check_password($provided, $stored_hash);
            }

            return password_verify($provided, $stored_hash);
        }

        return true;
    }

    /**
     * Extracts the bearer token from X-Bridge-Token (for compatibility with JWT plugins
     * that intercept Authorization) or falls back to the standard Authorization: Bearer header.
     */
    public static function extract_token(WP_REST_Request $request): ?string
    {
        $bridge_token = $request->get_header('x-bridge-token');

        if (is_string($bridge_token)) {
            $trimmed = trim($bridge_token);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        $auth = $request->get_header('authorization');

        if (is_string($auth) && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Returns true when HTTPS is active or local dev explicitly opts into insecure HTTP via filter.
     */
    public static function is_transport_secure(): bool
    {
        $is_https = function_exists('is_ssl') ? (bool) is_ssl() : false;

        if ($is_https) {
            return true;
        }

        return function_exists('apply_filters')
            ? (bool) apply_filters('anchorgenius_bridge_allow_insecure_http', false)
            : false;
    }

    /**
     * Permission callback for all Bridge REST endpoints.
     *
     * Enforces HTTPS, verifies Authorization: Bearer tokens in constant time, and
     * keeps failed-auth rate limits strictly isolated from valid authenticated traffic.
     *
     * Intentional ordering trade-off: failed-auth IP rate limiting runs after fast constant-time
     * SHA-256 OPTION_TOKEN_DIGEST pre-verification (so bcrypt is never invoked for invalid tokens)
     * to prevent unauthenticated noise from a shared reverse-proxy/NAT IP from locking out valid
     * bearer tokens. Tokens carry 256 bits of CSPRNG entropy, making online brute force infeasible.
     *
     * @return true|WP_Error
     */
    public static function authorize_rest_request(WP_REST_Request $request)
    {
        if (! self::is_transport_secure()) {
            return new WP_Error(
                'anchorgenius_https_required',
                'HTTPS is required for bearer authentication.',
                ['status' => 403]
            );
        }

        $token = self::extract_token($request);

        if ($token !== null && self::verify_token($token)) {
            if (! self::consume_fixed_window_bucket('auth', self::digest_token($token).'|'.$request->get_route(), self::AUTH_RATE_LIMIT_MAX_REQUESTS)) {
                return new WP_Error(
                    'anchorgenius_rate_limited',
                    'Rate limit exceeded. Try again in a minute.',
                    ['status' => 429]
                );
            }

            return true;
        }

        $remote = isset($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR']))
            : 'cli';

        if (! self::consume_fixed_window_bucket('fail', $remote, self::FAILED_AUTH_RATE_LIMIT_MAX_ATTEMPTS)) {
            return new WP_Error(
                'anchorgenius_rate_limited',
                'Too many failed authentication attempts. Try again in a minute.',
                ['status' => 429]
            );
        }

        return new WP_Error(
            'anchorgenius_unauthorized',
            'Valid bearer token required.',
            ['status' => 401]
        );
    }

    /**
     * Enforces a true fixed-window rate limit keyed by the current minute slot so TTL never slides.
     */
    public static function consume_fixed_window_bucket(string $namespace, string $subject, int $max_requests): bool
    {
        $window = (int) floor(time() / self::RATE_LIMIT_WINDOW_SECONDS);
        $bucket = 'anchorgenius_rl_'.$namespace.'_'.$window.'_'.substr(hash('sha256', $subject), 0, 16);
        $count = (int) get_transient($bucket);

        if ($count >= $max_requests) {
            return false;
        }

        $remaining_ttl = max(1, (($window + 1) * self::RATE_LIMIT_WINDOW_SECONDS) - time());
        set_transient($bucket, $count + 1, $remaining_ttl);

        return true;
    }

    /**
     * Checks whether a post is eligible for bridge inspection or draft staging:
     * allowed public post type, published status only, and no post password.
     */
    public static function is_post_eligible(WP_Post $post): bool
    {
        return self::is_post_type_allowed((string) $post->post_type)
            && (string) $post->post_status === 'publish'
            && (string) $post->post_password === '';
    }

    /**
     * Detects whether a post is managed by a visual page builder whose serialized layout metadata
     * would become desynchronized if post_content were patched directly.
     */
    public static function detect_unsupported_builder(int $post_id): ?string
    {
        if ((string) get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder') {
            return 'elementor';
        }

        if (in_array((string) get_post_meta($post_id, '_fl_builder_enabled', true), ['1', 'true'], true)) {
            return 'beaver_builder';
        }

        return null;
    }

    /**
     * Returns a clear refusal message naming the detected unsupported page builder.
     */
    public static function unsupported_builder_message(string $builder): string
    {
        $label = match ($builder) {
            'elementor' => 'Elementor',
            'beaver_builder' => 'Beaver Builder',
            default => $builder,
        };

        return sprintf(
            'This post is built with %s. Automatic content inspection and link patching are disabled for %s posts to protect builder layout data (SEO metadata staging remains supported).',
            $label,
            $label
        );
    }

    /**
     * Resolves an authorized WordPress user ID holding edit_post on $post_id.
     *
     * In Abilities API / logged-in calls, verifies the current user. In bearer-authenticated
     * REST requests where current_user_id === 0, requires a configured service user with edit_post.
     */
    public static function resolve_service_user_for_post(int $post_id): int
    {
        $current_user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        if ($current_user_id > 0) {
            if (function_exists('current_user_can') && ! current_user_can('edit_post', $post_id)) {
                return 0;
            }

            return $current_user_id;
        }

        $service_user_id = (int) get_option(self::OPTION_SERVICE_USER_ID, 0);

        if ($service_user_id <= 0) {
            return 0;
        }

        if (function_exists('user_can') && ! user_can($service_user_id, 'edit_post', $post_id)) {
            return 0;
        }

        return $service_user_id;
    }

    /**
     * Returns public post types allowed for drafting revisions.
     *
     * @return list<string>
     */
    public static function allowed_post_types(): array
    {
        $configured = get_option(self::OPTION_POST_TYPES, ['post', 'page']);

        if (! is_array($configured) || $configured === []) {
            $configured = ['post', 'page'];
        }

        $public_types = function_exists('get_post_types')
            ? array_values(get_post_types(['public' => true], 'names'))
            : ['post', 'page'];

        $allowed = [];

        foreach ($configured as $type) {
            if (! is_string($type)) {
                continue;
            }

            $clean = sanitize_key($type);

            if ($clean !== '' && $clean !== 'attachment' && in_array($clean, $public_types, true)) {
                $allowed[] = $clean;
            }
        }

        return array_values(array_unique($allowed));
    }

    /**
     * Checks whether a post type is allowed by plugin policy.
     */
    public static function is_post_type_allowed(string $post_type): bool
    {
        return in_array(sanitize_key($post_type), self::allowed_post_types(), true);
    }

    /**
     * Stores a structured audit record on the source post without persisting secrets.
     *
     * @param  array<string, mixed>  $details
     */
    public static function record_audit(int $post_id, string $action, array $details = []): void
    {
        $record = [
            'action' => sanitize_key($action),
            'updated_at' => gmdate('c'),
            'draft_id' => isset($details['draft_id']) ? absint($details['draft_id']) : 0,
            'patch_id' => isset($details['patch_id']) && is_string($details['patch_id'])
                ? sanitize_text_field($details['patch_id'])
                : '',
            'summary' => isset($details['summary']) && is_string($details['summary'])
                ? sanitize_text_field($details['summary'])
                : '',
        ];

        update_post_meta($post_id, self::META_LAST_DRAFT, $record);
    }
}
