<?php

/**
 * Safe SEO title and meta description detection and draft staging.
 *
 * Supports Yoast SEO, Rank Math, SEOPress, and The SEO Framework.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Seo_Meta
{
    public const META_STAGED_SEO = '_anchorgenius_staged_meta';

    private const MAX_TITLE_LENGTH = 200;

    private const MAX_DESCRIPTION_LENGTH = 400;

    /**
     * Mapping of supported SEO plugins to their title and description post meta keys.
     *
     * @var array<string, array{title: string, description: string}>
     */
    private const PLUGIN_KEYS = [
        'yoast' => [
            'title' => '_yoast_wpseo_title',
            'description' => '_yoast_wpseo_metadesc',
        ],
        'rank_math' => [
            'title' => 'rank_math_title',
            'description' => 'rank_math_description',
        ],
        'seopress' => [
            'title' => '_seopress_titles_title',
            'description' => '_seopress_titles_desc',
        ],
        'the_seo_framework' => [
            'title' => '_genesis_title',
            'description' => '_genesis_description',
        ],
        'none' => [
            'title' => '_anchorgenius_draft_title',
            'description' => '_anchorgenius_draft_description',
        ],
    ];

    /**
     * Detects the active supported SEO plugin.
     */
    public static function detect_active_plugin(): string
    {
        if (defined('WPSEO_VERSION') || class_exists('WPSEO_Options')) {
            return 'yoast';
        }

        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            return 'rank_math';
        }

        if (defined('SEOPRESS_VERSION')) {
            return 'seopress';
        }

        if (defined('THE_SEO_FRAMEWORK_VERSION') || function_exists('the_seo_framework')) {
            return 'the_seo_framework';
        }

        return 'none';
    }

    /**
     * Returns the post meta keys for the given or currently active SEO plugin.
     *
     * @return array{title: string, description: string}
     */
    public static function get_meta_keys(?string $plugin = null): array
    {
        $key = $plugin ?? self::detect_active_plugin();

        return self::PLUGIN_KEYS[$key] ?? self::PLUGIN_KEYS['none'];
    }

    /**
     * Reads current SEO title and meta description for a post.
     *
     * @return array{seo_plugin: string, title: string, meta_description: string}
     */
    public static function read_post_meta(int $post_id): array
    {
        $plugin = self::detect_active_plugin();
        $keys = self::get_meta_keys($plugin);
        $seo_title = (string) get_post_meta($post_id, $keys['title'], true);
        $description = (string) get_post_meta($post_id, $keys['description'], true);

        if ($seo_title === '') {
            $seo_title = (string) get_the_title($post_id);
        }

        return [
            'seo_plugin' => $plugin,
            'title' => $seo_title,
            'meta_description' => $description,
        ];
    }

    /**
     * Stages SEO title and meta description on an explicitly linked draft or staged approval meta.
     *
     * Never overwrites live published SEO meta directly. Requires a published,
     * non-password-protected source post of an allowed public post type.
     *
     * @return array<string, mixed>
     */
    public static function stage_meta_draft(
        int $post_id,
        ?string $meta_title = null,
        ?string $meta_description = null,
        ?int $draft_post_id = null,
        ?string $patch_id = null
    ): array {
        $post = get_post($post_id);

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return [
                'ok' => false,
                'code' => 'post_not_eligible',
                'message' => 'Target post is not an eligible published post.',
            ];
        }

        $service_user_id = AnchorGenius_Bridge_Auth::resolve_service_user_for_post((int) $post->ID);

        if ($service_user_id <= 0) {
            return [
                'ok' => false,
                'code' => 'service_user_required',
                'message' => 'A configured WordPress service user with edit_post permission is required to stage SEO metadata.',
            ];
        }

        $clean_title = $meta_title !== null ? self::sanitize_meta_value($meta_title, self::MAX_TITLE_LENGTH) : null;
        $clean_desc = $meta_description !== null ? self::sanitize_meta_value($meta_description, self::MAX_DESCRIPTION_LENGTH) : null;

        if (($clean_title === null || $clean_title === '') && ($clean_desc === null || $clean_desc === '')) {
            return [
                'ok' => false,
                'code' => 'invalid_input',
                'message' => 'Provide a meta title or meta description.',
            ];
        }

        $plugin = self::detect_active_plugin();
        $keys = self::get_meta_keys($plugin);
        $target_id = 0;

        if ($draft_post_id !== null && $draft_post_id > 0) {
            $draft = get_post($draft_post_id);

            if (! $draft instanceof WP_Post) {
                return [
                    'ok' => false,
                    'code' => 'draft_not_found',
                    'message' => 'Referenced draft post was not found.',
                ];
            }

            // Require explicit bridge source linkage meta; never fall back to arbitrary post_parent.
            $source_id = (int) get_post_meta($draft->ID, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, true);
            $is_linked = ($source_id === (int) $post->ID);
            $is_draft = in_array((string) $draft->post_status, ['draft', 'pending'], true);

            if (! $is_linked || ! $is_draft) {
                return [
                    'ok' => false,
                    'code' => 'invalid_draft_target',
                    'message' => 'Draft post must be a draft or pending revision explicitly linked to the source post.',
                ];
            }

            if (AnchorGenius_Bridge_Auth::resolve_service_user_for_post((int) $draft->ID) <= 0) {
                return [
                    'ok' => false,
                    'code' => 'service_user_required',
                    'message' => 'A configured WordPress service user with edit_post permission on the linked draft is required.',
                ];
            }

            $target_id = (int) $draft->ID;

            if ($clean_title !== null && $clean_title !== '') {
                update_post_meta($target_id, $keys['title'], $clean_title);
            }

            if ($clean_desc !== null && $clean_desc !== '') {
                update_post_meta($target_id, $keys['description'], $clean_desc);
            }

            if ($patch_id !== null && $patch_id !== '') {
                update_post_meta($target_id, AnchorGenius_Bridge_Block_Patcher::META_PATCH_ID, sanitize_text_field($patch_id));
            }
        }

        $staged_payload = [
            'seo_plugin' => $plugin,
            'meta_title' => $clean_title ?? '',
            'meta_description' => $clean_desc ?? '',
            'draft_post_id' => $target_id,
            'patch_id' => $patch_id !== null ? sanitize_text_field($patch_id) : '',
            'staged_at' => gmdate('c'),
        ];

        update_post_meta((int) $post->ID, self::META_STAGED_SEO, $staged_payload);

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $post->ID,
            'meta_draft',
            [
                'draft_id' => $target_id,
                'patch_id' => $staged_payload['patch_id'],
                'summary' => sprintf('Staged SEO meta for %s', $plugin),
            ]
        );

        $edit_target = $target_id > 0 ? $target_id : (int) $post->ID;

        return [
            'ok' => true,
            'post_id' => (int) $post->ID,
            'draft_post_id' => $target_id > 0 ? $target_id : null,
            'seo_plugin' => $plugin,
            'staged' => true,
            'meta_keys' => $keys,
            'meta_title' => $clean_title,
            'meta_description' => $clean_desc,
            'edit_url' => (string) get_edit_post_link($edit_target, 'raw'),
        ];
    }

    /**
     * Sanitizes and bounds a meta title or description string.
     */
    private static function sanitize_meta_value(string $value, int $max_length): string
    {
        $clean = sanitize_text_field($value);

        if (function_exists('mb_substr')) {
            return mb_substr($clean, 0, $max_length, 'UTF-8');
        }

        return substr($clean, 0, $max_length);
    }
}
