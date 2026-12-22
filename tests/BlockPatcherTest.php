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
    define('ANCHORGENIUS_BRIDGE_VERSION', '2.1.1');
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
/** @var bool */
$GLOBALS['__agb_simulate_multisite_kses'] = false;
/** @var callable|null */
$GLOBALS['__agb_post_save_filter'] = null;
/** @var list<array{url: string, args: array<string, mixed>}> */
$GLOBALS['__agb_safe_posts'] = [];
/** @var list<mixed> */
$GLOBALS['__agb_safe_post_responses'] = [];
/** @var list<array{url: string, args: array<string, mixed>}> */
$GLOBALS['__agb_unsafe_posts'] = [];
/** @var string|null */
$GLOBALS['__agb_api_origin'] = null;
/** @var string|null */
$GLOBALS['__agb_seo_plugin'] = null;
/** @var string */
$GLOBALS['__agb_home_url'] = 'https://example.com/';
/** @var string */
$GLOBALS['__agb_rest_url_base'] = 'https://example.com/wp-json/';
/** @var array<int, int> */
$GLOBALS['__agb_post_locks'] = [];
/** @var list<int> */
$GLOBALS['__agb_cleaned_post_caches'] = [];
/** @var list<array{hook: string, args: list<mixed>}> */
$GLOBALS['__agb_actions_fired'] = [];
/** @var list<array<string, mixed>> */
$GLOBALS['__agb_get_posts_calls'] = [];
/** @var int */
$GLOBALS['__agb_get_post_calls'] = 0;
/** @var list<string> */
$GLOBALS['__agb_public_post_types'] = ['post', 'page'];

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

        /** @var array<string, string> */
        private array $headers = [];

        public function __construct(mixed $data = null, int $status = 200)
        {
            $this->data = $data;
            $this->status = $status;
        }

        public function header(string $key, string $value, bool $replace = true): void
        {
            if ($replace || ! isset($this->headers[$key])) {
                $this->headers[$key] = $value;
            }
        }

        /**
         * @return array<string, string>
         */
        public function get_headers(): array
        {
            return $this->headers;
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

function delete_transient(string $transient): bool
{
    unset($GLOBALS['__agb_transients'][$transient]);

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

    if ($hook === 'anchorgenius_bridge_api_origin' && is_string($GLOBALS['__agb_api_origin'])) {
        return $GLOBALS['__agb_api_origin'];
    }

    if ($hook === 'anchorgenius_bridge_detected_seo_plugin' && is_string($GLOBALS['__agb_seo_plugin'])) {
        return $GLOBALS['__agb_seo_plugin'];
    }

    return $value;
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['__agb_current_user_id'];
}

function is_user_logged_in(): bool
{
    return get_current_user_id() > 0;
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
    $GLOBALS['__agb_get_post_calls']++;

    return $GLOBALS['__agb_posts'][$post_id] ?? null;
}

function get_post_status(int $post_id): string|false
{
    $post = $GLOBALS['__agb_posts'][$post_id] ?? null;

    return $post instanceof WP_Post ? (string) $post->post_status : false;
}

function wp_trash_post(int $post_id): WP_Post|false|null
{
    if (! isset($GLOBALS['__agb_posts'][$post_id])) {
        return false;
    }

    $GLOBALS['__agb_posts'][$post_id]->post_status = 'trash';

    return $GLOBALS['__agb_posts'][$post_id];
}

function wp_check_post_lock(int $post_id): int|false
{
    $lock_user = (int) ($GLOBALS['__agb_post_locks'][$post_id] ?? 0);

    if ($lock_user > 0 && $lock_user !== get_current_user_id()) {
        return $lock_user;
    }

    return false;
}

function clean_post_cache(int $post_id): void
{
    $GLOBALS['__agb_cleaned_post_caches'][] = $post_id;
}

function do_action(string $hook, mixed ...$args): void
{
    $GLOBALS['__agb_actions_fired'][] = ['hook' => $hook, 'args' => array_values($args)];
}

/**
 * @param  array<string, mixed>  $args
 * @return array<string, string>
 */
function get_post_types(array $args = [], string $output = 'names'): array
{
    $types = $GLOBALS['__agb_public_post_types'];
    $map = [];

    foreach ($types as $slug) {
        $map[$slug] = $slug;
    }

    return $map;
}

function plugin_basename(string $file): string
{
    return 'anchorgenius-bridge/'.basename($file);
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
        $content = stripslashes($data['post_content']);

        // Simulate Multisite site-admin KSES stripping <iframe> and <svg> when filters remain active!
        if ($GLOBALS['__agb_kses_active'] && (get_current_user_id() === 0 || $GLOBALS['__agb_simulate_multisite_kses'])) {
            $content = (string) preg_replace('/<(?:svg|iframe)\b.*?<\/(?:svg|iframe)>/is', '', $content);
        }

        if (is_callable($GLOBALS['__agb_post_save_filter'])) {
            $content = (string) ($GLOBALS['__agb_post_save_filter'])($content);
        }

        $post->post_content = $content;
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
function wp_safe_remote_post(string $url, array $args = []): mixed
{
    $GLOBALS['__agb_safe_posts'][] = ['url' => $url, 'args' => $args];

    if ($GLOBALS['__agb_safe_post_responses'] !== []) {
        return array_shift($GLOBALS['__agb_safe_post_responses']);
    }

    return ['response' => ['code' => 200], 'body' => ''];
}

function wp_remote_retrieve_response_code(mixed $response): int
{
    if (! is_array($response)) {
        return 0;
    }

    return (int) ($response['response']['code'] ?? 0);
}

function wp_remote_retrieve_body(mixed $response): string
{
    if (! is_array($response)) {
        return '';
    }

    return is_string($response['body'] ?? null) ? $response['body'] : '';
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

function _n(string $single, string $plural, int $number, string $domain = 'default'): string
{
    return $number === 1 ? $single : $plural;
}

function admin_url(string $path = ''): string
{
    return 'https://example.com/wp-admin/'.ltrim($path, '/');
}

function home_url(string $path = ''): string
{
    return rtrim((string) $GLOBALS['__agb_home_url'], '/').'/'.ltrim($path, '/');
}

function rest_url(string $path = ''): string
{
    $base = (string) $GLOBALS['__agb_rest_url_base'];

    if (str_contains($base, '?')) {
        return $base.ltrim($path, '/');
    }

    return rtrim($base, '/').'/'.ltrim($path, '/');
}

function plugins_url(string $path = '', string $plugin = ''): string
{
    return 'https://example.com/wp-content/plugins/anchorgenius-bridge/'.ltrim($path, '/');
}

/**
 * Mirrors WordPress core add_query_arg(): does NOT auto-encode parameter values.
 * Callers passing URLs containing '&' must pre-encode values with rawurlencode().
 *
 * @param  array<string, scalar>  $args
 */
function add_query_arg(array $args, string $url): string
{
    $pairs = [];

    foreach ($args as $key => $val) {
        $pairs[] = $key.'='.$val;
    }

    $separator = str_contains($url, '?') ? '&' : '?';

    return $url.$separator.implode('&', $pairs);
}

function wp_nonce_url(string $actionurl, string $action = '-1', string $name = '_wpnonce'): string
{
    return add_query_arg([$name => 'nonce_'.$action], $actionurl);
}

/**
 * @param  array<string, mixed>  $args
 * @return list<WP_Post>|list<int>
 */
function get_posts(array $args = []): array
{
    $GLOBALS['__agb_get_posts_calls'][] = $args;

    $raw_types = $args['post_type'] ?? ['post'];
    $any_type = $raw_types === 'any' || (is_array($raw_types) && in_array('any', $raw_types, true));
    $post_types = is_array($raw_types) ? $raw_types : [$raw_types];
    $raw_statuses = $args['post_status'] ?? ['publish'];
    $any_status = $raw_statuses === 'any' || (is_array($raw_statuses) && in_array('any', $raw_statuses, true));
    $post_statuses = is_array($raw_statuses) ? $raw_statuses : [$raw_statuses];
    $post_in = isset($args['post__in']) && is_array($args['post__in']) ? array_map('intval', $args['post__in']) : null;
    $meta_key = isset($args['meta_key']) && is_string($args['meta_key']) ? $args['meta_key'] : '';
    $meta_query = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
    $limit = isset($args['posts_per_page']) ? (int) $args['posts_per_page'] : 100;
    $paged = isset($args['paged']) ? max(1, (int) $args['paged']) : 1;
    $fields = isset($args['fields']) && is_string($args['fields']) ? $args['fields'] : 'all';

    $matched = [];

    foreach ($GLOBALS['__agb_posts'] as $post) {
        if (! $post instanceof WP_Post) {
            continue;
        }
        if ($post_in !== null && ! in_array((int) $post->ID, $post_in, true)) {
            continue;
        }
        if (! $any_type && ! in_array($post->post_type, $post_types, true)) {
            continue;
        }
        if (! $any_status && ! in_array($post->post_status, $post_statuses, true)) {
            continue;
        }
        if ($meta_key !== '') {
            $meta_val = $GLOBALS['__agb_post_meta'][$post->ID][$meta_key] ?? null;
            if ($meta_val === null || $meta_val === '') {
                continue;
            }
        }
        if ($meta_query !== []) {
            $matched_query = true;
            foreach ($meta_query as $clause) {
                if (! is_array($clause) || ! isset($clause['key'])) {
                    continue;
                }
                $actual = $GLOBALS['__agb_post_meta'][$post->ID][(string) $clause['key']] ?? null;
                if (array_key_exists('value', $clause)) {
                    if ($actual === null || (string) $actual !== (string) $clause['value']) {
                        $matched_query = false;
                        break;
                    }
                } elseif ($actual === null || $actual === '') {
                    $matched_query = false;
                    break;
                }
            }
            if (! $matched_query) {
                continue;
            }
        }
        $matched[] = $post;
    }

    if ($limit > 0) {
        $offset = ($paged - 1) * $limit;
        $matched = array_slice($matched, $offset, $limit);
    }

    if ($fields === 'ids') {
        return array_map(static fn (WP_Post $p): int => (int) $p->ID, $matched);
    }

    return $matched;
}

function add_filter(string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1): bool
{
    return true;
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
    $GLOBALS['__agb_simulate_multisite_kses'] = false;
    $GLOBALS['__agb_post_save_filter'] = null;
    $GLOBALS['__agb_safe_posts'] = [];
    $GLOBALS['__agb_safe_post_responses'] = [];
    $GLOBALS['__agb_unsafe_posts'] = [];
    $GLOBALS['__agb_api_origin'] = null;
    $GLOBALS['__agb_seo_plugin'] = null;
    $GLOBALS['__agb_home_url'] = 'https://example.com/';
    $GLOBALS['__agb_rest_url_base'] = 'https://example.com/wp-json/';
    $GLOBALS['__agb_post_locks'] = [];
    $GLOBALS['__agb_cleaned_post_caches'] = [];
    $GLOBALS['__agb_actions_fired'] = [];
    $GLOBALS['__agb_get_posts_calls'] = [];
    $GLOBALS['__agb_get_post_calls'] = 0;
    $GLOBALS['__agb_public_post_types'] = ['post', 'page'];
    $_GET = [];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    if (class_exists('AnchorGenius_Bridge_Proposals_Admin')) {
        AnchorGenius_Bridge_Proposals_Admin::reset_column_cache();
    }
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

agb_test('stage_meta_draft requires supported SEO plugin, service-user edit_post on source and linked draft, explicit META_SOURCE_POST linkage, and apply_staged_meta enforces edit_post', static function (): void {
    $GLOBALS['__agb_posts'][20] = new WP_Post(['ID' => 20, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Source']);
    $GLOBALS['__agb_posts'][21] = new WP_Post(['ID' => 21, 'post_type' => 'post', 'post_status' => 'draft', 'post_parent' => 20, 'post_title' => 'Unrelated Child Draft']);
    $GLOBALS['__agb_current_user_id'] = 0;
    $GLOBALS['__agb_seo_plugin'] = 'yoast';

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
    agb_assert_same('', get_post_meta(21, '_yoast_wpseo_title', true), 'No SEO meta may be written to unauthorized draft.');

    // 5. Grant edit_post on both 20 and 21 -> succeeds!
    $GLOBALS['__agb_user_caps'][9]['edit_post'] = [20, 21];
    $ok = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(20, 'Approved Title', null, 21);
    agb_assert_true(! empty($ok['ok']), 'Explicit META_SOURCE_POST linked draft with authorized service user must succeed.');
    agb_assert_same('Approved Title', get_post_meta(21, '_yoast_wpseo_title', true), 'Staged title should be written to authorized linked draft.');

    // 6. apply_staged_meta() enforces current_user_can('edit_post', 20) and applies staged SEO meta cleanly.
    $denied_apply = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(20);
    agb_assert_true(empty($denied_apply['ok']) && $denied_apply['code'] === 'forbidden', 'apply_staged_meta without logged-in editor must fail closed.');
    $GLOBALS['__agb_current_user_id'] = 9;
    $applied = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(20);
    agb_assert_true(! empty($applied['ok']), 'Authorized editor apply_staged_meta must succeed.');
    agb_assert_same('Approved Title', get_post_meta(20, '_yoast_wpseo_title', true), 'Applied SEO title must be written to source post.');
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
    $GLOBALS['__agb_seo_plugin'] = 'yoast';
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
    agb_assert_same('Espresso Ratios Guide', get_post_meta(500, '_yoast_wpseo_title', true), 'Title must be applied.');
    agb_assert_same('Dial in your 1:2 espresso extraction ratio.', get_post_meta(500, '_yoast_wpseo_metadesc', true), 'Description must be applied.');
    agb_assert_same(3, count($GLOBALS['__agb_safe_posts']), 'Applying merged title + description meta must fire webhooks for both patch IDs.');
    $wh2 = json_decode((string) $GLOBALS['__agb_safe_posts'][1]['args']['body'], true);
    $wh3 = json_decode((string) $GLOBALS['__agb_safe_posts'][2]['args']['body'], true);
    agb_assert_same('951', $wh2['patch_id'] ?? null, 'First meta webhook must carry patch_id 951.');
    agb_assert_same('952', $wh3['patch_id'] ?? null, 'Second meta webhook must carry patch_id 952.');
});

agb_test('v2.1: Proposals Inbox lists pending drafts & staged meta with edit_post filtering, conflict badge, dismiss actions, and Posts list column badges', static function (): void {
    $GLOBALS['__agb_user_caps'][21] = ['edit_posts' => [-1], 'edit_post' => [600, 602]];
    $GLOBALS['__agb_user_caps'][22] = ['edit_posts' => [-1], 'edit_post' => [-1]];
    $GLOBALS['__agb_current_user_id'] = 22;

    $GLOBALS['__agb_posts'][600] = new WP_Post([
        'ID' => 600,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Espresso Guide',
        'post_content' => '<p>Check our coffee grinder guide before dialing in shots.</p>',
    ]);
    $GLOBALS['__agb_posts'][601] = new WP_Post([
        'ID' => 601,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Restricted Post',
        'post_content' => '<p>Read our milk steaming guide for velvety microfoam.</p>',
    ]);
    $GLOBALS['__agb_posts'][602] = new WP_Post([
        'ID' => 602,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Sequential Post',
        'post_content' => "<!-- wp:paragraph -->\n<p>First paragraph covers burr grinders.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Second paragraph covers water chemistry.</p>\n<!-- /wp:paragraph -->",
    ]);
    $GLOBALS['__agb_posts'][603] = new WP_Post([
        'ID' => 603,
        'post_type' => 'post',
        'post_status' => 'draft',
        'post_title' => 'Unrelated User Draft',
        'post_content' => '<p>Normal editorial draft.</p>',
    ]);

    $draft_a = AnchorGenius_Bridge_Block_Patcher::create_link_draft(600, 'coffee grinder guide before dialing in shots.', 'coffee grinder guide', '/grinders', null, 'p600');
    $draft_b = AnchorGenius_Bridge_Block_Patcher::create_link_draft(601, 'milk steaming guide for velvety microfoam.', 'milk steaming guide', '/steaming', null, 'p601');
    $draft_seq_1 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(602, 'First paragraph covers burr grinders.', 'burr grinders', '/burrs', null, 'p602a');
    $draft_seq_2 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(602, 'Second paragraph covers water chemistry.', 'water chemistry', '/water', null, 'p602b');
    agb_assert_true(! empty($draft_a['ok']) && ! empty($draft_b['ok']) && ! empty($draft_seq_1['ok']) && ! empty($draft_seq_2['ok']), 'All setup drafts must succeed.');

    $draft_a_id = (int) $draft_a['draft_post_id'];
    $draft_b_id = (int) $draft_b['draft_post_id'];
    $draft_seq_1_id = (int) $draft_seq_1['draft_post_id'];
    $draft_seq_2_id = (int) $draft_seq_2['draft_post_id'];

    $GLOBALS['__agb_seo_plugin'] = 'yoast';
    AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(600, 'Espresso Guide 2026', 'Dial in espresso with our tested ratios.', null, 'm600');
    AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(601, 'Restricted Title', null, null, 'm601');

    // Grant user 21 edit_post on draft A and sequential drafts (NOT post 601 or draft B).
    $GLOBALS['__agb_user_caps'][21]['edit_post'] = [600, 602, 603, $draft_a_id, $draft_seq_1_id, $draft_seq_2_id];
    $GLOBALS['__agb_current_user_id'] = 21;

    $pending_drafts = AnchorGenius_Bridge_Proposals_Admin::get_pending_link_drafts();
    agb_assert_same(3, count($pending_drafts), 'User 21 must see only drafts where user has edit_post on both draft and source (excluding post 601).');
    $draft_a_row = null;
    foreach ($pending_drafts as $row) {
        if ($row['draft_id'] === $draft_a_id) {
            $draft_a_row = $row;
        }
    }
    agb_assert_true(is_array($draft_a_row), 'Draft A must appear in Proposals Inbox.');
    agb_assert_same(false, $draft_a_row['has_conflict'], 'Untouched source post must have has_conflict=false.');
    agb_assert_same('insert', $draft_a_row['operation'], 'Operation must be reported as insert.');
    agb_assert_true(str_contains((string) $draft_a_row['after_excerpt'], '<a href="/grinders">'), 'After excerpt must include proposed link.');

    $pending_meta = AnchorGenius_Bridge_Proposals_Admin::get_pending_staged_meta();
    agb_assert_same(1, count($pending_meta), 'User 21 must see only staged meta for post 600.');
    agb_assert_same(600, $pending_meta[0]['post_id'], 'Staged meta row must match post 600.');
    agb_assert_same('Espresso Guide 2026', $pending_meta[0]['meta_title'], 'Proposed title must be listed.');

    // Applying sequential draft 1 on post 602 must NOT flag sequential draft 2 as a conflict!
    $applied_seq1 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source($draft_seq_1_id);
    agb_assert_true(! empty($applied_seq1['ok']), 'Sequential draft 1 apply must succeed.');
    agb_assert_same(
        false,
        AnchorGenius_Bridge_Proposals_Admin::has_draft_conflict($GLOBALS['__agb_posts'][$draft_seq_2_id], $GLOBALS['__agb_posts'][602]),
        'Sequential draft 2 must remain conflict-free after another bridge draft applied cleanly.'
    );

    // Human edit on post 600 triggers upfront conflict badge!
    $GLOBALS['__agb_posts'][600]->post_content = '<p>Human edited this paragraph after the draft was created.</p>';
    agb_assert_same(
        true,
        AnchorGenius_Bridge_Proposals_Admin::has_draft_conflict($GLOBALS['__agb_posts'][$draft_a_id], $GLOBALS['__agb_posts'][600]),
        'Human edit to original post must flip upfront conflict badge to true.'
    );

    // Posts List Column header and badges.
    $cols = AnchorGenius_Bridge_Proposals_Admin::add_proposals_column(['title' => 'Title']);
    agb_assert_same('SEO Proposals', $cols[AnchorGenius_Bridge_Proposals_Admin::COLUMN_KEY] ?? null, 'Column header must be SEO Proposals.');

    // Render full Proposals Inbox HTML and verify conflict badge, redirect_to=inbox, and dismiss actions.
    ob_start();
    AnchorGenius_Bridge_Proposals_Admin::render_inbox_page();
    $inbox_html = (string) ob_get_clean();
    agb_assert_true(str_contains($inbox_html, 'Conflict: Original Edited'), 'Inbox HTML must show upfront conflict badge when source was edited.');
    agb_assert_true(str_contains($inbox_html, 'name="redirect_to" value="inbox"'), 'Inbox Apply forms must pass redirect_to=inbox.');
    agb_assert_true(str_contains($inbox_html, 'value="anchorgenius_dismiss_draft"'), 'Inbox must render Dismiss Draft form.');
    agb_assert_true(str_contains($inbox_html, 'value="anchorgenius_dismiss_meta"'), 'Inbox must render Dismiss Staged Meta form.');

    AnchorGenius_Bridge_Proposals_Admin::reset_column_cache();
    ob_start();
    AnchorGenius_Bridge_Proposals_Admin::render_proposals_column(AnchorGenius_Bridge_Proposals_Admin::COLUMN_KEY, 600);
    $col_html_600 = (string) ob_get_clean();
    agb_assert_true(str_contains($col_html_600, '1 Link Draft'), 'Post 600 column must show 1 Link Draft badge.');
    agb_assert_true(str_contains($col_html_600, 'Staged SEO Meta'), 'Post 600 column must show Staged SEO Meta badge.');
    agb_assert_true(str_contains($col_html_600, 'page=anchorgenius-proposals'), 'Column badges must link to Proposals Inbox.');

    ob_start();
    AnchorGenius_Bridge_Proposals_Admin::render_proposals_column(AnchorGenius_Bridge_Proposals_Admin::COLUMN_KEY, $draft_a_id);
    $col_html_draft = (string) ob_get_clean();
    agb_assert_true(str_contains($col_html_draft, 'Linked SEO Draft'), 'Draft copy row must show Linked SEO Draft badge.');

    // Dismiss capability checks and non-bridge guard.
    $deny_draft = AnchorGenius_Bridge_Proposals_Admin::dismiss_link_draft($draft_b_id);
    agb_assert_true(empty($deny_draft['ok']) && $deny_draft['code'] === 'forbidden', 'User lacking edit_post on draft/source cannot dismiss draft B.');
    agb_assert_true(get_post($draft_b_id) instanceof WP_Post, 'Unauthorized dismiss must NOT delete draft B.');

    $non_bridge = AnchorGenius_Bridge_Proposals_Admin::dismiss_link_draft(603);
    agb_assert_true(empty($non_bridge['ok']) && $non_bridge['code'] === 'not_a_bridge_draft', 'Dismiss must refuse normal non-bridge drafts.');
    agb_assert_true(get_post(603) instanceof WP_Post, 'Normal user draft must NEVER be deleted.');

    $deny_meta = AnchorGenius_Bridge_Proposals_Admin::dismiss_staged_meta(601);
    agb_assert_true(empty($deny_meta['ok']) && $deny_meta['code'] === 'forbidden', 'User lacking edit_post on post 601 cannot dismiss its staged meta.');

    // Authorized dismiss of draft A and staged meta on post 600 succeeds cleanly.
    $ok_dismiss_draft = AnchorGenius_Bridge_Proposals_Admin::dismiss_link_draft($draft_a_id);
    agb_assert_true(! empty($ok_dismiss_draft['ok']), 'Authorized editor must be able to dismiss linked draft A.');
    agb_assert_same(null, get_post($draft_a_id), 'Dismissed linked draft A must be deleted.');

    $ok_dismiss_meta = AnchorGenius_Bridge_Proposals_Admin::dismiss_staged_meta(600);
    agb_assert_true(! empty($ok_dismiss_meta['ok']), 'Authorized editor must be able to dismiss staged meta on post 600.');
    agb_assert_same('', get_post_meta(600, AnchorGenius_Bridge_Seo_Meta::META_STAGED_SEO, true), 'Dismissed staged meta must be cleared.');
});

agb_test('v2.1: One-click Connect enforces single-use user-bound state, zero secrets in URL, saves on 200, and rolls back credentials on failure', static function (): void {
    $GLOBALS['__agb_user_caps'][30] = ['manage_options' => [-1], 'edit_posts' => [-1], 'edit_post' => [-1]];
    $GLOBALS['__agb_user_caps'][31] = ['manage_options' => [-1], 'edit_posts' => [-1], 'edit_post' => [-1]];
    $GLOBALS['__agb_current_user_id'] = 30;

    $connect_url = AnchorGenius_Bridge_Connect::create_connect_url(30);
    agb_assert_true(str_starts_with($connect_url, 'https://anchorgenius.com/integrations/wordpress/connect?'), 'Connect URL must target AnchorGenius HTTPS connect route.');

    $parsed_query = [];
    parse_str((string) parse_url($connect_url, PHP_URL_QUERY), $parsed_query);
    $state = (string) ($parsed_query['state'] ?? '');
    agb_assert_same(64, strlen($state), 'State must be 32-byte hex (64 chars).');
    agb_assert_same(ANCHORGENIUS_BRIDGE_VERSION, $parsed_query['plugin_version'] ?? null, 'Connect URL must pass current plugin_version.');
    agb_assert_same('https://example.com/wp-admin/admin.php?page=anchorgenius-bridge-settings', $parsed_query['return_url'] ?? null, 'return_url must point to AnchorGenius Settings page.');
    agb_assert_true(! isset($parsed_query['bearer_token']) && ! isset($parsed_query['webhook_secret']), 'Connect redirect URL must NEVER include secrets.');

    // Wrong state fails with zero HTTP calls.
    $wrong_state = AnchorGenius_Bridge_Connect::complete_handshake('code_abc', str_repeat('a', 64), 30);
    agb_assert_true(empty($wrong_state['ok']) && $wrong_state['code'] === 'invalid_state', 'Unknown state must be rejected.');
    agb_assert_same(0, count($GLOBALS['__agb_safe_posts']), 'Invalid state must make zero outbound HTTP calls.');

    // Wrong user trying to consume user 30 state fails closed AND burns the single-use transient!
    $GLOBALS['__agb_current_user_id'] = 31;
    $wrong_user = AnchorGenius_Bridge_Connect::complete_handshake('code_abc', $state, 31);
    agb_assert_true(empty($wrong_user['ok']) && $wrong_user['code'] === 'state_user_mismatch', 'Different admin user must be rejected.');
    agb_assert_same(0, count($GLOBALS['__agb_safe_posts']), 'User mismatch must make zero outbound HTTP calls.');

    // Replaying the same state as original user 30 now fails because the transient was deleted immediately!
    $GLOBALS['__agb_current_user_id'] = 30;
    $replayed = AnchorGenius_Bridge_Connect::complete_handshake('code_abc', $state, 30);
    agb_assert_true(empty($replayed['ok']) && $replayed['code'] === 'invalid_state', 'State transient must be strictly single-use.');

    // Failed backchannel handshake (HTTP 500) MUST roll back freshly generated token & webhook secret!
    $url2 = AnchorGenius_Bridge_Connect::create_connect_url(30);
    parse_str((string) parse_url($url2, PHP_URL_QUERY), $q2);
    $state2 = (string) $q2['state'];
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 500],
        'body' => '{"ok":false,"message":"Server error"}',
    ];

    $failed_500 = AnchorGenius_Bridge_Connect::complete_handshake('code_fail', $state2, 30);
    agb_assert_true(empty($failed_500['ok']) && $failed_500['code'] === 'handshake_rejected', 'HTTP 500 handshake must fail.');
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'Handshake must POST once via wp_safe_remote_post.');
    $sent_payload = json_decode((string) $GLOBALS['__agb_safe_posts'][0]['args']['body'], true);
    agb_assert_true(is_array($sent_payload) && str_starts_with((string) ($sent_payload['bearer_token'] ?? ''), 'agb_'), 'Handshake payload must include freshly generated bearer_token.');
    agb_assert_same(false, AnchorGenius_Bridge_Auth::has_token(), 'Failed handshake must revoke freshly generated bearer token.');
    agb_assert_same(false, AnchorGenius_Bridge_Auth::verify_token((string) $sent_payload['bearer_token']), 'Rolled-back bearer token must not authenticate.');
    agb_assert_same('', (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, ''), 'Failed handshake must clear freshly generated webhook secret.');

    // Invalid handshake response (insecure http:// webhook_url) must also roll back cleanly!
    $url3 = AnchorGenius_Bridge_Connect::create_connect_url(30);
    parse_str((string) parse_url($url3, PHP_URL_QUERY), $q3);
    $state3 = (string) $q3['state'];
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 200],
        'body' => json_encode([
            'ok' => true,
            'integration_id' => 77,
            'webhook_url' => 'http://insecure.example.com/webhooks/wordpress/77',
        ]),
    ];
    $bad_scheme = AnchorGenius_Bridge_Connect::complete_handshake('code_http', $state3, 30);
    agb_assert_true(empty($bad_scheme['ok']) && $bad_scheme['code'] === 'invalid_handshake_response', 'Non-HTTPS webhook_url must be rejected and rolled back.');
    agb_assert_same(false, AnchorGenius_Bridge_Auth::has_token(), 'Rejected non-HTTPS handshake must leave no active token.');

    // Valid HTTP 200 handshake saves all connection options and enables editor insights!
    $url4 = AnchorGenius_Bridge_Connect::create_connect_url(30);
    parse_str((string) parse_url($url4, PHP_URL_QUERY), $q4);
    $state4 = (string) $q4['state'];
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 200],
        'body' => json_encode([
            'ok' => true,
            'integration_id' => 77,
            'webhook_url' => 'https://anchorgenius.com/api/v1/webhooks/wordpress/77',
            'insights_url' => 'https://anchorgenius.com/api/v1/integrations/wordpress/77/page-insights',
            'dashboard_url' => 'https://anchorgenius.com/sites/77',
            'connected_domain' => 'example.com',
        ]),
    ];

    $ok = AnchorGenius_Bridge_Connect::complete_handshake('code_valid', $state4, 30);
    agb_assert_true(! empty($ok['ok']), 'Valid handshake must succeed.');
    agb_assert_same('77', get_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID), 'integration_id must be persisted.');
    agb_assert_same('https://anchorgenius.com/api/v1/webhooks/wordpress/77', get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL), 'webhook_url must be persisted.');
    agb_assert_same('https://anchorgenius.com/api/v1/integrations/wordpress/77/page-insights', get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_URL), 'insights_url must be persisted.');
    agb_assert_same('https://anchorgenius.com/sites/77', get_option(AnchorGenius_Bridge_Connect::OPTION_DASHBOARD_URL), 'dashboard_url must be persisted.');
    agb_assert_same('example.com', get_option(AnchorGenius_Bridge_Connect::OPTION_CONNECTED_DOMAIN), 'connected_domain must be persisted.');
    agb_assert_same('1', get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED), 'insights_enabled must default to 1 after Connect handshake.');
    agb_assert_same(true, AnchorGenius_Bridge_Connect::is_connected(), 'is_connected() must be true.');

    $ok_payload = json_decode((string) $GLOBALS['__agb_safe_posts'][2]['args']['body'], true);
    agb_assert_same(true, AnchorGenius_Bridge_Auth::verify_token((string) $ok_payload['bearer_token']), 'Persisted bearer token must verify against token sent to AnchorGenius.');
    agb_assert_same($ok_payload['webhook_secret'], get_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET), 'Persisted webhook secret must match secret sent to AnchorGenius.');

    // Disconnect revokes token and clears connection options (including deleting insights_enabled so fresh connect defaults back to 1).
    AnchorGenius_Bridge_Connect::disconnect();
    agb_assert_same(false, AnchorGenius_Bridge_Connect::is_connected(), 'is_connected() must be false after disconnect.');
    agb_assert_same(false, AnchorGenius_Bridge_Auth::has_token(), 'Bearer token must be revoked on disconnect.');
    agb_assert_same(null, get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, null), 'Editor insights option must be deleted on disconnect.');
    agb_assert_same(false, AnchorGenius_Bridge_Insights::is_enabled(), 'Editor insights must be disabled after disconnect.');
});

