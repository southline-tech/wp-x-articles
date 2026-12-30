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

define( 'WPXA_VERSION', '1.1.4' );
define( 'WPXA_FILE', __FILE__ );
define( 'WPXA_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPXA_URL', plugin_dir_url( __FILE__ ) );
define( 'WPXA_BASENAME', plugin_basename( __FILE__ ) );

require_once WPXA_DIR . 'includes/class-wpxa-autoloader.php';
WPXA\Autoloader::register();

register_activation_hook( __FILE__, array( WPXA\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( WPXA\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		WPXA\Plugin::instance()->boot();
	}
);