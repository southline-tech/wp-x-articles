<?php
/**
 * Walk inline HTML into plain text, DraftJS style ranges, and link entities.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses rich-text HTML fragments (paragraph / heading / list item bodies).
 */
final class Inline_Parser {

	/**
	 * Content state builder used to allocate link entity keys.
	 *
	 * @var Content_State_Builder
	 */
	private Content_State_Builder $builder;

	/**
	 * @param Content_State_Builder $builder Shared builder.
	 */
	public function __construct( Content_State_Builder $builder ) {
		$this->builder = $builder;
	}

	/**
	 * Parse an HTML fragment into text + ranges.
	 *
	 * @param string $html HTML fragment (may be a full element or inner HTML).
	 * @return array{
	 *     text: string,
	 *     inline_style_ranges: array<int,array{offset:int,length:int,style:string}>,
	 *     entity_ranges: array<int,array{key:int,offset:int,length:int}>
	 * }
	 */
	public function parse( string $html ): array {
		$html = trim( $html );
		if ( '' === $html ) {
			return array(
				'text'                => '',
				'inline_style_ranges' => array(),
				'entity_ranges'       => array(),
			);
		}

		// Fast path: no tags.
		if ( false === strpos( $html, '<' ) ) {
			$text = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return array(
				'text'                => $this->normalize_whitespace( $text ),
				'inline_style_ranges' => array(),
				'entity_ranges'       => array(),
			);
		}

		$wrapped = '<?xml encoding="utf-8"?><div id="wpxa-root">' . $html . '</div>';

		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		$loaded   = $dom->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			$text = wp_strip_all_tags( $html );
			return array(
				'text'                => $this->normalize_whitespace( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				'inline_style_ranges' => array(),
				'entity_ranges'       => array(),
			);
		}

		$root = $dom->getElementById( 'wpxa-root' );
		if ( ! $root ) {
			$text = wp_strip_all_tags( $html );
			return array(
				'text'                => $this->normalize_whitespace( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				'inline_style_ranges' => array(),
				'entity_ranges'       => array(),
			);
		}

		$state = array(
			'text'   => '',
			'styles' => array(),
			'ranges' => array(),
		);

		$this->walk( $root, $state, array() );

		return array(
			'text'                => $state['text'],
			'inline_style_ranges' => $state['styles'],
			'entity_ranges'       => $state['ranges'],
		);
	}

	/**
	 * Recursively walk DOM nodes.
	 *
	 * @param \DOMNode             $node   Node.
	 * @param array<string,mixed>  $state  Accumulator (by ref).
	 * @param array<int,string>    $styles Active style stack.
	 */
	private function walk( \DOMNode $node, array &$state, array $styles ): void {
		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				$this->append_text( (string) $child->nodeValue, $state, $styles );
				continue;
			}

			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}

			/** @var \DOMElement $child */
			$tag = strtolower( $child->tagName );

			if ( 'br' === $tag ) {
				$this->append_text( "\n", $state, $styles );
				continue;
			}

			if ( in_array( $tag, array( 'script', 'style' ), true ) ) {
				continue;
			}

			// Inline code: render as plain text (optionally with backticks).
			if ( 'code' === $tag && 'pre' !== strtolower( (string) ( $child->parentNode->nodeName ?? '' ) ) ) {
				$code_text = $child->textContent ?? '';
				$code_text = html_entity_decode( $code_text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$this->append_text( '`' . $code_text . '`', $state, $styles );
				continue;
			}

			$next_styles = $styles;
			$style       = $this->style_for_tag( $tag );
			if ( null !== $style ) {
				$next_styles[] = $style;
			}

			if ( 'a' === $tag ) {
				$href = trim( (string) $child->getAttribute( 'href' ) );
				$start = Utf16::length( $state['text'] );
				$this->walk( $child, $state, $next_styles );
				$end = Utf16::length( $state['text'] );
				$len = $end - $start;
				if ( $len > 0 && '' !== $href && $this->is_http_url( $href ) ) {
					$key = $this->builder->add_entity(
						'link',
						'mutable',
						array( 'url' => esc_url_raw( $href ) )
					);
					$state['ranges'][] = array(
						'key'    => $key,
						'offset' => $start,
						'length' => $len,
					);
				}
				continue;
			}

			$this->walk( $child, $state, $next_styles );
		}
	}

	/**
	 * Append text and open style ranges for the span.
	 *
	 * @param string              $text   Text chunk.
	 * @param array<string,mixed> $state  Accumulator.
	 * @param array<int,string>   $styles Active styles.
	 */
	private function append_text( string $text, array &$state, array $styles ): void {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Collapse runs of spaces/tabs but keep newlines from <br>.
		$text = preg_replace( '/[ \t\r\f\v]+/u', ' ', $text );
		if ( null === $text || '' === $text ) {
			return;
		}

		$offset = Utf16::length( $state['text'] );
		$length = Utf16::length( $text );
		$state['text'] .= $text;

		$unique = array_values( array_unique( $styles ) );
		foreach ( $unique as $style ) {
			$state['styles'][] = array(
				'offset' => $offset,
				'length' => $length,
				'style'  => $style,
			);
		}
	}

	/**
	 * Map an HTML tag to an allowed DraftJS inline style.
	 *
	 * @param string $tag Tag name.
	 */
	private function style_for_tag( string $tag ): ?string {
		switch ( $tag ) {
			case 'strong':
			case 'b':
				return 'bold';
			case 'em':
			case 'i':
				return 'italic';
			case 's':
			case 'del':
			case 'strike':
				return 'strikethrough';
			default:
				return null;
		}
	}

	/**
	 * @param string $url URL.
	 */
	private function is_http_url( string $url ): bool {
		return (bool) preg_match( '#^https?://#i', $url );
	}

	/**
	 * Normalize whitespace for tag-free fragments.
	 *
	 * @param string $text Text.
	 */
	private function normalize_whitespace( string $text ): string {
		$text = preg_replace( '/[ \t\r\f\v]+/u', ' ', $text );
		return null === $text ? '' : trim( $text );
	}
}
