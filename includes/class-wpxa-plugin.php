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
	 * Get the singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Activation: seed defaults.
	 */
	public static function activate(): void {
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
	 * Boot runtime hooks.
	 */
	public function boot(): void {
		load_plugin_textdomain(
			'wp-x-articles',
			false,
			dirname( WPXA_BASENAME ) . '/languages'
		);

		add_action( 'init', array( Meta::class, 'register' ) );

		$publisher = new Publisher();
		add_action( 'transition_post_status', array( $publisher, 'on_transition_post_status' ), 10, 3 );

		( new Rest_Controller( $publisher ) )->register();
		( new Crosslink() )->register();

		if ( is_admin() ) {
			( new Settings() )->register();
			( new OAuth() )->register();
			( new Editor() )->register();
		}
	}
}
