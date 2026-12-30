<?php
/**
 * Gutenberg / HTML → X Articles DraftJS content_state converter.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

use WPXA\Api\Media_Uploader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public converter facade for Publisher (Issue #3).
 */
final class Html_To_Draft_Js_Converter implements Converter_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function convert_post( object $post, array $options = array() ): array {
		$post_id   = isset( $post->ID ) ? (int) $post->ID : 0;
		$content   = isset( $post->post_content ) ? (string) $post->post_content : '';
		$title     = isset( $post->post_title ) ? (string) $post->post_title : '';
		$excerpt   = isset( $post->post_excerpt ) ? (string) $post->post_excerpt : '';

		if ( ! empty( $options['title_override'] ) ) {
			$title = (string) $options['title_override'];
		} elseif ( $post_id > 0 && function_exists( 'get_post_meta' ) ) {
			$override = get_post_meta( $post_id, '_wpxa_title', true );
			if ( is_string( $override ) && '' !== $override ) {
				$title = $override;
			}
		}

		$title = trim( wp_strip_all_tags( $title ) );
		if ( '' === $title ) {
			$title = __( 'Untitled', 'radiancelux-article-publisher-for-x' );
		}

		$media = isset( $options['media_uploader'] ) && $options['media_uploader'] instanceof Media_Uploader
			? $options['media_uploader']
			: null;

		$featured_id = 0;
		if ( isset( $options['featured_image_id'] ) ) {
			$featured_id = (int) $options['featured_image_id'];
		} elseif ( $post_id > 0 && function_exists( 'get_post_thumbnail_id' ) ) {
			$featured_id = (int) get_post_thumbnail_id( $post_id );
		}

		$builder = new Content_State_Builder();
		$inline  = new Inline_Parser( $builder );
		$parser  = new Block_Parser( $builder, $inline, $media, $post_id, $featured_id );

		// Optional KH subtitle as first unstyled block (SPEC §4).
		$subtitle = isset( $options['subtitle'] ) ? (string) $options['subtitle'] : '';
		if ( '' === $subtitle && $post_id > 0 && function_exists( 'get_post_meta' ) ) {
			$kh = get_post_meta( $post_id, '_kh_subtitle', true );
			if ( is_string( $kh ) && '' !== trim( $kh ) ) {
				$subtitle = $kh;
			}
		}
		if ( '' !== trim( $subtitle ) ) {
			$builder->add_block( 'unstyled', trim( wp_strip_all_tags( $subtitle ) ) );
		}

		$this->ingest_content( $parser, $content );

		$canonical = ! empty( $options['canonical_footer'] );
		$permalink = isset( $options['permalink'] ) ? (string) $options['permalink'] : '';
		if ( '' === $permalink && $post_id > 0 && function_exists( 'get_permalink' ) ) {
			$permalink = (string) get_permalink( $post_id );
		}
		if ( $canonical && '' !== $permalink ) {
			$this->append_canonical_footer( $builder, $permalink );
		}

		$builder->drop_empty_blocks();
		$fallback = '' !== trim( $excerpt ) ? trim( wp_strip_all_tags( $excerpt ) ) : $title;
		$builder->ensure_non_empty( $fallback );

		$state = $builder->to_array();

		/**
		 * Filter the final content_state before draft create.
		 *
		 * @param array               $state   content_state.
		 * @param object              $post    Source post.
		 * @param array<string,mixed> $options Options.
		 */
		$state = apply_filters( 'wpxa_content_state', $state, $post, $options );
		if ( ! is_array( $state ) || ! isset( $state['blocks'], $state['entities'] ) ) {
			$state = $builder->to_array();
		}

		$cover = null;
		if ( $featured_id > 0 && null !== $media ) {
			$uploaded = $media->upload_attachment( $featured_id, $post_id );
			if ( ! is_wp_error( $uploaded ) ) {
				$cover = array(
					'media_category' => $uploaded['media_category'],
					'media_id'       => $uploaded['media_id'],
				);
			} else {
				$builder->add_notice( $uploaded->get_error_message() );
			}
		}

