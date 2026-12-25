<?php
/**
 * Static checks for Classic Editor metabox JS (cover notice dedupe + reset label).
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Assets;

use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class ClassicEditorJsTest extends TestCase {

	private function classic_source(): string {
		$path = WPXA_DIR . 'assets/js/classic-editor.js';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		return $src;
	}

	public function test_reset_draft_confirm_copy(): void {
		$src = $this->classic_source();
		$this->assertStringContainsString(
			'Reset the saved X draft link and immediately create a new draft?',
			$src
		);
		$this->assertStringNotContainsString(
			'Clear the stored X draft link and create a new draft?',
			$src
		);
	}

	public function test_missing_cover_feedback_does_not_duplicate_rest_message(): void {
		$src = $this->classic_source();

		// Must build warnParts from coverMissing/draftWithNotices + notices only.
		$this->assertStringContainsString( 'var warnParts = [];', $src );
		$this->assertStringContainsString( 'cfg.i18n.coverMissing', $src );
		$this->assertStringContainsString( 'cfg.i18n.draftWithNotices', $src );
		$this->assertStringContainsString( 'warnParts.indexOf( notices[ n ] ) === -1', $src );

		// Must not prepend the REST message (that duplicated "without cover image").
		$this->assertStringNotContainsString( 'var warnParts = [ msg ];', $src );
	}
}
