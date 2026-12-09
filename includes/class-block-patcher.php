<?php

/**
 * Fail-closed surgical prose block patcher for Gutenberg blocks and Classic HTML.
 *
 * Patches only plain prose inside core/paragraph and core/list-item blocks
 * (or balanced <p>/<li> tags in Classic HTML). Never modifies block JSON attributes,
 * shortcodes, headings, code blocks, raw HTML blocks, or existing links.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Block_Patcher
{
    public const META_SOURCE_POST = '_anchorgenius_source_post_id';

    public const META_PATCH_ID = '_anchorgenius_patch_id';

    public const META_DIFF = '_anchorgenius_diff';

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
     * Patches a post content string in memory without touching the database.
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
        $validation = self::validate_inputs($before_excerpt, $anchor_text, $target_url);

        if ($validation !== true) {
            return $validation;
        }

        $safe_url = self::sanitize_target_url($target_url);

        if ($safe_url === null) {
            return self::error('invalid_target_url', 'Target URL must be an http, https, or root-relative path.');
        }

        $anchor_html = self::build_anchor_html($anchor_text, $safe_url, $rel);
        $after_excerpt = self::replace_once($before_excerpt, $anchor_text, $anchor_html);

        if (self::content_has_blocks($content)) {
            return self::patch_gutenberg_content($content, $before_excerpt, $anchor_text, $after_excerpt);
        }

        return self::patch_classic_html($content, $before_excerpt, $anchor_text, $after_excerpt);
    }

    /**
     * Applies a fail-closed link patch and saves it as a linked Draft copy.
     *
     * Live published content is never overwritten directly. Requires a published,
     * non-password-protected post of an allowed type and a bound service user
     * holding edit_post permission on the target post.
     *
     * @return array<string, mixed>
     */
    public static function create_link_draft(
        int $post_id,
        string $before_excerpt,
        string $anchor_text,
        string $target_url,
        ?string $rel = null,
        ?string $patch_id = null
    ): array {
        $post = get_post($post_id);

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return self::error('post_not_eligible', 'Target post is not an eligible published post.');
        }

        $service_user_id = AnchorGenius_Bridge_Auth::resolve_service_user_for_post((int) $post->ID);

        if ($service_user_id <= 0) {
            return self::error(
                'service_user_required',
                'A configured WordPress service user with edit_post permission is required to create drafts.'
            );
        }

        $original_content = (string) $post->post_content;
        $patched = self::patch_content(
            $original_content,
            $before_excerpt,
            $anchor_text,
            $target_url,
            $rel
        );

        if (empty($patched['ok'])) {
            return $patched;
        }

        $patched_content = (string) $patched['content'];
        $baseline_content = self::content_has_blocks($original_content)
            ? serialize_blocks(parse_blocks($original_content))
            : $original_content;

        // Verify the only difference vs the published source post (or its canonical block serialization)
        // is our single escaped <a> insertion.
        $integrity_ok = self::is_exact_single_excerpt_substitution(
            $original_content,
            $patched_content,
            (string) $patched['before_excerpt'],
            (string) $patched['after_excerpt']
        ) || ($baseline_content !== $original_content && self::is_exact_single_excerpt_substitution(
            $baseline_content,
            $patched_content,
            (string) $patched['before_excerpt'],
            (string) $patched['after_excerpt']
        ));

        if (! $integrity_ok) {
            return self::error('patch_integrity_failed', 'Patched content failed single-excerpt integrity verification.');
        }

        $draft_data = [
            'post_type' => (string) $post->post_type,
            'post_status' => 'draft',
            'post_parent' => (int) $post->ID,
            'post_title' => sanitize_text_field((string) $post->post_title.' (SEO Draft)'),
            'post_content' => wp_slash($patched_content),
            'post_excerpt' => wp_slash((string) $post->post_excerpt),
            'post_author' => $service_user_id,
        ];

        $suspend_kses = (function_exists('get_current_user_id') && (int) get_current_user_id() === 0)
            && function_exists('kses_remove_filters')
            && function_exists('kses_init_filters');

        if ($suspend_kses) {
            kses_remove_filters();
        }

        try {
            $draft_post_id = wp_insert_post($draft_data, true);
        } finally {
            if ($suspend_kses) {
                kses_init_filters();
            }
        }

        if (is_wp_error($draft_post_id) || ! is_int($draft_post_id) || $draft_post_id <= 0) {
            $message = is_wp_error($draft_post_id) ? $draft_post_id->get_error_message() : 'Could not insert draft post.';

            return self::error('draft_create_failed', $message);
        }

        $clean_patch_id = $patch_id !== null ? sanitize_text_field($patch_id) : '';
        $diff = [
            'before_excerpt' => (string) $patched['before_excerpt'],
            'after_excerpt' => (string) $patched['after_excerpt'],
            'block_index' => (int) $patched['block_index'],
            'block_name' => (string) $patched['block_name'],
        ];

        update_post_meta($draft_post_id, self::META_SOURCE_POST, (int) $post->ID);
        update_post_meta($draft_post_id, self::META_DIFF, $diff);

        if ($clean_patch_id !== '') {
            update_post_meta($draft_post_id, self::META_PATCH_ID, $clean_patch_id);
        }

        AnchorGenius_Bridge_Auth::record_audit(
            (int) $post->ID,
            'link_draft',
            [
                'draft_id' => $draft_post_id,
                'patch_id' => $clean_patch_id,
                'summary' => sprintf('Created link draft #%d for anchor "%s"', $draft_post_id, $anchor_text),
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
            'diff' => $diff,
        ];
    }

    /**
     * Patches Gutenberg block content via parse_blocks() and serialize_blocks().
     *
     * @return array<string, mixed>
     */
    private static function patch_gutenberg_content(
        string $content,
        string $before_excerpt,
        string $anchor_text,
        string $after_excerpt
    ): array {
        $blocks = parse_blocks($content);
        $block_index = 0;
        $state = [
            'matches' => [],
            'linked' => false,
            'unsupported' => false,
        ];

        self::scan_block_tree($blocks, [], $block_index, $before_excerpt, $anchor_text, $state);

        $decision = self::evaluate_scan_state($state);

        if ($decision !== true) {
            return $decision;
        }

        $match = $state['matches'][0];
        self::apply_block_replacement(
            $blocks,
            $match['path'],
            $match['chunk_index'],
            $match['offset'],
            strlen($before_excerpt),
            $after_excerpt
        );

        $serialized = serialize_blocks($blocks);

        return [
            'ok' => true,
            'content' => $serialized,
            'before_excerpt' => $before_excerpt,
            'after_excerpt' => $after_excerpt,
            'block_index' => $match['block_index'],
            'block_name' => $match['block_name'],
            'mode' => 'blocks',
        ];
    }

    /**
     * Recursively walks parsed Gutenberg blocks to collect eligible matches and refusal diagnostics.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  list<int>  $path
     * @param  array<string, mixed>  $state
     */
    private static function scan_block_tree(
        array $blocks,
        array $path,
        int &$block_index,
        string $before_excerpt,
        string $anchor_text,
        array &$state
    ): void {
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
                foreach ($inner_content as $chunk_index => $chunk) {
                    if (! is_string($chunk) || $chunk === '') {
                        continue;
                    }

                    $scan = self::scan_prose_chunk($chunk, $before_excerpt, $anchor_text);

                    foreach ($scan['offsets'] as $offset) {
                        $state['matches'][] = [
                            'path' => $current_path,
                            'chunk_index' => (int) $chunk_index,
                            'offset' => $offset,
                            'block_index' => $current_block_index,
                            'block_name' => $name,
                        ];
                    }

                    if ($scan['linked']) {
                        $state['linked'] = true;
                    }

                    if ($scan['shortcode']) {
                        $state['unsupported'] = true;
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
                self::scan_block_tree($inner_blocks, $current_path, $block_index, $before_excerpt, $anchor_text, $state);
            }
        }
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
     * Patches Classic Editor HTML content using a nesting-aware balanced tag scanner
     * so nested <li> elements never mismatch or double-count.
     *
     * @return array<string, mixed>
     */
    private static function patch_classic_html(
        string $content,
        string $before_excerpt,
        string $anchor_text,
        string $after_excerpt
    ): array {
        $state = [
            'matches' => [],
            'linked' => false,
            'unsupported' => false,
        ];

        $segments = self::extract_classic_prose_segments($content);
        $ineligible_parts = [];

        foreach ($segments as $segment) {
            if (! $segment['eligible']) {
                $ineligible_parts[] = $segment['html'];

                continue;
            }

            $scan = self::scan_prose_chunk($segment['html'], $before_excerpt, $anchor_text);

            foreach ($scan['offsets'] as $offset) {
                $state['matches'][] = [
                    'offset' => $segment['offset'] + $offset,
                    'block_index' => $segment['block_index'],
                    'block_name' => 'classic/'.$segment['tag'],
                ];
            }

            if ($scan['linked']) {
                $state['linked'] = true;
            }

            if ($scan['shortcode']) {
                $state['unsupported'] = true;
            }
        }

        if ($state['matches'] === [] && ! $state['linked'] && ! $state['unsupported']) {
            $ineligible_html = implode("\n", $ineligible_parts);
            if ($ineligible_html !== '' && self::contains_in_ineligible_html($ineligible_html, $before_excerpt)) {
                $state['unsupported'] = true;
            }
        }

        $decision = self::evaluate_scan_state($state);

        if ($decision !== true) {
            return $decision;
        }

        $match = $state['matches'][0];
        $updated = substr_replace($content, $after_excerpt, $match['offset'], strlen($before_excerpt));

        return [
            'ok' => true,
            'content' => $updated,
            'before_excerpt' => $before_excerpt,
            'after_excerpt' => $after_excerpt,
            'block_index' => $match['block_index'],
            'block_name' => $match['block_name'],
            'mode' => 'classic',
        ];
    }

    /**
     * Splits Classic HTML into balanced direct prose segments inside <p>/<li> containers
     * and ineligible chunks outside them, properly handling nested <ul>/<ol>/<li> trees.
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

        $flush = static function (int $end) use ($content, &$segments, &$segment_start, &$current_state): void {
            if ($end <= $segment_start) {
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

        $pattern = '/<!--.*?-->|<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*>/s';

        while ($cursor < $length && preg_match($pattern, $content, $m, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $full = $m[0][0];
            $pos = (int) $m[0][1];
            $end = $pos + strlen($full);

            if (str_starts_with($full, '<!--')) {
                $cursor = $end;

                continue;
            }

            $is_closing = $m[1][0] === '/';
            $tag = strtolower($m[2][0]);
            $self_closing = str_ends_with(trim($full), '/>');

            $is_boundary_tag = in_array($tag, ['p', 'li', 'ul', 'ol', 'div', 'blockquote', 'table', 'tr', 'td', 'th'], true);
            $is_protected_tag = in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'script', 'style', 'textarea', 'svg', 'noscript', 'title', 'head', 'button', 'option', 'select'], true);

            if (! $is_boundary_tag && ! $is_protected_tag) {
                $cursor = $end;

                continue;
            }

            // Flush text before the structural/protected tag.
            $flush($pos);

            if ($is_protected_tag) {
                if ($is_closing) {
                    $protected_depth = max(0, $protected_depth - 1);
                } elseif (! $self_closing) {
                    $protected_depth++;
                }
            } elseif ($is_boundary_tag) {
                if ($is_closing) {
                    // Pop matching container on stack (tolerating unclosed inline/nested containers safely).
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

            // Emit the tag itself as ineligible structural markup, then start new segment after it.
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
     * Scans a prose HTML chunk for eligible matches, existing links, and shortcodes.
     *
     * @return array{offsets: list<int>, linked: bool, shortcode: bool}
     */
    private static function scan_prose_chunk(string $html, string $before_excerpt, string $anchor_text): array
    {
        $tokens = self::tokenize_prose($html);
        $offsets = [];
        $shortcode = false;

        $visible_text = '';
        $linked_spans = [];

        foreach ($tokens as $token) {
            if ($token['type'] === 'eligible') {
                $positions = self::find_all_positions($token['text'], $before_excerpt);
                foreach ($positions as $pos) {
                    $offsets[] = $token['offset'] + $pos;
                }

                $visible_text .= $token['text'];
            } elseif ($token['type'] === 'linked') {
                $start = strlen($visible_text);
                $visible_text .= $token['text'];
                $linked_spans[] = [$start, strlen($visible_text)];
            } elseif ($token['type'] === 'protected') {
                if (strpos($token['text'], $before_excerpt) !== false) {
                    $shortcode = true;
                }

                $visible_text .= $token['text'];
            } elseif ($token['type'] === 'shortcode') {
                if (strpos($token['text'], $before_excerpt) !== false) {
                    $shortcode = true;
                }
            }
        }

        $linked = false;

        if ($linked_spans !== []) {
            $visible_positions = self::find_all_positions($visible_text, $before_excerpt);
            $anchor_rel_offset = strpos($before_excerpt, $anchor_text);

            foreach ($visible_positions as $vis_pos) {
                $excerpt_start = $vis_pos;
                $excerpt_end = $vis_pos + strlen($before_excerpt);
                $anchor_start = $anchor_rel_offset !== false ? $vis_pos + $anchor_rel_offset : $excerpt_start;
                $anchor_end = $anchor_start + strlen($anchor_text);

                foreach ($linked_spans as $span) {
                    $overlaps_anchor = $anchor_start < $span[1] && $anchor_end > $span[0];
                    $overlaps_excerpt = $excerpt_start < $span[1] && $excerpt_end > $span[0];

                    if ($overlaps_anchor || $overlaps_excerpt) {
                        $linked = true;
                        break 2;
                    }
                }
            }
        }

        return [
            'offsets' => $offsets,
            'linked' => $linked,
            'shortcode' => $shortcode,
        ];
    }

    /**
     * Tokenizes prose HTML into tags, shortcodes, linked text, protected text, and eligible text.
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
        $pattern = '/<!--.*?-->|<[^>]+>|\[(\/?)([a-zA-Z0-9_-]+)(?:[^\]]*)\]/s';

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
            } elseif (! $self_closing && preg_match('/^<(?:code|pre|script|style|button|option|select)(?:\s|>)/i', $full_match) === 1) {
                $protected_depth++;
            } elseif (preg_match('/^<\/(?:code|pre|script|style|button|option|select)\s*>/i', $full_match) === 1) {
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
    private static function evaluate_scan_state(array $state)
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

        if (! empty($state['linked'])) {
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
     * Verifies that patched content differs from original content only by substituting
     * $before_excerpt with $after_excerpt at a single offset.
     */
    private static function is_exact_single_excerpt_substitution(
        string $original,
        string $patched,
        string $before_excerpt,
        string $after_excerpt
    ): bool {
        $pos = strpos($patched, $after_excerpt);

        if ($pos === false) {
            return false;
        }

        $reconstructed = substr_replace($patched, $before_excerpt, $pos, strlen($after_excerpt));

        return $reconstructed === $original;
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

        $plain = strip_tags($without_comments);

        return strpos($plain, $needle) !== false;
    }

    /**
     * Validates excerpt, anchor, and URL inputs before touching content.
     *
     * @return true|array<string, mixed>
     */
    private static function validate_inputs(string $before_excerpt, string $anchor_text, string $target_url)
    {
        if (trim($before_excerpt) === '' || trim($anchor_text) === '' || trim($target_url) === '') {
            return self::error('invalid_input', 'Before excerpt, anchor text, and target URL are required.');
        }

        if (strpos($anchor_text, '<') !== false || strpos($anchor_text, '>') !== false) {
            return self::error('invalid_input', 'Anchor text must be plain text without HTML tags.');
        }

        $occurrences = substr_count($before_excerpt, $anchor_text);

        if ($occurrences === 0) {
            return self::error('anchor_not_in_excerpt', 'Anchor text must occur verbatim inside before_excerpt.');
        }

        if ($occurrences > 1) {
            return self::error('anchor_ambiguous', 'Anchor text occurs more than once inside before_excerpt.');
        }

        return true;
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
     * Builds the replacement anchor tag HTML with escaped anchor text, escaped URL, optional rel,
     * and wp_kses filtering restricted solely to <a href rel>.
     */
    private static function build_anchor_html(string $anchor_text, string $safe_url, ?string $rel): string
    {
        $rel_attr = '';

        if ($rel !== null && trim($rel) !== '') {
            $parts = preg_split('/\s+/', trim($rel));
            $clean = [];

            if (is_array($parts)) {
                foreach ($parts as $token) {
                    if (preg_match('/^[a-z0-9-]+$/i', $token) === 1) {
                        $clean[] = strtolower($token);
                    }
                }
            }

            if ($clean !== []) {
                $rel_value = implode(' ', array_values(array_unique($clean)));
                $rel_attr = ' rel="'.(function_exists('esc_attr') ? esc_attr($rel_value) : htmlspecialchars($rel_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')).'"';
            }
        }

        $safe_anchor = function_exists('esc_html')
            ? esc_html($anchor_text)
            : htmlspecialchars($anchor_text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<a href="'.$safe_url.'"'.$rel_attr.'>'.$safe_anchor.'</a>';

        if (function_exists('wp_kses')) {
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
     * Replaces the single verified occurrence of needle within subject.
     */
    private static function replace_once(string $subject, string $needle, string $replacement): string
    {
        $pos = strpos($subject, $needle);

        if ($pos === false) {
            return $subject;
        }

        return substr_replace($subject, $replacement, $pos, strlen($needle));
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
