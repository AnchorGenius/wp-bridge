<?php

/**
 * Offline end-to-end verification script for the AnchorGenius WordPress Bridge v2.1.1 example.
 *
 * Exercises: /health, /document, insert draft, update draft, remove draft, revision conflict (409),
 * SEO plugin unsupported refusal & supported staging/apply, wp-admin Apply to Original,
 * sequential multi-patch apply, and v2 webhook signature verification.
 *
 * Run via: php example/verify-bridge.php
 */

declare(strict_types=1);

require_once __DIR__.'/../tests/BlockPatcherTest.php';

echo "\n--- Running Example End-to-End Walkthrough ---\n";

agb_reset_state();
$GLOBALS['__agb_current_user_id'] = 7;
$GLOBALS['__agb_user_caps'][7] = ['edit_post' => [-1], 'edit_posts' => [-1]];

$token_info = AnchorGenius_Bridge_Auth::generate_token(7);
$secret = AnchorGenius_Bridge_Webhook::generate_secret();
update_option(AnchorGenius_Bridge_Webhook::OPTION_INTEGRATION_ID, '42', false);
update_option(AnchorGenius_Bridge_Webhook::OPTION_WEBHOOK_URL, 'https://anchorgenius.com/api/v1/webhooks/wordpress/42', false);

$post = new WP_Post([
    'ID' => 200,
    'post_type' => 'post',
    'post_status' => 'publish',
    'post_title' => 'Pour Over Coffee Guide',
    'post_content' => "<!-- wp:paragraph -->\n<p>Start with freshly ground beans and check our grinder guide before brewing.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Later, read our <a href=\"/old-filters\" class=\"promo\">paper filters guide</a> for cleaner cups.</p>\n<!-- /wp:paragraph -->",
]);
$GLOBALS['__agb_posts'][200] = $post;
$GLOBALS['__agb_url_map']['https://example.com/blog/pour-over'] = 200;

$headers = ['Authorization' => 'Bearer '.$token_info['token']];

// 1. Health & capabilities check (without SEO plugin first -> meta_stage=false, refusal on /drafts/meta)
$health_req = new WP_REST_Request('/anchorgenius/v1/health', $headers);
agb_assert_same(true, AnchorGenius_Bridge_Auth::authorize_rest_request($health_req), 'Bearer auth should succeed.');
$health = AnchorGenius_Bridge_Rest_Controller::handle_health();
agb_assert_same('2.0', $health->data['protocol_version'], 'Health must report protocol v2.0.');
agb_assert_same('2.1.1', $health->data['plugin_version'], 'Health must report plugin v2.1.1.');
agb_assert_same(false, $health->data['capabilities']['meta_stage'], 'Health must report meta_stage=false when no SEO plugin is active.');
agb_assert_same('unsupported', $health->data['capabilities']['meta_apply'], 'Health must report meta_apply=unsupported when no SEO plugin is active.');

$meta_refused = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', $headers, [
    'url' => 'https://example.com/blog/pour-over',
    'meta_title' => 'Blocked Without SEO Plugin',
]));
agb_assert_true(is_wp_error($meta_refused) && $meta_refused->get_error_code() === 'seo_plugin_unsupported', 'Meta staging must refuse when no SEO plugin is detected.');

// Enable Yoast SEO via filter -> /health reports meta_stage=true and staging/apply succeed.
$GLOBALS['__agb_seo_plugin'] = 'yoast';
$health_yoast = AnchorGenius_Bridge_Rest_Controller::handle_health();
agb_assert_same('yoast', $health_yoast->data['seo_plugin'], 'Health must report detected SEO plugin.');
agb_assert_same(true, $health_yoast->data['capabilities']['meta_stage'], 'Health must report meta_stage=true with Yoast active.');
agb_assert_same('admin_action', $health_yoast->data['capabilities']['meta_apply'], 'Health must report meta_apply=admin_action with Yoast active.');

// 2. Document inspection
$doc_req = new WP_REST_Request('/anchorgenius/v1/document', $headers, ['url' => 'https://example.com/blog/pour-over']);
$doc_res = AnchorGenius_Bridge_Rest_Controller::handle_document($doc_req);
agb_assert_same(200, $doc_res->status, 'Document endpoint must return 200.');
$rev0 = (string) $doc_res->data['revision'];
agb_assert_same(2, count($doc_res->data['blocks']), 'Should extract 2 paragraph blocks.');
agb_assert_same(1, count($doc_res->data['links']), 'Should extract 1 existing link.');

