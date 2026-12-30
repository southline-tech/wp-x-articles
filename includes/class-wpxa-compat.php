<?php
/**
 * Free rename / Pro coexistence helpers (procedural; safe before autoload).
 *
 * Bundled Pro core detection (keep in sync with the Pro packaging step):
 * - Pro ships this Free core under `x-articles-publisher-pro/` (typically
 *   `core/…`) and loads it itself.
 * - Pro’s build strips the WordPress `Plugin Name:` header from that copy so
 *   WordPress does not list it as a second installable plugin.
 * - This Free code treats a main file living under `/x-articles-publisher-pro/`
 *   as the bundled copy and must still boot when Pro includes it. Standalone
 *   Free installs (outside that directory) stay idle while Pro is active.
 *
 * @package WPXA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WPXA_PRO_BASENAME' ) ) {
	define( 'WPXA_PRO_BASENAME', 'x-articles-publisher-pro/x-articles-publisher-pro.php' );
}

if ( ! defined( 'WPXA_FREE_BASENAME' ) ) {
	define( 'WPXA_FREE_BASENAME', 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' );
}

if ( ! function_exists( 'wpxa_free_legacy_basenames' ) ) {
	/**
	 * Prior Free plugin basenames that share WPXA_* state with this install.
	 *
	 * @return array<int,string>
	 */
	function wpxa_free_legacy_basenames(): array {
		return array(
			'x-articles-publisher/x-articles-publisher.php',
			'wp-x-articles/wp-x-articles.php',
		);
	}
}

if ( ! function_exists( 'wpxa_is_bundled_pro_core' ) ) {
	/**
	 * Whether $file is Pro’s bundled Free core (not a standalone Free install).
	 *
	 * @param string $file Absolute path to this main plugin file.
	 */
	function wpxa_is_bundled_pro_core( string $file ): bool {
		$normalized = str_replace( '\\', '/', $file );
		return false !== strpos( $normalized, '/x-articles-publisher-pro/' );
	}
}

if ( ! function_exists( 'wpxa_pro_plugin_is_active' ) ) {
	/**
	 * Whether Standalone Pro is active or has already loaded.
	 */
	function wpxa_pro_plugin_is_active(): bool {
		if ( defined( 'WPXAP_VERSION' ) ) {
			return true;
		}

		if ( defined( 'WPXA_FILE' ) ) {
			$file = str_replace( '\\', '/', (string) WPXA_FILE );
			if ( false !== strpos( $file, '/x-articles-publisher-pro/' ) ) {
				return true;
			}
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

if ( ! function_exists( 'wpxa_installed_legacy_free_basenames' ) ) {
	/**
	 * Legacy Free basenames still present on disk (active or not).
	 *
	 * @return array<int,string>
	 */
	function wpxa_installed_legacy_free_basenames(): array {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return array();
		}

		$found = array();
		foreach ( wpxa_free_legacy_basenames() as $basename ) {
			if ( is_readable( WP_PLUGIN_DIR . '/' . $basename ) ) {
				$found[] = $basename;
			}
		}

		return $found;
	}
}

if ( ! function_exists( 'wpxa_legacy_free_label' ) ) {
	/**
	 * Human label for a legacy Free basename.
	 *
	 * @param string $basename Plugin basename.
	 */
	function wpxa_legacy_free_label( string $basename ): string {
		if ( 'wp-x-articles/wp-x-articles.php' === $basename ) {
			return 'WP X Articles';
		}
		if ( 'x-articles-publisher/x-articles-publisher.php' === $basename ) {
			return 'X Articles Publisher';
		}
		return $basename;
	}
}

if ( ! function_exists( 'wpxa_deactivate_legacy_free_plugins' ) ) {
	/**
	 * Deactivate prior Free installs. Never touches Pro.
	 *
	 * Admin / activation only — does not load wp-admin/includes/plugin.php on
	 * ordinary front-end requests.
	 *
	 * @return array<int,string> Basenames that were deactivated.
	 */
	function wpxa_deactivate_legacy_free_plugins(): array {
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			if ( ! is_admin() ) {
				return array();
			}
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			return array();
		}

		$legacy = wpxa_free_legacy_basenames();
		$found  = array();

		$plugins = get_option( 'active_plugins', array() );
		if ( is_array( $plugins ) ) {
			foreach ( $legacy as $basename ) {
				if ( in_array( $basename, $plugins, true ) ) {
					$found[] = $basename;
				}
			}
		}

		$network_found = array();
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$sitewide = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $sitewide ) ) {
				foreach ( $legacy as $basename ) {
					if ( isset( $sitewide[ $basename ] ) ) {
						$network_found[] = $basename;
					}
				}
			}
		}

		if ( empty( $found ) && empty( $network_found ) ) {
			return array();
		}

		if ( ! empty( $found ) ) {
			deactivate_plugins( $found, true, false );
		}
		if ( ! empty( $network_found ) ) {
			deactivate_plugins( $network_found, true, true );
		}

		return array_values( array_unique( array_merge( $found, $network_found ) ) );
	}
}

