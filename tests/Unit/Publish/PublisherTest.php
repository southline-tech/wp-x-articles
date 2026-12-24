<?php
/**
 * Publisher workflow tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Auth\Crypto;
use WPXA\Auth\Token_Store;
use WPXA\Compat\Kh_Author_Suite;
use WPXA\Converter\Plain_Paragraph_Converter;
use WPXA\Publish\Decision;
use WPXA\Publish\Idempotency;
use WPXA\Publish\Meta;
use WPXA\Publish\Publisher;
use WPXA\Tests\Unit\RecordingTransport;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Publish\Publisher
 */
final class PublisherTest extends TestCase {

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

		$transport = new RecordingTransport();
		$transport->handler = $handler ?? static function ( $method, $url ) {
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
			new Plain_Paragraph_Converter( $settings_obj ),
			$tokens
		);

		return array( $publisher, $transport );
	}

	public function test_draft_to_publish_creates_and_publishes(): void {
		/** @var Publisher $publisher */
		/** @var RecordingTransport $transport */
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$this->assertCount( 2, $transport->requests );
		$this->assertSame( '999888777', Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
		$this->assertSame( '555', Meta::get( (int) $post->ID, Meta::POST_ID ) );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertSame( 'https://x.com/i/article/999888777', Meta::get( (int) $post->ID, Meta::ARTICLE_URL ) );
		$this->assertNotSame( '', Meta::get( (int) $post->ID, Meta::PUBLISHED_AT ) );
	}

	public function test_future_to_publish_triggers(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'future', $post );

		$this->assertCount( 2, $transport->requests );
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
		$this->assertCount( 2, $transport->requests );

		// Simulate a later edit that somehow re-entered with draft→publish (should still guard via meta).
		$publisher->on_transition_post_status( 'publish', 'draft', $post );
		$this->assertCount( 2, $transport->requests );
		$manual = $publisher->manual_publish( (int) $post->ID );
		$this->assertIsArray( $manual );
		$this->assertTrue( ! empty( $manual['skipped'] ) );
		$this->assertStringContainsString( 'do not sync to X yet', (string) $manual['message'] );
		$this->assertCount( 2, $transport->requests );
	}

	public function test_draft_mode_creates_draft_only(): void {
		list( $publisher, $transport ) = $this->make_publisher( array( 'default_mode' => 'draft' ) );
		$post = $this->make_post();

		$publisher->on_transition_post_status( 'publish', 'draft', $post );

		$this->assertCount( 1, $transport->requests );
		$this->assertStringContainsString( '/articles/draft', $transport->requests[0]['url'] );
		$this->assertSame( Meta::STATUS_DRAFT_CREATED, Meta::get( (int) $post->ID, Meta::STATUS ) );
		$this->assertSame( '', Meta::get( (int) $post->ID, Meta::POST_ID ) );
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
		$this->assertSame( 'Filtered Title', json_decode( (string) $transport->requests[0]['body'], true )['title'] );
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
		$this->assertSame( 'Rate limited', Meta::get( (int) $post->ID, Meta::LAST_ERROR ) );
		$this->assertSame( '', Meta::get( (int) $post->ID, Meta::ARTICLE_ID ) );
	}

	public function test_manual_publish_existing_draft(): void {
		list( $publisher, $transport ) = $this->make_publisher();
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::ARTICLE_ID, '424242' );
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );

		$result = $publisher->manual_publish_existing_draft( (int) $post->ID );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['ok'] );
		$this->assertCount( 1, $transport->requests );
		$this->assertStringContainsString( '/articles/424242/publish', $transport->requests[0]['url'] );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( (int) $post->ID, Meta::STATUS ) );
	}
}
