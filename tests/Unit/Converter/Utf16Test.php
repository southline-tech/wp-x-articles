<?php
/**
 * UTF-16 offset helper tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Converter;

use WPXA\Converter\Utf16;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Converter\Utf16
 */
final class Utf16Test extends TestCase {

	public function test_ascii_length_matches_byte_length(): void {
		$this->assertSame( 5, Utf16::length( 'Hello' ) );
	}

	public function test_emoji_counts_as_two_utf16_units(): void {
		// U+1F600 😀 is a surrogate pair.
		$this->assertSame( 2, Utf16::length( '😀' ) );
		// H+i+space (3) + 😀 (2) + ! (1) = 6 UTF-16 units.
		$this->assertSame( 6, Utf16::length( 'Hi 😀!' ) );
	}

	public function test_substr_by_utf16_units(): void {
		$text = 'A😀B';
		$this->assertSame( '😀', Utf16::substr( $text, 1, 2 ) );
		$this->assertSame( 'B', Utf16::substr( $text, 3, 1 ) );
	}
}