if ( ! function_exists( 'wpxa_sibling_free_is_active' ) ) {
	/**
	 * Whether another Free basename (renamed or legacy) remains active.
	 *
	 * Used by uninstall to avoid wiping shared options while a sibling Free remains.
	 *
	 * @param string $uninstalling Basename being removed (may be empty).
	 */
	function wpxa_sibling_free_is_active( string $uninstalling = '' ): bool {
		$candidates = array_merge(
			array( WPXA_FREE_BASENAME ),
			wpxa_free_legacy_basenames()
		);

		$plugins = get_option( 'active_plugins', array() );
		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}

		foreach ( $candidates as $basename ) {
			if ( '' !== $uninstalling && $basename === $uninstalling ) {
				continue;
			}
			if ( in_array( $basename, $plugins, true ) ) {
				return true;
			}
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$sitewide = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $sitewide ) ) {
				foreach ( $candidates as $basename ) {
					if ( '' !== $uninstalling && $basename === $uninstalling ) {
						continue;
					}
					if ( isset( $sitewide[ $basename ] ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wpxa_register_free_idle_under_pro_notice' ) ) {
	/**
	 * Admin notice when standalone Free is installed but Pro owns the stack.
	 */
	function wpxa_register_free_idle_under_pro_notice(): void {
		add_action(
			'admin_notices',
			static function (): void {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-info"><p>';
				echo esc_html__(
					'RadianceLux Article Publisher for X is installed but idle because X Articles Publisher Pro is active and already provides this functionality.',
					'radiancelux-article-publisher-for-x'
				);
				echo '</p></div>';
			}
		);
	}
}

if ( ! function_exists( 'wpxa_option_snapshot' ) ) {
	/**
	 * Snapshot one option without treating "missing" as a stored value.
	 *
	 * @param string $key Option name.
	 * @return array{present:bool,value?:mixed}
	 */
	function wpxa_option_snapshot( string $key ): array {
		$sentinel = new \stdClass();
		$value    = get_option( $key, $sentinel );
		if ( $value === $sentinel ) {
			return array( 'present' => false );
		}
		return array(
			'present' => true,
			'value'   => $value,
		);
	}
}

if ( ! function_exists( 'wpxa_capture_shared_state_for_blog' ) ) {
	/**
	 * Capture shared Free options + `_wpxa_*` post meta for the current blog.
	 *
	 * Kept in request memory only (see legacy uninstall guard). Values match
	 * what is already stored in the database (tokens remain encrypted).
	 *
	 * @return array{settings:array{present:bool,value?:mixed},tokens:array{present:bool,value?:mixed},crypto_key:array{present:bool,value?:mixed},postmeta:array<int,array<string,mixed>>}
	 */
	function wpxa_capture_shared_state_for_blog(): array {
		global $wpdb;

		$output = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_wpxa_' ) . '%'
			),
			$output
		);

		return array(
			'settings'   => wpxa_option_snapshot( 'wpxa_settings' ),
			'tokens'     => wpxa_option_snapshot( 'wpxa_tokens' ),
			'crypto_key' => wpxa_option_snapshot( 'wpxa_crypto_key' ),
			'postmeta'   => is_array( $meta ) ? $meta : array(),
		);
	}
}

if ( ! function_exists( 'wpxa_restore_option_unfiltered' ) ) {
	/**
	 * Write an option without Settings API sanitize callbacks.
	 *
	 * register_setting() attaches sanitize_option_{$name} filters that assume an
	 * admin form POST. Restoring a snapshot must bypass those.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Stored value.
	 */
	function wpxa_restore_option_unfiltered( string $option, $value ): void {
		$hook = 'sanitize_option_' . $option;
		remove_all_filters( $hook );
		update_option( $option, $value );
	}
}

if ( ! function_exists( 'wpxa_restore_shared_state_for_blog' ) ) {
	/**
	 * Restore a blog-level shared-state snapshot after a legacy uninstall wipe.
	 *
	 * Post meta rows are re-inserted with add_post_meta() (not update_post_meta())
	 * so duplicate meta_key rows stay distinct. Values are wp_slash()'d because
	 * add_post_meta() expects slashed input and the snapshot holds raw DB values.
	 *
	 * @param array<string,mixed> $state Snapshot from wpxa_capture_shared_state_for_blog().
	 */
	function wpxa_restore_shared_state_for_blog( array $state ): void {
		foreach ( array( 'settings' => 'wpxa_settings', 'tokens' => 'wpxa_tokens', 'crypto_key' => 'wpxa_crypto_key' ) as $field => $option ) {
			$snap = isset( $state[ $field ] ) && is_array( $state[ $field ] ) ? $state[ $field ] : array();
			if ( ! empty( $snap['present'] ) && array_key_exists( 'value', $snap ) ) {
				wpxa_restore_option_unfiltered( $option, $snap['value'] );
			}
		}

		$meta = isset( $state['postmeta'] ) && is_array( $state['postmeta'] ) ? $state['postmeta'] : array();
		foreach ( $meta as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['post_id'], $row['meta_key'] ) ) {
				continue;
			}
			$post_id  = (int) $row['post_id'];
			$meta_key = (string) $row['meta_key'];
			if ( $post_id <= 0 || 0 !== strpos( $meta_key, '_wpxa_' ) ) {
				continue;
			}
			$value = maybe_unserialize( $row['meta_value'] ?? '' );
			add_post_meta( $post_id, $meta_key, wp_slash( $value ) );
		}
	}
}

