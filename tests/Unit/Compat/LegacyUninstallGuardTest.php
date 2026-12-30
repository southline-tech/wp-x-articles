<?php
/**
 * Legacy Free uninstall snapshot / restore guard.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Compat;

use Brain\Monkey\Functions;
use WPXA\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class LegacyUninstallGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once WPXA_DIR . 'includes/class-wpxa-compat.php';
		$GLOBALS['wpxa_legacy_uninstall_snapshot']          = null;
		$GLOBALS['wpxa_legacy_uninstall_guard_registered']  = null;
		$GLOBALS['wpxa_legacy_uninstall_guard_running']     = null;
		$GLOBALS['wpxa_legacy_uninstall_er_prev']           = null;

		Functions\when( 'plugin_basename' )->alias(
			static function ( $file ) {
				return (string) $file;
			}
		);
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'maybe_unserialize' )->alias(
			static function ( $value ) {
				if ( ! is_string( $value ) ) {
					return $value;
				}
				$out = @unserialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
				return false === $out && 'b:0;' !== $value ? $value : $out;
			}
		);
		Functions\when( 'remove_all_filters' )->alias(
			static function ( $hook ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
				return true;
			}
		);
		Functions\when( 'wp_slash' )->alias(
			static function ( $value ) {
				$slash = static function ( $v ) use ( &$slash ) {
					if ( is_array( $v ) ) {
						return array_map( $slash, $v );
					}
					if ( is_string( $v ) ) {
						return addslashes( $v );
					}
					return $v;
				};
				return $slash( $value );
			}
		);
		Functions\when( 'add_post_meta' )->alias(
			function ( $post_id, $key, $value, $unique = false ) {
				$post_id = (int) $post_id;
				$key     = (string) $key;
				if ( ! isset( $this->post_meta[ $post_id ][ $key ] ) ) {
					$this->post_meta[ $post_id ][ $key ] = $value;
					return true;
				}
				// Preserve duplicates as a list when a second row is added.
				$existing = $this->post_meta[ $post_id ][ $key ];
				if ( ! isset( $this->post_meta_multi[ $post_id ][ $key ] ) ) {
					$this->post_meta_multi[ $post_id ][ $key ] = array( $existing );
				}
				$this->post_meta_multi[ $post_id ][ $key ][] = $value;
				$this->post_meta[ $post_id ][ $key ]         = $value;
				return true;
			}
		);
	}

	/**
	 * Multi-value post meta rows accumulated by add_post_meta stubs.
	 *
	 * @var array<int,array<string,array<int,mixed>>>
	 */
	private array $post_meta_multi = array();

	protected function tearDown(): void {
		$GLOBALS['wpxa_legacy_uninstall_snapshot']         = null;
		$GLOBALS['wpxa_legacy_uninstall_guard_registered'] = null;
		$GLOBALS['wpxa_legacy_uninstall_guard_running']    = null;
		$GLOBALS['wpxa_legacy_uninstall_er_prev']          = null;
		$this->post_meta_multi                             = array();
		parent::tearDown();
	}

	/**
	 * @return object
	 */
	private function make_wpdb_with_meta( array $rows ) {
		return new class( $rows ) {
			public string $postmeta = 'wp_postmeta';
			/** @var array<int,array<string,mixed>> */
			private array $rows;

			public function __construct( array $rows ) {
				$this->rows = $rows;
			}

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			/**
			 * @return array<int,array<string,mixed>>
			 */
			public function get_results( string $query, $output = null ): array {
				return $this->rows;
			}
		};
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_snapshot_and_restore_round_trip_for_legacy_basename(): void {
		$this->options['wpxa_settings']   = array( 'default_title' => 'KEEP-ME' );
		$this->options['wpxa_tokens']     = array( 'access_token' => 'enc-token' );
		$this->options['wpxa_crypto_key'] = 'site-key-material';
		$this->post_meta[42]['_wpxa_url'] = 'https://x.com/i/article/1';

		global $wpdb;
		$wpdb = $this->make_wpdb_with_meta(
			array(
				array(
					'post_id'    => 42,
					'meta_key'   => '_wpxa_url',
					'meta_value' => 'https://x.com/i/article/1',
				),
			)
		);

		// Force the fallback path (no early include): WP_PLUGIN_DIR unset in this process.
		wpxa_legacy_uninstall_snapshot( 'x-articles-publisher/x-articles-publisher.php' );
		$this->assertIsArray( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );

		unset( $this->options['wpxa_settings'], $this->options['wpxa_tokens'], $this->options['wpxa_crypto_key'] );
		unset( $this->post_meta[42]['_wpxa_url'] );

		wpxa_legacy_uninstall_restore( 'x-articles-publisher/x-articles-publisher.php', false );

		$this->assertSame( array( 'default_title' => 'KEEP-ME' ), $this->options['wpxa_settings'] );
		$this->assertSame( array( 'access_token' => 'enc-token' ), $this->options['wpxa_tokens'] );
		$this->assertSame( 'site-key-material', $this->options['wpxa_crypto_key'] );
		$this->assertSame( 'https://x.com/i/article/1', $this->post_meta[42]['_wpxa_url'] );
		$this->assertNull( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_restore_preserves_backslashes_and_duplicate_meta_rows(): void {
		global $wpdb;
		$wpdb = $this->make_wpdb_with_meta(
			array(
				array(
					'post_id'    => 7,
					'meta_key'   => '_wpxa_path',
					'meta_value' => 'C:\\uploads\\article',
				),
				array(
					'post_id'    => 7,
					'meta_key'   => '_wpxa_path',
					'meta_value' => 'D:\\mirror\\article',
				),
			)
		);

		$state = array(
			'settings'   => array( 'present' => false ),
			'tokens'     => array( 'present' => false ),
			'crypto_key' => array( 'present' => false ),
			'postmeta'   => $wpdb->get_results( 'SELECT' ),
		);

		$this->post_meta       = array();
		$this->post_meta_multi = array();
		wpxa_restore_shared_state_for_blog( $state );

		$this->assertSame(
			array( addslashes( 'C:\\uploads\\article' ), addslashes( 'D:\\mirror\\article' ) ),
			$this->post_meta_multi[7]['_wpxa_path']
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_inline_restore_via_early_include_of_legacy_uninstall(): void {
		$plugins_root = sys_get_temp_dir() . '/wpxa-plugins-' . uniqid( '', true );
		$legacy_dir   = $plugins_root . '/x-articles-publisher';
		mkdir( $legacy_dir, 0777, true );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$legacy_dir . '/uninstall.php',
			'<?php
			if ( ! defined( "WP_UNINSTALL_PLUGIN" ) ) { exit; }
			delete_option( "wpxa_settings" );
			delete_option( "wpxa_tokens" );
			delete_option( "wpxa_crypto_key" );
			'
		);

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', $plugins_root );
		} else {
			$this->markTestSkipped( 'WP_PLUGIN_DIR already defined in this process.' );
		}

		$this->options['wpxa_settings']   = array( 'default_title' => 'INLINE-KEEP' );
		$this->options['wpxa_tokens']     = array( 'access_token' => 'enc' );
		$this->options['wpxa_crypto_key'] = 'key';

		global $wpdb;
		$wpdb = $this->make_wpdb_with_meta( array() );

		$plugin = 'x-articles-publisher/x-articles-publisher.php';
		wpxa_legacy_uninstall_snapshot( $plugin );

		// Early include + restore should have finished before this assertion — data intact,
		// snapshot cleared (covers direct uninstall_plugin() with no deleted_plugin).
		$this->assertNull( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );
		$this->assertSame( array( 'default_title' => 'INLINE-KEEP' ), $this->options['wpxa_settings'] );
		$this->assertSame( array( 'access_token' => 'enc' ), $this->options['wpxa_tokens'] );
		$this->assertSame( 'key', $this->options['wpxa_crypto_key'] );
		$this->assertTrue( defined( 'WP_UNINSTALL_PLUGIN' ) );

		// Cleanup temp files.
		unlink( $legacy_dir . '/uninstall.php' );
		rmdir( $legacy_dir );
		rmdir( $plugins_root );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_renamed_plugin_uninstall_does_not_snapshot(): void {
		$this->options['wpxa_settings'] = array( 'default_title' => 'KEEP-ME' );

		global $wpdb;
		$wpdb = $this->make_wpdb_with_meta( array() );

		wpxa_legacy_uninstall_snapshot( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' );
		$this->assertNull( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_register_hooks_are_idempotent_and_wire_pre_uninstall(): void {
		$this->actions = array();
		$GLOBALS['wpxa_legacy_uninstall_guard_registered'] = null;

		wpxa_register_legacy_uninstall_guard();
		wpxa_register_legacy_uninstall_guard();

		$this->assertCount( 1, $this->actions['pre_uninstall_plugin'] ?? array() );
		$this->assertCount( 1, $this->actions['deleted_plugin'] ?? array() );
		$this->assertArrayNotHasKey( 'uninstall_plugin', $this->actions );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_main_file_registers_guard_before_pro_idle_return(): void {
		$path = WPXA_DIR . 'radiancelux-article-publisher-for-x.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );

		$guard_pos = strpos( $src, 'wpxa_register_legacy_uninstall_guard()' );
		$idle_pos  = strpos( $src, 'wpxa_register_free_idle_under_pro_notice()' );
		$this->assertNotFalse( $guard_pos );
		$this->assertNotFalse( $idle_pos );
		$this->assertLessThan( $idle_pos, $guard_pos );
	}
}
