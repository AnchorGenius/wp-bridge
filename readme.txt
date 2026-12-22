=== AnchorGenius Bridge ===
Contributors: altanbln
Tags: seo, internal links, search console, abilities api, webhooks
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.1.1
License: MIT
License URI: https://opensource.org/licenses/MIT

SEO Proposals Inbox, one-click Connect, in-editor Search Console insights, Abilities API, and safe internal link drafts for AnchorGenius.

== Description ==

AnchorGenius Bridge is an open-source, zero-dependency WordPress plugin that connects your WordPress site to [AnchorGenius](https://anchorgenius.com) without granting administrator access.

Review every staged internal link and SEO metadata proposal from a single wp-admin inbox, view on-demand Google Search Console and internal link insights directly inside Gutenberg or Classic Editor, connect in one click over HTTPS, and expose least-privilege WordPress 6.9+ Abilities for MCP-ready editorial workflows.

= Key Features =

* **Central SEO Proposals Inbox and Posts List Column**: Open **AnchorGenius -> SEO Proposals** in wp-admin to review every pending internal link draft (`insert`, `update`, or `remove`) and staged SEO title or description across all allowed post types, with 25-per-page pagination. Link drafts show their before/after excerpt diff, staged SEO metadata shows current vs proposed values, and both display an upfront conflict badge if a human edited the original post. Apply or dismiss proposals in one click with per-post nonce and `edit_post` permission checks. A lightweight **SEO Proposals** column in Posts and Pages lists shows pending badges at a glance.
* **One-Click Connect to AnchorGenius**: Connect directly from **AnchorGenius -> Settings** (or the **Settings** link on the Plugins screen) without copying keys by hand. The plugin uses a single-use, user-bound state token, puts zero secrets in browser URLs, exchanges credentials over a server-to-server HTTPS backchannel, rolls back automatically if the handshake fails, and includes a built-in **Test Connection** check. Manual token and webhook configuration stays available under an advanced disclosure section.
* **In-Editor Search Console and Internal Link Insights**: View 28-day Google Search Console clicks, impressions, CTR, average position, top queries, competing-page alerts, and incoming/outgoing internal link suggestions right inside the Gutenberg document sidebar or Classic Editor meta box. Requests run only when connected and enabled, are signed with v2 HMAC-SHA256 headers, and are cached per post for 15 minutes.
* **WordPress 6.9+ Abilities API and MCP-Ready**: Automatically registers `anchorgenius/inspect-post`, `anchorgenius/propose-link-draft`, and `anchorgenius/propose-meta-draft` under the `anchorgenius` category whenever `wp_register_ability()` is available, enabling safe draft-only integrations with the WordPress Abilities API and MCP adapters.

= Security and Editorial Control =

* **Least-privilege bearer authentication**: Scoped bearer tokens are stored only as salted password hashes (`wp_hash_password`) and keyed SHA-256 digests (`hash_equals`). Accepts `X-Bridge-Token` (compatible with JWT REST plugins) or `Authorization: Bearer`. Tokens never grant administrator access, plugin management, user management, or post deletion.
* **HTTPS-only transport**: REST bearer endpoints require `is_ssl()` (with an explicit opt-in filter for local development). Connect handshakes, editor insights, and publish webhooks enforce `https://` over `wp_safe_remote_post()`. Authenticated REST responses emit `Cache-Control: no-store`.
* **Draft-first workflow with conflict protection**: Link proposals create idempotent linked WordPress Draft copies (`_anchorgenius_source_post_id`) owned by the original post author so Authors can review and apply drafts for their own posts. Direct publishing of the draft copy is blocked via `wp_insert_post_data` so duplicate URLs are never created. Applying a draft checks for post locks and human edits (`source_modified_conflict`), verifies exact single-excerpt substitution (preserving unrelated iframes and SVGs on Multisite), composes sequential AnchorGenius drafts safely, saves a normal WordPress revision, deletes the draft copy, and sends a signed publish webhook.
* **Fail-closed prose patching**: Edits apply only when the target excerpt occurs once inside eligible `core/paragraph` or `core/list-item` Gutenberg blocks, or Classic Editor paragraphs (both `<p>`/`<li>` markup and `wpautop`-stripped plain-text paragraphs). Headings, shortcodes, code blocks, raw HTML blocks, block JSON attributes, image-only links, and Elementor or Beaver Builder layouts are never modified.
* **SEO template variable refusal and conflict checks**: Staged SEO titles and descriptions require a supported SEO plugin (Yoast SEO, Rank Math, SEOPress, or The SEO Framework), reject plugin template variables (`%%title%%`, `%sep%`, and similar placeholders), detect human edits to live SEO fields before applying, and clear post caches on apply.

= Source Code =

The MIT-licensed source code, plain unminified JavaScript, and standalone test suite live on GitHub at [AnchorGenius/wp-bridge](https://github.com/AnchorGenius/wp-bridge).

== External Services ==

This plugin optionally connects to the **AnchorGenius** service (`https://anchorgenius.com`). Zero external requests are made on plugin activation, during normal frontend browsing, or before an administrator explicitly connects or configures the plugin.

Three optional outbound HTTPS interactions exist, all sent via WordPress's SSRF-protected `wp_safe_remote_post()`:

1. **One-Click Connect Handshake** (`https://anchorgenius.com/integrations/wordpress/connect` and `https://anchorgenius.com/api/v1/integrations/wordpress/handshake`):
   * **When data is sent**: Only when an administrator clicks **Connect to AnchorGenius** (or **Reconnect**) on the settings screen and confirms the connection in AnchorGenius.
   * **What data is sent**: The redirect sends your public `site_url`, `rest_url`, `return_url`, a single-use `state` nonce, and `plugin_version` (zero secrets in the URL). After you approve the connection, WordPress sends a server-to-server HTTPS POST containing the one-time `code`, `state`, `site_url`, `rest_url`, freshly generated scoped `bearer_token`, `webhook_secret`, and `plugin_version`. If the handshake fails, newly generated local credentials are revoked immediately.

2. **On-Demand In-Editor Search Console and Internal Link Insights** (`https://anchorgenius.com/api/v1/integrations/wordpress/<integration_id>/page-insights`):
   * **When data is sent**: Only when the plugin is connected with an Integration ID and HMAC secret, **In-Editor Search Insights** is enabled in settings, and a logged-in editor with `edit_post` permission opens an eligible published post in Gutenberg (or clicks **Load Search Insights** / **Refresh Insights** in Classic Editor). Results are cached per post in a WordPress transient for 15 minutes.
   * **What data is sent**: An HMAC-SHA256 signed JSON POST containing only the published post's public permalink `url`. No unpublished drafts, private posts, passwords, or user data are transmitted.

3. **Signed Publish Webhooks** (`https://anchorgenius.com/api/v1/webhooks/wordpress/<integration_id>`):
   * **When data is sent**: Only when a Webhook URL and HMAC secret are configured and an editor clicks **Apply to Original Post**, clicks **Apply Staged SEO Meta**, or publishes a new post of an allowed public post type.
   * **What data is sent**: A non-blocking, HMAC-SHA256 signed JSON POST containing the `event` name (`post_published`), `post_id`, `document_id`, public permalink `url`, content SHA-256 `revision` hash, `modified_gmt` timestamp, and optional `patch_id`. No user passwords, emails, or private drafts are transmitted.

* **Service policies**: Review the AnchorGenius [Terms of Service](https://anchorgenius.com/terms), [Privacy Policy](https://anchorgenius.com/privacy), and [Support](https://anchorgenius.com/support).

== Installation ==

1. Upload the `anchorgenius-bridge` folder to `/wp-content/plugins/` or install the plugin ZIP through **Plugins -> Add New Plugin -> Upload Plugin**.
2. Activate **AnchorGenius Bridge** on the **Plugins** screen.
3. Open **AnchorGenius -> Settings** (or click **Settings** beside AnchorGenius Bridge on the **Plugins** screen).
4. Click **Connect to AnchorGenius** and follow the guided HTTPS handshake (you can sign in or create a free AnchorGenius account during connection).
5. Optional: expand **Manual configuration (advanced)** if you prefer to generate a bearer token, select allowed public post types, toggle in-editor Search Insights, or configure the Integration ID and Webhook HMAC secret manually.
6. Open **AnchorGenius -> SEO Proposals** to review, apply, or dismiss incoming internal link drafts and staged SEO metadata.

== Frequently Asked Questions ==

= Does AnchorGenius Bridge ever edit live posts automatically? =

No. Every internal link proposal creates a separate linked WordPress Draft copy, and every SEO title or meta description proposal is stored as staged metadata. Live published posts change only when a logged-in editor with `edit_post` permission reviews the diff in wp-admin (in the **SEO Proposals** inbox or on the post editor screen) and clicks **Apply to Original Post** or **Apply Staged SEO Meta**.

= What happens if an editor edits the original post before applying a draft? =

Both the **SEO Proposals** inbox and the apply action compare the live post's SHA-256 content revision against the revision captured when the draft was created. If a human edited the live post in the meantime, the inbox displays a **Conflict: Original Edited** badge upfront and the plugin refuses to overwrite newer edits (`source_modified_conflict`).

= Can someone accidentally publish the linked draft copy and create a duplicate URL? =

No. The plugin hooks `wp_insert_post_data` to keep linked AnchorGenius draft copies in `draft` status until an editor applies or dismisses them.

= How does WordPress 6.9+ Abilities API and MCP support work? =

When `wp_register_ability()` is available (WordPress 6.9+ or the official Abilities API plugin), AnchorGenius Bridge registers three least-privilege abilities (`anchorgenius/inspect-post`, `anchorgenius/propose-link-draft`, and `anchorgenius/propose-meta-draft`) with strict JSON schemas and per-post `edit_post` capability checks so compatible MCP adapters can inspect posts and stage reviewable drafts safely.

= Which SEO plugins are supported for meta title and description staging? =

AnchorGenius Bridge automatically detects and supports Yoast SEO, Rank Math, SEOPress, and The SEO Framework.

= Does this plugin work with Classic Editor as well as Gutenberg? =

Yes. Prose patching supports Gutenberg blocks (`core/paragraph` and `core/list-item`), Classic Editor HTML (`<p>` and `<li>`, including nested lists), and `wpautop`-stripped Classic Editor plain-text paragraphs separated by blank lines. Visual page builders such as Elementor and Beaver Builder are detected and refused for content patching so builder layout data is never corrupted (SEO metadata staging remains supported on those pages). In-editor Search Console and internal link insights render in the Gutenberg document sidebar and in a dedicated Classic Editor meta box.

= Does this plugin make any external calls before I connect or configure it? =

No. REST endpoints stay locked until you connect or generate a bearer token, editor insights stay inactive until enabled and configured, and no outbound webhooks are sent until a webhook URL and HMAC secret are saved.

== Changelog ==

= 2.1.1 =
* Added full support for `wpautop`-stripped Classic Editor plain-text paragraphs separated by blank lines (preserving inline formatting while keeping headings, shortcodes, and comments protected).
* Added Elementor and Beaver Builder detection that refuses content inspection and link patching with HTTP 422 (`unsupported_builder`) to protect builder layout metadata while keeping SEO metadata staging available.
* Refused SEO metadata staging and apply with `seo_plugin_unsupported` when no supported SEO plugin is active (and reported accurate `meta_stage`/`meta_apply` capabilities in `/health`, with a `anchorgenius_bridge_detected_seo_plugin` filter).
* Hardened wp-admin Apply with Multisite KSES-safe verified single-excerpt saves (preserving untouched iframes and SVGs), post-lock checks (`post_locked`), and post-save revision hashing.
* Added `X-Bridge-Token` authentication header support (compatible with JWT REST plugins) and a **Test Connection** action on **AnchorGenius -> Settings**.
* Added SEO metadata human-edit conflict detection (`source_modified_conflict`) with Current vs Proposed comparisons in the Proposals Inbox and post review meta box, active-only patch ID webhook emission, post cache clearing, and the `anchorgenius_bridge_seo_meta_applied` hook.
* Inherited original `post_author` on linked draft copies, eliminated N+1 source post queries in the Proposals Inbox via batched `post__in` loading, and added 25-per-page pagination.
* Hardened one-click Connect (60-minute state TTL, HTTPS check before start, preserved insights opt-out on Reconnect, URL-encoded `rest_url` query args), added `meta.mcp.public = true` on registered Abilities, added `Cache-Control: no-store` on all REST responses, added 60-second failure caching with distinct 401/429 messages for editor insights, updated `uninstall.php` for Multisite and linked draft trash cleanup, and consolidated Settings to **AnchorGenius -> Settings** with a Plugins screen shortcut.
* Fixed `data-href`/`data-rel` attribute boundary matching and `$1` URL backreference safety when rewriting links, CPT retry deduplication, and Gutenberg published-status detection in `editor-insights.js`.

= 2.1.0 =
* Added central **AnchorGenius -> SEO Proposals** wp-admin inbox listing pending linked SEO draft copies (with before/after diff, upfront human-edit conflict badge, one-click Apply to Original, and Dismiss Draft) and pending staged SEO metadata (with Apply Staged SEO Meta and Dismiss Staged Meta).
* Added lightweight **SEO Proposals** column across allowed post types in wp-admin Posts and Pages lists.
* Added one-click **Connect to AnchorGenius** HTTPS handshake with single-use user-bound state verification, zero secrets in redirect URLs, automatic credential rollback on failure, and Disconnect/Reconnect controls while preserving manual configuration under an advanced panel.
* Added on-demand in-editor Google Search Console and internal link insights for Gutenberg (vanilla JS document sidebar) and Classic Editor (cached meta box with click-to-load/refresh), backed by a strict logged-in `edit_post` REST endpoint (`/anchorgenius/v1/admin/insights`) and 15-minute per-post transient caching.
* Updated `uninstall.php` to clean up all new connection and insights options cleanly.

= 2.0.0 =
* Added Bridge Protocol v2.0 document inspection (`/anchorgenius/v1/document`), link update (`update`), and link removal (`remove`) with optimistic concurrency (`expected_revision`) and idempotent `patch_id` handling.
* Added wp-admin **AnchorGenius SEO Proposal** review meta box with one-click **Apply to Original Post** and **Apply Staged SEO Meta** actions, human-edit conflict detection, sequential draft composition, and direct-publish blocking for linked draft copies.
* Added WordPress 6.9+ Abilities API registrations (`anchorgenius/inspect-post`, `anchorgenius/propose-link-draft`, `anchorgenius/propose-meta-draft`).
* Added v2 HMAC-SHA256 publish webhooks bound to `integration_id` over `wp_safe_remote_post()`.
* Added SEO template variable refusal for Yoast SEO, Rank Math, SEOPress, and The SEO Framework.

= 1.0.0 =
* Initial release with scoped bearer authentication, `/health`, `/resolve`, `/drafts/link`, and `/drafts/meta` endpoints, and Gutenberg/Classic prose link insertion.

== Upgrade Notice ==

= 2.1.1 =
Hardens Classic Editor plain-text paragraph patching, Elementor/Beaver Builder and SEO-plugin safety checks, Multisite KSES-safe Apply, JWT plugin compatibility (`X-Bridge-Token`), SEO metadata conflict detection, Proposals Inbox pagination, and Multisite uninstall cleanup.

= 2.1.0 =
Adds the central SEO Proposals Inbox, Posts list column badges, one-click Connect to AnchorGenius, and on-demand in-editor Search Console and internal link insights. Existing manual token and webhook setups continue working without changes.