agb_test('v2.1: Editor Insights enforces unconfigured zero-call guard, v2 HMAC signing, 15m caching, refresh bypass, and strict admin/insights edit_post auth', static function (): void {
    $post_pub = new WP_Post([
        'ID' => 700,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Grinder Maintenance',
        'post_content' => '<p>Clean burrs regularly.</p>',
    ]);
    $post_draft = new WP_Post([
        'ID' => 701,
        'post_type' => 'post',
        'post_status' => 'draft',
        'post_title' => 'Unpublished Draft',
        'post_content' => '<p>Draft text.</p>',
    ]);
    $GLOBALS['__agb_posts'][700] = $post_pub;
    $GLOBALS['__agb_posts'][701] = $post_draft;

    // 1. Unconfigured -> zero outbound calls!
    agb_assert_same(false, AnchorGenius_Bridge_Insights::is_enabled(), 'Insights must be disabled by default.');
    $unconfigured = AnchorGenius_Bridge_Insights::fetch_for_post($post_pub);
    agb_assert_same(false, $unconfigured['ok'], 'Unconfigured insights fetch must return ok=false.');
    agb_assert_same('not_configured', $unconfigured['code'], 'Expected not_configured code.');
    agb_assert_same(0, count($GLOBALS['__agb_safe_posts']), 'Unconfigured insights must make ZERO HTTP requests.');

    // 2. Enable and configure credentials.
    $secret = '0123456789abcdef0123456789abcdef';
    update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '88');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, $secret);
    update_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, '1');
    agb_assert_same(true, AnchorGenius_Bridge_Insights::is_enabled(), 'Insights must be enabled once configured.');
    agb_assert_same(
        'https://anchorgenius.com/api/v1/integrations/wordpress/88/page-insights',
        AnchorGenius_Bridge_Insights::resolve_insights_url(),
        'Insights URL must derive from api_origin and integration_id when not explicitly saved.'
    );

    // 3. Draft post is ineligible -> zero outbound calls!
    $draft_res = AnchorGenius_Bridge_Insights::fetch_for_post($post_draft);
    agb_assert_same('post_not_eligible', $draft_res['code'], 'Ineligible draft post must not trigger insights fetch.');
    agb_assert_same(0, count($GLOBALS['__agb_safe_posts']), 'Ineligible post must make ZERO HTTP requests.');

    // 4. First fetch for published post 700 sends v2 HMAC-signed POST and caches for 15 minutes.
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 200],
        'body' => json_encode([
            'matched' => true,
            'dashboard_url' => 'https://anchorgenius.com/sites/88/pages/700',
            'gsc' => [
                'clicks' => 142,
                'impressions' => 3200,
                'ctr' => 0.0443,
                'position' => 6.2,
                'period_days' => 28,
                'top_queries' => [
                    ['query' => 'clean burr grinder', 'clicks' => 45, 'impressions' => 900, 'ctr' => 0.05, 'position' => 4.1],
                ],
            ],
            'competing_pages' => [
                ['url' => 'https://example.com/grinder-care', 'title' => 'Grinder Care', 'query' => 'clean burr grinder', 'clicks' => 12, 'impressions' => 400, 'position' => 8.5],
            ],
            'internal_links' => [
                'incoming_count' => 5,
                'outgoing_count' => 3,
                'suggestions' => [
                    ['direction' => 'outgoing', 'anchor_text' => 'espresso extraction', 'target_url' => 'https://example.com/espresso', 'reason' => 'High topical relevance'],
                ],
            ],
        ]),
    ];

    $first = AnchorGenius_Bridge_Insights::fetch_for_post($post_pub, false);
    agb_assert_true(! empty($first['ok']), 'First insights fetch must succeed.');
    agb_assert_same(false, $first['cached'], 'First fetch must report cached=false.');
    agb_assert_same(142, $first['gsc']['clicks'], 'GSC clicks must be parsed.');
    agb_assert_same(5, $first['internal_links']['incoming_count'], 'Incoming link count must be parsed.');
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'First fetch must make exactly 1 signed POST.');

    $req = $GLOBALS['__agb_safe_posts'][0];
    $h = $req['args']['headers'];
    $body = (string) $req['args']['body'];
    agb_assert_same('{"url":"https://example.com/?p=700"}', $body, 'Insights body must send post permalink JSON.');
    agb_assert_same('2', $h['X-Webhook-Version'] ?? '', 'Insights request must send X-Webhook-Version: 2.');
    agb_assert_same(
        AnchorGenius_Bridge_Webhook::sign_payload_v2('88', $body, $secret, (string) $h['X-Webhook-Timestamp'], (string) $h['X-Webhook-Delivery']),
        (string) ($h['X-Webhook-Signature'] ?? ''),
        'Insights signature must match v2 HMAC-SHA256 canonical signing.'
    );

    // 5. Second fetch without refresh serves from transient with ZERO extra HTTP calls!
    $second = AnchorGenius_Bridge_Insights::fetch_for_post($post_pub, false);
    agb_assert_true(! empty($second['ok']) && $second['cached'] === true, 'Second fetch must return cached transient.');
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'Cached insights hit must make ZERO additional HTTP requests.');

    // 6. Force refresh bypasses cache and updates transient!
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 200],
        'body' => json_encode([
            'matched' => true,
            'gsc' => ['clicks' => 155, 'impressions' => 3400, 'ctr' => 0.045, 'position' => 5.9],
            'internal_links' => ['incoming_count' => 6, 'outgoing_count' => 3],
        ]),
    ];
    $refreshed = AnchorGenius_Bridge_Insights::fetch_for_post($post_pub, true);
    agb_assert_true(! empty($refreshed['ok']) && $refreshed['cached'] === false, 'Force refresh must bypass cache.');
    agb_assert_same(155, $refreshed['gsc']['clicks'], 'Refreshed clicks count must update.');
    agb_assert_same(2, count($GLOBALS['__agb_safe_posts']), 'Force refresh must issue a new HTTP call.');

    // 7. Offline WP_Error fails gracefully without throwing!
    $GLOBALS['__agb_safe_post_responses'][] = new WP_Error('http_request_failed', 'Connection timed out');
    $offline = AnchorGenius_Bridge_Insights::fetch_for_post($post_pub, true);
    agb_assert_same(false, $offline['ok'], 'Offline error must return ok=false gracefully.');
    agb_assert_same('request_failed', $offline['code'], 'Offline error code must be request_failed.');

    // 8. REST /admin/insights permission_callback strictly requires logged-in user + edit_post (NEVER bearer tokens!).
    $token = AnchorGenius_Bridge_Auth::generate_token(40);
    $GLOBALS['__agb_current_user_id'] = 0;
    $bearer_req = new WP_REST_Request('/anchorgenius/v1/admin/insights', ['Authorization' => 'Bearer '.$token['token']], ['post_id' => 700]);
    agb_assert_same(false, AnchorGenius_Bridge_Rest_Controller::authorize_admin_insights_request($bearer_req), 'Bearer token without logged-in WP session must be denied on /admin/insights.');

    $GLOBALS['__agb_current_user_id'] = 40;
    $GLOBALS['__agb_user_caps'][40] = ['edit_posts' => [-1], 'edit_post' => [999]];
    agb_assert_same(false, AnchorGenius_Bridge_Rest_Controller::authorize_admin_insights_request(new WP_REST_Request('/anchorgenius/v1/admin/insights', [], ['post_id' => 700])), 'Logged-in user lacking edit_post on 700 must be denied.');

    $GLOBALS['__agb_user_caps'][40]['edit_post'] = [700];
    $admin_req = new WP_REST_Request('/anchorgenius/v1/admin/insights', [], ['post_id' => 700]);
    agb_assert_same(true, AnchorGenius_Bridge_Rest_Controller::authorize_admin_insights_request($admin_req), 'Logged-in user holding edit_post on 700 must be authorized.');

    $rest_res = AnchorGenius_Bridge_Rest_Controller::handle_admin_insights($admin_req);
    agb_assert_same(200, $rest_res->status, '/admin/insights must return HTTP 200.');
    agb_assert_same(155, $rest_res->data['gsc']['clicks'] ?? null, '/admin/insights must return cached insights data.');

    // 9. Classic Editor meta box renders cached insights without nested <form> tags.
    ob_start();
    AnchorGenius_Bridge_Insights::render_classic_meta_box($post_pub);
    $classic_html = (string) ob_get_clean();
    agb_assert_true(! str_contains(strtolower($classic_html), '<form'), 'Classic insights meta box must never contain nested <form> tags.');
    agb_assert_true(str_contains($classic_html, 'Clicks: 155'), 'Classic insights meta box must display cached GSC clicks.');
    agb_assert_true(str_contains($classic_html, 'anchorgenius_refresh_insights'), 'Classic insights meta box must include signed refresh link.');
});