		return array(
			'title'         => $title,
			'content_state' => array(
				'blocks'   => array_values( $state['blocks'] ),
				'entities' => array_values( $state['entities'] ),
			),
			'cover_media'   => $cover,
			'notices'       => $builder->notices(),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function convert_html( string $html, array $options = array() ): array {
		$builder = new Content_State_Builder();
		$inline  = new Inline_Parser( $builder );
		$media   = isset( $options['media_uploader'] ) && $options['media_uploader'] instanceof Media_Uploader
			? $options['media_uploader']
			: null;
		$post_id = isset( $options['post_id'] ) ? (int) $options['post_id'] : 0;
		$featured_id = isset( $options['featured_image_id'] ) ? (int) $options['featured_image_id'] : 0;

		$parser = new Block_Parser( $builder, $inline, $media, $post_id, $featured_id );
		$parser->parse_html( $html );

		if ( ! empty( $options['canonical_footer'] ) && ! empty( $options['permalink'] ) ) {
			$this->append_canonical_footer( $builder, (string) $options['permalink'] );
		}

		$builder->drop_empty_blocks();
		$builder->ensure_non_empty( isset( $options['fallback_text'] ) ? (string) $options['fallback_text'] : '' );

		$state = $builder->to_array();

		/**
		 * Filter HTML-only conversions as well.
		 *
		 * @param array               $state   content_state.
		 * @param object|null         $post    Null for HTML-only.
		 * @param array<string,mixed> $options Options.
		 */
		$filtered = apply_filters( 'wpxa_content_state', $state, null, $options );
		if ( is_array( $filtered ) && isset( $filtered['blocks'], $filtered['entities'] ) ) {
			$state = $filtered;
		}

		return array(
			'blocks'   => array_values( $state['blocks'] ),
			'entities' => array_values( $state['entities'] ),
		);
	}

	/**
	 * Ingest post_content: prefer Gutenberg blocks, else Classic HTML.
	 *
	 * @param Block_Parser $parser  Parser.
	 * @param string       $content Raw post_content.
	 */
	private function ingest_content( Block_Parser $parser, string $content ): void {
		$content = trim( $content );
		if ( '' === $content ) {
			return;
		}

		$has_blocks = function_exists( 'has_blocks' ) ? has_blocks( $content ) : ( false !== strpos( $content, '<!-- wp:' ) );

		if ( $has_blocks && function_exists( 'parse_blocks' ) ) {
			$blocks = parse_blocks( $content );
			if ( is_array( $blocks ) && ! empty( $blocks ) ) {
				$parser->parse_blocks( $blocks );
				return;
			}
		}

		// Classic: normalize with wpautop when available.
		$html = $content;
		if ( function_exists( 'wpautop' ) && false === strpos( $content, '<!-- wp:' ) ) {
			$html = wpautop( $content );
		}
		$parser->parse_html( $html );
	}

	/**
	 * Append canonical footer block with link entity.
	 *
	 * @param Content_State_Builder $builder   Builder.
	 * @param string                $permalink Permalink URL.
	 */
	private function append_canonical_footer( Content_State_Builder $builder, string $permalink ): void {
		$permalink = esc_url_raw( $permalink );
		if ( '' === $permalink ) {
			return;
		}

		$prefix = __( 'Originally published at ', 'radiancelux-article-publisher-for-x' );
		$text   = $prefix . $permalink;
		$key    = $builder->add_entity( 'link', 'mutable', array( 'url' => $permalink ) );
		$offset = Utf16::length( $prefix );

		$builder->add_block(
			'unstyled',
			$text,
			array(),
			array(
				array(
					'key'    => $key,
					'offset' => $offset,
					'length' => Utf16::length( $permalink ),
				),
			)
		);
	}
}
