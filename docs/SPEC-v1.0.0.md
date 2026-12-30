# RadianceLux Article Publisher for X: v1.0.0 Engineering Spec

> **Note (v1.1.4+):** Shipped identity is **RadianceLux Article Publisher for X** — slug / folder / main file `radiancelux-article-publisher-for-x` / `radiancelux-article-publisher-for-x.php`, text domain `radiancelux-article-publisher-for-x`. Internal `WPXA\` prefix, hooks, and option keys below are unchanged.

Grounded in the X API v2 Articles OpenAPI (X API v2.175, docs updated 2026-12-22) and `radiancelux/kh-author-suite` at `main` 436f278 plus open PR #5 (v1.1.0, hierarchical stories).

## 1. Identity and packaging

| Item | Value |
| --- | --- |
| Plugin slug / folder / main file | `radiancelux-article-publisher-for-x` / `radiancelux-article-publisher-for-x.php` (was `x-articles-publisher` in v1.1.0–1.1.3) |
| Text domain | `radiancelux-article-publisher-for-x` |
| PHP namespace | `WPXA\` (classes under `includes/`) |
| Prefix (functions, options, meta, hooks, handles) | `wpxa_` / `_wpxa_` for protected meta |
| License | GPL-2.0-or-later |
| Requires at least | 6.4 |
| Requires PHP | 8.0 |
| Version | 1.0.0 |

Plugin header fields: `Plugin Name`, `Description`, `Version`, `Requires at least`, `Requires PHP`, `Author`, `License: GPL-2.0-or-later`, `License URI`, `Text Domain`.

`readme.txt`: WordPress.org format (`=== RadianceLux Article Publisher for X ===`, Contributors, Tags, Requires at least, Tested up to, Requires PHP, Stable tag, License, License URI; sections Description, Installation, Frequently Asked Questions, Screenshots, Changelog, Upgrade Notice). Must state that the plugin talks to the X API (third-party service) and list what data is sent.

Distribution rules:
- The release zip contains only runtime files: main file, `includes/`, `assets/`, `blocks/` build output, `languages/`, `LICENSE`, `readme.txt`. No `vendor/` runtime dependencies, no `node_modules`, no tests, no Playground/E2E tooling.
- Editor sidebar JS is plain ES5/ESNext-free script using `wp.*` globals (`wp.plugins`, `wp.editPost`, `wp.components`, `wp.data`, `wp.element`) so no JS build step is required. Blocks may be registered server-side with a small no-build script.
- Direct access guard `if ( ! defined( 'ABSPATH' ) ) { exit; }` in every PHP file.
- Every admin action: capability check (`manage_options` for settings, `edit_post` for per-post actions) and nonce verification. Sanitize on input, escape on output (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`).
- Uninstall removes options, transients and post meta (`uninstall.php`).

## 2. X API contract (exact)

### 2.1 OAuth 2.0 Authorization Code with PKCE
- Authorize: `https://x.com/i/oauth2/authorize?response_type=code&client_id=...&redirect_uri=...&scope=...&state=...&code_challenge=...&code_challenge_method=S256`
- Token: `POST https://api.x.com/2/oauth2/token` (`application/x-www-form-urlencoded`), `grant_type=authorization_code` with `code_verifier`, or `grant_type=refresh_token` with `refresh_token`.
- Confidential clients (X app has a Client Secret) authenticate to the token endpoint with HTTP Basic `client_id:client_secret`; public clients send `client_id` in the body. Support both.
- Scopes requested: `tweet.read tweet.write users.read media offline.access`. `offline.access` is required to get a refresh token; without it access tokens last 2 hours. `media` is required by the media upload endpoints (replaces deprecated `media.write`).
- Redirect URI: `admin_url( 'admin-post.php?action=wpxa_oauth_callback' )`, shown read-only on the settings page so the owner can register it in the X Developer Console (exact match required).
- `state` is random, stored in a short-lived transient bound to the user, and verified on callback. `code_verifier`: 43-128 chars from unreserved chars; challenge = base64url(sha256(verifier)).
- Authorization codes expire after 30 seconds; exchange immediately.

### 2.2 Create draft
`POST https://api.x.com/2/articles/draft`, `Authorization: Bearer <user token>`, `Content-Type: application/json`.

Request (`ArticleCreateDraftRequest`, `additionalProperties: false`):
- `title` (string, required, minLength 1)
- `content_state` (required): `{ "blocks": Block[], "entities": Entity[] }` (both required)
- `cover_media` (optional): `{ "media_category": string, "media_id": string }` (both required; example category `tweet_image`)

