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

/*
 * Standalone Pro bundles this core and deactivates Free itself. Never define
 * Free constants or boot when Pro owns the stack — Pro may still load later
 * alphabetically after radiancelux-*.
 */
if ( wpxa_pro_plugin_is_active() ) {
	register_activation_hook(
		__FILE__,
		static function (): void {
			wpxa_deactivate_legacy_free_plugins();
		}
	);
	return;
}

$wpxa_constants_owned = ! defined( 'WPXA_VERSION' );

if ( $wpxa_constants_owned ) {
	define( 'WPXA_VERSION', '1.1.4' );
	define( 'WPXA_FILE', __FILE__ );
	define( 'WPXA_DIR', plugin_dir_path( __FILE__ ) );
	define( 'WPXA_URL', plugin_dir_url( __FILE__ ) );
	define( 'WPXA_BASENAME', plugin_basename( __FILE__ ) );

	// Legacy Free may still load after us and redefine without guards.
	wpxa_begin_legacy_redefine_suppression();
}

require_once WPXA_DIR . 'includes/class-wpxa-autoloader.php';
WPXA\Autoloader::register();

/*
 * Always deactivate legacy Free from this file's activation hook. When a legacy
 * copy loaded first, its older Plugin::activate may already be in memory — the
 * procedural call still retires those installs before seeding defaults.
 */
register_activation_hook(
	__FILE__,
	static function (): void {
		wpxa_deactivate_legacy_free_plugins();
		WPXA\Plugin::activate();
	}
);
register_deactivation_hook( __FILE__, array( WPXA\Plugin::class, 'deactivate' ) );

/*
 * Always try to retire legacy Free copies (activation + every request) so a
 * dual-active state cannot persist across page loads.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		wpxa_deactivate_legacy_free_plugins();
	},
	0
);

wpxa_register_legacy_free_admin_notice();

if ( $wpxa_constants_owned ) {
	add_action(
		'plugins_loaded',
		static function (): void {
			WPXA\Plugin::instance()->boot();
		}
	);
} else {
	/*
	 * Another Free copy already defined WPXA_* (legacy activated first). Do not
	 * double-boot this request; activation + plugins_loaded:0 deactivate legacy
	 * so the next request loads only this renamed plugin.
	 */
	add_action(
		'activated_plugin',
		static function ( string $plugin ): void {
			if ( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' !== $plugin ) {
				return;
			}
			wpxa_deactivate_legacy_free_plugins();
		}
	);
}
