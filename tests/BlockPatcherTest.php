<?php

/**
 * Standalone PHP CLI test suite for AnchorGenius_Bridge_Block_Patcher, Auth, Seo_Meta,
 * Rest_Controller, Abilities, and Webhook helpers.
 *
 * Run via:
 *   php tests/BlockPatcherTest.php
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    define('ABSPATH', __DIR__.'/../');
}
if (! defined('ANCHORGENIUS_BRIDGE_VERSION')) {
    define('ANCHORGENIUS_BRIDGE_VERSION', '2.0.0');
}

// ---- Minimal WordPress class & function stubs for standalone testing --------------------------

/** @var array<string, mixed> */
$GLOBALS['__agb_options'] = [];
/** @var array<string, mixed> */
$GLOBALS['__agb_transients'] = [];
/** @var array<int, WP_Post> */
$GLOBALS['__agb_posts'] = [];
/** @var array<int, array<string, mixed>> */
$GLOBALS['__agb_post_meta'] = [];
/** @var array<string, int> */
$GLOBALS['__agb_url_map'] = [];
/** @var int */
$GLOBALS['__agb_current_user_id'] = 0;
/** @var array<int, array<string, list<int>>> */
$GLOBALS['__agb_user_caps'] = [];
/** @var bool */
$GLOBALS['__agb_is_ssl'] = true;
/** @var bool */
$GLOBALS['__agb_allow_insecure'] = false;
/** @var string */
$GLOBALS['__agb_auth_salt'] = 'initial-auth-salt';
/** @var int */
$GLOBALS['__agb_next_post_id'] = 1000;
/** @var bool */
$GLOBALS['__agb_kses_active'] = true;
/** @var list<array{url: string, args: array<string, mixed>}> */
$GLOBALS['__agb_safe_posts'] = [];
/** @var list<array{url: string, args: array<string, mixed>}> */
$GLOBALS['__agb_unsafe_posts'] = [];

if (! class_exists('WP_Post')) {
    class WP_Post
    {
        public int $ID = 0;

        public string $post_type = 'post';

        public string $post_status = 'publish';

        public string $post_password = '';

        public string $post_title = '';

        public string $post_content = '';

        public string $post_excerpt = '';

        public int $post_author = 1;

        public int $post_parent = 0;

        public string $post_modified_gmt = '2026-12-08 20:00:00';

        /**
         * @param  array<string, mixed>  $props
         */
        public function __construct(array $props = [])
        {
            foreach ($props as $key => $val) {
                $this->{$key} = $val;
            }
        }
    }
}

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public string $code;

        public string $message;

        public mixed $data;

        public function __construct(string $code = '', string $message = '', mixed $data = '')
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_data(): mixed
        {
            return $this->data;
        }
    }
}

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        /** @var array<string, string> */
        private array $headers = [];

        /** @var array<string, mixed> */
        private array $params = [];

        private string $route;

        /**
         * @param  array<string, string>  $headers
         * @param  array<string, mixed>  $params
         */
        public function __construct(string $route = '/anchorgenius/v1/health', array $headers = [], array $params = [])
        {
            $this->route = $route;
            foreach ($headers as $k => $v) {
                $this->headers[strtolower($k)] = $v;
            }
            $this->params = $params;
        }

        public function get_header(string $name): ?string
        {
            return $this->headers[strtolower($name)] ?? null;
        }

        public function get_param(string $name): mixed
        {
            return $this->params[$name] ?? null;
        }

        public function get_route(): string
        {
            return $this->route;
        }
    }
}

if (! class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public mixed $data;

        public int $status;

        public function __construct(mixed $data = null, int $status = 200)
        {
            $this->data = $data;
            $this->status = $status;
        }
    }
}

if (! class_exists('WP_REST_Server')) {
    class WP_REST_Server
    {
        public const READABLE = 'GET';

        public const CREATABLE = 'POST';
    }
}

function is_wp_error(mixed $thing): bool
{
    return $thing instanceof WP_Error;
}

function get_option(string $option, mixed $default = false): mixed
{
    return array_key_exists($option, $GLOBALS['__agb_options']) ? $GLOBALS['__agb_options'][$option] : $default;
}

function update_option(string $option, mixed $value, mixed $autoload = null): bool
{
    $GLOBALS['__agb_options'][$option] = $value;

    return true;
}

function delete_option(string $option): bool
{
    unset($GLOBALS['__agb_options'][$option]);

    return true;
}

function get_transient(string $transient): mixed
{
    return $GLOBALS['__agb_transients'][$transient] ?? false;
}

function set_transient(string $transient, mixed $value, int $expiration = 0): bool
{
    $GLOBALS['__agb_transients'][$transient] = $value;

    return true;
}

function wp_salt(string $scheme = 'auth'): string
{
    return $GLOBALS['__agb_auth_salt'].'-'.$scheme;
}

function wp_hash_password(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT);
}

function wp_check_password(string $password, string $hash): bool
{
    return password_verify($password, $hash);
}

function is_ssl(): bool
{
    return (bool) $GLOBALS['__agb_is_ssl'];
}

function apply_filters(string $hook, mixed $value): mixed
{
    if ($hook === 'anchorgenius_bridge_allow_insecure_http') {
        return (bool) $GLOBALS['__agb_allow_insecure'];
    }

    return $value;
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['__agb_current_user_id'];
}

function user_can(int $user_id, string $cap, mixed $object_id = null): bool
{
    $caps = $GLOBALS['__agb_user_caps'][$user_id][$cap] ?? [];

    if ($object_id === null) {
        return $caps !== [];
    }

    return in_array((int) $object_id, $caps, true) || in_array(-1, $caps, true);
}

function current_user_can(string $cap, mixed $object_id = null): bool
{
    $uid = get_current_user_id();

    if ($uid <= 0) {
        return false;
    }

    return user_can($uid, $cap, $object_id);
}

function get_post(int $post_id): ?WP_Post
{
    return $GLOBALS['__agb_posts'][$post_id] ?? null;
}

function url_to_postid(string $url): int
{
    return (int) ($GLOBALS['__agb_url_map'][$url] ?? 0);
}

function get_post_meta(int $post_id, string $key, bool $single = false): mixed
{
    return $GLOBALS['__agb_post_meta'][$post_id][$key] ?? '';
}

function update_post_meta(int $post_id, string $key, mixed $value): bool
{
    $GLOBALS['__agb_post_meta'][$post_id][$key] = $value;

    return true;
}

function delete_post_meta(int $post_id, string $key): bool
{
    unset($GLOBALS['__agb_post_meta'][$post_id][$key]);

    return true;
}

function get_bloginfo(string $show = ''): string
{
    return $show === 'version' ? '6.7' : 'Example Site';
}

/**
 * @param  array<string, mixed>  $data
 */
function wp_update_post(array $data, bool $wp_error = false): int|WP_Error
{
    $id = isset($data['ID']) ? (int) $data['ID'] : 0;

    if ($id <= 0 || ! isset($GLOBALS['__agb_posts'][$id])) {
        return new WP_Error('invalid_post', 'Post not found.');
    }

    $post = $GLOBALS['__agb_posts'][$id];
    $old_status = (string) $post->post_status;

    if (array_key_exists('post_content', $data) && is_string($data['post_content'])) {
        $post->post_content = stripslashes($data['post_content']);
    }

    if (array_key_exists('post_status', $data) && is_string($data['post_status'])) {
        $post->post_status = $data['post_status'];
    }

    $GLOBALS['__agb_posts'][$id] = $post;

    // Mirror real WordPress transition_post_status firing inside wp_update_post()!
    if (class_exists('AnchorGenius_Bridge_Webhook')) {
        AnchorGenius_Bridge_Webhook::on_transition_post_status((string) $post->post_status, $old_status, $post);
    }

    return $id;
}

function wp_delete_post(int $post_id, bool $force_delete = false): WP_Post|false|null
{
    if (! isset($GLOBALS['__agb_posts'][$post_id])) {
        return false;
    }

    $deleted = $GLOBALS['__agb_posts'][$post_id];
    unset($GLOBALS['__agb_posts'][$post_id], $GLOBALS['__agb_post_meta'][$post_id]);

    return $deleted;
}

function get_the_title(int $post_id): string
{
    $post = get_post($post_id);

    return $post instanceof WP_Post ? $post->post_title : '';
}

function get_permalink(int $post_id): string
{
    return 'https://example.com/?p='.$post_id;
}

function get_preview_post_link(int $post_id): string
{
    return 'https://example.com/?p='.$post_id.'&preview=true';
}

function get_edit_post_link(int $post_id, string $context = 'display'): string
{
    return 'https://example.com/wp-admin/post.php?post='.$post_id.'&action=edit';
}

function kses_remove_filters(): void
{
    $GLOBALS['__agb_kses_active'] = false;
}