agb_test('v2.1.1 H1: wpautop-stripped Classic Editor paragraphs without <p> tags extract and patch end-to-end', static function (): void {
    $classic_wpautop = "<h2>Pour Over Basics</h2>\n\n"
        ."Start with freshly ground beans and read our <strong>coffee grinder guide</strong> before brewing.\n\n"
        ."[cta_box label=\"coffee grinder guide\"]\n\n"
        ."<!-- internal note about coffee grinder guide -->\n\n"
        .'Next, review our <a href="/old-filters" class="promo">paper filters guide</a> and <em>water ratios</em> carefully.';

    $post = new WP_Post([
        'ID' => 810,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Classic Editor Post',
        'post_content' => $classic_wpautop,
    ]);
    $GLOBALS['__agb_posts'][810] = $post;

    $doc = AnchorGenius_Bridge_Block_Patcher::extract_document($post);
    agb_assert_same('classic_html', $doc['content_format'], 'Classic post without blocks must report classic_html.');
    agb_assert_same(2, count($doc['blocks']), 'Must extract exactly 2 eligible top-level paragraphs (excluding heading, shortcode, and HTML comment).');
    agb_assert_same('classic/p', $doc['blocks'][0]['block_type'], 'Top-level paragraph 1 must report classic/p.');
    agb_assert_same('classic/p', $doc['blocks'][1]['block_type'], 'Top-level paragraph 2 must report classic/p.');
    agb_assert_same(1, count($doc['links']), 'Must extract existing link from top-level paragraph 2.');
    agb_assert_same('/old-filters', $doc['links'][0]['href'], 'Extracted link href must match.');

    // Insert link inside inline <strong> in top-level paragraph 1.
    $inserted = AnchorGenius_Bridge_Block_Patcher::patch_content(
        $classic_wpautop,
        'read our coffee grinder guide before brewing.',
        'coffee grinder guide',
        '/guides/grinders'
    );
    agb_assert_true(! empty($inserted['ok']), 'Insert into wpautop-stripped Classic paragraph must succeed.');
    agb_assert_true(
        str_contains((string) $inserted['content'], '<strong><a href="/guides/grinders">coffee grinder guide</a></strong>'),
        'Insert must preserve <strong> formatting and exact byte offset.'
    );
    agb_assert_true(
        str_contains((string) $inserted['content'], '[cta_box label="coffee grinder guide"]'),
        'Shortcode paragraph must remain completely untouched.'
    );

    // Update existing link in top-level paragraph 2.
    $updated = AnchorGenius_Bridge_Block_Patcher::patch_link_update((string) $inserted['content'], [
        'before_excerpt' => 'review our paper filters guide and water ratios carefully.',
        'existing_href' => '/old-filters',
        'target_url' => '/guides/paper-filters',
        'new_anchor_text' => 'bleached paper filters',
        'rel' => 'nofollow',
    ]);
    agb_assert_true(! empty($updated['ok']), 'Link update in wpautop-stripped Classic paragraph must succeed.');
    agb_assert_true(
        str_contains((string) $updated['content'], '<a href="/guides/paper-filters" class="promo" rel="nofollow">bleached paper filters</a>'),
        'Link update must rewrite href/anchor/rel and preserve class.'
    );

    // Remove existing link in top-level paragraph 2.
    $removed = AnchorGenius_Bridge_Block_Patcher::patch_link_remove((string) $updated['content'], [
        'before_excerpt' => 'review our bleached paper filters and water ratios carefully.',
        'existing_href' => '/guides/paper-filters',
    ]);
    agb_assert_true(! empty($removed['ok']), 'Link remove in wpautop-stripped Classic paragraph must succeed.');
    agb_assert_true(
        str_contains((string) $removed['content'], 'Next, review our bleached paper filters and <em>water ratios</em> carefully.'),
        'Link remove must unwrap anchor while keeping surrounding inline <em> markup.'
    );

    // Heading and standalone shortcode remain protected.
    $refused_heading = AnchorGenius_Bridge_Block_Patcher::patch_content($classic_wpautop, 'Pour Over Basics', 'Pour Over', '/pour-over');
    agb_assert_same('unsupported_block', $refused_heading['code'], 'Classic heading must remain refused.');
    $refused_sc = AnchorGenius_Bridge_Block_Patcher::patch_content($classic_wpautop, 'cta_box label="coffee grinder guide"', 'cta_box', '/x');
    agb_assert_same('unsupported_block', $refused_sc['code'], 'Standalone shortcode must remain refused.');
});

