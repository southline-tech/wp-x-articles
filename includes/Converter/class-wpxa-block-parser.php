<?php
/**
 * Map Gutenberg parse_blocks() trees (and Classic HTML) into content_state.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

use WPXA\Api\Media_Uploader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block → DraftJS mapping per SPEC section 4.
 */
final class Block_Parser {

	/**
	 * @var Content_State_Builder
	 */
	private Content_State_Builder $builder;

	/**
	 * @var Inline_Parser
	 */
	private Inline_Parser $inline;

	/**
	 * Optional media uploader for images.
	 *
	 * @var Media_Uploader|null
	 */
	private ?Media_Uploader $media;

	/**
	 * Post id for media cache / notices context.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * Featured image attachment id to skip when it appears first in body.
	 *
	 * @var int
	 */
	private int $featured_id;

	/**
	 * Whether the first content image matched the featured image (skip once).
	 *
	 * @var bool
	 */
	private bool $skipped_featured = false;

	/**
	 * @param Content_State_Builder $builder     Builder.
	 * @param Inline_Parser         $inline      Inline parser.
	 * @param Media_Uploader|null   $media       Media uploader.
	 * @param int                   $post_id     Post id.
	 * @param int                   $featured_id Featured attachment id.
	 */
	public function __construct(
		Content_State_Builder $builder,
		Inline_Parser $inline,
		?Media_Uploader $media = null,
		int $post_id = 0,
		int $featured_id = 0
	) {
		$this->builder     = $builder;
		$this->inline      = $inline;
		$this->media       = $media;
		$this->post_id     = $post_id;
		$this->featured_id = $featured_id;
	}

