<?php
/**
 * Static checks for Gutenberg sidebar JS (Bug 3 + deprecation polish).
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

	public function test_update_meta_batch_merges_atomically(): void {
		$src = $this->sidebar_source();

		$this->assertStringContainsString( 'function updateMetaBatch( patch )', $src );
		$this->assertStringContainsString( 'editPost( { meta: Object.assign( {}, current, patch ) } )', $src );
		// No-op patches must not call editPost (avoids dirtying published posts).
		$this->assertStringContainsString( 'if ( ! changed )', $src );
		$this->assertStringContainsString( 'current[ keys[ i ] ] !== patch[ keys[ i ] ]', $src );

		// Manual publish/draft response must apply status + URLs in one batch.
		$this->assertMatchesRegularExpression(
			'/updateMetaBatch\(\s*patch\s*\)/',
			$src
		);
		$this->assertStringContainsString( 'patch._wpxa_status = result.status', $src );
		$this->assertStringContainsString( 'patch._wpxa_article_url = result.article_url', $src );
		$this->assertStringContainsString( 'patch._wpxa_article_id = result.article_id', $src );

		// Must not call updateMeta sequentially for those keys after the response.
		$this->assertDoesNotMatchRegularExpression(
			'/updateMeta\(\s*[\'"]_wpxa_status[\'"]/',
			$src
		);
		$this->assertDoesNotMatchRegularExpression(
			'/updateMeta\(\s*[\'"]_wpxa_article_url[\'"]/',
			$src
		);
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
}
