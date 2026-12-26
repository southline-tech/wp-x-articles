<?php
/**
 * Static checks for settings Save button loading-state JS.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Assets;

use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class AdminSettingsJsTest extends TestCase {

	private function admin_settings_source(): string {
		$path = WPXA_DIR . 'assets/js/admin-settings.js';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		return $src;
	}

	public function test_save_loading_state_disables_submit_and_shows_spinner(): void {
		$src = $this->admin_settings_source();

		$this->assertStringContainsString( "form.wpxa-settings-form", $src );
		$this->assertStringContainsString( "aria-busy", $src );
		$this->assertStringContainsString( 'spinner is-active wpxa-save-spinner', $src );
		$this->assertStringContainsString( 'submit.disabled = true', $src );
		$this->assertStringContainsString( 'setTimeout', $src );
		$this->assertStringContainsString( 'ensureSubmitPayload', $src );
		$this->assertStringContainsString( 'wpxaAdminSettings', $src );
		$this->assertStringContainsString( 'Saving\\u2026', $src );
	}

	public function test_script_has_no_inline_html_script_tags(): void {
		$src = $this->admin_settings_source();
		$this->assertStringNotContainsString( '<script', $src );
		$this->assertStringNotContainsString( '</script>', $src );
	}
}
