<?php
/**
 * X API client tests with mocked transport.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit;

use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Api\Http_Transport;
use WPXA\Auth\Crypto;
use WPXA\Auth\Token_Store;

/**
 * Mock transport that records requests.
 */
final class RecordingTransport implements Http_Transport {

	/** @var array<int,array<string,mixed>> */
	public array $requests = array();

	/** @var callable|null */
	public $handler;

	/**
	 * {@inheritdoc}
	 */
	public function request( string $method, string $url, array $headers = array(), ?string $body = null ) {
		$this->requests[] = compact( 'method', 'url', 'headers', 'body' );
		if ( is_callable( $this->handler ) ) {
			return ( $this->handler )( $method, $url, $headers, $body );
		}
		return array(
			'status'  => 200,
			'headers' => array(),
			'body'    => '{}',
		);
	}
}

/**
 * @covers \WPXA\Api\Client
 */
final class ApiClientTest extends TestCase {

	private function connected_store(): Token_Store {
		$store = new Token_Store( new Crypto() );
		$store->save(
			array(
				'access_token'  => 'bearer-token',
				'refresh_token' => 'refresh',
				'expires_at'    => time() + 3600,
				'username'      => 'tester',
			)
		);
		return $store;
	}

	public function test_create_draft_posts_json_and_parses_201(): void {
		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 201,
				'headers' => array(),
				'body'    => wp_json_encode(
					array(
						'data' => array(
							'id'    => '1234567890',
							'title' => 'Hello',
						),
					)
				),
			);
		};

		$this->options['wpxa_settings'] = Settings::defaults();
		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );

		$payload = array(
			'title'         => 'Hello',
			'content_state' => array(
				'blocks'   => array(
					array(
						'type' => 'unstyled',
						'text' => 'Hi',
					),
				),
				'entities' => array(),
			),
		);

		$result = $client->create_draft( $payload );
		$this->assertIsArray( $result );
		$this->assertSame( '1234567890', $result['data']['id'] );

		$this->assertCount( 1, $transport->requests );
		$req = $transport->requests[0];
		$this->assertSame( 'POST', $req['method'] );
		$this->assertSame( 'https://api.x.com/2/articles/draft', $req['url'] );
		$this->assertSame( 'Bearer bearer-token', $req['headers']['Authorization'] );
		$this->assertSame( 'application/json', $req['headers']['Content-Type'] );
		$this->assertSame( $payload, json_decode( (string) $req['body'], true ) );
	}

	public function test_publish_posts_to_article_path(): void {
		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => wp_json_encode(
					array(
						'data' => array(
							'post_id' => '999',
						),
					)
				),
			);
		};

		$this->options['wpxa_settings'] = Settings::defaults();
		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
		$result = $client->publish( '42' );

		$this->assertSame( '999', $result['data']['post_id'] );
		$this->assertSame( 'https://api.x.com/2/articles/42/publish', $transport->requests[0]['url'] );
		$this->assertNull( $transport->requests[0]['body'] );
	}

	public function test_publish_rejects_invalid_article_id(): void {
		$transport = new RecordingTransport();
		$this->options['wpxa_settings'] = Settings::defaults();
		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
		$result = $client->publish( 'not-a-number' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_invalid_article_id', $result->get_error_code() );
		$this->assertCount( 0, $transport->requests );
	}

	public function test_me_parses_user_payload(): void {
		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => wp_json_encode(
					array(
						'data' => array(
							'id'       => '1',
							'username' => 'demo',
						),
					)
				),
			);
		};

		$this->options['wpxa_settings'] = Settings::defaults();
		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
		$result = $client->me();
		$this->assertSame( 'demo', $result['data']['username'] );
		$this->assertSame( 'https://api.x.com/2/users/me', $transport->requests[0]['url'] );
	}

	public function test_problem_json_error_includes_retry_after(): void {
		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 429,
				'headers' => array( 'retry-after' => '30' ),
				'body'    => wp_json_encode(
					array(
						'type'   => 'about:blank',
						'title'  => 'Too Many Requests',
						'detail' => 'Rate limited',
						'status' => 429,
					)
				),
			);
		};

		$this->options['wpxa_settings'] = Settings::defaults();
		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
		$result = $client->me();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$data = $result->get_error_data();
		$this->assertSame( 429, $data['status'] );
		$this->assertStringContainsString( 'rate limit', strtolower( (string) $data['detail'] ) );
		$this->assertStringContainsString( '30', (string) $data['detail'] );
		$this->assertSame( '30', $data['retry_after'] );
	}

	public function test_api_base_from_settings_requires_opt_in(): void {
		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => '{"data":{"id":"1","username":"x"}}',
			);
		};

		$crypto = new Crypto();
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'api_base' => 'https://mock.x.test' )
		);

		$client = new Client( $transport, $this->connected_store(), null, new Settings( $crypto ) );
		$client->me();
		// Custom bases are ignored unless WPXA_ALLOW_CUSTOM_API_BASE is defined.
		$this->assertSame( 'https://api.x.com/2/users/me', $transport->requests[0]['url'] );
	}

	public function test_api_base_custom_allowed_with_opt_in(): void {
		add_filter(
			'wpxa_allow_custom_api_base',
			static function () {
				return true;
			}
		);
		$this->assertTrue( Settings::allow_custom_api_base() );

		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => '{"data":{"id":"1","username":"x"}}',
			);
		};

		$crypto = new Crypto();
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'api_base' => 'https://mock.x.test' )
		);

		$client = new Client( $transport, $this->connected_store(), null, new Settings( $crypto ) );
		$client->me();
		$this->assertSame( 'https://mock.x.test/2/users/me', $transport->requests[0]['url'] );
	}

	public function test_api_error_omits_raw_response_body(): void {
		$transport = new RecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 500,
				'headers' => array(),
				'body'    => wp_json_encode(
					array(
						'title'  => 'Internal Error',
						'detail' => 'upstream blew up',
						'secret' => 'do-not-leak',
					)
				),
			);
		};

		$this->options['wpxa_settings'] = Settings::defaults();
		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
		$result = $client->me();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$data = $result->get_error_data();
		$this->assertIsArray( $data );
		$this->assertArrayNotHasKey( 'response', $data );
		$this->assertSame( 500, $data['status'] );
		$this->assertSame( 'upstream blew up', $data['detail'] );
	}
}
