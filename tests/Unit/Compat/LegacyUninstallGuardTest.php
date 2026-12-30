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

	/**
	 * Live `_wpxa_*` rows returned by the $wpdb mock during restore checks.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $live_meta_rows = array();

	/**
	 * Multi-value post meta rows accumulated by add_post_meta stubs.
	 *
	 * @var array<int,array<string,array<int,mixed>>>
	 */
	private array $post_meta_multi = array();

	protected function setUp(): void {
		parent::setUp();
		require_once WPXA_DIR . 'includes/class-wpxa-compat.php';
		$GLOBALS['wpxa_legacy_uninstall_snapshot']         = null;
		$GLOBALS['wpxa_legacy_uninstall_guard_registered'] = null;
		$this->live_meta_rows                               = array();
		$this->post_meta_multi                              = array();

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
				$raw     = is_string( $value ) ? stripslashes( $value ) : $value;
				$this->live_meta_rows[] = array(
					'post_id'    => $post_id,
					'meta_key'   => $key,
					'meta_value' => is_string( $raw ) ? $raw : (string) $raw,
				);
				if ( ! isset( $this->post_meta[ $post_id ][ $key ] ) ) {
					$this->post_meta[ $post_id ][ $key ] = $raw;
					return true;
				}
				$existing = $this->post_meta[ $post_id ][ $key ];
				if ( ! isset( $this->post_meta_multi[ $post_id ][ $key ] ) ) {
					$this->post_meta_multi[ $post_id ][ $key ] = array( $existing );
				}
				$this->post_meta_multi[ $post_id ][ $key ][] = $raw;
				$this->post_meta[ $post_id ][ $key ]         = $raw;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpxa_legacy_uninstall_snapshot']         = null;
		$GLOBALS['wpxa_legacy_uninstall_guard_registered'] = null;
		$this->live_meta_rows                               = array();
		$this->post_meta_multi                              = array();
		parent::tearDown();
	}

	private function bind_wpdb(): void {
		global $wpdb;
		$self = $this;
		$wpdb = new class( $self ) {
			public string $postmeta = 'wp_postmeta';
			private LegacyUninstallGuardTest $test;

			public function __construct( LegacyUninstallGuardTest $test ) {
				$this->test = $test;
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
				return $this->test->live_meta_rows_for_wpdb();
			}
		};
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function live_meta_rows_for_wpdb(): array {
		return $this->live_meta_rows;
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
		$this->live_meta_rows             = array(
			array(
				'post_id'    => 42,
				'meta_key'   => '_wpxa_url',
				'meta_value' => 'https://x.com/i/article/1',
			),
		);
		$this->bind_wpdb();

		wpxa_legacy_uninstall_snapshot( 'x-articles-publisher/x-articles-publisher.php' );
		$this->assertIsArray( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );

		unset( $this->options['wpxa_settings'], $this->options['wpxa_tokens'], $this->options['wpxa_crypto_key'] );
		unset( $this->post_meta[42]['_wpxa_url'] );
		$this->live_meta_rows = array();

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
		$this->live_meta_rows = array();
		$this->bind_wpdb();

		$state = array(
			'settings'   => array( 'present' => false ),
			'tokens'     => array( 'present' => false ),
			'crypto_key' => array( 'present' => false ),
			'postmeta'   => array(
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
			),
		);

		$this->post_meta       = array();
		$this->post_meta_multi = array();
		wpxa_restore_shared_state_for_blog( $state );

		$this->assertSame(
			array( 'C:\\uploads\\article', 'D:\\mirror\\article' ),
			$this->post_meta_multi[7]['_wpxa_path']
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_restore_does_not_duplicate_meta_when_guarded_uninstall_left_data(): void {
		$this->options['wpxa_settings']   = array( 'default_title' => 'KEEP-ME' );
		$this->options['wpxa_tokens']     = array( 'access_token' => 'enc-token' );
		$this->options['wpxa_crypto_key'] = 'site-key-material';
		$this->live_meta_rows             = array(
			array(
				'post_id'    => 1,
				'meta_key'   => '_wpxa_status',
				'meta_value' => 'published',
			),
			array(
				'post_id'    => 1,
				'meta_key'   => '_wpxa_status',
				'meta_value' => 'queued',
			),
		);
		$this->bind_wpdb();

		wpxa_legacy_uninstall_snapshot( 'x-articles-publisher/x-articles-publisher.php' );

		// Guarded legacy uninstall (Pro active) left shared data intact.
		$this->assertCount( 2, $this->live_meta_rows );
		wpxa_legacy_uninstall_restore( 'x-articles-publisher/x-articles-publisher.php', true );

		$this->assertCount( 2, $this->live_meta_rows );
		$this->assertSame( array( 'default_title' => 'KEEP-ME' ), $this->options['wpxa_settings'] );
		$this->assertSame( array( 'access_token' => 'enc-token' ), $this->options['wpxa_tokens'] );
		$this->assertSame( 'site-key-material', $this->options['wpxa_crypto_key'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_renamed_plugin_uninstall_does_not_snapshot(): void {
		$this->options['wpxa_settings'] = array( 'default_title' => 'KEEP-ME' );
		$this->bind_wpdb();

		wpxa_legacy_uninstall_snapshot( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' );
		$this->assertNull( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_register_hooks_are_idempotent_and_wire_pre_uninstall(): void {
		$this->actions                                         = array();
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

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_guard_source_does_not_include_foreign_uninstall_or_touch_error_reporting(): void {
		$path = WPXA_DIR . 'includes/class-wpxa-compat.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertStringNotContainsString( 'WP_UNINSTALL_PLUGIN', $src );
		$this->assertStringNotContainsString( 'error_reporting', $src );
		$this->assertStringNotContainsString( 'include_once', $src );
	}
}
