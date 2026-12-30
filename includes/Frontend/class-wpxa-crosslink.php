<?php
/**
 * Front-end “Read & Discuss on X” cross-link.
 *
 * @package WPXA
 */

namespace WPXA\Frontend;

use WPXA\Admin\Settings;
use WPXA\Publish\Meta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode, block, and optional auto-append for the X Article link.
 */
final class Crosslink {

	public const SHORTCODE = 'wpxa_read_on_x';
	public const BLOCK     = 'radiancelux-article-publisher-for-x/read-on-x';

	/**
	 * Slug before v1.1.4 rename (hidden from inserter).
	 */
	public const BLOCK_LEGACY_PREVIOUS = 'x-articles-publisher/read-on-x';

	/**
	 * Pre-rename block name kept for posts saved under v1.0.0 (hidden from inserter).
	 */
	public const BLOCK_LEGACY = 'wp-x-articles/read-on-x';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * @param Settings|null $settings Settings.
	 */
	public function __construct( ?Settings $settings = null ) {
		$this->settings = $settings ?? new Settings();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_filter( 'the_content', array( $this, 'auto_append' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue CSS when cross-links may appear.
	 */
	public function enqueue_assets(): void {
		$settings = $this->settings->get();
		if ( empty( $settings['crosslink_enabled'] ) ) {
			return;
		}

		wp_register_style(
			'wpxa-crosslink',
			WPXA_URL . 'assets/css/crosslink.css',
			array(),
			WPXA_VERSION
		);

		if ( is_singular() || ! empty( $settings['crosslink_auto_append'] ) ) {
			wp_enqueue_style( 'wpxa-crosslink' );
		}
	}

	/**
	 * Register the Gutenberg block (server-side render, no build step).
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'wpxa-read-on-x-block',
			WPXA_URL . 'blocks/read-on-x/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			WPXA_VERSION,
			true
		);

		wp_register_style(
			'wpxa-crosslink',
			WPXA_URL . 'assets/css/crosslink.css',
			array(),
			WPXA_VERSION
		);

		$attributes = array(
			'label' => array(
				'type'    => 'string',
				'default' => '',
			),
		);

		$primary_args = array(
			'api_version'     => 3,
			'editor_script'   => 'wpxa-read-on-x-block',
			'style'           => 'wpxa-crosslink',
			'render_callback' => array( $this, 'render_block' ),
			'attributes'      => $attributes,
		);

		register_block_type( self::BLOCK, $primary_args );

		$hidden_alias_args = array(
			'api_version'     => 3,
			'style'           => 'wpxa-crosslink',
			'render_callback' => array( $this, 'render_block' ),
			'attributes'      => $attributes,
			'supports'        => array(
				'inserter' => false,
			),
		);

		register_block_type( self::BLOCK_LEGACY_PREVIOUS, $hidden_alias_args );
		register_block_type( self::BLOCK_LEGACY, $hidden_alias_args );
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array<string,string>|string $atts Attributes.
	 */
	public function shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'label' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		return $this->render( $post, (string) $atts['label'] );
	}

	/**
	 * Block render callback.
	 *
	 * @param array<string,mixed> $attributes Attributes.
	 */
	public function render_block( array $attributes = array() ): string {
		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$label = isset( $attributes['label'] ) ? (string) $attributes['label'] : '';
		return $this->render( $post, $label );
	}

	/**
	 * Optionally append the cross-link to the_content.
	 *
	 * @param string $content Content.
	 */
	public function auto_append( string $content ): string {
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$settings = $this->settings->get();
		if ( empty( $settings['crosslink_enabled'] ) || empty( $settings['crosslink_auto_append'] ) ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return $content;
		}

		$types = isset( $settings['post_types'] ) && is_array( $settings['post_types'] )
			? $settings['post_types']
			: array( 'post' );
		if ( ! in_array( $post->post_type, $types, true ) ) {
			return $content;
		}

		$html = $this->render( $post, '' );
		if ( '' === $html ) {
			return $content;
		}

		return $content . $html;
	}

	/**
	 * Build the cross-link HTML when enabled and a published article URL exists.
	 *
	 * Never exposes draft compose/edit URLs on the public frontend.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $label Optional label override.
	 */
	public function render( \WP_Post $post, string $label = '' ): string {
		$settings = $this->settings->get();
		if ( empty( $settings['crosslink_enabled'] ) ) {
			return '';
		}

		// Public cross-links only for published articles (not draft_created / failed / skipped).
		if ( Meta::STATUS_PUBLISHED !== Meta::get( (int) $post->ID, Meta::STATUS ) ) {
			return '';
		}

		$url = Meta::get( (int) $post->ID, Meta::ARTICLE_URL );
		if ( '' === $url ) {
			return '';
		}

		if ( '' === $label ) {
			$label = __( 'Read & Discuss on X', 'radiancelux-article-publisher-for-x' );
		} else {
			$label = sanitize_text_field( $label );
		}

		$html = sprintf(
			'<aside class="wpxa-crosslink" data-wpxa-crosslink="1"><a class="wpxa-crosslink__link" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></aside>',
			esc_url( $url ),
			esc_html( $label )
		);

		/**
		 * Filter the cross-link HTML.
		 *
		 * @param string   $html Cross-link markup.
		 * @param \WP_Post $post Post.
		 */
		$filtered = (string) apply_filters( 'wpxa_crosslink_html', $html, $post );
		return wp_kses_post( $filtered );
	}
}
