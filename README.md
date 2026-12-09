# AnchorGenius Bridge for WordPress

AnchorGenius Bridge is an open-source, zero-dependency WordPress plugin licensed under MIT. It lets AnchorGenius propose internal link and SEO metadata drafts safely without administrator access and without overwriting live content.

## Requirements

- WordPress 6.4 or newer
- PHP 8.1 or newer
- Optional: WordPress 6.9+ Abilities API (or the official Abilities API plugin and Automattic MCP Adapter)

## Installation

1. Download a release or clone this repository into `wp-content/plugins/anchorgenius-bridge/`.
2. Activate **AnchorGenius Bridge** in the WordPress Plugins screen.
3. Open **Settings -> AnchorGenius Bridge**.
4. Click **Generate Bearer Token** and copy the token once. WordPress stores only a salted password hash (`wp_hash_password`) and keyed SHA-256 digest (`hash_equals` constant-time check).
5. Choose which public post types AnchorGenius may draft revisions for (defaults to `post` and `page`).
6. Optional: configure your AnchorGenius webhook URL and HMAC secret so AnchorGenius is notified when editors publish approved drafts.

## Security Model

- **Least privilege**: Bearer tokens never grant administrator capabilities, plugin installation, user management, or post deletion. Access is strictly limited to published, non-password-protected posts on allowed post types, authorized through a bound WordPress service user with `edit_post` permission.
- **HTTPS-only transport**: REST bearer auth requires `is_ssl()` (opt-in `anchorgenius_bridge_allow_insecure_http` filter for local development only), and publish webhooks require `https://` sent through WordPress's SSRF-protected `wp_safe_remote_post()`.
- **Fail-closed prose patching**: Links are inserted only when `before_excerpt` occurs exactly once in plain prose inside `core/paragraph` or `core/list-item` blocks (or balanced `<p>` and `<li>` tags in Classic Editor HTML, including nested lists). Gutenberg block JSON comments, shortcodes, headings, code blocks, raw HTML blocks, and existing `<a>` tags are never modified.
- **Draft-first workflow**: Every proposed link creates a linked WordPress Draft copy (`_anchorgenius_source_post_id` set to the original post) while preserving existing published block markup without KSES corruption.
- **Isolated fixed-window rate limiting and audit trail**: Failed authentication attempts and valid authenticated traffic use separate fixed-window rate-limit buckets, and every draft action is logged in post meta `_anchorgenius_last_draft` without storing secrets.

## Authentication

Send the generated token over HTTPS on every REST request using the standard Bearer header:

```http
Authorization: Bearer agb_your_token_here
```

## REST API (`anchorgenius/v1`)

### `GET /wp-json/anchorgenius/v1/health`

Returns plugin version, WordPress version, PHP version, active SEO plugin, supported post types, and whether the WordPress Abilities API is available.

### `GET /wp-json/anchorgenius/v1/resolve?url=<permalink>`

Resolves a live URL via `url_to_postid()` and returns `post_id`, `post_type`, `status`, `seo_plugin`, `title`, `meta_description`, `permalink`, and `has_blocks`.

### `POST /wp-json/anchorgenius/v1/drafts/link`

Runs the fail-closed block patcher and creates a linked WordPress Draft.

Request body:

```json
{
  "post_id": 42,
  "before_excerpt": "Read our practical internal linking checklist before updating navigation.",
  "anchor_text": "internal linking checklist",
  "target_url": "https://example.com/internal-linking-checklist/",
  "rel": "noopener",
  "patch_id": "patch_01"
}
```

Returns HTTP `201` with `draft_id`, `draft_post_id`, `parent_post_id`, `edit_url`, `preview_url`, `before_excerpt`, `after_excerpt`, `block_index`, and `diff`.

Structured fail-closed error codes (HTTP `422`):

- `excerpt_not_found`: excerpt was not found in eligible prose
- `excerpt_ambiguous`: excerpt matched more than once in eligible prose
- `anchor_already_linked`: anchor or excerpt overlaps an existing `<a>` tag
- `unsupported_block`: excerpt appeared only in a heading, code block, HTML block, or shortcode
- `invalid_target_url`: target URL failed scheme validation

### `POST /wp-json/anchorgenius/v1/drafts/meta`

Stages sanitized SEO title and meta description values for the active SEO plugin:

- Yoast SEO (`_yoast_wpseo_title`, `_yoast_wpseo_metadesc`)
- Rank Math (`rank_math_title`, `rank_math_description`)
- SEOPress (`_seopress_titles_title`, `_seopress_titles_desc`)
- The SEO Framework (`_genesis_title`, `_genesis_description`)

Live published SEO metadata is never overwritten directly. Values are written to a linked draft post (when `draft_post_id` is provided) and staged in `_anchorgenius_staged_meta` for editorial review.

## WordPress Abilities API and MCP Compatibility

When `wp_register_ability()` is available (WordPress 6.9+ or the Abilities API plugin), AnchorGenius Bridge automatically hooks `wp_abilities_api_init` and registers:

- `anchorgenius/propose-link-draft`
- `anchorgenius/propose-meta-draft`

Both abilities define strict JSON input and output schemas, delegate to the same `AnchorGenius_Bridge_Block_Patcher` and `AnchorGenius_Bridge_Seo_Meta` classes, and work directly with Automattic's `mcp-adapter`. On WordPress 6.4 through 6.8, the hook stays cleanly guarded with zero fatal errors.

## Publish Webhook

When an allowed post transitions to `publish` (or an approved AnchorGenius draft is published), the plugin sends a non-blocking HTTP POST (`timeout: 5`, `blocking: false`) to your configured AnchorGenius webhook URL:

```json
{
  "event": "post_published",
  "post_id": 42,
  "url": "https://example.com/guide/",
  "modified_gmt": "2026-12-08 20:00:00",
  "patch_id": "patch_01"
}
```

Requests include replay-protected timestamp, delivery ID, and HMAC-SHA256 signature headers computed over `"{timestamp}.{delivery_id}.{raw_body}"`:

```http
X-Webhook-Timestamp: 1765224000
X-Webhook-Delivery: 550e8400-e29b-41d4-a716-446655440000
X-Webhook-Signature: sha256=<hex_digest>
```

## Running Unit Tests

Run the standalone PHP unit test suite with no WordPress installation required:

```bash
php tests/BlockPatcherTest.php
```

## License and Brand Notice

The source code is licensed under the [MIT License](LICENSE), Copyright (c) 2026 SPARQ VENTURES UG (haftungsbeschränkt) (AnchorGenius).

The MIT License applies solely to the source code. It does not grant any right or license to use the **AnchorGenius** name, logos, domains, or trademarks, all of which remain the exclusive property of **SPARQ VENTURES UG (haftungsbeschränkt)**. See [TRADEMARKS.md](TRADEMARKS.md) for details.