Response `201`: `{ "data": { "id": "<article_id>", "title": "..." } }`, `id` matches `^[0-9]{1,19}$`. Errors: `Error` or `application/problem+json` `Problem` (includes missing scopes, credits depleted, spend cap, usage capped, 429 with `Retry-After`).

**Block** (`additionalProperties: false`):
- `text` (string, required). For `latex` entities it holds the LaTeX source; atomic placeholders for divider/markdown/image/post are typically a single space.
- `type` (required), enum: `unstyled`, `header-one`, `header-two`, `unordered-list-item`, `ordered-list-item`, `blockquote`, `atomic`. Only two heading levels exist.
- `key` (optional string)
- `inline_style_ranges`: `[{ offset:int, length:int, style: "bold"|"italic"|"strikethrough" }]`. No inline `code` or `underline` style exists.
- `entity_ranges`: `[{ key:int, offset:int, length:int }]`; `key` is the integer form of the entity's string key.
- `data`: optional `mentions`, `hashtags`, `cashtags`, `urls`, each `[{ from_index, to_index, text }]`.

**Entity**: `{ "key": "0", "value": { "type", "mutability", "data" } }`. Note `entities` is an **array** of key/value pairs, not a DraftJS object map.
- `type` enum: `post`, `link`, `image`, `emoji`, `markdown`, `divider`, `latex`
- `mutability` enum: `immutable`, `mutable`, `segmented`. Recommended: immutable for post, image, divider, latex; mutable for link and markdown.
- `data` fields: `url` (link), `post_id` (post), `media_items` (image: `[{ media_category, media_id }]`), `markdown` (markdown; fenced code for code; GFM pipe table for tables; weighted max 10,000 per article), `entity_key` (emoji), `caption`. `divider` and `latex` use `{}`. There is no table entity type.

### 2.3 Publish
`POST https://api.x.com/2/articles/{article_id}/publish` (no body; `article_id` matches `^[0-9]{1,19}$`; OAuth2 scope `tweet.write`).
Response `200`: `{ "data": { "post_id": "<seed post id>" } }`.

### 2.4 Media upload (cover and inline images)
- Simple: `POST https://api.x.com/2/media/upload` (multipart or base64 `media`, `media_category=tweet_image`; JPG, PNG, GIF, WEBP up to 5 MB). Scope `media`.
- Chunked alternative: `POST /2/media/upload/initialize` -> `POST /2/media/upload/{id}/append` -> `POST /2/media/upload/{id}/finalize`, then `GET /2/media/upload?command=STATUS&media_id=...` if `processing_info` is returned.
- v1.0.0 uses simple upload for images. Images over 5 MB are downscaled/recompressed with the WP image editor when available; otherwise skipped with an admin notice.

### 2.5 API limits to design around
- No update/edit endpoint for Articles: never re-send on post update; show "Published to X Articles. Edits on WordPress do not sync to X yet."
- No scheduling on X: WordPress scheduling (`future` -> `publish`) drives publishing.
- There is no documented draft-only listing; drafts stay on X until published from the editor or X.

## 3. Settings and connection

Option `wpxa_settings` (array): `client_id`, `client_secret` (encrypted), `post_types` (default `['post']`), `default_mode` (`publish` | `draft` | `manual`, default `manual` for safety), `canonical_footer` (bool), `crosslink_enabled` (bool), `crosslink_auto_append` (bool), `kh_publish_toc_parents` (bool, default false), `api_base` (default `https://api.x.com`, filterable for tests).
Option `wpxa_tokens` (encrypted): `access_token`, `refresh_token`, `expires_at`, `scope`, `user_id`, `username`.
Option `wpxa_oauth_pending` is not used; PKCE verifier and state live in user-scoped transients.

Encryption: libsodium `sodium_crypto_secretbox` when available, else OpenSSL AES-256-GCM; key derived from `wp_salt( 'auth' )` plus a random site key stored in option `wpxa_crypto_key`. Secrets are never rendered back into form fields (show masked placeholder; blank submit keeps existing value) and never logged.

Settings page **RadianceLux** admin menu (`wpxa-settings`): credentials, Connect / Disconnect, Test connection (`GET /2/users/me`), post types checklist (all public post types), default mode, canonical footer, cross-link options, KH TOC-parent opt-in. Connection status shows the connected @username.

Token refresh: before any API call, if `expires_at - 60s < now`, refresh and persist the rotated refresh token. On refresh failure mark disconnected and show an admin notice.

## 4. Converter: WordPress content -> content_state

Input: raw `post_content` parsed with `parse_blocks()`; Classic content is normalized through `wpautop` + the same HTML walker. Pipeline: blocks -> intermediate nodes -> blocks/entities with UTF-16 code unit offsets (DraftJS offsets count UTF-16 units; use `mb_convert_encoding` to UTF-16LE and divide byte length by 2).

