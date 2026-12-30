<?php
/**
 * Uninstall Pro-guard tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * @coversNothing
 */
final class UninstallGuardTest extends TestCase {

	/** @var int */
	private int $delete_option_calls = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->delete_option_calls = 0;
		$this->load_uninstall_helpers();

		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_site_option' )->justReturn( array() );

		$calls = &$this->delete_option_calls;
		Functions\when( 'delete_option' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return true;
			}
		);
	}

	/**
	 * Load uninstall.php helpers without executing the wipe.
	 */
	private function load_uninstall_helpers(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		if ( ! defined( 'WPXA_UNINSTALL_TEST_BOOTSTRAP' ) ) {
			define( 'WPXA_UNINSTALL_TEST_BOOTSTRAP', true );
		}
		require_once WPXA_DIR . 'uninstall.php';
	}

	/**
	 * Stub $wpdb for blog-level deletes.
	 */
	private function stub_wpdb(): object {
		global $wpdb;
		$wpdb = new class() {
			public string $options = 'wp_options';
			public string $postmeta = 'wp_postmeta';

			/** @var array<int,string> */
			public array $queries = array();

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			public function query( string $sql ): int {
				$this->queries[] = $sql;
				return 1;
			}
		};
		return $wpdb;
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pro_active_via_wpxap_version_skips_uninstall(): void {
		define( 'WPXAP_VERSION', '1.0.0-test' );
		$this->stub_wpdb();

		$this->assertTrue( wpxa_pro_is_active() );
		wpxa_run_uninstall();
		$this->assertSame( 0, $this->delete_option_calls );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pro_active_via_active_plugins_skips_uninstall(): void {
		$this->stub_wpdb();
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array(
						'hello.php',
						'x-articles-publisher-pro/x-articles-publisher-pro.php',
					);
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );

		$this->assertTrue( wpxa_pro_is_active() );
		wpxa_run_uninstall();
		$this->assertSame( 0, $this->delete_option_calls );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pro_active_via_network_sitewide_plugins_skips_uninstall(): void {
		$this->stub_wpdb();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_site_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_sitewide_plugins' === $key ) {
					return array(
						'x-articles-publisher-pro/x-articles-publisher-pro.php' => time(),
					);
				}
				return $default;
			}
		);

		$this->assertTrue( wpxa_pro_is_active() );
		wpxa_run_uninstall();
		$this->assertSame( 0, $this->delete_option_calls );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_free_only_uninstall_deletes_shared_options(): void {
		$wpdb = $this->stub_wpdb();
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array( 'hello.php' );
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_site_option' )->justReturn( array() );
		Functions\when( 'plugin_basename' )->returnArg();

		$this->assertFalse( wpxa_pro_is_active() );
		wpxa_run_uninstall();
		$this->assertSame( 3, $this->delete_option_calls );
		$this->assertNotEmpty( $wpdb->queries );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sibling_legacy_free_active_skips_uninstall(): void {
		$this->stub_wpdb();
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array( 'x-articles-publisher/x-articles-publisher.php' );
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_site_option' )->justReturn( array() );
		Functions\when( 'plugin_basename' )->returnArg();

		$this->assertFalse( wpxa_pro_is_active() );
		$this->assertTrue(
			wpxa_sibling_free_is_active( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' )
		);
		wpxa_run_uninstall();
		$this->assertSame( 0, $this->delete_option_calls );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sibling_renamed_free_active_skips_uninstall(): void {
		$this->stub_wpdb();
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'active_plugins' === $key ) {
					return array( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' );
				}
				return $default;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_site_option' )->justReturn( array() );
		Functions\when( 'plugin_basename' )->returnArg();

		$this->assertTrue(
			wpxa_sibling_free_is_active( 'x-articles-publisher/x-articles-publisher.php' )
		);
		wpxa_run_uninstall();
		$this->assertSame( 0, $this->delete_option_calls );
	}
}
