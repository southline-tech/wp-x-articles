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
	 * Whether the current user may perform a manual publish/draft action.
	 *
	 * Requires publish_post, except drafting an already-published WP post
	 * when the user can still edit_post.
	 *
	 * @param \WP_Post $post         Post.
	 * @param string   $forced_mode  publish|draft.
	 */
	private function user_can_manual( \WP_Post $post, string $forced_mode ): bool {
		$post_id = (int) $post->ID;
		if ( current_user_can( 'publish_post', $post_id ) ) {
			return true;
		}

		if ( 'draft' === $forced_mode && current_user_can( 'edit_post', $post_id ) ) {
			$status = get_post_status( $post );
			if ( false === $status ) {
				$status = (string) $post->post_status;
			}
			return 'publish' === $status;
		}

		return false;
	}
}
