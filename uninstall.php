<?php
/**
 * Uninstall RadianceLux Article Publisher for X.
 *
 * @package WPXA
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Standalone Pro plugin basename (must match the Pro distribution folder/file).
 */
if ( ! defined( 'WPXA_PRO_BASENAME' ) ) {
	define( 'WPXA_PRO_BASENAME', 'x-articles-publisher-pro/x-articles-publisher-pro.php' );
}

/**
 * Whether Standalone Pro is active (site, network, or already loaded).
 *
 * When Free is deleted while Pro remains active, uninstall must not wipe
 * shared options / tokens / post meta Pro still needs.
 */
if ( ! function_exists( 'wpxa_pro_is_active' ) ) {
	/**
	 * @return bool True when Pro should keep shared Free data intact.
	 */
	function wpxa_pro_is_active(): bool {
		if ( defined( 'WPXAP_VERSION' ) ) {
			return true;
		}

		$basename = WPXA_PRO_BASENAME;
		$plugins  = get_option( 'active_plugins', array() );
		if ( is_array( $plugins ) && in_array( $basename, $plugins, true ) ) {
			return true;
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$sitewide = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $sitewide ) && isset( $sitewide[ $basename ] ) ) {
				return true;
			}
		}

		return false;
	}
}

/**
 * Delete plugin data for the current site (blog).
 */
if ( ! function_exists( 'wpxa_uninstall_for_blog' ) ) {
	/**
	 * Wipe Free options, transients, and `_wpxa_*` post meta for the current blog.
	 */
	function wpxa_uninstall_for_blog(): void {
		delete_option( 'wpxa_settings' );
		delete_option( 'wpxa_tokens' );
		delete_option( 'wpxa_crypto_key' );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_wpxa_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpxa_' ) . '%',
				$wpdb->esc_like( '_site_transient_wpxa_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_wpxa_' ) . '%'
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_wpxa_' ) . '%'
			)
		);
	}
}

/**
 * Run uninstall across the network (or single site), unless Pro is active.
 */
if ( ! function_exists( 'wpxa_run_uninstall' ) ) {
	/**
	 * Guarded uninstall entry point.
	 */
	function wpxa_run_uninstall(): void {
		if ( wpxa_pro_is_active() ) {
			return;
		}

		if ( is_multisite() ) {
			$wpxa_site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $wpxa_site_ids as $wpxa_site_id ) {
				switch_to_blog( (int) $wpxa_site_id );
				wpxa_uninstall_for_blog();
				restore_current_blog();
			}
			return;
		}

		wpxa_uninstall_for_blog();
	}
}

// Unit tests define WPXA_UNINSTALL_TEST_BOOTSTRAP so they can load helpers without wiping fixtures.
if ( ! defined( 'WPXA_UNINSTALL_TEST_BOOTSTRAP' ) ) {
	wpxa_run_uninstall();
}