function kses_init_filters(): void
{
    $GLOBALS['__agb_kses_active'] = true;
}

/**
 * @param  array<string, mixed>  $data
 */
function wp_insert_post(array $data, bool $wp_error = false): int|WP_Error
{
    $id = $GLOBALS['__agb_next_post_id']++;
    $content = is_string($data['post_content'] ?? null) ? stripslashes($data['post_content']) : '';

    // Simulate WordPress stripping <svg> when KSES is still active under user 0!
    if ($GLOBALS['__agb_kses_active'] && get_current_user_id() === 0) {
        $content = (string) preg_replace('/<svg\b.*?<\/svg>/is', '', $content);
    }

    $post = new WP_Post([
        'ID' => $id,
        'post_type' => (string) ($data['post_type'] ?? 'post'),
        'post_status' => (string) ($data['post_status'] ?? 'draft'),
        'post_parent' => (int) ($data['post_parent'] ?? 0),
        'post_title' => (string) ($data['post_title'] ?? ''),
        'post_content' => $content,
        'post_excerpt' => is_string($data['post_excerpt'] ?? null) ? stripslashes($data['post_excerpt']) : '',
        'post_author' => (int) ($data['post_author'] ?? 0),
    ]);
    $GLOBALS['__agb_posts'][$id] = $post;

    return $id;
}

function wp_slash(string $value): string
{
    return addslashes($value);
}

function wp_unslash(mixed $value): mixed
{
    return is_string($value) ? stripslashes($value) : $value;
}

function absint(mixed $maybeint): int
{
    return abs((int) $maybeint);
}

function wp_parse_url(string $url, int $component = -1): mixed
{
    return parse_url($url, $component);
}

function wp_json_encode(mixed $data): string|false
{
    return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function esc_url_raw(string $url): string
{
    return trim($url);
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function wp_kses(string $string, array $allowed_html): string
{
    return $string;
}

/**
 * @param  array<string, mixed>  $args
 */
function wp_safe_remote_post(string $url, array $args = []): array
{
    $GLOBALS['__agb_safe_posts'][] = ['url' => $url, 'args' => $args];

    return ['response' => ['code' => 200]];
}

/**
 * @param  array<string, mixed>  $args
 */
function wp_remote_post(string $url, array $args = []): array
{
    $GLOBALS['__agb_unsafe_posts'][] = ['url' => $url, 'args' => $args];

    return ['response' => ['code' => 200]];
}

function sanitize_key(string $key): string
{
    return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
}

function sanitize_text_field(string $str): string
{
    $clean = strip_tags($str);

    return trim((string) preg_replace('/[\r\n\t]+/', ' ', $clean));
}

function esc_attr(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @param  list<string>|null  $protocols
 */
function esc_url(string $url, ?array $protocols = null): string
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return '';
    }
    if (preg_match('/^([a-z][a-z0-9+\-.]*):/i', $trimmed, $m) === 1) {
        $allowed = $protocols ?? ['http', 'https'];
        if (! in_array(strtolower($m[1]), $allowed, true)) {
            return '';
        }
    }

    return htmlspecialchars($trimmed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function has_blocks(string $post_content): bool
{
    return strpos($post_content, '<!-- wp:') !== false;
}

/**
 * Minimal faithful Gutenberg block parser supporting nested innerBlocks and JSON attributes.
 *
 * @return list<array<string, mixed>>
 */
function parse_blocks(string $content): array
{
    $pattern = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>\{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?\}\s+)?(?P<void>\/)?-->/s';
    preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);

    $output = [];
    $stack = [];
    $offset = 0;
    $count = count($matches[0]);

    for ($i = 0; $i < $count; $i++) {
        $full_match = $matches[0][$i][0];
        $start = (int) $matches[0][$i][1];
        $len = strlen($full_match);
        $is_closer = $matches['closer'][$i][0] !== '';
        $is_void = $matches['void'][$i][0] !== '';
        $ns = $matches['namespace'][$i][0] !== '' ? $matches['namespace'][$i][0] : 'core/';
        $block_name = $ns.$matches['name'][$i][0];
        $attrs_raw = trim($matches['attrs'][$i][0]);
        $attrs = $attrs_raw !== '' ? json_decode($attrs_raw, true) : [];
        if (! is_array($attrs)) {
            $attrs = [];
        }

        $leading = substr($content, $offset, $start - $offset);

        if ($stack !== []) {
            $top = count($stack) - 1;
            if ($leading !== '') {
                $stack[$top]['innerHTML'] .= $leading;
                $stack[$top]['innerContent'][] = $leading;
            }
        } elseif ($leading !== '') {
            $output[] = [
                'blockName' => null,
                'attrs' => [],
                'innerBlocks' => [],
                'innerHTML' => $leading,
                'innerContent' => [$leading],
            ];
        }

        if ($is_void) {
            $block = [
                'blockName' => $block_name,
                'attrs' => $attrs,
                'innerBlocks' => [],
                'innerHTML' => '',
                'innerContent' => [],
            ];
            if ($stack !== []) {
                $top = count($stack) - 1;
                $stack[$top]['innerBlocks'][] = $block;
                $stack[$top]['innerContent'][] = null;
            } else {
                $output[] = $block;
            }
        } elseif (! $is_closer) {
            $stack[] = [
                'blockName' => $block_name,
                'attrs' => $attrs,
                'innerBlocks' => [],
                'innerHTML' => '',
                'innerContent' => [],
            ];
        } elseif ($stack !== []) {
            $completed = array_pop($stack);
            if ($stack !== []) {
                $top = count($stack) - 1;
                $stack[$top]['innerBlocks'][] = $completed;
                $stack[$top]['innerContent'][] = null;
            } else {
                $output[] = $completed;
            }
        }

        $offset = $start + $len;
    }

    $trailing = substr($content, $offset);
    if ($trailing !== '') {
        $output[] = [
            'blockName' => null,
            'attrs' => [],
            'innerBlocks' => [],
            'innerHTML' => $trailing,
            'innerContent' => [$trailing],
        ];
    }

    return $output;
}

/**
 * @param  array<string, mixed>  $block
 */
function serialize_block(array $block): string
{
    $name = $block['blockName'] ?? null;

    if (! is_string($name) || $name === '') {
        $chunks = isset($block['innerContent']) && is_array($block['innerContent']) ? $block['innerContent'] : [];

        return implode('', array_filter($chunks, 'is_string'));
    }

    $short_name = str_starts_with($name, 'core/') ? substr($name, 5) : $name;
    $attrs = isset($block['attrs']) && is_array($block['attrs']) ? $block['attrs'] : [];
    $attr_json = $attrs !== []
        ? ' '.json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        : '';

    $inner_content = isset($block['innerContent']) && is_array($block['innerContent']) ? $block['innerContent'] : [];
    $inner_blocks = isset($block['innerBlocks']) && is_array($block['innerBlocks']) ? $block['innerBlocks'] : [];

    if ($inner_content === []) {
        return sprintf('<!-- wp:%s%s /-->', $short_name, $attr_json);
    }

    $html = '';
    $child_idx = 0;
    foreach ($inner_content as $chunk) {
        if (is_string($chunk)) {
            $html .= $chunk;
        } elseif (isset($inner_blocks[$child_idx]) && is_array($inner_blocks[$child_idx])) {
            $html .= serialize_block($inner_blocks[$child_idx]);
            $child_idx++;
        }
    }

    return sprintf('<!-- wp:%s%s -->%s<!-- /wp:%s -->', $short_name, $attr_json, $html, $short_name);
}

/**
 * @param  list<array<string, mixed>>  $blocks
 */
function serialize_blocks(array $blocks): string
{
    return implode('', array_map('serialize_block', $blocks));
}

function plugin_dir_path(string $file): string
{
    return rtrim(dirname($file), '/').'/';
}

function is_admin(): bool
{
    return false;
}

function esc_html__(string $text, string $domain = 'default'): string
{
    return esc_html($text);
}

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function admin_url(string $path = ''): string
{
    return 'https://example.com/wp-admin/'.ltrim($path, '/');
}

function wp_nonce_field(string $action, string $name = '_wpnonce', bool $referer = true, bool $display = true): string
{
    $html = '<input type="hidden" name="'.esc_attr($name).'" value="nonce_'.esc_attr($action).'" />';

    if ($display) {
        echo $html;
    }

    return $html;
}

function add_action(string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1): bool
{
    return true;
}

require_once __DIR__.'/../anchorgenius-bridge.php';

// ---- Lightweight assertion harness ------------------------------------------------------------

$passed = 0;
$failed = 0;

function agb_reset_state(): void
{
    $GLOBALS['__agb_options'] = [];
    $GLOBALS['__agb_transients'] = [];
    $GLOBALS['__agb_posts'] = [];
    $GLOBALS['__agb_post_meta'] = [];
    $GLOBALS['__agb_url_map'] = [];
    $GLOBALS['__agb_current_user_id'] = 0;
    $GLOBALS['__agb_user_caps'] = [];
    $GLOBALS['__agb_is_ssl'] = true;
    $GLOBALS['__agb_allow_insecure'] = false;
    $GLOBALS['__agb_auth_salt'] = 'initial-auth-salt';
    $GLOBALS['__agb_next_post_id'] = 1000;
    $GLOBALS['__agb_kses_active'] = true;
    $GLOBALS['__agb_safe_posts'] = [];
    $GLOBALS['__agb_unsafe_posts'] = [];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
}

function agb_test(string $name, callable $fn): void
{
    global $passed, $failed;
    agb_reset_state();
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (RuntimeException $e) {
        $failed++;
        fwrite(STDERR, "[FAIL] {$name}: {$e->getMessage()}\n");
    }
}

function agb_assert_true(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function agb_assert_same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf('%s (expected %s, got %s)', $message, var_export($expected, true), var_export($actual, true))
        );
    }
}