agb_test('v2.1.1 H3: Elementor and Beaver Builder posts refuse content inspection/patching with HTTP 422 while allowing SEO meta staging', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 14;
    $GLOBALS['__agb_user_caps'][14] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    $token = AnchorGenius_Bridge_Auth::generate_token(14);
    $GLOBALS['__agb_seo_plugin'] = 'yoast';
    $headers = ['Authorization' => 'Bearer '.$token['token']];

    $GLOBALS['__agb_posts'][820] = new WP_Post([
        'ID' => 820,
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => 'Elementor Landing Page',
        'post_content' => '<p>Check our coffee grinder guide before buying.</p>',
    ]);
    update_post_meta(820, '_elementor_edit_mode', 'builder');

    $GLOBALS['__agb_posts'][821] = new WP_Post([
        'ID' => 821,
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => 'Beaver Builder Landing Page',
        'post_content' => '<p>Check our espresso machine guide before buying.</p>',
    ]);
    update_post_meta(821, '_fl_builder_enabled', '1');

    agb_assert_same('elementor', AnchorGenius_Bridge_Auth::detect_unsupported_builder(820), 'Elementor builder must be detected.');
    agb_assert_same('beaver_builder', AnchorGenius_Bridge_Auth::detect_unsupported_builder(821), 'Beaver Builder must be detected.');

    // REST /document returns HTTP 422 unsupported_builder for both builders.
    $doc_el = AnchorGenius_Bridge_Rest_Controller::handle_document(new WP_REST_Request('/anchorgenius/v1/document', $headers, ['post_id' => 820]));
    agb_assert_true(is_wp_error($doc_el) && $doc_el->get_error_code() === 'unsupported_builder', 'Elementor /document must refuse.');
    agb_assert_same(422, $doc_el->get_error_data()['status'] ?? null, 'unsupported_builder must map to HTTP 422.');
    agb_assert_true(str_contains($doc_el->get_error_message(), 'Elementor'), 'Error message must name Elementor.');

    $doc_bb = AnchorGenius_Bridge_Rest_Controller::handle_document(new WP_REST_Request('/anchorgenius/v1/document', $headers, ['post_id' => 821]));
    agb_assert_true(is_wp_error($doc_bb) && $doc_bb->get_error_code() === 'unsupported_builder', 'Beaver Builder /document must refuse.');
    agb_assert_true(str_contains($doc_bb->get_error_message(), 'Beaver Builder'), 'Error message must name Beaver Builder.');

    // Abilities execute_inspect_post refuses builder posts too.
    $ab_el = AnchorGenius_Bridge_Abilities::execute_inspect_post(['post_id' => 820]);
    agb_assert_true(is_wp_error($ab_el) && $ab_el->get_error_code() === 'unsupported_builder', 'Ability inspect-post must refuse Elementor posts.');

    // create_or_reuse_link_draft refuses builder posts.
    $draft_el = AnchorGenius_Bridge_Block_Patcher::create_link_draft(820, 'coffee grinder guide before buying.', 'coffee grinder guide', '/grinders');
    agb_assert_same('unsupported_builder', $draft_el['code'] ?? null, 'Link draft on Elementor post must refuse with unsupported_builder.');
    $draft_bb = AnchorGenius_Bridge_Block_Patcher::create_link_draft(821, 'espresso machine guide before buying.', 'espresso machine guide', '/espresso');
    agb_assert_same('unsupported_builder', $draft_bb['code'] ?? null, 'Link draft on Beaver Builder post must refuse with unsupported_builder.');

    // SEO metadata staging MUST STILL WORK on Elementor and Beaver Builder pages!
    $meta_el = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(820, 'Elementor SEO Title', 'Elementor SEO description.');
    agb_assert_true(! empty($meta_el['ok']), 'SEO meta staging must remain allowed on Elementor pages.');
    $meta_bb = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(821, 'Beaver SEO Title', 'Beaver SEO description.');
    agb_assert_true(! empty($meta_bb['ok']), 'SEO meta staging must remain allowed on Beaver Builder pages.');
});

