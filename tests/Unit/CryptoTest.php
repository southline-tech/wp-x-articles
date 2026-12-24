<?php
/**
 * Crypto round-trip tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit;

use WPXA\Auth\Crypto;

/**
 * @covers \WPXA\Auth\Crypto
 */
final class CryptoTest extends TestCase {

	public function test_encrypt_decrypt_round_trip(): void {
		$crypto = new Crypto();
		$plain  = 'super-secret-token-value-123';

		$encrypted = $crypto->encrypt( $plain );
		$this->assertNotSame( '', $encrypted );
		$this->assertNotSame( $plain, $encrypted );
		$this->assertSame( $plain, $crypto->decrypt( $encrypted ) );
	}

	public function test_empty_plaintext_returns_empty(): void {
		$crypto = new Crypto();
		$this->assertSame( '', $crypto->encrypt( '' ) );
		$this->assertSame( '', $crypto->decrypt( '' ) );
	}

	public function test_tampered_payload_fails_closed(): void {
		$crypto    = new Crypto();
		$encrypted = $crypto->encrypt( 'token' );
		$tampered  = substr( $encrypted, 0, -2 ) . 'xx';
		$this->assertSame( '', $crypto->decrypt( $tampered ) );
	}

	public function test_persists_site_key_option(): void {
		$crypto = new Crypto();
		$crypto->encrypt( 'a' );
		$this->assertArrayHasKey( 'wpxa_crypto_key', $this->options );
		$this->assertNotSame( '', $this->options['wpxa_crypto_key'] );
	}
}