// ---- Test cases -------------------------------------------------------------------------------

agb_test('clean paragraph link injection with optional rel attribute', static function (): void {
    $content = <<<'HTML'
<!-- wp:heading -->
<h2>Internal Linking Guide</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Start with our practical internal linking checklist before revising old articles.</p>
<!-- /wp:paragraph -->
HTML;

    $res = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'practical internal linking checklist before revising',
        'internal linking checklist',
        'https://example.com/checklist/',
        'noopener noreferrer'
    );

    agb_assert_true(! empty($res['ok']), 'Patch should succeed.');
    agb_assert_same(1, $res['block_index'], 'Paragraph should be block index 1.');
    agb_assert_same('core/paragraph', $res['block_name'], 'Block name should be core/paragraph.');
    agb_assert_same(
        'practical <a href="https://example.com/checklist/" rel="noopener noreferrer">internal linking checklist</a> before revising',
        $res['after_excerpt'],
        'after_excerpt should wrap only the exact anchor span.'
    );
    agb_assert_true(
        str_contains((string) $res['content'], '<p>Start with our practical <a href="https://example.com/checklist/" rel="noopener noreferrer">internal linking checklist</a> before revising old articles.</p>'),
        'Patched paragraph HTML should match exactly.'
    );
    agb_assert_true(
        str_contains((string) $res['content'], '<!-- wp:heading -->'."\n".'<h2>Internal Linking Guide</h2>'."\n".'<!-- /wp:heading -->'),
        'Untouched heading block must remain intact.'
    );
});

agb_test('Gutenberg JSON comment attributes are preserved byte-for-byte', static function (): void {
    $content = <<<'HTML'
<!-- wp:paragraph {"align":"center","dropCap":true,"className":"anchor-target-box"} -->
<p class="has-text-align-center has-drop-cap anchor-target-box">Explore our crawl budget guide to improve indexation.</p>
<!-- /wp:paragraph -->
HTML;

    $res = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'our crawl budget guide to improve',
        'crawl budget guide',
        '/guides/crawl-budget/'
    );

    agb_assert_true(! empty($res['ok']), 'Patch should succeed.');
    agb_assert_true(
        str_contains((string) $res['content'], '<!-- wp:paragraph {"align":"center","dropCap":true,"className":"anchor-target-box"} -->'),
        'Block JSON attributes must stay intact.'
    );
    agb_assert_true(
        str_contains((string) $res['content'], '<a href="/guides/crawl-budget/">crawl budget guide</a>'),
        'Root-relative link should be injected cleanly.'
    );
});

agb_test('list-item inside core/list is patched without disturbing sibling items', static function (): void {
    $content = <<<'HTML'
<!-- wp:list -->
<ul class="wp-block-list"><!-- wp:list-item -->
<li>Audit orphan pages weekly.</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li>Review your technical SEO checklist every quarter.</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->
HTML;

    $res = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Review your technical SEO checklist every quarter.',
        'technical SEO checklist',
        'https://example.com/tech-seo/'
    );

    agb_assert_true(! empty($res['ok']), 'Nested core/list-item patch should succeed.');
    agb_assert_same('core/list-item', $res['block_name'], 'Matched block should be core/list-item.');
    agb_assert_true(
        str_contains((string) $res['content'], '<li>Review your <a href="https://example.com/tech-seo/">technical SEO checklist</a> every quarter.</li>'),
        'List item should contain new link.'
    );
    agb_assert_true(
        str_contains((string) $res['content'], '<li>Audit orphan pages weekly.</li>'),
        'Sibling list item must remain untouched.'
    );
});

agb_test('shortcode protection refuses matches inside shortcodes and leaves shortcodes untouched', static function (): void {
    $only_in_shortcode = <<<'HTML'
<!-- wp:paragraph -->
<p>Try our [cta_box label="anchor optimization tool"] or [note]anchor optimization tool[/note] right away.</p>
<!-- /wp:paragraph -->
HTML;

    $refused = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $only_in_shortcode,
        'anchor optimization tool',
        'anchor optimization tool',
        'https://example.com/tool/'
    );

    agb_assert_true(empty($refused['ok']), 'Patch inside shortcode must be refused.');
    agb_assert_same('unsupported_block', $refused['code'], 'Shortcode match should fail closed with unsupported_block.');

    $with_prose = <<<'HTML'
<!-- wp:paragraph -->
<p>[cta_box label="crawl audit"] Read our crawl audit walkthrough for clear steps.</p>
<!-- /wp:paragraph -->
HTML;

    $patched = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $with_prose,
        'Read our crawl audit walkthrough',
        'crawl audit',
        'https://example.com/crawl-audit/'
    );

    agb_assert_true(! empty($patched['ok']), 'Prose outside shortcode should still patch cleanly.');
    agb_assert_true(
        str_contains((string) $patched['content'], '[cta_box label="crawl audit"] Read our <a href="https://example.com/crawl-audit/">crawl audit</a> walkthrough'),
        'Shortcode must remain completely untouched while prose is linked.'
    );
});

agb_test('existing anchor refusal fails closed with anchor_already_linked', static function (): void {
    $content = <<<'HTML'
<!-- wp:paragraph -->
<p>Check our <a href="https://example.com/existing/">canonical URL guide</a> before migrating domains.</p>
<!-- /wp:paragraph -->
HTML;

    $res_spanning = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Check our canonical URL guide before migrating',
        'canonical URL guide',
        'https://example.com/new-guide/'
    );

    agb_assert_true(empty($res_spanning['ok']), 'Spanning an existing link must fail closed.');
    agb_assert_same('anchor_already_linked', $res_spanning['code'], 'Expected anchor_already_linked.');

    $res_exact = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'canonical URL guide',
        'canonical URL guide',
        'https://example.com/new-guide/'
    );

    agb_assert_true(empty($res_exact['ok']), 'Exact existing link text must fail closed.');
    agb_assert_same('anchor_already_linked', $res_exact['code'], 'Expected anchor_already_linked.');
});

agb_test('ambiguous excerpt across blocks or within one block fails closed', static function (): void {
    $content = <<<'HTML'
<!-- wp:paragraph -->
<p>Improve site architecture with topic clusters.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Many teams improve site architecture with topic clusters over time.</p>
<!-- /wp:paragraph -->
HTML;

    $res = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'site architecture with topic clusters',
        'topic clusters',
        'https://example.com/topic-clusters/'
    );

    agb_assert_true(empty($res['ok']), 'Ambiguous excerpt must fail closed.');
    agb_assert_same('excerpt_ambiguous', $res['code'], 'Expected excerpt_ambiguous.');
});

agb_test('headings, code blocks, HTML blocks, and JSON attributes are refused', static function (): void {
    $content = <<<'HTML'
<!-- wp:heading -->
<h2>Structured Data Playbook</h2>
<!-- /wp:heading -->

<!-- wp:code -->
<pre class="wp-block-code"><code>const playbook = "code snippet marker";</code></pre>
<!-- /wp:code -->

<!-- wp:html -->
<div class="raw-widget">raw widget phrase</div>
<!-- /wp:html -->

<!-- wp:paragraph {"className":"json-only-marker"} -->
<p>Regular body text.</p>
<!-- /wp:paragraph -->
HTML;

    $heading = AnchorGenius_Bridge_Block_Patcher::patch_content($content, 'Structured Data Playbook', 'Structured Data', 'https://example.com/sd/');
    agb_assert_same('unsupported_block', $heading['code'], 'Heading block must be refused.');

    $code = AnchorGenius_Bridge_Block_Patcher::patch_content($content, 'code snippet marker', 'code snippet', 'https://example.com/code/');
    agb_assert_same('unsupported_block', $code['code'], 'Code block must be refused.');

    $html = AnchorGenius_Bridge_Block_Patcher::patch_content($content, 'raw widget phrase', 'raw widget', 'https://example.com/html/');
    agb_assert_same('unsupported_block', $html['code'], 'Raw HTML block must be refused.');

    $json_only = AnchorGenius_Bridge_Block_Patcher::patch_content($content, 'json-only-marker', 'json-only-marker', 'https://example.com/j/');
    agb_assert_same('excerpt_not_found', $json_only['code'], 'Block JSON attributes must never be matched.');
});

