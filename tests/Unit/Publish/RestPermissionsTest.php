<?php
/**
 * REST permission regression tests for publish/teaser routes.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use Brain\Monkey\Functions;
use WPXA\Publish\Decision;
use WPXA\Publish\Rest_Controller;
use WPXA\Tests\Unit\TestCase;

/**
 * Lightweight ArrayAccess stand-in for WP_REST_Request.
 */
final class FakeRestRequest implements \ArrayAccess {

	/** @var array<string,mixed> */
	private array $data;

	/**
	 * @param array<string,mixed> $data Request params.
	 */
	public function __construct( array $data ) {
		$this->data = $data;
	}

	public function offsetExists( $offset ): bool {
		return array_key_exists( (string) $offset, $this->data );
	}

	/**
	 * @return mixed
	 */
	#[\ReturnTypeWillChange]
	public function offsetGet( $offset ) {
		return $this->data[ (string) $offset ] ?? null;
	}

	public function offsetSet( $offset, $value ): void {
		$this->data[ (string) $offset ] = $value;
	}

	public function offsetUnset( $offset ): void {
		unset( $this->data[ (string) $offset ] );
	}
}

/**
 * @covers \WPXA\Publish\Rest_Controller
 * @covers \WPXA\Publish\Decision
 */
final class RestPermissionsTest extends TestCase {

	private Rest_Controller $controller;

	/** @var array<string,object> */
	private array $post_types = array();

	protected function setUp(): void {
		parent::setUp();
		$this->controller = new Rest_Controller();
		$this->post_types = array();
		$this->register_post_type( 'post', 'publish_posts' );
		$this->register_post_type( 'kh_short_story', 'publish_kh_short_stories' );
		$this->make_post(
			array(
				'ID'          => 42,
				'post_status' => 'draft',
				'post_type'   => 'post',
			)
		);

		$types = &$this->post_types;
		Functions\when( 'get_post_type_object' )->alias(
			static function ( $post_type ) use ( &$types ) {
				return $types[ (string) $post_type ] ?? null;
			}
		);
	}

	/**
	 * @param string $post_type Post type slug.
	 * @param string $publish   Publish capability name.
	 */
	private function register_post_type( string $post_type, string $publish ): void {
		$this->post_types[ $post_type ] = (object) array(
			'name' => $post_type,
			'cap'  => (object) array(
				'publish_posts' => $publish,
			),
		);
	}

