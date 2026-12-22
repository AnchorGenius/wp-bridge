<?php

/**
 * Safe SEO title and meta description detection, template-variable validation, draft staging,
 * and wp-admin editor apply flow.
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
     * Detects the active supported SEO plugin (filterable via anchorgenius_bridge_detected_seo_plugin).
     */
    public static function detect_active_plugin(): string
    {
        $detected = 'none';

        if (defined('WPSEO_VERSION') || class_exists('WPSEO_Options')) {
            $detected = 'yoast';
        } elseif (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            $detected = 'rank_math';
        } elseif (defined('SEOPRESS_VERSION')) {
            $detected = 'seopress';
        } elseif (defined('THE_SEO_FRAMEWORK_VERSION') || function_exists('the_seo_framework')) {
            $detected = 'the_seo_framework';
        }

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('anchorgenius_bridge_detected_seo_plugin', $detected);

            if (is_string($filtered) && array_key_exists($filtered, self::PLUGIN_KEYS)) {
                return $filtered;
            }
        }

        return $detected;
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
     * Reads current raw SEO title and meta description post meta without post_title fallback.
     *
     * @return array{seo_plugin: string, title: string, meta_description: string}
     */
    public static function read_raw_post_meta(int $post_id, ?string $plugin = null): array
    {
        $active_plugin = $plugin ?? self::detect_active_plugin();

        if ($active_plugin === 'none') {
            return [
                'seo_plugin' => 'none',
                'title' => '',
                'meta_description' => '',
            ];
        }

        $keys = self::get_meta_keys($active_plugin);

        return [
            'seo_plugin' => $active_plugin,
            'title' => (string) get_post_meta($post_id, $keys['title'], true),
            'meta_description' => (string) get_post_meta($post_id, $keys['description'], true),
        ];
    }

    /**
     * Checks whether live SEO meta values were modified by a human after staging.
     *
     * @param  array<string, mixed>  $staged
     */
    public static function has_staged_meta_conflict(int $post_id, array $staged, ?string $plugin = null): bool
    {
        $active_plugin = $plugin ?? self::detect_active_plugin();

        if ($active_plugin === 'none') {
            return false;
        }

        $keys = self::get_meta_keys($active_plugin);
        $staged_title = isset($staged['meta_title']) && is_string($staged['meta_title']) ? trim($staged['meta_title']) : '';
        $staged_desc = isset($staged['meta_description']) && is_string($staged['meta_description']) ? trim($staged['meta_description']) : '';

        if ($staged_title !== '' && array_key_exists('base_title', $staged) && is_string($staged['base_title'])) {
            $live_title = (string) get_post_meta($post_id, $keys['title'], true);

            if ($live_title !== $staged['base_title']) {
                return true;
            }
        }

        if ($staged_desc !== '' && array_key_exists('base_description', $staged) && is_string($staged['base_description'])) {
            $live_desc = (string) get_post_meta($post_id, $keys['description'], true);

            if ($live_desc !== $staged['base_description']) {
                return true;
            }
        }

        return false;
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
     * Checks whether a string contains Yoast/Rank Math/SEOPress replacement template variables
     * such as `%%title%%`, `%%sitename%%`, `%sep%`, or `%title%`.
     */
    public static function contains_template_variables(string $value): bool
    {
        return preg_match('/%%[a-z0-9_:-]+%%|%[a-z][a-z0-9_]{1,30}%/i', $value) === 1;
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

        if (
            ($clean_title !== null && self::contains_template_variables($clean_title))
            || ($clean_desc !== null && self::contains_template_variables($clean_desc))
        ) {
            return [
                'ok' => false,
                'code' => 'invalid_meta_template',
                'message' => 'SEO metadata values must be literal text and cannot contain SEO plugin template variables such as %%title%% or %sep%.',
            ];
        }

        $plugin = self::detect_active_plugin();

        if ($plugin === 'none') {
            return self::unsupported_seo_plugin_error();
        }

        $keys = self::get_meta_keys($plugin);
        $clean_patch_id = $patch_id !== null && trim($patch_id) !== '' ? sanitize_text_field($patch_id) : '';
        $existing = get_post_meta((int) $post->ID, self::META_STAGED_SEO, true);
        $existing_array = is_array($existing) ? $existing : [];
        $existing_active_patch_ids = self::extract_active_patch_ids($existing_array);

        // Idempotent patch_id reuse returns HTTP 200 without overwriting other staged fields.
        if ($clean_patch_id !== '' && in_array($clean_patch_id, $existing_active_patch_ids, true)) {
            $reuse_draft_id = isset($existing_array['draft_post_id']) && is_numeric($existing_array['draft_post_id'])
                ? (int) $existing_array['draft_post_id']
                : 0;
            $reuse_edit_target = $reuse_draft_id > 0 ? $reuse_draft_id : (int) $post->ID;

            return [
                'ok' => true,
                'idempotent_reuse' => true,
                'post_id' => (int) $post->ID,
                'draft_post_id' => $reuse_draft_id > 0 ? $reuse_draft_id : null,
                'seo_plugin' => (string) ($existing_array['seo_plugin'] ?? $plugin),
                'staged' => true,
                'meta_keys' => $keys,
                'meta_title' => isset($existing_array['meta_title']) && $existing_array['meta_title'] !== '' ? (string) $existing_array['meta_title'] : null,
                'meta_description' => isset($existing_array['meta_description']) && $existing_array['meta_description'] !== '' ? (string) $existing_array['meta_description'] : null,
                'patch_ids' => $existing_active_patch_ids,
                'edit_url' => (string) get_edit_post_link($reuse_edit_target, 'raw'),
            ];
        }

        $target_id = isset($existing_array['draft_post_id']) && is_numeric($existing_array['draft_post_id'])
            ? (int) $existing_array['draft_post_id']
            : 0;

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

        // Merge newly staged fields with any previously staged field so staging description
        // never wipes an already-staged title (and vice versa).
        $staging_title = $clean_title !== null && $clean_title !== '';
        $staging_desc = $clean_desc !== null && $clean_desc !== '';

        $merged_title = $staging_title
            ? $clean_title
            : (isset($existing_array['meta_title']) && is_string($existing_array['meta_title']) ? $existing_array['meta_title'] : '');
        $merged_desc = $staging_desc
            ? $clean_desc
            : (isset($existing_array['meta_description']) && is_string($existing_array['meta_description']) ? $existing_array['meta_description'] : '');

        $title_patch_id = $staging_title
            ? $clean_patch_id
            : (isset($existing_array['title_patch_id']) && is_string($existing_array['title_patch_id']) ? sanitize_text_field($existing_array['title_patch_id']) : '');
        $desc_patch_id = $staging_desc
            ? $clean_patch_id
            : (isset($existing_array['description_patch_id']) && is_string($existing_array['description_patch_id']) ? sanitize_text_field($existing_array['description_patch_id']) : '');

        // Track only active patch IDs (never retain superseded patch IDs when a field is replaced).
        $active_patch_ids = [];
        if ($merged_title !== '' && $title_patch_id !== '') {
            $active_patch_ids[] = $title_patch_id;
        }
        if ($merged_desc !== '' && $desc_patch_id !== '' && ! in_array($desc_patch_id, $active_patch_ids, true)) {
            $active_patch_ids[] = $desc_patch_id;
        }

        // Snapshot live raw SEO meta values when each field is staged for human-edit conflict detection.
        $base_title = $staging_title
            ? (string) get_post_meta((int) $post->ID, $keys['title'], true)
            : (array_key_exists('base_title', $existing_array) && is_string($existing_array['base_title']) ? $existing_array['base_title'] : null);
        $base_description = $staging_desc
            ? (string) get_post_meta((int) $post->ID, $keys['description'], true)
            : (array_key_exists('base_description', $existing_array) && is_string($existing_array['base_description']) ? $existing_array['base_description'] : null);

        $staged_payload = [
            'seo_plugin' => $plugin,
            'meta_title' => $merged_title,
            'meta_description' => $merged_desc,
            'draft_post_id' => $target_id,
            'patch_id' => $clean_patch_id !== '' ? $clean_patch_id : ($active_patch_ids[0] ?? ''),
            'title_patch_id' => $title_patch_id,
            'description_patch_id' => $desc_patch_id,
            'patch_ids' => $active_patch_ids,
            'staged_at' => gmdate('c'),
        ];

        if ($base_title !== null) {
            $staged_payload['base_title'] = $base_title;
        }

        if ($base_description !== null) {
            $staged_payload['base_description'] = $base_description;
        }

        update_post_meta((int) $post->ID, self::META_STAGED_SEO, $staged_payload);

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $post->ID,
            'meta_draft',
            [
                'draft_id' => $target_id,
                'patch_id' => $clean_patch_id,
                'summary' => sprintf('Staged SEO meta for %s', $plugin),
            ]
        );

        $edit_target = $target_id > 0 ? $target_id : (int) $post->ID;

        return [
            'ok' => true,
            'idempotent_reuse' => false,
            'post_id' => (int) $post->ID,
            'draft_post_id' => $target_id > 0 ? $target_id : null,
            'seo_plugin' => $plugin,
            'staged' => true,
            'meta_keys' => $keys,
            'meta_title' => $merged_title !== '' ? $merged_title : null,
            'meta_description' => $merged_desc !== '' ? $merged_desc : null,
            'patch_ids' => $active_patch_ids,
            'edit_url' => (string) get_edit_post_link($edit_target, 'raw'),
        ];
    }

    /**
     * Applies staged SEO title/description to the published post when approved by an editor in wp-admin.
     *
     * @return array<string, mixed>
     */
    public static function apply_staged_meta(int $post_id): array
    {
        $post = get_post($post_id);

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return [
                'ok' => false,
                'code' => 'post_not_eligible',
                'message' => 'Post is not eligible for SEO metadata apply.',
            ];
        }

        if (! function_exists('current_user_can') || ! current_user_can('edit_post', $post->ID)) {
            return [
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'You do not have permission to edit this post.',
            ];
        }

        $staged = get_post_meta($post->ID, self::META_STAGED_SEO, true);

        if (! is_array($staged)) {
            return [
                'ok' => false,
                'code' => 'no_staged_meta',
                'message' => 'No staged SEO metadata is waiting on this post.',
            ];
        }

        $title = isset($staged['meta_title']) && is_string($staged['meta_title'])
            ? self::sanitize_meta_value($staged['meta_title'], self::MAX_TITLE_LENGTH)
            : '';
        $desc = isset($staged['meta_description']) && is_string($staged['meta_description'])
            ? self::sanitize_meta_value($staged['meta_description'], self::MAX_DESCRIPTION_LENGTH)
            : '';

        if ($title === '' && $desc === '') {
            return [
                'ok' => false,
                'code' => 'no_staged_meta',
                'message' => 'Staged SEO metadata is empty.',
            ];
        }

        if (self::contains_template_variables($title) || self::contains_template_variables($desc)) {
            return [
                'ok' => false,
                'code' => 'invalid_meta_template',
                'message' => 'Refused to apply SEO metadata containing template variables.',
            ];
        }

        $plugin = self::detect_active_plugin();

        if ($plugin === 'none') {
            return self::unsupported_seo_plugin_error();
        }

        if (self::has_staged_meta_conflict((int) $post->ID, $staged, $plugin)) {
            return [
                'ok' => false,
                'code' => 'source_modified_conflict',
                'message' => 'Live SEO metadata was edited after this proposal was staged. Dismiss or re-propose so newer edits are not overwritten.',
            ];
        }

        $keys = self::get_meta_keys($plugin);

        if ($title !== '') {
            update_post_meta($post->ID, $keys['title'], $title);
        }

        if ($desc !== '') {
            update_post_meta($post->ID, $keys['description'], $desc);
        }

        $applied_patch_ids = self::extract_active_patch_ids($staged, $title, $desc);
        $primary_patch_id = $applied_patch_ids[0] ?? '';

        if (function_exists('delete_post_meta')) {
            delete_post_meta($post->ID, self::META_STAGED_SEO);
        } else {
            update_post_meta($post->ID, self::META_STAGED_SEO, '');
        }

        if (function_exists('clean_post_cache')) {
            clean_post_cache((int) $post->ID);
        }

        if (function_exists('do_action')) {
            do_action('anchorgenius_bridge_seo_meta_applied', (int) $post->ID, $plugin, $title, $desc);
        }

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $post->ID,
            'meta_applied',
            [
                'draft_id' => 0,
                'patch_id' => $primary_patch_id,
                'summary' => sprintf('Applied staged SEO meta for %s', $plugin),
            ]
        );

        if ($applied_patch_ids === []) {
            AnchorGenius_Bridge_Webhook::send_publish_event($post, '');
        } else {
            foreach ($applied_patch_ids as $applied_pid) {
                AnchorGenius_Bridge_Webhook::send_publish_event($post, $applied_pid);
            }
        }

        return [
            'ok' => true,
            'post_id' => (int) $post->ID,
            'seo_plugin' => $plugin,
            'meta_title' => $title !== '' ? $title : null,
            'meta_description' => $desc !== '' ? $desc : null,
            'patch_id' => $primary_patch_id !== '' ? $primary_patch_id : null,
            'patch_ids' => $applied_patch_ids,
        ];
    }

    /**
     * Collects deduplicated active patch IDs for currently staged fields (falling back to legacy
     * patch_id only when neither title_patch_id nor description_patch_id was recorded).
     *
     * @param  array<string, mixed>  $staged
     * @return list<string>
     */
    private static function extract_active_patch_ids(array $staged, ?string $resolved_title = null, ?string $resolved_desc = null): array
    {
        $title = $resolved_title ?? (isset($staged['meta_title']) && is_string($staged['meta_title']) ? trim($staged['meta_title']) : '');
        $desc = $resolved_desc ?? (isset($staged['meta_description']) && is_string($staged['meta_description']) ? trim($staged['meta_description']) : '');
        $title_pid = isset($staged['title_patch_id']) && is_string($staged['title_patch_id']) ? trim(sanitize_text_field($staged['title_patch_id'])) : '';
        $desc_pid = isset($staged['description_patch_id']) && is_string($staged['description_patch_id']) ? trim(sanitize_text_field($staged['description_patch_id'])) : '';

        $active = [];

        if ($title !== '' && $title_pid !== '') {
            $active[] = $title_pid;
        }

        if ($desc !== '' && $desc_pid !== '' && ! in_array($desc_pid, $active, true)) {
            $active[] = $desc_pid;
        }

        if ($title_pid === '' && $desc_pid === '' && isset($staged['patch_id']) && is_string($staged['patch_id']) && trim($staged['patch_id']) !== '') {
            $active[] = sanitize_text_field($staged['patch_id']);
        }

        return $active;
    }

    /**
     * Returns the canonical refusal error when no supported SEO plugin is active.
     *
     * @return array{ok: false, code: string, message: string}
     */
    private static function unsupported_seo_plugin_error(): array
    {
        return [
            'ok' => false,
            'code' => 'seo_plugin_unsupported',
            'message' => 'No supported SEO plugin detected (Yoast SEO, Rank Math, SEOPress, or The SEO Framework is required to manage SEO titles and descriptions).',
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
