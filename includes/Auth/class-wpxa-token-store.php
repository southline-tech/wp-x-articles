<?php
/**
 * Encrypted persistence for OAuth tokens.
 *
 * @package WPXA
 */

namespace WPXA\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the wpxa_tokens option.
 */
final class Token_Store {

	public const OPTION = 'wpxa_tokens';

	/**
	 * Crypto helper.
	 *
	 * @var Crypto
	 */
	private Crypto $crypto;

	/**
	 * @param Crypto|null $crypto Optional crypto instance.
	 */
	public function __construct( ?Crypto $crypto = null ) {
		$this->crypto = $crypto ?? new Crypto();
	}

	/**
	 * Whether a usable access token is stored.
	 */
	public function is_connected(): bool {
		$tokens = $this->get();
		return '' !== ( $tokens['access_token'] ?? '' );
	}

	/**
	 * Get decrypted token fields.
	 *
	 * @return array{access_token:string,refresh_token:string,expires_at:int,scope:string,user_id:string,username:string}
	 */
	public function get(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$access  = isset( $raw['access_token'] ) ? (string) $raw['access_token'] : '';
		$refresh = isset( $raw['refresh_token'] ) ? (string) $raw['refresh_token'] : '';

		return array(
			'access_token'  => $this->crypto->decrypt( $access ),
			'refresh_token' => $this->crypto->decrypt( $refresh ),
			'expires_at'    => isset( $raw['expires_at'] ) ? (int) $raw['expires_at'] : 0,
			'scope'         => isset( $raw['scope'] ) ? (string) $raw['scope'] : '',
			'user_id'       => isset( $raw['user_id'] ) ? (string) $raw['user_id'] : '',
			'username'      => isset( $raw['username'] ) ? (string) $raw['username'] : '',
		);
	}

	/**
	 * Persist tokens (encrypting secrets).
	 *
	 * @param array<string,mixed> $tokens Token fields.
	 */
	public function save( array $tokens ): void {
		$existing = $this->get();
		$merged   = array_merge( $existing, $tokens );

		$payload = array(
			'access_token'  => $this->crypto->encrypt( (string) ( $merged['access_token'] ?? '' ) ),
			'refresh_token' => $this->crypto->encrypt( (string) ( $merged['refresh_token'] ?? '' ) ),
			'expires_at'    => (int) ( $merged['expires_at'] ?? 0 ),
			'scope'         => sanitize_text_field( (string) ( $merged['scope'] ?? '' ) ),
			'user_id'       => sanitize_text_field( (string) ( $merged['user_id'] ?? '' ) ),
			'username'      => sanitize_text_field( (string) ( $merged['username'] ?? '' ) ),
		);

		update_option( self::OPTION, $payload, false );
	}

	/**
	 * Clear stored tokens (mark disconnected).
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Persist a token endpoint response.
	 *
	 * @param array<string,mixed> $response Decoded token JSON.
	 * @param array<string,mixed> $extra    Extra fields (user_id, username).
	 */
	public function save_from_token_response( array $response, array $extra = array() ): void {
		$expires_in = isset( $response['expires_in'] ) ? (int) $response['expires_in'] : 7200;
		$data       = array(
			'access_token'  => (string) ( $response['access_token'] ?? '' ),
			'refresh_token' => (string) ( $response['refresh_token'] ?? '' ),
			'expires_at'    => time() + max( 0, $expires_in ),
			'scope'         => (string) ( $response['scope'] ?? '' ),
		);

		if ( isset( $extra['user_id'] ) ) {
			$data['user_id'] = (string) $extra['user_id'];
		}
		if ( isset( $extra['username'] ) ) {
			$data['username'] = (string) $extra['username'];
		}

		// Keep previous refresh token if the response omitted a rotated one.
		if ( '' === $data['refresh_token'] ) {
			$current = $this->get();
			$data['refresh_token'] = $current['refresh_token'];
		}

		$this->save( $data );
	}
}