	/**
	 * Parse a list of Gutenberg blocks.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks from parse_blocks().
	 */
	public function parse_blocks( array $blocks ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$this->parse_block( $block );
		}
	}

	/**
	 * Parse Classic / rendered HTML into blocks via a block-level HTML walker.
	 *
	 * @param string $html HTML document fragment.
	 */
	public function parse_html( string $html ): void {
		$html = trim( $html );
		if ( '' === $html ) {
			return;
		}

		$wrapped  = '<?xml encoding="utf-8"?><div id="wpxa-root">' . $html . '</div>';
		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		$loaded   = $dom->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			$parsed = $this->inline->parse( $html );
			if ( '' !== trim( $parsed['text'] ) ) {
				$this->builder->add_block( 'unstyled', $parsed['text'], $parsed['inline_style_ranges'], $parsed['entity_ranges'] );
			}
			return;
		}

		$root = $dom->getElementById( 'wpxa-root' );
		if ( ! $root ) {
			return;
		}

		$this->walk_block_nodes( $root );
	}

	/**
	 * Walk top-level block-ish HTML nodes.
	 *
	 * @param \DOMNode $node Parent.
	 */
	private function walk_block_nodes( \DOMNode $node ): void {
		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				$text = trim( (string) $child->nodeValue );
				if ( '' !== $text ) {
					$parsed = $this->inline->parse( htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					$this->builder->add_block( 'unstyled', $parsed['text'], $parsed['inline_style_ranges'], $parsed['entity_ranges'] );
				}
				continue;
			}

			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}

			/** @var \DOMElement $child */
			$tag = strtolower( $child->tagName );

			switch ( $tag ) {
				case 'h1':
					$this->add_rich_block( 'header-one', $this->inner_html( $child ) );
					break;
				case 'h2':
				case 'h3':
				case 'h4':
				case 'h5':
				case 'h6':
					$this->add_rich_block( 'header-two', $this->inner_html( $child ) );
					break;
				case 'p':
					$this->add_rich_block( 'unstyled', $this->inner_html( $child ) );
					break;
				case 'blockquote':
					$this->parse_blockquote_html( $child );
					break;
				case 'ul':
					$this->parse_list_html( $child, 'unordered-list-item' );
					break;
				case 'ol':
					$this->parse_list_html( $child, 'ordered-list-item' );
					break;
				case 'pre':
					$this->add_code_markdown( $child->textContent ?? '', $this->detect_language( $child ) );
					break;
				case 'hr':
					$this->builder->add_atomic( 'divider', 'immutable', array() );
					break;
				case 'table':
					$this->add_table_markdown( $child );
					break;
				case 'img':
					$this->add_image_from_src(
						(string) $child->getAttribute( 'src' ),
						(string) $child->getAttribute( 'alt' ),
						0
					);
					break;
				case 'figure':
					$this->parse_figure_html( $child );
					break;
				case 'div':
				case 'section':
				case 'article':
				case 'main':
				case 'span':
					$this->walk_block_nodes( $child );
					break;
				default:
					// Unknown wrappers: try children, else reduce to text.
					if ( $child->hasChildNodes() ) {
						$this->walk_block_nodes( $child );
					} else {
						$parsed = $this->inline->parse( $this->inner_html( $child ) );
						if ( '' !== trim( $parsed['text'] ) ) {
							$this->builder->add_block( 'unstyled', $parsed['text'], $parsed['inline_style_ranges'], $parsed['entity_ranges'] );
						}
					}
					break;
			}
		}
	}

	/**
	 * Parse one Gutenberg block (filterable via wpxa_block_mapping).
	 *
	 * @param array<string,mixed> $block Block.
	 */
	private function parse_block( array $block ): void {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';

		/**
		 * Filter the mapped DraftJS representation before default handling.
		 *
		 * Returning a non-null array short-circuits built-in mapping. Shape:
		 * `{ handled: true }` to skip, or leave null for default.
		 *
		 * @param null|array<string,mixed> $mapped Mapped hint.
		 * @param array<string,mixed>      $block  Source block.
		 */
		$mapped = apply_filters( 'wpxa_block_mapping', null, $block );
		if ( is_array( $mapped ) && ! empty( $mapped['handled'] ) ) {
			return;
		}

		if ( '' === $name ) {
			$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
			if ( '' !== trim( $html ) ) {
				$this->parse_html( $html );
			}
			return;
		}

		$attrs       = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$inner_html  = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
		$inner_blocks = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();

		switch ( $name ) {
			case 'core/paragraph':
				$this->add_rich_block( 'unstyled', $inner_html );
				break;

			case 'core/heading':
				$level = isset( $attrs['level'] ) ? (int) $attrs['level'] : 2;
				$type  = ( 1 === $level ) ? 'header-one' : 'header-two';
				$this->add_rich_block( $type, $inner_html );
				break;

			case 'core/list':
				$ordered = ! empty( $attrs['ordered'] );
				$type    = $ordered ? 'ordered-list-item' : 'unordered-list-item';
				if ( ! empty( $inner_blocks ) ) {
					$this->parse_list_blocks( $inner_blocks, $type );
				} else {
					$this->parse_html( $inner_html );
				}
				break;

			case 'core/list-item':
				$this->add_rich_block( 'unordered-list-item', $inner_html );
				break;

			case 'core/quote':
			case 'core/pullquote':
				$this->parse_quote_block( $block );
				break;

			case 'core/code':
			case 'core/preformatted':
				$lang = isset( $attrs['language'] ) ? (string) $attrs['language'] : '';
				$code = $this->extract_code_text( $inner_html );
				$this->add_code_markdown( $code, $lang );
				break;

			case 'core/table':
				$this->add_table_from_block( $block );
				break;

			case 'core/separator':
				$this->builder->add_atomic( 'divider', 'immutable', array() );
				break;

			case 'core/image':
				$this->parse_image_block( $attrs, $inner_html );
				break;

			case 'core/gallery':
				if ( ! empty( $inner_blocks ) ) {
					foreach ( $inner_blocks as $inner ) {
						if ( is_array( $inner ) ) {
							$this->parse_block( $inner );
						}
					}
				} elseif ( ! empty( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) {
					foreach ( $attrs['ids'] as $id ) {
						$this->add_image_attachment( (int) $id, '' );
					}
				}
				break;

			case 'core/embed':
				$this->parse_embed_block( $attrs, $inner_html );
				break;

			case 'core/html':
				$this->parse_html( $inner_html );
				break;

			case 'core/buttons':
			case 'core/button':
				$this->parse_button_block( $attrs, $inner_html, $inner_blocks );
				break;

			case 'core/verse':
				$text = wp_strip_all_tags( $inner_html );
				$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				foreach ( preg_split( "/\r\n|\n|\r/", $text ) as $line ) {
					if ( '' !== $line ) {
						$this->builder->add_block( 'unstyled', $line );
					}
				}
				break;

			case 'core/group':
			case 'core/columns':
			case 'core/column':
			case 'core/cover':
			case 'core/media-text':
				$this->parse_blocks( $inner_blocks );
				break;

			case 'core/shortcode':
			default:
				// Unknown / dynamic: prefer rendered HTML; else recurse.
				if ( ! empty( $inner_blocks ) ) {
					$this->parse_blocks( $inner_blocks );
				} elseif ( '' !== trim( $inner_html ) ) {
					$this->parse_html( $inner_html );
				}
				break;
		}
	}

	/**
	 * @param string $type Block type.
	 * @param string $html Inner HTML.
	 */
	private function add_rich_block( string $type, string $html ): void {
		$parsed = $this->inline->parse( $html );
		$text   = $parsed['text'];
		if ( '' === trim( $text ) ) {
			return;
		}
		$this->builder->add_block( $type, $text, $parsed['inline_style_ranges'], $parsed['entity_ranges'] );
	}

	/**
	 * @param array<int,array<string,mixed>> $items List item blocks.
	 * @param string                         $type  List item type.
	 */
	private function parse_list_blocks( array $items, string $type ): void {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$inner_html   = isset( $item['innerHTML'] ) ? (string) $item['innerHTML'] : '';
			$inner_blocks = isset( $item['innerBlocks'] ) && is_array( $item['innerBlocks'] ) ? $item['innerBlocks'] : array();

			// Nested lists appear as child blocks; flatten per SPEC.
			$nested = array();
			foreach ( $inner_blocks as $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}
				$child_name = isset( $child['blockName'] ) ? (string) $child['blockName'] : '';
				if ( 'core/list' === $child_name ) {
					$nested[] = $child;
				}
			}

			$this->add_rich_block( $type, $inner_html );
			foreach ( $nested as $list ) {
				$attrs    = isset( $list['attrs'] ) && is_array( $list['attrs'] ) ? $list['attrs'] : array();
				$ordered  = ! empty( $attrs['ordered'] );
				$sub_type = $ordered ? 'ordered-list-item' : 'unordered-list-item';
				$children = isset( $list['innerBlocks'] ) && is_array( $list['innerBlocks'] ) ? $list['innerBlocks'] : array();
				$this->parse_list_blocks( $children, $sub_type );
			}
		}
	}

	/**
	 * @param \DOMElement $ul_or_ol List element.
	 * @param string      $type     Item type.
	 */
	private function parse_list_html( \DOMElement $ul_or_ol, string $type ): void {
		foreach ( $ul_or_ol->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			/** @var \DOMElement $child */
			$tag = strtolower( $child->tagName );
			if ( 'li' === $tag ) {
				// Separate nested lists from item text.
				$clone_html = '';
				$nested     = array();
				foreach ( $child->childNodes as $li_child ) {
					if ( XML_ELEMENT_NODE === $li_child->nodeType ) {
						$li_tag = strtolower( $li_child->tagName );
						if ( 'ul' === $li_tag || 'ol' === $li_tag ) {
							$nested[] = $li_child;
							continue;
						}
					}
					$clone_html .= $this->node_html( $li_child );
				}
				$this->add_rich_block( $type, $clone_html );
				foreach ( $nested as $sub ) {
					$sub_type = ( 'ol' === strtolower( $sub->tagName ) ) ? 'ordered-list-item' : 'unordered-list-item';
					$this->parse_list_html( $sub, $sub_type );
				}
			} elseif ( 'ul' === $tag ) {
				$this->parse_list_html( $child, 'unordered-list-item' );
			} elseif ( 'ol' === $tag ) {
				$this->parse_list_html( $child, 'ordered-list-item' );
			}
		}
	}

	/**
	 * @param array<string,mixed> $block Quote block.
	 */
	private function parse_quote_block( array $block ): void {
		$inner_blocks = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
		$attrs        = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$inner_html   = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';

		if ( ! empty( $inner_blocks ) ) {
			foreach ( $inner_blocks as $inner ) {
				if ( ! is_array( $inner ) ) {
					continue;
				}
				$html = isset( $inner['innerHTML'] ) ? (string) $inner['innerHTML'] : '';
				$this->add_rich_block( 'blockquote', $html );
			}
		} else {
			$this->parse_html_as_blockquotes( $inner_html );
		}

		$citation = '';
		if ( ! empty( $attrs['citation'] ) ) {
			$citation = (string) $attrs['citation'];
		} elseif ( preg_match( '#<cite[^>]*>(.*?)</cite>#is', $inner_html, $m ) ) {
			$citation = wp_strip_all_tags( $m[1] );
		}

		if ( '' !== trim( $citation ) ) {
			$this->builder->add_block( 'blockquote', '— ' . trim( html_entity_decode( $citation, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		}
	}

	/**
	 * @param \DOMElement $el Blockquote element.
	 */
	private function parse_blockquote_html( \DOMElement $el ): void {
		$citation = '';
		foreach ( $el->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType && 'cite' === strtolower( $child->tagName ) ) {
				$citation = trim( (string) $child->textContent );
				continue;
			}
			if ( XML_ELEMENT_NODE === $child->nodeType && 'p' === strtolower( $child->tagName ) ) {
				$this->add_rich_block( 'blockquote', $this->inner_html( $child ) );
				continue;
			}
			if ( XML_TEXT_NODE === $child->nodeType ) {
				$text = trim( (string) $child->nodeValue );
				if ( '' !== $text ) {
					$this->builder->add_block( 'blockquote', $text );
				}
				continue;
			}
			if ( XML_ELEMENT_NODE === $child->nodeType ) {
				$this->add_rich_block( 'blockquote', $this->inner_html( $child ) );
			}
		}
		if ( '' !== $citation ) {
			$this->builder->add_block( 'blockquote', '— ' . $citation );
		}
	}

	/**
	 * @param string $html Quote HTML.
	 */
	private function parse_html_as_blockquotes( string $html ): void {
		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?><div id="wpxa-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$root = $dom->getElementById( 'wpxa-root' );
		if ( $root ) {
			$this->parse_blockquote_html( $root );
		}
	}

	/**
	 * @param string $code Code text.
	 * @param string $lang Language hint.
	 */
	private function add_code_markdown( string $code, string $lang = '' ): void {
		$code = html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$code = preg_replace( "/\r\n?/", "\n", $code );
		$code = null === $code ? '' : rtrim( $code, "\n" );
		$lang = preg_replace( '/[^a-zA-Z0-9_+\#\-]/', '', $lang ) ?? '';

		$fence = '```' . $lang . "\n" . $code . "\n```";
		$this->builder->add_atomic(
			'markdown',
			'mutable',
			array( 'markdown' => $fence )
		);
	}

	/**
	 * @param \DOMElement $table Table element.
	 */
	private function add_table_markdown( \DOMElement $table ): void {
		$rows = array();
		foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
			$cells = array();
			foreach ( $tr->childNodes as $cell ) {
				if ( XML_ELEMENT_NODE !== $cell->nodeType ) {
					continue;
				}
				$tag = strtolower( $cell->tagName );
				if ( 'th' !== $tag && 'td' !== $tag ) {
					continue;
				}
				$text = trim( preg_replace( '/\s+/u', ' ', (string) $cell->textContent ) ?? '' );
				$text = str_replace( '|', '\\|', $text );
				$cells[] = $text;
			}
			if ( ! empty( $cells ) ) {
				$rows[] = $cells;
			}
		}

		if ( empty( $rows ) ) {
			return;
		}

		$col_count = 0;
		foreach ( $rows as $row ) {
			$col_count = max( $col_count, count( $row ) );
		}

		$normalize = static function ( array $row ) use ( $col_count ): array {
			while ( count( $row ) < $col_count ) {
				$row[] = '';
			}
			return array_slice( $row, 0, $col_count );
		};

		$header = $normalize( $rows[0] );
		$lines  = array();
		$lines[] = '| ' . implode( ' | ', $header ) . ' |';
		$lines[] = '| ' . implode( ' | ', array_fill( 0, $col_count, '---' ) ) . ' |';
		for ( $i = 1, $n = count( $rows ); $i < $n; $i++ ) {
			$lines[] = '| ' . implode( ' | ', $normalize( $rows[ $i ] ) ) . ' |';
		}

		$this->builder->add_atomic(
			'markdown',
			'mutable',
			array( 'markdown' => implode( "\n", $lines ) )
		);
	}

	/**
	 * @param array<string,mixed> $block Table block.
	 */
	private function add_table_from_block( array $block ): void {
		$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
		if ( '' === trim( $html ) ) {
			return;
		}
		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?><div id="wpxa-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$root = $dom->getElementById( 'wpxa-root' );
		if ( ! $root ) {
			return;
		}
		$tables = $root->getElementsByTagName( 'table' );
		if ( 0 === $tables->length ) {
			return;
		}
		$this->add_table_markdown( $tables->item( 0 ) );
	}

	/**
	 * @param array<string,mixed> $attrs Image attrs.
	 * @param string              $html  Inner HTML.
	 */
	private function parse_image_block( array $attrs, string $html ): void {
		$id      = isset( $attrs['id'] ) ? (int) $attrs['id'] : 0;
		$caption = isset( $attrs['caption'] ) ? (string) $attrs['caption'] : '';
		if ( '' === $caption && preg_match( '#<figcaption[^>]*>(.*?)</figcaption>#is', $html, $m ) ) {
			$caption = wp_strip_all_tags( $m[1] );
		}
		$url = isset( $attrs['url'] ) ? (string) $attrs['url'] : '';
		if ( '' === $url && preg_match( '#<img[^>]+src=["\']([^"\']+)#i', $html, $m ) ) {
			$url = $m[1];
		}

		if ( $id > 0 ) {
			$this->add_image_attachment( $id, $caption );
			return;
		}
		$this->add_image_from_src( $url, $caption, 0 );
	}

	/**
	 * @param \DOMElement $figure Figure element.
	 */
	private function parse_figure_html( \DOMElement $figure ): void {
		$src     = '';
		$caption = '';
		foreach ( $figure->getElementsByTagName( 'img' ) as $img ) {
			$src = (string) $img->getAttribute( 'src' );
			break;
		}
		foreach ( $figure->getElementsByTagName( 'figcaption' ) as $cap ) {
			$caption = trim( (string) $cap->textContent );
			break;
		}
		$this->add_image_from_src( $src, $caption, 0 );
	}

	/**
	 * @param int    $attachment_id Attachment id.
	 * @param string $caption       Caption.
	 */
	private function add_image_attachment( int $attachment_id, string $caption ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}

		if ( $attachment_id === $this->featured_id && ! $this->skipped_featured ) {
			$this->skipped_featured = true;
			return;
		}

		if ( function_exists( 'wp_attachment_is_image' ) && ! wp_attachment_is_image( $attachment_id ) ) {
			$this->builder->add_notice( __( 'Inline image skipped: attachment is not an image.', 'radiancelux-article-publisher-for-x' ) );
			return;
		}

		// When a user context is active, require read access to the attachment.
		if ( function_exists( 'get_current_user_id' ) && (int) get_current_user_id() > 0 ) {
			if ( ! current_user_can( 'read_post', $attachment_id ) ) {
				$this->builder->add_notice( __( 'Inline image skipped: insufficient permission to read attachment.', 'radiancelux-article-publisher-for-x' ) );
				return;
			}
		}

		if ( null === $this->media ) {
			$this->builder->add_notice( __( 'Inline image skipped: media uploader not available.', 'radiancelux-article-publisher-for-x' ) );
			return;
		}

		$result = $this->media->upload_attachment( $attachment_id, $this->post_id );
		if ( is_wp_error( $result ) ) {
			$this->builder->add_notice( $result->get_error_message() );
			return;
		}

		$data = array(
			'media_items' => array(
				array(
					'media_category' => $result['media_category'],
					'media_id'       => $result['media_id'],
				),
			),
		);
		if ( '' !== trim( $caption ) ) {
			$data['caption'] = trim( html_entity_decode( $caption, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		$this->builder->add_atomic( 'image', 'immutable', $data );
	}

	/**
	 * @param string $src            Image URL.
	 * @param string $caption        Caption.
	 * @param int    $attachment_id  Optional attachment id.
	 */
	private function add_image_from_src( string $src, string $caption, int $attachment_id ): void {
		if ( $attachment_id > 0 ) {
			$this->add_image_attachment( $attachment_id, $caption );
			return;
		}

		if ( '' === $src ) {
			return;
		}

		// Resolve attachment from URL when possible.
		if ( function_exists( 'attachment_url_to_postid' ) ) {
			$id = (int) attachment_url_to_postid( $src );
			if ( $id > 0 ) {
				$this->add_image_attachment( $id, $caption );
				return;
			}
		}

		$this->builder->add_notice(
			sprintf(
				/* translators: %s: image URL */
				__( 'Inline image skipped (unsupported or unresolved): %s', 'radiancelux-article-publisher-for-x' ),
				$src
			)
		);
	}

	/**
	 * @param array<string,mixed> $attrs Embed attrs.
	 * @param string              $html  Inner HTML.
	 */
	private function parse_embed_block( array $attrs, string $html ): void {
		$url = isset( $attrs['url'] ) ? (string) $attrs['url'] : '';
		if ( '' === $url && preg_match( '#https?://[^\s"\'<>]+#i', $html, $m ) ) {
			$url = $m[0];
		}

		$post_id = $this->extract_x_post_id( $url );
		if ( null !== $post_id ) {
			$this->builder->add_atomic(
				'post',
				'immutable',
				array( 'post_id' => $post_id )
			);
			return;
		}

		if ( '' !== $url && $this->is_http_url( $url ) ) {
			$text = $url;
			$key  = $this->builder->add_entity( 'link', 'mutable', array( 'url' => esc_url_raw( $url ) ) );
			$this->builder->add_block(
				'unstyled',
				$text,
				array(),
				array(
					array(
						'key'    => $key,
						'offset' => 0,
						'length' => Utf16::length( $text ),
					),
				)
			);
		}
	}

	/**
	 * @param array<string,mixed>            $attrs        Attrs.
	 * @param string                         $html         HTML.
	 * @param array<int,array<string,mixed>> $inner_blocks Inner.
	 */
	private function parse_button_block( array $attrs, string $html, array $inner_blocks ): void {
		if ( ! empty( $inner_blocks ) ) {
			foreach ( $inner_blocks as $inner ) {
				if ( is_array( $inner ) ) {
					$this->parse_button_block(
						isset( $inner['attrs'] ) && is_array( $inner['attrs'] ) ? $inner['attrs'] : array(),
						isset( $inner['innerHTML'] ) ? (string) $inner['innerHTML'] : '',
						isset( $inner['innerBlocks'] ) && is_array( $inner['innerBlocks'] ) ? $inner['innerBlocks'] : array()
					);
				}
			}
			return;
		}

		$url   = isset( $attrs['url'] ) ? (string) $attrs['url'] : '';
		$label = isset( $attrs['text'] ) ? (string) $attrs['text'] : '';
		if ( '' === $label ) {
			$label = trim( wp_strip_all_tags( $html ) );
		}
		if ( '' === $url && preg_match( '#href=["\']([^"\']+)#i', $html, $m ) ) {
			$url = $m[1];
		}
		if ( '' === $label && '' === $url ) {
			return;
		}

		$text = ( '' !== $label ? $label : 'Link' ) . ( '' !== $url ? ': ' . $url : '' );
		$ranges = array();
		if ( '' !== $url && $this->is_http_url( $url ) ) {
			$key      = $this->builder->add_entity( 'link', 'mutable', array( 'url' => esc_url_raw( $url ) ) );
			$ranges[] = array(
				'key'    => $key,
				'offset' => 0,
				'length' => Utf16::length( $text ),
			);
		}
		$this->builder->add_block( 'unstyled', $text, array(), $ranges );
	}

	/**
	 * Extract numeric post id from an X/Twitter status URL.
	 *
	 * @param string $url URL.
	 */
	public function extract_x_post_id( string $url ): ?string {
		if ( '' === $url ) {
			return null;
		}
		if ( preg_match( '#(?:twitter\.com|x\.com)/[^/]+/status(?:es)?/([0-9]{1,19})#i', $url, $m ) ) {
			return $m[1];
		}
		return null;
	}

	/**
	 * @param string $html Code block HTML.
	 */
	private function extract_code_text( string $html ): string {
		if ( preg_match( '#<code[^>]*>(.*?)</code>#is', $html, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '#<pre[^>]*>(.*?)</pre>#is', $html, $m ) ) {
			return $m[1];
		}
		return wp_strip_all_tags( $html );
	}

	/**
	 * @param \DOMElement $el Element.
	 */
	private function detect_language( \DOMElement $el ): string {
		$class = $el->getAttribute( 'class' );
		foreach ( $el->getElementsByTagName( 'code' ) as $code ) {
			$class .= ' ' . $code->getAttribute( 'class' );
		}
		if ( preg_match( '/language-([a-zA-Z0-9_+\#\-]+)/', $class, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * @param \DOMElement $el Element.
	 */
	private function inner_html( \DOMElement $el ): string {
		$html = '';
		foreach ( $el->childNodes as $child ) {
			$html .= $this->node_html( $child );
		}
		return $html;
	}

	/**
	 * @param \DOMNode $node Node.
	 */
	private function node_html( \DOMNode $node ): string {
		if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) {
			return htmlspecialchars( (string) $node->nodeValue, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $node->ownerDocument ? $node->ownerDocument->saveHTML( $node ) : '';
	}

	/**
	 * @param string $url URL.
	 */
	private function is_http_url( string $url ): bool {
		return (bool) preg_match( '#^https?://#i', $url );
	}
}
