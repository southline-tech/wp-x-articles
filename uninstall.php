<?php
/**
 * Uninstall X Articles Publisher.
 *
 * @package WPXA
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete plugin data for the current site (blog).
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
} else {
	wpxa_uninstall_for_blog();
}
