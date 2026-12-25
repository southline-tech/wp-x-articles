<?php
/**
 * Add-on pre-request transport hook tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Api;

use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Api\Media_Uploader;
use WPXA\Auth\Crypto;
use WPXA\Auth\Token_Store;
use WPXA\Tests\Unit\RecordingTransport;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Api\Client
 * @covers \WPXA\Api\Media_Uploader
 */
final class PreRequestHooksTest extends TestCase {

	/** @var string */
	private string $tmp_dir;

	protected function setUp(): void {
		parent::setUp();
		$this->options['wpxa_settings'] = Settings::defaults();
		$this->tmp_dir                  = sys_get_temp_dir() . '/wpxa-pre-' . uniqid( '', true );
		mkdir( $this->tmp_dir );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->tmp_dir . '/*' ) ?: array() as $file ) {
			unlink( $file );
		}
		if ( is_dir( $this->tmp_dir ) ) {
			rmdir( $this->tmp_dir );
		}
		parent::tearDown();
	}

	private function empty_store(): Token_Store {
		$store = new Token_Store( new Crypto() );
		$store->clear();
		return $store;
	}

	private function make_png(): string {
		$path = $this->tmp_dir . '/tiny.png';
		$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true );
		file_put_contents( $path, (string) $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	public function test_wpxa_pre_api_request_short_circuits_with_array(): void {
		$transport = new RecordingTransport();
		$client    = new Client( $transport, $this->empty_store(), null, new Settings( new Crypto() ) );

		add_filter(
			'wpxa_pre_api_request',
			static function ( $pre, $method, $path ) {
				unset( $pre );
				return array(
					'data' => array(
						'id'       => '42',
						'username' => 'addon',
						'method'   => $method,
						'path'     => $path,
					),
				);
			},
			10,
			6
		);

		$result = $client->me();
		$this->assertIsArray( $result );
		$this->assertSame( 'addon', $result['data']['username'] );
		$this->assertSame( 'GET', $result['data']['method'] );
		$this->assertSame( '/2/users/me', $result['data']['path'] );
		$this->assertCount( 0, $transport->requests );
	}

	public function test_wpxa_pre_api_request_short_circuits_with_wp_error(): void {
		$transport = new RecordingTransport();
		$client    = new Client( $transport, $this->empty_store(), null, new Settings( new Crypto() ) );

		add_filter(
			'wpxa_pre_api_request',
			static function () {
				return new \WP_Error( 'wpxa_addon_denied', 'Add-on blocked the request.' );
			}
		);

		$result = $client->me();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_addon_denied', $result->get_error_code() );
		$this->assertCount( 0, $transport->requests );
	}

	public function test_wpxa_pre_api_request_null_falls_through_to_token_store(): void {
		$transport = new RecordingTransport();
		$client    = new Client( $transport, $this->empty_store(), null, new Settings( new Crypto() ) );

		$saw = false;
		add_filter(
			'wpxa_pre_api_request',
			static function ( $pre ) use ( &$saw ) {
				$saw = true;
				return $pre; // null fallthrough.
			},
			10,
			6
		);

		$result = $client->me();
		$this->assertTrue( $saw );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_not_connected', $result->get_error_code() );
		$this->assertCount( 0, $transport->requests );
	}

	public function test_wpxa_pre_media_upload_short_circuits(): void {
		$transport = new MediaRecordingTransport();
		$uploader  = new Media_Uploader( $transport, $this->empty_store(), null, new Settings( new Crypto() ) );
		$path      = $this->make_png();

		add_filter(
			'wpxa_pre_media_upload',
			static function ( $pre, $file_path, $media_category ) {
				unset( $pre );
				return array(
					'media_id'       => 'media-from-addon',
					'media_category' => $media_category,
					'source'         => $file_path,
				);
			},
			10,
			3
		);

		$result = $uploader->upload_file( $path );
		$this->assertIsArray( $result );
		$this->assertSame( 'media-from-addon', $result['media_id'] );
		$this->assertSame( Media_Uploader::MEDIA_CATEGORY, $result['media_category'] );
		$this->assertSame( $path, $result['source'] );
		$this->assertCount( 0, $transport->requests );
	}
}
