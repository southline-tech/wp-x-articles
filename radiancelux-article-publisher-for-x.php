<?php
/**
 * Plugin Name:       RadianceLux Article Publisher for X
 * Plugin URI:        https://github.com/southline-tech/wp-x-articles
 * Description:       Publish WordPress posts as native X Articles via the official X API v2.
 * Version:           1.1.4
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Radiance Lux Technologies LLC
 * Author URI:        https://radiancelux.tech
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       radiancelux-article-publisher-for-x
 * Domain Path:       /languages
 *
 * @package WPXA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wpxa-compat.php';

$wpxa_is_bundled_pro_core = wpxa_is_bundled_pro_core( __FILE__ );

/*
 * Protect shared options if an older Free uninstall.php runs. Register even when
 * this Free install is idle under Pro — otherwise deleting v1.1.3 wipes data Pro
 * still needs. Idempotent if Pro’s bundled core also registers the same guard.
 */
wpxa_register_legacy_uninstall_guard();

/*
 * Standalone Free must not boot when Pro already owns the stack. Pro may load
 * later alphabetically; check active_plugins / WPXAP_VERSION up front.
 *
 * Bundled core under x-articles-publisher-pro/ must still boot — that copy is
 * how Pro provides Free functionality (see class-wpxa-compat.php header).
 */
if ( ! $wpxa_is_bundled_pro_core && wpxa_pro_plugin_is_active() ) {
	wpxa_register_free_idle_under_pro_notice();
	return;
}

$wpxa_constants_owned = ! defined( 'WPXA_VERSION' );

if ( $wpxa_constants_owned ) {
	define( 'WPXA_VERSION', '1.1.4' );
	define( 'WPXA_FILE', __FILE__ );
	define( 'WPXA_DIR', plugin_dir_path( __FILE__ ) );
	define( 'WPXA_URL', plugin_dir_url( __FILE__ ) );
	define( 'WPXA_BASENAME', plugin_basename( __FILE__ ) );
}

require_once WPXA_DIR . 'includes/class-wpxa-autoloader.php';
WPXA\Autoloader::register();

if ( ! $wpxa_is_bundled_pro_core ) {
	/*
	 * Always deactivate legacy Free from this file's activation hook. When a
	 * legacy copy loaded first, its older Plugin::activate may already be in
	 * memory — the procedural call still retires those installs first.
	 */
	register_activation_hook(
		__FILE__,
		static function (): void {
			wpxa_deactivate_legacy_free_plugins();
			WPXA\Plugin::activate();
		}
	);
	register_deactivation_hook( __FILE__, array( WPXA\Plugin::class, 'deactivate' ) );

	// Admin only — never load wp-admin/includes/plugin.php on the front end.
	add_action( 'admin_init', 'wpxa_deactivate_legacy_free_plugins', 1 );

	wpxa_register_legacy_free_admin_notice();
	wpxa_register_legacy_activate_link_guards();
}

if ( $wpxa_constants_owned ) {
	add_action(
		'plugins_loaded',
		static function (): void {
			WPXA\Plugin::instance()->boot();
		}
	);
} elseif ( ! $wpxa_is_bundled_pro_core ) {
	/*
	 * Another Free copy already defined WPXA_* (legacy activated first). Do not
	 * double-boot this request; activation + admin_init deactivate legacy so
	 * the next request loads only this renamed plugin.
	 */
	add_action(
		'activated_plugin',
		static function ( string $plugin ): void {
			if ( WPXA_FREE_BASENAME !== $plugin ) {
				return;
			}
			wpxa_deactivate_legacy_free_plugins();
		}
	);
}
