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
	 * Hook callback for transition_post_status.
	 *
	 * Acts only when new status is publish and old is not publish
	 * (covers draft/pending/future/auto-draft → publish).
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

		$decision = $this->decision->for_transition( $post );
		if ( ! $decision['should'] ) {
			if ( 'kh_toc_parent' === $decision['reason'] ) {
				Meta::set( (int) $post->ID, Meta::STATUS, Meta::STATUS_SKIPPED );
			}
			return;
		}

		$this->run( (int) $post->ID, (string) $decision['mode'], false );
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
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function manual_draft( int $post_id ) {
		return $this->run_manual( $post_id, 'draft' );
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
			return new \WP_Error( 'wpxa_missing_post', __( 'Post not found.', 'wp-x-articles' ) );
		}

		$decision = $this->decision->for_manual( $post, 'publish' );
		if ( ! $decision['should'] ) {
			return new \WP_Error( 'wpxa_skipped', __( 'Publishing skipped for this post.', 'wp-x-articles' ), $decision );
		}

		$article_id = Meta::get( $post_id, Meta::ARTICLE_ID );
		$status     = Meta::get( $post_id, Meta::STATUS );
		if ( '' === $article_id || Meta::STATUS_DRAFT_CREATED !== $status ) {
			return new \WP_Error( 'wpxa_no_draft', __( 'No X draft exists for this post.', 'wp-x-articles' ) );
		}

		if ( $this->idempotency->is_published( $post_id ) ) {
			return $this->already_published_result( $post_id );
		}

		if ( ! $this->idempotency->acquire_lock( $post_id ) ) {
			return new \WP_Error( 'wpxa_locked', __( 'Another publish is already in progress.', 'wp-x-articles' ) );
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
	 * @return array<string,mixed>|\WP_Error
	 */
	private function run_manual( int $post_id, string $mode ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wpxa_missing_post', __( 'Post not found.', 'wp-x-articles' ) );
		}

		$decision = $this->decision->for_manual( $post, $mode );
		if ( ! $decision['should'] ) {
			return new \WP_Error( 'wpxa_skipped', __( 'Publishing skipped for this post.', 'wp-x-articles' ), $decision );
		}

		return $this->run( $post_id, $mode, true );
	}

	/**
	 * Core run: lock → convert → draft → optional publish.
	 *
	 * Failures never throw; meta stores a safe error and WordPress publish continues.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $mode          publish|draft.
	 * @param bool   $return_result Whether to return a result array/error.
	 * @return array<string,mixed>|\WP_Error|null
	 */
	public function run( int $post_id, string $mode, bool $return_result = true ) {
		$guard = $this->idempotency->guard( $post_id, $mode );
		if ( $guard['skip'] ) {
			$result = $this->already_published_result( $post_id );
			if ( 'draft_exists' === $guard['reason'] ) {
				$result = array(
					'ok'         => true,
					'skipped'    => true,
					'reason'     => 'draft_exists',
					'article_id' => Meta::get( $post_id, Meta::ARTICLE_ID ),
					'status'     => Meta::STATUS_DRAFT_CREATED,
					'message'    => __( 'X draft already exists for this post.', 'wp-x-articles' ),
				);
			}
			return $return_result ? $result : null;
		}

		if ( ! $this->idempotency->acquire_lock( $post_id ) ) {
			$error = new \WP_Error( 'wpxa_locked', __( 'Another publish is already in progress.', 'wp-x-articles' ) );
			return $return_result ? $error : null;
		}

		try {
			if ( ! empty( $guard['can_publish_existing'] ) ) {
				$article_id = Meta::get( $post_id, Meta::ARTICLE_ID );
				return $this->publish_existing( $post_id, $article_id, $mode );
			}

			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				$error = new \WP_Error( 'wpxa_missing_post', __( 'Post not found.', 'wp-x-articles' ) );
				$this->store_failure( $post_id, $error );
				return $return_result ? $error : null;
			}

			$payload = $this->converter->to_draft_payload( $post );
			if ( is_wp_error( $payload ) ) {
				$this->store_failure( $post_id, $payload );
				return $return_result ? $payload : null;
			}

			/**
			 * Filter the draft payload before sending to X.
			 *
			 * @param array    $payload Draft request body.
			 * @param \WP_Post $post    Post.
			 */
			$payload = apply_filters( 'wpxa_before_draft_payload', $payload, $post );
			if ( is_wp_error( $payload ) ) {
				$this->store_failure( $post_id, $payload );
				return $return_result ? $payload : null;
			}
			if ( ! is_array( $payload ) ) {
				$error = new \WP_Error( 'wpxa_invalid_payload', __( 'Invalid draft payload.', 'wp-x-articles' ) );
				$this->store_failure( $post_id, $error );
				return $return_result ? $error : null;
			}

			$draft = $this->client->create_draft( $payload );
			if ( is_wp_error( $draft ) ) {
				$this->store_failure( $post_id, $draft );
				return $return_result ? $draft : null;
			}

			$article_id = isset( $draft['data']['id'] ) ? (string) $draft['data']['id'] : '';
			if ( '' === $article_id || ! preg_match( '/^[0-9]{1,19}$/', $article_id ) ) {
				$error = new \WP_Error( 'wpxa_invalid_article_id', __( 'X API returned an invalid article id.', 'wp-x-articles' ) );
				$this->store_failure( $post_id, $error );
				return $return_result ? $error : null;
			}

			// Persist immediately so a later crash still leaves an idempotent marker.
			Meta::set( $post_id, Meta::ARTICLE_ID, $article_id );
			Meta::set( $post_id, Meta::STATUS, Meta::STATUS_DRAFT_CREATED );
			Meta::set( $post_id, Meta::LAST_ERROR, '' );
			Meta::set( $post_id, Meta::ARTICLE_URL, Meta::article_url( $article_id ) );

			if ( 'draft' === $mode ) {
				$result = array(
					'ok'          => true,
					'mode'        => 'draft',
					'article_id'  => $article_id,
					'post_id'     => '',
					'article_url' => Meta::get( $post_id, Meta::ARTICLE_URL ),
					'status'      => Meta::STATUS_DRAFT_CREATED,
					'message'     => __( 'X draft created.', 'wp-x-articles' ),
				);
				return $return_result ? $result : null;
			}

			return $this->publish_existing( $post_id, $article_id, $mode );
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
			'message'     => __( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'wp-x-articles' ),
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
		return array(
			'ok'          => true,
			'skipped'     => true,
			'reason'      => 'already_published',
			'article_id'  => Meta::get( $post_id, Meta::ARTICLE_ID ),
			'post_id'     => Meta::get( $post_id, Meta::POST_ID ),
			'article_url' => Meta::get( $post_id, Meta::ARTICLE_URL ),
			'status'      => Meta::STATUS_PUBLISHED,
			'message'     => __( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'wp-x-articles' ),
		);
	}

	/**
	 * Store a safe failure message (never tokens/secrets).
	 *
	 * @param int       $post_id Post ID.
	 * @param \WP_Error $error   Error.
	 */
	private function store_failure( int $post_id, \WP_Error $error ): void {
		$message = $error->get_error_message();
		$message = preg_replace( '/Bearer\s+\S+/i', 'Bearer [redacted]', (string) $message ) ?? '';
		$message = preg_replace( '/(access_token|refresh_token|client_secret)=([^&\s]+)/i', '$1=[redacted]', $message ) ?? $message;
		Meta::set( $post_id, Meta::STATUS, Meta::STATUS_FAILED );
		Meta::set( $post_id, Meta::LAST_ERROR, sanitize_text_field( $message ) );
	}
}
