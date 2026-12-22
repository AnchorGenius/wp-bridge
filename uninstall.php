<?php

/**
 * Cleans up AnchorGenius Bridge plugin options and moves pending linked SEO draft copies
 * to Trash when the plugin is deleted from WordPress (single site or Multisite).
 *
 * Published posts, pages, and editorial revisions are never modified or deleted.
 */
if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Removes AnchorGenius Bridge options and trashes linked draft copies on the current site.
 */
function anchorgenius_bridge_uninstall_site(): void
{
    $options = [
        'anchorgenius_bridge_token_hash',
        'anchorgenius_bridge_token_digest',
        'anchorgenius_bridge_token_salt',
        'anchorgenius_bridge_token_hint',
        'anchorgenius_bridge_service_user_id',
        'anchorgenius_bridge_post_types',
        'anchorgenius_bridge_webhook_url',
        'anchorgenius_bridge_webhook_secret',
        'anchorgenius_bridge_integration_id',
        'anchorgenius_bridge_dashboard_url',
        'anchorgenius_bridge_connected_domain',
        'anchorgenius_bridge_insights_url',
        'anchorgenius_bridge_insights_enabled',
    ];

    foreach ($options as $option) {
        delete_option($option);
    }

    if (! function_exists('get_posts') || ! function_exists('wp_trash_post')) {
        return;
    }

    $post_types = function_exists('get_post_types')
        ? array_values(array_diff(get_post_types([], 'names'), ['attachment']))
        : 'any';

    if (is_array($post_types) && $post_types === []) {
        $post_types = 'any';
    }

    $batch_guard = 0;

    do {
        $draft_ids = get_posts([
            'post_type' => $post_types,
            'post_status' => ['draft', 'pending'],
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall-only cleanup of linked draft copies.
            'meta_key' => '_anchorgenius_source_post_id',
            'fields' => 'ids',
            'posts_per_page' => 100,
            'no_found_rows' => true,
            'update_post_term_cache' => false,
        ]);

        if (! is_array($draft_ids) || $draft_ids === []) {
            break;
        }

        $trashed_in_batch = 0;

        foreach ($draft_ids as $draft_id) {
            $draft_id = (int) $draft_id;
            if ($draft_id <= 0) {
                continue;
            }

            $status = function_exists('get_post_status') ? (string) get_post_status($draft_id) : '';

            if (in_array($status, ['draft', 'pending'], true)) {
                wp_trash_post($draft_id);
                $trashed_in_batch++;
            }
        }

        $batch_guard++;
    } while (count($draft_ids) === 100 && $trashed_in_batch > 0 && $batch_guard < 50);
}

if (function_exists('is_multisite') && is_multisite() && function_exists('get_sites') && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
    $anchorgenius_bridge_site_ids = get_sites([
        'fields' => 'ids',
        'number' => 0,
    ]);

    if (is_array($anchorgenius_bridge_site_ids)) {
        foreach ($anchorgenius_bridge_site_ids as $anchorgenius_bridge_site_id) {
            switch_to_blog((int) $anchorgenius_bridge_site_id);
            try {
                anchorgenius_bridge_uninstall_site();
            } finally {
                restore_current_blog();
            }
        }
    }
} else {
    anchorgenius_bridge_uninstall_site();
}