agb_test('v2.1.1 H4: unsupported SEO plugin refuses staging/apply with HTTP 422 and updates /health capabilities', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 15;
    $GLOBALS['__agb_user_caps'][15] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    AnchorGenius_Bridge_Auth::generate_token(15);
    $GLOBALS['__agb_posts'][830] = new WP_Post([
        'ID' => 830,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Plain WP Post',
        'post_content' => '<p>Body copy.</p>',
    ]);

    // When no SEO plugin is active ('none'):
    $GLOBALS['__agb_seo_plugin'] = 'none';
    $health_none = AnchorGenius_Bridge_Rest_Controller::handle_health();
    agb_assert_same('none', $health_none->data['seo_plugin'], '/health must report none.');
    agb_assert_same(false, $health_none->data['capabilities']['meta_stage'], '/health meta_stage must be false when no SEO plugin is active.');
    agb_assert_same('unsupported', $health_none->data['capabilities']['meta_apply'], '/health meta_apply must be unsupported when no SEO plugin is active.');

    $rest_stage = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', [], [
        'post_id' => 830,
        'meta_title' => 'Blocked Title',
    ]));
    agb_assert_true(is_wp_error($rest_stage) && $rest_stage->get_error_code() === 'seo_plugin_unsupported', 'Staging meta without SEO plugin must refuse.');
    agb_assert_same(422, $rest_stage->get_error_data()['status'] ?? null, 'seo_plugin_unsupported must map to HTTP 422.');

    // Stage with Yoast, then deactivate Yoast -> apply_staged_meta must refuse with seo_plugin_unsupported.
    $GLOBALS['__agb_seo_plugin'] = 'yoast';
    $health_yoast = AnchorGenius_Bridge_Rest_Controller::handle_health();
    agb_assert_same(true, $health_yoast->data['capabilities']['meta_stage'], '/health meta_stage must be true when Yoast is active.');
    agb_assert_same('admin_action', $health_yoast->data['capabilities']['meta_apply'], '/health meta_apply must be admin_action when Yoast is active.');
    $staged = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(830, 'Yoast Title', 'Yoast Desc', null, 'p830');
    agb_assert_true(! empty($staged['ok']), 'Staging meta with Yoast must succeed.');

    $GLOBALS['__agb_seo_plugin'] = 'none';
    $apply_refused = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(830);
    agb_assert_same('seo_plugin_unsupported', $apply_refused['code'] ?? null, 'Applying staged meta when SEO plugin was deactivated must refuse.');
});