agb_test('Unicode and German umlaut exact matching preserves every character', static function (): void {
    $content = <<<'HTML'
<!-- wp:paragraph {"className":"de-intro"} -->
<p class="de-intro">Unser Überblick über Straßenbahnen in München zeigt die Größe moderner Maßstäbe für Öffis.</p>
<!-- /wp:paragraph -->
HTML;

    $res = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Überblick über Straßenbahnen in München zeigt die Größe',
        'Straßenbahnen in München',
        'https://example.de/muenchen/strassenbahnen/'
    );

    agb_assert_true(! empty($res['ok']), 'German umlaut patch should succeed.');
    agb_assert_true(
        str_contains(
            (string) $res['content'],
            'Unser Überblick über <a href="https://example.de/muenchen/strassenbahnen/">Straßenbahnen in München</a> zeigt die Größe moderner Maßstäbe für Öffis.'
        ),
        'All German umlauts and Eszett must be preserved verbatim.'
    );
});

agb_test('Classic HTML handles nested <li> tags accurately without mismatching or false ambiguity', static function (): void {
    $classic = '<h2>Legacy Heading</h2><ul><li>Outer item intro<ul><li>Nested child item about crawl budget</li></ul>trailing text in outer item about internal links</li></ul>';

    $inner = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $classic,
        'Nested child item about crawl budget',
        'crawl budget',
        'https://example.com/crawl-budget/'
    );

    agb_assert_true(! empty($inner['ok']), 'Nested <li> inner item must patch cleanly (not ambiguous).');
    agb_assert_same('classic/li', $inner['block_name'], 'Nested item should report classic/li.');
    agb_assert_true(
        str_contains((string) $inner['content'], '<li>Nested child item about <a href="https://example.com/crawl-budget/">crawl budget</a></li>'),
        'Inner nested <li> link should be inserted accurately.'
    );

    $outer_trailing = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $classic,
        'trailing text in outer item about internal links',
        'internal links',
        'https://example.com/internal-links/'
    );

    agb_assert_true(! empty($outer_trailing['ok']), 'Trailing text in outer <li> after nested </ul> must remain eligible.');
    agb_assert_true(
        str_contains((string) $outer_trailing['content'], '</ul>trailing text in outer item about <a href="https://example.com/internal-links/">internal links</a></li>'),
        'Outer trailing text after nested list must be linked accurately.'
    );

    $heading = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $classic,
        'Legacy Heading',
        'Legacy Heading',
        'https://example.com/legacy/'
    );
    agb_assert_same('unsupported_block', $heading['code'], 'Classic heading must fail closed.');
});

agb_test('invalid target URL and HTML injection in anchor_text fail closed', static function (): void {
    $content = "<!-- wp:paragraph -->\n<p>Safe paragraph content here.</p>\n<!-- /wp:paragraph -->";

    $js_url = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Safe paragraph content',
        'paragraph',
        'javascript:alert(1)'
    );
    agb_assert_same('invalid_target_url', $js_url['code'], 'javascript: URL must be rejected.');

    $backslash_url = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Safe paragraph content',
        'paragraph',
        '/\evil.com/phish'
    );
    agb_assert_same('invalid_target_url', $backslash_url['code'], 'Backslash scheme-relative URL must be rejected.');

    $nul_url = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Safe paragraph content',
        'paragraph',
        "/guides/grinders\0"
    );
    agb_assert_same('invalid_target_url', $nul_url['code'], 'NUL byte in target URL must be rejected.');

    $html_anchor = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $content,
        'Safe <script> content',
        '<script>',
        'https://example.com/'
    );
    agb_assert_same('invalid_input', $html_anchor['code'], 'HTML tags in anchor text must be rejected.');
});

agb_test('Auth enforces HTTPS, Authorization Bearer only, salt-rotation resilience, and isolated rate limits', static function (): void {
    $generated = AnchorGenius_Bridge_Auth::generate_token(7);
    $token = $generated['token'];

    agb_assert_true(str_starts_with($token, 'agb_'), 'Token should carry agb_ prefix.');
    agb_assert_true(strlen($token) === 68, 'Token should carry 32 bytes plus 4-char prefix.');
    agb_assert_same(7, get_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID), 'Service user ID must be persisted.');

    // Rotating wp_salt('auth') must NOT break token verification.
    $GLOBALS['__agb_auth_salt'] = 'completely-rotated-wp-auth-salt';
    agb_assert_true(AnchorGenius_Bridge_Auth::verify_token($token), 'Token must survive WordPress AUTH_SALT rotation.');

    // Rejects plaintext HTTP when is_ssl() is false and filter is not opted in.
    $GLOBALS['__agb_is_ssl'] = false;
    $req = new WP_REST_Request('/anchorgenius/v1/health', ['Authorization' => 'Bearer '.$token]);
    $res = AnchorGenius_Bridge_Auth::authorize_rest_request($req);
    agb_assert_true($res instanceof WP_Error && $res->get_error_code() === 'anchorgenius_https_required', 'Non-SSL bearer request must be rejected with 403.');

    // Accepts Authorization: Bearer over HTTPS.
    $GLOBALS['__agb_is_ssl'] = true;
    agb_assert_same(true, AnchorGenius_Bridge_Auth::authorize_rest_request($req), 'HTTPS Authorization: Bearer must pass.');

    // Rejects legacy X-AnchorGenius-Token header.
    $legacyReq = new WP_REST_Request('/anchorgenius/v1/health', ['X-AnchorGenius-Token' => $token]);
    $legacyRes = AnchorGenius_Bridge_Auth::authorize_rest_request($legacyReq);
    agb_assert_true($legacyRes instanceof WP_Error && $legacyRes->get_error_code() === 'anchorgenius_unauthorized', 'Legacy X-AnchorGenius-Token header must not be accepted.');

    // Unauthenticated spam from the same REMOTE_ADDR hits 429 after 20 total failures (1 legacy + 19 bad) WITHOUT locking out valid Bearer traffic!
    $badReq = new WP_REST_Request('/anchorgenius/v1/health', ['Authorization' => 'Bearer agb_bad_token_1234567890']);
    for ($i = 0; $i < 19; $i++) {
        $badRes = AnchorGenius_Bridge_Auth::authorize_rest_request($badReq);
        agb_assert_true($badRes instanceof WP_Error && $badRes->get_error_code() === 'anchorgenius_unauthorized', 'First 20 failed auth attempts return 401.');
    }
    $rateLimitedBad = AnchorGenius_Bridge_Auth::authorize_rest_request($badReq);
    agb_assert_true($rateLimitedBad instanceof WP_Error && $rateLimitedBad->get_error_code() === 'anchorgenius_rate_limited', '21st failed auth attempt must be rate-limited.');
    agb_assert_same(true, AnchorGenius_Bridge_Auth::authorize_rest_request($req), 'Valid Bearer token from same proxy IP must NOT be locked out by unauthenticated noise.');

    AnchorGenius_Bridge_Auth::revoke_token();
    agb_assert_true(! AnchorGenius_Bridge_Auth::verify_token($token), 'Revoked token must fail.');
});

agb_test('Private, draft, pending, future, trashed, and password-protected posts fail closed with uniform 404/post_not_eligible', static function (): void {
    $GLOBALS['__agb_user_caps'][7]['edit_post'] = [-1];
    update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 7);

    $cases = [
        ['id' => 11, 'status' => 'private', 'password' => ''],
        ['id' => 12, 'status' => 'draft', 'password' => ''],
        ['id' => 13, 'status' => 'pending', 'password' => ''],
        ['id' => 14, 'status' => 'future', 'password' => ''],
        ['id' => 15, 'status' => 'trash', 'password' => ''],
        ['id' => 16, 'status' => 'publish', 'password' => 'secret123'],
    ];

    foreach ($cases as $c) {
        $url = 'https://example.com/post-'.$c['id'];
        $GLOBALS['__agb_posts'][$c['id']] = new WP_Post([
            'ID' => $c['id'],
            'post_type' => 'post',
            'post_status' => $c['status'],
            'post_password' => $c['password'],
            'post_title' => 'Restricted',
            'post_content' => '<p>Read our secret internal checklist here.</p>',
        ]);
        $GLOBALS['__agb_url_map'][$url] = $c['id'];

        $resolved = AnchorGenius_Bridge_Rest_Controller::handle_resolve(new WP_REST_Request('/anchorgenius/v1/resolve', [], ['url' => $url]));
        agb_assert_true($resolved instanceof WP_Error && $resolved->get_error_code() === 'post_not_eligible', "Resolve must reject {$c['status']}/password post.");

        $linkDraft = AnchorGenius_Bridge_Block_Patcher::create_link_draft($c['id'], 'secret internal checklist', 'internal checklist', 'https://example.com/x');
        agb_assert_same('post_not_eligible', $linkDraft['code'], "create_link_draft must reject {$c['status']}/password post.");

        $metaDraft = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft($c['id'], 'New SEO Title');
        agb_assert_same('post_not_eligible', $metaDraft['code'], "stage_meta_draft must reject {$c['status']}/password post.");
    }
});

