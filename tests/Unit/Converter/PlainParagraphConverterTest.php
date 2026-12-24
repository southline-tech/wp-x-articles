<?php
/**
 * Fallback converter and resolver tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Converter;

use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;
use WPXA\Converter\Converter_Resolver;
use WPXA\Converter\Html_Draft_Js_Adapter;
use WPXA\Converter\Plain_Paragraph_Converter;
use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Converter\Plain_Paragraph_Converter
 * @covers \WPXA\Converter\Converter_Resolver
 * @covers \WPXA\Converter\Html_Draft_Js_Adapter
 */
final class PlainParagraphConverterTest extends TestCase {

	public function test_builds_unstyled_blocks_from_content(): void {
		$this->options['wpxa_settings'] = Settings::defaults();
		$post = $this->make_post(
			array(
				'post_title'   => 'Title',
				'post_content' => "First paragraph.\n\nSecond paragraph.",
			)
		);

		$payload = ( new Plain_Paragraph_Converter( new Settings( new Crypto() ) ) )->to_draft_payload( $post );
		$this->assertSame( 'Title', $payload['title'] );
		$this->assertCount( 2, $payload['content_state']['blocks'] );
		$this->assertSame( 'unstyled', $payload['content_state']['blocks'][0]['type'] );
		$this->assertSame( 'First paragraph.', $payload['content_state']['blocks'][0]['text'] );
	}

	public function test_uses_custom_x_title_meta(): void {
		$this->options['wpxa_settings'] = Settings::defaults();
		$post = $this->make_post( array( 'post_title' => 'WP Title' ) );
		Meta::set( (int) $post->ID, Meta::TITLE, 'X Title' );

		$payload = ( new Plain_Paragraph_Converter( new Settings( new Crypto() ) ) )->to_draft_payload( $post );
		$this->assertSame( 'X Title', $payload['title'] );
	}

	public function test_resolver_returns_html_draft_js_adapter_when_issue2_present(): void {
		$converter = Converter_Resolver::resolve();
		$this->assertInstanceOf( Html_Draft_Js_Adapter::class, $converter );
	}

	public function test_resolver_honors_filter_injection(): void {
		$custom = new Plain_Paragraph_Converter( new Settings( new Crypto() ) );
		add_filter(
			'wpxa_content_converter',
			static function () use ( $custom ) {
				return $custom;
			}
		);
		$this->assertSame( $custom, Converter_Resolver::resolve() );
	}
}
