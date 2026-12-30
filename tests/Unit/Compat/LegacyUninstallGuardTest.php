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
		$GLOBALS['wpxa_legacy_uninstall_snapshot'] = null;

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
	}

	protected function tearDown(): void {
		$GLOBALS['wpxa_legacy_uninstall_snapshot'] = null;
		parent::tearDown();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_snapshot_and_restore_round_trip_for_legacy_basename(): void {
		$this->options['wpxa_settings']    = array( 'default_title' => 'KEEP-ME' );
		$this->options['wpxa_tokens']      = array( 'access_token' => 'enc-token' );
		$this->options['wpxa_crypto_key']  = 'site-key-material';
		$this->post_meta[42]['_wpxa_url']  = 'https://x.com/i/article/1';

		global $wpdb;
		$wpdb = new class() {
			public string $postmeta = 'wp_postmeta';

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			/**
			 * @return array<int,array<string,mixed>>
			 */
			public function get_results( string $query, $output = OBJECT ): array {
				return array(
					array(
						'post_id'    => 42,
						'meta_key'   => '_wpxa_url',
						'meta_value' => 'https://x.com/i/article/1',
					),
				);
			}
		};

		wpxa_legacy_uninstall_snapshot( 'x-articles-publisher/x-articles-publisher.php' );
		$this->assertIsArray( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );

		// Simulate legacy uninstall wipe.
		unset( $this->options['wpxa_settings'], $this->options['wpxa_tokens'], $this->options['wpxa_crypto_key'] );
		unset( $this->post_meta[42]['_wpxa_url'] );
		$this->assertArrayNotHasKey( 'wpxa_settings', $this->options );
		$this->assertArrayNotHasKey( '_wpxa_url', $this->post_meta[42] ?? array() );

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
	public function test_renamed_plugin_uninstall_does_not_snapshot(): void {
		$this->options['wpxa_settings'] = array( 'default_title' => 'KEEP-ME' );

		global $wpdb;
		$wpdb = new class() {
			public string $postmeta = 'wp_postmeta';

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			public function get_results( string $query, $output = OBJECT ): array {
				return array();
			}
		};

		wpxa_legacy_uninstall_snapshot( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' );
		$this->assertNull( $GLOBALS['wpxa_legacy_uninstall_snapshot'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_register_hooks_wires_pre_uninstall_and_deleted_plugin(): void {
		$this->actions = array();
		wpxa_register_legacy_uninstall_guard();
		$this->assertNotEmpty( $this->actions['pre_uninstall_plugin'] ?? array() );
		$this->assertNotEmpty( $this->actions['deleted_plugin'] ?? array() );
		$this->assertArrayNotHasKey( 'uninstall_plugin', $this->actions );
	}
}
