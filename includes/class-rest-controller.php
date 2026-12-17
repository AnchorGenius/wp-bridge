<?php

/**
 * WordPress REST API controller under namespace anchorgenius/v1 (protocol v2.0).
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Rest_Controller
{
    public const NAMESPACE = 'anchorgenius/v1';

    /**
     * Registers all AnchorGenius Bridge REST endpoints.
     */
    public static function register_routes(): void
    {
        register_rest_route(
            self::NAMESPACE,
            '/health',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'handle_health'],
                'permission_callback' => [AnchorGenius_Bridge_Auth::class, 'authorize_rest_request'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/resolve',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'handle_resolve'],
                'permission_callback' => [AnchorGenius_Bridge_Auth::class, 'authorize_rest_request'],
                'args' => [
                    'url' => [
                        'required' => true,
                        'type' => 'string',
                        'sanitize_callback' => 'esc_url_raw',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/document',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'handle_document'],
                'permission_callback' => [AnchorGenius_Bridge_Auth::class, 'authorize_rest_request'],
                'args' => [
                    'url' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'esc_url_raw',
                    ],
                    'post_id' => [
                        'required' => false,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/drafts/link',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [self::class, 'handle_create_link_draft'],
                'permission_callback' => [AnchorGenius_Bridge_Auth::class, 'authorize_rest_request'],
                'args' => [
                    'post_id' => [
                        'required' => false,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'url' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'esc_url_raw',
                    ],
                    'operation' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => 'insert',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'expected_revision' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'before_excerpt' => [
                        'required' => true,
                        'type' => 'string',
                    ],
                    'anchor_text' => [
                        'required' => false,
                        'type' => 'string',
                    ],
                    'target_url' => [
                        'required' => false,
                        'type' => 'string',
                    ],
                    'existing_href' => [
                        'required' => false,
                        'type' => 'string',
                    ],
                    'existing_anchor' => [
                        'required' => false,
                        'type' => 'string',
                    ],
                    'new_anchor_text' => [
                        'required' => false,
                        'type' => 'string',
                    ],
                    'link_id' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'rel' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'patch_id' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/drafts/meta',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [self::class, 'handle_stage_meta_draft'],
                'permission_callback' => [AnchorGenius_Bridge_Auth::class, 'authorize_rest_request'],
                'args' => [
                    'post_id' => [
                        'required' => false,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'url' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'esc_url_raw',
                    ],
                    'meta_title' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'meta_description' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'draft_post_id' => [
                        'required' => false,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'expected_revision' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'patch_id' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );
    }

    /**
     * GET /anchorgenius/v1/health
     */
    public static function handle_health(): WP_REST_Response
    {
        return new WP_REST_Response(
            [
                'protocol_version' => '2.0',
                'cms' => 'wordpress',
                'cms_version' => (string) get_bloginfo('version'),
                'plugin_version' => ANCHORGENIUS_BRIDGE_VERSION,
                'wp_version' => (string) get_bloginfo('version'),
                'php_version' => PHP_VERSION,
                'seo_plugin' => AnchorGenius_Bridge_Seo_Meta::detect_active_plugin(),
                'draft_strategy' => 'linked_draft',
                'content_formats' => ['gutenberg', 'classic_html'],
                'supported_post_types' => AnchorGenius_Bridge_Auth::allowed_post_types(),
                'abilities_api_available' => function_exists('wp_register_ability'),
                'capabilities' => [
                    'retrieve' => true,
                    'link_insert' => true,
                    'link_update' => true,
                    'link_remove' => true,
                    'rel_update' => true,
                    'meta_stage' => true,
                    'meta_apply' => 'admin_action',
                    'revision_guard' => true,
                    'publish_webhook' => true,
                ],
            ],
            200
        );
    }

    /**
     * GET /anchorgenius/v1/resolve?url=...
     *
     * Only resolves published, non-password-protected posts of allowed public post types.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function handle_resolve(WP_REST_Request $request)
    {
        $url = (string) $request->get_param('url');
        $post_id = url_to_postid($url);
        $post = $post_id > 0 ? get_post($post_id) : null;

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return new WP_Error(
                'post_not_eligible',
                'No eligible published post matched the provided URL.',
                ['status' => 404]
            );
        }

        $meta = AnchorGenius_Bridge_Seo_Meta::read_post_meta((int) $post->ID);
        $has_blocks = function_exists('has_blocks') ? (bool) has_blocks((string) $post->post_content) : false;

        return new WP_REST_Response(
            [
                'document_id' => (string) $post->ID,
                'post_id' => (int) $post->ID,
                'post_type' => (string) $post->post_type,
                'status' => (string) $post->post_status,
                'revision' => AnchorGenius_Bridge_Block_Patcher::compute_revision((string) $post->post_content),
                'content_format' => $has_blocks ? 'gutenberg' : 'classic_html',
                'seo_plugin' => $meta['seo_plugin'],
                'title' => $meta['title'],
                'meta_description' => $meta['meta_description'],
                'seo' => [
                    'title' => $meta['title'],
                    'description' => $meta['meta_description'],
                    'provider' => $meta['seo_plugin'],
                ],
                'permalink' => (string) get_permalink($post->ID),
                'has_blocks' => $has_blocks,
            ],
            200
        );
    }

    /**
     * GET /anchorgenius/v1/document?url=... (or post_id=...)
     *
     * Returns bounded prose blocks, existing links, SEO fields, and content revision hash.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function handle_document(WP_REST_Request $request)
    {
        $post_id = self::resolve_request_post_id($request);
        $post = $post_id > 0 ? get_post($post_id) : null;

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return new WP_Error(
                'post_not_eligible',
                'No eligible published post matched the provided URL or post_id.',
                ['status' => 404]
            );
        }

        return new WP_REST_Response(AnchorGenius_Bridge_Block_Patcher::extract_document($post), 200);
    }

    /**
     * POST /anchorgenius/v1/drafts/link
     *
     * Supports operation = insert | update | remove with optimistic concurrency (expected_revision)
     * and idempotent patch_id handling.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function handle_create_link_draft(WP_REST_Request $request)
    {
        $post_id = self::resolve_request_post_id($request);

        if ($post_id <= 0) {
            return new WP_Error(
                'post_not_eligible',
                'Provide a valid published post_id or live url.',
                ['status' => 404]
            );
        }

        $operation = $request->get_param('operation');
        $params = [
            'operation' => is_string($operation) && trim($operation) !== '' ? trim($operation) : 'insert',
            'before_excerpt' => (string) $request->get_param('before_excerpt'),
            'anchor_text' => is_string($request->get_param('anchor_text')) ? $request->get_param('anchor_text') : null,
            'target_url' => is_string($request->get_param('target_url')) ? $request->get_param('target_url') : null,
            'existing_href' => is_string($request->get_param('existing_href')) ? $request->get_param('existing_href') : null,
            'existing_anchor' => is_string($request->get_param('existing_anchor')) ? $request->get_param('existing_anchor') : null,
            'new_anchor_text' => is_string($request->get_param('new_anchor_text')) ? $request->get_param('new_anchor_text') : null,
            'link_id' => is_string($request->get_param('link_id')) ? $request->get_param('link_id') : null,
            'expected_revision' => is_string($request->get_param('expected_revision')) ? $request->get_param('expected_revision') : null,
            'patch_id' => is_string($request->get_param('patch_id')) ? $request->get_param('patch_id') : null,
        ];

        $rel = $request->get_param('rel');

        if ($rel !== null) {
            $params['rel'] = is_string($rel) ? $rel : '';
        }

        $result = AnchorGenius_Bridge_Block_Patcher::create_or_reuse_link_draft($post_id, $params);

        if (empty($result['ok'])) {
            return self::error_response($result);
        }

        unset($result['ok']);

        return new WP_REST_Response($result, ! empty($result['idempotent_reuse']) ? 200 : 201);
    }

    /**
     * POST /anchorgenius/v1/drafts/meta
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function handle_stage_meta_draft(WP_REST_Request $request)
    {
        $post_id = self::resolve_request_post_id($request);

        if ($post_id <= 0) {
            return new WP_Error(
                'post_not_eligible',
                'Provide a valid published post_id or live url.',
                ['status' => 404]
            );
        }

        $expected_revision = $request->get_param('expected_revision');

        if (is_string($expected_revision) && trim($expected_revision) !== '') {
            $post = get_post($post_id);

            if ($post instanceof WP_Post) {
                $current = AnchorGenius_Bridge_Block_Patcher::compute_revision((string) $post->post_content);

                if (! hash_equals($current, trim($expected_revision))) {
                    return self::error_response([
                        'code' => 'revision_conflict',
                        'message' => 'Post content changed since it was inspected.',
                        'current_revision' => $current,
                    ]);
                }
            }
        }

        $title = $request->get_param('meta_title');
        $desc = $request->get_param('meta_description');
        $draft_id = $request->get_param('draft_post_id');
        $patch_id = $request->get_param('patch_id');

        $result = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(
            $post_id,
            is_string($title) ? $title : null,
            is_string($desc) ? $desc : null,
            is_numeric($draft_id) && (int) $draft_id > 0 ? (int) $draft_id : null,
            is_string($patch_id) ? $patch_id : null
        );

        if (empty($result['ok'])) {
            return self::error_response($result);
        }

        unset($result['ok']);

        return new WP_REST_Response($result, ! empty($result['idempotent_reuse']) ? 200 : 201);
    }

    /**
     * Resolves a target post ID from either post_id or url request parameter.
     */
    private static function resolve_request_post_id(WP_REST_Request $request): int
    {
        $post_id = absint($request->get_param('post_id'));

        if ($post_id > 0) {
            return $post_id;
        }

        $url = $request->get_param('url');

        if (is_string($url) && trim($url) !== '') {
            return (int) url_to_postid($url);
        }

        return 0;
    }

    /**
     * Maps a structured domain error array into a WP_Error response.
     *
     * @param  array<string, mixed>  $result
     */
    private static function error_response(array $result): WP_Error
    {
        $code = isset($result['code']) && is_string($result['code']) ? $result['code'] : 'draft_failed';
        $message = isset($result['message']) && is_string($result['message']) ? $result['message'] : 'Draft request failed.';

        $status = match (true) {
            in_array($code, ['post_not_eligible', 'post_not_found', 'draft_not_found'], true) => 404,
            in_array($code, ['revision_conflict', 'source_modified_conflict'], true) => 409,
            in_array($code, ['service_user_required', 'forbidden'], true) => 403,
            default => 422,
        };

        $data = [
            'status' => $status,
            'code' => $code,
        ];

        if (isset($result['current_revision']) && is_string($result['current_revision'])) {
            $data['current_revision'] = $result['current_revision'];
        }

        return new WP_Error($code, $message, $data);
    }
}
