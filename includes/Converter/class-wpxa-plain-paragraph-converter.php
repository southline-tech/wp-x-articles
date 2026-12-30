<?php
/**
 * Minimal content_state converter (plain paragraphs only).
 *
 * Last-resort fallback when Html_To_Draft_Js_Converter is unavailable.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

use WPXA\Admin\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fallback converter producing unstyled blocks from stripped post content.
 */
final class Plain_Paragraph_Converter implements Content_Converter {

	/**
	 * Settings reader.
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
	 * {@inheritdoc}
	 */
	public function to_draft_payload( \WP_Post $post ) {
		$title_override = get_post_meta( (int) $post->ID, '_wpxa_title', true );
		$title          = is_string( $title_override ) && '' !== trim( $title_override )
			? trim( $title_override )
			: (string) $post->post_title;

		if ( '' === $title ) {
			$title = __( 'Untitled', 'radiancelux-article-publisher-for-x' );
		}

		$raw = (string) $post->post_content;
		if ( function_exists( 'parse_blocks' ) && false !== strpos( $raw, '<!-- wp:' ) ) {
			$text = $this->blocks_to_text( $raw );
		} else {
			$text = wp_strip_all_tags( $raw );
		}

		$text = trim( preg_replace( "/[ \t]+/u", ' ', str_replace( array( "\r\n", "\r" ), "\n", $text ) ) ?? '' );

		$blocks = array();
		if ( '' !== $text ) {
			foreach ( preg_split( "/\n{2,}/u", $text ) as $paragraph ) {
				$paragraph = trim( $paragraph );
				if ( '' === $paragraph ) {
					continue;
				}
				$blocks[] = array(
					'type'                => 'unstyled',
					'text'                => $paragraph,
					'inline_style_ranges' => array(),
					'entity_ranges'       => array(),
				);
			}
		}

		if ( empty( $blocks ) ) {
			$fallback = trim( (string) $post->post_excerpt );
			if ( '' === $fallback ) {
				$fallback = $title;
			}
			$blocks[] = array(
				'type'                => 'unstyled',
				'text'                => $fallback,
				'inline_style_ranges' => array(),
				'entity_ranges'       => array(),
			);
		}

		$entities = array();
		$settings = $this->settings->get();
		if ( ! empty( $settings['canonical_footer'] ) && function_exists( 'get_permalink' ) ) {
			$permalink = (string) get_permalink( $post );
			if ( '' !== $permalink ) {
				$prefix = __( 'Originally published at ', 'radiancelux-article-publisher-for-x' );
				$label  = $permalink;
				$text   = $prefix . $label;
				$key    = (string) count( $entities );
				$blocks[] = array(
					'type'                => 'unstyled',
					'text'                => $text,
					'inline_style_ranges' => array(),
					'entity_ranges'       => array(
						array(
							'key'    => (int) $key,
							'offset' => $this->utf16_len( $prefix ),
							'length' => $this->utf16_len( $label ),
						),
					),
				);
				$entities[] = array(
					'key'   => $key,
					'value' => array(
						'type'       => 'link',
						'mutability' => 'mutable',
						'data'       => array(
							'url' => $permalink,
						),
					),
				);
			}
		}

		$payload = array(
			'title'         => $title,
			'content_state' => array(
				'blocks'   => $blocks,
				'entities' => $entities,
			),
		);

		/**
		 * Filter the final content_state (and surrounding payload pieces Issue #2 may enrich).
		 *
		 * @param array{blocks:array,entities:array} $content_state Content state.
		 * @param \WP_Post                           $post          Post.
		 */
		$payload['content_state'] = apply_filters( 'wpxa_content_state', $payload['content_state'], $post );

		return $payload;
	}

	/**
	 * Flatten block comments to plain text.
	 *
	 * @param string $content Raw post content.
	 */
	private function blocks_to_text( string $content ): string {
		$blocks = parse_blocks( $content );
		$parts  = array();
		$this->collect_block_text( $blocks, $parts );
		return implode( "\n\n", $parts );
	}

	/**
	 * Recursively collect text from blocks.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks.
	 * @param string[]                       $parts  Accumulator.
	 */
	private function collect_block_text( array $blocks, array &$parts ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$inner = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
			if ( ! empty( $inner ) ) {
				$this->collect_block_text( $inner, $parts );
			}
			$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
			$text = trim( wp_strip_all_tags( $html ) );
			if ( '' !== $text ) {
				$parts[] = $text;
			}
		}
	}

	/**
	 * UTF-16 code unit length (DraftJS offset semantics).
	 *
	 * @param string $text Text.
	 */
	private function utf16_len( string $text ): int {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$utf16 = mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
			if ( is_string( $utf16 ) ) {
				return (int) ( strlen( $utf16 ) / 2 );
			}
		}
		return strlen( $text );
	}
}