agb_test('stage_meta_draft requires service-user edit_post on source and linked draft, explicit META_SOURCE_POST linkage, and apply_staged_meta enforces edit_post', static function (): void {
    $GLOBALS['__agb_posts'][20] = new WP_Post(['ID' => 20, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Source']);
    $GLOBALS['__agb_posts'][21] = new WP_Post(['ID' => 21, 'post_type' => 'post', 'post_status' => 'draft', 'post_parent' => 20, 'post_title' => 'Unrelated Child Draft']);
    $GLOBALS['__agb_current_user_id'] = 0;

    // 1. No service user configured -> fails closed with service_user_required (and HTTP 403 via REST)!
    $noServiceUser = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(20, 'Blocked Title');
    agb_assert_true(empty($noServiceUser['ok']), 'stage_meta_draft without service user must fail closed.');
    agb_assert_same('service_user_required', $noServiceUser['code'], 'Expected service_user_required when no service user is bound.');
    agb_assert_same('', get_post_meta(20, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true), 'No staged meta may be written without service user.');

    $restDenied = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', [], [
        'post_id' => 20,
        'meta_title' => 'Blocked via REST',
    ]));
    agb_assert_true($restDenied instanceof WP_Error && $restDenied->get_error_code() === 'service_user_required', 'REST meta staging must return service_user_required.');
    agb_assert_same(403, $restDenied->get_error_data()['status'] ?? null, 'REST service_user_required must map to HTTP 403.');

    // 2. Service user bound but lacking edit_post on source post 20 -> fails closed!
    update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 9);
    $GLOBALS['__agb_user_caps'][9]['edit_post'] = [999];
    $noSourceCap = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(20, 'Unauthorized Source Title');
    agb_assert_same('service_user_required', $noSourceCap['code'], 'Service user lacking edit_post on source post must fail closed.');

    // 3. Grant edit_post on source 20 ONLY (not draft 21): bare post_parent still rejected as invalid_draft_target.
    $GLOBALS['__agb_user_caps'][9]['edit_post'] = [20];
    $rejected = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(20, 'Hijacked Title', null, 21);
    agb_assert_true(empty($rejected['ok']), 'Bare post_parent without META_SOURCE_POST must fail.');
    agb_assert_same('invalid_draft_target', $rejected['code'], 'Expected invalid_draft_target.');

    // 4. Add META_SOURCE_POST linkage on draft 21, but service user STILL lacks edit_post on draft 21 -> fails closed!
    update_post_meta(21, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, 20);
    $noDraftCap = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(20, 'Unauthorized Draft Title', null, 21);
    agb_assert_true(empty($noDraftCap['ok']), 'Service user lacking edit_post on linked draft must fail closed.');
    agb_assert_same('service_user_required', $noDraftCap['code'], 'Expected service_user_required for unauthorized draft post.');
    agb_assert_same('', get_post_meta(21, '_anchorgenius_draft_title', true), 'No SEO meta may be written to unauthorized draft.');

    // 5. Grant edit_post on both 20 and 21 -> succeeds!
    $GLOBALS['__agb_user_caps'][9]['edit_post'] = [20, 21];
    $ok = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(20, 'Approved Title', null, 21);
    agb_assert_true(! empty($ok['ok']), 'Explicit META_SOURCE_POST linked draft with authorized service user must succeed.');
    agb_assert_same('Approved Title', get_post_meta(21, '_anchorgenius_draft_title', true), 'Staged title should be written to authorized linked draft.');

    // 6. apply_staged_meta() enforces current_user_can('edit_post', 20) and applies staged SEO meta cleanly.
    $denied_apply = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(20);
    agb_assert_true(empty($denied_apply['ok']) && $denied_apply['code'] === 'forbidden', 'apply_staged_meta without logged-in editor must fail closed.');
    $GLOBALS['__agb_current_user_id'] = 9;
    $applied = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(20);
    agb_assert_true(! empty($applied['ok']), 'Authorized editor apply_staged_meta must succeed.');
    agb_assert_same('Approved Title', get_post_meta(20, '_anchorgenius_draft_title', true), 'Applied SEO title must be written to source post.');
    agb_assert_same('', get_post_meta(20, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true), 'Staged meta must be cleared after apply.');
});

agb_test('create_link_draft enforces bound service user and preserves admin SVG/blocks under anonymous REST context', static function (): void {
    $content = "<!-- wp:html -->\n<svg viewBox=\"0 0 10 10\"><circle cx=\"5\" cy=\"5\" r=\"4\"/></svg>\n<!-- /wp:html -->\n<!-- wp:paragraph -->\n<p>Check our coffee grinder guide before brewing.</p>\n<!-- /wp:paragraph -->";
    $GLOBALS['__agb_posts'][30] = new WP_Post([
        'ID' => 30,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Coffee Guide',
        'post_content' => $content,
    ]);

    // Without configured service user -> fails closed!
    $noUser = AnchorGenius_Bridge_Block_Patcher::create_link_draft(30, 'coffee grinder guide before brewing', 'coffee grinder guide', '/guides/grinders');
    agb_assert_same('service_user_required', $noUser['code'], 'Must fail closed when no service user is configured.');

    // Configure service user 9 with edit_post on 30, running under REST user 0 -> preserves <svg> and re-enables KSES!
    update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 9);
    $GLOBALS['__agb_user_caps'][9]['edit_post'] = [30];
    $GLOBALS['__agb_current_user_id'] = 0;

    $created = AnchorGenius_Bridge_Block_Patcher::create_link_draft(30, 'coffee grinder guide before brewing', 'coffee grinder guide', '/guides/grinders');
    agb_assert_true(! empty($created['ok']), 'Draft creation should succeed with authorized service user.');
    $draft = get_post((int) $created['draft_post_id']);
    agb_assert_true($draft instanceof WP_Post, 'Draft post must be created.');
    agb_assert_same('Coffee Guide (SEO Draft)', $draft->post_title, 'Draft title should use neutral (SEO Draft) suffix.');
    agb_assert_true(str_contains($draft->post_content, '<svg viewBox="0 0 10 10">'), 'Existing published SVG block must not be stripped by KSES.');
    agb_assert_true((bool) $GLOBALS['__agb_kses_active'], 'KSES filters must be restored immediately after wp_insert_post.');
});

agb_test('create_link_draft accepts non-canonical Gutenberg block JSON spacing and preserves backslashes in post_excerpt', static function (): void {
    // Non-canonical whitespace after colon in Gutenberg JSON attribute: {"align": "left"}
    $content = "<!-- wp:paragraph {\"align\": \"left\"} -->\n<p>Check our coffee grinder guide before brewing.</p>\n<!-- /wp:paragraph -->";
    $GLOBALS['__agb_posts'][31] = new WP_Post([
        'ID' => 31,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Spaced JSON Post',
        'post_content' => $content,
        'post_excerpt' => 'Windows path C:\\guides\\grinders and quote "ok"',
    ]);
    update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 9);
    $GLOBALS['__agb_user_caps'][9]['edit_post'] = [31];
    $GLOBALS['__agb_current_user_id'] = 0;

    $created = AnchorGenius_Bridge_Block_Patcher::create_link_draft(
        31,
        'coffee grinder guide before brewing',
        'coffee grinder guide',
        '/guides/grinders'
    );

    agb_assert_true(! empty($created['ok']), 'Non-canonical Gutenberg JSON spacing must pass canonical baseline integrity check.');
    $draft = get_post((int) $created['draft_post_id']);
    agb_assert_true($draft instanceof WP_Post, 'Draft post must be created.');
    agb_assert_same(
        'Windows path C:\\guides\\grinders and quote "ok"',
        $draft->post_excerpt,
        'Literal backslashes in post_excerpt must survive wp_insert_post unslashing.'
    );
});