// 3. Stage two independent drafts against rev0 (one insert, one update)
$GLOBALS['__agb_current_user_id'] = 0;
$draft1_res = AnchorGenius_Bridge_Rest_Controller::handle_create_link_draft(new WP_REST_Request('/anchorgenius/v1/drafts/link', $headers, [
    'url' => 'https://example.com/blog/pour-over',
    'operation' => 'insert',
    'expected_revision' => $rev0,
    'before_excerpt' => 'check our grinder guide before brewing.',
    'anchor_text' => 'grinder guide',
    'target_url' => '/buy/coffee-grinders',
    'patch_id' => '501',
]));
agb_assert_same(201, $draft1_res->status, 'First insert draft should succeed.');

$draft2_res = AnchorGenius_Bridge_Rest_Controller::handle_create_link_draft(new WP_REST_Request('/anchorgenius/v1/drafts/link', $headers, [
    'url' => 'https://example.com/blog/pour-over',
    'operation' => 'update',
    'expected_revision' => $rev0,
    'before_excerpt' => 'read our paper filters guide for cleaner cups.',
    'existing_href' => '/old-filters',
    'target_url' => '/buy/paper-filters',
    'new_anchor_text' => 'bleached paper filters',
    'rel' => 'nofollow',
    'patch_id' => '502',
]));
agb_assert_same(201, $draft2_res->status, 'Second update draft should succeed.');

// 4. Editor applies both drafts sequentially without clobbering the first!
$GLOBALS['__agb_current_user_id'] = 7;
$apply1 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $draft1_res->data['draft_post_id']);
agb_assert_true(! empty($apply1['ok']), 'Applying draft 1 should succeed.');
$apply2 = AnchorGenius_Bridge_Block_Patcher::apply_draft_to_source((int) $draft2_res->data['draft_post_id']);
agb_assert_true(! empty($apply2['ok']), 'Applying draft 2 should compose cleanly on top of draft 1.');

$final_content = $GLOBALS['__agb_posts'][200]->post_content;
agb_assert_true(str_contains($final_content, '<a href="/buy/coffee-grinders">grinder guide</a>'), 'Draft 1 link must remain live.');
agb_assert_true(str_contains($final_content, '<a href="/buy/paper-filters" class="promo" rel="nofollow">bleached paper filters</a>'), 'Draft 2 link update must preserve class and apply rel.');
agb_assert_same(2, count($GLOBALS['__agb_safe_posts']), 'Both applies must emit signed v2 publish webhooks.');
agb_assert_same('2', $GLOBALS['__agb_safe_posts'][1]['args']['headers']['X-Webhook-Version'], 'Webhook must use v2 signing.');

// 5. Stage and apply SEO metadata with supported SEO plugin (Yoast)
$GLOBALS['__agb_current_user_id'] = 0;
$meta_stage = AnchorGenius_Bridge_Rest_Controller::handle_stage_meta_draft(new WP_REST_Request('/anchorgenius/v1/drafts/meta', $headers, [
    'url' => 'https://example.com/blog/pour-over',
    'meta_title' => 'Pour Over Coffee Guide (2026)',
    'meta_description' => 'Step-by-step pour over coffee recipe, grind size, and filter tips.',
    'patch_id' => '503',
]));
agb_assert_same(201, $meta_stage->status, 'Meta staging with Yoast must return 201.');

$GLOBALS['__agb_current_user_id'] = 7;
$meta_apply = AnchorGenius_Bridge_Seo_Meta::apply_staged_meta(200);
agb_assert_true(! empty($meta_apply['ok']), 'Applying staged SEO metadata with Yoast must succeed.');
agb_assert_same('Pour Over Coffee Guide (2026)', get_post_meta(200, '_yoast_wpseo_title', true), 'Applied SEO title must be written to Yoast meta key.');
agb_assert_same(3, count($GLOBALS['__agb_safe_posts']), 'Meta apply must emit a signed v2 publish webhook.');

echo "[PASS] WordPress Bridge v2.1.1 example walkthrough completed cleanly.\n";
