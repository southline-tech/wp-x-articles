<?php
/**
 * REST API routes for manual X Articles actions.
 *
 * @package WPXA
 */

namespace WPXA\Publish;

use WPXA\Auth\Accounts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers wpxa/v1 routes.
 */
final class Rest_Controller {

	public const NAMESPACE = 'wpxa/v1';

	/**
	 * Publisher.
	 *
	 * @var Publisher
	 */
	private Publisher $publisher;

	/**
	 * Teaser helper.
	 *
	 * @var Teaser
	 */
	private Teaser $teaser;

	/**
	 * @param Publisher|null $publisher Publisher.
	 * @param Teaser|null    $teaser    Teaser.
	 */
	public function __construct( ?Publisher $publisher = null, ?Teaser $teaser = null ) {
		$this->publisher = $publisher ?? new Publisher();
		$this->teaser    = $teaser ?? new Teaser();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/publish',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_publish' ),
				'permission_callback' => array( $this, 'can_publish' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/draft',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_draft' ),
				'permission_callback' => array( $this, 'can_draft' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'force' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/publish-draft',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_publish_draft' ),
				'permission_callback' => array( $this, 'can_publish' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_status' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/teaser',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'handle_teaser_preview' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle_teaser_post' ),
					'permission_callback' => array( $this, 'can_publish' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'text' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'attach_image' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'confirm' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission: edit_post for read-only status / teaser preview.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function can_edit( $request ): bool {
		$id = (int) $request['id'];
		return $id > 0 && current_user_can( 'edit_post', $id );
	}

	/**
	 * Permission: publish_post for write/publish endpoints.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function can_publish( $request ): bool {
		$id = (int) $request['id'];
		return $id > 0 && current_user_can( 'publish_post', $id );
	}

	/**
	 * Permission for creating an X draft: publish_post, or edit_post when the WP post is already published.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function can_draft( $request ): bool {
		$id = (int) $request['id'];
		if ( $id <= 0 ) {
			return false;
		}
		if ( current_user_can( 'publish_post', $id ) ) {
			return true;
		}
		return current_user_can( 'edit_post', $id ) && 'publish' === get_post_status( $id );
	}

	/**
	 * Publish now.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_publish( $request ) {
		return $this->respond( $this->publisher->manual_publish( (int) $request['id'] ) );
	}

	/**
	 * Create draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_draft( $request ) {
		$force = (bool) $request->get_param( 'force' );
		return $this->respond( $this->publisher->manual_draft( (int) $request['id'], $force ) );
	}

	/**
	 * Publish existing draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_publish_draft( $request ) {
		return $this->respond( $this->publisher->manual_publish_existing_draft( (int) $request['id'] ) );
	}

	/**
	 * Status snapshot for the editor UI.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handle_status( $request ) {
		$id             = (int) $request['id'];
		$cover_media_id = Meta::get( $id, Meta::COVER_MEDIA_ID );
		$cover_expected = function_exists( 'get_post_thumbnail_id' ) && (int) get_post_thumbnail_id( $id ) > 0;
		return new \WP_REST_Response(
			array(
				'mode'            => Meta::get( $id, Meta::MODE ),
				'title'           => Meta::get( $id, Meta::TITLE ),
				'article_id'      => Meta::get( $id, Meta::ARTICLE_ID ),
				'post_id'         => Meta::get( $id, Meta::POST_ID ),
				'article_url'     => Meta::get( $id, Meta::ARTICLE_URL ),
				'published_at'    => Meta::get( $id, Meta::PUBLISHED_AT ),
				'status'          => Meta::get( $id, Meta::STATUS ),
				'last_error'      => Meta::get( $id, Meta::LAST_ERROR ),
				'notices'         => Meta::get_notices( $id ),
				'cover_expected'  => $cover_expected,
				'cover_attached'  => '' !== $cover_media_id,
				'cover_media_id'  => $cover_media_id,
				'teaser_post_id'  => Meta::get( $id, Meta::TEASER_POST_ID ),
				'teaser_url'      => Meta::get( $id, Meta::TEASER_URL ),
				'connected'       => Accounts::is_connected(),
				'accounts'        => Accounts::list(),
			),
			200
		);
	}

	/**
	 * Prefill teaser text + status for the editor.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_teaser_preview( $request ) {
		return $this->respond( $this->teaser->preview( (int) $request['id'] ) );
	}

	/**
	 * Post a teaser to X (explicit editor action only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_teaser_post( $request ) {
		$text = $request->get_param( 'text' );
		if ( ! is_string( $text ) ) {
			$text = '';
		}

		return $this->respond(
			$this->teaser->post(
				(int) $request['id'],
				$text,
				(bool) $request->get_param( 'attach_image' ),
				(bool) $request->get_param( 'confirm' )
			)
		);
	}

	/**
	 * Normalize publisher results into REST responses.
	 *
	 * @param array<string,mixed>|\WP_Error $result Result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( ! is_array( $data ) ) {
				$data = array();
			}
			// Never expose raw upstream X API payloads to the editor.
			unset( $data['response'] );

			$status = 400;
			if ( isset( $data['status'] ) ) {
				$status = (int) $data['status'];
			}
			if ( 'wpxa_locked' === $result->get_error_code() || 'wpxa_teaser_already_posted' === $result->get_error_code() ) {
				$status = 409;
			}
			if ( 'wpxa_not_connected' === $result->get_error_code() ) {
				$status = 401;
			}
			if ( 'wpxa_forbidden' === $result->get_error_code() ) {
				$status = 403;
			}
			$data['status'] = $status;

			return new \WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				$data
			);
		}

		return new \WP_REST_Response( $result, 200 );
	}
}
