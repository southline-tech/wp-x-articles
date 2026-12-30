<?php
/**
 * Free rename / legacy takeover helpers.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Compat;

use Brain\Monkey\Functions;
use WPXA\Plugin;
use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class LegacyFreeTakeoverTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once WPXA_DIR . 'includes/class-wpxa-compat.php';
	}

	public function test_legacy_basenames_include_prior_free_paths(): void {
		$basenames = wpxa_free_legacy_basenames();
		$this->assertContains( 'x-articles-publisher/x-articles-publisher.php', $basenames );
		$this->assertContains( 'wp-x-articles/wp-x-articles.php', $basenames );
		$this->assertNotContains(
			'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php',
			$basenames
		);
		$this->assertNotContains( 'x-articles-publisher-pro/x-articles-publisher-pro.php', $basenames );
	}

	public function test_bundled_pro_core_detected_by_pro_directory_path(): void {
		$this->assertTrue(
			wpxa_is_bundled_pro_core( '/var/www/wp-content/plugins/x-articles-publisher-pro/core/x-articles-publisher.php' )
		);
		$this->assertFalse(
			wpxa_is_bundled_pro_core( '/var/www/wp-content/plugins/radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' )
		);
		$this->assertFalse(
			wpxa_is_bundled_pro_core( (string) WPXA_FILE )
		);
	}

	public function test_compat_source_documents_pro_plugin_name_strip_contract(): void {
		$path = WPXA_DIR . 'includes/class-wpxa-compat.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertStringContainsString( 'strips the WordPress `Plugin Name:` header', $src );
		$this->assertStringContainsString( '/x-articles-publisher-pro/', $src );
		$this->assertStringNotContainsString( 'set_error_handler', $src );
	}

	public function test_main_file_has_no_error_handler(): void {
		$path = WPXA_DIR . 'radiancelux-article-publisher-for-x.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertStringNotContainsString( 'set_error_handler', $src );
		$this->assertStringNotContainsString( 'wpxa_begin_legacy_redefine_suppression', $src );
		$this->assertStringContainsString( 'wpxa_is_bundled_pro_core', $src );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pro_detected_via_wpxap_version(): void {
		define( 'WPXAP_VERSION', '1.0.0-test' );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_multisite' )->justReturn( false );
		$this->assertTrue( wpxa_pro_plugin_is_active() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pro_detected_via_active_plugins(): void {
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array( 'x-articles-publisher-pro/x-articles-publisher-pro.php' );
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );
		$this->assertTrue( wpxa_pro_plugin_is_active() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deactivate_legacy_free_never_targets_pro(): void {
		$deactivated = array();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array(
						'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php',
						'x-articles-publisher/x-articles-publisher.php',
						'x-articles-publisher-pro/x-articles-publisher-pro.php',
						'wp-x-articles/wp-x-articles.php',
					);
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'deactivate_plugins' )->alias(
			static function ( $plugins, $silent = false, $network_wide = false ) use ( &$deactivated ): void {
				foreach ( (array) $plugins as $plugin ) {
					$deactivated[] = $plugin;
				}
			}
		);

		$result = wpxa_deactivate_legacy_free_plugins();

		$this->assertContains( 'x-articles-publisher/x-articles-publisher.php', $result );
		$this->assertContains( 'wp-x-articles/wp-x-articles.php', $result );
		$this->assertNotContains( 'x-articles-publisher-pro/x-articles-publisher-pro.php', $result );
		$this->assertNotContains(
			'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php',
			$result
		);
		$this->assertSame( $result, $deactivated );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deactivate_legacy_skips_front_end_without_loading_plugin_php(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		// deactivate_plugins is not defined in unit tests; front-end must no-op.
		$result = wpxa_deactivate_legacy_free_plugins();
		$this->assertSame( array(), $result );
	}

	public function test_boot_is_idempotent(): void {
		$plugin = Plugin::instance();
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( $plugin, true );

		$actions_before = $this->actions;
		$plugin->boot();
		$this->assertSame( $actions_before, $this->actions );
	}

	public function test_sibling_free_detects_active_legacy(): void {
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array( 'x-articles-publisher/x-articles-publisher.php' );
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );

		$this->assertTrue(
			wpxa_sibling_free_is_active( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' )
		);
		$this->assertFalse(
			wpxa_sibling_free_is_active( 'x-articles-publisher/x-articles-publisher.php' )
		);
	}

	public function test_legacy_notice_copy_allows_plugins_screen_delete(): void {
		$path = WPXA_DIR . 'includes/class-wpxa-compat.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertStringContainsString( 'You can delete it from the Plugins screen', $src );
		$this->assertStringContainsString( 'your settings and X connection will be kept', $src );
		$this->assertStringNotContainsString( 'Do not delete it from the Plugins screen', $src );
		$this->assertStringContainsString( "'plugins' !== \$screen->id", $src );
		$this->assertStringContainsString( 'idle because X Articles Publisher Pro is active', $src );
		$this->assertStringContainsString( 'pre_uninstall_plugin', $src );
		$this->assertStringContainsString( 'deleted_plugin', $src );
		$this->assertStringContainsString( 'wpxa_legacy_uninstall_snapshot', $src );
		$this->assertStringContainsString( 'add_post_meta', $src );
		$this->assertStringContainsString( 'wp_slash', $src );
	}
}
