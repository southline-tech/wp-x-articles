<?php
/**
 * WordPress HTTP API transport.
 *
 * @package WPXA
 */

namespace WPXA\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps wp_remote_request for production use.
 */
final class Wp_Http_Transport implements Http_Transport {

	/**
	 * {@inheritdoc}
	 */
	public function request( string $method, string $url, array $headers = array(), ?string $body = null ) {
		$args = array(
			'method'  => strtoupper( $method ),
			'headers' => $headers,
			'timeout' => 30,
		);

		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$raw_headers = wp_remote_retrieve_headers( $response );
		$normalized  = array();
		if ( is_array( $raw_headers ) ) {
			foreach ( $raw_headers as $key => $value ) {
				$normalized[ strtolower( (string) $key ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			}
		} elseif ( is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' ) ) {
			foreach ( $raw_headers->getAll() as $key => $value ) {
				$normalized[ strtolower( (string) $key ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			}
		}

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $normalized,
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);
	}
}
