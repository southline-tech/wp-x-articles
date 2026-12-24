<?php
/**
 * UTF-16 code-unit helpers for DraftJS offsets.
 *
 * DraftJS (and X Articles content_state) measure offset/length in UTF-16
 * code units. Surrogate pairs (emoji, some CJK) count as two units.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * UTF-16 length utilities.
 */
final class Utf16 {

	/**
	 * Count UTF-16 code units in a UTF-8 string.
	 *
	 * @param string $text UTF-8 text.
	 */
	public static function length( string $text ): int {
		if ( '' === $text ) {
			return 0;
		}

		$utf16 = mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
		if ( false === $utf16 ) {
			return strlen( $text );
		}

		return (int) ( strlen( $utf16 ) / 2 );
	}

	/**
	 * Slice a UTF-8 string by UTF-16 code-unit offsets.
	 *
	 * @param string $text   UTF-8 text.
	 * @param int    $offset Start in UTF-16 units.
	 * @param int    $length Length in UTF-16 units (or null = to end).
	 */
	public static function substr( string $text, int $offset, ?int $length = null ): string {
		if ( '' === $text || $offset < 0 ) {
			return '';
		}

		$utf16 = mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
		if ( false === $utf16 ) {
			return '';
		}

		$total = (int) ( strlen( $utf16 ) / 2 );
		if ( $offset >= $total ) {
			return '';
		}

		if ( null === $length ) {
			$length = $total - $offset;
		}

		if ( $length <= 0 ) {
			return '';
		}

		$slice = substr( $utf16, $offset * 2, $length * 2 );
		$out   = mb_convert_encoding( $slice, 'UTF-8', 'UTF-16LE' );

		return false === $out ? '' : $out;
	}
}
