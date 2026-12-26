<?php
/**
 * First-class compatibility with KH Author Suite short stories.
 *
 * Soft dependency: works with or without kh-author-suite installed.
 *
 * @package WPXA
 */

namespace WPXA\Compat;

use WPXA\Admin\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects hierarchical short-story view modes and TOC-parent skip rules.
 */
final class Kh_Author_Suite {

	public const POST_TYPE = 'kh_short_story';

	public const VIEW_TOC        = 'toc';
	public const VIEW_CHAPTER    = 'chapter';
	public const VIEW_STANDALONE = 'standalone';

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
	 * Whether KH Author Suite appears to be installed/active.
	 */
	public static function is_active(): bool {
		return defined( 'KH_AUTHOR_SUITE_VERSION' )
			|| class_exists( 'KH_Author_Suite' )
			|| class_exists( 'KH_Author_Suite_Short_Stories' );
	}

	/**
	 * Whether the post is a KH short story.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function is_short_story( \WP_Post $post ): bool {
		return self::POST_TYPE === $post->post_type;
	}

	/**
	 * Resolve single view mode: toc | chapter | standalone.
	 *
	 * Prefers KH_Author_Suite_Short_Stories::single_view_mode() when available (v1.1.0+),
	 * otherwise falls back to post_parent / children heuristics.
	 *
	 * @param \WP_Post $post Post.
	 * @return string One of VIEW_* constants, or empty when not a short story.
	 */
	public function single_view_mode( \WP_Post $post ): string {
		if ( ! $this->is_short_story( $post ) ) {
			return '';
		}

		if (
			class_exists( '\\KH_Author_Suite_Short_Stories' )
			&& method_exists( '\\KH_Author_Suite_Short_Stories', 'single_view_mode' )
		) {
			$mode = \KH_Author_Suite_Short_Stories::single_view_mode( $post );
			if ( is_string( $mode ) && in_array( $mode, array( self::VIEW_TOC, self::VIEW_CHAPTER, self::VIEW_STANDALONE ), true ) ) {
				return $mode;
			}
		}

		return $this->fallback_view_mode( $post );
	}

	/**
	 * Fallback detection without KH suite helpers.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function fallback_view_mode( \WP_Post $post ): string {
		$parent = (int) $post->post_parent;
		if ( $parent > 0 ) {
			return self::VIEW_CHAPTER;
		}

		if ( $this->has_child_chapters( $post ) ) {
			return self::VIEW_TOC;
		}

		return self::VIEW_STANDALONE;
	}

	/**
	 * Whether a top-level story has child chapters.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function has_child_chapters( \WP_Post $post ): bool {
		if (
			class_exists( '\\KH_Author_Suite_Short_Stories' )
			&& method_exists( '\\KH_Author_Suite_Short_Stories', 'has_child_chapters' )
		) {
			return (bool) \KH_Author_Suite_Short_Stories::has_child_chapters( $post );
		}

		if ( ! function_exists( 'get_posts' ) ) {
			return false;
		}

		$children = get_posts(
			array(
				'post_parent'            => (int) $post->ID,
				'post_type'              => self::POST_TYPE,
				'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'numberposts'            => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return ! empty( $children );
	}

	/**
	 * Whether publishing should be skipped because this is a TOC parent wrapper.
	 *
	 * TOC parents are skipped by default unless settings.kh_publish_toc_parents is on
	 * or the per-post mode explicitly opts in (publish|draft).
	 *
	 * @param \WP_Post $post         Post.
	 * @param string   $per_post_mode Per-post mode (empty = inherit).
	 */
	public function should_skip_toc_parent( \WP_Post $post, string $per_post_mode = '' ): bool {
		if ( ! $this->is_short_story( $post ) ) {
			return false;
		}

		if ( self::VIEW_TOC !== $this->single_view_mode( $post ) ) {
			return false;
		}

		if ( in_array( $per_post_mode, array( 'publish', 'draft' ), true ) ) {
			return false;
		}

		$settings = $this->settings->get();
		if ( ! empty( $settings['kh_publish_toc_parents'] ) ) {
			return false;
		}

		return true;
	}
}
