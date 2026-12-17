# WordPress Bridge Example Setup

This folder gives you a working WordPress setup with the AnchorGenius Bridge v2.0.0 plugin mounted directly.

## 1. Start WordPress locally

```bash
docker compose up -d
```

Open `http://127.0.0.1:8085/wp-admin/`, finish the WordPress installer, and activate **AnchorGenius Bridge** under **Plugins**.

> In production, always serve WordPress over HTTPS. For local HTTP testing only, add a mu-plugin with `add_filter('anchorgenius_bridge_allow_insecure_http', '__return_true');`.

## 2. Generate credentials in WordPress

1. Open **Settings -> AnchorGenius Bridge**.
2. Click **Generate Bearer Token** and copy the `agb_...` token.
3. Click **Generate Random Webhook Secret** and copy the secret.
4. Select the post types AnchorGenius may inspect and draft (for example `post` and `page`).
5. Save your AnchorGenius **Integration ID** and set **Webhook URL** to `https://anchorgenius.com/api/v1/webhooks/wordpress/<integration_id>`.

## 3. Connect the integration in AnchorGenius

Save the bridge credentials to a temporary file so the token stays out of your shell history:

```bash
cat <<'EOF' > /tmp/wp-creds.json
{"token":"agb_your_token_here"}
EOF

php artisan integrations:create "$ANCHORGENIUS_WEBSITE_ID" \
  --driver=wordpress_bridge \
  --label="WordPress Production" \
  --config='{"base_url":"https://your-wordpress-site.example"}' \
  --credentials-file=/tmp/wp-creds.json \
  --webhook-secret-file=/tmp/wp-webhook-secret.txt

rm -f /tmp/wp-creds.json /tmp/wp-webhook-secret.txt
```

Probe capabilities:

```bash
php artisan integrations:probe "$ANCHORGENIUS_WEBSITE_ID" "$INTEGRATION_ID"
```

## 4. End-to-end link and SEO workflow

1. Inspect the published post and copy its `revision` and `link_id`:
   ```bash
   php artisan pages:cms-document "$ANCHORGENIUS_WEBSITE_ID" "$PAGE_ID"
   ```
2. Preview a link insert, update, or removal with `--dry-run`:
   ```bash
   php artisan patches:propose "$ANCHORGENIUS_WEBSITE_ID" \
     --kind=link_update \
     --source-page="$PAGE_ID" \
     --expected-revision="sha256:..." \
     --before="Read our coffee grinder guide before brewing." \
     --existing-href="/old-grinders" \
     --target-url="/buy/coffee-grinders" \
     --new-anchor="burr grinder guide" \
     --dry-run
   ```
3. Remove `--dry-run` to save the proposal, then open the linked WordPress draft:
   ```bash
   php artisan patches:open "$ANCHORGENIUS_WEBSITE_ID" "$PATCH_ID"
   ```
4. Open the returned `external_url` in wp-admin. Review the diff inside the **AnchorGenius SEO Proposal** box and click **Apply to Original Post**.
   - Direct publishing on the draft copy is blocked so duplicate URLs are never created.
   - WordPress saves a normal post revision, deletes the draft copy, and sends a signed v2 publish webhook back to AnchorGenius.
5. Verify after the post is crawled:
   ```bash
   php artisan patches:verify "$ANCHORGENIUS_WEBSITE_ID" "$PATCH_ID" --refetch
   ```

## 5. Run the offline verification script

Test the complete bridge v2 lifecycle locally without Docker:

```bash
php verify-bridge.php
```
