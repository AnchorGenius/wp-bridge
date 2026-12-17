# AnchorGenius Bridge for WordPress (v2.0.0)

AnchorGenius Bridge is an open-source, zero-dependency WordPress plugin licensed under MIT. It lets AnchorGenius inspect published content, propose fail-closed internal link edits (insert, update, or remove) and SEO metadata drafts safely without administrator access, and let editors apply approved changes back to the original post in wp-admin.

## Requirements

- WordPress 6.4 or newer
- PHP 8.1 or newer
- Optional: WordPress 6.9+ Abilities API (or the official Abilities API plugin and Automattic MCP Adapter)

## Installation

1. Copy the `anchorgenius-bridge` folder into `wp-content/plugins/`.
2. Activate **AnchorGenius Bridge** in the WordPress Plugins screen.
3. Open **Settings -> AnchorGenius Bridge**.
4. Click **Generate Bearer Token** and copy the token once. WordPress stores only a salted password hash (`wp_hash_password`) and keyed SHA-256 digest (`hash_equals` constant-time check).
5. Choose which public post types AnchorGenius may inspect and draft (defaults to `post` and `page`).
6. Enter your AnchorGenius **Integration ID**, set **Webhook URL** to `https://anchorgenius.com/api/v1/webhooks/wordpress/<integration_id>`, and generate or paste the **Webhook HMAC Secret**.

See [`example/README.md`](./example/README.md) for a runnable Docker Compose setup and local verification script.

## Security Model

- **Least privilege**: Bearer tokens never grant administrator capabilities, plugin installation, user management, or post deletion. Access is strictly limited to published, non-password-protected posts on allowed post types, authorized through a bound WordPress service user with `edit_post` permission.
- **HTTPS-only transport**: REST bearer auth requires `is_ssl()` (opt-in `anchorgenius_bridge_allow_insecure_http` filter for local development only), and publish webhooks require `https://` sent through WordPress's SSRF-protected `wp_safe_remote_post()`.
- **Fail-closed prose patching**: Links are inserted, updated, or removed only when `before_excerpt` occurs exactly once in plain prose inside `core/paragraph` or `core/list-item` blocks (or balanced `<p>` and `<li>` tags in Classic Editor HTML, including nested lists). Gutenberg block JSON comments, shortcodes, headings, code blocks, raw HTML blocks, and image-only links are refused.
- **Draft-first workflow with safe Apply**: Every proposed link edit creates an idempotent linked WordPress Draft copy (`_anchorgenius_source_post_id` set to the original post). Direct publishing of the draft copy is blocked via `wp_insert_post_data` so duplicate URLs are never created. Editors review the diff in the **AnchorGenius SEO Proposal** box and click **Apply to Original Post**, which checks for human edits (`source_modified_conflict`), composes sequential AnchorGenius drafts cleanly, saves a normal WordPress revision, deletes the draft copy, and sends a signed v2 publish webhook.
- **SEO template variable refusal**: Meta title and description staging refuses Yoast/Rank Math/SEOPress template variables (`%%title%%`, `%sep%`, etc.) so only literal text is staged and applied.

## Authentication

Send the generated token over HTTPS on every REST request using the standard Bearer header:

```http
Authorization: Bearer agb_your_token_here
```

## REST API (`anchorgenius/v1`, protocol v2.0)

### `GET /wp-json/anchorgenius/v1/health`

Returns `protocol_version: "2.0"`, `cms: "wordpress"`, `plugin_version`, `wp_version`, `php_version`, `seo_plugin`, `draft_strategy: "linked_draft"`, `supported_post_types`, `abilities_api_available`, and the full `capabilities` matrix (`retrieve`, `link_insert`, `link_update`, `link_remove`, `rel_update`, `meta_stage`, `meta_apply`, `revision_guard`, `publish_webhook`).

### `GET /wp-json/anchorgenius/v1/resolve?url=<permalink>`

Resolves a live URL via `url_to_postid()` and returns `document_id`, `post_id`, `post_type`, `status`, `revision` (`sha256:...`), `content_format`, `seo_plugin`, `title`, `meta_description`, `seo`, `permalink`, and `has_blocks`.

### `GET /wp-json/anchorgenius/v1/document?url=<permalink>`

Returns the published post's `document_id`, `revision`, `content_format`, `seo`, bounded prose `blocks`, and extracted `links` (with stable `link_id`, `href`, `anchor`, `rel`, `excerpt`, and `editable`).

### `POST /wp-json/anchorgenius/v1/drafts/link`

Runs the fail-closed block patcher and creates (or idempotently reuses by `patch_id`) a linked WordPress Draft. Supports `operation: "insert" | "update" | "remove"` and optimistic concurrency via `expected_revision` (required for `update` and `remove`; returns HTTP `409` `revision_conflict` if stale).

### `POST /wp-json/anchorgenius/v1/drafts/meta`

Stages literal SEO title and meta description values for Yoast SEO, Rank Math, SEOPress, or The SEO Framework. Editors apply staged values via the **Apply Staged SEO Meta** button in wp-admin.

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
