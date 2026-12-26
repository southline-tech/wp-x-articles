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
		$prefix_len = 3; // "s1:" or "o1:"
		$body       = substr( $encrypted, $prefix_len );
		$mid        = (int) max( 1, (int) floor( strlen( $body ) / 2 ) );
		$flip       = ( 'A' === $body[ $mid ] ) ? 'B' : 'A';
		$tampered   = substr( $encrypted, 0, $prefix_len ) . substr( $body, 0, $mid ) . $flip . substr( $body, $mid + 1 );
		$this->assertSame( '', $crypto->decrypt( $tampered ) );
	}

	public function test_persists_site_key_option(): void {
		$crypto = new Crypto();
		$crypto->encrypt( 'a' );
		$this->assertArrayHasKey( 'wpxa_crypto_key', $this->options );
		$this->assertNotSame( '', $this->options['wpxa_crypto_key'] );
	}

	public function test_is_encrypted_plaintext_is_false(): void {
		$crypto = new Crypto();
		$this->assertFalse( $crypto->is_encrypted( 'plain-client-secret' ) );
		$this->assertFalse( $crypto->is_encrypted( '' ) );
	}

	public function test_is_encrypted_valid_ciphertext_is_true(): void {
		$crypto    = new Crypto();
		$encrypted = $crypto->encrypt( 'plain-client-secret' );
		$this->assertNotSame( '', $encrypted );
		$this->assertTrue( $crypto->is_encrypted( $encrypted ) );
	}

	public function test_is_encrypted_tampered_or_invalid_prefix_is_false(): void {
		$crypto    = new Crypto();
		$encrypted = $crypto->encrypt( 'token' );
		// Flip a character in the ciphertext body (not trailing base64 padding), so
		// decode still succeeds but the MAC/tag check fails closed.
		$prefix_len = 3; // "s1:" or "o1:"
		$body       = substr( $encrypted, $prefix_len );
		$mid        = (int) max( 1, (int) floor( strlen( $body ) / 2 ) );
		$flip       = ( 'A' === $body[ $mid ] ) ? 'B' : 'A';
		$tampered   = substr( $encrypted, 0, $prefix_len ) . substr( $body, 0, $mid ) . $flip . substr( $body, $mid + 1 );

		$this->assertNotSame( $encrypted, $tampered );
		$this->assertFalse( $crypto->is_encrypted( $tampered ) );
		$this->assertFalse( $crypto->is_encrypted( 's1:not-valid-base64!!!' ) );
		$this->assertFalse( $crypto->is_encrypted( 'o1:not-valid-base64!!!' ) );
		$this->assertFalse( $crypto->is_encrypted( 'x1:looks-prefixed-but-wrong' ) );
	}
}
