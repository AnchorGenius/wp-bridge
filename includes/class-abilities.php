<?php

/**
 * Official WordPress Abilities API and MCP Adapter integration (WordPress 6.9+).
 *
 * Exposes `anchorgenius/inspect-post`, `anchorgenius/propose-link-draft` (insert/update/remove),
 * and `anchorgenius/propose-meta-draft`. Guarded with function_exists('wp_register_ability')
 * so older WordPress versions run without fatal errors.
 */
if (! defined('ABSPATH')) {
    exit;
}

class AnchorGenius_Bridge_Abilities
{
    public const CATEGORY_SLUG = 'anchorgenius';

    /**
     * Hooks the WordPress Abilities API registration actions.
     */
    public static function register(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'register_category']);
        add_action('wp_abilities_api_init', [self::class, 'register_abilities']);
    }

    /**
     * Registers the AnchorGenius ability category when supported.
     */
    public static function register_category(): void
    {
        if (! function_exists('wp_register_ability_category')) {
            return;
        }

        wp_register_ability_category(
            self::CATEGORY_SLUG,
            [
                'label' => 'AnchorGenius',
                'description' => 'Safe editorial inspection and draft proposals for internal links and SEO metadata.',
            ]
        );
    }

    /**
     * Returns the structured ability definitions registered with WordPress 6.9+ Abilities API.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function ability_definitions(): array
    {
        return [
            'anchorgenius/inspect-post' => [
                'label' => 'Inspect Published Post Document',
                'description' => 'Returns bounded prose blocks, existing links, SEO fields, and content SHA-256 revision hash for an eligible published post.',
                'category' => self::CATEGORY_SLUG,
                'input_schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['post_id'],
                    'properties' => [
                        'post_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'ID of the published post or page to inspect.',
                        ],
                    ],
                ],
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'document_id' => ['type' => 'string'],
                        'revision' => ['type' => 'string'],
                        'content_format' => ['type' => 'string'],
                        'seo' => ['type' => 'object'],
                        'blocks' => ['type' => 'array'],
                        'links' => ['type' => 'array'],
                    ],
                ],
                'execute_callback' => [self::class, 'execute_inspect_post'],
                'permission_callback' => [self::class, 'check_permission'],
                'meta' => [
                    'show_in_rest' => true,
                    'mcp' => [
                        'public' => true,
                    ],
                    'annotations' => [
                        'readonly' => true,
                        'destructive' => false,
                        'idempotent' => true,
                    ],
                ],
            ],
            'anchorgenius/propose-link-draft' => [
                'label' => 'Propose Internal Link Draft',
                'description' => 'Creates an idempotent linked WordPress draft with a fail-closed link insert, update, or removal inside a unique prose excerpt.',
                'category' => self::CATEGORY_SLUG,
                'input_schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['post_id', 'before_excerpt'],
                    'properties' => [
                        'post_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'ID of the published post or page to copy into a draft.',
                        ],
                        'operation' => [
                            'type' => 'string',
                            'enum' => ['insert', 'update', 'remove'],
                            'description' => 'Link edit operation (defaults to insert).',
                        ],
                        'expected_revision' => [
                            'type' => 'string',
                            'description' => 'Content revision hash from inspect-post (required for update and remove).',
                        ],
                        'before_excerpt' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'description' => 'Exact unique prose excerpt from a paragraph or list item.',
                        ],
                        'anchor_text' => [
                            'type' => 'string',
                            'description' => 'Verbatim anchor phrase inside before_excerpt (for insert).',
                        ],
                        'target_url' => [
                            'type' => 'string',
                            'description' => 'Target http, https, or root-relative URL for insert or update.',
                        ],
                        'existing_href' => [
                            'type' => 'string',
                            'description' => 'Existing link href for update or remove.',
                        ],
                        'existing_anchor' => [
                            'type' => 'string',
                            'description' => 'Existing anchor text for update or remove.',
                        ],
                        'new_anchor_text' => [
                            'type' => 'string',
                            'description' => 'Replacement anchor text for update.',
                        ],
                        'link_id' => [
                            'type' => 'string',
                            'description' => 'Link identifier from inspect-post.',
                        ],
                        'rel' => [
                            'type' => 'string',
                            'description' => 'Allowlisted rel tokens (or empty string on update to clear rel).',
                        ],
                        'patch_id' => [
                            'type' => 'string',
                            'description' => 'Optional patch identifier for idempotent drafting and publish webhooks.',
                        ],
                    ],
                ],
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'draft_post_id' => ['type' => 'integer'],
                        'parent_post_id' => ['type' => 'integer'],
                        'preview_url' => ['type' => 'string'],
                        'edit_url' => ['type' => 'string'],
                        'before_excerpt' => ['type' => 'string'],
                        'after_excerpt' => ['type' => 'string'],
                        'block_index' => ['type' => 'integer'],
                        'revision' => ['type' => 'string'],
                    ],
                ],
                'execute_callback' => [self::class, 'execute_propose_link_draft'],
                'permission_callback' => [self::class, 'check_permission'],
                'meta' => [
                    'show_in_rest' => true,
                    'mcp' => [
                        'public' => true,
                    ],
                    'annotations' => [
                        'readonly' => false,
                        'destructive' => false,
                        'idempotent' => true,
                    ],
                ],
            ],
            'anchorgenius/propose-meta-draft' => [
                'label' => 'Propose SEO Meta Draft',
                'description' => 'Stages a sanitized SEO title or meta description for Yoast SEO, Rank Math, SEOPress, or The SEO Framework.',
                'category' => self::CATEGORY_SLUG,
                'input_schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['post_id'],
                    'properties' => [
                        'post_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'ID of the source post or page.',
                        ],
                        'meta_title' => [
                            'type' => 'string',
                            'description' => 'Proposed SEO title (literal text, no template variables).',
                        ],
                        'meta_description' => [
                            'type' => 'string',
                            'description' => 'Proposed SEO meta description (literal text, no template variables).',
                        ],
                        'draft_post_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'Optional linked draft post ID to attach SEO meta to.',
                        ],
                        'patch_id' => [
                            'type' => 'string',
                            'description' => 'Optional patch identifier.',
                        ],
                    ],
                ],
                'output_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'post_id' => ['type' => 'integer'],
                        'draft_post_id' => ['type' => ['integer', 'null']],
                        'seo_plugin' => ['type' => 'string'],
                        'staged' => ['type' => 'boolean'],
                        'meta_title' => ['type' => ['string', 'null']],
                        'meta_description' => ['type' => ['string', 'null']],
                        'edit_url' => ['type' => 'string'],
                    ],
                ],
                'execute_callback' => [self::class, 'execute_propose_meta_draft'],
                'permission_callback' => [self::class, 'check_permission'],
                'meta' => [
                    'show_in_rest' => true,
                    'mcp' => [
                        'public' => true,
                    ],
                    'annotations' => [
                        'readonly' => false,
                        'destructive' => false,
                        'idempotent' => true,
                    ],
                ],
            ],
        ];
    }

    /**
     * Registers AnchorGenius abilities delegating to Block_Patcher and Seo_Meta.
     */
    public static function register_abilities(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        foreach (self::ability_definitions() as $name => $args) {
            wp_register_ability($name, $args);
        }
    }

    /**
     * Fail-closed least-privilege permission check for Abilities API callers.
     */
    public static function check_permission(mixed $input = null): bool
    {
        if (! is_array($input) || ! isset($input['post_id'])) {
            return false;
        }

        $post_id = absint($input['post_id']);

        if ($post_id <= 0) {
            return false;
        }

        $post = get_post($post_id);

        if (! $post instanceof WP_Post || ! AnchorGenius_Bridge_Auth::is_post_eligible($post)) {
            return false;
        }

        if (! current_user_can('edit_post', $post_id)) {
            return false;
        }

        if (array_key_exists('draft_post_id', $input) && $input['draft_post_id'] !== null && $input['draft_post_id'] !== '') {
            $draft_post_id = absint($input['draft_post_id']);

            if ($draft_post_id <= 0) {
                return false;
            }

            $draft = get_post($draft_post_id);

            if (! $draft instanceof WP_Post || ! current_user_can('edit_post', $draft_post_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Executes anchorgenius/inspect-post.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function execute_inspect_post(array $input)
    {
        if (! self::check_permission($input)) {
            return new WP_Error('anchorgenius_forbidden', 'You do not have permission to inspect this post.');
        }

        $post = get_post(absint($input['post_id'] ?? 0));

        if (! $post instanceof WP_Post) {
            return new WP_Error('post_not_eligible', 'Post was not found.');
        }

        $builder = AnchorGenius_Bridge_Auth::detect_unsupported_builder((int) $post->ID);

        if ($builder !== null) {
            return new WP_Error(
                'unsupported_builder',
                AnchorGenius_Bridge_Auth::unsupported_builder_message($builder),
                ['status' => 422, 'builder' => $builder]
            );
        }

        return AnchorGenius_Bridge_Block_Patcher::extract_document($post);
    }

    /**
     * Executes anchorgenius/propose-link-draft.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function execute_propose_link_draft(array $input)
    {
        if (! self::check_permission($input)) {
            return new WP_Error('anchorgenius_forbidden', 'You do not have permission to edit this post.');
        }

        $result = AnchorGenius_Bridge_Block_Patcher::create_or_reuse_link_draft(
            absint($input['post_id'] ?? 0),
            $input
        );

        if (empty($result['ok'])) {
            return new WP_Error(
                (string) ($result['code'] ?? 'draft_failed'),
                (string) ($result['message'] ?? 'Could not create link draft.')
            );
        }

        unset($result['ok']);

        return $result;
    }

    /**
     * Executes anchorgenius/propose-meta-draft.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function execute_propose_meta_draft(array $input)
    {
        if (! self::check_permission($input)) {
            return new WP_Error('anchorgenius_forbidden', 'You do not have permission to edit this post or draft.');
        }

        $result = AnchorGenius_Bridge_Seo_Meta::stage_meta_draft(
            absint($input['post_id'] ?? 0),
            isset($input['meta_title']) && is_string($input['meta_title']) ? $input['meta_title'] : null,
            isset($input['meta_description']) && is_string($input['meta_description']) ? $input['meta_description'] : null,
            isset($input['draft_post_id']) ? absint($input['draft_post_id']) : null,
            isset($input['patch_id']) && is_string($input['patch_id']) ? $input['patch_id'] : null
        );

        if (empty($result['ok'])) {
            return new WP_Error(
                (string) ($result['code'] ?? 'meta_draft_failed'),
                (string) ($result['message'] ?? 'Could not stage SEO metadata draft.')
            );
        }

        unset($result['ok']);

        return $result;
    }
}
