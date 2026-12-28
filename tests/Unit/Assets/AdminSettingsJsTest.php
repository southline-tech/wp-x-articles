<?php
/**
 * Static checks for settings admin JS (Save settings loading state).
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
		$this->assertStringContainsString( 'aria-busy', $src );
		$this->assertStringContainsString( 'wpxa-save-spinner', $src );
		$this->assertStringContainsString( 'is-active', $src );
		$this->assertStringContainsString( 'wpxaAdminSettings', $src );
		$this->assertStringContainsString( 'Saving\\u2026', $src );
		$this->assertStringContainsString( 'ensureSubmitPayload', $src );
	}

	public function test_submit_disable_deferred_to_preserve_post_name_value(): void {
		$src = $this->admin_settings_source();

		// Must not disable synchronously inside the submit handler (would drop
		// name="submit" from the POST body in many browsers).
		$this->assertStringContainsString( 'window.setTimeout', $src );
		$this->assertStringContainsString( 'control.disabled = true', $src );
		$this->assertMatchesRegularExpression(
			'/setTimeout\s*\(\s*function\s*\(\s*\)\s*\{\s*control\.disabled\s*=\s*true\s*;\s*\}\s*,\s*0\s*\)/',
			$src
		);
	}

	public function test_blocks_double_submit_when_already_busy(): void {
		$src = $this->admin_settings_source();

		$this->assertStringContainsString( 'event.preventDefault()', $src );
		$this->assertStringContainsString( "getAttribute( 'aria-busy' ) === 'true'", $src );
	}

	public function test_action_links_get_busy_state_without_renaming(): void {
		$src = $this->admin_settings_source();

		$this->assertStringContainsString( '.wpxa-actions', $src );
		$this->assertStringContainsString( 'markActionLinkBusy', $src );
		$this->assertStringContainsString( 'markActionLinkBusy( link )', $src );
	}

	public function test_script_has_no_inline_html_script_tags(): void {
		$src = $this->admin_settings_source();
		$this->assertStringNotContainsString( '<script', $src );
		$this->assertStringNotContainsString( '</script>', $src );
	}
}
