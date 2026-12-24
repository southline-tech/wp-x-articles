<?php
/**
 * Idempotency guard tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use WPXA\Publish\Idempotency;
use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Publish\Idempotency
 */
final class IdempotencyTest extends TestCase {

	public function test_already_published_skips(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::ARTICLE_ID, '123' );
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );

		$guard = ( new Idempotency() )->guard( (int) $post->ID, 'publish' );
		$this->assertTrue( $guard['skip'] );
		$this->assertSame( 'already_published', $guard['reason'] );
	}

	public function test_existing_draft_skips_draft_mode(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::ARTICLE_ID, '123' );
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );

		$guard = ( new Idempotency() )->guard( (int) $post->ID, 'draft' );
		$this->assertTrue( $guard['skip'] );
		$this->assertSame( 'draft_exists', $guard['reason'] );
	}

	public function test_existing_draft_can_publish_without_new_draft(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::ARTICLE_ID, '123' );
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );

		$guard = ( new Idempotency() )->guard( (int) $post->ID, 'publish' );
		$this->assertFalse( $guard['skip'] );
		$this->assertTrue( $guard['can_publish_existing'] );
	}

	public function test_lock_blocks_concurrent_acquire(): void {
		$post = $this->make_post();
		$idem = new Idempotency();
		$this->assertTrue( $idem->acquire_lock( (int) $post->ID ) );
		$this->assertFalse( $idem->acquire_lock( (int) $post->ID ) );
		$idem->release_lock( (int) $post->ID );
		$this->assertTrue( $idem->acquire_lock( (int) $post->ID ) );
	}
}
