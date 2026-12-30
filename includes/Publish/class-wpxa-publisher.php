<?php
/**
 * Orchestrates draft creation and publishing to X Articles.
 *
 * @package WPXA
 */

namespace WPXA\Publish;

use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Api\Wp_Http_Transport;
use WPXA\Auth\OAuth;
use WPXA\Auth\Token_Store;
use WPXA\Converter\Content_Converter;
use WPXA\Converter\Converter_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publishing workflow with idempotency and safe failure handling.
 */
final class Publisher {

	/**
	 * API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Decision helper.
	 *
	 * @var Decision
	 */
	private Decision $decision;

	/**
	 * Idempotency helper.
	 *
	 * @var Idempotency
	 */
	private Idempotency $idempotency;

	/**
	 * Content converter.
	 *
	 * @var Content_Converter
	 */
	private Content_Converter $converter;

	/**
	 * Token store (for username URL fallback).
	 *
	 * @var Token_Store
	 */
	private Token_Store $tokens;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Post IDs waiting for meta to settle before auto-publish.
	 *
	 * @var array<int,true>
	 */
	private array $pending_publish = array();

	/**
	 * @param Client|null             $client      API client.
	 * @param Decision|null           $decision    Decision.
	 * @param Idempotency|null        $idempotency Idempotency.
	 * @param Content_Converter|null  $converter   Converter.
	 * @param Token_Store|null        $tokens      Tokens.
	 * @param Settings|null           $settings    Settings.
	 */
	public function __construct(
		?Client $client = null,
		?Decision $decision = null,
		?Idempotency $idempotency = null,
		?Content_Converter $converter = null,
		?Token_Store $tokens = null,
		?Settings $settings = null
	) {
		$this->tokens      = $tokens ?? new Token_Store();
		$this->settings    = $settings ?? new Settings();
		$this->client      = $client ?? new Client( new Wp_Http_Transport(), $this->tokens, new OAuth(), $this->settings );
		$this->decision    = $decision ?? new Decision( $this->settings );
		$this->idempotency = $idempotency ?? new Idempotency();
		$this->converter   = $converter ?? Converter_Resolver::resolve( $this->client->media_uploader(), $this->settings );
	}

