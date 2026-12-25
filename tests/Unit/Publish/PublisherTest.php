<?php
/**
 * Publisher workflow tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Auth\Crypto;
use WPXA\Auth\Token_Store;
use WPXA\Compat\Kh_Author_Suite;
use WPXA\Converter\Converter_Resolver;
use WPXA\Publish\Decision;
use WPXA\Publish\Idempotency;
use WPXA\Publish\Meta;
use WPXA\Publish\Publisher;
use WPXA\Tests\Unit\RecordingTransport;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Publish\Publisher
 * @covers \WPXA\Converter\Html_Draft_Js_Adapter
 */
final class PublisherTest extends TestCase {

	/** @var string */
	private string $tmp_dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->tmp_dir = sys_get_temp_dir() . '/wpxa-pub-' . uniqid( '', true );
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

	/**
	 * @param array<string,mixed> $settings Settings overrides.
	 */
	private function make_publisher( array $settings = array(), ?callable $handler = null ): array {
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'default_mode' => 'publish',
				'post_types'   => array( 'post', 'kh_short_story' ),
			),
			$settings
		);

		$transport          = new RecordingTransport();
		$transport->handler = $handler ?? static function ( $method, $url ) {
			if ( false !== strpos( $url, '/media/upload' ) ) {
				static $n = 0;
				++$n;
				return array(
					'status'  => 200,
					'headers' => array(),
					'body'    => wp_json_encode( array( 'data' => array( 'id' => 'media-' . $n ) ) ),
				);
			}
			if ( false !== strpos( $url, '/articles/draft' ) ) {
				return array(
					'status'  => 201,
					'headers' => array(),
					'body'    => wp_json_encode(
						array(
							'data' => array(
								'id'    => '999888777',
								'title' => 'Hello',
							),
						)
					),
				);
			}
			if ( false !== strpos( $url, '/publish' ) ) {
				return array(
					'status'  => 200,
					'headers' => array(),
					'body'    => wp_json_encode(
						array(
							'data' => array(
								'post_id' => '555',
							),
						)
					),
				);
			}
			return array(
				'status'  => 500,
				'headers' => array(),
				'body'    => '{}',
			);
		};

		$tokens = new Token_Store( new Crypto() );
		$tokens->save(
			array(
				'access_token'  => 'token',
				'refresh_token' => 'refresh',
				'expires_at'    => time() + 3600,
				'username'      => 'tester',
			)
		);

		$settings_obj = new Settings( new Crypto() );
		$client       = new Client( $transport, $tokens, null, $settings_obj );
		$publisher    = new Publisher(
			$client,
			new Decision( $settings_obj, new Kh_Author_Suite( $settings_obj ) ),
			new Idempotency(),
			Converter_Resolver::resolve( $client->media_uploader(), $settings_obj ),
			$tokens,
			$settings_obj
		);

		return array( $publisher, $transport );
	}

	private function draft_request( RecordingTransport $transport ): ?array {
		foreach ( $transport->requests as $request ) {
			if ( false !== strpos( (string) $request['url'], '/articles/draft' ) ) {
				return $request;
			}
		}
		return null;
	}

	private function make_png( string $name ): string {
		$path = $this->tmp_dir . '/' . $name;
		$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true );
		file_put_contents( $path, (string) $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	public function test_draft_to_publish_creates_and_publishes(): void {
		/** @var Publisher $publisher */
		/** @var RecordingTransport $transport */
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post(
			array(
				'post_content' => '<p>Hello <strong>world</strong></p>',
			)
		);

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$draft = $this->draft_request( $transport );
		$this->assertNotNull( $draft );
		$body = json_decode( (string) $draft['body'], true );
		$this->assertSame( 'Test Post', $body['title'] );
		$this->assertNotEmpty( $body['content_state']['blocks'] );
		$this->assertArrayNotHasKey( 'notices', $body );
		$this->assertSame( '999888777', Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
		$this->assertSame( '555', Meta::get( (int) $post->ID, Meta::POST_ID ) );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertSame( 'https://x.com/i/article/999888777', Meta::get( (int) $post->ID, Meta::ARTICLE_URL ) );
		$this->assertNotSame( '', Meta::get( (int) $post->ID, Meta::PUBLISHED_AT ) );

		$urls = array_column( $transport->requests, 'url' );
		$this->assertTrue( $this->any_contains( $urls, '/articles/draft' ) );
		$this->assertTrue( $this->any_contains( $urls, '/articles/999888777/publish' ) );
	}

	public function test_gutenberg_blocks_flow_through_html_converter(): void {
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'    => 'core/heading',
					'attrs'        => array( 'level' => 1 ),
					'innerBlocks'  => array(),
					'innerHTML'    => '<h1>Hello heading</h1>',
					'innerContent' => array( '<h1>Hello heading</h1>' ),
				),
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '<p>Body text</p>',
					'innerContent' => array( '<p>Body text</p>' ),
				),
			)
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post(
			array(
				'post_content' => '<!-- wp:heading --><!-- wp:paragraph -->',
			)
		);

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$draft = $this->draft_request( $transport );
		$this->assertNotNull( $draft );
		$body   = json_decode( (string) $draft['body'], true );
		$types  = array_column( $body['content_state']['blocks'], 'type' );
		$texts  = array_column( $body['content_state']['blocks'], 'text' );
		$this->assertContains( 'header-one', $types );
		$this->assertContains( 'Hello heading', $texts );
		$this->assertContains( 'Body text', $texts );
	}

	public function test_canonical_footer_respects_setting(): void {
		Functions\when( 'get_permalink' )->justReturn( 'https://example.test/post-1' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		list( $publisher, $transport ) = $this->make_publisher( array( 'canonical_footer' => true ) );
		$post = $this->make_post( array( 'post_content' => '<p>Hello world</p>' ) );
		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$draft = $this->draft_request( $transport );
		$body  = json_decode( (string) $draft['body'], true );
		$texts = array_column( $body['content_state']['blocks'], 'text' );
		$joined = implode( "\n", $texts );
		$this->assertStringContainsString( 'Originally published at', $joined );
		$this->assertStringContainsString( 'https://example.test/post-1', $joined );
	}

	public function test_canonical_footer_omitted_when_disabled(): void {
		Functions\when( 'get_permalink' )->justReturn( 'https://example.test/post-1' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		list( $publisher, $transport ) = $this->make_publisher( array( 'canonical_footer' => false ) );
		$post = $this->make_post( array( 'post_content' => '<p>Hello world</p>' ) );
		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$draft  = $this->draft_request( $transport );
		$body   = json_decode( (string) $draft['body'], true );
		$joined = implode( "\n", array_column( $body['content_state']['blocks'], 'text' ) );
		$this->assertStringNotContainsString( 'Originally published at', $joined );
	}

	public function test_featured_cover_and_inline_image_via_media_uploader(): void {
		$cover_path  = $this->make_png( 'cover.png' );
		$inline_path = $this->make_png( 'inline.png' );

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
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 100 );
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'    => 'core/image',
					'attrs'        => array(
						'id'      => 200,
						'caption' => 'Caption text',
					),
					'innerBlocks'  => array(),
					'innerHTML'    => '<figure><img src="https://example.com/inline.png"/><figcaption>Caption text</figcaption></figure>',
					'innerContent' => array(),
				),
			)
		);

		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post(
			array(
				'post_content' => '<!-- wp:image -->',
			)
		);

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$media_urls = array();
		foreach ( $transport->requests as $request ) {
			if ( false !== strpos( (string) $request['url'], '/media/upload' ) ) {
				$media_urls[] = $request['url'];
			}
		}
		$this->assertCount( 2, $media_urls );

		$draft = $this->draft_request( $transport );
		$this->assertNotNull( $draft );
		$body = json_decode( (string) $draft['body'], true );
		$this->assertArrayHasKey( 'cover_media', $body );
		$this->assertSame( 'tweet_image', $body['cover_media']['media_category'] );
		$this->assertNotSame( '', $body['cover_media']['media_id'] );

		$image = null;
		foreach ( $body['content_state']['entities'] as $entity ) {
			if ( 'image' === $entity['value']['type'] ) {
				$image = $entity;
				break;
			}
		}
		$this->assertNotNull( $image );
		$this->assertSame( 'Caption text', $image['value']['data']['caption'] );
		$this->assertNotSame( '', $image['value']['data']['media_items'][0]['media_id'] );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
	}

	public function test_custom_x_title_is_sent_on_draft(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post( array( 'post_title' => 'WP Title', 'post_content' => '<p>Hi</p>' ) );
		Meta::set( (int) $post->ID, Meta::TITLE, 'Custom X Title' );

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$draft = $this->draft_request( $transport );
		$body  = json_decode( (string) $draft['body'], true );
		$this->assertSame( 'Custom X Title', $body['title'] );
	}

	public function test_future_to_publish_triggers(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'future', $post );

		$this->assertNotNull( $this->draft_request( $transport ) );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
	}

	public function test_publish_to_publish_is_idempotent_noop(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'publish', $post );

		$this->assertCount( 0, $transport->requests );
	}

	public function test_second_update_after_publish_does_not_call_api(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'draft', $post );
		$after_first = count( $transport->requests );
		$this->assertGreaterThanOrEqual( 2, $after_first );

		$publisher->on_transition_post_status( 'publish', 'draft', $post );
		$this->assertCount( $after_first, $transport->requests );
		$manual = $publisher->manual_publish( (int) $post->ID );
		$this->assertIsArray( $manual );
		$this->assertTrue( ! empty( $manual['skipped'] ) );
		$this->assertStringContainsString( 'do not sync to X yet', (string) $manual['message'] );
		$this->assertCount( $after_first, $transport->requests );
	}

	public function test_draft_mode_creates_draft_only(): void {
		list( $publisher, $transport ) = $this->make_publisher( array( 'default_mode' => 'draft' ) );
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$this->assertCount( 1, $transport->requests );
		$this->assertStringContainsString( '/articles/draft', $transport->requests[0]['url'] );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertSame( '', Meta::get( (int) $post->ID, Meta::POST_ID ) );
		$this->assertSame(
			'https://x.com/compose/articles/edit/999888777',
			Meta::get( (int) $post->ID, Meta::ARTICLE_URL )
		);
	}

	public function test_before_draft_payload_and_after_publish_hooks_fire(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();

		$seen_payload = null;
		add_filter(
			'wpxa_before_draft_payload',
			static function ( $payload, $filtered_post ) use ( &$seen_payload ) {
				$seen_payload = $payload;
				$payload['title'] = 'Filtered Title';
				return $payload;
			}
		);

		$after = null;
		add_action(
			'wpxa_after_publish',
			static function ( $post_id, $result ) use ( &$after ) {
				$after = array( $post_id, $result );
			}
		);

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$this->assertIsArray( $seen_payload );
		$draft = $this->draft_request( $transport );
		$this->assertSame( 'Filtered Title', json_decode( (string) $draft['body'], true )['title'] );
		$this->assertIsArray( $after );
		$this->assertSame( (int) $post->ID, $after[0] );
		$this->assertSame( '999888777', $after[1]['article_id'] );
	}

	public function test_api_failure_stores_error_without_throwing(): void {
		list( $publisher, $transport ) = $this->make_publisher(
			array(),
			static function () {
				return array(
					'status'  => 429,
					'headers' => array( 'retry-after' => '30' ),
					'body'    => wp_json_encode(
						array(
							'title'  => 'Too Many Requests',
							'detail' => 'Rate limited',
						)
					),
				);
			}
		);
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$this->assertSame( Meta::STATUS_FAILED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertStringContainsString( 'rate limit', strtolower( Meta::get( (int) $post->ID, Meta::LAST_ERROR ) ) );
		$this->assertStringContainsString( '30', Meta::get( (int) $post->ID, Meta::LAST_ERROR ) );
		$this->assertSame( '', Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
	}

	public function test_manual_publish_existing_draft(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::ARTICLE_ID, '424242' );
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, Meta::draft_url( '424242' ) );

		$result = $publisher->manual_publish_existing_draft( (int) $post->ID );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['ok'] );
		$this->assertCount( 1, $transport->requests );
		$this->assertStringContainsString( '/articles/424242/publish', $transport->requests[0]['url'] );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertSame( 'https://x.com/i/article/424242', Meta::get( (int) $post->ID, Meta::ARTICLE_URL ) );
		$this->assertSame( 'https://x.com/i/article/424242', $result['article_url'] );
	}

	/**
	 * Classic Editor first publish: transition runs before metabox save_post.
	 * Mode from $_POST must be hydrated so auto-publish is not skipped as manual.
	 */
	public function test_classic_first_publish_defers_until_meta_persisted(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		list( $publisher, $transport ) = $this->make_publisher( array( 'default_mode' => 'manual' ) );
		$post = $this->make_post(
			array(
				'post_type'    => 'kh_short_story',
				'post_status'  => 'publish',
				'post_content' => '<p>Story body</p>',
			)
		);

		$_POST['wpxa_meta_nonce'] = 'valid-nonce';
		$_POST['wpxa_mode']       = 'publish';
		$_POST['wpxa_title']      = 'Classic X Title';

		// transition_post_status fires before Classic save_post persists meta.
		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		// Must not publish yet (deferred), but mode/title should already be hydrated.
		$this->assertCount( 0, $transport->requests );
		$this->assertSame( 'publish', Meta::get( (int) $post->ID, Meta::MODE ) );
		$this->assertSame( 'Classic X Title', Meta::get( (int) $post->ID, Meta::TITLE ) );

		// Editor::save_meta_box (priority 5) then Publisher::on_save_post (priority 20).
		$publisher->on_save_post( (int) $post->ID, $post );

		$this->assertNotNull( $this->draft_request( $transport ) );
		$draft = $this->draft_request( $transport );
		$body  = json_decode( (string) $draft['body'], true );
		$this->assertSame( 'Classic X Title', $body['title'] );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );

		$_POST = array();
	}

	/**
	 * Gutenberg REST path: finish deferred publish on rest_after_insert_*.
	 */
	public function test_rest_after_insert_finishes_deferred_publish(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		list( $publisher, $transport ) = $this->make_publisher( array( 'default_mode' => 'manual' ) );
		$post = $this->make_post( array( 'post_content' => '<p>REST publish</p>' ) );

		// Use Classic nonce only to force deferral without defining REST_REQUEST.
		$_POST['wpxa_meta_nonce'] = 'nonce';
		$_POST['wpxa_mode']       = 'publish';

		$publisher->on_transition_post_status( 'publish', 'draft', $post );
		$this->assertCount( 0, $transport->requests );

		unset( $_POST['wpxa_meta_nonce'], $_POST['wpxa_mode'] );
		// REST meta is already written by the time rest_after_insert fires.
		Meta::set( (int) $post->ID, Meta::MODE, 'publish' );

		$publisher->on_rest_after_insert( $post, null, false );

		$this->assertNotNull( $this->draft_request( $transport ) );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );

		$_POST = array();
	}

	/**
	 * Deferred finish is idempotent: second save_post after clear is a no-op.
	 */
	public function test_deferred_publish_idempotent_across_save_and_after_insert(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		list( $publisher, $transport ) = $this->make_publisher( array( 'default_mode' => 'manual' ) );
		$post = $this->make_post( array( 'post_content' => '<p>Once</p>' ) );

		$_POST['wpxa_meta_nonce'] = 'nonce';
		$_POST['wpxa_mode']       = 'publish';

		$publisher->on_transition_post_status( 'publish', 'draft', $post );
		$publisher->on_save_post( (int) $post->ID, $post );
		$after_first = count( $transport->requests );
		$this->assertGreaterThanOrEqual( 2, $after_first );

		$publisher->on_wp_after_insert_post( (int) $post->ID, $post, true );
		$publisher->on_save_post( (int) $post->ID, $post );
		$this->assertCount( $after_first, $transport->requests );

		$_POST = array();
	}

	public function test_register_hooks_deferred_lifecycle(): void {
		list( $publisher ) = $this->make_publisher();
		$publisher->register();

		$this->assertNotEmpty( $this->actions['transition_post_status'] ?? array() );
		$this->assertNotEmpty( $this->actions['save_post'] ?? array() );
		$this->assertNotEmpty( $this->actions['wp_after_insert_post'] ?? array() );
		$this->assertNotEmpty( $this->actions['init'] ?? array() );
	}

	public function test_run_returns_cover_attached_when_cover_upload_succeeds(): void {
		$cover_path = $this->make_png( 'cover-ok.png' );
		Functions\when( 'get_attached_file' )->justReturn( $cover_path );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 100 );
		Functions\when( 'has_blocks' )->justReturn( false );

		list( $publisher ) = $this->make_publisher( array( 'default_mode' => 'draft' ) );
		$post = $this->make_post( array( 'post_content' => '<p>With cover</p>' ) );

		$result = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['ok'] );
		$this->assertTrue( $result['cover_expected'] );
		$this->assertTrue( $result['cover_attached'] );
		$this->assertIsArray( $result['notices'] );
		$this->assertSame( 'X draft created.', $result['message'] );
		$this->assertNotSame( '', Meta::get( (int) $post->ID, Meta::COVER_MEDIA_ID ) );
		$this->assertSame( array(), Meta::get_notices( (int) $post->ID ) );
	}

	public function test_run_returns_cover_notices_when_cover_upload_fails(): void {
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 100 );
		Functions\when( 'has_blocks' )->justReturn( false );

		list( $publisher, $transport ) = $this->make_publisher( array( 'default_mode' => 'draft' ) );
		$post = $this->make_post( array( 'post_content' => '<p>Missing cover file</p>' ) );

		$result = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['ok'] );
		$this->assertTrue( $result['cover_expected'] );
		$this->assertFalse( $result['cover_attached'] );
		$this->assertNotEmpty( $result['notices'] );
		$this->assertStringContainsString( 'without cover image', (string) $result['message'] );
		$this->assertSame( '', Meta::get( (int) $post->ID, Meta::COVER_MEDIA_ID ) );
		$this->assertNotEmpty( Meta::get_notices( (int) $post->ID ) );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		// Draft API still called even when cover upload fails.
		$this->assertNotNull( $this->draft_request( $transport ) );
	}

	public function test_force_draft_overwrites_link_only_after_success(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'has_blocks' )->justReturn( false );

		$n = 0;
		list( $publisher, $transport ) = $this->make_publisher(
			array( 'default_mode' => 'draft' ),
			static function ( $method, $url ) use ( &$n ) {
				if ( false !== strpos( $url, '/articles/draft' ) ) {
					++$n;
					return array(
						'status'  => 201,
						'headers' => array(),
						'body'    => wp_json_encode(
							array(
								'data' => array(
									'id'    => (string) ( 100000000 + $n ),
									'title' => 'Hello',
								),
							)
						),
					);
				}
				return array(
					'status'  => 500,
					'headers' => array(),
					'body'    => '{}',
				);
			}
		);
		$post = $this->make_post( array( 'post_content' => '<p>Retry me</p>' ) );

		$first = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $first );
		$this->assertSame( '100000001', $first['article_id'] );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );

		// Without force, second draft is skipped.
		$skipped = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $skipped );
		$this->assertTrue( ! empty( $skipped['skipped'] ) );
		$this->assertSame( 'draft_exists', $skipped['reason'] );
		$this->assertSame( 1, $n );

		// With force, a new draft is created and the stored link is overwritten only then.
		$forced = $publisher->manual_draft( (int) $post->ID, true );
		$this->assertIsArray( $forced );
		$this->assertTrue( $forced['ok'] );
		$this->assertEmpty( $forced['skipped'] ?? null );
		$this->assertSame( '100000002', $forced['article_id'] );
		$this->assertSame( 2, $n );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertSame( '100000002', Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
	}

	public function test_force_draft_failure_preserves_prior_draft_link(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'has_blocks' )->justReturn( false );

		$n = 0;
		list( $publisher ) = $this->make_publisher(
			array( 'default_mode' => 'draft' ),
			static function ( $method, $url ) use ( &$n ) {
				if ( false !== strpos( $url, '/articles/draft' ) ) {
					++$n;
					if ( 1 === $n ) {
						return array(
							'status'  => 201,
							'headers' => array(),
							'body'    => wp_json_encode(
								array(
									'data' => array(
										'id'    => '424242001',
										'title' => 'First',
									),
								)
							),
						);
					}
					return array(
						'status'  => 503,
						'headers' => array(),
						'body'    => wp_json_encode(
							array(
								'title'  => 'Service Unavailable',
								'detail' => 'Upstream down',
							)
						),
					);
				}
				return array(
					'status'  => 500,
					'headers' => array(),
					'body'    => '{}',
				);
			}
		);
		$post = $this->make_post( array( 'post_content' => '<p>Keep my draft</p>' ) );

		$first = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $first );
		$this->assertSame( '424242001', $first['article_id'] );
		$prior_url = Meta::get( (int) $post->ID, Meta::ARTICLE_URL );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertNotSame( '', $prior_url );

		$forced = $publisher->manual_draft( (int) $post->ID, true );
		$this->assertInstanceOf( \WP_Error::class, $forced );
		$this->assertSame( 2, $n );

		// Prior draft link must survive a failed force retry.
		$this->assertSame( '424242001', Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
		$this->assertSame( $prior_url, Meta::get( (int) $post->ID, Meta::ARTICLE_URL ) );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertNotSame( '', Meta::get( (int) $post->ID, Meta::LAST_ERROR ) );
	}

	public function test_force_draft_locked_preserves_prior_draft_link(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'has_blocks' )->justReturn( false );

		list( $publisher ) = $this->make_publisher( array( 'default_mode' => 'draft' ) );
		$post = $this->make_post( array( 'post_content' => '<p>Locked</p>' ) );

		$first = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $first );
		$prior_id  = Meta::get( (int) $post->ID, Meta::ARTICLE_ID );
		$prior_url = Meta::get( (int) $post->ID, Meta::ARTICLE_URL );
		$this->assertNotSame( '', $prior_id );

		// Simulate another in-flight publish holding the lock.
		Meta::set( (int) $post->ID, Meta::LOCK, (string) time() );

		$forced = $publisher->manual_draft( (int) $post->ID, true );
		$this->assertInstanceOf( \WP_Error::class, $forced );
		$this->assertSame( 'wpxa_locked', $forced->get_error_code() );
		$this->assertSame( $prior_id, Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
		$this->assertSame( $prior_url, Meta::get( (int) $post->ID, Meta::ARTICLE_URL ) );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
	}

	public function test_force_draft_refuses_published_article(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post( array( 'post_content' => '<p>Published</p>' ) );

		$publisher->on_transition_post_status( 'publish', 'draft', $post );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$after = count( $transport->requests );

		$result = $publisher->manual_draft( (int) $post->ID, true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_already_published', $result->get_error_code() );
		$this->assertCount( $after, $transport->requests );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
	}

	public function test_draft_message_with_notices_when_cover_attached(): void {
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 100 );

		$converter = new class() implements \WPXA\Converter\Content_Converter {
			/** @var string[] */
			private array $notices = array();

			public function to_draft_payload( \WP_Post $post ) {
				$this->notices = array( 'Inline image skipped: media uploader not available.' );
				return array(
					'title'         => 'Covered',
					'content_state' => array(
						'blocks'   => array(
							array(
								'type'                => 'unstyled',
								'text'                => 'Body',
								'inline_style_ranges' => array(),
								'entity_ranges'       => array(),
							),
						),
						'entities' => array(),
					),
					'cover_media'   => array(
						'media_category' => 'tweet_image',
						'media_id'       => 'media-cover-1',
					),
				);
			}

			/** @return string[] */
			public function last_notices(): array {
				return $this->notices;
			}
		};

		$transport          = new RecordingTransport();
		$transport->handler = static function ( $method, $url ) {
			if ( false !== strpos( $url, '/articles/draft' ) ) {
				return array(
					'status'  => 201,
					'headers' => array(),
					'body'    => wp_json_encode(
						array(
							'data' => array(
								'id'    => '777888999',
								'title' => 'Covered',
							),
						)
					),
				);
			}
			return array(
				'status'  => 500,
				'headers' => array(),
				'body'    => '{}',
			);
		};

		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'default_mode' => 'draft',
				'post_types'   => array( 'post' ),
			)
		);

		$tokens = new Token_Store( new Crypto() );
		$tokens->save(
			array(
				'access_token'  => 'token',
				'refresh_token' => 'refresh',
				'expires_at'    => time() + 3600,
				'username'      => 'tester',
			)
		);
		$settings_obj = new Settings( new Crypto() );
		$client       = new Client( $transport, $tokens, null, $settings_obj );
		$publisher    = new Publisher(
			$client,
			new Decision( $settings_obj, new Kh_Author_Suite( $settings_obj ) ),
			new Idempotency(),
			$converter,
			$tokens,
			$settings_obj
		);

		$post   = $this->make_post( array( 'post_content' => '<p>Body</p>' ) );
		$result = $publisher->manual_draft( (int) $post->ID );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['cover_expected'] );
		$this->assertTrue( $result['cover_attached'] );
		$this->assertNotEmpty( $result['notices'] );
		$this->assertSame( 'X draft created (with notices).', $result['message'] );
		$this->assertStringNotContainsString( 'without cover image', (string) $result['message'] );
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
