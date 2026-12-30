<?php
/**
 * Free rename / Pro coexistence helpers (procedural; safe before autoload).
 *
 * @package WPXA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WPXA_PRO_BASENAME' ) ) {
	define( 'WPXA_PRO_BASENAME', 'x-articles-publisher-pro/x-articles-publisher-pro.php' );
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

if ( ! function_exists( 'wpxa_free_current_basename' ) ) {
	/**
	 * Basename for this Free main file when available.
	 */
	function wpxa_free_current_basename(): string {
		if ( defined( 'WPXA_FILE' ) ) {
			return plugin_basename( (string) WPXA_FILE );
		}
		return 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php';
	}
}

if ( ! function_exists( 'wpxa_pro_plugin_is_active' ) ) {
	/**
	 * Whether Standalone Pro is active or has already loaded its bundled core.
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

if ( ! function_exists( 'wpxa_ensure_plugin_functions' ) ) {
	/**
	 * Load plugin.php when deactivate_plugins() is needed outside wp-admin bootstrap.
	 */
	function wpxa_ensure_plugin_functions(): void {
		if ( function_exists( 'deactivate_plugins' ) ) {
			return;
		}
		if ( ! defined( 'ABSPATH' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
}

if ( ! function_exists( 'wpxa_deactivate_legacy_free_plugins' ) ) {
	/**
	 * Deactivate prior Free installs. Never touches Pro.
	 *
	 * @return array<int,string> Basenames that were deactivated.
	 */
	function wpxa_deactivate_legacy_free_plugins(): array {
		wpxa_ensure_plugin_functions();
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
		if ( ! empty( $network_found ) && function_exists( 'is_plugin_active_for_network' ) ) {
			deactivate_plugins( $network_found, true, true );
		}

		$deactivated = array_values( array_unique( array_merge( $found, $network_found ) ) );
		if ( ! empty( $deactivated ) ) {
			set_transient( 'wpxa_legacy_free_deactivated', $deactivated, WEEK_IN_SECONDS );
		}

		return $deactivated;
	}
}

if ( ! function_exists( 'wpxa_sibling_free_is_active' ) ) {
	/**
	 * Whether another Free basename (renamed or legacy) is still active.
	 *
	 * Used by uninstall to avoid wiping shared options while a sibling Free remains.
	 *
	 * @param string $uninstalling Basename being removed (may be empty).
	 */
	function wpxa_sibling_free_is_active( string $uninstalling = '' ): bool {
		$candidates = array_merge(
			array( 'radiancelux-article-publisher-for-x/radiancelux-article-publisher-for-x.php' ),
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

if ( ! function_exists( 'wpxa_begin_legacy_redefine_suppression' ) ) {
	/**
	 * Suppress "Constant WPXA_* already defined" warnings from unguarded legacy Free.
	 */
	function wpxa_begin_legacy_redefine_suppression(): void {
		if ( defined( 'WPXA_REDEFINE_SUPPRESSION_ACTIVE' ) && WPXA_REDEFINE_SUPPRESSION_ACTIVE ) {
			return;
		}
		define( 'WPXA_REDEFINE_SUPPRESSION_ACTIVE', true );

		set_error_handler(
			static function ( $errno, $errstr ) {
				if ( E_WARNING === $errno && is_string( $errstr ) && preg_match( '/^Constant WPXA_[A-Z_]+ already defined/', $errstr ) ) {
					return true;
				}
				return false;
			},
			E_WARNING
		);

		add_action(
			'plugins_loaded',
			static function () {
				if ( defined( 'WPXA_REDEFINE_SUPPRESSION_ACTIVE' ) && WPXA_REDEFINE_SUPPRESSION_ACTIVE ) {
					restore_error_handler();
				}
			},
			-9999
		);
	}
}

if ( ! function_exists( 'wpxa_register_legacy_free_admin_notice' ) ) {
	/**
	 * Show an admin notice after legacy Free plugins were auto-deactivated.
	 */
	function wpxa_register_legacy_free_admin_notice(): void {
		add_action(
			'admin_notices',
			static function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				$deactivated = get_transient( 'wpxa_legacy_free_deactivated' );
				if ( ! is_array( $deactivated ) || empty( $deactivated ) ) {
					return;
				}
				delete_transient( 'wpxa_legacy_free_deactivated' );

				$labels = array();
				foreach ( $deactivated as $basename ) {
					if ( 'wp-x-articles/wp-x-articles.php' === $basename ) {
						$labels[] = 'WP X Articles';
					} elseif ( 'x-articles-publisher/x-articles-publisher.php' === $basename ) {
						$labels[] = 'X Articles Publisher';
					} else {
						$labels[] = $basename;
					}
				}

				echo '<div class="notice notice-warning is-dismissible"><p>';
				echo esc_html(
					sprintf(
						/* translators: %s: comma-separated legacy plugin names */
						__( 'RadianceLux Article Publisher for X replaced an older Free install (%s), which has been deactivated. Your settings and X connection were kept. You can delete the old plugin folder when ready — deleting it while this plugin is active may erase shared data on older releases that lack an uninstall guard.', 'radiancelux-article-publisher-for-x' ),
						implode( ', ', $labels )
					)
				);
				echo '</p></div>';
			}
		);
	}
}