if ( ! function_exists( 'wpxa_capture_shared_state_all_blogs' ) ) {
	/**
	 * Capture shared state for every blog (multisite-aware).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	function wpxa_capture_shared_state_all_blogs(): array {
		$out = array();
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$out[ (int) $site_id ] = wpxa_capture_shared_state_for_blog();
				restore_current_blog();
			}
			return $out;
		}

		$blog_id         = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$out[ $blog_id ] = wpxa_capture_shared_state_for_blog();
		return $out;
	}
}

if ( ! function_exists( 'wpxa_restore_shared_state_all_blogs' ) ) {
	/**
	 * Restore shared state for every blog in a snapshot.
	 *
	 * @param array<int,array<string,mixed>> $blogs Snapshot map.
	 */
	function wpxa_restore_shared_state_all_blogs( array $blogs ): void {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			foreach ( $blogs as $site_id => $state ) {
				if ( ! is_array( $state ) ) {
					continue;
				}
				switch_to_blog( (int) $site_id );
				wpxa_restore_shared_state_for_blog( $state );
				restore_current_blog();
			}
			return;
		}

		foreach ( $blogs as $state ) {
			if ( is_array( $state ) ) {
				wpxa_restore_shared_state_for_blog( $state );
			}
			break;
		}
	}
}

if ( ! function_exists( 'wpxa_legacy_uninstall_soften_redefine_warning' ) ) {
	/**
	 * Soften E_WARNING briefly so WP’s later define( WP_UNINSTALL_PLUGIN ) is quiet.
	 *
	 * We may define WP_UNINSTALL_PLUGIN during pre_uninstall_plugin so we can
	 * include_once the legacy uninstall.php and restore before uninstall_plugin()
	 * returns. WordPress then calls define() again; that expected redefine warning
	 * is masked until restore / shutdown clears it.
	 */
	function wpxa_legacy_uninstall_soften_redefine_warning(): void {
		if ( isset( $GLOBALS['wpxa_legacy_uninstall_er_prev'] ) ) {
			return;
		}
		$GLOBALS['wpxa_legacy_uninstall_er_prev'] = error_reporting();
		error_reporting( (int) $GLOBALS['wpxa_legacy_uninstall_er_prev'] & ~E_WARNING );
	}
}

if ( ! function_exists( 'wpxa_legacy_uninstall_restore_error_reporting' ) ) {
	/**
	 * Undo wpxa_legacy_uninstall_soften_redefine_warning().
	 */
	function wpxa_legacy_uninstall_restore_error_reporting(): void {
		if ( ! isset( $GLOBALS['wpxa_legacy_uninstall_er_prev'] ) ) {
			return;
		}
		error_reporting( (int) $GLOBALS['wpxa_legacy_uninstall_er_prev'] );
		unset( $GLOBALS['wpxa_legacy_uninstall_er_prev'] );
	}
}