agb_test('v2.1.1 H5 & L9: Apply checks post lock, preserves Multisite iframe/SVG under KSES, and hashes post-save content', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 16;
    $GLOBALS['__agb_user_caps'][16] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    AnchorGenius_Bridge_Auth::generate_token(16);

    $content = "<!-- wp:html -->\n<iframe src=\"https://player.example/1\"></iframe><svg viewBox=\"0 0 10 10\"><circle cx=\"5\" cy=\"5\" r=\"4\"/></svg>\n<!-- /wp:html -->\n\n"
        ."<!-- wp:paragraph -->\n<p>First paragraph mentions coffee grinders clearly.</p>\n<!-- /wp:paragraph -->\n\n"
        ."<!-- wp:paragraph -->\n<p>Second paragraph mentions gooseneck kettles clearly.</p>\n<!-- /wp:paragraph -->";

    $GLOBALS['__agb_posts'][840] = new WP_Post([
        'ID' => 840,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Multisite Rich Post',
        'post_content' => $content,
    ]);

    $d1 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(840, 'First paragraph mentions coffee grinders clearly.', 'coffee grinders', '/grinders', null, 'ms1');
    $d2 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(840, 'Second paragraph mentions gooseneck kettles clearly.', 'gooseneck kettles', '/kettles', null, 'ms2');
    agb_assert_true(! empty($d1['ok']) && ! empty($d2['ok']), 'Both drafts should be created.');

    // L9: Post lock by another editor refuses apply cleanly.
    $GLOBALS['__agb_post_locks'][840] = 99;
    $locked = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $d1['draft_post_id']);
    agb_assert_same('post_locked', $locked['code'] ?? null, 'Locked post must fail closed with post_locked.');
    unset($GLOBALS['__agb_post_locks'][840]);

    // H5: Multisite site admin (user ID > 0 without unfiltered_html) preserves untouched <iframe> and <svg> during verified apply,
    // AND post-save filter mutation is hashed from re-read saved post so sequential draft 2 still composes cleanly!
    $GLOBALS['__agb_simulate_multisite_kses'] = true;
    $GLOBALS['__agb_post_save_filter'] = static fn (string $c): string => str_contains($c, '<!-- wp-saved -->') ? $c : $c."\n<!-- wp-saved -->";

    $a1 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $d1['draft_post_id']);
    agb_assert_true(! empty($a1['ok']), 'Multisite verified apply 1 must succeed.');
    agb_assert_true((bool) $GLOBALS['__agb_kses_active'], 'KSES filters must be restored after apply.');
    agb_assert_true(str_contains($GLOBALS['__agb_posts'][840]->post_content, '<iframe src="https://player.example/1"></iframe>'), 'Untouched iframe must survive Multisite apply.');
    agb_assert_true(str_contains($GLOBALS['__agb_posts'][840]->post_content, '<svg viewBox="0 0 10 10">'), 'Untouched SVG must survive Multisite apply.');
    agb_assert_same(
        AnchorGenius_Bridge_Block_Patcher::compute_revision($GLOBALS['__agb_posts'][840]->post_content),
        get_post_meta(840, AnchorGenius_Bridge_Block_Patcher::META_LAST_APPLIED_REVISION, true),
        'META_LAST_APPLIED_REVISION must hash the actual re-read post_content after save.'
    );

    $a2 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $d2['draft_post_id']);
    agb_assert_true(! empty($a2['ok']), 'Sequential draft 2 must compose cleanly using post-save revision hash.');
});

agb_test('v2.1.1 H6: X-Bridge-Token takes precedence over Authorization Bearer and test_connection checks local + remote health', static function (): void {
    $GLOBALS['__agb_user_caps'][17] = ['edit_posts' => [-1], 'manage_options' => [-1]];
    $generated = AnchorGenius_Bridge_Auth::generate_token(17);
    $token = $generated['token'];

    // X-Bridge-Token succeeds even when an unrelated JWT Authorization header is present!
    $jwt_conflict_req = new WP_REST_Request('/anchorgenius/v1/health', [
        'Authorization' => 'Bearer eyJhbGciOiJIUzI1NiJ9.jwt.payload',
        'X-Bridge-Token' => $token,
    ]);
    agb_assert_same(true, AnchorGenius_Bridge_Auth::authorize_rest_request($jwt_conflict_req), 'X-Bridge-Token must authenticate ahead of Authorization header.');

    // test_connection fails when webhook/integration config is missing.
    $incomplete = AnchorGenius_Bridge_Connect::test_connection();
    agb_assert_same(false, $incomplete['ok'], 'Incomplete config must fail test_connection.');

    // Configure full connection and verify remote 200 -> healthy (no secret leakage).
    $secret = '0123456789abcdef0123456789abcdef';
    update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '55');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://anchorgenius.com/api/v1/webhooks/wordpress/55');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, $secret);
    $GLOBALS['__agb_seo_plugin'] = 'yoast';
    $GLOBALS['__agb_safe_post_responses'][] = ['response' => ['code' => 200], 'body' => '{"matched":false}'];

    $healthy = AnchorGenius_Bridge_Connect::test_connection();
    agb_assert_same(true, $healthy['ok'], 'Valid connection with remote 200 must pass test_connection.');
    agb_assert_true(! str_contains($healthy['message'], $token) && ! str_contains($healthy['message'], $secret), 'test_connection notice must never leak bearer token or webhook secret.');

    // Remote 401 -> actionable Reconnect failure.
    $GLOBALS['__agb_safe_post_responses'][] = ['response' => ['code' => 401], 'body' => '{"message":"Invalid signature"}'];
    $unauth = AnchorGenius_Bridge_Connect::test_connection();
    agb_assert_same(false, $unauth['ok'], 'Remote 401 must fail test_connection.');
    agb_assert_true(str_contains($unauth['message'], 'Reconnect'), 'Remote 401 message must advise Reconnect.');
});

