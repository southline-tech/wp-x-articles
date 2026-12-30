=== RadianceLux Article Publisher for X ===
Contributors: radiancelux
Tags: x, twitter, articles, publishing, social
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish WordPress posts as native X Articles through the official X API v2.

== Description ==

RadianceLux Article Publisher for X connects your WordPress site to the official **X API v2 Articles** endpoints so you can publish posts (and other public post types) as native long-form X Articles.

This is an independent plugin from Radiance Lux Technologies LLC. It is not affiliated with, endorsed by, or sponsored by X Corp.

**Third-party service:** This plugin communicates with the X API at `api.x.com` and the X OAuth authorize endpoint at `x.com`. When you connect and publish, it sends your X Developer App credentials (Client ID / Client Secret), OAuth tokens, post titles, converted article content (text, structure, links), and optionally image media you choose to include. No data is sent until you configure credentials and connect an X account. Review the [X Terms of Service](https://x.com/en/tos) and [X Privacy Policy](https://x.com/en/privacy) for how X processes that data.

Features:

* Bring-your-own X Developer App with OAuth 2.0 PKCE, encrypted credential storage, and automatic token refresh
* Gutenberg and Classic content converted to X DraftJS `content_state`
* Per-post mode: Publish, Draft, Skip, or inherit the site default
* Block Editor sidebar and Classic Editor meta box with manual “Publish to X Articles”
* Draft-first single-post X teaser with live weighted character counter and optional featured image
* Works with WordPress scheduled posts (`future` → `publish`)
* Idempotency so updating an already-published post never creates a second X Article
* Optional “Read & Discuss on X” block and `[wpxa_read_on_x]` shortcode
* First-class compatibility with [KH Author Suite](https://github.com/radiancelux/kh-author-suite) `kh_short_story` posts (TOC parents skipped by default)
* Clean Pro extension hooks (`wpxa_accounts`, `wpxa_resolve_account`, `wpxa_pre_api_request`, `wpxa_pre_media_upload`, `wpxa_editor_panels`, `wpxa_settings_tabs`) with zero locked code

== Installation ==

1. Upload the `radiancelux-article-publisher-for-x` folder to `/wp-content/plugins/`, or upload the release zip via **Plugins → Add New → Upload Plugin**.
2. Activate **RadianceLux Article Publisher for X** through the **Plugins** menu.
3. Go to **RadianceLux**, enter your X Developer App Client ID and Client Secret, and register the shown Redirect URI in the X Developer Console.
4. Click **Connect to X**, then choose which post types and default publishing mode to use.

== External services ==

This plugin connects to the X (formerly Twitter) API to authenticate your X Developer App, refresh OAuth tokens, upload media, create and publish X Articles, and (when you choose) post companion teaser posts.

It sends data to `api.x.com` and uses `x.com` for OAuth authorization:

* When you connect or test the account, and whenever access tokens are refreshed: your X Developer App Client ID and Client Secret, plus OAuth authorization codes, PKCE verifiers, access tokens, and refresh tokens.
* When you create or publish an X Article (manually or via scheduled auto-publish): the article title, converted DraftJS content (text, structure, links from the WordPress post), and any cover or inline image media included in the article.
* When you click **Post teaser to X**: the teaser text and, if selected, the featured image media.
* When verifying the connected account: a request for the authenticated X user profile (`/2/users/me`).

No data is sent to X until you save Developer App credentials and connect an X account. The free plugin does not contact other external services in the background; optional marketing or documentation links (for example to the plugin site) open only when you click them. This plugin does not track users or send analytics.

Use of X is subject to the [X Terms of Service](https://x.com/en/tos) and [X Privacy Policy](https://x.com/en/privacy).

== Frequently Asked Questions ==

= Does this plugin call X on every page view? =

No. Network calls to X happen when you connect/test the account, refresh tokens, upload media for an article, or create/publish an X Article draft.

= What data is sent to X? =

OAuth credentials and tokens for your connected account, plus the article title, converted content blocks/entities, and any cover or inline images included in the article payload.

= Will edits on WordPress update the X Article? =

Not in v1.1.4. X Articles have no documented update endpoint. After publish, WordPress edits do not sync to X.

= Does the X teaser post automatically? =

No. The teaser panel prefills editable text, but nothing is sent until you click **Post teaser to X**.

= Does it work with KH Author Suite? =

Yes. Enable `kh_short_story` in settings. Standalone stories and chapters publish like posts; table-of-contents parent stories are skipped by default.

== Screenshots ==

1. Top-level RadianceLux menu with Connection, Publishing, and Upgrade tabs
2. Block Editor “X Articles” sidebar (unified, with Companion Teaser)
3. Front-end “Read & Discuss on X” cross-link

== Changelog ==

= 1.1.4 =
* WordPress.org review fixes: capability checks on sensitive actions and clearer External services documentation in readme.
* Renamed to **RadianceLux Article Publisher for X** (slug `radiancelux-article-publisher-for-x`); author updated to Radiance Lux Technologies LLC.
* Gutenberg cross-link block primary name updated with legacy aliases for prior slugs.
* Upgrade tab: Free tier correctly lists auto-publish on WordPress publish as supported (default mode Publish to X).

= 1.1.3 =
* Deduplicate the missing-cover sidebar notice so draft-without-cover shows one warning (with the upload error reason) instead of duplicating the REST success message.
* Renamed force-retry control to “Reset & create new X draft” with clearer confirmation that confirming resets the saved link and immediately creates a new draft.

= 1.1.2 =
* Surface cover/media upload failures: Publisher and REST return `notices`, `cover_expected`, and `cover_attached`; editor shows a warning when a draft is created without its cover.
* Persist sanitized `_wpxa_last_notices` and log media upload errors when `WP_DEBUG` is on (tokens redacted).
* “Reset & create new X draft” (`force` on `/draft`) recreates a draft when status is `draft_created` only — never overwrites a published article.
* Gutenberg sidebar no longer calls `editPost` for server-written status meta after Create X Draft / Publish (fixes dirty state and Undo).
* Hide stale “Not connected to X” failure when an account is connected (including Pro Managed/BYO via `wpxa_accounts`).

= 1.1.1 =
* Add-on transport hooks: `wpxa_pre_api_request` and `wpxa_pre_media_upload` short-circuit free Token_Store auth for Managed/BYO accounts.
* Connection status (Settings, Editor, REST `/status`) treats non-empty `wpxa_accounts` as connected.
* Release ZIP asserts `blocks/read-on-x/block.js` is packaged.
* Editor Mode dropdown no longer dirties published posts on no-op / mount updates.

= 1.1.0 =
* Renamed plugin to **X Articles Publisher** (slug `x-articles-publisher`) to clear WordPress.org Plugin Check trademarked-term warnings for “wp”.
* Free single-post X teaser in Gutenberg sidebar and Classic metabox (draft-first, weighted 280-char counter, optional featured image, duplicate confirmation).
* WordPress.org Plugin Check 2.2.0 fixes: `wp_delete_file()`, sanitized `$_POST['wpxa_mode']`, removed deprecated `load_plugin_textdomain()`, clearer 402/429 errors, dismissible OAuth expiry notice.
* Pro extension hooks: `wpxa_accounts`, `wpxa_resolve_account`, `wpxa_editor_panels`, `wpxa_settings_tabs` (open-core; no paid/locked code).
* Tested up to WordPress 7.2.

= 1.0.0 =
* Initial release: OAuth PKCE, content converter, publish flow, editor UI, cross-link, KH Author Suite compatibility, Playground E2E harness.

== Upgrade Notice ==

= 1.1.4 =
Renamed plugin and slug; legacy cross-link blocks still render. Upgrade tab corrected for Free auto-publish.

= 1.1.3 =
UX polish: single missing-cover warning notice; clearer “Reset & create new X draft” label and confirmation.

= 1.1.1 =
Dogfood fixes: add-on transport hooks, account-aware connection status, ZIP block packaging, Mode dropdown dirty-state fix.

= 1.1.0 =
Adds draft-first X teasers, Plugin Check fixes, and Pro extension hooks.

= 1.0.0 =
Initial release.