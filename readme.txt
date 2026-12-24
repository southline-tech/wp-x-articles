=== WP X Articles ===
Contributors: southlinetech
Tags: x, twitter, articles, publishing, social
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish WordPress posts as native X Articles through the official X API v2.

== Description ==

WP X Articles connects your WordPress site to the official **X API v2 Articles** endpoints so you can publish posts (and other public post types) as native long-form X Articles.

**Third-party service:** This plugin communicates with the X API at `api.x.com` and the X OAuth authorize endpoint at `x.com`. When you connect and publish, it sends your X Developer App credentials (Client ID / Client Secret), OAuth tokens, post titles, converted article content (text, structure, links), and optionally image media you choose to include. No data is sent until you configure credentials and connect an X account. Review X’s terms and privacy policy for how X processes that data.

Features:

* Bring-your-own X Developer App with OAuth 2.0 PKCE, encrypted credential storage, and automatic token refresh
* Gutenberg and Classic content converted to X DraftJS `content_state`
* Per-post mode: Publish, Draft, Skip, or inherit the site default
* Block Editor sidebar and Classic Editor meta box with manual “Publish to X Articles now”
* Works with WordPress scheduled posts (`future` → `publish`)
* Idempotency so updating an already-published post never creates a second X Article
* Optional “Read & Discuss on X” block and `[wpxa_read_on_x]` shortcode
* First-class compatibility with [KH Author Suite](https://github.com/radiancelux/kh-author-suite) `kh_short_story` posts (TOC parents skipped by default)

== Installation ==

1. Upload the `wp-x-articles` folder to `/wp-content/plugins/`, or upload the release zip via **Plugins → Add New → Upload Plugin**.
2. Activate **WP X Articles** through the **Plugins** menu.
3. Go to **Settings → WP X Articles**, enter your X Developer App Client ID and Client Secret, and register the shown Redirect URI in the X Developer Console.
4. Click **Connect to X**, then choose which post types and default publishing mode to use.

== Frequently Asked Questions ==

= Does this plugin call X on every page view? =

No. Network calls to X happen when you connect/test the account, refresh tokens, upload media for an article, or create/publish an X Article draft.

= What data is sent to X? =

OAuth credentials and tokens for your connected account, plus the article title, converted content blocks/entities, and any cover or inline images included in the article payload.

= Will edits on WordPress update the X Article? =

Not in v1.0.0. X Articles have no documented update endpoint. After publish, WordPress edits do not sync to X.

= Does it work with KH Author Suite? =

Yes. Enable `kh_short_story` in settings. Standalone stories and chapters publish like posts; table-of-contents parent stories are skipped by default.

== Screenshots ==

1. Settings → WP X Articles connection and publishing options
2. Block Editor “X Articles” sidebar
3. Front-end “Read & Discuss on X” cross-link

== Changelog ==

= 1.0.0 =
* Initial release: OAuth PKCE, content converter, publish flow, editor UI, cross-link, KH Author Suite compatibility, Playground E2E harness.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