agb_test('Abilities check_permission fails closed without post_id and checks edit_post on draft_post_id', static function (): void {
    $GLOBALS['__agb_posts'][40] = new WP_Post(['ID' => 40, 'post_type' => 'post', 'post_status' => 'publish']);
    $GLOBALS['__agb_posts'][41] = new WP_Post(['ID' => 41, 'post_type' => 'post', 'post_status' => 'draft']);
    $GLOBALS['__agb_current_user_id'] = 5;
    $GLOBALS['__agb_user_caps'][5]['edit_posts'] = [-1];
    $GLOBALS['__agb_user_caps'][5]['edit_post'] = [40]; // Can edit 40, CANNOT edit 41!

    agb_assert_same(false, AnchorGenius_Bridge_Abilities::check_permission(null), 'Null input must fail closed (never fall back to edit_posts).');
    agb_assert_same(false, AnchorGenius_Bridge_Abilities::check_permission([]), 'Missing post_id must fail closed.');
    agb_assert_same(true, AnchorGenius_Bridge_Abilities::check_permission(['post_id' => 40]), 'Authorized edit_post on published post_id succeeds.');
    agb_assert_same(false, AnchorGenius_Bridge_Abilities::check_permission(['post_id' => 40, 'draft_post_id' => 41]), 'Must fail closed when user lacks edit_post on draft_post_id.');

    $GLOBALS['__agb_user_caps'][5]['edit_post'] = [40, 41];
    agb_assert_same(true, AnchorGenius_Bridge_Abilities::check_permission(['post_id' => 40, 'draft_post_id' => 41]), 'Succeeds when user can edit both post_id and draft_post_id.');
});

agb_test('Webhook enforces HTTPS, uses wp_safe_remote_post, and sends replay-protected canonical HMAC headers', static function (): void {
    $post = new WP_Post(['ID' => 50, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Live Post']);
    $GLOBALS['__agb_posts'][50] = $post;
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, 'secret%20<value>123456');

    agb_assert_true(AnchorGenius_Bridge_Webhook::is_valid_secret('secret%20<value>123456'), 'Valid printable ASCII secret with % and <> must be accepted without corruption.');
    agb_assert_true(! AnchorGenius_Bridge_Webhook::is_valid_secret('short'), 'Short secret must be rejected.');

    // Plaintext http:// webhook URL must be rejected!
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'http://app.example.com/webhooks/wordpress/1');
    AnchorGenius_Bridge_Webhook::on_transition_post_status('publish', 'draft', $post);
    agb_assert_same(0, count($GLOBALS['__agb_safe_posts']), 'Insecure http:// webhook URL must not be sent.');
    agb_assert_same(0, count($GLOBALS['__agb_unsafe_posts']), 'wp_remote_post must never be called.');

    // Valid https:// webhook URL with /webhooks/wordpress/1 sends v2 signature bound to integration_id = 1.
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://anchorgenius.com/api/v1/webhooks/wordpress/1');
    AnchorGenius_Bridge_Webhook::on_transition_post_status('publish', 'draft', $post);
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'HTTPS webhook must be sent via wp_safe_remote_post.');
    agb_assert_same(0, count($GLOBALS['__agb_unsafe_posts']), 'wp_remote_post must never be called.');

    $sent = $GLOBALS['__agb_safe_posts'][0];
    $headers = $sent['args']['headers'];
    $body = (string) $sent['args']['body'];
    $ts = (string) ($headers['X-Webhook-Timestamp'] ?? '');
    $delivery = (string) ($headers['X-Webhook-Delivery'] ?? '');
    $sig = (string) ($headers['X-Webhook-Signature'] ?? '');

    agb_assert_true($ts !== '' && ctype_digit($ts), 'X-Webhook-Timestamp must be a numeric unix timestamp.');
    agb_assert_true($delivery !== '', 'X-Webhook-Delivery must be non-empty.');
    agb_assert_same('2', $headers['X-Webhook-Version'] ?? '', 'Webhook should declare X-Webhook-Version: 2.');
    agb_assert_same(
        AnchorGenius_Bridge_Webhook::sign_payload_v2('1', $body, 'secret%20<value>123456', $ts, $delivery),
        $sig,
        'X-Webhook-Signature must match canonical v2 integration_id.timestamp.delivery.body HMAC-SHA256.'
    );

    // Custom webhook URL without numeric suffix falls back to v1 canonical signature.
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://hooks.example.com/wordpress-notify');
    AnchorGenius_Bridge_Webhook::on_transition_post_status('publish', 'draft', $post);
    agb_assert_same(2, count($GLOBALS['__agb_safe_posts']), 'Second webhook should be sent.');
    $sent2 = $GLOBALS['__agb_safe_posts'][1];
    $h2 = $sent2['args']['headers'];
    agb_assert_same(
        AnchorGenius_Bridge_Webhook::sign_payload((string) $sent2['args']['body'], 'secret%20<value>123456', (string) $h2['X-Webhook-Timestamp'], (string) $h2['X-Webhook-Delivery']),
        (string) $h2['X-Webhook-Signature'],
        'Legacy URL without integration_id falls back to v1 signature.'
    );
});

agb_test('v2.0: shared matching-vectors.json HTML vectors match canonical behavior', static function (): void {
    $vectors_path = is_file(__DIR__.'/fixtures/matching-vectors.json') ? __DIR__.'/fixtures/matching-vectors.json' : __DIR__.'/../../../spec/matching-vectors.json';
    $raw = file_get_contents($vectors_path);
    agb_assert_true(is_string($raw), 'matching-vectors.json must exist.');
    $decoded = json_decode($raw, true);
    agb_assert_true(is_array($decoded) && is_array($decoded['html_cases'] ?? null), 'matching-vectors.json must decode.');

    foreach ($decoded['visible_normalization'] ?? [] as $normCase) {
        agb_assert_same(
            (string) $normCase['expected'],
            AnchorGenius_Bridge_Block_Patcher::normalize_visible_text((string) $normCase['input']),
            'Visible normalization mismatch for '.$normCase['name']
        );
    }

    foreach ($decoded['html_cases'] as $vector) {
        $op = (string) ($vector['operation'] ?? 'insert');
        $content = (string) $vector['content'];
        $id = (string) $vector['id'];
        $params = [
            'operation' => $op,
            'before_excerpt' => (string) ($vector['before_excerpt'] ?? ''),
            'anchor_text' => $vector['anchor_text'] ?? null,
            'target_url' => $vector['target_url'] ?? null,
            'existing_href' => $vector['existing_href'] ?? null,
            'existing_anchor' => $vector['existing_anchor'] ?? null,
            'new_anchor_text' => $vector['new_anchor_text'] ?? null,
        ];

        if (array_key_exists('rel', $vector)) {
            $params['rel'] = $vector['rel'];
        }

        $res = AnchorGenius_Bridge_Block_Patcher::apply_operation($content, $params);

        if (! empty($vector['expect_ok'])) {
            agb_assert_true(! empty($res['ok']), "Vector {$id} expected ok=true, got: ".json_encode($res));

            if (isset($vector['expect_content']) && is_string($vector['expect_content'])) {
                agb_assert_same($vector['expect_content'], (string) $res['content'], "Vector {$id} output mismatch.");
            }
        } else {
            agb_assert_true(empty($res['ok']), "Vector {$id} expected failure, got ok=true.");
        }
    }
});

