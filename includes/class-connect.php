<?php

/**
 * One-click "Connect to AnchorGenius" handshake over HTTPS.
 *
 * Uses a single-use CSPRNG state transient bound to the initiating administrator,
 * passes zero secrets in redirect query strings, exchanges the one-time code over
 * a server-to-server wp_safe_remote_post() backchannel, and rolls back generated
 * credentials automatically if the handshake fails.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Connect
{
    public const DEFAULT_ORIGIN = 'https://anchorgenius.com';

    public const OPTION_DASHBOARD_URL = 'anchorgenius_bridge_dashboard_url';

    public const OPTION_CONNECTED_DOMAIN = 'anchorgenius_bridge_connected_domain';

    public const OPTION_INSIGHTS_URL = 'anchorgenius_bridge_insights_url';

    public const OPTION_INSIGHTS_ENABLED = 'anchorgenius_bridge_insights_enabled';

    private const STATE_TTL_SECONDS = 3600;

    /**
     * Hooks wp-admin connect start and callback handlers.
     */
    public static function register(): void
    {
        add_action('admin_post_anchorgenius_start_connect', [self::class, 'handle_start_connect']);
        add_action('admin_init', [self::class, 'maybe_handle_callback']);
    }

    /**
     * Returns the AnchorGenius API origin, filterable for local development.
     */
    public static function api_origin(): string
    {
        $origin = function_exists('apply_filters')
            ? apply_filters('anchorgenius_bridge_api_origin', self::DEFAULT_ORIGIN)
            : self::DEFAULT_ORIGIN;

        if (! is_string($origin) || trim($origin) === '') {
            return self::DEFAULT_ORIGIN;
        }

        $clean = rtrim(trim($origin), '/');

        if (! AnchorGenius_Bridge_Webhook::is_valid_webhook_url($clean)) {
            return self::DEFAULT_ORIGIN;
        }

        return $clean;
    }

    /**
     * Returns true when the site holds an active bearer token, integration ID, and webhook URL.
     */
    public static function is_connected(): bool
    {
        $integration_id = AnchorGenius_Bridge_Webhook::resolve_integration_id(
            (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '')
        );
        $webhook_url = trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, ''));

        return AnchorGenius_Bridge_Auth::has_token()
            && $integration_id !== ''
            && $webhook_url !== '';
    }

    /**
     * Builds the transient key for a given handshake state token.
     */
    public static function state_transient_key(string $state): string
    {
        return 'anchorgenius_connect_state_'.substr(hash('sha256', $state), 0, 24);
    }

    /**
     * Checks whether both the current request transport and home_url() use HTTPS
     * (unless local development explicitly opts into insecure HTTP via filter).
     */
    public static function is_site_https_ready(): bool
    {
        $allow_insecure = function_exists('apply_filters')
            ? (bool) apply_filters('anchorgenius_bridge_allow_insecure_http', false)
            : false;

        if ($allow_insecure) {
            return true;
        }

        if (! AnchorGenius_Bridge_Auth::is_transport_secure()) {
            return false;
        }

        $home = function_exists('home_url') ? (string) home_url('/') : '';

        return strtolower((string) wp_parse_url($home, PHP_URL_SCHEME)) === 'https';
    }

    /**
     * Generates a single-use state transient and returns the AnchorGenius connect URL.
     *
     * Never places bearer tokens or webhook secrets in the redirect URL.
     */
    public static function create_connect_url(?int $user_id = null): string
    {
        $uid = $user_id ?? (function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);
        $state = bin2hex(random_bytes(32));

        set_transient(
            self::state_transient_key($state),
            [
                'state' => $state,
                'user_id' => $uid,
                'created_at' => time(),
            ],
            self::STATE_TTL_SECONDS
        );

        $site_url = function_exists('home_url') ? (string) home_url('/') : '';
        $rest_base = function_exists('rest_url')
            ? (string) rest_url(AnchorGenius_Bridge_Rest_Controller::NAMESPACE)
            : '';
        $return_url = admin_url('admin.php?page='.AnchorGenius_Bridge_Proposals_Admin::SETTINGS_SUBMENU_SLUG);

        return add_query_arg(
            array_map(
                'rawurlencode',
                [
                    'site_url' => $site_url,
                    'rest_url' => $rest_base,
                    'return_url' => $return_url,
                    'state' => $state,
                    'plugin_version' => ANCHORGENIUS_BRIDGE_VERSION,
                ]
            ),
            self::api_origin().'/integrations/wordpress/connect'
        );
    }

    /**
     * Handles POST admin-post.php?action=anchorgenius_start_connect.
     */
    public static function handle_start_connect(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to connect AnchorGenius Bridge.', 'anchorgenius-bridge'), 403);
        }

        check_admin_referer('anchorgenius_bridge_connect', 'anchorgenius_connect_nonce');

        if (! self::is_site_https_ready()) {
            wp_safe_redirect(
                add_query_arg(
                    ['anchorgenius_connect_error' => 'https_required'],
                    admin_url('admin.php?page='.AnchorGenius_Bridge_Proposals_Admin::SETTINGS_SUBMENU_SLUG)
                )
            );
            exit;
        }

        $connect_url = self::create_connect_url(get_current_user_id());
        $origin_host = (string) wp_parse_url(self::api_origin(), PHP_URL_HOST);

        if ($origin_host !== '' && function_exists('add_filter')) {
            add_filter(
                'allowed_redirect_hosts',
                static function (array $hosts) use ($origin_host): array {
                    if (! in_array($origin_host, $hosts, true)) {
                        $hosts[] = $origin_host;
                    }

                    return $hosts;
                }
            );
        }

        wp_safe_redirect($connect_url);
        exit;
    }

    /**
     * Handles the OAuth-style return callback on AnchorGenius -> Settings (and legacy Settings slug)
     * and redirects to a clean URL so the one-time code does not linger in browser history.
     */
    public static function maybe_handle_callback(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- State parameter is verified against a single-use user-bound CSPRNG transient in complete_handshake().
        if (! isset($_GET['page'], $_GET['anchorgenius_connect_code'], $_GET['anchorgenius_connect_state'])) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page slug check before capability and state verification.
        $page = sanitize_key(wp_unslash((string) $_GET['page']));

        if (! in_array($page, ['anchorgenius-bridge', AnchorGenius_Bridge_Proposals_Admin::SETTINGS_SUBMENU_SLUG], true)) {
            return;
        }

        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to complete AnchorGenius connection.', 'anchorgenius-bridge'), 403);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via constant-time state transient check below.
        $code = trim(sanitize_text_field(wp_unslash((string) $_GET['anchorgenius_connect_code'])));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via constant-time state transient check below.
        $state = sanitize_key(wp_unslash((string) $_GET['anchorgenius_connect_state']));

        $result = self::complete_handshake($code, $state, get_current_user_id());
        $base_url = admin_url('admin.php?page='.AnchorGenius_Bridge_Proposals_Admin::SETTINGS_SUBMENU_SLUG);

        if (! empty($result['ok'])) {
            wp_safe_redirect(add_query_arg(['anchorgenius_connect_status' => 'connected'], $base_url));
            exit;
        }

        wp_safe_redirect(
            add_query_arg(
                ['anchorgenius_connect_error' => sanitize_key((string) ($result['code'] ?? 'handshake_failed'))],
                $base_url
            )
        );
        exit;
    }

    /**
     * Verifies the single-use state transient, generates local credentials, exchanges the one-time
     * code over the HTTPS backchannel, and persists connection metadata (or rolls back on failure).
     *
     * @return array<string, mixed>
     */
    public static function complete_handshake(string $code, string $state, ?int $user_id = null): array
    {
        if (! function_exists('current_user_can') || ! current_user_can('manage_options')) {
            return self::error('forbidden', 'Administrator permission is required to complete connection.');
        }

        $uid = $user_id ?? (function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);

        if ($uid <= 0) {
            return self::error('forbidden', 'A logged-in administrator is required to complete connection.');
        }

        $clean_code = trim($code);
        $clean_state = trim($state);

        if ($clean_code === '' || strlen($clean_state) < 32) {
            return self::error('invalid_state', 'Connection parameters were missing or invalid. Please try again.');
        }

        $transient_key = self::state_transient_key($clean_state);
        $record = get_transient($transient_key);

        // Always delete immediately so the state token is strictly single-use.
        delete_transient($transient_key);

        if (! is_array($record)) {
            return self::error('invalid_state', 'Connection session expired or was already used. Please try again.');
        }

        $stored_state = isset($record['state']) && is_string($record['state']) ? $record['state'] : '';
        $stored_user_id = isset($record['user_id']) ? (int) $record['user_id'] : 0;
        $created_at = isset($record['created_at']) ? (int) $record['created_at'] : 0;

        if ($stored_state === '' || ! hash_equals($stored_state, $clean_state)) {
            return self::error('invalid_state', 'Connection state verification failed.');
        }

        if ($stored_user_id <= 0 || $stored_user_id !== $uid) {
            return self::error('state_user_mismatch', 'Connection must be completed by the same administrator who started it.');
        }

        if ($created_at <= 0 || (time() - $created_at) > self::STATE_TTL_SECONDS) {
            return self::error('state_expired', 'Connection session expired. Please start again.');
        }

        $endpoint = self::api_origin().'/api/v1/integrations/wordpress/handshake';

        if (! AnchorGenius_Bridge_Webhook::is_valid_webhook_url($endpoint)) {
            return self::error('insecure_endpoint', 'HTTPS is required for the AnchorGenius handshake endpoint.');
        }

        // Snapshot prior credential options so a failed handshake never leaves dangling unlinked tokens.
        $snapshot = self::capture_credential_snapshot();

        $generated = AnchorGenius_Bridge_Auth::generate_token($uid);
        $webhook_secret = AnchorGenius_Bridge_Webhook::generate_secret();

        $site_url = function_exists('home_url') ? (string) home_url('/') : '';
        $rest_base = function_exists('rest_url')
            ? (string) rest_url(AnchorGenius_Bridge_Rest_Controller::NAMESPACE)
            : '';

        $payload = [
            'code' => $clean_code,
            'state' => $clean_state,
            'site_url' => $site_url,
            'rest_url' => $rest_base,
            'bearer_token' => $generated['token'],
            'webhook_secret' => $webhook_secret,
            'plugin_version' => ANCHORGENIUS_BRIDGE_VERSION,
        ];

        $body = wp_json_encode($payload);

        if (! is_string($body) || $body === '') {
            self::rollback_credential_snapshot($snapshot);

            return self::error('encode_failed', 'Could not encode handshake request.');
        }

        $response = wp_safe_remote_post(
            $endpoint,
            [
                'timeout' => 15,
                'redirection' => 0,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'body' => $body,
            ]
        );

        if (is_wp_error($response)) {
            self::rollback_credential_snapshot($snapshot);

            return self::error('handshake_request_failed', 'Could not reach AnchorGenius to complete the connection.');
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $raw_body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($raw_body, true);

        if ($status_code !== 200 || ! is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            self::rollback_credential_snapshot($snapshot);

            return self::error('handshake_rejected', 'AnchorGenius rejected the connection handshake. Please try again.');
        }

        $raw_integration_id = $decoded['integration_id'] ?? null;
        $valid_id = (is_int($raw_integration_id) && $raw_integration_id > 0)
            || (is_string($raw_integration_id) && ctype_digit(trim($raw_integration_id)) && (int) $raw_integration_id > 0);
        $raw_webhook_url = isset($decoded['webhook_url']) && is_string($decoded['webhook_url'])
            ? trim($decoded['webhook_url'])
            : '';

        if (! $valid_id || ! AnchorGenius_Bridge_Webhook::is_valid_webhook_url($raw_webhook_url)) {
            self::rollback_credential_snapshot($snapshot);

            return self::error('invalid_handshake_response', 'AnchorGenius returned an incomplete or non-HTTPS integration response.');
        }

        $integration_id = (string) (int) $raw_integration_id;
        $webhook_url = esc_url_raw($raw_webhook_url);

        $insights_url = '';
        if (isset($decoded['insights_url']) && is_string($decoded['insights_url']) && trim($decoded['insights_url']) !== '') {
            $candidate_insights = trim($decoded['insights_url']);
            if (AnchorGenius_Bridge_Webhook::is_valid_webhook_url($candidate_insights)) {
                $insights_url = esc_url_raw($candidate_insights);
            }
        }

        $dashboard_url = '';
        if (isset($decoded['dashboard_url']) && is_string($decoded['dashboard_url']) && trim($decoded['dashboard_url']) !== '') {
            $candidate_dashboard = trim($decoded['dashboard_url']);
            if (AnchorGenius_Bridge_Webhook::is_valid_webhook_url($candidate_dashboard)) {
                $dashboard_url = esc_url_raw($candidate_dashboard);
            }
        }

        $raw_domain = '';
        if (isset($decoded['connected_domain']) && is_string($decoded['connected_domain'])) {
            $raw_domain = $decoded['connected_domain'];
        } elseif (isset($decoded['domain']) && is_string($decoded['domain'])) {
            $raw_domain = $decoded['domain'];
        } elseif ($site_url !== '') {
            $raw_domain = (string) wp_parse_url($site_url, PHP_URL_HOST);
        }
        $connected_domain = sanitize_text_field(trim($raw_domain));

        update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, $integration_id, false);
        update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, $webhook_url, false);
        update_option(self::OPTION_INSIGHTS_URL, $insights_url, false);
        update_option(self::OPTION_DASHBOARD_URL, $dashboard_url, false);
        update_option(self::OPTION_CONNECTED_DOMAIN, $connected_domain, false);

        if (get_option(self::OPTION_INSIGHTS_ENABLED, null) === null) {
            update_option(self::OPTION_INSIGHTS_ENABLED, '1', false);
        }

        return [
            'ok' => true,
            'integration_id' => $integration_id,
            'webhook_url' => $webhook_url,
            'insights_url' => $insights_url,
            'dashboard_url' => $dashboard_url,
            'connected_domain' => $connected_domain,
        ];
    }

    /**
     * Disconnects the local site by revoking the bearer token and clearing stored integration options.
     */
    public static function disconnect(): void
    {
        AnchorGenius_Bridge_Auth::revoke_token();
        delete_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID);
        delete_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL);
        delete_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET);
        delete_option(self::OPTION_DASHBOARD_URL);
        delete_option(self::OPTION_CONNECTED_DOMAIN);
        delete_option(self::OPTION_INSIGHTS_URL);
        delete_option(self::OPTION_INSIGHTS_ENABLED);
    }

    /**
     * Verifies local HTTPS transport, bearer token, service user permissions, and signed reachability
     * to AnchorGenius without exposing any secrets or mutating content.
     *
     * @return array{ok: bool, message: string, checks: array<string, mixed>}
     */
    public static function test_connection(): array
    {
        $issues = [];
        $https_ok = self::is_site_https_ready();
        $has_token = AnchorGenius_Bridge_Auth::has_token();
        $service_user_id = (int) get_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 0);
        $service_user_ok = $service_user_id > 0 && (! function_exists('user_can') || user_can($service_user_id, 'edit_posts'));
        $webhook_url = trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, ''));
        $integration_id = AnchorGenius_Bridge_Webhook::resolve_integration_id($webhook_url);
        $webhook_secret = trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, ''));
        $seo_plugin = AnchorGenius_Bridge_Seo_Meta::detect_active_plugin();

        if (! $https_ok) {
            $issues[] = 'HTTPS is not active on this site.';
        }

        if (! $has_token) {
            $issues[] = 'No bearer token is configured.';
        }

        if (! $service_user_ok) {
            $issues[] = 'Draft service user is missing or lacks edit_posts permission.';
        }

        if ($integration_id === '' || $webhook_url === '' || $webhook_secret === '') {
            $issues[] = 'Integration ID, webhook URL, or HMAC secret is incomplete.';
        }

        $remote_status = 'skipped';

        if ($issues === []) {
            $insights_url = AnchorGenius_Bridge_Insights::resolve_insights_url();

            if ($insights_url === '') {
                $issues[] = 'Could not resolve an HTTPS AnchorGenius insights endpoint.';
            } else {
                $home_url = function_exists('home_url') ? (string) home_url('/') : '';
                $body = wp_json_encode(['url' => $home_url]);

                if (! is_string($body) || $body === '') {
                    $issues[] = 'Could not encode connection test payload.';
                } else {
                    $timestamp = (string) time();
                    $delivery_id = AnchorGenius_Bridge_Webhook::generate_delivery_id();
                    $signature = AnchorGenius_Bridge_Webhook::sign_payload_v2(
                        $integration_id,
                        $body,
                        $webhook_secret,
                        $timestamp,
                        $delivery_id
                    );

                    $response = wp_safe_remote_post(
                        $insights_url,
                        [
                            'timeout' => 8,
                            'blocking' => true,
                            'redirection' => 0,
                            'headers' => [
                                'Content-Type' => 'application/json',
                                'Accept' => 'application/json',
                                'X-Webhook-Version' => '2',
                                'X-Webhook-Timestamp' => $timestamp,
                                'X-Webhook-Delivery' => $delivery_id,
                                'X-Webhook-Signature' => $signature,
                            ],
                            'body' => $body,
                        ]
                    );

                    if (is_wp_error($response)) {
                        $remote_status = 'unreachable';
                        $issues[] = 'Could not reach AnchorGenius over HTTPS (network error or timeout).';
                    } else {
                        $http_code = (int) wp_remote_retrieve_response_code($response);
                        $remote_status = (string) $http_code;

                        if ($http_code === 401 || $http_code === 403) {
                            $issues[] = 'AnchorGenius could not verify this site\'s credentials. Click Reconnect.';
                        } elseif ($http_code === 429) {
                            $remote_status = 'rate_limited';
                        } elseif ($http_code !== 200) {
                            $issues[] = sprintf('AnchorGenius returned HTTP %d during the connection check.', $http_code);
                        }
                    }
                }
            }
        }

        $checks = [
            'https' => $https_ok,
            'bearer_token' => $has_token,
            'service_user' => $service_user_ok,
            'integration_id' => $integration_id !== '',
            'seo_plugin' => $seo_plugin,
            'remote_status' => $remote_status,
        ];

        if ($issues !== []) {
            return [
                'ok' => false,
                'message' => 'Connection test failed: '.implode(' ', $issues),
                'checks' => $checks,
            ];
        }

        $seo_note = $seo_plugin !== 'none'
            ? sprintf('SEO plugin detected: %s.', $seo_plugin)
            : 'No supported SEO plugin detected (internal link drafts work; install Yoast SEO, Rank Math, SEOPress, or The SEO Framework for SEO metadata staging).';

        $remote_note = $remote_status === 'rate_limited'
            ? 'AnchorGenius is reachable (insights rate limit active; try again in a minute).'
            : 'Signed AnchorGenius API check succeeded (HTTP 200).';

        return [
            'ok' => true,
            'message' => sprintf(
                'Connection healthy: HTTPS, bearer token, and service user #%d verified. %s %s',
                $service_user_id,
                $remote_note,
                $seo_note
            ),
            'checks' => $checks,
        ];
    }

    /**
     * Returns a human-readable error message for a sanitized connect error code.
     */
    public static function describe_error(string $code): string
    {
        return match ($code) {
            'https_required' => __('HTTPS is required to connect this WordPress site to AnchorGenius. Enable SSL/HTTPS on your site and ensure your Site Address uses https:// before connecting.', 'anchorgenius-bridge'),
            'invalid_state', 'state_expired' => __('Connection session expired or was already used. Click Connect to AnchorGenius to start again.', 'anchorgenius-bridge'),
            'state_user_mismatch' => __('Connection must be completed by the same administrator who started it.', 'anchorgenius-bridge'),
            'handshake_request_failed' => __('Could not confirm the connection with AnchorGenius (network error or timeout). Check your AnchorGenius Integrations screen or click Connect to AnchorGenius again.', 'anchorgenius-bridge'),
            'handshake_rejected', 'invalid_handshake_response' => __('AnchorGenius could not verify the connection code. No credentials were saved.', 'anchorgenius-bridge'),
            'cancelled', 'access_denied' => __('Connection to AnchorGenius was cancelled.', 'anchorgenius-bridge'),
            default => __('Could not complete connection to AnchorGenius. Please try again or use Manual configuration below.', 'anchorgenius-bridge'),
        };
    }

    /**
     * Captures existing local credentials prior to a handshake attempt so failures roll back cleanly.
     *
     * @return array<string, mixed>
     */
    private static function capture_credential_snapshot(): array
    {
        return [
            'had_token' => AnchorGenius_Bridge_Auth::has_token(),
            'token_hash' => get_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_HASH, ''),
            'token_digest' => get_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_DIGEST, ''),
            'token_hint' => get_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_HINT, ''),
            'service_user_id' => (int) get_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 0),
            'webhook_secret' => get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, ''),
        ];
    }

    /**
     * Restores the pre-handshake credential snapshot (or revokes/clears newly generated secrets).
     *
     * @param  array<string, mixed>  $snapshot
     */
    private static function rollback_credential_snapshot(array $snapshot): void
    {
        if (! empty($snapshot['had_token'])) {
            update_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_HASH, $snapshot['token_hash'], false);
            update_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_DIGEST, $snapshot['token_digest'], false);
            update_option(AnchorGenius_Bridge_Auth::OPTION_TOKEN_HINT, $snapshot['token_hint'], false);

            if ((int) ($snapshot['service_user_id'] ?? 0) > 0) {
                update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, (int) $snapshot['service_user_id'], false);
            }
        } else {
            AnchorGenius_Bridge_Auth::revoke_token();

            if ((int) ($snapshot['service_user_id'] ?? 0) <= 0) {
                delete_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID);
            }
        }

        if (is_string($snapshot['webhook_secret'] ?? null) && $snapshot['webhook_secret'] !== '') {
            update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, $snapshot['webhook_secret'], false);
        } else {
            delete_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET);
        }
    }

    /**
     * @return array{ok: false, code: string, message: string}
     */
    private static function error(string $code, string $message): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'message' => $message,
        ];
    }
}
