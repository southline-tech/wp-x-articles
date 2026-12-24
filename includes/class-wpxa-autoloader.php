<?php
/**
 * PSR-4 style autoloader for the WPXA namespace.
 *
 * Maps WPXA\* to includes/ using WordPress-style class-wpxa-*.php filenames
 * so the distributed plugin needs no Composer vendor/ runtime dependency.
 *
 * @package WPXA
 */

namespace WPXA;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autoload WPXA classes.
 */
final class Autoloader {

	/**
	 * Register the autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class file for the WPXA namespace.
	 *
	 * @param string $class Fully-qualified class name.
	 */
	public static function load( string $class ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$class_part = array_pop( $parts );

		$slug = strtolower( str_replace( '_', '-', $class_part ) );
		$file = 'class-wpxa-' . $slug . '.php';

		$subdir = '';
		if ( ! empty( $parts ) ) {
			$subdir = implode( '/', $parts ) . '/';
		}

		$path = WPXA_DIR . 'includes/' . $subdir . $file;
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
