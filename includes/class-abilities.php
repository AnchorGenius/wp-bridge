<?php

/**
 * Official WordPress Abilities API and MCP Adapter integration (WordPress 6.9+).
 *
 * Guarded with function_exists('wp_register_ability') so older WordPress
 * versions run without fatal errors.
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
                'description' => 'Safe editorial draft proposals for internal links and SEO metadata.',
            ]
        );
    }

    /**
     * Registers AnchorGenius abilities delegating to Block_Patcher and Seo_Meta.
     */
    public static function register_abilities(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(
            'anchorgenius/propose-link-draft',
            [
                'label' => 'Propose Internal Link Draft',
                'description' => 'Creates a linked WordPress draft with a fail-closed internal link insertion inside an exact unique prose excerpt.',
                'category' => self::CATEGORY_SLUG,
                'input_schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['post_id', 'before_excerpt', 'anchor_text', 'target_url'],
                    'properties' => [
                        'post_id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'ID of the published post or page to copy into a draft.',
                        ],
                        'before_excerpt' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'description' => 'Exact unique prose excerpt from a paragraph or list item.',
                        ],
                        'anchor_text' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'description' => 'Verbatim anchor phrase inside before_excerpt.',
                        ],
                        'target_url' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'description' => 'Target http, https, or root-relative URL for the link.',
                        ],
                        'rel' => [
                            'type' => 'string',
                            'description' => 'Optional space-separated rel attribute values.',
                        ],
                        'patch_id' => [
                            'type' => 'string',
                            'description' => 'Optional patch identifier for publish webhook tracking.',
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
                    ],
                ],
                'execute_callback' => [self::class, 'execute_propose_link_draft'],
                'permission_callback' => [self::class, 'check_permission'],
                'meta' => [
                    'show_in_rest' => true,
                    'annotations' => [
                        'readonly' => false,
                        'destructive' => false,
                        'idempotent' => false,
                    ],
                ],
            ]
        );

        wp_register_ability(
            'anchorgenius/propose-meta-draft',
            [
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
                            'description' => 'Proposed SEO title.',
                        ],
                        'meta_description' => [
                            'type' => 'string',
                            'description' => 'Proposed SEO meta description.',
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
                    'annotations' => [
                        'readonly' => false,
                        'destructive' => false,
                        'idempotent' => true,
                    ],
                ],
            ]
        );
    }

    /**
     * Fail-closed least-privilege permission check for Abilities API callers.
     *
     * Requires a valid positive post_id on an eligible published post plus edit_post
     * on that post (and edit_post on draft_post_id whenever provided). Never falls back
     * to broad edit_posts capability.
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

        $result = AnchorGenius_Bridge_Block_Patcher::create_link_draft(
            absint($input['post_id'] ?? 0),
            isset($input['before_excerpt']) ? (string) $input['before_excerpt'] : '',
            isset($input['anchor_text']) ? (string) $input['anchor_text'] : '',
            isset($input['target_url']) ? (string) $input['target_url'] : '',
            isset($input['rel']) && is_string($input['rel']) ? $input['rel'] : null,
            isset($input['patch_id']) && is_string($input['patch_id']) ? $input['patch_id'] : null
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