	/**
	 * Register lifecycle hooks (deferred so Classic/REST meta is persisted first).
	 */
	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 10, 3 );
		// After Editor::save_meta_box (priority 5) so Classic `_wpxa_mode` is available.
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'wp_after_insert_post', array( $this, 'on_wp_after_insert_post' ), 20, 3 );
		add_action( 'init', array( $this, 'register_rest_after_insert_hooks' ), 20 );
	}

	/**
	 * Hook rest_after_insert_{type} so Gutenberg REST meta is written before publish.
	 */
	public function register_rest_after_insert_hooks(): void {
		$types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( (array) $types as $type ) {
			add_action( 'rest_after_insert_' . $type, array( $this, 'on_rest_after_insert' ), 10, 3 );
		}
	}

	/**
	 * Mark a post for deferred publish when it first becomes published.
	 *
	 * Covers draft/pending/future/auto-draft → publish. Actual X API work runs
	 * after Classic metabox / REST meta persistence (see on_save_post /
	 * on_rest_after_insert), so the first Classic publish sees `_wpxa_mode`.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function on_transition_post_status( string $new_status, string $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		// Classic: $_POST meta is not in postmeta yet during transition — hydrate now.
		$this->hydrate_classic_meta_from_request( (int) $post->ID );

		$this->pending_publish[ (int) $post->ID ] = true;

		// Cron / programmatic publishes have no later metabox/REST meta write.
		if ( $this->should_publish_immediately() ) {
			$this->finish_pending_publish( (int) $post->ID, $post );
		}
	}

	/**
	 * Classic / admin save path: meta box has already run (priority 5).
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function on_save_post( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! isset( $this->pending_publish[ $post_id ] ) ) {
			return;
		}
		// REST still writes show_in_rest meta after wp_insert_post; wait for rest_after_insert_*.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		$this->finish_pending_publish( $post_id, $post );
	}

	/**
	 * Safety net after insert (non-REST) if save_post did not clear the pending flag.
	 *
	 * @param int          $post_id Post ID.
	 * @param \WP_Post     $post    Post.
	 * @param bool         $update  Whether this is an update.
	 */
	public function on_wp_after_insert_post( int $post_id, $post, bool $update ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! isset( $this->pending_publish[ $post_id ] ) ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		$this->finish_pending_publish( $post_id, $post );
	}

	/**
	 * Gutenberg REST path: runs after registered post meta is updated.
	 *
	 * @param \WP_Post         $post     Post.
	 * @param \WP_REST_Request $request  Request.
	 * @param bool             $creating Whether creating.
	 */
	public function on_rest_after_insert( $post, $request = null, bool $creating = false ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! isset( $this->pending_publish[ (int) $post->ID ] ) ) {
			return;
		}

		$this->finish_pending_publish( (int) $post->ID, $post );
	}

	/**
	 * Whether to run publish immediately from transition (cron / CLI / no form POST).
	 */
	private function should_publish_immediately(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		// Classic editor submit includes the metabox nonce; defer until save_post.
		if ( isset( $_POST['wpxa_meta_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return false;
		}
		return true;
	}

	/**
	 * Persist Classic metabox fields from the current request before decisioning.
	 *
	 * @param int $post_id Post ID.
	 */
	private function hydrate_classic_meta_from_request( int $post_id ): void {
		if ( ! isset( $_POST['wpxa_meta_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( (string) $_POST['wpxa_meta_nonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! wp_verify_nonce( $nonce, 'wpxa_save_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['wpxa_mode'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			Meta::set( $post_id, Meta::MODE, Meta::sanitize_mode( sanitize_text_field( wp_unslash( (string) $_POST['wpxa_mode'] ) ) ) );
		}
		if ( isset( $_POST['wpxa_title'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			Meta::set( $post_id, Meta::TITLE, sanitize_text_field( wp_unslash( (string) $_POST['wpxa_title'] ) ) );
		}
	}

	/**
	 * Run the deferred publish decision once meta is settled.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	private function finish_pending_publish( int $post_id, \WP_Post $post ): void {
		unset( $this->pending_publish[ $post_id ] );

		// Re-load so Decision sees hydrated / REST-written meta.
		$fresh = get_post( $post_id );
		if ( $fresh instanceof \WP_Post ) {
			$post = $fresh;
		}
		if ( 'publish' !== $post->post_status ) {
			return;
		}

		$decision = $this->decision->for_transition( $post );
		if ( ! $decision['should'] ) {
			if ( 'kh_toc_parent' === $decision['reason'] ) {
				Meta::set( $post_id, Meta::STATUS, Meta::STATUS_SKIPPED );
			}
			return;
		}

		$this->run( $post_id, (string) $decision['mode'], false );
	}

	/**
	 * Manually publish to X (create draft + publish), respecting idempotency.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function manual_publish( int $post_id ) {
		return $this->run_manual( $post_id, 'publish' );
	}

	/**
	 * Manually create an X draft only.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $force   When true and status is draft_created, create a fresh draft (overwrite link only on success).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function manual_draft( int $post_id, bool $force = false ) {
		return $this->run_manual( $post_id, 'draft', $force );
	}

	/**
	 * Publish an existing X draft for the post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function manual_publish_existing_draft( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wpxa_missing_post', __( 'Post not found.', 'radiancelux-article-publisher-for-x' ) );
		}

		$decision = $this->decision->for_manual( $post, 'publish' );
		if ( ! $decision['should'] ) {
			return new \WP_Error( 'wpxa_skipped', __( 'Publishing skipped for this post.', 'radiancelux-article-publisher-for-x' ), $decision );
		}

		$article_id = Meta::get( $post_id, Meta::ARTICLE_ID );
		$status     = Meta::get( $post_id, Meta::STATUS );
		if ( '' === $article_id || Meta::STATUS_DRAFT_CREATED !== $status ) {
			return new \WP_Error( 'wpxa_no_draft', __( 'No X draft exists for this post.', 'radiancelux-article-publisher-for-x' ) );
		}

		if ( $this->idempotency->is_published( $post_id ) ) {
			return $this->already_published_result( $post_id );
		}

		if ( ! $this->idempotency->acquire_lock( $post_id ) ) {
			return new \WP_Error( 'wpxa_locked', __( 'Another publish is already in progress.', 'radiancelux-article-publisher-for-x' ) );
		}

		try {
			return $this->publish_existing( $post_id, $article_id, 'publish' );
		} finally {
			$this->idempotency->release_lock( $post_id );
		}
	}

	/**
	 * Run a manual action after decision checks.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $mode    publish|draft.
	 * @param bool   $force   Force a fresh draft when status is draft_created (draft mode only).
	 * @return array<string,mixed>|\WP_Error
	 */
	private function run_manual( int $post_id, string $mode, bool $force = false ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wpxa_missing_post', __( 'Post not found.', 'radiancelux-article-publisher-for-x' ) );
		}

		$decision = $this->decision->for_manual( $post, $mode );
		if ( ! $decision['should'] ) {
			return new \WP_Error( 'wpxa_skipped', __( 'Publishing skipped for this post.', 'radiancelux-article-publisher-for-x' ), $decision );
		}

		return $this->run( $post_id, $mode, true, $force );
	}

	/**
	 * Core run: lock → convert → draft → optional publish.
	 *
	 * Failures never throw; meta stores a safe error and WordPress publish continues.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $mode          publish|draft.
	 * @param bool   $return_result Whether to return a result array/error.
	 * @param bool   $force         When true in draft mode with status draft_created, create a fresh draft
	 *                              (overwrite stored draft meta only after the new draft succeeds).
	 * @return array<string,mixed>|\WP_Error|null
	 */
	public function run( int $post_id, string $mode, bool $return_result = true, bool $force = false ) {
		$force_retry = false;
		if ( $force && 'draft' === $mode ) {
			$status = Meta::get( $post_id, Meta::STATUS );
			if ( Meta::STATUS_PUBLISHED === $status ) {
				$error = new \WP_Error(
					'wpxa_already_published',
					__( 'This post is already published to X. The draft link cannot be reset.', 'radiancelux-article-publisher-for-x' )
				);
				return $return_result ? $error : null;
			}
			if ( Meta::STATUS_DRAFT_CREATED === $status ) {
				// Bypass draft_exists guard; keep prior article_id/url until the new draft succeeds.
				$force_retry = true;
			}
		}

		$guard = $this->idempotency->guard( $post_id, $mode );
		if ( $guard['skip'] ) {
			// Force-retry of draft_created: do not skip — proceed to create a new draft.
			if ( ! ( $force_retry && 'draft_exists' === $guard['reason'] ) ) {
				$result = $this->already_published_result( $post_id );
				if ( 'draft_exists' === $guard['reason'] ) {
					$result = $this->enrich_result(
						array(
							'ok'         => true,
							'skipped'    => true,
							'reason'     => 'draft_exists',
							'article_id' => Meta::get( $post_id, Meta::ARTICLE_ID ),
							'status'     => Meta::STATUS_DRAFT_CREATED,
							'message'    => __( 'X draft already exists for this post.', 'radiancelux-article-publisher-for-x' ),
						),
						$post_id,
						Meta::get_notices( $post_id ),
						$this->cover_expected_for_post( $post_id ),
						'' !== Meta::get( $post_id, Meta::COVER_MEDIA_ID )
					);
				}
				return $return_result ? $result : null;
			}
		}

		if ( ! $this->idempotency->acquire_lock( $post_id ) ) {
			// Prior draft link is untouched (force never cleared it before the lock).
			$error = new \WP_Error( 'wpxa_locked', __( 'Another publish is already in progress.', 'radiancelux-article-publisher-for-x' ) );
			return $return_result ? $error : null;
		}

		try {
			if ( ! empty( $guard['can_publish_existing'] ) && ! $force_retry ) {
				$article_id = Meta::get( $post_id, Meta::ARTICLE_ID );
				$published  = $this->publish_existing( $post_id, $article_id, $mode );
				if ( is_array( $published ) ) {
					$published = $this->enrich_result(
						$published,
						$post_id,
						Meta::get_notices( $post_id ),
						$this->cover_expected_for_post( $post_id ),
						'' !== Meta::get( $post_id, Meta::COVER_MEDIA_ID )
					);
				}
				return $published;
			}

			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				$error = new \WP_Error( 'wpxa_missing_post', __( 'Post not found.', 'radiancelux-article-publisher-for-x' ) );
				$this->store_failure( $post_id, $error, $force_retry );
				return $return_result ? $error : null;
			}

			$cover_expected = $this->cover_expected_for_post( $post_id );

			$payload = $this->converter->to_draft_payload( $post );
			if ( is_wp_error( $payload ) ) {
				$this->store_failure( $post_id, $payload, $force_retry );
				return $return_result ? $payload : null;
			}

			$notices = $this->collect_conversion_notices();
			$this->log_media_notices( $post_id, $notices );

			/**
			 * Filter the draft payload before sending to X.
			 *
			 * @param array    $payload Draft request body.
			 * @param \WP_Post $post    Post.
			 */
			$payload = apply_filters( 'wpxa_before_draft_payload', $payload, $post );
			if ( is_wp_error( $payload ) ) {
				$this->store_failure( $post_id, $payload, $force_retry );
				return $return_result ? $payload : null;
			}
			if ( ! is_array( $payload ) ) {
				$error = new \WP_Error( 'wpxa_invalid_payload', __( 'Invalid draft payload.', 'radiancelux-article-publisher-for-x' ) );
				$this->store_failure( $post_id, $error, $force_retry );
				return $return_result ? $error : null;
			}

			$cover_attached = $this->payload_has_cover( $payload );
			if ( $cover_expected && ! $cover_attached ) {
				$notices = $this->ensure_cover_notice( $notices );
			}

			$draft = $this->client->create_draft( $payload );
			if ( is_wp_error( $draft ) ) {
				$this->store_failure( $post_id, $draft, $force_retry );
				return $return_result ? $draft : null;
			}

			$article_id = isset( $draft['data']['id'] ) ? (string) $draft['data']['id'] : '';
			if ( '' === $article_id || ! preg_match( '/^[0-9]{1,19}$/', $article_id ) ) {
				$error = new \WP_Error( 'wpxa_invalid_article_id', __( 'X API returned an invalid article id.', 'radiancelux-article-publisher-for-x' ) );
				$this->store_failure( $post_id, $error, $force_retry );
				return $return_result ? $error : null;
			}

			// Persist only after a successful draft so a failed force-retry keeps the prior link.
			Meta::set( $post_id, Meta::ARTICLE_ID, $article_id );
			Meta::set( $post_id, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );
			Meta::set( $post_id, Meta::LAST_ERROR, '' );
			// Drafts must use compose/edit; /i/article/{id} only resolves once published.
			Meta::set( $post_id, Meta::ARTICLE_URL, Meta::draft_url( $article_id ) );
			if ( $cover_attached && isset( $payload['cover_media']['media_id'] ) ) {
				Meta::set( $post_id, Meta::COVER_MEDIA_ID, (string) $payload['cover_media']['media_id'] );
			} elseif ( $cover_expected && ! $cover_attached ) {
				Meta::set( $post_id, Meta::COVER_MEDIA_ID, '' );
			}
			Meta::set_notices( $post_id, $notices );

			if ( 'draft' === $mode ) {
				$message = __( 'X draft created.', 'radiancelux-article-publisher-for-x' );
				if ( $cover_expected && ! $cover_attached ) {
					$message = __( 'X draft created (without cover image).', 'radiancelux-article-publisher-for-x' );
				} elseif ( ! empty( $notices ) ) {
					$message = __( 'X draft created (with notices).', 'radiancelux-article-publisher-for-x' );
				}
				$result = $this->enrich_result(
					array(
						'ok'          => true,
						'mode'        => 'draft',
						'article_id'  => $article_id,
						'post_id'     => '',
						'article_url' => Meta::get( $post_id, Meta::ARTICLE_URL ),
						'status'      => Meta::STATUS_DRAFT_CREATED,
						'message'     => $message,
					),
					$post_id,
					$notices,
					$cover_expected,
					$cover_attached
				);
				return $return_result ? $result : null;
			}

			$published = $this->publish_existing( $post_id, $article_id, $mode );
			if ( is_array( $published ) ) {
				$published = $this->enrich_result( $published, $post_id, $notices, $cover_expected, $cover_attached );
			}
			return $published;
		} finally {
			$this->idempotency->release_lock( $post_id );
		}
	}

	/**
	 * Publish an existing draft article id and store result meta.
	 *
	 * @param int    $post_id    WP post ID.
	 * @param string $article_id X article id.
	 * @param string $mode       Mode label for hooks.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function publish_existing( int $post_id, string $article_id, string $mode ) {
		$published = $this->client->publish( $article_id );
		if ( is_wp_error( $published ) ) {
			$this->store_failure( $post_id, $published );
			return $published;
		}

		$seed_post = isset( $published['data']['post_id'] ) ? (string) $published['data']['post_id'] : '';
		$tokens    = $this->tokens->get();
		$username  = isset( $tokens['username'] ) ? (string) $tokens['username'] : '';
		$url       = Meta::article_url( $article_id, $seed_post, $username );

		Meta::set( $post_id, Meta::POST_ID, $seed_post );
		Meta::set( $post_id, Meta::ARTICLE_URL, $url );
		Meta::set( $post_id, Meta::PUBLISHED_AT, gmdate( 'Y-m-d H:i:s' ) );
		Meta::set( $post_id, Meta::STATUS, Meta::STATUS_PUBLISHED );
		Meta::set( $post_id, Meta::LAST_ERROR, '' );

		$result = array(
			'ok'          => true,
			'mode'        => $mode,
			'article_id'  => $article_id,
			'post_id'     => $seed_post,
			'article_url' => $url,
			'status'      => Meta::STATUS_PUBLISHED,
			'message'     => __( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'radiancelux-article-publisher-for-x' ),
		);

		/**
		 * Fires after a successful publish (or draft+publish) to X.
		 *
		 * @param int               $post_id WP post ID.
		 * @param array{article_id:string,post_id:string,article_url:string,mode:string} $result Result.
		 */
		do_action(
			'wpxa_after_publish',
			$post_id,
			array(
				'article_id'  => $article_id,
				'post_id'     => $seed_post,
				'article_url' => $url,
				'mode'        => $mode,
			)
		);

		return $result;
	}

	/**
	 * Result payload when already published.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>
	 */
	private function already_published_result( int $post_id ): array {
		return $this->enrich_result(
			array(
				'ok'          => true,
				'skipped'     => true,
				'reason'      => 'already_published',
				'article_id'  => Meta::get( $post_id, Meta::ARTICLE_ID ),
				'post_id'     => Meta::get( $post_id, Meta::POST_ID ),
				'article_url' => Meta::get( $post_id, Meta::ARTICLE_URL ),
				'status'      => Meta::STATUS_PUBLISHED,
				'message'     => __( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'radiancelux-article-publisher-for-x' ),
			),
			$post_id,
			Meta::get_notices( $post_id ),
			$this->cover_expected_for_post( $post_id ),
			'' !== Meta::get( $post_id, Meta::COVER_MEDIA_ID )
		);
	}

	/**
	 * Attach notices / cover flags to a result payload.
	 *
	 * @param array<string,mixed> $result         Result.
	 * @param int                 $post_id        Post ID.
	 * @param string[]            $notices        Notices.
	 * @param bool                $cover_expected Whether a cover was expected.
	 * @param bool                $cover_attached Whether a cover media id is present.
	 * @return array<string,mixed>
	 */
	private function enrich_result( array $result, int $post_id, array $notices, bool $cover_expected, bool $cover_attached ): array {
		$result['notices']        = array_values( $notices );
		$result['cover_expected'] = $cover_expected;
		$result['cover_attached'] = $cover_attached;
		$result['cover_media_id'] = Meta::get( $post_id, Meta::COVER_MEDIA_ID );
		return $result;
	}

	/**
	 * Whether the post has a featured image (cover upload will be attempted).
	 *
	 * @param int $post_id Post ID.
	 */
	private function cover_expected_for_post( int $post_id ): bool {
		if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
			return false;
		}
		return (int) get_post_thumbnail_id( $post_id ) > 0;
	}

	/**
	 * Whether the draft payload includes a cover media id.
	 *
	 * @param array<string,mixed> $payload Payload.
	 */
	private function payload_has_cover( array $payload ): bool {
		if ( empty( $payload['cover_media'] ) || ! is_array( $payload['cover_media'] ) ) {
			return false;
		}
		$id = isset( $payload['cover_media']['media_id'] ) ? (string) $payload['cover_media']['media_id'] : '';
		return '' !== $id;
	}

	/**
	 * Collect notices from the last converter run.
	 *
	 * @return string[]
	 */
	private function collect_conversion_notices(): array {
		$notices = array();
		if ( method_exists( $this->converter, 'last_notices' ) ) {
			$raw = $this->converter->last_notices();
			if ( is_array( $raw ) ) {
				foreach ( $raw as $notice ) {
					if ( is_string( $notice ) && '' !== $notice ) {
						$notices[] = Meta::redact_secrets( $notice );
					}
				}
			}
		}
		return $notices;
	}

	/**
	 * Ensure a clear cover-upload notice is present when cover was expected but missing.
	 *
	 * @param string[] $notices Notices.
	 * @return string[]
	 */
	private function ensure_cover_notice( array $notices ): array {
		$cover_hint = __( 'Cover image could not be uploaded to X.', 'radiancelux-article-publisher-for-x' );
		foreach ( $notices as $notice ) {
			if ( false !== stripos( $notice, 'cover' ) || false !== stripos( $notice, 'media' ) || false !== stripos( $notice, 'upload' ) ) {
				return $notices;
			}
		}
		$notices[] = $cover_hint;
		return $notices;
	}

	/**
	 * Log media/cover notices when WP_DEBUG is enabled (never log tokens/secrets).
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $notices Notices.
	 */
	private function log_media_notices( int $post_id, array $notices ): void {
		if ( empty( $notices ) ) {
			return;
		}
		$debug = ( defined( 'WP_DEBUG' ) && WP_DEBUG );
		if ( ! $debug ) {
			return;
		}
		foreach ( $notices as $notice ) {
			$safe = Meta::redact_secrets( (string) $notice );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'WPXA post %d media notice: %s', $post_id, $safe ) );
		}
	}

	/**
	 * Store a safe failure message (never tokens/secrets).
	 *
	 * @param int       $post_id        Post ID.
	 * @param \WP_Error $error          Error.
	 * @param bool      $preserve_draft When true (force-retry of an existing draft), keep
	 *                                  article_id / article_url / draft_created status intact.
	 */
	private function store_failure( int $post_id, \WP_Error $error, bool $preserve_draft = false ): void {
		$message = Meta::redact_secrets( (string) $error->get_error_message() );
		if ( ! $preserve_draft ) {
			Meta::set( $post_id, Meta::STATUS, Meta::STATUS_FAILED );
		}
		Meta::set( $post_id, Meta::LAST_ERROR, sanitize_text_field( $message ) );
	}
}
