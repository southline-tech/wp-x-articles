<?php
/**
 * Static checks for Read on X block editor registration (legacy aliases).
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Assets;

use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class ReadOnXBlockJsTest extends TestCase {

	private function block_source(): string {
		$path = WPXA_DIR . 'blocks/read-on-x/block.js';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		return $src;
	}

	public function test_registers_current_and_legacy_block_names(): void {
		$src = $this->block_source();

		$this->assertStringContainsString(
			"registerBlockType( 'radiancelux-article-publisher-for-x/read-on-x'",
			$src
		);
		$this->assertStringContainsString(
			"registerBlockType( 'x-articles-publisher/read-on-x'",
			$src
		);
		$this->assertStringContainsString(
			"registerBlockType( 'wp-x-articles/read-on-x'",
			$src
		);
	}

	public function test_legacy_aliases_hide_from_inserter(): void {
		$src = $this->block_source();

		$this->assertMatchesRegularExpression(
			'/var legacySettings = Object\.assign\(\s*\{\},\s*primarySettings,\s*\{\s*supports:\s*\{\s*inserter:\s*false/',
			$src
		);
		$this->assertStringContainsString(
			"registerBlockType( 'radiancelux-article-publisher-for-x/read-on-x', primarySettings )",
			$src
		);
		$this->assertStringContainsString(
			"registerBlockType( 'x-articles-publisher/read-on-x', legacySettings )",
			$src
		);
		$this->assertStringContainsString(
			"registerBlockType( 'wp-x-articles/read-on-x', legacySettings )",
			$src
		);
	}
}
