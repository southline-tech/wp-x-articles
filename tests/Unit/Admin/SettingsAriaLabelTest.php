<?php
/**
 * Settings screen-reader label.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Admin;

use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class SettingsAriaLabelTest extends TestCase {

	public function test_settings_tabs_aria_label_uses_radiancelux_branding(): void {
		$path = WPXA_DIR . 'includes/Admin/class-wpxa-settings.php';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );

		$this->assertStringContainsString( 'RadianceLux settings tabs', $src );
		$this->assertStringNotContainsString( 'X Articles settings tabs', $src );
	}
}