agb_test('v2.1.1 M3/M5/M6: SEO meta emits active-only patch IDs, clears cache + fires hook, and detects human-edit conflicts with Current vs Proposed UI', static function (): void {
    $GLOBALS['__agb_current_user_id'] = 18;
    $GLOBALS['__agb_user_caps'][18] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    AnchorGenius_Bridge_Auth::generate_token(18);
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://anchorgenius.com/api/v1/webhooks/wordpress/19');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '0123456789abcdef0123456789abcdef');
    $GLOBALS['__agb_seo_plugin'] = 'yoast';

    $GLOBALS['__agb_posts'][850] = new WP_Post([
        'ID' => 850,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Grinder Maintenance',
        'post_content' => '<p>Keep burrs clean.</p>',
    ]);
    update_post_meta(850, '_yoast_wpseo_title', 'Original Yoast Title');
    update_post_meta(850, '_yoast_wpseo_metadesc', 'Original Yoast Desc');

    // M3: Stage Title A (961), supersede with Title B (962), then stage Desc (963).
    AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(850, 'Title A Superseded', null, null, '961');
    AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(850, 'Title B Winner', null, null, '962');
    AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(850, null, 'Fresh Description', null, '963');

    // M6: Human edits live title -> conflict must block apply and show Current vs Proposed + Conflict badge!
    update_post_meta(850, '_yoast_wpseo_title', 'Human Edited Live Title');
    $conflict = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(850);
    agb_assert_same('source_modified_conflict', $conflict['code'] ?? null, 'Human edit to live SEO title must trigger source_modified_conflict.');
    agb_assert_same('Human Edited Live Title', get_post_meta(850, '_yoast_wpseo_title', true), 'Human SEO title edit must NOT be overwritten.');

    ob_start();
    AnchorGenius_Bridge_Proposals_Admin::render_inbox_page();
    $inbox_html = (string) ob_get_clean();
    agb_assert_true(str_contains($inbox_html, 'Current Title:'), 'Inbox must show Current Title.');
    agb_assert_true(str_contains($inbox_html, 'Human Edited Live Title'), 'Inbox must display current live title.');
    agb_assert_true(str_contains($inbox_html, 'Title B Winner'), 'Inbox must display proposed title.');
    agb_assert_true(str_contains($inbox_html, 'Conflict: Original Edited'), 'Inbox must display Conflict badge for edited SEO meta.');

    anchorgenius_bridge_apply_form_queue(null, true);
    ob_start();
    anchorgenius_bridge_render_review_meta_box($GLOBALS['__agb_posts'][850]);
    $box_html = (string) ob_get_clean();
    agb_assert_true(str_contains($box_html, 'Conflict: Original Edited'), 'Post review meta box must show Conflict badge for edited SEO meta.');
    agb_assert_true(str_contains($box_html, 'Current Title:'), 'Post review meta box must show Current Title.');
    agb_assert_true(! str_contains($box_html, 'Apply Staged SEO Meta'), 'Conflicted SEO meta box must hide Apply button.');

    // Restore live title to match base snapshot -> apply succeeds, emits ONLY 962 & 963 (NEVER 961!), clears cache, fires action!
    update_post_meta(850, '_yoast_wpseo_title', 'Original Yoast Title');
    $applied = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(850);
    agb_assert_true(! empty($applied['ok']), 'Unconflicted staged meta apply must succeed.');
    agb_assert_same(['962', '963'], $applied['patch_ids'], 'Superseded Title A patch ID 961 must NEVER be emitted as merged.');
    agb_assert_same(2, count($GLOBALS['__agb_safe_posts']), 'Exactly 2 webhooks must fire (962 and 963).');
    $pids = array_map(static fn (array $r): mixed => json_decode((string) $r['args']['body'], true)['patch_id'] ?? null, $GLOBALS['__agb_safe_posts']);
    agb_assert_same(['962', '963'], $pids, 'Webhook patch_ids must contain only active 962 and 963.');
    agb_assert_true(in_array(850, $GLOBALS['__agb_cleaned_post_caches'], true), 'clean_post_cache() must be called after SEO meta apply.');
    $fired_hooks = array_column($GLOBALS['__agb_actions_fired'], 'hook');
    agb_assert_true(in_array('anchorgenius_bridge_seo_meta_applied', $fired_hooks, true), 'anchorgenius_bridge_seo_meta_applied action must fire.');
});

agb_test('v2.1.1 M7: linked drafts inherit source post author, inbox batch-loads sources without N+1, and paginates 25 per page', static function (): void {
    $GLOBALS['__agb_user_caps'][9] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    $GLOBALS['__agb_user_caps'][42] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 9);
    $GLOBALS['__agb_current_user_id'] = 0;

    // Author ownership: post authored by 42 -> draft inherits post_author 42; post_author 0 -> falls back to service user 9.
    $GLOBALS['__agb_posts'][860] = new WP_Post([
        'ID' => 860,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_author' => 42,
        'post_title' => 'Author 42 Post',
        'post_content' => '<p>Check our coffee grinder guide here.</p>',
    ]);
    $GLOBALS['__agb_posts'][861] = new WP_Post([
        'ID' => 861,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_author' => 0,
        'post_title' => 'Zero Author Post',
        'post_content' => '<p>Check our espresso machine guide here.</p>',
    ]);

    $d_author = AnchorGenius_Bridge_Block_Patcher::create_link_draft(860, 'coffee grinder guide here.', 'coffee grinder guide', '/grinders');
    $d_fallback = AnchorGenius_Bridge_Block_Patcher::create_link_draft(861, 'espresso machine guide here.', 'espresso machine guide', '/espresso');
    agb_assert_same(42, get_post((int) $d_author['draft_post_id'])->post_author, 'Linked draft must inherit source post_author 42.');
    agb_assert_same(9, get_post((int) $d_fallback['draft_post_id'])->post_author, 'Zero post_author must fall back to service user 9.');

    // Create 28 more linked drafts (total 30) to test batch loading and 25-per-page pagination.
    for ($i = 1; $i <= 28; $i++) {
        $src_id = 900 + $i;
        $GLOBALS['__agb_posts'][$src_id] = new WP_Post([
            'ID' => $src_id,
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_author' => 42,
            'post_title' => 'Batch Post '.$i,
            'post_content' => '<p>Unique paragraph '.$i.' about burr calibration.</p>',
        ]);
        $created = AnchorGenius_Bridge_Block_Patcher::create_link_draft($src_id, 'Unique paragraph '.$i.' about burr calibration.', 'burr calibration', '/burrs');
        agb_assert_true(! empty($created['ok']), 'Batch setup draft '.$i.' must succeed.');
    }

    $GLOBALS['__agb_current_user_id'] = 42;
    $GLOBALS['__agb_get_posts_calls'] = [];
    $GLOBALS['__agb_get_post_calls'] = 0;

    $all_drafts = AnchorGenius_Bridge_Proposals_Admin::get_pending_link_drafts();
    agb_assert_same(30, count($all_drafts), 'All 30 editable drafts must be returned.');
    agb_assert_same(0, $GLOBALS['__agb_get_post_calls'], 'Source posts must be batch-loaded via post__in with zero N+1 get_post() calls.');
    $used_post_in = false;
    foreach ($GLOBALS['__agb_get_posts_calls'] as $call) {
        if (! empty($call['post__in']) && count($call['post__in']) === 30) {
            $used_post_in = true;
        }
    }
    agb_assert_true($used_post_in, 'get_pending_link_drafts() must batch-load all 30 source posts in a single post__in query.');

    $_GET['ag_page'] = '1';
    ob_start();
    AnchorGenius_Bridge_Proposals_Admin::render_inbox_page();
    $page1_html = (string) ob_get_clean();
    agb_assert_true(str_contains($page1_html, 'Pending Internal Link Drafts (30)'), 'Heading must show accurate total count (30).');
    agb_assert_same(25, substr_count($page1_html, 'value="anchorgenius_dismiss_draft"'), 'Page 1 must render exactly 25 draft rows.');
    agb_assert_true(str_contains($page1_html, 'ag_page=2'), 'Page 1 must render Next link to ag_page=2.');

    $_GET['ag_page'] = '2';
    ob_start();
    AnchorGenius_Bridge_Proposals_Admin::render_inbox_page();
    $page2_html = (string) ob_get_clean();
    agb_assert_same(5, substr_count($page2_html, 'value="anchorgenius_dismiss_draft"'), 'Page 2 must render remaining 5 draft rows.');
    agb_assert_true(str_contains($page2_html, 'ag_page=1'), 'Page 2 must render Previous link to ag_page=1.');
});

