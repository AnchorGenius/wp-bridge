# AnchorGenius Bridge for WordPress (v2.1.1)

AnchorGenius Bridge is an open-source, zero-dependency WordPress plugin licensed under MIT. It lets AnchorGenius inspect published content, propose fail-closed internal link edits (insert, update, or remove) and SEO metadata drafts safely without administrator access, manage every pending proposal from a central wp-admin SEO Proposals Inbox, connect in one click over HTTPS, and view Search Console and internal link insights directly in Gutenberg and Classic Editor.

## Requirements

- WordPress 6.4 or newer
- PHP 8.1 or newer
- Optional: WordPress 6.9+ Abilities API (or the official Abilities API plugin and Automattic MCP Adapter)

## Installation

1. Copy the `anchorgenius-bridge` folder into `wp-content/plugins/`.
2. Activate **AnchorGenius Bridge** in the WordPress Plugins screen.
3. Open **AnchorGenius -> Settings** (or click **Settings** beside AnchorGenius Bridge on the Plugins screen).
4. Click **Connect to AnchorGenius** to run the guided one-click HTTPS handshake, or open **Manual configuration (advanced)** to generate a bearer token and configure your Integration ID and Webhook HMAC Secret manually.
5. Open **AnchorGenius -> SEO Proposals** to review, apply, or dismiss pending internal link drafts and staged SEO metadata.

See [`example/README.md`](./example/README.md) for a runnable Docker Compose setup and local verification script.

## Highlights in v2.1.1

- **Central SEO Proposals Inbox and Posts List Column**: Top-level **AnchorGenius** wp-admin menu with paginated **SEO Proposals** inbox (25 per page, batched source post loading, pending linked drafts with diff preview, pending staged SEO meta with Current vs Proposed view, upfront conflict badges, one-click Apply and Dismiss) plus compact **SEO Proposals** column badges on allowed post types.
- **One-Click Connect and Test Connection**: Guided HTTPS handshake using single-use user-bound state transients (60-minute TTL), zero secrets in redirect URLs, server-to-server backchannel credential exchange, automatic rollback on failure, preserved insights preferences on Reconnect, Disconnect/Reconnect controls, and a built-in **Test Connection** check.
- **In-Editor Search Console and Link Insights**: Plain unminified vanilla JS Gutenberg sidebar and Classic Editor meta box displaying 28-day GSC clicks, impressions, CTR, average position, top queries, competing-page alerts, and incoming/outgoing internal link counts and suggestions. Signed with v2 HMAC headers, cached per post for 15 minutes, with 60-second failure caching and actionable 401/429 messages.
- **WordPress 6.9+ Abilities API and MCP-Ready**: Registers `anchorgenius/inspect-post`, `anchorgenius/propose-link-draft`, and `anchorgenius/propose-meta-draft` with `meta.mcp.public = true` automatically when `wp_register_ability()` is available.
- **Classic Editor, Multisite, and Builder Safety**: Supports `wpautop`-stripped Classic Editor plain-text paragraphs, preserves untouched iframes and SVGs on Multisite during verified Apply, checks post locks, refuses Elementor and Beaver Builder layouts for content patching (`unsupported_builder`), and refuses SEO meta staging when no supported SEO plugin is active (`seo_plugin_unsupported`).

## Security Model

- **Least privilege**: Bearer tokens never grant administrator capabilities, plugin installation, user management, or post deletion. Access is strictly limited to published, non-password-protected posts on allowed post types, authorized through a bound WordPress service user with `edit_post` permission.
- **HTTPS-only transport**: REST bearer auth requires `is_ssl()` (opt-in `anchorgenius_bridge_allow_insecure_http` filter for local development only), Connect handshakes, editor insights, and publish webhooks enforce `https://` over `wp_safe_remote_post()`, and all Bridge REST responses send `Cache-Control: no-store`.
- **Fail-closed prose patching**: Links are inserted, updated, or removed only when `before_excerpt` occurs exactly once in plain prose inside `core/paragraph` or `core/list-item` blocks, balanced `<p>` and `<li>` Classic Editor HTML, or `wpautop`-stripped Classic Editor plain-text paragraphs. Gutenberg block JSON comments, shortcodes, headings, code blocks, raw HTML blocks, image-only links, and Elementor or Beaver Builder posts are refused.
- **Draft-first workflow with safe Apply**: Every proposed link edit creates an idempotent linked WordPress Draft copy (`_anchorgenius_source_post_id` set to the original post, authored by the original post author). Direct publishing of the draft copy is blocked via `wp_insert_post_data` so duplicate URLs are never created. Editors review the diff in the **SEO Proposals** inbox or post meta box and click **Apply to Original Post**, which checks post locks (`post_locked`) and human edits (`source_modified_conflict`), verifies exact single-excerpt substitution (preserving untouched iframes/SVGs on Multisite), composes sequential AnchorGenius drafts cleanly, saves a normal WordPress revision, deletes the draft copy, and sends a signed v2 publish webhook.
- **SEO template variable refusal and conflict checks**: Meta title and description staging requires a supported SEO plugin (Yoast SEO, Rank Math, SEOPress, or The SEO Framework), refuses template variables (`%%title%%`, `%sep%`, etc.), detects human edits to live SEO fields before applying, clears post caches, and fires `anchorgenius_bridge_seo_meta_applied`.

