<?php
/**
 * REST API routes for manual X Articles actions.
 *
 * @package WPXA
 */

namespace WPXA\Publish;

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
	 * @param Publisher|null $publisher Publisher.
	 */
	public function __construct( ?Publisher $publisher = null ) {
		$this->publisher = $publisher ?? new Publisher();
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
			'/posts/(?P<id>\d+)/draft',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_draft' ),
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
			'/posts/(?P<id>\d+)/publish-draft',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_publish_draft' ),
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
	}

	/**
	 * Permission: edit_post for the target.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function can_edit( $request ): bool {
		$id = (int) $request['id'];
		return $id > 0 && current_user_can( 'edit_post', $id );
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
		return $this->respond( $this->publisher->manual_draft( (int) $request['id'] ) );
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
		$id = (int) $request['id'];
		return new \WP_REST_Response(
			array(
				'mode'         => Meta::get( $id, Meta::MODE ),
				'title'        => Meta::get( $id, Meta::TITLE ),
				'article_id'   => Meta::get( $id, Meta::ARTICLE_ID ),
				'post_id'      => Meta::get( $id, Meta::POST_ID ),
				'article_url'  => Meta::get( $id, Meta::ARTICLE_URL ),
				'published_at' => Meta::get( $id, Meta::PUBLISHED_AT ),
				'status'       => Meta::get( $id, Meta::STATUS ),
				'last_error'   => Meta::get( $id, Meta::LAST_ERROR ),
			),
			200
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
			$status = 400;
			if ( is_array( $data ) && isset( $data['status'] ) ) {
				$status = (int) $data['status'];
			}
			if ( 'wpxa_locked' === $result->get_error_code() ) {
				$status = 409;
			}
			if ( 'wpxa_not_connected' === $result->get_error_code() ) {
				$status = 401;
			}
			return new \WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array_merge( is_array( $data ) ? $data : array(), array( 'status' => $status ) )
			);
		}

		return new \WP_REST_Response( $result, 200 );
	}
}