| WordPress source | Output |
| --- | --- |
| `core/paragraph`, bare text | `unstyled` |
| `core/heading` level 1-2 | `header-one` / `header-two` |
| `core/heading` level 3-6 | `header-two` (only two levels exist) |
| `core/list` unordered / ordered (incl. nested) | `unordered-list-item` / `ordered-list-item` (nested items flattened; ordered kept) |
| `core/quote`, `core/pullquote` | `blockquote` per paragraph; citation appended as a `blockquote` line prefixed with an em dash |
| `core/code`, `core/preformatted` | `atomic` block + `markdown` entity (mutable), `data.markdown` = fenced code block with language if known |
| `core/table` | `atomic` + `markdown` entity with a GFM pipe table (header row + separator) |
| `core/separator` | `atomic` + `divider` entity (immutable), text = single space |
| `core/image` | upload attachment file -> `atomic` + `image` entity (immutable) with `media_items`; caption kept in `data.caption` |
| `core/gallery` | one image atomic block per image |
| `core/embed` X/Twitter post URL | `atomic` + `post` entity (immutable) with `post_id` parsed from the URL |
| Other embeds / video / audio | `unstyled` with a `link` entity to the source URL |
| `core/html` | walk HTML; unsupported markup reduced to text |
| `core/buttons`, `core/button` | `unstyled` link "label: URL" |
| `core/verse` | `unstyled` lines preserved |
| `core/shortcode`, unknown dynamic blocks | rendered output walked as HTML; if empty, skipped |
| Group/columns/cover containers | recurse into inner blocks |

Inline: `<strong>`/`<b>` -> `bold`; `<em>`/`<i>` -> `italic`; `<s>`/`<del>`/`<strike>` -> `strikethrough`; `<code>` -> plain text (no inline code style); `<a href>` -> `link` entity (mutable) over the anchor text; `<br>` -> newline within the block. Overlapping ranges allowed.

Other rules:
- Featured image -> `cover_media` (not duplicated in the body if it also appears first in content).
- Title: per-post X title override, else post title. For `kh_short_story`, if `_kh_subtitle` is set append nothing to the title; the subtitle becomes the first `unstyled` block (filterable).
- Canonical footer when enabled: final `unstyled` block "Originally published at <permalink>" with a `link` entity.
- Empty blocks dropped; at least one block required (fallback: excerpt or title as `unstyled`).
- Markdown weighted length budget 10,000 per article: if exceeded, truncate markdown entities from the end and add an admin notice.
- Filters: `wpxa_content_state` (final state), `wpxa_block_mapping`.

## 5. Publishing flow, editor UI, idempotency

Post meta:
- `_wpxa_mode`: per-post override `publish` | `draft` | `skip` | `` (inherit)
- `_wpxa_title`: custom X title
- `_wpxa_article_id`: X draft/article id
- `_wpxa_post_id`: seed post id returned by publish
- `_wpxa_article_url`: `https://x.com/i/article/{article_id}` (link target for the cross-link; fall back to `https://x.com/{username}/status/{post_id}` if article URL is unavailable)
- `_wpxa_published_at`: GMT datetime of publish
- `_wpxa_status`: `draft_created` | `published` | `failed` | `skipped`; `_wpxa_last_error` (safe message, no tokens)
- `_wpxa_lock`: short-lived lock timestamp to prevent concurrent double sends

Trigger: `transition_post_status( $new, $old, $post )`, acting only when `$new === 'publish'` and `$old !== 'publish'` (covers `draft`/`pending`/`future`/`auto-draft` -> `publish`). Updates to an already published post do nothing.

Decision order: post type enabled -> mode (per-post, else default) -> `wpxa_should_publish_post` filter -> idempotency (skip if `_wpxa_article_id` exists and status is `published`, or `draft_created` when mode is draft) -> lock -> build payload -> `wpxa_before_draft_payload` filter -> create draft -> store `_wpxa_article_id` immediately -> if mode publish: publish -> store `_wpxa_post_id`, `_wpxa_article_url`, `_wpxa_published_at` -> `do_action( 'wpxa_after_publish', $post_id, $result )`. On failure store error and leave WordPress publish unaffected.

Manual actions (editor sidebar / meta box, nonce + `edit_post`): "Publish to X Articles now", "Create X Draft", and "Publish existing X draft". Manual actions respect idempotency.

Editor:
- Block Editor: `PluginDocumentSettingPanel` "X Articles Publisher" with mode select, X title field, status badge, link, action buttons (REST endpoints under `wpxa/v1` with `permission_callback`).
- Classic Editor: matching meta box.
- Status text after publishing: "Published to X Articles. Edits on WordPress do not sync to X yet."

