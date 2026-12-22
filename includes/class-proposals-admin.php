<?php

/**
 * Central wp-admin "AnchorGenius -> SEO Proposals" Inbox and Posts List "SEO Proposals" column.
 *
 * Lists pending linked SEO draft copies (with upfront human-edit conflict badges) and staged SEO
 * metadata across all allowed post types, with one-click Apply and Dismiss actions protected by
 * per-post nonces and object-level edit_post capability checks.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Proposals_Admin
{
    public const MENU_SLUG = 'anchorgenius-proposals';

    public const SETTINGS_SUBMENU_SLUG = 'anchorgenius-bridge-settings';

    public const COLUMN_KEY = 'anchorgenius_proposals';

    public const PER_PAGE = 25;

    private const QUERY_BATCH_SIZE = 100;

    private const MAX_QUERY_BATCHES = 20;

    /**
     * Per-request cache mapping source_post_id => pending draft count for the Posts list table.
     *
     * @var array<int, int>|null
     */
    private static ?array $draft_counts_cache = null;

    /**
     * Hooks admin menus, dismiss handlers, and Posts List columns.
     */
    public static function register(): void
    {
        if (! is_admin()) {
            return;
        }

        add_action('admin_menu', [self::class, 'register_menus']);
        add_action('admin_post_anchorgenius_dismiss_draft', [self::class, 'handle_dismiss_draft']);
        add_action('admin_post_anchorgenius_dismiss_meta', [self::class, 'handle_dismiss_meta']);
        add_action('admin_init', [self::class, 'register_list_columns']);
    }

    /**
     * Registers the top-level AnchorGenius wp-admin menu with SEO Proposals and Settings submenus.
     */
    public static function register_menus(): void
    {
        add_menu_page(
            __('AnchorGenius SEO Proposals', 'anchorgenius-bridge'),
            __('AnchorGenius', 'anchorgenius-bridge'),
            'edit_posts',
            self::MENU_SLUG,
            [self::class, 'render_inbox_page'],
            'dashicons-admin-links',
            30
        );

        add_submenu_page(
            self::MENU_SLUG,
            __('SEO Proposals', 'anchorgenius-bridge'),
            __('SEO Proposals', 'anchorgenius-bridge'),
            'edit_posts',
            self::MENU_SLUG,
            [self::class, 'render_inbox_page']
        );

        add_submenu_page(
            self::MENU_SLUG,
            __('AnchorGenius Bridge Settings', 'anchorgenius-bridge'),
            __('Settings', 'anchorgenius-bridge'),
            'manage_options',
            self::SETTINGS_SUBMENU_SLUG,
            'anchorgenius_bridge_render_settings_page'
        );
    }

    /**
     * Registers the lightweight SEO Proposals column for every allowed post type.
     */
    public static function register_list_columns(): void
    {
        if (! function_exists('add_filter')) {
            return;
        }

        foreach (AnchorGenius_Bridge_Auth::allowed_post_types() as $post_type) {
            add_filter("manage_{$post_type}_posts_columns", [self::class, 'add_proposals_column']);
            add_action("manage_{$post_type}_posts_custom_column", [self::class, 'render_proposals_column'], 10, 2);
        }
    }

    /**
     * Adds the SEO Proposals column header.
     *
     * @param  array<string, string>  $columns
     * @return array<string, string>
     */
    public static function add_proposals_column(array $columns): array
    {
        $columns[self::COLUMN_KEY] = __('SEO Proposals', 'anchorgenius-bridge');

        return $columns;
    }

    /**
     * Renders the compact SEO Proposals badge(s) for a row in the Posts List table.
     */
    public static function render_proposals_column(string $column_name, int $post_id): void
    {
        if ($column_name !== self::COLUMN_KEY) {
            return;
        }

        $inbox_url = admin_url('admin.php?page='.self::MENU_SLUG);
        $post = get_post($post_id);
        $badges = [];

        if ($post instanceof WP_Post) {
            $source_id = (int) get_post_meta($post_id, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, true);

            if ($source_id > 0 && in_array((string) $post->post_status, ['draft', 'pending'], true)) {
                $badges[] = [
                    'label' => __('Linked SEO Draft', 'anchorgenius-bridge'),
                    'bg' => '#e7f5ff',
                    'color' => '#1d4ed8',
                ];
            } else {
                $draft_counts = self::get_pending_draft_counts_by_source();
                $draft_count = $draft_counts[$post_id] ?? 0;

                if ($draft_count > 0) {
                    $badges[] = [
                        'label' => sprintf(
                            /* translators: %d: number of pending link drafts. */
                            _n('%d Link Draft', '%d Link Drafts', $draft_count, 'anchorgenius-bridge'),
                            $draft_count
                        ),
                        'bg' => '#e7f5ff',
                        'color' => '#1d4ed8',
                    ];
                }

                $staged = get_post_meta($post_id, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true);

                if (is_array($staged) && (! empty($staged['meta_title']) || ! empty($staged['meta_description']))) {
                    $badges[] = [
                        'label' => __('Staged SEO Meta', 'anchorgenius-bridge'),
                        'bg' => '#fef3c7',
                        'color' => '#92400e',
                    ];
                }
            }
        }

        if ($badges === []) {
            echo '<span aria-hidden="true">-</span>';

            return;
        }

        foreach ($badges as $badge) {
            echo '<a href="'.esc_url($inbox_url).'" style="display:inline-block;margin:0 4px 4px 0;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;text-decoration:none;background:'.esc_attr($badge['bg']).';color:'.esc_attr($badge['color']).';">';
            echo esc_html($badge['label']);
            echo '</a>';
        }
    }

    /**
     * Resets the per-request column draft-count cache (primarily for unit tests).
     */
    public static function reset_column_cache(): void
    {
        self::$draft_counts_cache = null;
    }

    /**
     * Returns whether a linked SEO draft copy currently conflicts with the live source post revision.
     */
    public static function has_draft_conflict(WP_Post $draft, WP_Post $source): bool
    {
        $spec = get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_PATCH_SPEC, true);

        if (! is_array($spec)) {
            return true;
        }

        $base_revision = isset($spec['source_revision']) && is_string($spec['source_revision'])
            ? $spec['source_revision']
            : '';

        if ($base_revision === '') {
            return true;
        }

        $live_revision = AnchorGenius_Bridge_Block_Patcher::compute_revision((string) $source->post_content);

        if (hash_equals($base_revision, $live_revision)) {
            return false;
        }

        $last_applied = (string) get_post_meta($source->ID, AnchorGenius_Bridge_Block_Patcher::META_LAST_APPLIED_REVISION, true);

        if ($last_applied !== '' && hash_equals($last_applied, $live_revision)) {
            return false;
        }

        return true;
    }

    /**
     * Lists pending linked SEO draft copies the current user has permission to edit (both draft and source).
     *
     * Batch-loads all referenced source posts in a single query to avoid N+1 database lookups.
     *
     * @return list<array<string, mixed>>
     */
    public static function get_pending_link_drafts(): array
    {
        if (! function_exists('get_posts') || ! function_exists('current_user_can')) {
            return [];
        }

        $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();

        if ($allowed_types === []) {
            return [];
        }

        $drafts = self::fetch_posts_in_batches([
            'post_type' => $allowed_types,
            'post_status' => ['draft', 'pending'],
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin inbox query for pending linked drafts.
            'meta_key' => AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST,
            'orderby' => 'modified',
            'order' => 'DESC',
            'no_found_rows' => true,
            'update_post_term_cache' => false,
        ]);

        $draft_entries = [];
        $source_id_map = [];

        foreach ($drafts as $draft) {
            if (! $draft instanceof WP_Post) {
                continue;
            }

            $source_id = (int) get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, true);

            if ($source_id <= 0) {
                continue;
            }

            $draft_entries[] = [
                'draft' => $draft,
                'source_id' => $source_id,
            ];
            $source_id_map[$source_id] = $source_id;
        }

        $sources_by_id = [];

        if ($source_id_map !== []) {
            $source_ids = array_values($source_id_map);
            $loaded_sources = get_posts([
                'post__in' => $source_ids,
                'post_type' => 'any',
                'post_status' => 'any',
                'posts_per_page' => count($source_ids),
                'no_found_rows' => true,
                'update_post_term_cache' => false,
            ]);

            if (is_array($loaded_sources)) {
                foreach ($loaded_sources as $loaded_source) {
                    if ($loaded_source instanceof WP_Post) {
                        $sources_by_id[(int) $loaded_source->ID] = $loaded_source;
                    }
                }
            }
        }

        $items = [];

        foreach ($draft_entries as $entry) {
            /** @var WP_Post $draft */
            $draft = $entry['draft'];
            $source_id = (int) $entry['source_id'];
            $source = $sources_by_id[$source_id] ?? get_post($source_id);

            if (! $source instanceof WP_Post) {
                continue;
            }

            if (! current_user_can('edit_post', $draft->ID) || ! current_user_can('edit_post', $source->ID)) {
                continue;
            }

            $diff = get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_DIFF, true);
            $diff_arr = is_array($diff) ? $diff : [];
            $op = isset($diff_arr['operation']) && is_string($diff_arr['operation'])
                ? sanitize_key($diff_arr['operation'])
                : 'insert';

            $items[] = [
                'draft_id' => (int) $draft->ID,
                'draft_title' => (string) $draft->post_title,
                'draft_edit_url' => (string) get_edit_post_link($draft->ID, 'raw'),
                'source_id' => (int) $source->ID,
                'source_title' => (string) $source->post_title,
                'source_edit_url' => (string) get_edit_post_link($source->ID, 'raw'),
                'source_eligible' => AnchorGenius_Bridge_Auth::is_post_eligible($source),
                'post_type' => (string) $source->post_type,
                'operation' => $op,
                'before_excerpt' => isset($diff_arr['before_excerpt']) && is_string($diff_arr['before_excerpt']) ? $diff_arr['before_excerpt'] : '',
                'after_excerpt' => isset($diff_arr['after_excerpt']) && is_string($diff_arr['after_excerpt']) ? $diff_arr['after_excerpt'] : '',
                'has_conflict' => self::has_draft_conflict($draft, $source),
                'patch_id' => (string) get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_PATCH_ID, true),
                'modified_gmt' => (string) $draft->post_modified_gmt,
            ];
        }

        return $items;
    }

    /**
     * Lists published posts with pending staged SEO metadata that the current user can edit.
     *
     * @return list<array<string, mixed>>
     */
    public static function get_pending_staged_meta(): array
    {
        if (! function_exists('get_posts') || ! function_exists('current_user_can')) {
            return [];
        }

        $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();

        if ($allowed_types === []) {
            return [];
        }

        $posts = self::fetch_posts_in_batches([
            'post_type' => $allowed_types,
            'post_status' => 'publish',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin inbox query for posts with staged SEO metadata.
            'meta_key' => AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO,
            'orderby' => 'modified',
            'order' => 'DESC',
            'no_found_rows' => true,
            'update_post_term_cache' => false,
        ]);

        $active_plugin = AnchorGenius_Bridge_Seo_Meta::detect_active_plugin();
        $items = [];

        foreach ($posts as $post) {
            if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
                continue;
            }

            if (! current_user_can('edit_post', $post->ID)) {
                continue;
            }

            $staged = get_post_meta($post->ID, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true);

            if (! is_array($staged)) {
                continue;
            }

            $meta_title = isset($staged['meta_title']) && is_string($staged['meta_title']) ? trim($staged['meta_title']) : '';
            $meta_desc = isset($staged['meta_description']) && is_string($staged['meta_description']) ? trim($staged['meta_description']) : '';

            if ($meta_title === '' && $meta_desc === '') {
                continue;
            }

            $plugin = $active_plugin !== 'none'
                ? $active_plugin
                : (isset($staged['seo_plugin']) && is_string($staged['seo_plugin']) && $staged['seo_plugin'] !== ''
                    ? sanitize_key($staged['seo_plugin'])
                    : 'none');
            $current_raw = AnchorGenius_Bridge_Seo_Meta::read_raw_post_meta((int) $post->ID, $active_plugin);
            $has_conflict = AnchorGenius_Bridge_Seo_Meta::has_staged_meta_conflict((int) $post->ID, $staged, $active_plugin);

            $items[] = [
                'post_id' => (int) $post->ID,
                'post_title' => (string) $post->post_title,
                'post_edit_url' => (string) get_edit_post_link($post->ID, 'raw'),
                'post_type' => (string) $post->post_type,
                'seo_plugin' => $plugin,
                'seo_plugin_supported' => $active_plugin !== 'none',
                'current_title' => $current_raw['title'],
                'current_description' => $current_raw['meta_description'],
                'meta_title' => $meta_title,
                'meta_description' => $meta_desc,
                'has_conflict' => $has_conflict,
                'staged_at' => isset($staged['staged_at']) && is_string($staged['staged_at']) ? $staged['staged_at'] : '',
            ];
        }

        return $items;
    }

    /**
     * Dismisses (deletes) a linked SEO draft copy after verifying bridge linkage and edit_post permissions.
     *
     * @return array<string, mixed>
     */
    public static function dismiss_link_draft(int $draft_post_id): array
    {
        $draft = get_post($draft_post_id);

        if (! $draft instanceof WP_Post || ! in_array((string) $draft->post_status, ['draft', 'pending'], true)) {
            return [
                'ok' => false,
                'code' => 'draft_not_found',
                'message' => 'Linked SEO draft was not found.',
            ];
        }

        $source_id = (int) get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, true);

        if ($source_id <= 0) {
            return [
                'ok' => false,
                'code' => 'not_a_bridge_draft',
                'message' => 'Post is not a linked AnchorGenius draft.',
            ];
        }

        if (! function_exists('current_user_can') || ! current_user_can('edit_post', $draft->ID)) {
            return [
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'You do not have permission to dismiss this draft.',
            ];
        }

        $source = get_post($source_id);

        if ($source instanceof WP_Post && ! current_user_can('edit_post', $source->ID)) {
            return [
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'You do not have permission to edit the original post for this draft.',
            ];
        }

        $patch_id = (string) get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_PATCH_ID, true);

        if (function_exists('wp_delete_post')) {
            wp_delete_post($draft->ID, true);
        }

        self::reset_column_cache();

        if ($source instanceof WP_Post) {
            AnchorGenius_Bridge_Auth::record_audit(
                (int) $source->ID,
                'link_dismissed',
                [
                    'draft_id' => (int) $draft->ID,
                    'patch_id' => $patch_id,
                    'summary' => sprintf('Dismissed SEO draft #%d', $draft->ID),
                ]
            );
        }

        return [
            'ok' => true,
            'deleted_draft_id' => (int) $draft->ID,
            'source_id' => $source_id,
        ];
    }

    /**
     * Dismisses (clears) staged SEO metadata from a post after verifying edit_post permission.
     *
     * @return array<string, mixed>
     */
    public static function dismiss_staged_meta(int $post_id): array
    {
        $post = get_post($post_id);

        if (! $post instanceof WP_Post) {
            return [
                'ok' => false,
                'code' => 'post_not_found',
                'message' => 'Post was not found.',
            ];
        }

        if (! function_exists('current_user_can') || ! current_user_can('edit_post', $post->ID)) {
            return [
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'You do not have permission to dismiss staged SEO metadata on this post.',
            ];
        }

        $staged = get_post_meta($post->ID, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true);

        if (! is_array($staged) || (empty($staged['meta_title']) && empty($staged['meta_description']))) {
            return [
                'ok' => false,
                'code' => 'no_staged_meta',
                'message' => 'No staged SEO metadata is pending on this post.',
            ];
        }

        if (function_exists('delete_post_meta')) {
            delete_post_meta($post->ID, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO);
        } else {
            update_post_meta($post->ID, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, '');
        }

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $post->ID,
            'meta_dismissed',
            [
                'draft_id' => 0,
                'patch_id' => isset($staged['patch_id']) && is_string($staged['patch_id']) ? $staged['patch_id'] : '',
                'summary' => 'Dismissed staged SEO metadata',
            ]
        );

        return [
            'ok' => true,
            'post_id' => (int) $post->ID,
        ];
    }

    /**
     * Handles POST admin-post.php?action=anchorgenius_dismiss_draft.
     */
    public static function handle_dismiss_draft(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ID is required to verify the per-post nonce on the next line.
        $draft_id = isset($_POST['draft_post_id']) ? absint(wp_unslash($_POST['draft_post_id'])) : 0;

        if ($draft_id <= 0) {
            wp_die(esc_html__('Invalid draft post ID.', 'anchorgenius-bridge'), 400);
        }

        check_admin_referer('anchorgenius_dismiss_draft_'.$draft_id, 'anchorgenius_dismiss_nonce');

        $result = self::dismiss_link_draft($draft_id);
        $args = ! empty($result['ok'])
            ? ['page' => self::MENU_SLUG, 'anchorgenius_dismissed' => 'draft']
            : ['page' => self::MENU_SLUG, 'anchorgenius_error' => sanitize_key((string) ($result['code'] ?? 'dismiss_failed'))];

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Handles POST admin-post.php?action=anchorgenius_dismiss_meta.
     */
    public static function handle_dismiss_meta(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ID is required to verify the per-post nonce on the next line.
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;

        if ($post_id <= 0) {
            wp_die(esc_html__('Invalid post ID.', 'anchorgenius-bridge'), 400);
        }

        check_admin_referer('anchorgenius_dismiss_meta_'.$post_id, 'anchorgenius_dismiss_meta_nonce');

        $result = self::dismiss_staged_meta($post_id);
        $args = ! empty($result['ok'])
            ? ['page' => self::MENU_SLUG, 'anchorgenius_dismissed' => 'meta']
            : ['page' => self::MENU_SLUG, 'anchorgenius_error' => sanitize_key((string) ($result['code'] ?? 'dismiss_failed'))];

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Renders the central SEO Proposals Inbox wp-admin page with 25-per-page pagination.
     */
    public static function render_inbox_page(): void
    {
        if (! current_user_can('edit_posts')) {
            wp_die(esc_html__('You do not have permission to view AnchorGenius SEO Proposals.', 'anchorgenius-bridge'), 403);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination query args.
        $requested_draft_page = isset($_GET['ag_page']) ? max(1, absint(wp_unslash($_GET['ag_page']))) : 1;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination query args.
        $requested_meta_page = isset($_GET['ag_meta_page']) ? max(1, absint(wp_unslash($_GET['ag_meta_page']))) : $requested_draft_page;

        $link_drafts = self::get_pending_link_drafts();
        $staged_meta = self::get_pending_staged_meta();
        $admin_post_url = admin_url('admin-post.php');

        $draft_page_data = self::paginate_items($link_drafts, $requested_draft_page, self::PER_PAGE);
        $meta_page_data = self::paginate_items($staged_meta, $requested_meta_page, self::PER_PAGE);

        echo '<div class="wrap">';
        echo '<h1>'.esc_html__('AnchorGenius SEO Proposals', 'anchorgenius-bridge').'</h1>';
        echo '<p>'.esc_html__('Review and apply staged internal link drafts and SEO metadata proposals from one place. Live posts change only when you click Apply.', 'anchorgenius-bridge').'</p>';

        if (current_user_can('manage_options') && ! AnchorGenius_Bridge_Connect::is_connected()) {
            $settings_url = admin_url('admin.php?page='.self::SETTINGS_SUBMENU_SLUG);
            echo '<div class="notice notice-info"><p>'.esc_html__('Your site is not connected to AnchorGenius yet.', 'anchorgenius-bridge').' <a href="'.esc_url($settings_url).'">'.esc_html__('Open Settings to connect in one click.', 'anchorgenius-bridge').'</a></p></div>';
        }

        echo '<h2>'.esc_html(sprintf(
            /* translators: %d: total count of pending linked SEO draft copies the current user can edit. */
            __('Pending Internal Link Drafts (%d)', 'anchorgenius-bridge'),
            $draft_page_data['total']
        )).'</h2>';

        if ($draft_page_data['items'] === []) {
            echo '<p>'.esc_html__('No pending internal link drafts right now.', 'anchorgenius-bridge').'</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr>';
            echo '<th>'.esc_html__('Original Post', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Operation', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Proposed Diff', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Status', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Actions', 'anchorgenius-bridge').'</th>';
            echo '</tr></thead><tbody>';

            foreach ($draft_page_data['items'] as $item) {
                $draft_id = (int) $item['draft_id'];
                $has_conflict = ! empty($item['has_conflict']);
                $source_eligible = ! empty($item['source_eligible']);

                echo '<tr>';
                echo '<td>';
                echo '<strong><a href="'.esc_url((string) $item['source_edit_url']).'">'.esc_html((string) $item['source_title']).'</a></strong>';
                echo '<br /><span class="description">'.esc_html((string) $item['post_type']).' #'.esc_html((string) (int) $item['source_id']).'</span>';
                if ((string) $item['draft_edit_url'] !== '') {
                    echo ' | <a href="'.esc_url((string) $item['draft_edit_url']).'">'.esc_html__('Inspect Draft', 'anchorgenius-bridge').'</a>';
                }
                echo '</td>';

                echo '<td><code>'.esc_html((string) $item['operation']).'</code></td>';

                echo '<td>';
                if ((string) $item['before_excerpt'] !== '') {
                    echo '<div><strong>'.esc_html__('Before:', 'anchorgenius-bridge').'</strong> <code>'.esc_html((string) $item['before_excerpt']).'</code></div>';
                }
                if ((string) $item['after_excerpt'] !== '') {
                    echo '<div style="margin-top:4px;"><strong>'.esc_html__('After:', 'anchorgenius-bridge').'</strong> <code>'.esc_html((string) $item['after_excerpt']).'</code></div>';
                }
                echo '</td>';

                echo '<td>';
                if ($has_conflict) {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fde8e8;color:#9b1c1c;font-weight:600;font-size:12px;">'.esc_html__('Conflict: Original Edited', 'anchorgenius-bridge').'</span>';
                } elseif (! $source_eligible) {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fef3c7;color:#92400e;font-weight:600;font-size:12px;">'.esc_html__('Original Not Published', 'anchorgenius-bridge').'</span>';
                } else {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#def7ec;color:#03543f;font-weight:600;font-size:12px;">'.esc_html__('Ready to Apply', 'anchorgenius-bridge').'</span>';
                }
                echo '</td>';

                echo '<td>';
                if (! $has_conflict && $source_eligible) {
                    echo '<form method="post" action="'.esc_url($admin_post_url).'" style="display:inline-block;margin:0 6px 4px 0;">';
                    echo '<input type="hidden" name="action" value="anchorgenius_apply_draft" />';
                    echo '<input type="hidden" name="draft_post_id" value="'.esc_attr((string) $draft_id).'" />';
                    echo '<input type="hidden" name="redirect_to" value="inbox" />';
                    wp_nonce_field('anchorgenius_apply_draft_'.$draft_id, 'anchorgenius_apply_nonce');
                    echo '<button type="submit" class="button button-primary">'.esc_html__('Apply to Original', 'anchorgenius-bridge').'</button>';
                    echo '</form>';
                }

                echo '<form method="post" action="'.esc_url($admin_post_url).'" style="display:inline-block;margin:0 0 4px 0;">';
                echo '<input type="hidden" name="action" value="anchorgenius_dismiss_draft" />';
                echo '<input type="hidden" name="draft_post_id" value="'.esc_attr((string) $draft_id).'" />';
                wp_nonce_field('anchorgenius_dismiss_draft_'.$draft_id, 'anchorgenius_dismiss_nonce');
                echo '<button type="submit" class="button button-secondary">'.esc_html__('Dismiss Draft', 'anchorgenius-bridge').'</button>';
                echo '</form>';
                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
            self::render_pagination_nav($draft_page_data, 'ag_page', $meta_page_data['page'] > 1 ? ['ag_meta_page' => $meta_page_data['page']] : []);
        }

        echo '<h2 style="margin-top:28px;">'.esc_html(sprintf(
            /* translators: %d: total count of posts with pending staged SEO metadata the current user can edit. */
            __('Pending Staged SEO Metadata (%d)', 'anchorgenius-bridge'),
            $meta_page_data['total']
        )).'</h2>';

        if ($meta_page_data['items'] === []) {
            echo '<p>'.esc_html__('No pending staged SEO metadata proposals right now.', 'anchorgenius-bridge').'</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr>';
            echo '<th>'.esc_html__('Post', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('SEO Plugin', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Current vs Proposed', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Status', 'anchorgenius-bridge').'</th>';
            echo '<th>'.esc_html__('Actions', 'anchorgenius-bridge').'</th>';
            echo '</tr></thead><tbody>';

            foreach ($meta_page_data['items'] as $item) {
                $post_id = (int) $item['post_id'];
                $has_conflict = ! empty($item['has_conflict']);
                $seo_supported = ! empty($item['seo_plugin_supported']);

                echo '<tr>';
                echo '<td>';
                echo '<strong><a href="'.esc_url((string) $item['post_edit_url']).'">'.esc_html((string) $item['post_title']).'</a></strong>';
                echo '<br /><span class="description">'.esc_html((string) $item['post_type']).' #'.esc_html((string) $post_id).'</span>';
                echo '</td>';

                echo '<td><code>'.esc_html((string) $item['seo_plugin']).'</code></td>';

                echo '<td>';
                if ((string) $item['meta_title'] !== '') {
                    $cur_title = (string) ($item['current_title'] ?? '');
                    echo '<div><strong>'.esc_html__('Current Title:', 'anchorgenius-bridge').'</strong> <code>'.esc_html($cur_title !== '' ? $cur_title : '(not set)').'</code></div>';
                    echo '<div style="margin-top:2px;"><strong>'.esc_html__('Proposed Title:', 'anchorgenius-bridge').'</strong> <code>'.esc_html((string) $item['meta_title']).'</code></div>';
                }
                if ((string) $item['meta_description'] !== '') {
                    $cur_desc = (string) ($item['current_description'] ?? '');
                    echo '<div style="margin-top:6px;"><strong>'.esc_html__('Current Description:', 'anchorgenius-bridge').'</strong> <code>'.esc_html($cur_desc !== '' ? $cur_desc : '(not set)').'</code></div>';
                    echo '<div style="margin-top:2px;"><strong>'.esc_html__('Proposed Description:', 'anchorgenius-bridge').'</strong> <code>'.esc_html((string) $item['meta_description']).'</code></div>';
                }
                echo '</td>';

                echo '<td>';
                if ($has_conflict) {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fde8e8;color:#9b1c1c;font-weight:600;font-size:12px;">'.esc_html__('Conflict: Original Edited', 'anchorgenius-bridge').'</span>';
                } elseif (! $seo_supported) {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fef3c7;color:#92400e;font-weight:600;font-size:12px;">'.esc_html__('SEO Plugin Required', 'anchorgenius-bridge').'</span>';
                } else {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#def7ec;color:#03543f;font-weight:600;font-size:12px;">'.esc_html__('Ready to Apply', 'anchorgenius-bridge').'</span>';
                }
                echo '</td>';

                echo '<td>';
                if (! $has_conflict && $seo_supported) {
                    echo '<form method="post" action="'.esc_url($admin_post_url).'" style="display:inline-block;margin:0 6px 4px 0;">';
                    echo '<input type="hidden" name="action" value="anchorgenius_apply_meta" />';
                    echo '<input type="hidden" name="post_id" value="'.esc_attr((string) $post_id).'" />';
                    echo '<input type="hidden" name="redirect_to" value="inbox" />';
                    wp_nonce_field('anchorgenius_apply_meta_'.$post_id, 'anchorgenius_apply_meta_nonce');
                    echo '<button type="submit" class="button button-primary">'.esc_html__('Apply Staged SEO Meta', 'anchorgenius-bridge').'</button>';
                    echo '</form>';
                }

                echo '<form method="post" action="'.esc_url($admin_post_url).'" style="display:inline-block;margin:0 0 4px 0;">';
                echo '<input type="hidden" name="action" value="anchorgenius_dismiss_meta" />';
                echo '<input type="hidden" name="post_id" value="'.esc_attr((string) $post_id).'" />';
                wp_nonce_field('anchorgenius_dismiss_meta_'.$post_id, 'anchorgenius_dismiss_meta_nonce');
                echo '<button type="submit" class="button button-secondary">'.esc_html__('Dismiss Staged Meta', 'anchorgenius-bridge').'</button>';
                echo '</form>';
                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
            self::render_pagination_nav($meta_page_data, 'ag_meta_page', $draft_page_data['page'] > 1 ? ['ag_page' => $draft_page_data['page']] : []);
        }

        echo '</div>';
    }

    /**
     * Slices a list of inbox items into a 1-indexed page with accurate totals.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int, total_pages: int}
     */
    public static function paginate_items(array $items, int $page, int $per_page = self::PER_PAGE): array
    {
        $safe_per_page = max(1, $per_page);
        $total = count($items);
        $total_pages = max(1, (int) ceil($total / $safe_per_page));
        $current_page = max(1, min($page, $total_pages));
        $offset = ($current_page - 1) * $safe_per_page;

        return [
            'items' => array_slice($items, $offset, $safe_per_page),
            'page' => $current_page,
            'per_page' => $safe_per_page,
            'total' => $total,
            'total_pages' => $total_pages,
        ];
    }

    /**
     * Renders Previous / Next pagination links for an inbox section when more than one page exists.
     *
     * @param  array{items: list<array<string, mixed>>, page: int, per_page: int, total: int, total_pages: int}  $page_data
     * @param  array<string, int>  $preserve_args
     */
    private static function render_pagination_nav(array $page_data, string $page_param, array $preserve_args = []): void
    {
        if ($page_data['total_pages'] <= 1) {
            return;
        }

        $page = $page_data['page'];
        $total_pages = $page_data['total_pages'];
        $base_args = array_merge(['page' => self::MENU_SLUG], $preserve_args);
        $base_url = admin_url('admin.php');

        echo '<div class="tablenav bottom"><div class="tablenav-pages" style="display:flex;align-items:center;gap:8px;margin-top:8px;">';
        echo '<span class="displaying-num">'.esc_html(sprintf(
            /* translators: 1: current page number, 2: total pages, 3: total items. */
            __('Page %1$d of %2$d (%3$d total)', 'anchorgenius-bridge'),
            $page,
            $total_pages,
            $page_data['total']
        )).'</span>';

        if ($page > 1) {
            $prev_url = add_query_arg(array_merge($base_args, [$page_param => $page - 1]), $base_url);
            echo '<a class="button button-secondary" href="'.esc_url($prev_url).'">'.esc_html__('Previous', 'anchorgenius-bridge').'</a>';
        }

        if ($page < $total_pages) {
            $next_url = add_query_arg(array_merge($base_args, [$page_param => $page + 1]), $base_url);
            echo '<a class="button button-secondary" href="'.esc_url($next_url).'">'.esc_html__('Next', 'anchorgenius-bridge').'</a>';
        }

        echo '</div></div>';
    }

    /**
     * Fetches posts in bounded batches of 100 so sites with > 100 proposals are never silently truncated
     * while avoiding un-paginated posts_per_page => -1 queries.
     *
     * @param  array<string, mixed>  $base_args
     * @return list<WP_Post>
     */
    private static function fetch_posts_in_batches(array $base_args): array
    {
        $all = [];
        $seen = [];

        for ($batch_page = 1; $batch_page <= self::MAX_QUERY_BATCHES; $batch_page++) {
            $batch = get_posts(array_merge($base_args, [
                'posts_per_page' => self::QUERY_BATCH_SIZE,
                'paged' => $batch_page,
            ]));

            if (! is_array($batch) || $batch === []) {
                break;
            }

            $added_in_batch = 0;

            foreach ($batch as $post) {
                if (! $post instanceof WP_Post) {
                    continue;
                }

                $id = (int) $post->ID;

                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $all[] = $post;
                $added_in_batch++;
            }

            if (count($batch) < self::QUERY_BATCH_SIZE || $added_in_batch === 0) {
                break;
            }
        }

        return $all;
    }

    /**
     * Computes a per-request map of source_post_id => pending linked draft count for list-table badges.
     *
     * @return array<int, int>
     */
    private static function get_pending_draft_counts_by_source(): array
    {
        if (self::$draft_counts_cache !== null) {
            return self::$draft_counts_cache;
        }

        self::$draft_counts_cache = [];

        if (! function_exists('get_posts')) {
            return self::$draft_counts_cache;
        }

        $allowed_types = AnchorGenius_Bridge_Auth::allowed_post_types();

        if ($allowed_types === []) {
            return self::$draft_counts_cache;
        }

        $drafts = get_posts([
            'post_type' => $allowed_types,
            'post_status' => ['draft', 'pending'],
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Cached once per list-table request, bounded to 200 items.
            'meta_key' => AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST,
            'posts_per_page' => 200,
            'no_found_rows' => true,
            'update_post_term_cache' => false,
        ]);

        foreach ($drafts as $draft) {
            if (! $draft instanceof WP_Post) {
                continue;
            }
            $source_id = (int) get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, true);
            if ($source_id > 0) {
                self::$draft_counts_cache[$source_id] = (self::$draft_counts_cache[$source_id] ?? 0) + 1;
            }
        }

        return self::$draft_counts_cache;
    }
}
