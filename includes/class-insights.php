<?php

/**
 * On-demand in-editor Search Console and internal link insights for Gutenberg and Classic Editor.
 *
 * Makes zero external requests unless explicitly connected and enabled. Requests are signed with
 * the v2 integration-bound HMAC-SHA256 headers over wp_safe_remote_post() and cached per post for
 * 15 minutes in a WordPress transient.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Insights
{
    public const CACHE_TTL_SECONDS = 900;

    public const FAILURE_CACHE_TTL_SECONDS = 60;

    private const MAX_LIST_ITEMS = 10;

    /**
     * Hooks Gutenberg script enqueuing, Classic Editor meta box, and manual refresh handler.
     */
    public static function register(): void
    {
        if (! is_admin()) {
            return;
        }

        add_action('enqueue_block_editor_assets', [self::class, 'enqueue_block_editor_assets']);
        add_action('add_meta_boxes', [self::class, 'register_classic_meta_box']);
        add_action('admin_post_anchorgenius_refresh_insights', [self::class, 'handle_classic_refresh']);
    }

    /**
     * Returns true when insights are enabled and required signing credentials are configured.
     */
    public static function is_enabled(): bool
    {
        $enabled = (string) get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, '0');

        if ($enabled !== '1') {
            return false;
        }

        $secret = trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, ''));

        if ($secret === '') {
            return false;
        }

        $integration_id = self::resolve_integration_id();

        if ($integration_id === '') {
            return false;
        }

        return self::resolve_insights_url() !== '';
    }

    /**
     * Returns the per-post transient cache key.
     */
    public static function cache_key(int $post_id): string
    {
        return 'anchorgenius_insights_'.$post_id;
    }

    /**
     * Returns the per-post transient key used to cache short-lived remote failure responses.
     */
    public static function failure_cache_key(int $post_id): string
    {
        return 'anchorgenius_insights_err_'.$post_id;
    }

    /**
     * Resolves and validates the HTTPS page-insights endpoint URL.
     */
    public static function resolve_insights_url(): string
    {
        $saved = trim((string) get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_URL, ''));

        if ($saved !== '' && AnchorGenius_Bridge_Webhook::is_valid_webhook_url($saved)) {
            return esc_url_raw($saved);
        }

        $integration_id = self::resolve_integration_id();

        if ($integration_id === '') {
            return '';
        }

        $derived = AnchorGenius_Bridge_Connect::api_origin()
            .'/api/v1/integrations/wordpress/'
            .$integration_id
            .'/page-insights';

        return AnchorGenius_Bridge_Webhook::is_valid_webhook_url($derived)
            ? esc_url_raw($derived)
            : '';
    }

    /**
     * Fetches Search Console and internal link insights for an eligible published post.
     *
     * Never throws or breaks the editor if AnchorGenius is offline or unconfigured.
     *
     * @return array<string, mixed>
     */
    public static function fetch_for_post(WP_Post $post, bool $force_refresh = false): array
    {
        if (! self::is_enabled()) {
            return [
                'ok' => false,
                'configured' => false,
                'code' => 'not_configured',
                'message' => 'Connect to AnchorGenius and enable editor insights to view Search Console and link data.',
            ];
        }

        if (! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return [
                'ok' => false,
                'configured' => true,
                'code' => 'post_not_eligible',
                'message' => 'Search Console and link insights are available for eligible published posts.',
            ];
        }

        $cache_key = self::cache_key((int) $post->ID);
        $failure_key = self::failure_cache_key((int) $post->ID);

        if (! $force_refresh) {
            $cached = get_transient($cache_key);
            if (is_array($cached) && ! empty($cached['ok'])) {
                $cached['cached'] = true;

                return $cached;
            }

            $cached_failure = get_transient($failure_key);
            if (is_array($cached_failure) && array_key_exists('ok', $cached_failure) && $cached_failure['ok'] === false) {
                $cached_failure['cached'] = true;

                return $cached_failure;
            }
        }

        $endpoint = self::resolve_insights_url();
        $integration_id = self::resolve_integration_id();
        $secret = trim((string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, ''));

        if ($endpoint === '' || $integration_id === '' || $secret === '') {
            return [
                'ok' => false,
                'configured' => false,
                'code' => 'not_configured',
                'message' => 'AnchorGenius insights endpoint or HMAC secret is not configured.',
            ];
        }

        $permalink = (string) get_permalink($post->ID);
        $body = wp_json_encode(['url' => $permalink]);

        if (! is_string($body) || $body === '') {
            return [
                'ok' => false,
                'configured' => true,
                'code' => 'encode_failed',
                'message' => 'Could not encode insights request.',
            ];
        }

        $timestamp = (string) time();
        $delivery_id = AnchorGenius_Bridge_Webhook::generate_delivery_id();
        $signature = AnchorGenius_Bridge_Webhook::sign_payload_v2(
            $integration_id,
            $body,
            $secret,
            $timestamp,
            $delivery_id
        );

        $response = wp_safe_remote_post(
            $endpoint,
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
            $error_payload = [
                'ok' => false,
                'configured' => true,
                'cached' => false,
                'code' => 'request_failed',
                'message' => 'Could not reach AnchorGenius right now. Try refreshing in a moment.',
            ];
            set_transient($failure_key, $error_payload, self::FAILURE_CACHE_TTL_SECONDS);

            return $error_payload;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $raw_body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($raw_body, true);

        if ($status_code !== 200 || ! is_array($decoded)) {
            $error_code = match ($status_code) {
                401 => 'unauthorized',
                429 => 'rate_limited',
                default => 'http_error',
            };
            $error_message = match ($status_code) {
                401 => 'AnchorGenius could not verify this site\'s credentials. Open AnchorGenius -> Settings and click Reconnect.',
                429 => 'Insights rate limit reached. Try refreshing in a minute.',
                default => 'AnchorGenius insights returned an unexpected response.',
            };
            $error_payload = [
                'ok' => false,
                'configured' => true,
                'cached' => false,
                'code' => $error_code,
                'status' => $status_code,
                'message' => $error_message,
            ];
            set_transient($failure_key, $error_payload, self::FAILURE_CACHE_TTL_SECONDS);

            return $error_payload;
        }

        $normalized = self::normalize_payload($decoded, (int) $post->ID);
        delete_transient($failure_key);
        set_transient($cache_key, $normalized, self::CACHE_TTL_SECONDS);

        return $normalized;
    }

    /**
     * Enqueues the plain vanilla JS Gutenberg sidebar panel for allowed post types when enabled.
     */
    public static function enqueue_block_editor_assets(): void
    {
        if (! current_user_can('edit_posts') || ! self::is_enabled()) {
            return;
        }

        if (function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if (! $screen || ! isset($screen->post_type) || ! AnchorGenius_Bridge_Auth::is_post_type_allowed((string) $screen->post_type)) {
                return;
            }
        }

        wp_enqueue_script(
            'anchorgenius-editor-insights',
            plugins_url('assets/js/editor-insights.js', ANCHORGENIUS_BRIDGE_FILE),
            ['wp-plugins', 'wp-editor', 'wp-element', 'wp-data', 'wp-components', 'wp-api-fetch'],
            ANCHORGENIUS_BRIDGE_VERSION,
            true
        );

        wp_localize_script(
            'anchorgenius-editor-insights',
            'anchorgeniusInsightsConfig',
            [
                'proposalsUrl' => admin_url('admin.php?page=anchorgenius-proposals'),
                'dashboardUrl' => (string) get_option(AnchorGenius_Bridge_Connect::OPTION_DASHBOARD_URL, ''),
            ]
        );
    }

    /**
     * Registers the Classic Editor back-compat meta box (hidden in Gutenberg where the sidebar renders).
     */
    public static function register_classic_meta_box(): void
    {
        if (! current_user_can('edit_posts') || ! self::is_enabled()) {
            return;
        }

        foreach (AnchorGenius_Bridge_Auth::allowed_post_types() as $post_type) {
            add_meta_box(
                'anchorgenius-bridge-insights',
                __('AnchorGenius Search Insights', 'anchorgenius-bridge'),
                [self::class, 'render_classic_meta_box'],
                $post_type,
                'side',
                'default',
                ['__back_compat_meta_box' => true]
            );
        }
    }

    /**
     * Renders the Classic Editor Search Insights meta box from cached transient data
     * plus an explicit click-to-load/refresh link so opening the editor stays fast.
     */
    public static function render_classic_meta_box(WP_Post $post): void
    {
        if (! current_user_can('edit_post', $post->ID)) {
            return;
        }

        if (! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            echo '<p>'.esc_html__('Publish this post to load Search Console and internal link insights from AnchorGenius.', 'anchorgenius-bridge').'</p>';

            return;
        }

        $refresh_url = wp_nonce_url(
            add_query_arg(
                [
                    'action' => 'anchorgenius_refresh_insights',
                    'post_id' => (int) $post->ID,
                ],
                admin_url('admin-post.php')
            ),
            'anchorgenius_refresh_insights_'.(int) $post->ID
        );

        $cached = get_transient(self::cache_key((int) $post->ID));

        if (! is_array($cached) || empty($cached['ok'])) {
            echo '<p>'.esc_html__('Insights are loaded on demand and cached for 15 minutes.', 'anchorgenius-bridge').'</p>';
            echo '<p><a href="'.esc_url($refresh_url).'" class="button button-secondary">'.esc_html__('Load Search Insights', 'anchorgenius-bridge').'</a></p>';

            return;
        }

        if (empty($cached['matched'])) {
            echo '<p>'.esc_html__('This URL has not been synced in AnchorGenius yet.', 'anchorgenius-bridge').'</p>';
        } else {
            $gsc = is_array($cached['gsc'] ?? null) ? $cached['gsc'] : [];
            $links = is_array($cached['internal_links'] ?? null) ? $cached['internal_links'] : [];
            $competing = is_array($cached['competing_pages'] ?? null) ? $cached['competing_pages'] : [];

            echo '<p><strong>'.esc_html__('Search Console (28d)', 'anchorgenius-bridge').'</strong></p>';
            echo '<ul style="margin:0 0 10px 16px;list-style:disc;">';
            echo '<li>'.esc_html(sprintf(
                /* translators: %d: Search Console click count over 28 days. */
                __('Clicks: %d', 'anchorgenius-bridge'),
                (int) ($gsc['clicks'] ?? 0)
            )).'</li>';
            echo '<li>'.esc_html(sprintf(
                /* translators: %d: Search Console impression count over 28 days. */
                __('Impressions: %d', 'anchorgenius-bridge'),
                (int) ($gsc['impressions'] ?? 0)
            )).'</li>';
            echo '<li>'.esc_html(sprintf(
                /* translators: %.1f: Search Console click-through rate percentage. */
                __('CTR: %.1f%%', 'anchorgenius-bridge'),
                ((float) ($gsc['ctr'] ?? 0)) * 100
            )).'</li>';
            $avg_position = isset($gsc['position']) && is_numeric($gsc['position']) && (float) $gsc['position'] > 0
                ? sprintf('%.1f', (float) $gsc['position'])
                : '-';
            echo '<li>'.esc_html(sprintf(
                /* translators: %s: Search Console average ranking position or dash when unavailable. */
                __('Avg position: %s', 'anchorgenius-bridge'),
                $avg_position
            )).'</li>';
            echo '</ul>';

            $top_queries = is_array($gsc['top_queries'] ?? null) ? $gsc['top_queries'] : [];
            if ($top_queries !== []) {
                echo '<p><strong>'.esc_html__('Top Queries', 'anchorgenius-bridge').'</strong></p>';
                echo '<ul style="margin:0 0 10px 16px;list-style:disc;">';
                foreach (array_slice($top_queries, 0, 5) as $q) {
                    if (! is_array($q) || empty($q['query'])) {
                        continue;
                    }
                    echo '<li>'.esc_html((string) $q['query']).' <span class="description">('.esc_html((string) (int) ($q['clicks'] ?? 0)).' / '.esc_html((string) (int) ($q['impressions'] ?? 0)).')</span></li>';
                }
                echo '</ul>';
            }

            if ($competing !== []) {
                echo '<p><strong>'.esc_html__('Competing Pages', 'anchorgenius-bridge').'</strong></p>';
                echo '<ul style="margin:0 0 10px 16px;list-style:disc;">';
                foreach (array_slice($competing, 0, 3) as $comp) {
                    if (! is_array($comp)) {
                        continue;
                    }
                    $label = ! empty($comp['title']) ? (string) $comp['title'] : (string) ($comp['url'] ?? '');
                    if ($label === '') {
                        continue;
                    }
                    $query_note = ! empty($comp['query']) ? ' ('.(string) $comp['query'].')' : '';
                    echo '<li>'.esc_html($label.$query_note).'</li>';
                }
                echo '</ul>';
            }

            echo '<p><strong>'.esc_html__('Internal Links', 'anchorgenius-bridge').'</strong></p>';
            echo '<p>'.esc_html(sprintf(
                /* translators: 1: incoming link count, 2: outgoing link count. */
                __('Incoming: %1$d | Outgoing: %2$d', 'anchorgenius-bridge'),
                (int) ($links['incoming_count'] ?? 0),
                (int) ($links['outgoing_count'] ?? 0)
            )).'</p>';

            $suggestions = is_array($links['suggestions'] ?? null) ? $links['suggestions'] : [];
            if ($suggestions !== []) {
                echo '<ul style="margin:0 0 10px 16px;list-style:disc;">';
                foreach (array_slice($suggestions, 0, 3) as $sug) {
                    if (! is_array($sug)) {
                        continue;
                    }
                    $anchor = (string) ($sug['anchor_text'] ?? '');
                    $target = (string) ($sug['target_url'] ?? ($sug['source_url'] ?? ''));
                    if ($anchor !== '' || $target !== '') {
                        echo '<li><code>'.esc_html($anchor !== '' ? $anchor : $target).'</code></li>';
                    }
                }
                echo '</ul>';
            }
        }

        echo '<p>';
        echo '<a href="'.esc_url($refresh_url).'" class="button button-secondary">'.esc_html__('Refresh Insights', 'anchorgenius-bridge').'</a>';

        $dashboard_url = isset($cached['dashboard_url']) && is_string($cached['dashboard_url']) ? $cached['dashboard_url'] : '';
        if ($dashboard_url !== '') {
            echo ' <a href="'.esc_url($dashboard_url).'" target="_blank" rel="noopener noreferrer" class="button button-link">'.esc_html__('Open in AnchorGenius', 'anchorgenius-bridge').'</a>';
        }
        echo '</p>';
    }

    /**
     * Handles the Classic Editor explicit click-to-load/refresh action.
     */
    public static function handle_classic_refresh(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- ID is needed to check the per-post nonce on the next line.
        $post_id = isset($_GET['post_id']) ? absint(wp_unslash($_GET['post_id'])) : 0;

        if ($post_id <= 0) {
            wp_die(esc_html__('Invalid post ID.', 'anchorgenius-bridge'), 400);
        }

        check_admin_referer('anchorgenius_refresh_insights_'.$post_id);

        if (! current_user_can('edit_post', $post_id)) {
            wp_die(esc_html__('You do not have permission to view insights for this post.', 'anchorgenius-bridge'), 403);
        }

        $post = get_post($post_id);

        if ($post instanceof WP_Post) {
            self::fetch_for_post($post, true);
        }

        wp_safe_redirect(
            add_query_arg(
                ['post' => $post_id, 'action' => 'edit'],
                admin_url('post.php')
            )
        );
        exit;
    }

    /**
     * Resolves the numeric integration ID from settings or webhook URL.
     */
    private static function resolve_integration_id(): string
    {
        return AnchorGenius_Bridge_Webhook::resolve_integration_id(
            (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, '')
        );
    }

    /**
     * Sanitizes and bounds the remote page-insights JSON payload.
     *
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private static function normalize_payload(array $decoded, int $post_id): array
    {
        $raw_gsc = is_array($decoded['gsc'] ?? null) ? $decoded['gsc'] : [];
        $top_queries = [];

        if (isset($raw_gsc['top_queries']) && is_array($raw_gsc['top_queries'])) {
            foreach (array_slice($raw_gsc['top_queries'], 0, self::MAX_LIST_ITEMS) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $query_text = sanitize_text_field((string) ($item['query'] ?? ''));
                if ($query_text === '') {
                    continue;
                }
                $top_queries[] = [
                    'query' => $query_text,
                    'clicks' => max(0, (int) ($item['clicks'] ?? 0)),
                    'impressions' => max(0, (int) ($item['impressions'] ?? 0)),
                    'ctr' => (float) ($item['ctr'] ?? 0.0),
                    'position' => isset($item['position']) && is_numeric($item['position']) ? (float) $item['position'] : null,
                ];
            }
        }

        $competing_pages = [];

        if (isset($decoded['competing_pages']) && is_array($decoded['competing_pages'])) {
            foreach (array_slice($decoded['competing_pages'], 0, self::MAX_LIST_ITEMS) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $url = isset($item['url']) && is_string($item['url']) ? esc_url_raw(trim($item['url'])) : '';
                $title = sanitize_text_field((string) ($item['title'] ?? ''));
                if ($url === '' && $title === '') {
                    continue;
                }
                $competing_pages[] = [
                    'url' => $url,
                    'title' => $title,
                    'query' => sanitize_text_field((string) ($item['query'] ?? '')),
                    'clicks' => max(0, (int) ($item['clicks'] ?? 0)),
                    'impressions' => max(0, (int) ($item['impressions'] ?? 0)),
                    'position' => isset($item['position']) && is_numeric($item['position']) ? (float) $item['position'] : null,
                ];
            }
        }

        $raw_links = is_array($decoded['internal_links'] ?? null) ? $decoded['internal_links'] : [];
        $suggestions = [];

        if (isset($raw_links['suggestions']) && is_array($raw_links['suggestions'])) {
            foreach (array_slice($raw_links['suggestions'], 0, self::MAX_LIST_ITEMS) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $suggestions[] = [
                    'direction' => sanitize_key((string) ($item['direction'] ?? 'outgoing')),
                    'anchor_text' => sanitize_text_field((string) ($item['anchor_text'] ?? '')),
                    'source_url' => isset($item['source_url']) && is_string($item['source_url']) ? esc_url_raw(trim($item['source_url'])) : '',
                    'target_url' => isset($item['target_url']) && is_string($item['target_url']) ? esc_url_raw(trim($item['target_url'])) : '',
                    'title' => sanitize_text_field((string) ($item['title'] ?? '')),
                    'reason' => sanitize_text_field((string) ($item['reason'] ?? '')),
                    'keyword' => sanitize_text_field((string) ($item['keyword'] ?? '')),
                    'score' => max(0, (int) ($item['score'] ?? 0)),
                ];
            }
        }

        $dashboard_url = '';
        $candidate_dashboard = isset($decoded['dashboard_url']) && is_string($decoded['dashboard_url'])
            ? trim($decoded['dashboard_url'])
            : (string) get_option(AnchorGenius_Bridge_Connect::OPTION_DASHBOARD_URL, '');

        if ($candidate_dashboard !== '' && AnchorGenius_Bridge_Webhook::is_valid_webhook_url($candidate_dashboard)) {
            $dashboard_url = esc_url_raw($candidate_dashboard);
        }

        return [
            'ok' => true,
            'configured' => true,
            'cached' => false,
            'post_id' => $post_id,
            'matched' => (bool) ($decoded['matched'] ?? false),
            'gsc' => [
                'clicks' => max(0, (int) ($raw_gsc['clicks'] ?? 0)),
                'impressions' => max(0, (int) ($raw_gsc['impressions'] ?? 0)),
                'ctr' => (float) ($raw_gsc['ctr'] ?? 0.0),
                'position' => isset($raw_gsc['position']) && is_numeric($raw_gsc['position']) ? (float) $raw_gsc['position'] : null,
                'period_days' => max(1, (int) ($raw_gsc['period_days'] ?? 28)),
                'top_queries' => $top_queries,
            ],
            'competing_pages' => $competing_pages,
            'internal_links' => [
                'incoming_count' => max(0, (int) ($raw_links['incoming_count'] ?? 0)),
                'outgoing_count' => max(0, (int) ($raw_links['outgoing_count'] ?? 0)),
                'suggestions' => $suggestions,
            ],
            'dashboard_url' => $dashboard_url,
            'fetched_at' => gmdate('c'),
        ];
    }
}