if ( ! function_exists( 'wpxa_legacy_uninstall_snapshot' ) ) {
	/**
	 * pre_uninstall_plugin: snapshot, run legacy wipe, restore before return.
	 *
	 * WordPress include_once’s uninstall.php then returns with no post-uninstall
	 * action when uninstall.php exists. Direct uninstall_plugin() therefore never
	 * reaches deleted_plugin. We include_once the legacy uninstall ourselves during
	 * this action (after snapshot), restore immediately, then WP’s later
	 * include_once is a no-op — covering both delete_plugins() and direct calls.
	 *
	 * @param string $plugin Plugin basename being uninstalled.
	 */
	function wpxa_legacy_uninstall_snapshot( $plugin ): void {
		$plugin = plugin_basename( (string) $plugin );
		if ( ! in_array( $plugin, wpxa_free_legacy_basenames(), true ) ) {
			return;
		}
		if ( ! empty( $GLOBALS['wpxa_legacy_uninstall_guard_running'] ) ) {
			return;
		}

		/*
		 * Request-scoped memory only. No temp options/files; tokens stay in their
		 * existing encrypted option form while held here.
		 */
		$GLOBALS['wpxa_legacy_uninstall_snapshot'] = array(
			'plugin' => $plugin,
			'blogs'  => wpxa_capture_shared_state_all_blogs(),
		);

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// Cannot include uninstall.php here; restore after uninstall_plugin returns.
			add_action( 'shutdown', 'wpxa_legacy_uninstall_restore_from_shutdown', 0 );
			return;
		}

		$uninstall_file = WP_PLUGIN_DIR . '/' . dirname( $plugin ) . '/uninstall.php';
		if ( ! is_readable( $uninstall_file ) ) {
			// No uninstall.php wipe to intercept.
			$GLOBALS['wpxa_legacy_uninstall_snapshot'] = null;
			return;
		}

		$defined_by_us = false;
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', $plugin );
			$defined_by_us = true;
		}

		if ( function_exists( 'wp_register_plugin_realpath' ) ) {
			wp_register_plugin_realpath( WP_PLUGIN_DIR . '/' . $plugin );
		}

		$GLOBALS['wpxa_legacy_uninstall_guard_running'] = true;
		include_once $uninstall_file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
		wpxa_legacy_uninstall_restore( $plugin );
		$GLOBALS['wpxa_legacy_uninstall_guard_running'] = false;

		if ( $defined_by_us ) {
			// WP will define( WP_UNINSTALL_PLUGIN ) again after this action returns.
			wpxa_legacy_uninstall_soften_redefine_warning();
			add_action( 'shutdown', 'wpxa_legacy_uninstall_restore_error_reporting', 0 );
		}
	}
}

if ( ! function_exists( 'wpxa_legacy_uninstall_restore' ) ) {
	/**
	 * Restore shared data after a legacy Free uninstall wipe (idempotent).
	 *
	 * Called immediately after the guarded include of legacy uninstall.php, and
	 * again from deleted_plugin / shutdown as a safety net when the early path
	 * could not run.
	 *
	 * @param string $plugin  Plugin basename that was uninstalled/deleted.
	 * @param bool   $deleted Whether the plugin files were removed (unused).
	 */
	function wpxa_legacy_uninstall_restore( $plugin, $deleted = false ): void {
		unset( $deleted );
		wpxa_legacy_uninstall_restore_error_reporting();

		$plugin = plugin_basename( (string) $plugin );
		$snap   = isset( $GLOBALS['wpxa_legacy_uninstall_snapshot'] ) && is_array( $GLOBALS['wpxa_legacy_uninstall_snapshot'] )
			? $GLOBALS['wpxa_legacy_uninstall_snapshot']
			: null;
		$GLOBALS['wpxa_legacy_uninstall_snapshot'] = null;

		if ( ! is_array( $snap ) ) {
			return;
		}
		if ( ( $snap['plugin'] ?? '' ) !== $plugin ) {
			return;
		}
		if ( ! in_array( $plugin, wpxa_free_legacy_basenames(), true ) ) {
			return;
		}

		$blogs = isset( $snap['blogs'] ) && is_array( $snap['blogs'] ) ? $snap['blogs'] : array();
		wpxa_restore_shared_state_all_blogs( $blogs );
	}
}

