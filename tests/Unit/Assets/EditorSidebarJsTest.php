<?php
/**
 * Static checks for Gutenberg sidebar JS (Bug 3 + dirty-state / cover notices).
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Assets;

use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class EditorSidebarJsTest extends TestCase {

	private function sidebar_source(): string {
		$path = WPXA_DIR . 'assets/js/editor-sidebar.js';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		return $src;
	}

	public function test_update_meta_batch_merges_atomically_for_editable_fields(): void {
		$src = $this->sidebar_source();

		$this->assertStringContainsString( 'function updateMetaBatch( patch )', $src );
		$this->assertStringContainsString( 'editPost( { meta: Object.assign( {}, current, patch ) } )', $src );
		// No-op patches must not call editPost (avoids dirtying published posts).
		$this->assertStringContainsString( 'if ( ! changed )', $src );
		$this->assertStringContainsString( 'current[ keys[ i ] ] !== patch[ keys[ i ] ]', $src );

		// Mode / title still go through updateMeta → updateMetaBatch.
		$this->assertStringContainsString( "updateMeta( '_wpxa_mode', value )", $src );
		$this->assertStringContainsString( "updateMeta( '_wpxa_title', value )", $src );
	}

	public function test_run_action_does_not_edit_post_status_meta(): void {
		$src = $this->sidebar_source();

		// Successful Create X Draft / Publish must sync via local React state.
		$this->assertStringContainsString( 'function applyActionResult( result )', $src );
		$this->assertStringContainsString( 'applyActionResult( result )', $src );
		$this->assertStringContainsString( 'Intentionally do not call editPost', $src );

		// Must not write server status meta through editPost after runAction.
		$this->assertDoesNotMatchRegularExpression(
			'/patch\._wpxa_status\s*=/',
			$src
		);
		$this->assertDoesNotMatchRegularExpression(
			'/updateMetaBatch\(\s*\{\s*_wpxa_last_error/',
			$src
		);
		$this->assertDoesNotMatchRegularExpression(
			'/updateMeta\(\s*[\'"]_wpxa_status[\'"]/',
			$src
		);
		$this->assertDoesNotMatchRegularExpression(
			'/updateMeta\(\s*[\'"]_wpxa_article_url[\'"]/',
			$src
		);
	}

	public function test_cover_warning_and_reset_draft_ui(): void {
		$src = $this->sidebar_source();
		$this->assertStringContainsString( 'wpxa-cover-warning', $src );
		$this->assertStringContainsString( 'cover_expected', $src );
		$this->assertStringContainsString( 'cover_attached', $src );
		$this->assertStringContainsString( "runAction( 'draft', { force: true } )", $src );
		$this->assertStringContainsString( 'resetDraft', $src );
		$this->assertStringContainsString( 'coverMissing', $src );
		$this->assertStringContainsString( 'draftWithNotices', $src );
		$this->assertStringContainsString( 'Reset & create new X draft', $src );
		$this->assertStringContainsString(
			'Reset the saved X draft link and immediately create a new draft?',
			$src
		);
		$this->assertStringNotContainsString( 'Reset draft link to retry', $src );
	}

	public function test_missing_cover_notice_is_deduplicated(): void {
		$src = $this->sidebar_source();

		// Warning notice owns the UI; REST message must not render beside it.
		$this->assertStringContainsString(
			'message && ! error && ! showCoverWarning && ! warning',
			$src
		);
		$this->assertStringNotContainsString(
			'message && ! error && showCoverWarning',
			$src
		);
		$this->assertStringContainsString( "result.status === 'draft_created'", $src );
		$this->assertStringContainsString( 'setMessage( \'\' )', $src );
		$this->assertStringContainsString( 'missingCover', $src );
		$this->assertStringContainsString( 'hasNotices', $src );
	}

	public function test_clears_stale_not_connected_when_accounts_connected(): void {
		$src = $this->sidebar_source();
		$this->assertStringContainsString( 'function isNotConnectedMessage( message )', $src );
		$this->assertStringContainsString( 'bootConnected', $src );
		$this->assertStringContainsString( 'bootConnected && isNotConnectedMessage( metaLastError )', $src );
	}

	public function test_mode_onchange_skips_noop(): void {
		$src = $this->sidebar_source();
		$this->assertStringContainsString( "if ( value === mode )", $src );
		$this->assertMatchesRegularExpression(
			'/onChange:\s*function\s*\(\s*value\s*\)\s*\{\s*if\s*\(\s*value\s*===\s*mode\s*\)/',
			$src
		);
	}

	public function test_prefers_wp_editor_plugin_document_setting_panel(): void {
		$src = $this->sidebar_source();

		$this->assertStringContainsString(
			'( wp.editor && wp.editor.PluginDocumentSettingPanel )',
			$src
		);
		$this->assertStringContainsString(
			'( wp.editPost && wp.editPost.PluginDocumentSettingPanel )',
			$src
		);

		$editor_pos  = strpos( $src, 'wp.editor.PluginDocumentSettingPanel' );
		$editpost_pos = strpos( $src, 'wp.editPost.PluginDocumentSettingPanel' );
		$this->assertNotFalse( $editor_pos );
		$this->assertNotFalse( $editpost_pos );
		$this->assertLessThan( $editpost_pos, $editor_pos );
	}

	public function test_block_js_uses_api_version_3(): void {
		$path = WPXA_DIR . 'blocks/read-on-x/block.js';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertMatchesRegularExpression( '/apiVersion\s*:\s*3/', $src );
	}

	public function test_only_renders_safe_x_urls(): void {
		$src = $this->sidebar_source();
		$this->assertStringContainsString( 'function isSafeXUrl( url )', $src );
		$this->assertStringContainsString( "url.indexOf( 'https://x.com/' ) === 0", $src );
		$this->assertStringContainsString( "url.indexOf( 'https://twitter.com/' ) === 0", $src );
		$this->assertStringContainsString( 'articleUrl && isSafeXUrl( articleUrl )', $src );
		$this->assertStringContainsString( 'teaserUrl && isSafeXUrl( teaserUrl )', $src );
	}

	public function test_unified_panel_with_companion_teaser_and_slots(): void {
		$src = $this->sidebar_source();

		// Single PluginDocumentSettingPanel registration (no separate teaser panel plugin).
		$this->assertSame( 1, substr_count( $src, 'PluginDocumentSettingPanel,' ) );
		$this->assertStringContainsString( "name: 'wpxa-articles'", $src );
		$this->assertStringNotContainsString( "name: 'wpxa-teaser'", $src );
		$this->assertStringContainsString( 'CompanionTeaserSection', $src );
		$this->assertStringContainsString( "name: 'wpxa.editor.accountPicker'", $src );
		$this->assertStringContainsString( "name: 'wpxa.editor.teaser'", $src );
		$this->assertStringContainsString( 'isProActive', $src );
		$this->assertStringContainsString( 'wpxa-editor-upsell', $src );
		$this->assertStringContainsString( 'primaryIsPublish', $src );
		$this->assertStringContainsString( 'wpxa-editor-actions--primary', $src );
		$this->assertStringContainsString( 'wpxa-editor-actions--secondary', $src );
		$this->assertStringContainsString( "runAction( 'draft', { force: true } )", $src );
	}

	public function test_action_buttons_respect_publish_and_edit_capabilities(): void {
		$src = $this->sidebar_source();

		$this->assertStringContainsString( 'canPublishPosts', $src );
		$this->assertStringContainsString( 'var canPublish = canEditPost && canPublishPosts', $src );
		$this->assertStringContainsString(
			"var canDraft = canEditPost && ( canPublishPosts || postStatus === 'publish' )",
			$src
		);
		$this->assertStringContainsString( 'if ( canPublish || canDraft )', $src );
		$this->assertStringContainsString( 'canPublish: canPublish', $src );
		$this->assertStringContainsString( "kind: 'postType'", $src );
		$this->assertStringContainsString( 'canUserEditEntityRecord', $src );
		$this->assertStringContainsString( 'bootCanEditPost', $src );
		$this->assertStringNotContainsString( "core.canUser( 'update', 'post', postId )", $src );
	}
}
