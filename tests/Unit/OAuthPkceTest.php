<?php
/**
 * OAuth PKCE and refresh tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit;

use WPXA\Admin\Settings;
use WPXA\Api\Http_Transport;
use WPXA\Auth\Crypto;
use WPXA\Auth\OAuth;
use WPXA\Auth\Token_Store;
use Brain\Monkey\Functions;

/**
 * @covers \WPXA\Auth\OAuth
 * @covers \WPXA\Auth\Token_Store
 */
final class OAuthPkceTest extends TestCase {

	public function test_code_challenge_is_s256_base64url(): void {
		$verifier  = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~';
		$challenge = OAuth::code_challenge( $verifier );
		$expected  = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );

		$this->assertSame( $expected, $challenge );
		$this->assertDoesNotMatchRegularExpression( '#[+/=]#', $challenge );
	}

	public function test_generate_code_verifier_length_and_charset(): void {
		$verifier = OAuth::generate_code_verifier();
		$this->assertGreaterThanOrEqual( 43, strlen( $verifier ) );
		$this->assertLessThanOrEqual( 128, strlen( $verifier ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9\-_]+$/', $verifier );
	}

	public function test_build_authorize_url_includes_required_params(): void {
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'client_id' => 'client-123' )
		);

		$oauth = new OAuth( new Token_Store( new Crypto() ), new Settings( new Crypto() ) );
		$url   = $oauth->build_authorize_url( 'state-xyz', 'challenge-abc' );

		$this->assertIsString( $url );
		$this->assertStringStartsWith( OAuth::AUTHORIZE_URL . '?', $url );

		$query = array();
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( 'code', $query['response_type'] );
		$this->assertSame( 'client-123', $query['client_id'] );
		$this->assertSame( OAuth::SCOPES, $query['scope'] );
		$this->assertSame( 'state-xyz', $query['state'] );
		$this->assertSame( 'challenge-abc', $query['code_challenge'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertStringContainsString( 'admin-post.php', $query['redirect_uri'] );
		$this->assertStringContainsString( 'wpxa_oauth_callback', $query['redirect_uri'] );
	}

	public function test_exchange_code_uses_basic_auth_for_confidential_client(): void {
		$crypto = new Crypto();
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'client_id'     => 'cid',
				'client_secret' => $crypto->encrypt( 'csecret' ),
			)
		);

		$captured = array();
		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'access_token'  => 'access-1',
							'refresh_token' => 'refresh-1',
							'expires_in'    => 7200,
							'scope'         => OAuth::SCOPES,
						)
					),
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return (int) ( $response['response']['code'] ?? 0 );
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return (string) ( $response['body'] ?? '' );
			}
		);
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );

		$oauth  = new OAuth( new Token_Store( $crypto ), new Settings( $crypto ) );
		$result = $oauth->exchange_code( 'auth-code', 'verifier-1' );

		$this->assertIsArray( $result );
		$this->assertSame( 'access-1', $result['access_token'] );
		$this->assertSame( OAuth::TOKEN_URL, $captured['url'] );
		$this->assertSame( 'POST', $captured['args']['method'] );
		$this->assertArrayHasKey( 'Authorization', $captured['args']['headers'] );
		$this->assertSame(
			'Basic ' . base64_encode( 'cid:csecret' ),
			$captured['args']['headers']['Authorization']
		);
		$this->assertStringContainsString( 'grant_type=authorization_code', $captured['args']['body'] );
		$this->assertStringContainsString( 'code_verifier=verifier-1', $captured['args']['body'] );
		$this->assertStringNotContainsString( 'client_id=', $captured['args']['body'] );
	}

	public function test_ensure_fresh_access_token_refreshes_and_persists_rotation(): void {
		$crypto = new Crypto();
		$store  = new Token_Store( $crypto );
		$store->save(
			array(
				'access_token'  => 'old-access',
				'refresh_token' => 'old-refresh',
				'expires_at'    => time() - 10,
				'scope'         => OAuth::SCOPES,
			)
		);

		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'client_id'     => 'cid',
				'client_secret' => $crypto->encrypt( 'csecret' ),
			)
		);

		Functions\when( 'wp_remote_request' )->alias(
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'access_token'  => 'new-access',
							'refresh_token' => 'rotated-refresh',
							'expires_in'    => 7200,
							'scope'         => OAuth::SCOPES,
						)
					),
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return (int) ( $response['response']['code'] ?? 0 );
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return (string) ( $response['body'] ?? '' );
			}
		);
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		$oauth  = new OAuth( $store, new Settings( $crypto ) );
		$result = $oauth->ensure_fresh_access_token();
		$this->assertTrue( $result );

		$tokens = $store->get();
		$this->assertSame( 'new-access', $tokens['access_token'] );
		$this->assertSame( 'rotated-refresh', $tokens['refresh_token'] );
		$this->assertGreaterThan( time(), $tokens['expires_at'] );
	}

	public function test_refresh_invalid_grant_clears_tokens(): void {
		$crypto = new Crypto();
		$store  = new Token_Store( $crypto );
		$store->save(
			array(
				'access_token'  => 'old-access',
				'refresh_token' => 'old-refresh',
				'expires_at'    => time() - 10,
			)
		);

		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'client_id' => 'cid' )
		);

		Functions\when( 'wp_remote_request' )->alias(
			static function () {
				return array(
					'response' => array( 'code' => 400 ),
					'body'     => wp_json_encode(
						array(
							'error'             => 'invalid_grant',
							'error_description' => 'refresh failed',
						)
					),
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return (int) ( $response['response']['code'] ?? 0 );
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return (string) ( $response['body'] ?? '' );
			}
		);
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		$oauth  = new OAuth( $store, new Settings( $crypto ) );
		$result = $oauth->ensure_fresh_access_token();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertFalse( $store->is_connected() );
	}

	public function test_refresh_5xx_does_not_clear_tokens(): void {
		$crypto = new Crypto();
		$store  = new Token_Store( $crypto );
		$store->save(
			array(
				'access_token'  => 'old-access',
				'refresh_token' => 'old-refresh',
				'expires_at'    => time() - 10,
			)
		);

		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'client_id' => 'cid' )
		);

		Functions\when( 'wp_remote_request' )->alias(
			static function () {
				return array(
					'response' => array( 'code' => 503 ),
					'body'     => wp_json_encode(
						array(
							'error'             => 'temporarily_unavailable',
							'error_description' => 'try again',
						)
					),
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return (int) ( $response['response']['code'] ?? 0 );
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return (string) ( $response['body'] ?? '' );
			}
		);
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		$oauth  = new OAuth( $store, new Settings( $crypto ) );
		$result = $oauth->ensure_fresh_access_token();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertTrue( $store->is_connected() );
		$tokens = $store->get();
		$this->assertSame( 'old-access', $tokens['access_token'] );
		$this->assertSame( 'old-refresh', $tokens['refresh_token'] );
	}

	public function test_refresh_network_error_does_not_clear_tokens(): void {
		$crypto = new Crypto();
		$store  = new Token_Store( $crypto );
		$store->save(
			array(
				'access_token'  => 'old-access',
				'refresh_token' => 'old-refresh',
				'expires_at'    => time() - 10,
			)
		);

		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'client_id' => 'cid' )
		);

		Functions\when( 'wp_remote_request' )->alias(
			static function () {
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Timeout' );
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		$oauth  = new OAuth( $store, new Settings( $crypto ) );
		$result = $oauth->ensure_fresh_access_token();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertTrue( $store->is_connected() );
	}
}