	/**
	 * @param bool $can_edit            edit_post.
	 * @param bool $can_publish_posts   Type publish capability (publish_posts / CPT equivalent).
	 */
	private function stub_caps( bool $can_edit, bool $can_publish_posts ): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, $id = null ) use ( $can_edit, $can_publish_posts ) {
				unset( $id );
				if ( 'edit_post' === $cap ) {
					return $can_edit;
				}
				if ( 'publish_posts' === $cap || 'publish_kh_short_stories' === $cap ) {
					return $can_publish_posts;
				}
				// Meta capability alone must not grant access after the review fix.
				if ( 'publish_post' === $cap ) {
					return $can_publish_posts;
				}
				return false;
			}
		);
	}

	private function request( int $id = 42 ): FakeRestRequest {
		return new FakeRestRequest( array( 'id' => $id ) );
	}

	public function test_contributor_can_read_status_but_not_write_routes(): void {
		$this->stub_caps( true, false );
		$req = $this->request();

		$this->assertTrue( $this->controller->can_edit( $req ) );
		$this->assertFalse( $this->controller->can_publish( $req ) );
		$this->assertFalse( $this->controller->can_draft( $req ) );
	}

	public function test_author_with_publish_posts_and_edit_can_all_write_routes(): void {
		$this->stub_caps( true, true );
		$req = $this->request();

		$this->assertTrue( $this->controller->can_edit( $req ) );
		$this->assertTrue( $this->controller->can_publish( $req ) );
		$this->assertTrue( $this->controller->can_draft( $req ) );
	}

	public function test_publisher_cannot_send_a_post_they_cannot_edit(): void {
		$this->stub_caps( false, true );
		$req = $this->request();

		$this->assertFalse( $this->controller->can_publish( $req ) );
		$this->assertFalse( $this->controller->can_draft( $req ) );

		$post     = $this->posts[42];
		$decision = new Decision();
		foreach ( array( 'publish', 'draft' ) as $mode ) {
			$result = $decision->for_manual( $post, $mode );
			$this->assertFalse( $result['should'] );
			$this->assertSame( 'cannot_publish', $result['reason'] );
		}
	}

	public function test_draft_allowed_for_edit_when_post_already_published(): void {
		$this->make_post(
			array(
				'ID'          => 43,
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$this->stub_caps( true, false );
		$req = $this->request( 43 );

		$this->assertFalse( $this->controller->can_publish( $req ) );
		$this->assertTrue( $this->controller->can_draft( $req ) );
	}

	public function test_missing_post_fails_closed(): void {
		$this->stub_caps( true, true );
		$req = $this->request( 99999 );

		$this->assertFalse( $this->controller->can_publish( $req ) );
		$this->assertFalse( $this->controller->can_draft( $req ) );
	}

	public function test_unknown_post_type_fails_closed(): void {
		$this->make_post(
			array(
				'ID'          => 44,
				'post_status' => 'draft',
				'post_type'   => 'unregistered_cpt',
			)
		);
		$this->stub_caps( true, true );
		$req = $this->request( 44 );

		$this->assertFalse( $this->controller->can_publish( $req ) );
		$this->assertFalse( $this->controller->can_draft( $req ) );
	}

	public function test_kh_short_story_uses_post_type_publish_capability(): void {
		$this->make_post(
			array(
				'ID'          => 45,
				'post_status' => 'draft',
				'post_type'   => 'kh_short_story',
			)
		);
		$this->stub_caps( true, true );
		$req = $this->request( 45 );

		$this->assertTrue( $this->controller->can_publish( $req ) );
		$this->assertTrue( $this->controller->can_draft( $req ) );
		$this->assertSame(
			'publish_kh_short_stories',
			Decision::publish_capability_for_post( 45 )
		);
	}

	public function test_decision_for_manual_blocks_contributor_publish(): void {
		$this->stub_caps( true, false );
		$post     = $this->posts[42];
		$decision = new Decision();
		$result   = $decision->for_manual( $post, 'publish' );

		$this->assertFalse( $result['should'] );
		$this->assertSame( 'cannot_publish', $result['reason'] );
	}

	public function test_decision_for_manual_allows_publisher_who_can_edit(): void {
		$this->stub_caps( true, true );
		$post     = $this->posts[42];
		$decision = new Decision();
		$result   = $decision->for_manual( $post, 'publish' );

		$this->assertTrue( $result['should'] );
		$this->assertSame( 'ok', $result['reason'] );
	}

	public function test_decision_for_manual_allows_publisher_draft_on_unpublished_post(): void {
		$this->stub_caps( true, true );
		$post     = $this->posts[42];
		$decision = new Decision();
		$result   = $decision->for_manual( $post, 'draft' );

		$this->assertTrue( $result['should'] );
		$this->assertSame( 'ok', $result['reason'] );
	}

	public function test_respond_strips_raw_api_response_payload(): void {
		$ref    = new \ReflectionClass( Rest_Controller::class );
		$method = $ref->getMethod( 'respond' );
		$method->setAccessible( true );

		$error = new \WP_Error(
			'wpxa_api_error',
			'Boom',
			array(
				'status'   => 502,
				'detail'   => 'Boom',
				'response' => array( 'secrets' => 'should-not-leak' ),
			)
		);

		$out = $method->invoke( $this->controller, $error );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$data = $out->get_error_data();
		$this->assertIsArray( $data );
		$this->assertArrayNotHasKey( 'response', $data );
		$this->assertSame( 502, $data['status'] );
	}
}
