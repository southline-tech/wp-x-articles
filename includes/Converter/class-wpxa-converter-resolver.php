<?php
/**
 * Resolves the active content converter implementation.
 *
 * Prefers Issue #2's Html_To_Draft_Js_Converter (via adapter); otherwise the
 * plain-paragraph fallback.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

use WPXA\Admin\Settings;
use WPXA\Api\Media_Uploader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Factory for Content_Converter instances.
 */
final class Converter_Resolver {

	/**
	 * Resolve a converter.
	 *
	 * @param Media_Uploader|null $media    Uploader for cover/inline images.
	 * @param Settings|null       $settings Settings.
	 * @return Content_Converter
	 */
	public static function resolve( ?Media_Uploader $media = null, ?Settings $settings = null ): Content_Converter {
		/**
		 * Allow tests to inject a converter instance.
		 *
		 * @param Content_Converter|null $converter Converter or null.
		 */
		$injected = apply_filters( 'wpxa_content_converter', null );
		if ( $injected instanceof Content_Converter ) {
			return $injected;
		}

		if ( class_exists( Html_To_Draft_Js_Converter::class ) ) {
			$inner = new Html_To_Draft_Js_Converter();
			if ( $inner instanceof Converter_Interface ) {
				return new Html_Draft_Js_Adapter( $inner, $media, $settings ?? new Settings() );
			}
		}

		return new Plain_Paragraph_Converter( $settings );
	}
}