Front end:
- Block `radiancelux-article-publisher-for-x/read-on-x` (legacy aliases `x-articles-publisher/read-on-x`, `wp-x-articles/read-on-x`) and shortcode `[wpxa_read_on_x]`: renders only when `_wpxa_article_url` exists and cross-link is enabled. Output passes through `wpxa_crosslink_html`.
- Optional auto-append to `the_content` for enabled post types (off by default).
- CSS uses custom properties with fallbacks (`--wpxa-bg`, `--wpxa-fg`, `--wpxa-border`, `--wpxa-accent`) and inherits theme colors via `currentColor`, so it looks native on the dark Blocksy palette from KH Author Suite (background `#0F1115`, text `#D5D9E2`, headings `#F8F9FA`, links `#F08A8A`, borders `#2A2F3A`, body class `kh-dark-blocksy`) and in the e-reader themes (`.kh-ereader[data-theme="dark|sepia|light"]`). Visible focus styles, sufficient contrast.

## 6. KH Author Suite compatibility

Facts from inspection:
- `kh_short_story`: public, `show_in_rest`, `capability_type` `post`, supports title, editor, excerpt, thumbnail, revisions, page-attributes, custom-fields. Meta: `_kh_series`, `_kh_subtitle`, `_kh_content_note`, `_kh_reading_time`, `_kh_companion_url`, `_kh_companion_label`.
- v1.0.0 on `main`: `hierarchical => false`. All stories are standalone.
- v1.1.0 (open draft PR #5, branch `fix/css-contrast-parity-v1.0.1`): `hierarchical => true`; `KH_Author_Suite_Short_Stories::single_view_mode( $post )` returns `toc` (top-level with children), `chapter` (`post_parent > 0`), or `standalone`; helpers `has_child_chapters()`, `get_chapters()`.
- KH Author Suite exposes almost no public hooks (only `kh_author_suite_theme_renders_page_title`), so integration must not depend on its internals.

Behavior:
- `kh_short_story` appears in the settings post-type checklist whenever registered; enabling it is one click.
- Standalone stories and child chapters: eligible like posts.
- Parent TOC wrappers (top-level story with children): skipped by default, even if the post type is enabled, unless `kh_publish_toc_parents` is on or the per-post mode is set. Detection: use `single_view_mode()` if the class/method exists, else `post_parent`/children query; guard with `class_exists`/`method_exists` and `is_post_type_hierarchical`.
- Sidebar/meta box registered for `kh_short_story` through the same enabled-post-types list.
- Cross-link block/shortcode usable inside story content and e-reader view.
- No hard dependency: plugin activates and runs with or without KH Author Suite.

Extension hooks:
- `apply_filters( 'wpxa_before_draft_payload', array $payload, WP_Post $post )`
- `apply_filters( 'wpxa_should_publish_post', bool $should, WP_Post $post, string $mode )`
- `do_action( 'wpxa_after_publish', int $post_id, array $result )` (`$result`: article_id, post_id, article_url, mode)
- `apply_filters( 'wpxa_crosslink_html', string $html, WP_Post $post )`

## 7. Test strategy

- PHPUnit (dev dependency only) with Brain Monkey or WP test stubs for: converter mappings (fixture per block type, inline ranges incl. multibyte/emoji offsets, entity key numbering), OAuth PKCE generation/state, token encryption round trip and refresh, settings sanitization, publish decision + idempotency (update after publish sends nothing; concurrent lock), KH TOC-parent default skip, hook filters applied.
- HTTP mocked with `pre_http_request` in unit tests.
- E2E: `@wp-playground/cli` (PHP 8.2) + `@playwright/test`, following the KH Author Suite harness layout (`playground/blueprint.json`, `playground/seed.php`, `e2e/*.spec.ts`). X API mocked by a mu-plugin that intercepts `pre_http_request` for `api.x.com` and `x.com` OAuth and records requests for assertions; no real network to X. OAuth callback simulated by injecting tokens.
- KH compatibility E2E: install `kh-author-suite` from a pinned GitHub release/commit zip in the Blueprint, publish a standalone story and (with v1.1.0) a chapter and a TOC parent; assert story publishes, chapter publishes, TOC parent does not; assert cross-link renders in dark theme.
- CI workflows run unit + E2E on PRs. Release zips are built locally (`scripts/build-zip.sh`), not by CI.

## 8. Milestones

1. Issue #1: scaffold, settings, OAuth PKCE, API client, test harness.
2. Issue #2: converter + media upload + unit tests.
3. Issue #3: editor UI, publish flow, idempotency, cross-link, KH compatibility, hooks.
4. Issue #4: Playground + Playwright E2E incl. KH compatibility, `readme.txt`, release zip script.
