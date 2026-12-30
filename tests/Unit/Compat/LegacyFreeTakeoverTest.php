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
		if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
			define( 'WEEK_IN_SECONDS', 604800 );
		}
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
		Functions\when( 'set_transient' )->justReturn( true );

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
}
