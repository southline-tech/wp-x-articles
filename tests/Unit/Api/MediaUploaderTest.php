<?php
/**
 * Media uploader unit tests with mocked HTTP transport.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Api;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Api\Http_Transport;
use WPXA\Api\Media_Uploader;
use WPXA\Auth\Crypto;
use WPXA\Auth\Token_Store;
use WPXA\Converter\Html_To_Draft_Js_Converter;
use WPXA\Tests\Unit\TestCase;

/**
 * Recording transport (mirrors ApiClientTest helper).
 */
final class MediaRecordingTransport implements Http_Transport {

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
 * @covers \WPXA\Api\Media_Uploader
 * @covers \WPXA\Api\Client::upload_media
 */
final class MediaUploaderTest extends TestCase {

	/** @var string */
	private string $tmp_dir;

	protected function setUp(): void {
		parent::setUp();
		$this->tmp_dir = sys_get_temp_dir() . '/wpxa-media-' . uniqid( '', true );
		mkdir( $this->tmp_dir );
		$this->options['wpxa_settings'] = Settings::defaults();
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

	private function uploader( MediaRecordingTransport $transport ): Media_Uploader {
		return new Media_Uploader( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
	}

	private function make_png( string $name, int $bytes = 128 ): string {
		$path = $this->tmp_dir . '/' . $name;
		// Minimal valid-enough PNG header + padding for size tests.
		$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true );
		$data = $png . str_repeat( "\0", max( 0, $bytes - strlen( (string) $png ) ) );
		file_put_contents( $path, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	public function test_simple_upload_posts_multipart_to_media_upload(): void {
		$path      = $this->make_png( 'small.png', 256 );
		$transport = new MediaRecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => wp_json_encode( array( 'data' => array( 'id' => '998877' ) ) ),
			);
		};

		$result = $this->uploader( $transport )->upload_file( $path, 'tweet_image', 'image/png' );
		$this->assertIsArray( $result );
		$this->assertSame( '998877', $result['media_id'] );
		$this->assertSame( 'tweet_image', $result['media_category'] );

		$this->assertCount( 1, $transport->requests );
		$req = $transport->requests[0];
		$this->assertSame( 'POST', $req['method'] );
		$this->assertSame( 'https://api.x.com/2/media/upload', $req['url'] );
		$this->assertSame( 'Bearer bearer-token', $req['headers']['Authorization'] );
		$this->assertStringContainsString( 'multipart/form-data; boundary=', $req['headers']['Content-Type'] );
		$this->assertStringContainsString( 'name="media_category"', (string) $req['body'] );
		$this->assertStringContainsString( 'tweet_image', (string) $req['body'] );
		$this->assertStringContainsString( 'name="media"', (string) $req['body'] );
	}

	public function test_client_upload_media_delegates(): void {
		$path      = $this->make_png( 'via-client.png', 128 );
		$transport = new MediaRecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 201,
				'headers' => array(),
				'body'    => wp_json_encode( array( 'data' => array( 'id' => '55' ) ) ),
			);
		};

		$client = new Client( $transport, $this->connected_store(), null, new Settings( new Crypto() ) );
		$result = $client->upload_media( $path );
		$this->assertSame( '55', $result['media_id'] );
	}

	public function test_unsupported_mime_returns_error_without_http(): void {
		$path = $this->tmp_dir . '/file.bmp';
		file_put_contents( $path, 'BM' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$transport = new MediaRecordingTransport();
		$result    = $this->uploader( $transport )->upload_file( $path, 'tweet_image', 'image/bmp' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_media_unsupported', $result->get_error_code() );
		$this->assertCount( 0, $transport->requests );
	}

	public function test_chunked_upload_for_large_file_when_no_image_editor(): void {
		// Force chunked path: large file + no wp_get_image_editor.
		$path = $this->make_png( 'large.png', Media_Uploader::MAX_SIMPLE_BYTES + 1024 );
		Functions\when( 'wp_get_image_editor' )->justReturn( new \WP_Error( 'nope', 'unavailable' ) );

		$transport = new MediaRecordingTransport();
		$transport->handler = static function ( $method, $url ) {
			if ( false !== strpos( $url, '/initialize' ) ) {
				return array(
					'status'  => 201,
					'headers' => array(),
					'body'    => wp_json_encode( array( 'data' => array( 'id' => 'chunk-1' ) ) ),
				);
			}
			if ( false !== strpos( $url, '/append' ) ) {
				return array(
					'status'  => 204,
					'headers' => array(),
					'body'    => '',
				);
			}
			if ( false !== strpos( $url, '/finalize' ) ) {
				return array(
					'status'  => 200,
					'headers' => array(),
					'body'    => wp_json_encode(
						array(
							'data' => array(
								'id'              => 'chunk-1',
								'processing_info' => array( 'state' => 'succeeded' ),
							),
						)
					),
				);
			}
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => '{}',
			);
		};

		$result = $this->uploader( $transport )->upload_file( $path, 'tweet_image', 'image/png' );
		$this->assertIsArray( $result );
		$this->assertSame( 'chunk-1', $result['media_id'] );

		$urls = array_column( $transport->requests, 'url' );
		$this->assertTrue( $this->any_contains( $urls, '/2/media/upload/initialize' ) );
		$this->assertTrue( $this->any_contains( $urls, '/append' ) );
		$this->assertTrue( $this->any_contains( $urls, '/finalize' ) );
	}

	public function test_upload_attachment_caches_media_id(): void {
		$path = $this->make_png( 'cached.png', 64 );
		$meta = array();

		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key, $single = true ) use ( &$meta ) {
				$k = $id . ':' . $key;
				return $meta[ $k ] ?? '';
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$meta ) {
				$meta[ $id . ':' . $key ] = $value;
				return true;
			}
		);

