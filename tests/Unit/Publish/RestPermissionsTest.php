<?php
/**
 * REST permission regression tests for publish/teaser routes.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use Brain\Monkey\Functions;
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

	protected function setUp(): void {
		parent::setUp();
		$this->controller = new Rest_Controller();
		$this->make_post(
			array(
				'ID'          => 42,
				'post_status' => 'draft',
				'post_type'   => 'post',
			)
		);
	}

	/**
	 * @param bool $can_edit    edit_post.
	 * @param bool $can_publish publish_post.
	 */
	private function stub_caps( bool $can_edit, bool $can_publish ): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, $id = null ) use ( $can_edit, $can_publish ) {
				unset( $id );
				if ( 'edit_post' === $cap ) {
					return $can_edit;
				}
				if ( 'publish_post' === $cap ) {
					return $can_publish;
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

	public function test_author_with_publish_post_can_all_write_routes(): void {
		$this->stub_caps( true, true );
		$req = $this->request();

		$this->assertTrue( $this->controller->can_edit( $req ) );
		$this->assertTrue( $this->controller->can_publish( $req ) );
		$this->assertTrue( $this->controller->can_draft( $req ) );
	}

	public function test_editor_with_publish_post_can_write_routes(): void {
		$this->stub_caps( true, true );
		$req = $this->request();

		$this->assertTrue( $this->controller->can_publish( $req ) );
		$this->assertTrue( $this->controller->can_draft( $req ) );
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

	public function test_decision_for_manual_blocks_contributor_publish(): void {
		$this->stub_caps( true, false );
		$post     = $this->posts[42];
		$decision = new \WPXA\Publish\Decision();
		$result   = $decision->for_manual( $post, 'publish' );

		$this->assertFalse( $result['should'] );
		$this->assertSame( 'cannot_publish', $result['reason'] );
	}

	public function test_decision_for_manual_allows_publisher(): void {
		$this->stub_caps( true, true );
		$post     = $this->posts[42];
		$decision = new \WPXA\Publish\Decision();
		$result   = $decision->for_manual( $post, 'publish' );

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
