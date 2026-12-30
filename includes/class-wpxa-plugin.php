<?php
/**
 * Main plugin bootstrap.
 *
 * @package WPXA
 */

namespace WPXA;

use WPXA\Admin\Settings;
use WPXA\Auth\OAuth;
use WPXA\Editor\Editor;
use WPXA\Frontend\Crosslink;
use WPXA\Publish\Meta;
use WPXA\Publish\Publisher;
use WPXA\Publish\Rest_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates plugin lifecycle and feature bootstrapping.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether boot() has already wired hooks for this request.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Get the singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Activation: retire legacy Free installs and seed defaults.
	 */
	public static function activate(): void {
		if ( function_exists( 'wpxa_deactivate_legacy_free_plugins' ) ) {
			wpxa_deactivate_legacy_free_plugins();
		}

		$settings = get_option( 'wpxa_settings', null );
		if ( ! is_array( $settings ) ) {
			update_option( 'wpxa_settings', Settings::defaults() );
		}
	}

	/**
	 * Deactivation hook (no destructive cleanup).
	 */
	public static function deactivate(): void {
		// Intentionally empty; uninstall.php removes data.
	}

	/**
	 * Boot runtime hooks (idempotent — dual Free load must not double-register).
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Translations are auto-loaded by WordPress.org since WP 4.6; no load_plugin_textdomain().

		add_action( 'init', array( Meta::class, 'register' ) );

		$publisher = new Publisher();
		$publisher->register();

		( new Rest_Controller( $publisher ) )->register();
		( new Crosslink() )->register();

		if ( is_admin() ) {
			( new Settings() )->register();
			( new OAuth() )->register();
			( new Editor() )->register();
		}
	}
}
