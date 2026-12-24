<?php
/**
 * Encrypt and decrypt secrets for option storage.
 *
 * Prefers libsodium secretbox; falls back to OpenSSL AES-256-GCM.
 * Key material: wp_salt( 'auth' ) plus a random site key in option wpxa_crypto_key.
 *
 * @package WPXA
 */

namespace WPXA\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Symmetric encryption helper for credentials and tokens.
 */
final class Crypto {

	private const PREFIX_SODIUM  = 's1:';
	private const PREFIX_OPENSSL = 'o1:';

	/**
	 * Encrypt a plaintext string.
	 *
	 * @param string $plaintext Value to encrypt.
	 * @return string Encoded ciphertext (empty string on empty input).
	 */
	public function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			return '';
		}

		$key = $this->derived_key();

		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			return self::PREFIX_SODIUM . base64_encode( $nonce . $ciphertext );
		}

		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv         = random_bytes( 12 );
			$tag        = '';
			$ciphertext = openssl_encrypt(
				$plaintext,
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				'',
				16
			);
			if ( false === $ciphertext ) {
				return '';
			}
			return self::PREFIX_OPENSSL . base64_encode( $iv . $tag . $ciphertext );
		}

		return '';
	}

	/**
	 * Decrypt a previously encrypted string.
	 *
	 * @param string $payload Encoded ciphertext.
	 * @return string Plaintext, or empty string on failure.
	 */
	public function decrypt( string $payload ): string {
		if ( '' === $payload ) {
			return '';
		}

		$key = $this->derived_key();

		if ( 0 === strpos( $payload, self::PREFIX_SODIUM ) ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
				return '';
			}
			$raw = base64_decode( substr( $payload, strlen( self::PREFIX_SODIUM ) ), true );
			if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$nonce      = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain      = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );
			return false === $plain ? '' : $plain;
		}

		if ( 0 === strpos( $payload, self::PREFIX_OPENSSL ) ) {
			if ( ! function_exists( 'openssl_decrypt' ) ) {
				return '';
			}
			$raw = base64_decode( substr( $payload, strlen( self::PREFIX_OPENSSL ) ), true );
			if ( false === $raw || strlen( $raw ) < 28 ) {
				return '';
			}
			$iv         = substr( $raw, 0, 12 );
			$tag        = substr( $raw, 12, 16 );
			$ciphertext = substr( $raw, 28 );
			$plain      = openssl_decrypt(
				$ciphertext,
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				$iv,
				$tag
			);
			return false === $plain ? '' : $plain;
		}

		return '';
	}

	/**
	 * Whether a value looks like valid ciphertext produced by encrypt().
	 *
	 * Checks for an s1: or o1: prefix and verifies decrypt() succeeds
	 * with a non-empty plaintext under the current site key.
	 *
	 * @param string $value Candidate ciphertext or plaintext.
	 */
	public function is_encrypted( string $value ): bool {
		if ( '' === $value ) {
			return false;
		}

		$has_prefix = ( 0 === strpos( $value, self::PREFIX_SODIUM ) )
			|| ( 0 === strpos( $value, self::PREFIX_OPENSSL ) );

		if ( ! $has_prefix ) {
			return false;
		}

		return '' !== $this->decrypt( $value );
	}

	/**
	 * Derive a 32-byte key from WP salts and a site-specific key.
	 */
	private function derived_key(): string {
		$site_key = $this->site_key();
		$material = (string) wp_salt( 'auth' ) . '|' . $site_key;
		return hash( 'sha256', $material, true );
	}

	/**
	 * Ensure a random site key exists and return it.
	 */
	private function site_key(): string {
		$key = get_option( 'wpxa_crypto_key', '' );
		if ( is_string( $key ) && '' !== $key ) {
			return $key;
		}

		$key = bin2hex( random_bytes( 32 ) );
		update_option( 'wpxa_crypto_key', $key, false );
		return $key;
	}
}