agb_test('v2.1.1 M8/M9/M1/L2/L3: Connect preserves insights opt-out on Reconnect, enforces HTTPS, and URL-encodes rest_url with &', static function (): void {
    $GLOBALS['__agb_user_caps'][30] = ['manage_options' => [-1], 'edit_posts' => [-1]];
    $GLOBALS['__agb_current_user_id'] = 30;

    // L3: rest_url containing '&' must not be truncated by add_query_arg()!
    $GLOBALS['__agb_rest_url_base'] = 'https://example.com/?rest_route=/&lang=en&ns=';
    $connect_url = AnchorGenius_Bridge_Connect::create_connect_url(30);
    $parsed = [];
    parse_str((string) parse_url($connect_url, PHP_URL_QUERY), $parsed);
    agb_assert_same(
        'https://example.com/?rest_route=/&lang=en&ns=anchorgenius/v1',
        $parsed['rest_url'] ?? null,
        'rest_url containing & must be rawurlencode-protected and survive query parsing intact.'
    );
    agb_assert_same(
        'https://example.com/wp-admin/admin.php?page=anchorgenius-bridge-settings',
        $parsed['return_url'] ?? null,
        'return_url must point to anchorgenius-bridge-settings.'
    );

    // M8: Admin disables insights ('0'), then Reconnect completes -> must preserve '0'!
    update_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, '0');
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 200],
        'body' => json_encode([
            'ok' => true,
            'integration_id' => 78,
            'webhook_url' => 'https://anchorgenius.com/api/v1/webhooks/wordpress/78',
        ]),
    ];
    $reconnect = AnchorGenius_Bridge_Connect::complete_handshake('code_re', (string) $parsed['state'], 30);
    agb_assert_true(! empty($reconnect['ok']), 'Reconnect handshake must succeed.');
    agb_assert_same('0', get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED), 'Reconnect must preserve explicit insights opt-out (0).');

    // Disconnect deletes OPTION_INSIGHTS_ENABLED, so fresh Connect afterwards defaults back to '1'.
    AnchorGenius_Bridge_Connect::disconnect();
    $fresh_url = AnchorGenius_Bridge_Connect::create_connect_url(30);
    $parsed2 = [];
    parse_str((string) parse_url($fresh_url, PHP_URL_QUERY), $parsed2);
    $GLOBALS['__agb_safe_post_responses'][] = [
        'response' => ['code' => 200],
        'body' => json_encode([
            'ok' => true,
            'integration_id' => 79,
            'webhook_url' => 'https://anchorgenius.com/api/v1/webhooks/wordpress/79',
        ]),
    ];
    $fresh = AnchorGenius_Bridge_Connect::complete_handshake('code_fresh', (string) $parsed2['state'], 30);
    agb_assert_true(! empty($fresh['ok']), 'Fresh Connect after Disconnect must succeed.');
    agb_assert_same('1', get_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED), 'Fresh Connect after Disconnect must default insights to 1.');

    // M1: handshake_request_failed must not claim "No credentials were saved".
    $timeout_msg = AnchorGenius_Bridge_Connect::describe_error('handshake_request_failed');
    agb_assert_true(! str_contains($timeout_msg, 'No credentials were saved'), 'Timeout error must not falsely claim no credentials were saved.');
    agb_assert_true(str_contains($timeout_msg, 'Integrations screen'), 'Timeout error must direct admin to check AnchorGenius Integrations screen.');

    // L2: is_site_https_ready requires HTTPS on both transport and home_url().
    $GLOBALS['__agb_is_ssl'] = true;
    $GLOBALS['__agb_home_url'] = 'http://example.com/';
    agb_assert_same(false, AnchorGenius_Bridge_Connect::is_site_https_ready(), 'http:// home_url must fail is_site_https_ready().');
    $GLOBALS['__agb_allow_insecure'] = true;
    agb_assert_same(true, AnchorGenius_Bridge_Connect::is_site_https_ready(), 'Explicit allow_insecure_http filter must opt in for local dev.');
    agb_assert_true(str_contains(AnchorGenius_Bridge_Connect::describe_error('https_required'), 'HTTPS is required'), 'https_required error must have clear guidance.');
});

agb_test('v2.1.1 M10/M11/M12/M13: Abilities MCP meta, REST no-store headers, uninstall cleanup, and insights 60s failure cache + 401/429 messages', static function (): void {
    // M10: All 3 abilities declare meta.mcp.public = true.
    $defs = AnchorGenius_Bridge_Abilities::ability_definitions();
    agb_assert_same(3, count($defs), 'Exactly 3 abilities must be defined.');
    foreach ($defs as $name => $def) {
        agb_assert_same(true, $def['meta']['mcp']['public'] ?? null, "Ability {$name} must set meta.mcp.public = true.");
    }

    // M11: REST responses include Cache-Control: no-store and Pragma: no-cache.
    $health_res = AnchorGenius_Bridge_Rest_Controller::handle_health();
    $headers = $health_res->get_headers();
    agb_assert_same('no-store, no-cache, must-revalidate, max-age=0', $headers['Cache-Control'] ?? null, 'REST response must set no-store Cache-Control header.');
    agb_assert_same('no-cache', $headers['Pragma'] ?? null, 'REST response must set Pragma: no-cache header.');

    // M13: Insights 60s failure cache & distinct 401/429 messages.
    $post = new WP_Post(['ID' => 870, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Outage Test', 'post_content' => '<p>Body.</p>']);
    $GLOBALS['__agb_posts'][870] = $post;
    update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '89');
    update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_SECRET, '0123456789abcdef0123456789abcdef');
    update_option(AnchorGenius_Bridge_Connect::OPTION_INSIGHTS_ENABLED, '1');

    // HTTP 401 -> cached in failure transient, second non-forced call makes ZERO extra HTTP calls!
    $GLOBALS['__agb_safe_post_responses'][] = ['response' => ['code' => 401], 'body' => '{"message":"Unauthorized"}'];
    $err_401 = AnchorGenius_Bridge_Insights::fetch_for_post($post, false);
    agb_assert_same(false, $err_401['ok'], '401 must return ok=false.');
    agb_assert_true(str_contains($err_401['message'], 'AnchorGenius -> Settings and click Reconnect'), '401 must show actionable Reconnect message.');
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'First 401 issues 1 HTTP request.');

    $err_401_cached = AnchorGenius_Bridge_Insights::fetch_for_post($post, false);
    agb_assert_same(true, $err_401_cached['cached'] ?? null, 'Second call within 60s must hit failure cache.');
    agb_assert_same(1, count($GLOBALS['__agb_safe_posts']), 'Cached failure must make ZERO additional HTTP calls.');

    // Force refresh bypasses failure cache -> HTTP 429 returns rate-limit message.
    $GLOBALS['__agb_safe_post_responses'][] = ['response' => ['code' => 429], 'body' => '{"message":"Too Many Requests"}'];
    $err_429 = AnchorGenius_Bridge_Insights::fetch_for_post($post, true);
    agb_assert_same(2, count($GLOBALS['__agb_safe_posts']), 'Force refresh must bypass failure cache.');
    agb_assert_same('Insights rate limit reached. Try refreshing in a minute.', $err_429['message'], '429 must return clear rate limit message.');

    // M12: uninstall.php deletes plugin options and trashes linked drafts only (never published posts or normal drafts!).
    $GLOBALS['__agb_posts'][871] = new WP_Post(['ID' => 871, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Published Post']);
    $GLOBALS['__agb_posts'][872] = new WP_Post(['ID' => 872, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Linked SEO Draft']);
    update_post_meta(872, AnchorGenius_Bridge_Block_Patcher::META_SOURCE_POST, 871);
    $GLOBALS['__agb_posts'][873] = new WP_Post(['ID' => 873, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Normal Human Draft']);

    if (! defined('WP_UNINSTALL_PLUGIN')) {
        define('WP_UNINSTALL_PLUGIN', 'anchorgenius-bridge/anchorgenius-bridge.php');
    }
    require __DIR__.'/../uninstall.php';

    agb_assert_same('', (string) get_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, ''), 'uninstall.php must delete plugin options.');
    agb_assert_same('publish', $GLOBALS['__agb_posts'][871]->post_status, 'uninstall.php must NEVER touch published posts.');
    agb_assert_same('trash', $GLOBALS['__agb_posts'][872]->post_status, 'uninstall.php must move linked SEO draft copies to Trash.');
    agb_assert_same('draft', $GLOBALS['__agb_posts'][873]->post_status, 'uninstall.php must NEVER touch normal user drafts.');
});

agb_test('v2.1.1 L1/L4/UX: data-href/data-rel safety, $1 URL backreference safety, CPT retry dedup, and Plugins Settings link', static function (): void {
    // L1: data-href & data-rel untouched; target URL containing $1 and $2 preserved verbatim!
    $html = '<p>Read our <a data-href="https://wrong.example" href="https://old.example" data-rel="keep-me" rel="nofollow">grinder guide</a> now.</p>';
    $updated = AnchorGenius_Bridge_Block_Patcher::patch_link_update($html, [
        'before_excerpt' => 'Read our grinder guide now.',
        'existing_href' => 'https://old.example',
        'target_url' => 'https://new.example/deals/$1/tier/$2',
        'rel' => '',
    ]);
    agb_assert_true(! empty($updated['ok']), 'Update on link with data-href and $1 target URL must succeed.');
    agb_assert_same(
        '<p>Read our <a data-href="https://wrong.example" href="https://new.example/deals/$1/tier/$2" data-rel="keep-me">grinder guide</a> now.</p>',
        (string) $updated['content'],
        'data-href/data-rel must stay untouched, real href must keep literal $1/$2, and real rel must be removed.'
    );

    // L4: CPT retry deduplication passes exact post_type rather than "any".
    $GLOBALS['__agb_public_post_types'] = ['post', 'page', 'book'];
    update_option(AnchorGenius_Bridge_Auth::OPTION_POST_TYPES, ['post', 'page', 'book']);
    update_option(AnchorGenius_Bridge_Auth::OPTION_SERVICE_USER_ID, 7);
    $GLOBALS['__agb_user_caps'][7] = ['edit_post' => [-1], 'edit_posts' => [-1]];
    $GLOBALS['__agb_posts'][880] = new WP_Post([
        'ID' => 880,
        'post_type' => 'book',
        'post_status' => 'publish',
        'post_title' => 'Coffee Book',
        'post_content' => '<p>Check our burr grinder chapter today.</p>',
    ]);

    $cpt_d1 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(880, 'Check our burr grinder chapter today.', 'burr grinder chapter', '/burrs', null, 'cpt_p1');
    agb_assert_true(! empty($cpt_d1['ok']), 'First CPT draft must succeed.');
    $GLOBALS['__agb_get_posts_calls'] = [];
    $cpt_d2 = AnchorGenius_Bridge_Block_Patcher::create_link_draft(880, 'Check our burr grinder chapter today.', 'burr grinder chapter', '/burrs', null, 'cpt_p1');
    agb_assert_same(true, $cpt_d2['idempotent_reuse'] ?? null, 'CPT retry must reuse existing draft.');
    agb_assert_same('book', $GLOBALS['__agb_get_posts_calls'][0]['post_type'] ?? null, 'find_existing_draft_by_patch_id must query the source post_type.');

    // UX: Plugins screen Settings action link.
    $links = anchorgenius_bridge_add_plugin_action_links(['<a href="#">Deactivate</a>']);
    agb_assert_true(str_contains($links[0], 'page=anchorgenius-bridge-settings'), 'First plugin action link must point to AnchorGenius Settings.');
});

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    echo sprintf("\nSummary: %d passed, %d failed\n", $passed, $failed);
    exit($failed > 0 ? 1 : 0);
}
