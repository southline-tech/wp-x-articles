<?php
/**
 * Meta URL helper tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Publish\Meta
 */
final class MetaTest extends TestCase {

	public function test_draft_url_uses_compose_edit_path(): void {
		$this->assertSame(
			'https://x.com/compose/articles/edit/999888777',
			Meta::draft_url( '999888777' )
		);
		$this->assertSame(
			'https://x.com/compose/articles/edit/999888777',
			Meta::article_url( '999888777', '', '', true )
		);
	}

	public function test_published_article_url_uses_i_article_path(): void {
		$this->assertSame(
			'https://x.com/i/article/999888777',
			Meta::article_url( '999888777' )
		);
		$this->assertSame(
			'https://x.com/i/article/999888777',
			Meta::article_url( '999888777', '555', 'tester', false )
		);
	}

	public function test_published_falls_back_to_status_url_without_article_id(): void {
		$this->assertSame(
			'https://x.com/tester/status/555',
			Meta::article_url( '', '555', 'tester' )
		);
	}

	public function test_draft_url_rejects_invalid_ids(): void {
		$this->assertSame( '', Meta::draft_url( '' ) );
		$this->assertSame( '', Meta::draft_url( 'not-numeric' ) );
		$this->assertSame( '', Meta::article_url( 'abc', '555', 'tester', true ) );
	}

	public function test_notices_round_trip_and_redact_secrets(): void {
		$post_id = 42;
		Meta::set_notices(
			$post_id,
			array(
				'Cover failed Bearer abc.def.ghi',
				'access_token=secret123 upload denied',
				'',
				42,
			)
		);
		$notices = Meta::get_notices( $post_id );
		$this->assertCount( 2, $notices );
		$this->assertStringContainsString( '[redacted]', $notices[0] );
		$this->assertStringContainsString( '[redacted]', $notices[1] );
		$this->assertStringNotContainsString( 'abc.def.ghi', $notices[0] );
		$this->assertStringNotContainsString( 'secret123', $notices[1] );

		Meta::set_notices( $post_id, array() );
		$this->assertSame( array(), Meta::get_notices( $post_id ) );
		$this->assertSame( '', Meta::get( $post_id, Meta::LAST_NOTICES ) );
	}

	public function test_clear_draft_link_only_for_draft_created(): void {
		$post_id = 77;
		Meta::set( $post_id, Meta::ARTICLE_ID, '123' );
		Meta::set( $post_id, Meta::ARTICLE_URL, Meta::draft_url( '123' ) );
		Meta::set( $post_id, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );
		Meta::set( $post_id, Meta::COVER_MEDIA_ID, 'media-1' );
		Meta::set_notices( $post_id, array( 'old notice' ) );

		$this->assertTrue( Meta::clear_draft_link( $post_id ) );
		$this->assertSame( '', Meta::get( $post_id, Meta::ARTICLE_ID ) );
		$this->assertSame( '', Meta::get( $post_id, Meta::ARTICLE_URL ) );
		$this->assertSame( '', Meta::get( $post_id, Meta::STATUS ) );
		$this->assertSame( '', Meta::get( $post_id, Meta::COVER_MEDIA_ID ) );
		$this->assertSame( array(), Meta::get_notices( $post_id ) );

		Meta::set( $post_id, Meta::ARTICLE_ID, '999' );
		Meta::set( $post_id, Meta::STATUS, Meta::STATUS_PUBLISHED );
		$this->assertFalse( Meta::clear_draft_link( $post_id ) );
		$this->assertSame( '999', Meta::get( $post_id, Meta::ARTICLE_ID ) );
		$this->assertSame( Meta::STATUS_PUBLISHED, Meta::get( $post_id, Meta::STATUS ) );
	}
}