		$transport = new MediaRecordingTransport();
		$transport->handler = static function () {
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => wp_json_encode( array( 'data' => array( 'id' => 'cached-99' ) ) ),
			);
		};

		$uploader = $this->uploader( $transport );
		$first    = $uploader->upload_attachment( 42, 7 );
		$second   = $uploader->upload_attachment( 42, 7 );

		$this->assertSame( 'cached-99', $first['media_id'] );
		$this->assertSame( 'cached-99', $second['media_id'] );
		$this->assertCount( 1, $transport->requests );
		$this->assertSame( 'cached-99', $meta['42:_wpxa_media_id'] );
		$this->assertSame( 'cached-99', $meta['7:_wpxa_media_42'] );
	}

	public function test_featured_cover_and_inline_image_via_converter(): void {
		$cover_path  = $this->make_png( 'cover.png', 80 );
		$inline_path = $this->make_png( 'inline.png', 80 );
		$meta        = array();

		Functions\when( 'get_attached_file' )->alias(
			static function ( $id ) use ( $cover_path, $inline_path ) {
				if ( 100 === (int) $id ) {
					return $cover_path;
				}
				if ( 200 === (int) $id ) {
					return $inline_path;
				}
				return false;
			}
		);
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key, $single = true ) use ( &$meta ) {
				return $meta[ $id . ':' . $key ] ?? '';
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$meta ) {
				$meta[ $id . ':' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 100 );
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/image',
					'attrs'       => array(
						'id'      => 200,
						'caption' => 'Caption text',
					),
					'innerBlocks' => array(),
					'innerHTML'   => '<figure><img src="https://example.com/inline.png"/><figcaption>Caption text</figcaption></figure>',
					'innerContent'=> array(),
				),
			)
		);

		$transport = new MediaRecordingTransport();
		$transport->handler = static function () {
			static $n = 0;
			++$n;
			return array(
				'status'  => 200,
				'headers' => array(),
				'body'    => wp_json_encode( array( 'data' => array( 'id' => 'media-' . $n ) ) ),
			);
		};

		$uploader  = $this->uploader( $transport );
		$converter = new Html_To_Draft_Js_Converter();
		$result    = $converter->convert_post(
			(object) array(
				'ID'           => 9,
				'post_title'   => 'With media',
				'post_content' => '<!-- wp:image -->',
				'post_excerpt' => '',
			),
			array( 'media_uploader' => $uploader )
		);

		$this->assertSame(
			array(
				'media_category' => 'tweet_image',
				'media_id'       => 'media-2',
			),
			$result['cover_media']
		);

		$state = $result['content_state'];
		$image = null;
		foreach ( $state['entities'] as $entity ) {
			if ( 'image' === $entity['value']['type'] ) {
				$image = $entity;
				break;
			}
		}
		$this->assertNotNull( $image );
		$this->assertSame( 'immutable', $image['value']['mutability'] );
		$this->assertSame( 'Caption text', $image['value']['data']['caption'] );
		$this->assertSame( 'media-1', $image['value']['data']['media_items'][0]['media_id'] );
		$this->assertSame( 'tweet_image', $image['value']['data']['media_items'][0]['media_category'] );
	}

	public function test_failed_inline_upload_skips_gracefully(): void {
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/paragraph',
					'attrs'       => array(),
					'innerBlocks' => array(),
					'innerHTML'   => '<p>Keep me</p>',
					'innerContent'=> array( '<p>Keep me</p>' ),
				),
				array(
					'blockName'   => 'core/image',
					'attrs'       => array( 'id' => 999 ),
					'innerBlocks' => array(),
					'innerHTML'   => '',
					'innerContent'=> array(),
				),
			)
		);

		$transport = new MediaRecordingTransport();
		$uploader  = $this->uploader( $transport );
		$converter = new Html_To_Draft_Js_Converter();
		$result    = $converter->convert_post(
			(object) array(
				'ID'           => 3,
				'post_title'   => 'Skip img',
				'post_content' => '<!-- wp:paragraph -->',
				'post_excerpt' => '',
			),
			array( 'media_uploader' => $uploader )
		);

		$this->assertNull( $result['cover_media'] );
		$this->assertSame( 'Keep me', $result['content_state']['blocks'][0]['text'] );
		$this->assertNotEmpty( $result['notices'] );
		$this->assertCount( 0, $transport->requests );
	}

	/**
	 * @param array<int,string> $haystacks Haystacks.
	 * @param string            $needle    Needle.
	 */
	private function any_contains( array $haystacks, string $needle ): bool {
		foreach ( $haystacks as $h ) {
			if ( false !== strpos( (string) $h, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
