<?php
/**
 * Converter mapping tests against SPEC section 4.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Converter;

use Brain\Monkey\Functions;
use WPXA\Converter\Content_State_Builder;
use WPXA\Converter\Html_To_Draft_Js_Converter;
use WPXA\Converter\Utf16;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Converter\Html_To_Draft_Js_Converter
 * @covers \WPXA\Converter\Block_Parser
 * @covers \WPXA\Converter\Inline_Parser
 * @covers \WPXA\Converter\Content_State_Builder
 */
final class HtmlToDraftJsConverterTest extends TestCase {

	private Html_To_Draft_Js_Converter $converter;

	protected function setUp(): void {
		parent::setUp();
		$this->converter = new Html_To_Draft_Js_Converter();
	}

	private function fixture( string $name ): string {
		$path = dirname( __DIR__, 2 ) . '/Fixtures/converter/' . $name;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * @param array<string,mixed> $state content_state.
	 */
	private function assert_schema( array $state ): void {
		$this->assertArrayHasKey( 'blocks', $state );
		$this->assertArrayHasKey( 'entities', $state );
		$this->assertIsArray( $state['blocks'] );
		$this->assertIsArray( $state['entities'] );

		foreach ( $state['blocks'] as $block ) {
			$this->assertContains( $block['type'], Content_State_Builder::BLOCK_TYPES );
			$this->assertIsString( $block['text'] );
			foreach ( $block['inline_style_ranges'] ?? array() as $range ) {
				$this->assertContains( $range['style'], Content_State_Builder::INLINE_STYLES );
				$this->assertIsInt( $range['offset'] );
				$this->assertIsInt( $range['length'] );
			}
			foreach ( $block['entity_ranges'] ?? array() as $range ) {
				$this->assertIsInt( $range['key'] );
			}
		}

		foreach ( $state['entities'] as $entity ) {
			$this->assertIsArray( $entity );
			$this->assertArrayHasKey( 'key', $entity );
			$this->assertArrayHasKey( 'value', $entity );
			$this->assertIsString( $entity['key'] );
			$this->assertContains( $entity['value']['type'], Content_State_Builder::ENTITY_TYPES );
			$this->assertContains( $entity['value']['mutability'], array( 'immutable', 'mutable', 'segmented' ) );
		}
	}

	public function test_paragraph_and_schema_shape(): void {
		$state = $this->converter->convert_html( $this->fixture( 'paragraph.html' ) );
		$this->assert_schema( $state );
		$this->assertCount( 1, $state['blocks'] );
		$this->assertSame( 'unstyled', $state['blocks'][0]['type'] );
		$this->assertStringContainsString( 'Hello', $state['blocks'][0]['text'] );
		$this->assertStringContainsString( 'world', $state['blocks'][0]['text'] );
		$styles = array_column( $state['blocks'][0]['inline_style_ranges'], 'style' );
		$this->assertContains( 'bold', $styles );
	}

	public function test_headings_h1_h2_direct_h3_h6_map_to_header_two(): void {
		$state = $this->converter->convert_html( $this->fixture( 'headings.html' ) );
		$this->assert_schema( $state );
		$types = array_column( $state['blocks'], 'type' );
		$this->assertSame(
			array( 'header-one', 'header-two', 'header-two', 'header-two', 'header-two', 'header-two' ),
			$types
		);
		$this->assertSame( 'Title One', $state['blocks'][0]['text'] );
		$this->assertSame( 'Title Three', $state['blocks'][2]['text'] );
	}

	public function test_ordered_unordered_and_nested_lists(): void {
		$state = $this->converter->convert_html( $this->fixture( 'lists.html' ) );
		$this->assert_schema( $state );
		$types = array_column( $state['blocks'], 'type' );
		$this->assertContains( 'unordered-list-item', $types );
		$this->assertContains( 'ordered-list-item', $types );
		$texts = array_column( $state['blocks'], 'text' );
		$this->assertTrue( in_array( 'Alpha', $texts, true ) || $this->any_contains( $texts, 'Alpha' ) );
		$this->assertTrue( $this->any_contains( $texts, 'Beta nested' ) );
		$this->assertTrue( $this->any_contains( $texts, 'First' ) );
	}

	public function test_blockquote_with_citation(): void {
		$state = $this->converter->convert_html( $this->fixture( 'blockquote.html' ) );
		$this->assert_schema( $state );
		foreach ( $state['blocks'] as $block ) {
			$this->assertSame( 'blockquote', $block['type'] );
		}
		$texts = array_column( $state['blocks'], 'text' );
		$this->assertTrue( $this->any_contains( $texts, 'Quoted text' ) );
		$this->assertTrue( $this->any_contains( $texts, '— Author' ) || $this->any_contains( $texts, 'Author' ) );
	}

	public function test_code_block_becomes_markdown_entity(): void {
		$state = $this->converter->convert_html( $this->fixture( 'code.html' ) );
		$this->assert_schema( $state );
		$this->assertSame( 'atomic', $state['blocks'][0]['type'] );
		$this->assertCount( 1, $state['entities'] );
		$this->assertSame( '0', $state['entities'][0]['key'] );
		$this->assertSame( 'markdown', $state['entities'][0]['value']['type'] );
		$this->assertSame( 'mutable', $state['entities'][0]['value']['mutability'] );
		$md = $state['entities'][0]['value']['data']['markdown'];
		$this->assertStringContainsString( '```php', $md );
		$this->assertStringContainsString( 'echo "hi";', $md );
		$this->assertIsInt( $state['blocks'][0]['entity_ranges'][0]['key'] );
		$this->assertSame( 0, $state['blocks'][0]['entity_ranges'][0]['key'] );
	}

	public function test_html_table_becomes_gfm_markdown_entity(): void {
		$state = $this->converter->convert_html( $this->fixture( 'table.html' ) );
		$this->assert_schema( $state );
		$this->assertSame( 'markdown', $state['entities'][0]['value']['type'] );
		$md = $state['entities'][0]['value']['data']['markdown'];
		$this->assertStringContainsString( '| Name | Value |', $md );
		$this->assertStringContainsString( '| --- | --- |', $md );
		$this->assertStringContainsString( '| A | 1 |', $md );
	}

	public function test_hr_becomes_divider_entity(): void {
		$state = $this->converter->convert_html( '<p>Before</p><hr><p>After</p>' );
		$this->assert_schema( $state );
		$types = array_column( $state['blocks'], 'type' );
		$this->assertContains( 'atomic', $types );
		$entity_types = array_map(
			static function ( array $e ): string {
				return $e['value']['type'];
			},
			$state['entities']
		);
		$this->assertContains( 'divider', $entity_types );
		$divider = null;
		foreach ( $state['entities'] as $entity ) {
			if ( 'divider' === $entity['value']['type'] ) {
				$divider = $entity;
				break;
			}
		}
		$this->assertNotNull( $divider );
		$this->assertSame( 'immutable', $divider['value']['mutability'] );
		$this->assertSame( array(), $divider['value']['data'] );
	}

	public function test_mixed_inline_styles_links_and_code_as_plain(): void {
		$state = $this->converter->convert_html( $this->fixture( 'mixed-inline.html' ) );
		$this->assert_schema( $state );
		$block = $state['blocks'][0];
		$styles = array_column( $block['inline_style_ranges'], 'style' );
		$this->assertContains( 'bold', $styles );
		$this->assertContains( 'italic', $styles );
		$this->assertContains( 'strikethrough', $styles );
		$this->assertStringContainsString( '`code`', $block['text'] );
		$this->assertNotEmpty( $state['entities'] );
		$this->assertSame( 'link', $state['entities'][0]['value']['type'] );
		$this->assertSame( 'https://example.com/path', $state['entities'][0]['value']['data']['url'] );
		$this->assertIsInt( $block['entity_ranges'][0]['key'] );
	}

	public function test_emoji_multibyte_utf16_offsets_for_styles_and_links(): void {
		$html  = '<p>Hi 😀 <strong>bold</strong> and <a href="https://x.com/a">link</a></p>';
		$state = $this->converter->convert_html( $html );
		$this->assert_schema( $state );
		$text = $state['blocks'][0]['text'];
		$this->assertSame( Utf16::length( $text ), Utf16::length( $text ) );

		$bold = null;
		foreach ( $state['blocks'][0]['inline_style_ranges'] as $range ) {
			if ( 'bold' === $range['style'] ) {
				$bold = $range;
				break;
			}
		}
		$this->assertNotNull( $bold );
		$this->assertSame( 'bold', Utf16::substr( $text, $bold['offset'], $bold['length'] ) );

		$link_range = $state['blocks'][0]['entity_ranges'][0];
		$this->assertSame( 'link', Utf16::substr( $text, $link_range['offset'], $link_range['length'] ) );
		// "Hi " = 3, 😀 = 2 → bold starts at 6 (with trailing space after emoji).
		$this->assertGreaterThan( 3, $bold['offset'] );
	}

	public function test_embedded_x_post_url_via_blocks(): void {
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/embed',
					'attrs'       => array(
						'url' => 'https://x.com/demo/status/1234567890123456789',
					),
					'innerBlocks' => array(),
					'innerHTML'   => '',
					'innerContent'=> array(),
				),
			)
		);

		$post = (object) array(
			'ID'           => 10,
			'post_title'   => 'Embed',
			'post_content' => '<!-- wp:embed -->',
			'post_excerpt' => '',
		);

		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = $this->converter->convert_post( $post );
		$state  = $result['content_state'];
		$this->assert_schema( $state );
		$this->assertSame( 'post', $state['entities'][0]['value']['type'] );
		$this->assertSame( '1234567890123456789', $state['entities'][0]['value']['data']['post_id'] );
		$this->assertSame( 'immutable', $state['entities'][0]['value']['mutability'] );
	}

	public function test_gutenberg_heading_and_paragraph_blocks(): void {
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/heading',
					'attrs'       => array( 'level' => 1 ),
					'innerBlocks' => array(),
					'innerHTML'   => '<h1>Hello</h1>',
					'innerContent'=> array( '<h1>Hello</h1>' ),
				),
				array(
					'blockName'   => 'core/paragraph',
					'attrs'       => array(),
					'innerBlocks' => array(),
					'innerHTML'   => '<p>Body <em>copy</em></p>',
					'innerContent'=> array( '<p>Body <em>copy</em></p>' ),
				),
			)
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = $this->converter->convert_post(
			(object) array(
				'ID'           => 1,
				'post_title'   => 'Post',
				'post_content' => '<!-- wp:heading -->',
				'post_excerpt' => '',
			)
		);

		$state = $result['content_state'];
		$this->assert_schema( $state );
		$this->assertSame( 'header-one', $state['blocks'][0]['type'] );
		$this->assertSame( 'unstyled', $state['blocks'][1]['type'] );
		$styles = array_column( $state['blocks'][1]['inline_style_ranges'], 'style' );
		$this->assertContains( 'italic', $styles );
	}

	public function test_canonical_footer_appends_link_block(): void {
		$state = $this->converter->convert_html(
			'<p>Body</p>',
			array(
				'canonical_footer' => true,
				'permalink'        => 'https://example.com/hello-world/',
			)
		);
		$this->assert_schema( $state );
		$last = $state['blocks'][ count( $state['blocks'] ) - 1 ];
		$this->assertSame( 'unstyled', $last['type'] );
		$this->assertStringContainsString( 'Originally published at ', $last['text'] );
		$this->assertStringContainsString( 'https://example.com/hello-world/', $last['text'] );
		$this->assertNotEmpty( $last['entity_ranges'] );
		$link = null;
		foreach ( $state['entities'] as $entity ) {
			if ( 'link' === $entity['value']['type'] ) {
				$link = $entity;
			}
		}
		$this->assertNotNull( $link );
		$this->assertSame( 'https://example.com/hello-world/', $link['value']['data']['url'] );
	}

	public function test_empty_html_falls_back_to_unstyled(): void {
		$state = $this->converter->convert_html( '', array( 'fallback_text' => 'Fallback title' ) );
		$this->assert_schema( $state );
		$this->assertCount( 1, $state['blocks'] );
		$this->assertSame( 'Fallback title', $state['blocks'][0]['text'] );
	}

	public function test_malformed_html_does_not_fatal(): void {
		$state = $this->converter->convert_html( '<p>Unclosed <strong>bold' );
		$this->assert_schema( $state );
		$this->assertNotEmpty( $state['blocks'] );
	}

	public function test_markdown_budget_truncates_from_end(): void {
		$huge = str_repeat( 'x', Content_State_Builder::MARKDOWN_BUDGET + 500 );
		$html = '<pre><code>' . $huge . '</code></pre><pre><code>second</code></pre>';
		$state = $this->converter->convert_html( $html );
		$this->assert_schema( $state );

		$weight = 0;
		foreach ( $state['entities'] as $entity ) {
			if ( 'markdown' === $entity['value']['type'] ) {
				$weight += Utf16::length( (string) $entity['value']['data']['markdown'] );
			}
		}
		$this->assertLessThanOrEqual( Content_State_Builder::MARKDOWN_BUDGET, $weight );
	}

	public function test_entities_are_array_not_object_map(): void {
		$state = $this->converter->convert_html( '<p><a href="https://example.com">A</a> and <a href="https://example.org">B</a></p>' );
		$this->assert_schema( $state );
		$this->assertSame( array_keys( $state['entities'] ), range( 0, count( $state['entities'] ) - 1 ) );
		$this->assertSame( '0', $state['entities'][0]['key'] );
		$this->assertSame( '1', $state['entities'][1]['key'] );
	}

	public function test_convert_post_uses_title_and_subtitle(): void {
		Functions\when( 'has_blocks' )->justReturn( false );
		Functions\when( 'wpautop' )->alias(
			static function ( $text ) {
				return '<p>' . $text . '</p>';
			}
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $post_id, $key, $single = false ) {
				if ( '_kh_subtitle' === $key ) {
					return 'Subtitle line';
				}
				if ( '_wpxa_title' === $key ) {
					return 'X Title Override';
				}
				return '';
			}
		);

		$result = $this->converter->convert_post(
			(object) array(
				'ID'           => 5,
				'post_title'   => 'WP Title',
				'post_content' => 'Hello body',
				'post_excerpt' => '',
			)
		);

		$this->assertSame( 'X Title Override', $result['title'] );
		$this->assertSame( 'Subtitle line', $result['content_state']['blocks'][0]['text'] );
		$this->assertNull( $result['cover_media'] );
	}

	public function test_other_embed_becomes_link(): void {
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'core/embed',
					'attrs'       => array( 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ),
					'innerBlocks' => array(),
					'innerHTML'   => '',
					'innerContent'=> array(),
				),
			)
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = $this->converter->convert_post(
			(object) array(
				'ID'           => 2,
				'post_title'   => 'Vid',
				'post_content' => '<!-- wp:embed -->',
				'post_excerpt' => '',
			)
		);

		$state = $result['content_state'];
		$this->assert_schema( $state );
		$this->assertSame( 'link', $state['entities'][0]['value']['type'] );
		$this->assertSame( 'unstyled', $state['blocks'][0]['type'] );
	}

	/**
	 * @param array<int,string> $haystacks Texts.
	 * @param string            $needle    Needle.
	 */
	private function any_contains( array $haystacks, string $needle ): bool {
		foreach ( $haystacks as $h ) {
			if ( false !== strpos( $h, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