## Authentication

Send the generated token over HTTPS on every Bridge REST request using `X-Bridge-Token` (recommended when JWT REST plugins intercept `Authorization`) or the standard Bearer header:

```http
X-Bridge-Token: agb_your_token_here
```

```http
Authorization: Bearer agb_your_token_here
```

## REST API (`anchorgenius/v1`, protocol v2.0)

### `GET /wp-json/anchorgenius/v1/health`

Returns `protocol_version: "2.0"`, `cms: "wordpress"`, `plugin_version`, `wp_version`, `php_version`, `seo_plugin`, `draft_strategy: "linked_draft"`, `supported_post_types`, `abilities_api_available`, and the full `capabilities` matrix (`retrieve`, `link_insert`, `link_update`, `link_remove`, `rel_update`, `meta_stage`, `meta_apply`, `revision_guard`, `publish_webhook`).

### `GET /wp-json/anchorgenius/v1/resolve?url=<permalink>`

Resolves a live URL via `url_to_postid()` and returns `document_id`, `post_id`, `post_type`, `status`, `revision` (`sha256:...`), `content_format`, `seo_plugin`, `title`, `meta_description`, `seo`, `permalink`, and `has_blocks`.

### `GET /wp-json/anchorgenius/v1/document?url=<permalink>`

Returns the published post's `document_id`, `revision`, `content_format`, `seo`, bounded prose `blocks`, and extracted `links` (with stable `link_id`, `href`, `anchor_text`, `rel`, `context_excerpt`, and `editable`).

### `POST /wp-json/anchorgenius/v1/drafts/link`

Runs the fail-closed block patcher and creates (or idempotently reuses by `patch_id`) a linked WordPress Draft. Supports `operation: "insert" | "update" | "remove"` and optimistic concurrency via `expected_revision` (required for `update` and `remove`; returns HTTP `409` `revision_conflict` if stale).

### `POST /wp-json/anchorgenius/v1/drafts/meta`

Stages literal SEO title and meta description values for Yoast SEO, Rank Math, SEOPress, or The SEO Framework. Editors apply staged values via **Apply Staged SEO Meta** in wp-admin.

### `GET /wp-json/anchorgenius/v1/admin/insights?post_id=<id>&refresh=<bool>`

Logged-in wp-admin endpoint only (`is_user_logged_in() && current_user_can('edit_post', $post_id)`). Never accessible via bearer tokens or anonymous callers. Fetches (or serves from 15-minute transient cache) signed Search Console and internal link insights for Gutenberg.

## WordPress Abilities API (WP 6.9+)

When `wp_register_ability()` is available, the plugin registers:

- `anchorgenius/inspect-post`
- `anchorgenius/propose-link-draft`
- `anchorgenius/propose-meta-draft`

## Publish Webhook (v2 HMAC)

When an editor applies a draft or staged SEO metadata (or publishes an allowed post), the plugin sends a non-blocking HTTPS POST via `wp_safe_remote_post` with replay-protected v2 signature headers computed over `"{integration_id}.{timestamp}.{delivery_id}.{raw_body}"`:

```http
X-Webhook-Version: 2
X-Webhook-Timestamp: 1765224000
X-Webhook-Delivery: 550e8400-e29b-41d4-a716-446655440000
X-Webhook-Signature: sha256=<hex_digest>
```

## Running Tests & Example Verification

```bash
php tests/BlockPatcherTest.php
php example/verify-bridge.php
```
