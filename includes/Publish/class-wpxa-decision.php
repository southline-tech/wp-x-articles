<?php
/**
 * Publishing decision logic (mode resolution + eligibility).
 *
 * @package WPXA
 */

namespace WPXA\Publish;

use WPXA\Admin\Settings;
use WPXA\Compat\Kh_Author_Suite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether and how a post should be sent to X.
 */
final class Decision {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * KH compat.
	 *
	 * @var Kh_Author_Suite
	 */
	private Kh_Author_Suite $kh;

	/**
	 * @param Settings|null        $settings Settings.
	 * @param Kh_Author_Suite|null $kh       KH compat.
	 */
	public function __construct( ?Settings $settings = null, ?Kh_Author_Suite $kh = null ) {
		$this->settings = $settings ?? new Settings();
		$this->kh       = $kh ?? new Kh_Author_Suite( $this->settings );
	}

	/**
	 * Whether the post type is enabled in settings.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function is_post_type_enabled( \WP_Post $post ): bool {
		$settings = $this->settings->get();
		$types    = isset( $settings['post_types'] ) && is_array( $settings['post_types'] )
			? $settings['post_types']
			: array( 'post' );
		return in_array( $post->post_type, $types, true );
	}

	/**
	 * Per-post mode meta (empty string = inherit).
	 *
	 * @param \WP_Post $post Post.
	 */
	public function per_post_mode( \WP_Post $post ): string {
		$mode = Meta::sanitize_mode( Meta::get( (int) $post->ID, Meta::MODE ) );
		return $mode;
	}

	/**
	 * Effective mode after inherit: publish|draft|manual|skip.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function effective_mode( \WP_Post $post ): string {
		$per = $this->per_post_mode( $post );
		if ( '' !== $per ) {
			return $per;
		}

		$settings = $this->settings->get();
		$default  = isset( $settings['default_mode'] ) ? (string) $settings['default_mode'] : 'manual';
		if ( ! in_array( $default, Settings::MODES, true ) ) {
			$default = 'manual';
		}
		return $default;
	}

	/**
	 * Full decision for automatic transition_post_status handling.
	 *
	 * Decision order (SPEC §5): post type → mode → KH TOC → wpxa_should_publish_post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{should:bool,mode:string,reason:string}
	 */
	public function for_transition( \WP_Post $post ): array {
		if ( ! $this->is_post_type_enabled( $post ) ) {
			return array(
				'should' => false,
				'mode'   => '',
				'reason' => 'post_type_disabled',
			);
		}

		$mode = $this->effective_mode( $post );
		if ( 'skip' === $mode || 'manual' === $mode ) {
			return array(
				'should' => false,
				'mode'   => $mode,
				'reason' => 'mode_' . $mode,
			);
		}

		if ( $this->kh->should_skip_toc_parent( $post, $this->per_post_mode( $post ) ) ) {
			return array(
				'should' => false,
				'mode'   => $mode,
				'reason' => 'kh_toc_parent',
			);
		}

		$should = true;

		/**
		 * Filter whether a post should be published/drafted to X.
		 *
		 * @param bool     $should Whether to proceed.
		 * @param \WP_Post $post   Post.
		 * @param string   $mode   Effective mode (publish|draft).
		 */
		$should = (bool) apply_filters( 'wpxa_should_publish_post', $should, $post, $mode );

		if ( ! $should ) {
			return array(
				'should' => false,
				'mode'   => $mode,
				'reason' => 'filtered_out',
			);
		}

		return array(
			'should' => true,
			'mode'   => $mode,
			'reason' => 'ok',
		);
	}

	/**
	 * Decision for a forced manual action (publish|draft|publish_existing).
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $forced_mode Forced mode.
	 * @return array{should:bool,mode:string,reason:string}
	 */
	public function for_manual( \WP_Post $post, string $forced_mode ): array {
		if ( ! $this->is_post_type_enabled( $post ) ) {
			return array(
				'should' => false,
				'mode'   => $forced_mode,
				'reason' => 'post_type_disabled',
			);
		}

		if ( ! in_array( $forced_mode, array( 'publish', 'draft' ), true ) ) {
			return array(
				'should' => false,
				'mode'   => $forced_mode,
				'reason' => 'invalid_mode',
			);
		}

		if ( ! $this->user_can_manual( $post, $forced_mode ) ) {
			return array(
				'should' => false,
				'mode'   => $forced_mode,
				'reason' => 'cannot_publish',
			);
		}

		// Manual opt-in always bypasses TOC default-skip (per-post style opt-in).
		$should = true;

		/**
		 * Filter whether a post should be published/drafted to X.
		 *
		 * @param bool     $should Whether to proceed.
		 * @param \WP_Post $post   Post.
		 * @param string   $mode   Effective mode.
		 */
		$should = (bool) apply_filters( 'wpxa_should_publish_post', $should, $post, $forced_mode );

		if ( ! $should ) {
			return array(
				'should' => false,
				'mode'   => $forced_mode,
				'reason' => 'filtered_out',
			);
		}

		return array(
			'should' => true,
			'mode'   => $forced_mode,
			'reason' => 'ok',
		);
	}

	/**
	 * Post type publish capability for a post ID (e.g. publish_posts).
	 *
	 * Returns an empty string when the post or post type is missing so callers
	 * can fail closed without relying on the publish_post meta capability alone
	 * (which maps only to the type's publish_posts and does not check edit access).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function publish_capability_for_post( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		return self::publish_capability_for_post_type( (string) $post->post_type );
	}

	/**
	 * Post type publish capability for a post type slug.
	 *
	 * @param string $post_type Post type.
	 */
	public static function publish_capability_for_post_type( string $post_type ): string {
		if ( '' === $post_type ) {
			return '';
		}

		$post_type_object = get_post_type_object( $post_type );
		if ( ! $post_type_object || empty( $post_type_object->cap->publish_posts ) ) {
			return '';
		}

		return (string) $post_type_object->cap->publish_posts;
	}

	/**
	 * Whether the current user may send content to X for a post (publish / teaser / publish-draft).
	 *
	 * Requires edit_post on the specific post plus the post type's publish capability.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function user_can_publish_action( int $post_id ): bool {
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$cap = self::publish_capability_for_post( $post_id );
		return '' !== $cap && current_user_can( $cap );
	}

	/**
	 * Whether the current user may create an X draft for a post.
	 *
	 * Publishers (edit_post + type publish cap) may draft unpublished posts they can edit.
	 * Users without publish may draft only when they can edit_post and the WP post is already published.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function user_can_draft_action( int $post_id ): bool {
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$cap = self::publish_capability_for_post( $post_id );
		if ( '' !== $cap && current_user_can( $cap ) ) {
			return true;
		}

		return 'publish' === get_post_status( $post_id );
	}

	/**
	 * Whether the current user may perform a manual publish/draft action.
	 *
	 * Requires the post type's publish capability plus edit_post, except drafting
	 * an already-published WP post when the user can still edit_post.
	 *
	 * @param \WP_Post $post         Post.
	 * @param string   $forced_mode  publish|draft.
	 */
	private function user_can_manual( \WP_Post $post, string $forced_mode ): bool {
		$post_id = (int) $post->ID;
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$cap = self::publish_capability_for_post_type( (string) $post->post_type );
		if ( '' !== $cap && current_user_can( $cap ) ) {
			return true;
		}

		if ( 'draft' === $forced_mode ) {
			$status = get_post_status( $post );
			if ( false === $status ) {
				$status = (string) $post->post_status;
			}
			return 'publish' === $status;
		}

		return false;
	}
}
