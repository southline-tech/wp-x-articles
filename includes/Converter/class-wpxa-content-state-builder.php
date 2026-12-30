<?php
/**
 * Accumulates DraftJS blocks and entities for X Articles content_state.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a schema-valid content_state (entities as key/value array).
 */
final class Content_State_Builder {

	public const MARKDOWN_BUDGET = 10000;

	/**
	 * Allowed block types (X API v2.175).
	 *
	 * @var array<int,string>
	 */
	public const BLOCK_TYPES = array(
		'unstyled',
		'header-one',
		'header-two',
		'unordered-list-item',
		'ordered-list-item',
		'blockquote',
		'atomic',
	);

	/**
	 * Allowed inline styles.
	 *
	 * @var array<int,string>
	 */
	public const INLINE_STYLES = array( 'bold', 'italic', 'strikethrough' );

	/**
	 * Allowed entity types.
	 *
	 * @var array<int,string>
	 */
	public const ENTITY_TYPES = array(
		'post',
		'link',
		'image',
		'emoji',
		'markdown',
		'divider',
		'latex',
	);

	/**
	 * @var array<int,array<string,mixed>>
	 */
	private array $blocks = array();

	/**
	 * @var array<int,array{key:string,value:array{type:string,mutability:string,data:array<string,mixed>}}>
	 */
	private array $entities = array();

	/**
	 * Next entity key (integer, emitted as string in entities[].key).
	 *
	 * @var int
	 */
	private int $next_key = 0;

	/**
	 * Running markdown weighted length.
	 *
	 * @var int
	 */
	private int $markdown_weight = 0;

	/**
	 * Notices collected during build (truncation, skips, …).
	 *
	 * @var array<int,string>
	 */
	private array $notices = array();

	/**
	 * Add a text-bearing block.
	 *
	 * @param string                              $type                 Block type.
	 * @param string                              $text                 Plain text (UTF-8).
	 * @param array<int,array<string,mixed>>      $inline_style_ranges  Style ranges.
	 * @param array<int,array<string,mixed>>      $entity_ranges        Entity ranges (key as int).
	 * @param array<string,mixed>                 $data                 Optional block data.
	 */
	public function add_block(
		string $type,
		string $text,
		array $inline_style_ranges = array(),
		array $entity_ranges = array(),
		array $data = array()
	): void {
		if ( ! in_array( $type, self::BLOCK_TYPES, true ) ) {
			$type = 'unstyled';
		}

		$styles = array();
		foreach ( $inline_style_ranges as $range ) {
			$style = isset( $range['style'] ) ? (string) $range['style'] : '';
			if ( ! in_array( $style, self::INLINE_STYLES, true ) ) {
				continue;
			}
			$styles[] = array(
				'offset' => (int) ( $range['offset'] ?? 0 ),
				'length' => (int) ( $range['length'] ?? 0 ),
				'style'  => $style,
			);
		}

		$ranges = array();
		foreach ( $entity_ranges as $range ) {
			$ranges[] = array(
				'key'    => (int) ( $range['key'] ?? 0 ),
				'offset' => (int) ( $range['offset'] ?? 0 ),
				'length' => (int) ( $range['length'] ?? 0 ),
			);
		}

		$block = array(
			'text'                => $text,
			'type'                => $type,
			'inline_style_ranges' => $styles,
			'entity_ranges'       => $ranges,
		);

		if ( ! empty( $data ) ) {
			$block['data'] = $data;
		}

		$this->blocks[] = $block;
	}

	/**
	 * Register an entity and return its integer key.
	 *
	 * @param string               $type       Entity type.
	 * @param string               $mutability immutable|mutable|segmented.
	 * @param array<string,mixed>  $data       Entity data.
	 * @return int Entity key.
	 */
	public function add_entity( string $type, string $mutability, array $data ): int {
		if ( ! in_array( $type, self::ENTITY_TYPES, true ) ) {
			$type = 'link';
		}

		if ( ! in_array( $mutability, array( 'immutable', 'mutable', 'segmented' ), true ) ) {
			$mutability = 'mutable';
		}

		if ( 'markdown' === $type ) {
			$md     = isset( $data['markdown'] ) ? (string) $data['markdown'] : '';
			$weight = Utf16::length( $md );
			if ( $this->markdown_weight + $weight > self::MARKDOWN_BUDGET ) {
				$remaining = self::MARKDOWN_BUDGET - $this->markdown_weight;
				if ( $remaining <= 0 ) {
					$this->notices[] = __( 'Markdown content exceeded the 10,000 weighted limit and was truncated.', 'radiancelux-article-publisher-for-x' );
					return -1;
				}
				$data['markdown'] = Utf16::substr( $md, 0, $remaining );
				$weight           = $remaining;
				$this->notices[]  = __( 'Markdown content exceeded the 10,000 weighted limit and was truncated.', 'radiancelux-article-publisher-for-x' );
			}
			$this->markdown_weight += $weight;
		}

		$key = $this->next_key;
		++$this->next_key;

		$this->entities[] = array(
			'key'   => (string) $key,
			'value' => array(
				'type'       => $type,
				'mutability' => $mutability,
				'data'       => $data,
			),
		);

		return $key;
	}

	/**
	 * Add an atomic block referencing a newly created entity.
	 *
	 * @param string               $type       Entity type.
	 * @param string               $mutability Mutability.
	 * @param array<string,mixed>  $data       Entity data.
	 * @param string               $text       Atomic placeholder text (default single space).
	 * @return int Entity key, or -1 if skipped (e.g. markdown budget exhausted).
	 */
	public function add_atomic( string $type, string $mutability, array $data, string $text = ' ' ): int {
		$key = $this->add_entity( $type, $mutability, $data );
		if ( $key < 0 ) {
			return -1;
		}

		$this->add_block(
			'atomic',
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

		return $key;
	}

	/**
	 * Drop empty text blocks (keep atomic).
	 */
	public function drop_empty_blocks(): void {
		$this->blocks = array_values(
			array_filter(
				$this->blocks,
				static function ( array $block ): bool {
					if ( 'atomic' === ( $block['type'] ?? '' ) ) {
						return true;
					}
					return '' !== trim( (string) ( $block['text'] ?? '' ) );
				}
			)
		);
	}

	/**
	 * Ensure at least one block exists.
	 *
	 * @param string $fallback Fallback unstyled text.
	 */
	public function ensure_non_empty( string $fallback = '' ): void {
		if ( ! empty( $this->blocks ) ) {
			return;
		}

		$text = '' !== trim( $fallback ) ? $fallback : ' ';
		$this->add_block( 'unstyled', $text );
	}

	/**
	 * Current markdown weight used.
	 */
	public function markdown_weight(): int {
		return $this->markdown_weight;
	}

	/**
	 * Collected notices.
	 *
	 * @return array<int,string>
	 */
	public function notices(): array {
		return $this->notices;
	}

	/**
	 * Append an external notice.
	 *
	 * @param string $notice Notice text.
	 */
	public function add_notice( string $notice ): void {
		if ( '' !== $notice ) {
			$this->notices[] = $notice;
		}
	}

	/**
	 * Final content_state array.
	 *
	 * @return array{blocks: array<int,array<string,mixed>>, entities: array<int,array<string,mixed>>}
	 */
	public function to_array(): array {
		return array(
			'blocks'   => $this->blocks,
			'entities' => $this->entities,
		);
	}

	/**
	 * Number of blocks.
	 */
	public function block_count(): int {
		return count( $this->blocks );
	}
}