agb_test('v2.0: document extraction, link update/remove, revision conflict (409), and idempotent patch_id', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 9;
    $GLOBALS['__agb_user_caps'][9] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    $token = AnchorGenius_Bridge_Auth::generate_token(9);
    $GLOBALS['__agb_current_user_id'] = 0;

    $post = new WP_Post([
        'ID' => 300,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Grinder Basics',
        'post_content' => "<!-- wp:paragraph -->\n<p>Read our <a href=\"/old-guide\" class=\"btn\" rel=\"nofollow\">grinder&rsquo;s guide</a> before buying.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p><a href=\"/img-target\"><img src=\"/hero.jpg\" alt=\"Hero\" /></a></p>\n<!-- /wp:paragraph -->",
    ]);
    $GLOBALS['__agb_posts'][300] = $post;
    $GLOBALS['__agb_url_map']['https://example.com/grinder-basics'] = 300;
    $headers = ['Authorization' => 'Bearer '.$token['token']];

    $doc_res = AnchorGenius_Bridge_Rest_Controller::handle_document(new WP_REST_Request('/anchorgenius/v1/document', $headers, ['url' => 'https://example.com/grinder-basics']));
    agb_assert_same(200, $doc_res->status, '/document must return 200.');
    $rev = (string) $doc_res->data['revision'];
    agb_assert_true(isset($doc_res->data['permalink']) && is_string($doc_res->data['permalink']), '/document must emit permalink.');
    agb_assert_same('none', $doc_res->data['seo']['provider'] ?? null, '/document seo must emit canonical provider key.');
    agb_assert_same(true, $doc_res->data['blocks'][0]['eligible'] ?? null, '/document blocks must emit canonical eligible key.');
    agb_assert_same(2, count($doc_res->data['links']), 'Should list both text link and image link.');
    agb_assert_same(true, $doc_res->data['links'][0]['editable'], 'Text link must be editable.');
    agb_assert_same(true, $doc_res->data['links'][0]['supports_rel'] ?? null, 'WordPress links must report supports_rel=true.');
    agb_assert_true(str_contains((string) ($doc_res->data['links'][0]['anchor_text'] ?? ''), 'grinder'), 'WordPress links must emit canonical anchor_text.');
    agb_assert_true(str_contains((string) ($doc_res->data['links'][0]['context_excerpt'] ?? ''), 'Read our'), 'WordPress links must emit canonical context_excerpt.');
    agb_assert_same(false, $doc_res->data['links'][1]['editable'], 'Image-only link must be marked non-editable.');

    // Wrong expected_revision returns HTTP 409 revision_conflict!
    $stale_err = AnchorGenius_Bridge_Rest_Controller::handle_create_link_draft(new WP_REST_Request('/anchorgenius/v1/drafts/link', $headers, [
        'url' => 'https://example.com/grinder-basics',
        'operation' => 'update',
        'expected_revision' => 'sha256:0000000000000000',
        'before_excerpt' => "Read our grinder's guide before buying.",
        'existing_href' => '/old-guide',
        'target_url' => '/new-guide',
    ]));
    agb_assert_true(is_wp_error($stale_err), 'Stale revision must return WP_Error.');
    agb_assert_same('revision_conflict', $stale_err->get_error_code(), 'Stale revision code must be revision_conflict.');
    agb_assert_same(409, $stale_err->get_error_data()['status'], 'revision_conflict must map to HTTP 409.');

    // Image-only link update is refused with unsupported_block!
    $img_err = AnchorGenius_Bridge_Block_Patcher::patch_link_update($post->post_content, [
        'before_excerpt' => '<a href="/img-target"><img src="/hero.jpg" alt="Hero" /></a>',
        'existing_href' => '/img-target',
        'target_url' => '/new-target',
    ]);
    agb_assert_true(empty($img_err['ok']), 'Image-only link update must fail closed.');
    agb_assert_same('unsupported_block', $img_err['code'], 'Image-only link must return unsupported_block.');

    // Update link href, anchor, and clear rel while keeping class="btn" + idempotent patch_id reuse!
    $update_req = new WP_REST_Request('/anchorgenius/v1/drafts/link', $headers, [
        'url' => 'https://example.com/grinder-basics',
        'operation' => 'update',
        'expected_revision' => $rev,
        'before_excerpt' => "Read our grinder's guide before buying.",
        'link_id' => $doc_res->data['links'][0]['link_id'],
        'existing_href' => '/old-guide',
        'target_url' => '/new-guide',
        'new_anchor_text' => 'burr grinder guide',
        'rel' => '',
        'patch_id' => '901',
    ]);
    $u1 = AnchorGenius_Bridge_Rest_Controller::handle_create_link_draft($update_req);
    agb_assert_same(201, $u1->status, 'First update draft returns 201.');
    $draft_post = get_post((int) $u1->data['draft_post_id']);
    agb_assert_true(str_contains($draft_post->post_content, '<a href="/new-guide" class="btn">burr grinder guide</a>'), 'Updated link must clear rel, update href/anchor, and keep class.');

    $u2 = AnchorGenius_Bridge_Rest_Controller::handle_create_link_draft($update_req);
    agb_assert_same(200, $u2->status, 'Idempotent retry returns 200.');
    agb_assert_same($u1->data['draft_post_id'], $u2->data['draft_post_id'], 'Idempotent retry reuses the same draft post ID.');

    // Remove link unwraps cleanly keeping visible text!
    $removed = AnchorGenius_Bridge_Block_Patcher::patch_link_remove($post->post_content, [
        'before_excerpt' => "Read our grinder's guide before buying.",
        'existing_href' => '/old-guide',
    ]);
    agb_assert_true(! empty($removed['ok']), 'Link remove should succeed.');
    agb_assert_true(str_contains((string) $removed['content'], '<p>Read our grinder&rsquo;s guide before buying.</p>'), 'Link remove must keep inner text and entities intact.');
});

agb_test('v2.0: wp-admin Apply blocks human-edit conflict, composes two patches, blocks direct draft publish, and refuses shortcodes & SEO templates', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 11;
    $GLOBALS['__agb_user_caps'][11] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    AnchorGenius_Bridge_Auth::generate_token(11);
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://anchorgenius.com/api/v1/webhooks/wordpress/7');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '0123456789abcdef0123456789abcdef');

    // Anchor containing [gallery] or <!-- wp: is rejected!
    $sc_anchor = AnchorGenius_Bridge_Block_Patcher::patch_content('<p>Use [gallery] here.</p>', 'Use [gallery] here.', '[gallery]', '/x');
    agb_assert_true(empty($sc_anchor['ok']) && $sc_anchor['code'] === 'invalid_input', 'Shortcode in anchor_text must be rejected.');
    $wp_anchor = AnchorGenius_Bridge_Block_Patcher::patch_content('<p>Use <!-- wp:foo --> here.</p>', 'Use <!-- wp:foo --> here.', '<!-- wp:foo', '/x');
    agb_assert_true(empty($wp_anchor['ok']) && $wp_anchor['code'] === 'invalid_input', 'Gutenberg comment in anchor_text must be rejected.');

    $post = new WP_Post([
        'ID' => 400,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Brewing',
        'post_content' => "<!-- wp:paragraph -->\n<p>First paragraph mentions coffee grinders clearly.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Second paragraph mentions gooseneck kettles clearly.</p>\n<!-- /wp:paragraph -->",
    ]);
    $GLOBALS['__agb_posts'][400] = $post;

    // SEO template variable refusal (%%title%% and %sep%).
    $bad_seo1 = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(400, '%%title%% | Brand', null, null, '701');
    agb_assert_true(empty($bad_seo1['ok']) && $bad_seo1['code'] === 'invalid_meta_template', '%%title%% template variable must be refused.');
    $bad_seo2 = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(400, null, 'Great guide %sep% coffee', null, '702');
    agb_assert_true(empty($bad_seo2['ok']) && $bad_seo2['code'] === 'invalid_meta_template', '%sep% template variable must be refused.');

    // Stage two drafts from the same revision.
    $d1 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(400, 'First paragraph mentions coffee grinders clearly.', 'coffee grinders', '/grinders', null, '801');
    $d2 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(400, 'Second paragraph mentions gooseneck kettles clearly.', 'gooseneck kettles', '/kettles', null, '802');
    agb_assert_true(! empty($d1['ok']) && ! empty($d2['ok']), 'Both drafts should be created.');

    // Direct publishing of a linked draft copy MUST be forced back to draft!
    $filtered = AnchorGenius_Bridge_Block_Patcher::prevent_direct_publish_of_draft_copy(
        ['post_status' => 'publish'],
        ['ID' => (int) $d1['draft_post_id']]
    );
    agb_assert_same('draft', $filtered['post_status'], 'Direct publishing of linked draft copy must be blocked.');

    // Applying d1 then d2 composes cleanly without clobbering d1!
    $a1 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $d1['draft_post_id']);
    $a2 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $d2['draft_post_id']);
    agb_assert_true(! empty($a1['ok']) && ! empty($a2['ok']), 'Sequential apply of two drafts must succeed.');
    agb_assert_true(str_contains($GLOBALS['__agb_posts'][400]->post_content, '<a href="/grinders">coffee grinders</a>'), 'First link must survive second apply.');
    agb_assert_true(str_contains($GLOBALS['__agb_posts'][400]->post_content, '<a href="/kettles">gooseneck kettles</a>'), 'Second link must be applied.');
    agb_assert_same(null, get_post((int) $d1['draft_post_id']), 'Applied draft copy 1 must be deleted.');

    // Draft created before a human edits the live post MUST conflict on apply without overwriting!
    $d3 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(400, 'First paragraph mentions coffee grinders clearly.', 'First paragraph', '/intro', null, '803');
    // Wait: coffee grinders is already linked in p1, so let's draft on a fresh paragraph in post 401.
    $GLOBALS['__agb_posts'][401] = new WP_Post([
        'ID' => 401,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Water',
        'post_content' => '<p>Filtered water improves espresso extraction.</p>',
    ]);
    $d_human = AnchorGenius_Bridge_Block_Patcher::create_link_draft(401, 'Filtered water improves espresso extraction.', 'espresso extraction', '/espresso', null, '804');
    agb_assert_true(! empty($d_human['ok']), 'Draft before human edit should succeed.');
    // Human edits post 401 directly in wp-admin!
    $GLOBALS['__agb_posts'][401]->post_content = '<p>Filtered water improves espresso extraction and crema balance.</p>';
    $conflict = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $d_human['draft_post_id']);
    agb_assert_true(empty($conflict['ok']) && $conflict['code'] === 'source_modified_conflict', 'Applying draft after human edit must return source_modified_conflict.');
    agb_assert_same('<p>Filtered water improves espresso extraction and crema balance.</p>', $GLOBALS['__agb_posts'][401]->post_content, 'Human edit must NOT be overwritten.');
});

