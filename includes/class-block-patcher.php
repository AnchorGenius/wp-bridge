<?php

/**
 * Fail-closed surgical prose block extractor and patcher for Gutenberg blocks and Classic HTML (v2.0).
 *
 * Supports:
 * - Document inspection (`extract_document`): bounded prose blocks, existing links, and content SHA-256 revision.
 * - Link insertion (`insert`), update (`update`: href, anchor, rel), and unlink (`remove`).
 * - Visible-text normalized matching (curly quotes, HTML entities, inline formatting, whitespace) mapped back
 *   to exact raw byte offsets without mutating block JSON attributes, shortcodes, headings, code blocks, or HTML blocks.
 * - Idempotent linked drafts keyed by `patch_id`, optimistic concurrency via `expected_revision`,
 *   direct-publish prevention on draft copies, and wp-admin "Apply to original" with conflict detection and
 *   sequential multi-patch composition.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Block_Patcher
{
    public const META_SOURCE_POST = '_anchorgenius_source_post_id';

    public const META_PATCH_ID = '_anchorgenius_patch_id';

    public const META_DIFF = '_anchorgenius_diff';

    public const META_PATCH_SPEC = '_anchorgenius_patch_spec';

    public const META_LAST_APPLIED_REVISION = '_anchorgenius_last_applied_revision';

    /**
     * Block names eligible for surgical text patching.
     *
     * @var list<string>
     */
    private const ELIGIBLE_BLOCKS = [
        'core/paragraph',
        'core/list-item',
    ];

    /**
     * Allowlisted HTML rel attribute tokens.
     *
     * @var list<string>
     */
    private const ALLOWED_REL_TOKENS = [
        'nofollow',
        'ugc',
        'sponsored',
        'noopener',
        'noreferrer',
    ];

    /**
     * Maximum blocks and links returned by extract_document().
     */
    private const MAX_BLOCKS = 200;

    private const MAX_LINKS = 200;

    /**
     * Computes the canonical content-only SHA-256 revision hash.
     */
    public static function compute_revision(string $content): string
    {
        return 'sha256:'.hash('sha256', $content);
    }

    /**
     * Registers WordPress hooks that prevent accidental direct publishing of linked SEO draft copies.
     */
    public static function register_hooks(): void
    {
        if (function_exists('add_filter')) {
            add_filter('wp_insert_post_data', [self::class, 'prevent_direct_publish_of_draft_copy'], 10, 2);
        }
    }

    /**
     * Forces linked SEO draft copies to remain in draft status if someone clicks Publish directly on the copy.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $postarr
     * @return array<string, mixed>
     */
    public static function prevent_direct_publish_of_draft_copy(array $data, array $postarr): array
    {
        $post_id = isset($postarr['ID']) ? absint($postarr['ID']) : 0;

        if ($post_id <= 0) {
            return $data;
        }

        $source_id = (int) get_post_meta($post_id, self::META_SOURCE_POST, true);

        if ($source_id <= 0) {
            return $data;
        }

        $status = isset($data['post_status']) && is_string($data['post_status']) ? $data['post_status'] : '';

        if (in_array($status, ['publish', 'future', 'private'], true)) {
            $data['post_status'] = 'draft';
        }

        return $data;
    }

    /**
     * Extracts bounded prose blocks, existing links, SEO metadata, and content revision from a published post.
     *
     * @return array<string, mixed>
     */
    public static function extract_document(WP_Post $post): array
    {
        $content = (string) $post->post_content;
        $has_blocks = self::content_has_blocks($content);
        $blocks = [];
        $links = [];

        if ($has_blocks) {
            $parsed = parse_blocks($content);
            $block_index = 0;
            self::collect_gutenberg_document($parsed, $block_index, $blocks, $links);
        } else {
            self::collect_classic_document($content, $blocks, $links);
        }

        $seo = AnchorGenius_Bridge_Seo_Meta::read_post_meta((int) $post->ID);
        $total_blocks = count($blocks);
        $total_links = count($links);
        $truncated = $total_blocks > self::MAX_BLOCKS || $total_links > self::MAX_LINKS;

        return [
            'document_id' => (string) $post->ID,
            'post_id' => (int) $post->ID,
            'url' => (string) get_permalink($post->ID),
            'permalink' => (string) get_permalink($post->ID),
            'revision' => self::compute_revision($content),
            'content_format' => $has_blocks ? 'gutenberg' : 'classic_html',
            'status' => (string) $post->post_status,
            'collection' => (string) $post->post_type,
            'field' => 'post_content',
            'seo' => [
                'title' => $seo['title'],
                'description' => $seo['meta_description'],
                'provider' => $seo['seo_plugin'],
            ],
            'blocks' => array_slice($blocks, 0, self::MAX_BLOCKS),
            'links' => array_slice($links, 0, self::MAX_LINKS),
            'truncated' => $truncated,
            'total_blocks' => $total_blocks,
            'total_links' => $total_links,
        ];
    }

    /**
     * Patches a post content string in memory (insert operation, backwards-compatible signature).
     *
     * @return array<string, mixed>
     */
    public static function patch_content(
        string $content,
        string $before_excerpt,
        string $anchor_text,
        string $target_url,
        ?string $rel = null
    ): array {
        return self::apply_operation($content, [
            'operation' => 'insert',
            'before_excerpt' => $before_excerpt,
            'anchor_text' => $anchor_text,
            'target_url' => $target_url,
            'rel' => $rel,
        ]);
    }

    /**
     * Updates an existing link (href, anchor, and/or rel) inside a single unique eligible prose excerpt.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function patch_link_update(string $content, array $params): array
    {
        $params['operation'] = 'update';

        return self::apply_operation($content, $params);
    }

    /**
     * Removes an existing link (preserving visible anchor text) inside a single unique eligible prose excerpt.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function patch_link_remove(string $content, array $params): array
    {
        $params['operation'] = 'remove';

        return self::apply_operation($content, $params);
    }

    /**
     * Dispatches an in-memory link insert, update, or remove operation against Gutenberg or Classic HTML.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function apply_operation(string $content, array $params): array
    {
        $operation = isset($params['operation']) && is_string($params['operation'])
            ? strtolower(trim($params['operation']))
            : 'insert';

        if (! in_array($operation, ['insert', 'update', 'remove'], true)) {
            return self::error('unsupported_operation', 'Unsupported link operation. Use insert, update, or remove.');
        }

        $before_excerpt = isset($params['before_excerpt']) && is_string($params['before_excerpt'])
            ? $params['before_excerpt']
            : '';

        if (trim($before_excerpt) === '') {
            return self::error('invalid_input', 'before_excerpt is required.');
        }

        if ($operation === 'insert') {
            $anchor_text = isset($params['anchor_text']) && is_string($params['anchor_text']) ? $params['anchor_text'] : '';
            $target_url = isset($params['target_url']) && is_string($params['target_url']) ? $params['target_url'] : '';
            $rel = isset($params['rel']) && is_string($params['rel']) ? $params['rel'] : null;

            $validation = self::validate_insert_inputs($before_excerpt, $anchor_text, $target_url, $rel);

            if ($validation !== true) {
                return $validation;
            }
        } elseif ($operation === 'update') {
            $validation = self::validate_update_inputs($params);

            if ($validation !== true) {
                return $validation;
            }
        } else {
            $validation = self::validate_remove_inputs($params);

            if ($validation !== true) {
                return $validation;
            }
        }

        if (self::content_has_blocks($content)) {
            return self::apply_gutenberg_operation($content, $operation, $params);
        }

        return self::apply_classic_operation($content, $operation, $params);
    }

    /**
     * Backwards-compatible wrapper for creating a linked draft for an insert operation.
     *
     * @return array<string, mixed>
     */
    public static function create_link_draft(
        int $post_id,
        string $before_excerpt,
        string $anchor_text,
        string $target_url,
        ?string $rel = null,
        ?string $patch_id = null,
        ?string $expected_revision = null
    ): array {
        return self::create_or_reuse_link_draft($post_id, [
            'operation' => 'insert',
            'before_excerpt' => $before_excerpt,
            'anchor_text' => $anchor_text,
            'target_url' => $target_url,
            'rel' => $rel,
            'patch_id' => $patch_id,
            'expected_revision' => $expected_revision,
        ]);
    }

    /**
     * Applies a fail-closed link insert/update/remove and saves it as an idempotent linked Draft copy.
     *
     * Live published content is never overwritten directly. Enforces optimistic concurrency
     * (`expected_revision`) and reuses an existing draft copy when `patch_id` was already staged.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function create_or_reuse_link_draft(int $post_id, array $params): array
    {
        $post = get_post($post_id);

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return self::error('post_not_eligible', 'Target post is not an eligible published post.');
        }

        $builder = AnchorGenius_Bridge_Auth::detect_unsupported_builder((int) $post->ID);

        if ($builder !== null) {
            return [
                'ok' => false,
                'code' => 'unsupported_builder',
                'message' => AnchorGenius_Bridge_Auth::unsupported_builder_message($builder),
                'builder' => $builder,
            ];
        }

        $service_user_id = AnchorGenius_Bridge_Auth::resolve_service_user_for_post((int) $post->ID);

        if ($service_user_id <= 0) {
            return self::error(
                'service_user_required',
                'A configured WordPress service user with edit_post permission is required to create drafts.'
            );
        }

        $operation = isset($params['operation']) && is_string($params['operation'])
            ? strtolower(trim($params['operation']))
            : 'insert';
        $clean_patch_id = isset($params['patch_id']) && is_string($params['patch_id'])
            ? sanitize_text_field($params['patch_id'])
            : '';

        // Idempotent retry by patch_id: return existing linked draft copy without creating duplicates.
        if ($clean_patch_id !== '') {
            $existing_draft = self::find_existing_draft_by_patch_id((int) $post->ID, $clean_patch_id, (string) $post->post_type);

            if ($existing_draft instanceof WP_Post) {
                $existing_diff = get_post_meta($existing_draft->ID, self::META_DIFF, true);
                $diff = is_array($existing_diff) ? $existing_diff : [
                    'before_excerpt' => '',
                    'after_excerpt' => '',
                    'block_index' => 0,
                    'block_name' => '',
                ];

                return [
                    'ok' => true,
                    'draft_id' => (int) $existing_draft->ID,
                    'draft_post_id' => (int) $existing_draft->ID,
                    'parent_post_id' => (int) $post->ID,
                    'preview_url' => (string) get_preview_post_link($existing_draft->ID),
                    'edit_url' => (string) get_edit_post_link($existing_draft->ID, 'raw'),
                    'before_excerpt' => (string) ($diff['before_excerpt'] ?? ''),
                    'after_excerpt' => (string) ($diff['after_excerpt'] ?? ''),
                    'block_index' => (int) ($diff['block_index'] ?? 0),
                    'revision' => self::compute_revision((string) $existing_draft->post_content),
                    'diff' => $diff,
                    'idempotent_reuse' => true,
                ];
            }
        }

        $original_content = (string) $post->post_content;
        $current_revision = self::compute_revision($original_content);
        $expected_revision = isset($params['expected_revision']) && is_string($params['expected_revision'])
            ? trim($params['expected_revision'])
            : '';

        if (in_array($operation, ['update', 'remove'], true) && $expected_revision === '') {
            return self::error('expected_revision_required', 'expected_revision is required for link update and remove operations.');
        }

        if ($expected_revision !== '' && ! hash_equals($current_revision, $expected_revision)) {
            return [
                'ok' => false,
                'code' => 'revision_conflict',
                'message' => 'Post content changed since it was inspected. Fetch the latest document and retry.',
                'current_revision' => $current_revision,
            ];
        }

        $patched = self::apply_operation($original_content, $params);

        if (empty($patched['ok'])) {
            return $patched;
        }

        $patched_content = (string) $patched['content'];
        $baseline_content = self::content_has_blocks($original_content)
            ? serialize_blocks(parse_blocks($original_content))
            : $original_content;

        // Verify the only difference vs the published source post (or its canonical block serialization)
        // is our single surgical substitution.
        $integrity_ok = self::is_exact_single_excerpt_substitution(
            $original_content,
            $patched_content,
            (string) $patched['raw_before'],
            (string) $patched['after_excerpt']
        ) || ($baseline_content !== $original_content && self::is_exact_single_excerpt_substitution(
            $baseline_content,
            $patched_content,
            (string) $patched['raw_before'],
            (string) $patched['after_excerpt']
        ));

        if (! $integrity_ok) {
            return self::error('patch_integrity_failed', 'Patched content failed single-excerpt integrity verification.');
        }

        $draft_author_id = (int) $post->post_author > 0 ? (int) $post->post_author : $service_user_id;

        $draft_data = [
            'post_type' => (string) $post->post_type,
            'post_status' => 'draft',
            'post_parent' => (int) $post->ID,
            'post_title' => sanitize_text_field((string) $post->post_title.' (SEO Draft)'),
            'post_content' => wp_slash($patched_content),
            'post_excerpt' => wp_slash((string) $post->post_excerpt),
            'post_author' => $draft_author_id,
        ];

        $draft_post_id = self::insert_or_update_post_preserving_markup($draft_data, is_update: false, verified_single_excerpt: true);

        if (is_wp_error($draft_post_id) || ! is_int($draft_post_id) || $draft_post_id <= 0) {
            $message = is_wp_error($draft_post_id) ? $draft_post_id->get_error_message() : 'Could not insert draft post.';

            return self::error('draft_create_failed', $message);
        }

        $diff = [
            'operation' => $operation,
            'before_excerpt' => (string) $patched['before_excerpt'],
            'after_excerpt' => (string) $patched['after_excerpt'],
            'block_index' => (int) $patched['block_index'],
            'block_name' => (string) $patched['block_name'],
        ];

        $stored_spec = [
            'operation' => $operation,
            'source_revision' => $current_revision,
            'before_excerpt' => (string) ($params['before_excerpt'] ?? ''),
            'anchor_text' => isset($params['anchor_text']) && is_string($params['anchor_text']) ? $params['anchor_text'] : null,
            'target_url' => isset($params['target_url']) && is_string($params['target_url']) ? $params['target_url'] : null,
            'existing_href' => isset($params['existing_href']) && is_string($params['existing_href']) ? $params['existing_href'] : null,
            'existing_anchor' => isset($params['existing_anchor']) && is_string($params['existing_anchor']) ? $params['existing_anchor'] : null,
            'new_anchor_text' => isset($params['new_anchor_text']) && is_string($params['new_anchor_text']) ? $params['new_anchor_text'] : null,
            'rel' => array_key_exists('rel', $params) && is_string($params['rel']) ? $params['rel'] : null,
            'has_rel' => array_key_exists('rel', $params) && $params['rel'] !== null,
            'link_id' => isset($params['link_id']) && is_string($params['link_id']) ? $params['link_id'] : null,
        ];

        update_post_meta($draft_post_id, self::META_SOURCE_POST, (int) $post->ID);
        update_post_meta($draft_post_id, self::META_DIFF, $diff);
        update_post_meta($draft_post_id, self::META_PATCH_SPEC, $stored_spec);

        if ($clean_patch_id !== '') {
            update_post_meta($draft_post_id, self::META_PATCH_ID, $clean_patch_id);
        }

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $post->ID,
            'link_draft',
            [
                'draft_id' => $draft_post_id,
                'patch_id' => $clean_patch_id,
                'summary' => sprintf('Created %s link draft #%d', $operation, $draft_post_id),
            ]
        );

        return [
            'ok' => true,
            'draft_id' => $draft_post_id,
            'draft_post_id' => $draft_post_id,
            'parent_post_id' => (int) $post->ID,
            'preview_url' => (string) get_preview_post_link($draft_post_id),
            'edit_url' => (string) get_edit_post_link($draft_post_id, 'raw'),
            'before_excerpt' => $diff['before_excerpt'],
            'after_excerpt' => $diff['after_excerpt'],
            'block_index' => $diff['block_index'],
            'revision' => self::compute_revision($patched_content),
            'diff' => $diff,
        ];
    }

    /**
     * Applies a linked SEO Draft copy back onto its original published post inside wp-admin (Fable A2).
     *
     * Requires the current logged-in editor to hold `edit_post` on BOTH the draft copy and the original post.
     * Checks whether the original post changed after the draft was created:
     * - If untouched, applies the patch cleanly, creates a normal WordPress revision via `wp_update_post`,
     *   deletes the temporary draft copy, and fires the signed v2 publish webhook with `patch_id`.
     * - If another AnchorGenius draft was just applied to the same post (recorded in `_anchorgenius_last_applied_revision`),
     *   safely re-applies this draft's surgical spec onto the live content so two patches on one post compose cleanly.
     * - If a human edited the live post in the meantime, fails closed with `source_modified_conflict` without
     *   overwriting newer edits.
     *
     * @return array<string, mixed>
     */
    public static function apply_draft_to_source(int $draft_post_id): array
    {
        $draft = get_post($draft_post_id);

        if (! $draft instanceof WP_Post || ! in_array((string) $draft->post_status, ['draft', 'pending'], true)) {
            return self::error('draft_not_found', 'Linked SEO draft was not found.');
        }

        $source_id = (int) get_post_meta($draft->ID, self::META_SOURCE_POST, true);

        if ($source_id <= 0) {
            return self::error('not_a_bridge_draft', 'Post is not a linked AnchorGenius draft.');
        }

        $source = get_post($source_id);

        if (! $source instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($source)) {
            return self::error('post_not_eligible', 'Original published post is no longer eligible.');
        }

        $builder = AnchorGenius_Bridge_Auth::detect_unsupported_builder((int) $source->ID);

        if ($builder !== null) {
            return [
                'ok' => false,
                'code' => 'unsupported_builder',
                'message' => AnchorGenius_Bridge_Auth::unsupported_builder_message($builder),
                'builder' => $builder,
            ];
        }

        if (! function_exists('current_user_can') || ! current_user_can('edit_post', $source->ID) || ! current_user_can('edit_post', $draft->ID)) {
            return self::error('forbidden', 'You do not have permission to apply changes to this post.');
        }

        if (! function_exists('wp_check_post_lock') && defined('ABSPATH') && is_file(ABSPATH.'wp-admin/includes/post.php')) {
            require_once ABSPATH.'wp-admin/includes/post.php';
        }

        if (function_exists('wp_check_post_lock') && wp_check_post_lock((int) $source->ID)) {
            return self::error('post_locked', 'Another editor currently has this post open. Try applying again once they finish.');
        }

        $spec = get_post_meta($draft->ID, self::META_PATCH_SPEC, true);

        if (! is_array($spec)) {
            return self::error('missing_patch_spec', 'Draft is missing its surgical patch specification.');
        }

        $live_content = (string) $source->post_content;
        $live_revision = self::compute_revision($live_content);
        $base_revision = isset($spec['source_revision']) && is_string($spec['source_revision']) ? $spec['source_revision'] : '';
        $last_applied_revision = (string) get_post_meta($source->ID, self::META_LAST_APPLIED_REVISION, true);

        if ($base_revision === '' || ($live_revision !== $base_revision && ($last_applied_revision === '' || ! hash_equals($last_applied_revision, $live_revision)))) {
            return [
                'ok' => false,
                'code' => 'source_modified_conflict',
                'message' => 'The original post was edited after this draft was created. Review the diff and re-propose so newer edits are not overwritten.',
                'source_revision' => $live_revision,
                'draft_base_revision' => $base_revision,
            ];
        }

        $apply_params = [
            'operation' => (string) ($spec['operation'] ?? 'insert'),
            'before_excerpt' => (string) ($spec['before_excerpt'] ?? ''),
            'anchor_text' => $spec['anchor_text'] ?? null,
            'target_url' => $spec['target_url'] ?? null,
            'existing_href' => $spec['existing_href'] ?? null,
            'existing_anchor' => $spec['existing_anchor'] ?? null,
            'new_anchor_text' => $spec['new_anchor_text'] ?? null,
            'link_id' => $spec['link_id'] ?? null,
        ];

        if (! empty($spec['has_rel'])) {
            $apply_params['rel'] = $spec['rel'] ?? '';
        }

        $reapplied = self::apply_operation($live_content, $apply_params);

        if (empty($reapplied['ok'])) {
            return [
                'ok' => false,
                'code' => 'source_modified_conflict',
                'message' => 'Draft patch no longer matches the live post uniquely: '.(string) ($reapplied['message'] ?? 'conflict'),
                'reason' => (string) ($reapplied['code'] ?? 'conflict'),
            ];
        }

        $new_content = (string) $reapplied['content'];
        $baseline_content = self::content_has_blocks($live_content)
            ? serialize_blocks(parse_blocks($live_content))
            : $live_content;

        $verified_single_excerpt = self::is_exact_single_excerpt_substitution(
            $live_content,
            $new_content,
            (string) ($reapplied['raw_before'] ?? ''),
            (string) ($reapplied['after_excerpt'] ?? '')
        ) || ($baseline_content !== $live_content && self::is_exact_single_excerpt_substitution(
            $baseline_content,
            $new_content,
            (string) ($reapplied['raw_before'] ?? ''),
            (string) ($reapplied['after_excerpt'] ?? '')
        ));

        if (! $verified_single_excerpt) {
            return self::error('apply_verification_failed', 'Patched content failed single-excerpt safety verification.');
        }

        AnchorGenius_Bridge_Webhook::suppress_transition_hook(true);

        try {
            $update_result = self::insert_or_update_post_preserving_markup([
                'ID' => (int) $source->ID,
                'post_content' => wp_slash($new_content),
            ], is_update: true, verified_single_excerpt: true);
        } finally {
            AnchorGenius_Bridge_Webhook::suppress_transition_hook(false);
        }

        if (is_wp_error($update_result) || (int) $update_result <= 0) {
            $message = is_wp_error($update_result) ? $update_result->get_error_message() : 'Could not update original post.';

            return self::error('apply_failed', $message);
        }

        $saved_post = get_post((int) $source->ID);
        $saved_content = $saved_post instanceof WP_Post ? (string) $saved_post->post_content : $new_content;
        $new_revision = self::compute_revision($saved_content);
        update_post_meta($source->ID, self::META_LAST_APPLIED_REVISION, $new_revision);

        $patch_id = (string) get_post_meta($draft->ID, self::META_PATCH_ID, true);

        // Remove the temporary draft copy so no duplicate draft lingers in wp-admin.
        // Never write META_PATCH_ID permanently onto the live published source post (H5).
        if (function_exists('wp_delete_post')) {
            wp_delete_post($draft->ID, true);
        }

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $source->ID,
            'link_applied',
            [
                'draft_id' => (int) $draft->ID,
                'patch_id' => $patch_id,
                'summary' => sprintf('Applied SEO draft #%d to original post #%d', $draft->ID, $source->ID),
            ]
        );

        $refreshed = get_post($source->ID);

        if ($refreshed instanceof WP_Post) {
            AnchorGenius_Bridge_Webhook::send_publish_event($refreshed, $patch_id);
        }

        return [
            'ok' => true,
            'post_id' => (int) $source->ID,
            'deleted_draft_id' => (int) $draft->ID,
            'patch_id' => $patch_id !== '' ? $patch_id : null,
            'revision' => $new_revision,
        ];
    }

    /**
     * Collects blocks and links from a parsed Gutenberg tree for extract_document().
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  list<array<string, mixed>>  $out_blocks
     * @param  list<array<string, mixed>>  $out_links
     */
    private static function collect_gutenberg_document(array $blocks, int &$block_index, array &$out_blocks, array &$out_links): void
    {
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            $name = isset($block['blockName']) && is_string($block['blockName']) ? $block['blockName'] : null;

            if ($name === null) {
                continue;
            }

            $current_index = $block_index;
            $block_index++;

            $editable = in_array($name, self::ELIGIBLE_BLOCKS, true);
            $inner_content = isset($block['innerContent']) && is_array($block['innerContent']) ? $block['innerContent'] : [];
            $inner_blocks = isset($block['innerBlocks']) && is_array($block['innerBlocks']) ? $block['innerBlocks'] : [];

            $html_parts = [];

            foreach ($inner_content as $chunk) {
                if (is_string($chunk) && $chunk !== '') {
                    $html_parts[] = $chunk;
                }
            }

            $joined_html = implode('', $html_parts);
            $plain = self::extract_visible_text($joined_html);

            if ($plain !== '' || $editable) {
                $out_blocks[] = [
                    'block_index' => $current_index,
                    'block_id' => sprintf('wp_%d', $current_index),
                    'block_type' => $name,
                    'field' => 'post_content',
                    'eligible' => $editable,
                    'text' => $plain,
                    'ineligible_reason' => $editable ? null : 'unsupported_block',
                ];
            }

            if ($editable && $joined_html !== '') {
                $link_ord = 0;

                foreach (self::extract_links_from_chunk($joined_html, $current_index, $link_ord) as $link_item) {
                    $out_links[] = $link_item;
                }
            }

            if ($inner_blocks !== []) {
                self::collect_gutenberg_document($inner_blocks, $block_index, $out_blocks, $out_links);
            }
        }
    }

    /**
     * Collects blocks and links from Classic HTML for extract_document().
     *
     * @param  list<array<string, mixed>>  $out_blocks
     * @param  list<array<string, mixed>>  $out_links
     */
    private static function collect_classic_document(string $content, array &$out_blocks, array &$out_links): void
    {
        $segments = self::extract_classic_prose_segments($content);
        $by_block = [];

        foreach ($segments as $segment) {
            if (! $segment['eligible']) {
                continue;
            }

            $idx = $segment['block_index'];

            if (! isset($by_block[$idx])) {
                $by_block[$idx] = [
                    'block_type' => 'classic/'.$segment['tag'],
                    'html' => '',
                ];
            }

            $by_block[$idx]['html'] .= $segment['html'];
        }

        foreach ($by_block as $idx => $entry) {
            $plain = self::extract_visible_text($entry['html']);
            $out_blocks[] = [
                'block_index' => (int) $idx,
                'block_id' => sprintf('wp_%d', (int) $idx),
                'block_type' => $entry['block_type'],
                'field' => 'post_content',
                'eligible' => true,
                'text' => $plain,
                'ineligible_reason' => null,
            ];

            $link_ord = 0;

            foreach (self::extract_links_from_chunk($entry['html'], (int) $idx, $link_ord) as $link_item) {
                $out_links[] = $link_item;
            }
        }
    }

    /**
     * Extracts structured links from a single prose HTML chunk.
     *
     * @return list<array<string, mixed>>
     */
    private static function extract_links_from_chunk(string $html, int $block_index, int &$link_ord): array
    {
        $parsed_links = self::find_links_in_chunk($html);
        $plain_block = self::extract_visible_text($html);
        $items = [];

        foreach ($parsed_links as $link) {
            $occ = $link_ord;
            $link_id = sprintf('lnk_%d_%d', $block_index, $link_ord++);
            $items[] = [
                'link_id' => $link_id,
                'block_index' => $block_index,
                'block_id' => sprintf('wp_%d', $block_index),
                'field' => 'post_content',
                'href' => $link['href'],
                'anchor_text' => $link['anchor_text'],
                'rel' => $link['rel'],
                'context_excerpt' => function_exists('mb_substr') ? mb_substr($plain_block, 0, 280, 'UTF-8') : substr($plain_block, 0, 280),
                'occurrence' => $occ,
                'editable' => $link['editable'],
                'supports_rel' => true,
            ];
        }

        return $items;
    }

    /**
     * Applies insert, update, or remove to Gutenberg block content via parse_blocks() / serialize_blocks().
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function apply_gutenberg_operation(string $content, string $operation, array $params): array
    {
        $blocks = parse_blocks($content);
        $block_index = 0;
        $state = [
            'matches' => [],
            'linked' => false,
            'unsupported' => false,
            'link_not_found' => false,
            'link_ambiguous' => false,
            'anchor_ambiguous' => false,
            'anchor_not_in_excerpt' => false,
            'image_link' => false,
        ];

        self::scan_block_tree($blocks, [], $block_index, $operation, $params, $state);

        $decision = self::evaluate_scan_state($state, $operation);

        if ($decision !== true) {
            return $decision;
        }

        $match = $state['matches'][0];
        self::apply_block_replacement(
            $blocks,
            $match['path'],
            $match['chunk_index'],
            $match['offset'],
            $match['raw_length'],
            $match['after_excerpt']
        );

        $serialized = serialize_blocks($blocks);

        return [
            'ok' => true,
            'content' => $serialized,
            'raw_before' => $match['raw_before'],
            'before_excerpt' => (string) $params['before_excerpt'],
            'after_excerpt' => $match['after_excerpt'],
            'block_index' => $match['block_index'],
            'block_name' => $match['block_name'],
            'mode' => 'blocks',
            'revision' => self::compute_revision($serialized),
        ];
    }

    /**
     * Recursively walks parsed Gutenberg blocks to collect eligible matches and refusal diagnostics.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  list<int>  $path
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $state
     */
    private static function scan_block_tree(
        array $blocks,
        array $path,
        int &$block_index,
        string $operation,
        array $params,
        array &$state
    ): void {
        $before_excerpt = (string) ($params['before_excerpt'] ?? '');

        foreach ($blocks as $idx => $block) {
            if (! is_array($block)) {
                continue;
            }

            $name = isset($block['blockName']) && is_string($block['blockName']) ? $block['blockName'] : null;
            $current_path = array_merge($path, [(int) $idx]);

            if ($name === null) {
                continue;
            }

            $current_block_index = $block_index;
            $block_index++;

            $inner_content = isset($block['innerContent']) && is_array($block['innerContent']) ? $block['innerContent'] : [];
            $inner_blocks = isset($block['innerBlocks']) && is_array($block['innerBlocks']) ? $block['innerBlocks'] : [];

            if (in_array($name, self::ELIGIBLE_BLOCKS, true)) {
                $link_ord = 0;

                foreach ($inner_content as $chunk_index => $chunk) {
                    if (! is_string($chunk) || $chunk === '') {
                        continue;
                    }

                    $scan = self::scan_prose_chunk_operation($chunk, $current_block_index, $link_ord, $operation, $params);

                    foreach ($scan['matches'] as $match) {
                        $state['matches'][] = [
                            'path' => $current_path,
                            'chunk_index' => (int) $chunk_index,
                            'offset' => $match['offset'],
                            'raw_length' => $match['raw_length'],
                            'raw_before' => $match['raw_before'],
                            'after_excerpt' => $match['after_excerpt'],
                            'block_index' => $current_block_index,
                            'block_name' => $name,
                        ];
                    }

                    foreach (['linked', 'unsupported', 'link_not_found', 'link_ambiguous', 'anchor_ambiguous', 'anchor_not_in_excerpt', 'image_link'] as $flag) {
                        if (! empty($scan[$flag])) {
                            $state[$flag] = true;
                        }
                    }
                }
            } else {
                foreach ($inner_content as $chunk) {
                    if (! is_string($chunk) || $chunk === '') {
                        continue;
                    }

                    if (self::contains_in_ineligible_html($chunk, $before_excerpt)) {
                        $state['unsupported'] = true;
                    }
                }
            }

            if ($inner_blocks !== []) {
                self::scan_block_tree($inner_blocks, $current_path, $block_index, $operation, $params, $state);
            }
        }
    }

    /**
     * Applies insert, update, or remove to Classic Editor HTML content using a nesting-aware balanced scanner.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function apply_classic_operation(string $content, string $operation, array $params): array
    {
        $before_excerpt = (string) ($params['before_excerpt'] ?? '');
        $state = [
            'matches' => [],
            'linked' => false,
            'unsupported' => false,
            'link_not_found' => false,
            'link_ambiguous' => false,
            'anchor_ambiguous' => false,
            'anchor_not_in_excerpt' => false,
            'image_link' => false,
        ];

        $segments = self::extract_classic_prose_segments($content);
        $ineligible_parts = [];
        $link_ord_by_block = [];

        foreach ($segments as $segment) {
            if (! $segment['eligible']) {
                $ineligible_parts[] = $segment['html'];

                continue;
            }

            $blk = $segment['block_index'];
            $link_ord_by_block[$blk] = $link_ord_by_block[$blk] ?? 0;

            $scan = self::scan_prose_chunk_operation($segment['html'], $blk, $link_ord_by_block[$blk], $operation, $params);

            foreach ($scan['matches'] as $match) {
                $state['matches'][] = [
                    'offset' => $segment['offset'] + $match['offset'],
                    'raw_length' => $match['raw_length'],
                    'raw_before' => $match['raw_before'],
                    'after_excerpt' => $match['after_excerpt'],
                    'block_index' => $blk,
                    'block_name' => 'classic/'.$segment['tag'],
                ];
            }

            foreach (['linked', 'unsupported', 'link_not_found', 'link_ambiguous', 'anchor_ambiguous', 'anchor_not_in_excerpt', 'image_link'] as $flag) {
                if (! empty($scan[$flag])) {
                    $state[$flag] = true;
                }
            }
        }

        if ($state['matches'] === [] && ! $state['linked'] && ! $state['unsupported'] && ! $state['image_link']) {
            $ineligible_html = implode("\n", $ineligible_parts);

            if ($ineligible_html !== '' && self::contains_in_ineligible_html($ineligible_html, $before_excerpt)) {
                $state['unsupported'] = true;
            }
        }

        $decision = self::evaluate_scan_state($state, $operation);

        if ($decision !== true) {
            return $decision;
        }

        $match = $state['matches'][0];
        $updated = substr_replace($content, $match['after_excerpt'], $match['offset'], $match['raw_length']);

        return [
            'ok' => true,
            'content' => $updated,
            'raw_before' => $match['raw_before'],
            'before_excerpt' => $before_excerpt,
            'after_excerpt' => $match['after_excerpt'],
            'block_index' => $match['block_index'],
            'block_name' => $match['block_name'],
            'mode' => 'classic',
            'revision' => self::compute_revision($updated),
        ];
    }

    /**
     * Scans a single prose HTML chunk for insert, update, or remove using visible-text offset mapping.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function scan_prose_chunk_operation(
        string $html,
        int $block_index,
        int &$link_ord,
        string $operation,
        array $params
    ): array {
        $result = [
            'matches' => [],
            'linked' => false,
            'unsupported' => false,
            'link_not_found' => false,
            'link_ambiguous' => false,
            'anchor_ambiguous' => false,
            'anchor_not_in_excerpt' => false,
            'image_link' => false,
        ];

        $before_excerpt = (string) ($params['before_excerpt'] ?? '');
        $tokens = self::tokenize_prose($html);

        // Check shortcodes and protected inline tags (<code>, <script>, etc.) first for diagnostics.
        $norm_excerpt = self::normalize_visible_text($before_excerpt);

        foreach ($tokens as $token) {
            if ($token['type'] === 'shortcode' || $token['type'] === 'protected') {
                $tok_norm = self::normalize_visible_text($token['text']);

                if ($norm_excerpt !== '' && ($tok_norm !== '' && strpos($tok_norm, $norm_excerpt) !== false || strpos($token['text'], $before_excerpt) !== false)) {
                    $result['unsupported'] = true;
                }
            }
        }

        // Build visible-text projection with raw byte ranges for every eligible/linked text run.
        $vis_map = self::build_visible_text_map($tokens);

        if ($operation === 'insert') {
            $anchor_text = (string) $params['anchor_text'];
            $safe_url = (string) self::sanitize_target_url((string) $params['target_url']);
            $rel = isset($params['rel']) && is_string($params['rel']) ? $params['rel'] : null;

            $hits = self::find_visible_excerpt_spans($vis_map, $before_excerpt);

            foreach ($hits as $hit) {
                if ($hit['touches_protected']) {
                    $result['unsupported'] = true;

                    continue;
                }

                if ($hit['touches_linked']) {
                    $result['linked'] = true;

                    continue;
                }

                $raw_slice = substr($html, $hit['raw_start'], $hit['raw_end'] - $hit['raw_start']);
                $inner_map = self::build_visible_text_map(self::tokenize_prose($raw_slice));
                $anchor_hits = self::find_visible_excerpt_spans($inner_map, $anchor_text);

                if (count($anchor_hits) === 0) {
                    $result['anchor_not_in_excerpt'] = true;

                    continue;
                }

                if (count($anchor_hits) > 1) {
                    $result['anchor_ambiguous'] = true;

                    continue;
                }

                $ah = $anchor_hits[0];

                if ($ah['touches_linked']) {
                    $result['linked'] = true;

                    continue;
                }

                if ($ah['touches_protected']) {
                    $result['unsupported'] = true;

                    continue;
                }

                // Refuse if the anchor slice crosses an unmatched inline HTML tag boundary.
                $raw_anchor_slice = substr($raw_slice, $ah['raw_start'], $ah['raw_end'] - $ah['raw_start']);

                if (self::has_unbalanced_tags($raw_anchor_slice)) {
                    $result['unsupported'] = true;

                    continue;
                }

                $anchor_html = self::build_anchor_html_with_raw_inner($raw_anchor_slice, $safe_url, $rel);
                $after_excerpt = substr_replace($raw_slice, $anchor_html, $ah['raw_start'], $ah['raw_end'] - $ah['raw_start']);

                $result['matches'][] = [
                    'offset' => $hit['raw_start'],
                    'raw_length' => $hit['raw_end'] - $hit['raw_start'],
                    'raw_before' => $raw_slice,
                    'after_excerpt' => $after_excerpt,
                ];
            }

            return $result;
        }

        // Update or Remove operation: enumerate links inside this chunk with stable link_ids.
        $chunk_links = self::find_links_in_chunk($html);
        $annotated_links = [];

        foreach ($chunk_links as $lnk) {
            $lnk['link_id'] = sprintf('lnk_%d_%d', $block_index, $link_ord++);
            $annotated_links[] = $lnk;
        }

        $hits = self::find_visible_excerpt_spans($vis_map, $before_excerpt);

        // Also allow raw excerpt match when caller supplied exact HTML excerpt containing <a ...>.
        if ($hits === [] && strpos($before_excerpt, '<a') !== false) {
            foreach (self::find_all_positions($html, $before_excerpt) as $pos) {
                $hits[] = [
                    'raw_start' => $pos,
                    'raw_end' => $pos + strlen($before_excerpt),
                    'touches_linked' => true,
                    'touches_protected' => false,
                ];
            }
        }

        $target_link_id = isset($params['link_id']) && is_string($params['link_id']) && trim($params['link_id']) !== ''
            ? trim($params['link_id'])
            : null;
        $existing_href = isset($params['existing_href']) && is_string($params['existing_href']) && trim($params['existing_href']) !== ''
            ? trim($params['existing_href'])
            : null;
        $existing_anchor = isset($params['existing_anchor']) && is_string($params['existing_anchor']) && trim($params['existing_anchor']) !== ''
            ? self::normalize_visible_text($params['existing_anchor'])
            : null;

        foreach ($hits as $hit) {
            if ($hit['touches_protected']) {
                $result['unsupported'] = true;

                continue;
            }

            // Expand raw bounds slightly if the visible text hit starts/ends inside an <a> tag's inner text
            // so the enclosing <a ...>...</a> tag is included in the replaced excerpt.
            $raw_start = $hit['raw_start'];
            $raw_end = $hit['raw_end'];
            $candidates = [];

            foreach ($annotated_links as $lnk) {
                $overlaps = $lnk['raw_start'] < $raw_end && $lnk['raw_end'] > $raw_start;

                if (! $overlaps) {
                    continue;
                }

                if ($target_link_id !== null && $lnk['link_id'] !== $target_link_id) {
                    continue;
                }

                if ($existing_href !== null && ! self::hrefs_match($lnk['href'], $existing_href)) {
                    continue;
                }

                if ($existing_anchor !== null && self::normalize_visible_text($lnk['anchor_text']) !== $existing_anchor) {
                    continue;
                }

                $candidates[] = $lnk;
            }

            if ($candidates === []) {
                $result['link_not_found'] = true;

                continue;
            }

            if (count($candidates) > 1) {
                $result['link_ambiguous'] = true;

                continue;
            }

            $chosen = $candidates[0];

            if (! $chosen['editable']) {
                $result['image_link'] = true;

                continue;
            }

            $slice_start = min($raw_start, $chosen['raw_start']);
            $slice_end = max($raw_end, $chosen['raw_end']);
            $raw_slice = substr($html, $slice_start, $slice_end - $slice_start);
            $rel_offset = $chosen['raw_start'] - $slice_start;
            $rel_length = $chosen['raw_end'] - $chosen['raw_start'];

            if ($operation === 'remove') {
                $replacement_link = $chosen['inner_html'];
            } else {
                $new_href = isset($params['target_url']) && is_string($params['target_url']) && trim($params['target_url']) !== ''
                    ? (string) self::sanitize_target_url($params['target_url'])
                    : null;
                $new_anchor = isset($params['new_anchor_text']) && is_string($params['new_anchor_text']) && trim($params['new_anchor_text']) !== ''
                    ? $params['new_anchor_text']
                    : null;
                $has_rel = array_key_exists('rel', $params) && $params['rel'] !== null;
                $new_rel = $has_rel ? (is_string($params['rel']) ? $params['rel'] : '') : null;

                $replacement_link = self::rewrite_anchor_tag($chosen, $new_href, $new_anchor, $has_rel, $new_rel);
            }

            $after_excerpt = substr_replace($raw_slice, $replacement_link, $rel_offset, $rel_length);

            $result['matches'][] = [
                'offset' => $slice_start,
                'raw_length' => $slice_end - $slice_start,
                'raw_before' => $raw_slice,
                'after_excerpt' => $after_excerpt,
            ];
        }

        return $result;
    }

    /**
     * Finds all `<a ...>...</a>` elements in a prose chunk with quote-aware tag parsing.
     *
     * @return list<array{raw_start: int, raw_end: int, open_tag: string, inner_html: string, href: string, rel: ?string, anchor_text: string, editable: bool}>
     */
    private static function find_links_in_chunk(string $html): array
    {
        $links = [];
        $len = strlen($html);
        $cursor = 0;
        $open_pattern = '/<a\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i';

        while ($cursor < $len && preg_match($open_pattern, $html, $m, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $open_tag = $m[0][0];
            $start = (int) $m[0][1];
            $attr_str = $m[1][0];
            $after_open = $start + strlen($open_tag);

            if (preg_match('/<\/a\s*>/i', $html, $close_m, PREG_OFFSET_CAPTURE, $after_open) !== 1) {
                $cursor = $after_open;

                continue;
            }

            $close_pos = (int) $close_m[0][1];
            $end = $close_pos + strlen($close_m[0][0]);
            $inner_html = substr($html, $after_open, $close_pos - $after_open);

            $href = self::extract_html_attribute($attr_str, 'href');
            $rel = self::extract_html_attribute($attr_str, 'rel');
            $anchor_text = self::extract_visible_text($inner_html);

            // Refuse image-only / media / interactive links from automated text updates or unlinking.
            $has_non_text_media = preg_match('/<(?:img|picture|svg|video|audio|iframe|figure|button)\b/i', $inner_html) === 1;
            $editable = ! $has_non_text_media && $anchor_text !== '';

            $links[] = [
                'raw_start' => $start,
                'raw_end' => $end,
                'open_tag' => $open_tag,
                'inner_html' => $inner_html,
                'href' => html_entity_decode((string) ($href ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'rel' => $rel !== null && trim($rel) !== '' ? trim($rel) : null,
                'anchor_text' => $anchor_text,
                'editable' => $editable,
            ];

            $cursor = $end;
        }

        return $links;
    }

    /**
     * Rewrites href, rel, and/or inner text of an existing `<a>` element while preserving unrelated attributes
     * (including data-href and data-rel) and avoiding regex backreference interpretation in URLs.
     *
     * @param  array{open_tag: string, inner_html: string}  $link
     */
    private static function rewrite_anchor_tag(
        array $link,
        ?string $new_href,
        ?string $new_anchor,
        bool $has_rel,
        ?string $new_rel
    ): string {
        $open_tag = $link['open_tag'];

        if (preg_match('/^(<a\b)([\s\S]*)(>)$/i', $open_tag, $tag_parts) === 1) {
            $prefix = $tag_parts[1];
            $attr_str = $tag_parts[2];
            $suffix = $tag_parts[3];
            $attr_pattern = '/(^|\s)([a-zA-Z_:][a-zA-Z0-9_.:-]*)(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/';

            if ($new_href !== null) {
                $replaced_href = false;
                $attr_str = (string) preg_replace_callback(
                    $attr_pattern,
                    static function (array $m) use ($new_href, &$replaced_href): string {
                        if (! $replaced_href && strtolower($m[2]) === 'href') {
                            $replaced_href = true;

                            return $m[1].'href="'.$new_href.'"';
                        }

                        return $m[0];
                    },
                    $attr_str
                );

                if (! $replaced_href) {
                    $attr_str .= ' href="'.$new_href.'"';
                }
            }

            if ($has_rel) {
                $clean_rel = self::sanitize_rel((string) ($new_rel ?? ''));

                if ($clean_rel === '') {
                    $attr_str = (string) preg_replace_callback(
                        $attr_pattern,
                        static function (array $m): string {
                            if (strtolower($m[2]) === 'rel') {
                                return '';
                            }

                            return $m[0];
                        },
                        $attr_str
                    );
                } else {
                    $escaped_rel = function_exists('esc_attr')
                        ? esc_attr($clean_rel)
                        : htmlspecialchars($clean_rel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $replaced_rel = false;
                    $attr_str = (string) preg_replace_callback(
                        $attr_pattern,
                        static function (array $m) use ($escaped_rel, &$replaced_rel): string {
                            if (! $replaced_rel && strtolower($m[2]) === 'rel') {
                                $replaced_rel = true;

                                return $m[1].'rel="'.$escaped_rel.'"';
                            }

                            return $m[0];
                        },
                        $attr_str
                    );

                    if (! $replaced_rel) {
                        $attr_str .= ' rel="'.$escaped_rel.'"';
                    }
                }
            }

            $open_tag = $prefix.$attr_str.$suffix;
        }

        $inner = $link['inner_html'];

        if ($new_anchor !== null) {
            $inner = function_exists('esc_html')
                ? esc_html($new_anchor)
                : htmlspecialchars($new_anchor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return $open_tag.$inner.'</a>';
    }

    /**
     * Extracts a single attribute value from an HTML opening tag's attribute substring
     * without matching hyphenated prefixes like data-href or data-rel.
     */
    private static function extract_html_attribute(string $attr_str, string $name): ?string
    {
        $target = strtolower($name);
        $pattern = '/([a-zA-Z_:][a-zA-Z0-9_.:-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';

        if (preg_match_all($pattern, $attr_str, $matches, PREG_SET_ORDER) === false) {
            return null;
        }

        foreach ($matches as $m) {
            if (strtolower($m[1]) !== $target) {
                continue;
            }

            if (isset($m[2]) && $m[2] !== '') {
                return $m[2];
            }

            if (isset($m[3]) && $m[3] !== '') {
                return $m[3];
            }

            if (isset($m[4]) && $m[4] !== '') {
                return $m[4];
            }

            return '';
        }

        return null;
    }

    /**
     * Compares two link href strings tolerating decoded entities and trailing slash normalization on identical paths.
     */
    private static function hrefs_match(string $actual, string $expected): bool
    {
        $a = trim($actual);
        $e = trim($expected);

        if ($a === $e) {
            return true;
        }

        return rtrim($a, '/') === rtrim($e, '/');
    }

    /**
     * Builds a normalized visible-text string plus per-character raw byte offset map from prose tokens.
     *
     * @param  list<array{type: string, text: string, offset: int}>  $tokens
     * @return array{norm: string, starts: list<int>, ends: list<int>, linked: list<bool>, protected: list<bool>}
     */
    private static function build_visible_text_map(array $tokens): array
    {
        $norm = '';
        $starts = [];
        $ends = [];
        $linked = [];
        $protected = [];
        $prev_space = true;

        foreach ($tokens as $token) {
            if ($token['type'] === 'tag') {
                if (preg_match('/^<br\b/i', $token['text']) === 1 && ! $prev_space) {
                    $norm .= ' ';
                    $starts[] = $token['offset'];
                    $ends[] = $token['offset'] + strlen($token['text']);
                    $linked[] = false;
                    $protected[] = false;
                    $prev_space = true;
                }

                continue;
            }

            if ($token['type'] === 'shortcode') {
                // Shortcodes break eligible continuity; emit a sentinel space marked protected.
                if (! $prev_space) {
                    $norm .= ' ';
                    $starts[] = $token['offset'];
                    $ends[] = $token['offset'] + strlen($token['text']);
                    $linked[] = false;
                    $protected[] = true;
                    $prev_space = true;
                }

                continue;
            }

            $is_linked = $token['type'] === 'linked';
            $is_protected = $token['type'] === 'protected';
            $text = $token['text'];
            $base_offset = $token['offset'];
            $len = strlen($text);
            $i = 0;

            while ($i < $len) {
                $unit_start = $base_offset + $i;

                // Decode HTML entity atomically so its raw range covers the full `&...;` sequence.
                if ($text[$i] === '&' && preg_match('/^&(?:#\d+|#x[0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]{1,31});/', substr($text, $i, 40), $em) === 1) {
                    $raw_unit = $em[0];
                    $unit_len = strlen($raw_unit);
                    $decoded = html_entity_decode($raw_unit, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                } else {
                    // Read one UTF-8 character.
                    $byte = ord($text[$i]);

                    if ($byte < 0x80) {
                        $unit_len = 1;
                    } elseif (($byte & 0xE0) === 0xC0) {
                        $unit_len = 2;
                    } elseif (($byte & 0xF0) === 0xE0) {
                        $unit_len = 3;
                    } elseif (($byte & 0xF8) === 0xF0) {
                        $unit_len = 4;
                    } else {
                        $unit_len = 1;
                    }

                    $raw_unit = substr($text, $i, $unit_len);
                    $decoded = $raw_unit;
                }

                $unit_end = $unit_start + $unit_len;
                $i += $unit_len;

                $normalized = self::normalize_char_unit($decoded);

                if ($normalized === ' ') {
                    if ($prev_space) {
                        continue;
                    }

                    $norm .= ' ';
                    $starts[] = $unit_start;
                    $ends[] = $unit_end;
                    $linked[] = $is_linked;
                    $protected[] = $is_protected;
                    $prev_space = true;

                    continue;
                }

                $norm_len = strlen($normalized);

                for ($b = 0; $b < $norm_len; $b++) {
                    $norm .= $normalized[$b];
                    $starts[] = $unit_start;
                    $ends[] = $unit_end;
                    $linked[] = $is_linked;
                    $protected[] = $is_protected;
                }

                $prev_space = false;
            }
        }

        // Trim trailing normalized space.
        $total = strlen($norm);

        while ($total > 0 && $norm[$total - 1] === ' ') {
            $norm = substr($norm, 0, -1);
            array_pop($starts);
            array_pop($ends);
            array_pop($linked);
            array_pop($protected);
            $total--;
        }

        return [
            'norm' => $norm,
            'starts' => $starts,
            'ends' => $ends,
            'linked' => $linked,
            'protected' => $protected,
        ];
    }

    /**
     * Finds all occurrences of $needle inside a visible-text map and returns exact raw byte ranges.
     *
     * @param  array{norm: string, starts: list<int>, ends: list<int>, linked: list<bool>, protected: list<bool>}  $map
     * @return list<array{raw_start: int, raw_end: int, touches_linked: bool, touches_protected: bool}>
     */
    private static function find_visible_excerpt_spans(array $map, string $needle): array
    {
        $norm_needle = self::normalize_visible_text($needle);

        if ($norm_needle === '' || $map['norm'] === '') {
            return [];
        }

        $hits = [];
        $needle_len = strlen($norm_needle);
        $offset = 0;

        while (false !== ($pos = strpos($map['norm'], $norm_needle, $offset))) {
            $end_idx = $pos + $needle_len - 1;

            if (! isset($map['starts'][$pos], $map['ends'][$end_idx])) {
                break;
            }

            $touches_linked = false;
            $touches_protected = false;

            for ($k = $pos; $k <= $end_idx; $k++) {
                if (! empty($map['linked'][$k])) {
                    $touches_linked = true;
                }

                if (! empty($map['protected'][$k])) {
                    $touches_protected = true;
                }
            }

            $hits[] = [
                'raw_start' => $map['starts'][$pos],
                'raw_end' => $map['ends'][$end_idx],
                'touches_linked' => $touches_linked,
                'touches_protected' => $touches_protected,
            ];

            $offset = $pos + 1;
        }

        return $hits;
    }

    /**
     * Normalizes a single decoded character or entity for visible-text matching.
     */
    private static function normalize_char_unit(string $ch): string
    {
        // Smart quotes & apostrophes.
        if ($ch === "\u{2018}" || $ch === "\u{2019}" || $ch === "\u{2032}") {
            return "'";
        }

        if ($ch === "\u{201C}" || $ch === "\u{201D}" || $ch === "\u{2033}") {
            return '"';
        }

        // Any ASCII whitespace or NBSP / Unicode spaces collapse to single ASCII space.
        if (preg_match('/^[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+$/u', $ch) === 1) {
            return ' ';
        }

        return $ch;
    }

    /**
     * Normalizes a plain or lightly formatted string for visible-text matching.
     */
    public static function normalize_visible_text(string $text): string
    {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = str_replace(["\u{2018}", "\u{2019}", "\u{2032}"], "'", $decoded);
        $decoded = str_replace(["\u{201C}", "\u{201D}", "\u{2033}"], '"', $decoded);
        $collapsed = preg_replace('/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u', ' ', $decoded);

        return trim(is_string($collapsed) ? $collapsed : $decoded);
    }

    /**
     * Extracts clean visible text from an HTML snippet (excluding HTML comments and shortcodes).
     */
    private static function extract_visible_text(string $html): string
    {
        $no_comments = preg_replace('/<!--.*?-->/s', '', $html);
        $plain = strip_tags(is_string($no_comments) ? $no_comments : $html);

        return self::normalize_visible_text($plain);
    }

    /**
     * Checks whether a raw inline HTML slice contains unbalanced opening/closing tags.
     */
    private static function has_unbalanced_tags(string $slice): bool
    {
        if (strpos($slice, '<') === false) {
            return false;
        }

        $stack = [];
        $void_tags = ['br', 'img', 'hr', 'wbr', 'input', 'meta', 'link'];

        if (preg_match_all('/<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*(\/?)>/s', $slice, $matches, PREG_SET_ORDER) === false) {
            return false;
        }

        foreach ($matches as $m) {
            $is_closing = $m[1] === '/';
            $tag = strtolower($m[2]);
            $self_closing = $m[3] === '/' || in_array($tag, $void_tags, true);

            if ($self_closing) {
                continue;
            }

            if (! $is_closing) {
                $stack[] = $tag;
            } else {
                if ($stack === [] || array_pop($stack) !== $tag) {
                    return true;
                }
            }
        }

        return $stack !== [];
    }

    /**
     * Applies a verified byte-offset replacement inside a nested Gutenberg block.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  list<int>  $path
     */
    private static function apply_block_replacement(
        array &$blocks,
        array $path,
        int $chunk_index,
        int $offset,
        int $length,
        string $replacement
    ): void {
        $head = array_shift($path);

        if ($head === null || ! isset($blocks[$head]) || ! is_array($blocks[$head])) {
            return;
        }

        if ($path !== []) {
            if (isset($blocks[$head]['innerBlocks']) && is_array($blocks[$head]['innerBlocks'])) {
                self::apply_block_replacement($blocks[$head]['innerBlocks'], $path, $chunk_index, $offset, $length, $replacement);
            }

            return;
        }

        if (! isset($blocks[$head]['innerContent'][$chunk_index]) || ! is_string($blocks[$head]['innerContent'][$chunk_index])) {
            return;
        }

        $chunk = $blocks[$head]['innerContent'][$chunk_index];
        $blocks[$head]['innerContent'][$chunk_index] = substr_replace($chunk, $replacement, $offset, $length);

        $html_parts = [];

        foreach ($blocks[$head]['innerContent'] as $part) {
            if (is_string($part)) {
                $html_parts[] = $part;
            }
        }

        $blocks[$head]['innerHTML'] = implode('', $html_parts);
    }

    /**
     * Splits Classic HTML into balanced direct prose segments inside <p>/<li> containers,
     * top-level wpautop-stripped paragraphs separated by blank lines, and ineligible chunks
     * outside them, properly handling nested <ul>/<ol>/<li> trees.
     *
     * @return list<array{eligible: bool, tag: string, block_index: int, offset: int, html: string}>
     */
    private static function extract_classic_prose_segments(string $content): array
    {
        $segments = [];
        $length = strlen($content);
        $cursor = 0;
        $next_block_index = 0;

        /** @var list<array{tag: string, block_index: int, eligible: bool}> $stack */
        $stack = [];
        $protected_depth = 0;

        $segment_start = 0;
        $current_state = ['eligible' => false, 'tag' => '', 'block_index' => -1];

        $emit_top_level = static function (int $start, int $end) use ($content, &$segments, &$next_block_index): void {
            if ($end <= $start) {
                return;
            }

            $raw = substr($content, $start, $end - $start);
            $parts = preg_split('/\r?\n[ \t]*\r?\n/', $raw, -1, PREG_SPLIT_OFFSET_CAPTURE);

            if (! is_array($parts)) {
                $parts = [[$raw, 0]];
            }

            foreach ($parts as $part) {
                $chunk = $part[0];
                $chunk_offset = $start + (int) $part[1];

                if (trim($chunk) === '') {
                    continue;
                }

                if (self::chunk_has_eligible_prose($chunk)) {
                    $segments[] = [
                        'eligible' => true,
                        'tag' => 'p',
                        'block_index' => $next_block_index++,
                        'offset' => $chunk_offset,
                        'html' => $chunk,
                    ];
                } else {
                    $segments[] = [
                        'eligible' => false,
                        'tag' => '',
                        'block_index' => -1,
                        'offset' => $chunk_offset,
                        'html' => $chunk,
                    ];
                }
            }
        };

        $flush = static function (int $end) use ($content, &$segments, &$segment_start, &$current_state, &$stack, &$protected_depth, $emit_top_level): void {
            if ($end <= $segment_start) {
                return;
            }

            if ($stack === [] && $protected_depth === 0) {
                $emit_top_level($segment_start, $end);
                $segment_start = $end;

                return;
            }

            $segments[] = [
                'eligible' => $current_state['eligible'],
                'tag' => $current_state['tag'],
                'block_index' => $current_state['block_index'],
                'offset' => $segment_start,
                'html' => substr($content, $segment_start, $end - $segment_start),
            ];
            $segment_start = $end;
        };

        $compute_state = static function (array $stack, int $protected_depth): array {
            if ($protected_depth > 0 || $stack === []) {
                return ['eligible' => false, 'tag' => '', 'block_index' => -1];
            }

            $top = $stack[count($stack) - 1];

            if (! $top['eligible']) {
                return ['eligible' => false, 'tag' => '', 'block_index' => -1];
            }

            return ['eligible' => true, 'tag' => $top['tag'], 'block_index' => $top['block_index']];
        };

        $boundary_tags = [
            'p', 'li', 'ul', 'ol', 'div', 'blockquote', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
            'caption', 'section', 'article', 'aside', 'header', 'footer', 'nav', 'main', 'figure', 'figcaption',
            'form', 'fieldset', 'dl', 'dt', 'dd', 'address', 'details', 'summary', 'hr',
        ];
        $protected_tags = [
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'script', 'style', 'textarea', 'svg', 'noscript',
            'title', 'head', 'button', 'option', 'select', 'iframe', 'video', 'audio', 'object', 'embed', 'canvas',
        ];
        $void_tags = ['hr', 'br', 'img', 'input', 'meta', 'link', 'source', 'track', 'wbr', 'area', 'base', 'col', 'embed', 'param'];

        // Quote-aware tag pattern so attributes containing '>' do not terminate the tag early.
        $pattern = '/<!--.*?-->|<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s';

        while ($cursor < $length && preg_match($pattern, $content, $m, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $full = $m[0][0];
            $pos = (int) $m[0][1];
            $end = $pos + strlen($full);

            if (str_starts_with($full, '<!--')) {
                if ($stack === [] && $protected_depth === 0) {
                    $flush($pos);
                    $segments[] = [
                        'eligible' => false,
                        'tag' => '',
                        'block_index' => -1,
                        'offset' => $pos,
                        'html' => $full,
                    ];
                    $segment_start = $end;
                }

                $cursor = $end;

                continue;
            }

            $is_closing = $m[1][0] === '/';
            $tag = strtolower($m[2][0]);
            $self_closing = str_ends_with(trim($full), '/>') || in_array($tag, $void_tags, true);

            $is_boundary_tag = in_array($tag, $boundary_tags, true);
            $is_protected_tag = in_array($tag, $protected_tags, true);

            if (! $is_boundary_tag && ! $is_protected_tag) {
                $cursor = $end;

                continue;
            }

            $flush($pos);

            if ($is_protected_tag) {
                if ($is_closing) {
                    $protected_depth = max(0, $protected_depth - 1);
                } elseif (! $self_closing) {
                    $protected_depth++;
                }
            } elseif ($is_boundary_tag) {
                if ($is_closing) {
                    for ($i = count($stack) - 1; $i >= 0; $i--) {
                        if ($stack[$i]['tag'] === $tag) {
                            array_splice($stack, $i);
                            break;
                        }
                    }
                } elseif (! $self_closing) {
                    $eligible = in_array($tag, ['p', 'li'], true);
                    $idx = $eligible ? $next_block_index++ : -1;
                    $stack[] = ['tag' => $tag, 'block_index' => $idx, 'eligible' => $eligible];
                }
            }

            $segments[] = [
                'eligible' => false,
                'tag' => '',
                'block_index' => -1,
                'offset' => $pos,
                'html' => $full,
            ];
            $segment_start = $end;
            $current_state = $compute_state($stack, $protected_depth);
            $cursor = $end;
        }

        $flush($length);

        return $segments;
    }

    /**
     * Checks whether a top-level Classic Editor chunk contains non-whitespace eligible or linked text
     * (excluding standalone shortcodes, HTML comments, protected tags, and media-only tags).
     */
    private static function chunk_has_eligible_prose(string $chunk): bool
    {
        foreach (self::tokenize_prose($chunk) as $token) {
            if (($token['type'] === 'eligible' || $token['type'] === 'linked') && trim($token['text']) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Tokenizes prose HTML into quote-aware tags, shortcodes, linked text, protected text, and eligible text.
     *
     * @return list<array{type: string, text: string, offset: int}>
     */
    private static function tokenize_prose(string $html): array
    {
        $tokens = [];
        $length = strlen($html);
        $cursor = 0;
        $a_depth = 0;
        $protected_depth = 0;
        $pattern = '/<!--.*?-->|<\/?[a-zA-Z][a-zA-Z0-9]*(?:\s+(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?\/?>|\[(\/?)([a-zA-Z0-9_-]+)(?:[^\]]*)\]/s';

        while ($cursor < $length) {
            if (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
                self::push_text_token($tokens, substr($html, $cursor), $cursor, $a_depth, $protected_depth);
                break;
            }

            $full_match = $match[0][0];
            $match_pos = (int) $match[0][1];

            if ($match_pos > $cursor) {
                self::push_text_token($tokens, substr($html, $cursor, $match_pos - $cursor), $cursor, $a_depth, $protected_depth);
            }

            if ($full_match[0] === '[') {
                $is_closing = isset($match[1][0]) && $match[1][0] === '/';
                $sc_name = isset($match[2][0]) ? $match[2][0] : '';
                $after_open = $match_pos + strlen($full_match);

                if (! $is_closing && $sc_name !== '') {
                    $close_pattern = '/\[\/'.preg_quote($sc_name, '/').'\s*\]/i';

                    if (preg_match($close_pattern, $html, $close_match, PREG_OFFSET_CAPTURE, $after_open) === 1) {
                        $end_pos = (int) $close_match[0][1] + strlen($close_match[0][0]);
                        $tokens[] = [
                            'type' => 'shortcode',
                            'text' => substr($html, $match_pos, $end_pos - $match_pos),
                            'offset' => $match_pos,
                        ];
                        $cursor = $end_pos;

                        continue;
                    }
                }

                $tokens[] = [
                    'type' => 'shortcode',
                    'text' => $full_match,
                    'offset' => $match_pos,
                ];
                $cursor = $after_open;

                continue;
            }

            $tokens[] = [
                'type' => 'tag',
                'text' => $full_match,
                'offset' => $match_pos,
            ];

            $self_closing = str_ends_with(trim($full_match), '/>');

            if (! $self_closing && preg_match('/^<a(?:\s|>)/i', $full_match) === 1) {
                $a_depth++;
            } elseif (preg_match('/^<\/a\s*>/i', $full_match) === 1) {
                $a_depth = max(0, $a_depth - 1);
            } elseif (! $self_closing && preg_match('/^<(?:code|pre|script|style|button|option|select|svg|textarea|noscript)(?:\s|>)/i', $full_match) === 1) {
                $protected_depth++;
            } elseif (preg_match('/^<\/(?:code|pre|script|style|button|option|select|svg|textarea|noscript)\s*>/i', $full_match) === 1) {
                $protected_depth = max(0, $protected_depth - 1);
            }

            $cursor = $match_pos + strlen($full_match);
        }

        return $tokens;
    }

    /**
     * Appends a classified plain-text token.
     *
     * @param  list<array{type: string, text: string, offset: int}>  $tokens
     */
    private static function push_text_token(
        array &$tokens,
        string $text,
        int $offset,
        int $a_depth,
        int $protected_depth
    ): void {
        if ($text === '') {
            return;
        }

        $type = 'eligible';

        if ($a_depth > 0) {
            $type = 'linked';
        } elseif ($protected_depth > 0) {
            $type = 'protected';
        }

        $tokens[] = [
            'type' => $type,
            'text' => $text,
            'offset' => $offset,
        ];
    }

    /**
     * Evaluates scan results and enforces fail-closed exact unique matching.
     *
     * @param  array<string, mixed>  $state
     * @return true|array<string, mixed>
     */
    private static function evaluate_scan_state(array $state, string $operation)
    {
        $count = count($state['matches']);

        if ($count === 1) {
            return true;
        }

        if ($count > 1) {
            return self::error(
                'excerpt_ambiguous',
                'Excerpt matched more than once in eligible prose blocks. Provide a longer unique excerpt.'
            );
        }

        if (! empty($state['image_link'])) {
            return self::error(
                'unsupported_block',
                'Image or media links cannot be updated or unlinked automatically.'
            );
        }

        if (! empty($state['link_ambiguous'])) {
            return self::error(
                'link_ambiguous',
                'More than one matching link was found inside the excerpt. Specify link_id or a narrower excerpt.'
            );
        }

        if (! empty($state['link_not_found']) && $operation !== 'insert') {
            return self::error(
                'link_not_found',
                'No matching link was found inside the matched excerpt.'
            );
        }

        if (! empty($state['anchor_ambiguous'])) {
            return self::error(
                'anchor_ambiguous',
                'Anchor text occurred more than once inside the matched excerpt.'
            );
        }

        if (! empty($state['anchor_not_in_excerpt'])) {
            return self::error(
                'anchor_not_in_excerpt',
                'Anchor text was not found inside the matched excerpt.'
            );
        }

        if (! empty($state['linked']) && $operation === 'insert') {
            return self::error(
                'anchor_already_linked',
                'Anchor text or excerpt is already inside a link.'
            );
        }

        if (! empty($state['unsupported'])) {
            return self::error(
                'unsupported_block',
                'Excerpt was found only in a heading, code block, HTML block, or shortcode.'
            );
        }

        return self::error(
            'excerpt_not_found',
            'Excerpt was not found in eligible paragraph or list-item prose.'
        );
    }

    /**
     * Finds an existing linked draft copy for ($source_post_id, $patch_id) for idempotent retries.
     */
    private static function find_existing_draft_by_patch_id(int $source_post_id, string $patch_id, string $post_type = 'any'): ?WP_Post
    {
        if (function_exists('get_posts')) {
            $found = get_posts([
                'post_type' => $post_type !== '' ? $post_type : 'any',
                'post_status' => ['draft', 'pending'],
                'posts_per_page' => 1,
                'meta_query' => [
                    'relation' => 'AND',
                    ['key' => self::META_SOURCE_POST, 'value' => (string) $source_post_id],
                    ['key' => self::META_PATCH_ID, 'value' => $patch_id],
                ],
            ]);

            if (is_array($found) && isset($found[0]) && $found[0] instanceof WP_Post) {
                return $found[0];
            }

            return null;
        }

        // Fallback for standalone CLI test harness without get_posts().
        if (isset($GLOBALS['__agb_posts']) && is_array($GLOBALS['__agb_posts'])) {
            foreach ($GLOBALS['__agb_posts'] as $candidate) {
                if (! $candidate instanceof WP_Post) {
                    continue;
                }

                if (! in_array((string) $candidate->post_status, ['draft', 'pending'], true)) {
                    continue;
                }

                $src = (int) get_post_meta($candidate->ID, self::META_SOURCE_POST, true);
                $pid = (string) get_post_meta($candidate->ID, self::META_PATCH_ID, true);

                if ($src === $source_post_id && $pid === $patch_id) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Inserts or updates a post while suspending KSES either for unauthenticated bearer requests
     * or when the content passed exact single-excerpt verification, so Multisite site admins and
     * bearer requests never lose valid existing iframes or inline SVGs in untouched blocks.
     *
     * @param  array<string, mixed>  $data
     * @return int|WP_Error
     */
    private static function insert_or_update_post_preserving_markup(
        array $data,
        bool $is_update,
        bool $verified_single_excerpt = false
    ) {
        $is_anonymous_bearer = function_exists('get_current_user_id') && (int) get_current_user_id() === 0;
        $suspend_kses = ($is_anonymous_bearer || $verified_single_excerpt)
            && function_exists('kses_remove_filters')
            && function_exists('kses_init_filters');

        if ($suspend_kses) {
            kses_remove_filters();
        }

        try {
            if ($is_update && function_exists('wp_update_post')) {
                return wp_update_post($data, true);
            }

            return wp_insert_post($data, true);
        } finally {
            if ($suspend_kses) {
                kses_init_filters();
            }
        }
    }

    /**
     * Verifies that patched content differs from original content only by substituting
     * $raw_before with $after_excerpt at a single offset.
     */
    private static function is_exact_single_excerpt_substitution(
        string $original,
        string $patched,
        string $raw_before,
        string $after_excerpt
    ): bool {
        $offset = 0;

        while (false !== ($pos = strpos($patched, $after_excerpt, $offset))) {
            $reconstructed = substr_replace($patched, $raw_before, $pos, strlen($after_excerpt));

            if ($reconstructed === $original) {
                return true;
            }

            $offset = $pos + 1;
        }

        return false;
    }

    /**
     * Checks whether text appears in an ineligible HTML chunk (ignoring HTML comments).
     */
    private static function contains_in_ineligible_html(string $html, string $needle): bool
    {
        $without_comments = preg_replace('/<!--.*?-->/s', '', $html);

        if (! is_string($without_comments)) {
            return false;
        }

        if (strpos($without_comments, $needle) !== false) {
            return true;
        }

        $plain = self::extract_visible_text($without_comments);
        $norm_needle = self::normalize_visible_text($needle);

        return $norm_needle !== '' && strpos($plain, $norm_needle) !== false;
    }

    /**
     * Validates inputs for an insert operation.
     *
     * @return true|array<string, mixed>
     */
    private static function validate_insert_inputs(string $before_excerpt, string $anchor_text, string $target_url, ?string $rel)
    {
        if (trim($before_excerpt) === '' || trim($anchor_text) === '' || trim($target_url) === '') {
            return self::error('invalid_input', 'Before excerpt, anchor text, and target URL are required.');
        }

        if (! self::is_safe_anchor_text($anchor_text)) {
            return self::error('invalid_input', 'Anchor text must be plain text without HTML tags, shortcodes, or block delimiters.');
        }

        if (self::sanitize_target_url($target_url) === null) {
            return self::error('invalid_target_url', 'Target URL must be an http, https, or root-relative path.');
        }

        if ($rel !== null && trim($rel) !== '' && self::sanitize_rel($rel) === null) {
            return self::error('invalid_rel', 'Unsupported rel token. Allowed: nofollow, ugc, sponsored, noopener, noreferrer.');
        }

        $norm_excerpt = self::normalize_visible_text($before_excerpt);
        $norm_anchor = self::normalize_visible_text($anchor_text);
        $occurrences = $norm_anchor !== '' ? substr_count($norm_excerpt, $norm_anchor) : 0;

        if ($occurrences === 0) {
            return self::error('anchor_not_in_excerpt', 'Anchor text must occur inside before_excerpt.');
        }

        if ($occurrences > 1) {
            return self::error('anchor_ambiguous', 'Anchor text occurs more than once inside before_excerpt.');
        }

        return true;
    }

    /**
     * Validates inputs for an update operation.
     *
     * @param  array<string, mixed>  $params
     * @return true|array<string, mixed>
     */
    private static function validate_update_inputs(array $params)
    {
        $has_link_id = isset($params['link_id']) && is_string($params['link_id']) && trim($params['link_id']) !== '';
        $has_existing_href = isset($params['existing_href']) && is_string($params['existing_href']) && trim($params['existing_href']) !== '';

        if (! $has_link_id && ! $has_existing_href) {
            return self::error('invalid_input', 'Provide existing_href or link_id to identify the link to update.');
        }

        $has_target = isset($params['target_url']) && is_string($params['target_url']) && trim($params['target_url']) !== '';
        $has_anchor = isset($params['new_anchor_text']) && is_string($params['new_anchor_text']) && trim($params['new_anchor_text']) !== '';
        $has_rel = array_key_exists('rel', $params) && $params['rel'] !== null;

        if (! $has_target && ! $has_anchor && ! $has_rel) {
            return self::error('invalid_input', 'Provide at least one change: target_url, new_anchor_text, or rel.');
        }

        if ($has_target && self::sanitize_target_url((string) $params['target_url']) === null) {
            return self::error('invalid_target_url', 'Target URL must be an http, https, or root-relative path.');
        }

        if ($has_anchor && ! self::is_safe_anchor_text((string) $params['new_anchor_text'])) {
            return self::error('invalid_input', 'new_anchor_text must be plain text without HTML tags, shortcodes, or block delimiters.');
        }

        if ($has_rel) {
            if (! is_string($params['rel'])) {
                return self::error('invalid_rel', 'rel must be a string of allowlisted tokens or empty string.');
            }

            if (trim($params['rel']) !== '' && self::sanitize_rel($params['rel']) === null) {
                return self::error('invalid_rel', 'Unsupported rel token. Allowed: nofollow, ugc, sponsored, noopener, noreferrer.');
            }
        }

        return true;
    }

    /**
     * Validates inputs for a remove operation.
     *
     * @param  array<string, mixed>  $params
     * @return true|array<string, mixed>
     */
    private static function validate_remove_inputs(array $params)
    {
        $has_link_id = isset($params['link_id']) && is_string($params['link_id']) && trim($params['link_id']) !== '';
        $has_existing_href = isset($params['existing_href']) && is_string($params['existing_href']) && trim($params['existing_href']) !== '';

        if (! $has_link_id && ! $has_existing_href) {
            return self::error('invalid_input', 'Provide existing_href or link_id to identify the link to remove.');
        }

        return true;
    }

    /**
     * Refuses HTML tags, Gutenberg comment delimiters, and WordPress shortcodes in anchor text.
     */
    private static function is_safe_anchor_text(string $anchor_text): bool
    {
        if (trim($anchor_text) === '') {
            return false;
        }

        if (strpos($anchor_text, '<') !== false || strpos($anchor_text, '>') !== false) {
            return false;
        }

        if (strpos($anchor_text, '<!--') !== false || strpos($anchor_text, '-->') !== false) {
            return false;
        }

        if (preg_match('/\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', $anchor_text) === 1) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $anchor_text) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Validates and normalizes an allowlisted space-separated rel string. Returns '' for empty, null for invalid.
     */
    public static function sanitize_rel(string $rel): ?string
    {
        $trimmed = trim($rel);

        if ($trimmed === '') {
            return '';
        }

        $parts = preg_split('/\s+/', strtolower($trimmed), -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($parts)) {
            return null;
        }

        $clean = [];

        foreach ($parts as $token) {
            if (! in_array($token, self::ALLOWED_REL_TOKENS, true)) {
                return null;
            }

            $clean[] = $token;
        }

        return implode(' ', array_values(array_unique($clean)));
    }

    /**
     * Validates and escapes a target URL, blocking dangerous schemes.
     */
    private static function sanitize_target_url(string $target_url): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $target_url) === 1) {
            return null;
        }

        $trimmed = trim($target_url);

        if (
            $trimmed === ''
            || preg_match('/[\s\x00-\x1F\x7F]/', $trimmed) === 1
            || strpos($trimmed, '\\') !== false
            || str_starts_with($trimmed, '/\\')
        ) {
            return null;
        }

        $is_http = preg_match('/^https?:\/\/\S+$/i', $trimmed) === 1;
        $is_relative = str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//');

        if (! $is_http && ! $is_relative) {
            return null;
        }

        $escaped = function_exists('esc_url')
            ? esc_url($trimmed, ['http', 'https'])
            : htmlspecialchars($trimmed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return $escaped !== '' ? $escaped : null;
    }

    /**
     * Wraps a verified raw inline anchor slice (preserving existing inline formatting like <em>) in an <a> tag.
     */
    private static function build_anchor_html_with_raw_inner(string $raw_anchor_slice, string $safe_url, ?string $rel): string
    {
        $rel_attr = '';

        if ($rel !== null && trim($rel) !== '') {
            $clean_rel = self::sanitize_rel($rel);

            if ($clean_rel !== null && $clean_rel !== '') {
                $rel_attr = ' rel="'.(function_exists('esc_attr') ? esc_attr($clean_rel) : htmlspecialchars($clean_rel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')).'"';
            }
        }

        $html = '<a href="'.$safe_url.'"'.$rel_attr.'>'.$raw_anchor_slice.'</a>';

        if (function_exists('wp_kses') && strpos($raw_anchor_slice, '<') === false) {
            return (string) wp_kses($html, ['a' => ['href' => true, 'rel' => true]]);
        }

        return $html;
    }

    /**
     * Checks whether content uses Gutenberg block delimiters.
     */
    private static function content_has_blocks(string $content): bool
    {
        if (function_exists('has_blocks')) {
            return (bool) has_blocks($content);
        }

        return strpos($content, '<!-- wp:') !== false;
    }

    /**
     * Finds all byte positions of needle within haystack.
     *
     * @return list<int>
     */
    private static function find_all_positions(string $haystack, string $needle): array
    {
        $positions = [];
        $offset = 0;
        $step = strlen($needle);

        if ($step === 0) {
            return $positions;
        }

        while (false !== ($pos = strpos($haystack, $needle, $offset))) {
            $positions[] = $pos;
            $offset = $pos + $step;
        }

        return $positions;
    }

    /**
     * Builds a structured fail-closed error array.
     *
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