if ( ! function_exists( 'wpxa_legacy_uninstall_restore_from_shutdown' ) ) {
	/**
	 * shutdown safety net when snapshot could not be restored inline.
	 */
	function wpxa_legacy_uninstall_restore_from_shutdown(): void {
		$snap = isset( $GLOBALS['wpxa_legacy_uninstall_snapshot'] ) && is_array( $GLOBALS['wpxa_legacy_uninstall_snapshot'] )
			? $GLOBALS['wpxa_legacy_uninstall_snapshot']
			: null;
		if ( ! is_array( $snap ) ) {
			wpxa_legacy_uninstall_restore_error_reporting();
			return;
		}
		$plugin = isset( $snap['plugin'] ) ? (string) $snap['plugin'] : '';
		if ( '' === $plugin ) {
			$GLOBALS['wpxa_legacy_uninstall_snapshot'] = null;
			wpxa_legacy_uninstall_restore_error_reporting();
			return;
		}
		wpxa_legacy_uninstall_restore( $plugin );
	}
}

if ( ! function_exists( 'wpxa_register_legacy_uninstall_guard' ) ) {
	/**
	 * Guard shared data when an unguarded legacy Free uninstall.php runs.
	 *
	 * Flow:
	 * 1. pre_uninstall_plugin — snapshot, include_once legacy uninstall.php, restore
	 * 2. WordPress’s own include_once is a no-op; uninstall_plugin() returns with data intact
	 * 3. deleted_plugin / shutdown — idempotent safety net if the early path could not run
	 *
	 * Idempotent: safe when both idle Free and Pro’s bundled core call this.
	 * Only legacy Free basenames are guarded. Uninstalling this renamed Free
	 * plugin itself does not snapshot, so its wipe still runs normally.
	 */
	function wpxa_register_legacy_uninstall_guard(): void {
		if ( ! empty( $GLOBALS['wpxa_legacy_uninstall_guard_registered'] ) ) {
			return;
		}
		$GLOBALS['wpxa_legacy_uninstall_guard_registered'] = true;

		add_action( 'pre_uninstall_plugin', 'wpxa_legacy_uninstall_snapshot', 10, 1 );
		// Safety net for delete_plugins() if the early include path could not run.
		add_action( 'deleted_plugin', 'wpxa_legacy_uninstall_restore', 10, 2 );
	}
}

if ( ! function_exists( 'wpxa_register_legacy_free_admin_notice' ) ) {
	/**
	 * Persistent Plugins-screen notice while a legacy Free install remains on disk.
	 */
	function wpxa_register_legacy_free_admin_notice(): void {
		add_action(
			'admin_notices',
			static function (): void {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				if ( ! function_exists( 'get_current_screen' ) ) {
					return;
				}
				$screen = get_current_screen();
				if ( ! $screen || 'plugins' !== $screen->id ) {
					return;
				}

				$installed = wpxa_installed_legacy_free_basenames();
				if ( empty( $installed ) ) {
					return;
				}

				$labels = array_map( 'wpxa_legacy_free_label', $installed );

				echo '<div class="notice notice-info"><p>';
				echo esc_html(
					sprintf(
						/* translators: %s: comma-separated legacy plugin names */
						__( 'An older Free plugin (%s) is still installed but deactivated. You can delete it from the Plugins screen while RadianceLux Article Publisher for X is active — your settings and X connection will be kept.', 'radiancelux-article-publisher-for-x' ),
						implode( ', ', $labels )
					)
				);
				echo '</p></div>';
			}
		);
	}
}

if ( ! function_exists( 'wpxa_register_legacy_activate_link_guards' ) ) {
	/**
	 * Hide Activate for legacy Free while this renamed Free owns the stack.
	 *
	 * WordPress has no hook that blocks including another plugin’s main file on
	 * Activate; removing the link avoids the common path. Force-activation may
	 * still emit harmless WPXA_* redefinition warnings from unguarded legacy code.
	 */
	function wpxa_register_legacy_activate_link_guards(): void {
		foreach ( wpxa_free_legacy_basenames() as $basename ) {
			add_filter(
				'plugin_action_links_' . $basename,
				static function ( array $links ): array {
					unset( $links['activate'] );
					$links['wpxa_replaced'] = esc_html__( 'Replaced by RadianceLux Article Publisher for X', 'radiancelux-article-publisher-for-x' );
					return $links;
				}
			);
			add_filter(
				'network_admin_plugin_action_links_' . $basename,
				static function ( array $links ): array {
					unset( $links['activate'] );
					$links['wpxa_replaced'] = esc_html__( 'Replaced by RadianceLux Article Publisher for X', 'radiancelux-article-publisher-for-x' );
					return $links;
				}
			);
		}
	}
}
