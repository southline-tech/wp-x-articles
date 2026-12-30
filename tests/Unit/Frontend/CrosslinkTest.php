<?php
/**
 * Cross-link rendering tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;
use WPXA\Frontend\Crosslink;
use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Frontend\Crosslink
 */
final class CrosslinkTest extends TestCase {

	private function crosslink( array $settings = array() ): Crosslink {
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'crosslink_enabled' => true ),
			$settings
		);
		return new Crosslink( new Settings( new Crypto() ) );
	}

	public function test_renders_only_when_published_url_exists(): void {
		$post = $this->make_post();
		$html = $this->crosslink()->render( $post );
		$this->assertSame( '', $html );

		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/123' );
		$html = $this->crosslink()->render( $post );
		$this->assertStringContainsString( 'https://x.com/i/article/123', $html );
		$this->assertStringContainsString( 'Read & Discuss on X', $html );
		$this->assertStringContainsString( 'wpxa-crosslink', $html );
	}

	public function test_draft_status_does_not_render_public_crosslink(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/compose/articles/edit/123' );

		$html = $this->crosslink()->render( $post );
		$this->assertSame( '', $html );
	}

	public function test_disabled_setting_returns_empty(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/123' );
		$html = $this->crosslink( array( 'crosslink_enabled' => false ) )->render( $post );
		$this->assertSame( '', $html );
	}

	public function test_crosslink_html_filter(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/123' );

		add_filter(
			'wpxa_crosslink_html',
			static function () {
				return '<div class="custom">X</div>';
			}
		);

		$html = $this->crosslink()->render( $post );
		$this->assertSame( '<div class="custom">X</div>', $html );
	}

	public function test_crosslink_html_filter_is_kses_sanitized(): void {
		Functions\when( 'wp_kses_post' )->alias(
			static function ( $content ) {
				return strip_tags( (string) $content, '<aside><a><div><p><span><strong><em>' );
			}
		);

		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/123' );

		add_filter(
			'wpxa_crosslink_html',
			static function () {
				return '<div class="custom"><script>alert(1)</script>X</div>';
			}
		);

		$html = $this->crosslink()->render( $post );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'X', $html );
	}

	public function test_sanitizes_label_override(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/123' );
		$html = $this->crosslink()->render( $post, '<script>bad</script>Safe' );
		// sanitize_text_field runs before escaping; script tags must not remain.
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Safe', $html );
	}

	public function test_auto_append_respects_flags(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/99' );

		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'in_the_loop' )->justReturn( true );
		Functions\when( 'is_main_query' )->justReturn( true );
		Functions\when( 'get_post' )->alias(
			function () use ( $post ) {
				return $post;
			}
		);

		$crosslink = $this->crosslink(
			array(
				'crosslink_enabled'     => true,
				'crosslink_auto_append' => false,
				'post_types'            => array( 'post' ),
			)
		);
		$this->assertSame( 'BODY', $crosslink->auto_append( 'BODY' ) );

		$crosslink = $this->crosslink(
			array(
				'crosslink_enabled'     => true,
				'crosslink_auto_append' => true,
				'post_types'            => array( 'post' ),
			)
		);
		$out = $crosslink->auto_append( 'BODY' );
		$this->assertStringStartsWith( 'BODY', $out );
		$this->assertStringContainsString( 'wpxa-crosslink', $out );
	}

	public function test_shortcode_uses_current_post(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/7' );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'shortcode_atts' )->alias(
			static function ( $pairs, $atts ) {
				return array_merge( $pairs, is_array( $atts ) ? $atts : array() );
			}
		);

		$html = $this->crosslink()->shortcode( array( 'label' => 'Discuss' ) );
		$this->assertStringContainsString( 'Discuss', $html );
		$this->assertStringContainsString( 'https://x.com/i/article/7', $html );
	}

	public function test_block_registers_with_api_version_3(): void {
		$captured = array();
		Functions\when( 'wp_register_script' )->justReturn( true );
		Functions\when( 'wp_register_style' )->justReturn( true );
		Functions\when( 'register_block_type' )->alias(
			static function ( $name, $args = array() ) use ( &$captured ) {
				$captured[ $name ] = $args;
				return true;
			}
		);

		$this->crosslink()->register_block();

		$this->assertArrayHasKey( Crosslink::BLOCK, $captured );
		$this->assertSame( 3, $captured[ Crosslink::BLOCK ]['api_version'] );
	}

	public function test_current_and_legacy_blocks_register_and_render_crosslink(): void {
		$captured = array();
		Functions\when( 'wp_register_script' )->justReturn( true );
		Functions\when( 'wp_register_style' )->justReturn( true );
		Functions\when( 'register_block_type' )->alias(
			static function ( $name, $args = array() ) use ( &$captured ) {
				$captured[ $name ] = $args;
				return true;
			}
		);

		$crosslink = $this->crosslink();
		$crosslink->register_block();

		$this->assertArrayHasKey( Crosslink::BLOCK, $captured );
		$this->assertArrayHasKey( Crosslink::BLOCK_LEGACY_PREVIOUS, $captured );
		$this->assertArrayHasKey( Crosslink::BLOCK_LEGACY, $captured );
		$this->assertSame( 'radiancelux-article-publisher-for-x/read-on-x', Crosslink::BLOCK );
		$this->assertSame( 'x-articles-publisher/read-on-x', Crosslink::BLOCK_LEGACY_PREVIOUS );
		$this->assertSame( 'wp-x-articles/read-on-x', Crosslink::BLOCK_LEGACY );

		$current  = $captured[ Crosslink::BLOCK ];
		$previous = $captured[ Crosslink::BLOCK_LEGACY_PREVIOUS ];
		$legacy   = $captured[ Crosslink::BLOCK_LEGACY ];

		$this->assertSame( array( $crosslink, 'render_block' ), $current['render_callback'] );
		$this->assertSame( array( $crosslink, 'render_block' ), $previous['render_callback'] );
		$this->assertSame( array( $crosslink, 'render_block' ), $legacy['render_callback'] );
		$this->assertSame( 3, $current['api_version'] );
		$this->assertSame( 3, $previous['api_version'] );
		$this->assertSame( 3, $legacy['api_version'] );
		$this->assertArrayHasKey( 'supports', $previous );
		$this->assertFalse( $previous['supports']['inserter'] );
		$this->assertArrayHasKey( 'supports', $legacy );
		$this->assertFalse( $legacy['supports']['inserter'] );
		$this->assertArrayNotHasKey( 'supports', $current );
		$this->assertSame( 'wpxa-read-on-x-block', $current['editor_script'] );
		$this->assertArrayNotHasKey( 'editor_script', $previous );
		$this->assertArrayNotHasKey( 'editor_script', $legacy );

		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( (int) $post->ID, Meta::ARTICLE_URL, 'https://x.com/i/article/legacy-compat' );
		Functions\when( 'get_post' )->justReturn( $post );

		$attrs = array( 'label' => 'Read on X' );
		foreach ( array( Crosslink::BLOCK, Crosslink::BLOCK_LEGACY_PREVIOUS, Crosslink::BLOCK_LEGACY ) as $block_name ) {
			$callback = $captured[ $block_name ]['render_callback'];
			$html     = call_user_func( $callback, $attrs );
			$this->assertStringContainsString( 'https://x.com/i/article/legacy-compat', $html, $block_name );
			$this->assertStringContainsString( 'Read on X', $html, $block_name );
			$this->assertStringContainsString( 'wpxa-crosslink', $html, $block_name );
		}
	}
}