agb_test('SEO plugin meta keys and Abilities API missing-function guard work cleanly', static function (): void {
    agb_assert_same(
        ['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc'],
        AnchorGenius_Bridge_Seo_Meta::get_meta_keys('yoast'),
        'Yoast keys must match.'
    );
    agb_assert_same(
        ['title' => 'rank_math_title', 'description' => 'rank_math_description'],
        AnchorGenius_Bridge_Seo_Meta::get_meta_keys('rank_math'),
        'Rank Math keys must match.'
    );
    agb_assert_same(
        ['title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc'],
        AnchorGenius_Bridge_Seo_Meta::get_meta_keys('seopress'),
        'SEOPress keys must match.'
    );
    agb_assert_same(
        ['title' => '_genesis_title', 'description' => '_genesis_description'],
        AnchorGenius_Bridge_Seo_Meta::get_meta_keys('the_seo_framework'),
        'The SEO Framework keys must match.'
    );

    // Must not throw or fatal on WP < 6.9 where wp_register_ability() does not exist.
    AnchorGenius_Bridge_Abilities::register_category();
    AnchorGenius_Bridge_Abilities::register_abilities();
    agb_assert_true(true, 'Abilities guard returned cleanly.');
});

agb_test('H4/H5/M9: meta box has zero nested <form>, unrelated edits never fire webhooks, Apply fires once, and meta staging merges & reuses patch_id', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 12;
    $GLOBALS['__agb_user_caps'][12] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    $token = AnchorGenius_Bridge_Auth::generate_token(12);
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://anchorgenius.com/api/v1/webhooks/wordpress/15');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '0123456789abcdef0123456789abcdef');
    $headers = ['Authorization' => 'Bearer '.$token['token']];

    $post = new WP_Post([
        'ID' => 500,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Espresso Ratios',
        'post_content' => "<!-- wp:paragraph -->\n<p>Check our coffee grinder guide for dialing in espresso.</p>\n<!-- /wp:paragraph -->",
    ]);
    $GLOBALS['__agb_posts'][500] = $post;

    // 1. Create a link draft with patch_id=950 (writes META_LAST_DRAFT audit on source post 500).
    $draft = AnchorGenius_Bridge_Block_Patcher::create_link_draft(500, 'coffee grinder guide for dialing in espresso.', 'coffee grinder guide', '/grinders', null, '950');
    agb_assert_true(! empty($draft['ok']), 'Link draft creation must succeed.');
    $draft_post = get_post((int) $draft['draft_post_id']);
    agb_assert_true($draft_post instanceof WP_Post, 'Draft post must exist.');

    // H4: Render meta box for the linked draft -> MUST NOT contain any <form> tag inside add_meta_box!
    anchorgenius_bridge_apply_form_queue(null, true);
    ob_start();
    anchorgenius_bridge_render_review_meta_box($draft_post);
    $box_html = (string) ob_get_clean();
    agb_assert_true(! str_contains(strtolower($box_html), '<form'), 'Meta box HTML must NEVER contain nested <form> tags.');
    agb_assert_true(str_contains($box_html, 'form="agb-apply-draft-form-'.$draft_post->ID.'"'), 'Meta box must bind submit button via HTML5 form attribute.');

    ob_start();
    anchorgenius_bridge_render_apply_forms();
    $footer_html = (string) ob_get_clean();
    agb_assert_true(str_contains($footer_html, '<form id="agb-apply-draft-form-'.$draft_post->ID.'"'), 'admin_footer must render the standalone apply draft form.');

    // H5a: An unrelated editor edit (publish -> publish) on source post 500 while draft 950 is pending MUST NOT send any webhook!
    wp_update_post(['ID' => 500, 'post_status' => 'publish']);
    agb_assert_same(0, count($GLOBALS['__agb_safe_posts']), 'Unrelated publish->publish edit with pending draft must fire ZERO webhooks.');

    // H5b: Applying the draft MUST fire EXACTLY ONE webhook (never 2!) and MUST NOT leave META_PATCH_ID on post 500!
    $applied = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $draft['draft_post_id']);
    agb_assert_true(! empty($applied['ok']), 'apply_draft_to_source must succeed.');
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'apply_draft_to_source must fire EXACTLY ONE webhook.');
    $wh_body = json_decode((string) $GLOBALS['__agb_safe_posts'][0]['args']['body'], true);
    agb_assert_same('950', $wh_body['patch_id'] ?? null, 'Apply webhook must carry patch_id 950.');
    agb_assert_same('', get_post_meta(500, AnchorGenius_Bridge_Block_Patcher::META_PATCH_ID, true), 'META_PATCH_ID must not remain permanently on published source post.');

    // Subsequent unrelated edit after Apply STILL fires ZERO webhooks!
    wp_update_post(['ID' => 500, 'post_status' => 'publish']);
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'Future unrelated edits after Apply must fire ZERO webhooks.');

    // M9: Staging meta_title (patch 951) then meta_description (patch 952) preserves BOTH; retrying 951 returns HTTP 200 idempotent_reuse!
    $r1 = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', $headers, [
        'post_id' => 500,
        'meta_title' => 'Espresso Ratios Guide',
        'patch_id' => '951',
    ]));
    agb_assert_same(201, $r1->status, 'First meta_title stage returns 201.');

    $r2 = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', $headers, [
        'post_id' => 500,
        'meta_description' => 'Dial in your 1:2 espresso extraction ratio.',
        'patch_id' => '952',
    ]));
    agb_assert_same(201, $r2->status, 'Second meta_description stage returns 201.');
    agb_assert_same('Espresso Ratios Guide', $r2->data['meta_title'], 'Staging description must preserve already-staged title.');
    agb_assert_same('Dial in your 1:2 espresso extraction ratio.', $r2->data['meta_description'], 'Staged description must be stored.');
    agb_assert_same(['951', '952'], $r2->data['patch_ids'], 'Both patch IDs must be tracked.');

    $r1_retry = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', $headers, [
        'post_id' => 500,
        'meta_title' => 'Espresso Ratios Guide',
        'patch_id' => '951',
    ]));
    agb_assert_same(200, $r1_retry->status, 'Duplicate patch_id meta stage must return 200.');
    agb_assert_same(true, $r1_retry->data['idempotent_reuse'], 'Duplicate patch_id must report idempotent_reuse=true.');
    agb_assert_same('Dial in your 1:2 espresso extraction ratio.', $r1_retry->data['meta_description'], 'Idempotent retry must not wipe description.');

    // H4 for staged meta box: zero nested <form> tags!
    anchorgenius_bridge_apply_form_queue(null, true);
    ob_start();
    anchorgenius_bridge_render_review_meta_box($GLOBALS['__agb_posts'][500]);
    $meta_box_html = (string) ob_get_clean();
    agb_assert_true(! str_contains(strtolower($meta_box_html), '<form'), 'Staged meta review box must NEVER contain nested <form> tags.');
    agb_assert_true(str_contains($meta_box_html, 'form="agb-apply-meta-form-500"'), 'Staged meta review box must use HTML5 form attribute.');

    // Applying staged meta writes both fields and fires webhooks for both patch IDs 951 and 952!
    $meta_applied = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(500);
    agb_assert_true(! empty($meta_applied['ok']), 'apply_staged_meta must succeed.');
    agb_assert_same('Espresso Ratios Guide', get_post_meta(500, '_anchorgenius_draft_title', true), 'Title must be applied.');
    agb_assert_same('Dial in your 1:2 espresso extraction ratio.', get_post_meta(500, '_anchorgenius_draft_description', true), 'Description must be applied.');
    agb_assert_same(3, count($GLOBALS['__agb_safe_posts']), 'Applying merged title + description meta must fire webhooks for both patch IDs.');
    $wh2 = json_decode((string) $GLOBALS['__agb_safe_posts'][1]['args']['body'], true);
    $wh3 = json_decode((string) $GLOBALS['__agb_safe_posts'][2]['args']['body'], true);
    agb_assert_same('951', $wh2['patch_id'] ?? null, 'First meta webhook must carry patch_id 951.');
    agb_assert_same('952', $wh3['patch_id'] ?? null, 'Second meta webhook must carry patch_id 952.');
});

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    echo sprintf("\nSummary: %d passed, %d failed\n", $passed, $failed);
    exit($failed > 0 ? 1 : 0);
}
