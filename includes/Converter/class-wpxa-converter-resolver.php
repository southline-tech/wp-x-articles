<?php
/**
 * Resolves the active content converter implementation.
 *
 * Prefers Issue #2's full converter when present; otherwise the plain fallback.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Factory for Content_Converter instances.
 */
final class Converter_Resolver {

	/**
	 * Candidate FQCNs from Issue #2 (checked in order when they implement Content_Converter).
	 *
	 * @var string[]
	 */
	private const CANDIDATES = array(
		'\\WPXA\\Converter\\Html_To_Draft_Js_Converter',
		'\\WPXA\\Converter\\Post_Converter',
		'\\WPXA\\Converter\\Content_State_Converter',
	);

	/**
	 * Resolve a converter.
	 *
	 * @return Content_Converter
	 */
	public static function resolve(): Content_Converter {
		/**
		 * Allow tests or Issue #2 to inject a converter instance.
		 *
		 * @param Content_Converter|null $converter Converter or null.
		 */
		$injected = apply_filters( 'wpxa_content_converter', null );
		if ( $injected instanceof Content_Converter ) {
			return $injected;
		}

		foreach ( self::CANDIDATES as $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$instance = new $class();
			if ( $instance instanceof Content_Converter ) {
				return $instance;
			}
		}

		return new Plain_Paragraph_Converter();
	}
}
