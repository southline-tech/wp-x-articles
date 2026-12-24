<?php
/**
 * Teaser builder / poster tests.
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
use WPXA\Publish\Meta;
use WPXA\Publish\Teaser;
use WPXA\Tests\Unit\RecordingTransport;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Publish\Teaser
 */
final class TeaserTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_textarea_field' )->alias(
			static function ( $value ) {
				return sanitize_text_field( (string) $value );
			}
		);
		Functions\when( 'parse_blocks' )->alias(
			static function ( $content ) {
				if ( false === strpos( (string) $content, '<!-- wp:paragraph' ) ) {
					return array();
				}
				if ( preg_match( '#<!-- wp:paragraph[^>]*-->(.*?)<!-- /wp:paragraph -->#s', (string) $content, $m ) ) {
					return array(
						array(
							'blockName' => 'core/paragraph',
							'innerHTML' => $m[1],
						),
					);
				}
				return array();
			}
		);
		Functions\when( 'has_blocks' )->alias(
			static function ( $content = '' ) {
				return false !== strpos( (string) $content, '<!-- wp:' );
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static function ( $post = 0 ) {
				$id = $post instanceof \WP_Post ? (int) $post->ID : (int) $post;
				return 'https://example.test/post/' . $id;
			}
		);
	}

	/**
	 * @param array<string,mixed> $settings Settings overrides.
	 */
	private function make_teaser( array $settings = array(), ?callable $handler = null ): array {
		$this->options['wpxa_settings'] = array_merge( Settings::defaults(), $settings );

		$transport          = new RecordingTransport();
		$transport->handler = $handler ?? static function ( $method, $url ) {
			if ( false !== strpos( $url, '/2/tweets' ) ) {
				return array(
					'status'  => 201,
					'headers' => array(),
					'body'    => wp_json_encode(
						array(
							'data' => array(
								'id'   => '111222333',
								'text' => 'teaser',
							),
						)
					),
				);
			}
			if ( false !== strpos( $url, '/media/upload' ) ) {
				return array(
					'status'  => 200,
					'headers' => array(),
					'body'    => wp_json_encode( array( 'data' => array( 'id' => 'media-9' ) ) ),
				);
			}
			return array(
				'status'  => 500,
				'headers' => array(),
				'body'    => '{}',
			);
		};

		$crypto = new Crypto();
		$store  = new Token_Store( $crypto );
		$store->save(
			array(
				'access_token'  => 'access',
				'refresh_token' => 'refresh',
				'expires_at'    => time() + 3600,
				'scope'         => 'tweet.write',
				'user_id'       => '42',
				'username'      => 'demo',
			)
		);

		$client = new Client( $transport, $store, null, new Settings( $crypto ) );
		$teaser = new Teaser( $client, $client->media_uploader(), $store, new Settings( $crypto ) );

		return array( $teaser, $transport, $store );
	}

	public function test_weighted_length_counts_urls_as_23(): void {
		$text = 'Hello https://example.com/very/long/path/that/would/be/longer/than/twenty-three world';
		$this->assertSame( 5 + 1 + 23 + 1 + 5, Teaser::weighted_length( $text ) );
	}

	public function test_weighted_length_without_urls_is_plain_strlen(): void {
		$this->assertSame( 11, Teaser::weighted_length( 'Hello world' ) );
	}

	public function test_build_default_text_uses_title_excerpt_and_permalink(): void {
		$post = $this->make_post(
			array(
				'post_title'   => 'Story Title',
				'post_excerpt' => 'A short blurb.',
				'post_content' => 'Ignored when excerpt exists.',
			)
		);

		$text = Teaser::build_default_text( $post );
		$this->assertStringContainsString( 'Story Title', $text );
		$this->assertStringContainsString( 'A short blurb.', $text );
		$this->assertStringContainsString( 'https://example.test/post/' . $post->ID, $text );
	}

	public function test_build_default_text_prefers_published_article_url(): void {
		$post = $this->make_post(
			array(
				'post_title'   => 'Published',
				'post_excerpt' => 'Blurb',
			)
		);
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/999' );
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );

		$text = Teaser::build_default_text( $post );
		$this->assertStringContainsString( 'https://x.com/i/article/999', $text );
		$this->assertStringNotContainsString( 'https://example.test/post/', $text );
	}

	public function test_build_default_text_uses_first_paragraph_when_no_excerpt(): void {
		$post = $this->make_post(
			array(
				'post_title'   => 'No Excerpt',
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>First paragraph here.</p><!-- /wp:paragraph -->',
			)
		);

		$text = Teaser::build_default_text( $post );
		$this->assertStringContainsString( 'First paragraph here.', $text );
	}

	public function test_wpxa_teaser_text_filter_applies(): void {
		add_filter(
			'wpxa_teaser_text',
			static function () {
				return 'Filtered teaser https://example.test/x';
			}
		);

		$post = $this->make_post( array( 'post_title' => 'Ignored' ) );
		$text = Teaser::build_default_text( $post );
		$this->assertSame( 'Filtered teaser https://example.test/x', $text );
	}

	public function test_duplicate_teaser_requires_confirm(): void {
		[ $teaser ] = $this->make_teaser();
		$post       = $this->make_post( array( 'post_title' => 'Once' ) );
		Meta::set( (int) $post->ID, Meta::TEASER_POST_ID, '555' );
		Meta::set( (int) $post->ID, Meta::TEASER_URL, 'https://x.com/demo/status/555' );

		$result = $teaser->post( (int) $post->ID, 'Hello again https://example.test/a', false, false );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_teaser_already_posted', $result->get_error_code() );

		$ok = $teaser->post( (int) $post->ID, 'Hello again https://example.test/a', false, true );
		$this->assertIsArray( $ok );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( '111222333', $ok['teaser_post_id'] );
	}

	public function test_post_teaser_stores_meta_and_fires_action(): void {
		[ $teaser, $transport ] = $this->make_teaser();
		$post                    = $this->make_post( array( 'post_title' => 'Tease me' ) );

		$fired = array();
		add_action(
			'wpxa_after_teaser_posted',
			static function ( $post_id, $result ) use ( &$fired ) {
				$fired[] = array( $post_id, $result );
			}
		);

		$result = $teaser->post( (int) $post->ID, 'Hello https://example.test/p', false, false );
		$this->assertIsArray( $result );
		$this->assertSame( '111222333', Meta::get( (int) $post->ID, Meta::TEASER_POST_ID ) );
		$this->assertStringContainsString( '/status/111222333', Meta::get( (int) $post->ID, Meta::TEASER_URL ) );
		$this->assertCount( 1, $fired );
		$this->assertSame( (int) $post->ID, $fired[0][0] );
		$this->assertNotEmpty( $transport->requests );
		$this->assertStringContainsString( '/2/tweets', $transport->requests[0]['url'] );
	}

	public function test_web_intent_url(): void {
		$url = Teaser::web_intent_url( 'Hello world' );
		$this->assertStringStartsWith( 'https://x.com/intent/post?text=', $url );
		$this->assertStringContainsString( rawurlencode( 'Hello world' ), $url );
	}

	public function test_preview_includes_counter_fields(): void {
		[ $teaser ] = $this->make_teaser();
		$post       = $this->make_post( array( 'post_title' => 'Preview', 'post_excerpt' => 'Hi' ) );

		$preview = $teaser->preview( (int) $post->ID );
		$this->assertIsArray( $preview );
		$this->assertArrayHasKey( 'text', $preview );
		$this->assertArrayHasKey( 'weighted_length', $preview );
		$this->assertSame( 280, $preview['max_length'] );
		$this->assertSame( 23, $preview['url_weight'] );
		$this->assertFalse( $preview['already_posted'] );
	}
}
