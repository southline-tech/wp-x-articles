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
}
