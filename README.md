# RadianceLux Article Publisher for X

Standalone WordPress plugin that publishes posts and public custom post types as native **X Articles** through the official X API v2 Articles endpoints.

- **License:** GPL-2.0-or-later
- **Requires:** WordPress 6.4+, PHP 8.0+
- **Status:** v1.0.0 in development. Spec: [docs/SPEC-v1.0.0.md](docs/SPEC-v1.0.0.md)

## Why

X now offers an official Articles API (`POST /2/articles/draft`, `POST /2/articles/{id}/publish`). RadianceLux Article Publisher for X turns a WordPress post into a native long-form X Article when it is published, keeps the two linked, and never double-publishes.

## Features (v1.0.0)

- Bring-your-own X Developer App: OAuth 2.0 PKCE connect, automatic token refresh, connection test, encrypted credential storage.
- Gutenberg and Classic content converted to X DraftJS `content_state`: headings, paragraphs, bold/italic/strikethrough, links, lists, quotes, code blocks, tables, dividers, inline images, embedded X posts, and the featured image as the Article cover.
- Block Editor sidebar and Classic Editor meta box: per-post mode (Publish / Draft / Skip), custom X title, status badge, link to the X Article, manual "Publish to X Articles now".
- Works with WordPress scheduled posts (`future` -> `publish`).
- Idempotency guard so updating a post never creates a second X Article.
- Optional dark-mode-friendly "Read & Discuss on X" block and `[wpxa_read_on_x]` shortcode.
- First-class compatibility with [KH Author Suite](https://github.com/radiancelux/kh-author-suite) and its `kh_short_story` post type.
- Extensible filters and actions, no tight coupling to any theme or plugin.

## Requirements on X

Publishing Articles requires an eligible X account (X Premium or higher) and an X Developer App with pay-per-use API access. Each site owner supplies their own Client ID and Client Secret.

## Local development and testing

- Unit tests: PHPUnit (`composer test`).
- End-to-end: WordPress Playground + Playwright with the X API mocked, so runs are deterministic (`npm run test:e2e`).
- Release zip for WordPress.org: `bash scripts/build-zip.sh`.

These commands arrive with issues #1 to #4.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
