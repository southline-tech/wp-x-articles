<?php
/**
 * Plugin Name: WPXA Mock X API
 * Description: Playground/E2E mu-plugin that mocks api.x.com / x.com HTTP and records requests.
 * Author: Radiance Lux Technologies LLC
 * License: GPL-2.0-or-later
 *
 * @package WPXA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Allow custom api_base when E2E/Playground overrides the official host.
if ( ! defined( 'WPXA_ALLOW_CUSTOM_API_BASE' ) ) {
	define( 'WPXA_ALLOW_CUSTOM_API_BASE', true );
}

/**
 * Deterministic X API mock for WordPress Playground E2E.
 */
final class WPXA_Mock_X_API {

	public const OPTION_LOG    = 'wpxa_mock_x_log';
	public const OPTION_CONFIG = 'wpxa_mock_x_config';
	public const REST_NS       = 'wpxa-mock/v1';

	/**
	 * Boot hooks.
	 */
	public static function boot(): void {
		add_filter( 'pre_http_request', array( __CLASS__, 'intercept' ), 1, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
		add_action( 'admin_post_wpxa_mock_inject_tokens', array( __CLASS__, 'handle_inject_tokens_admin' ) );
		add_action( 'wp_ajax_wpxa_mock', array( __CLASS__, 'handle_ajax' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'localize_admin' ) );
	}

	/**
	 * Expose an admin-ajax nonce for Playwright helpers.
	 */
	public static function localize_admin(): void {
		if ( ! self::can_manage() ) {
			return;
		}
		wp_register_script( 'wpxa-mock-nonce', false, array(), '1.0.0', true );
		wp_enqueue_script( 'wpxa-mock-nonce' );
		wp_add_inline_script(
			'wpxa-mock-nonce',
			'window.wpxaMock = ' . wp_json_encode(
				array(
					'nonce' => wp_create_nonce( 'wpxa_mock' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Default mock configuration.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_config(): array {
		return array(
			'enabled'          => true,
			'next_status'      => 0,
			'next_body'        => null,
			'next_headers'     => array(),
			'fail_path'        => '',
			'article_id'       => '1900123456789012345',
			'post_id'          => '1987654321098765432',
			'tweet_id'         => '1765432109876543210',
			'media_id'         => '1876543210987654321',
			'username'         => 'wpxa_e2e',
			'user_id'          => '1234567890',
			'access_token'     => 'mock-access-token',
			'refresh_token'    => 'mock-refresh-token',
			'record_bodies'    => true,
		);
	}

	/**
	 * Read config merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		$stored = get_option( self::OPTION_CONFIG, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::default_config(), $stored );
	}

	/**
	 * Persist config (partial merge).
	 *
	 * @param array<string,mixed> $patch Config patch.
	 */
	public static function update_config( array $patch ): void {
		update_option( self::OPTION_CONFIG, array_merge( self::config(), $patch ), false );
	}

	/**
	 * Request log entries (newest last).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function log(): array {
		$log = get_option( self::OPTION_LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Clear the request log.
	 */
	public static function reset_log(): void {
		update_option( self::OPTION_LOG, array(), false );
	}

	/**
	 * Whether a URL targets X API or OAuth hosts we mock.
	 *
	 * @param string $url Request URL.
	 */
	public static function is_x_url( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$host = strtolower( $host );
		return in_array( $host, array( 'api.x.com', 'x.com', 'api.twitter.com', 'twitter.com' ), true );
	}

	/**
	 * pre_http_request interceptor.
	 *
	 * @param false|array|\WP_Error $pre      Short-circuit value.
	 * @param array<string,mixed>   $args     Request args.
	 * @param string                $url      URL.
	 * @return false|array|\WP_Error
	 */
	public static function intercept( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}

		$url = (string) $url;
		if ( ! self::is_x_url( $url ) ) {
			return false;
		}

		$config = self::config();
		if ( empty( $config['enabled'] ) ) {
			return new \WP_Error(
				'wpxa_mock_disabled',
				'Mock X API disabled; refusing live network call to X.',
				array( 'status' => 503 )
			);
		}

		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$path   = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '/' );
		$query  = (string) ( wp_parse_url( $url, PHP_URL_QUERY ) ?: '' );
		$body   = isset( $args['body'] ) ? $args['body'] : null;
		$body_s = is_array( $body ) ? wp_json_encode( $body ) : (string) $body;

		$entry = array(
			'method'    => $method,
			'url'       => $url,
			'path'      => $path,
			'query'     => $query,
			'timestamp' => time(),
		);
		if ( ! empty( $config['record_bodies'] ) ) {
			// Never persist Authorization headers or token values from request bodies beyond grant_type.
			$safe_body = $body_s;
			if ( false !== stripos( $path, 'oauth2/token' ) || false !== stripos( $url, 'oauth2/token' ) ) {
				$safe_body = self::redact_token_body( $body_s );
			}
			$entry['body'] = self::truncate( $safe_body, 4000 );
		}

		$log   = self::log();
		$log[] = $entry;
		update_option( self::OPTION_LOG, $log, false );

		// One-shot forced error for a path substring.
		$fail_path = (string) ( $config['fail_path'] ?? '' );
		$next      = (int) ( $config['next_status'] ?? 0 );
		if ( $next > 0 && ( '' === $fail_path || false !== strpos( $path, $fail_path ) || false !== strpos( $url, $fail_path ) ) ) {
			$response_body = $config['next_body'];
			if ( null === $response_body ) {
				$response_body = self::error_body_for_status( $next );
			} elseif ( is_array( $response_body ) ) {
				$response_body = wp_json_encode( $response_body );
			}
			$headers = is_array( $config['next_headers'] ?? null ) ? $config['next_headers'] : array();
			// Consume one-shot error.
			self::update_config(
				array(
					'next_status'  => 0,
					'next_body'    => null,
					'next_headers' => array(),
					'fail_path'    => '',
				)
			);
			return array(
				'headers'  => $headers,
				'body'     => (string) $response_body,
				'response' => array(
					'code'    => $next,
					'message' => self::status_message( $next ),
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		return self::respond( $method, $path, $url, $config );
	}

	/**
	 * Build a successful mock response for the request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   URL path.
	 * @param string               $url    Full URL.
	 * @param array<string,mixed>  $config Config.
	 * @return array<string,mixed>
	 */
	private static function respond( string $method, string $path, string $url, array $config ): array {
		$status = 200;
		$body   = array( 'data' => new \stdClass() );

		if ( false !== strpos( $path, '/2/oauth2/token' ) || false !== strpos( $url, '/2/oauth2/token' ) ) {
			$status = 200;
			$body   = array(
				'access_token'  => (string) $config['access_token'],
				'refresh_token' => (string) $config['refresh_token'],
				'token_type'    => 'bearer',
				'expires_in'    => 7200,
				'scope'         => 'tweet.read tweet.write users.read media offline.access',
			);
		} elseif ( preg_match( '#/2/articles/draft/?$#', $path ) && 'POST' === $method ) {
			$status = 201;
			$body   = array(
				'data' => array(
					'id'    => (string) $config['article_id'],
					'title' => 'Mock Article',
				),
			);
		} elseif ( preg_match( '#/2/articles/([0-9]{1,19})/publish/?$#', $path ) && 'POST' === $method ) {
			$status = 200;
			$body   = array(
				'data' => array(
					'post_id' => (string) $config['post_id'],
				),
			);
		} elseif ( false !== strpos( $path, '/2/media/upload' ) ) {
			$status = 200;
			$body   = array(
				'data' => array(
					'id'       => (string) $config['media_id'],
					'media_id' => (string) $config['media_id'],
				),
				// Some clients read top-level media_id.
				'media_id'          => (string) $config['media_id'],
				'media_id_string'   => (string) $config['media_id'],
			);
		} elseif ( preg_match( '#/2/tweets/?$#', $path ) && 'POST' === $method ) {
			$status = 201;
			$body   = array(
				'data' => array(
					'id'   => (string) $config['tweet_id'],
					'text' => 'Mock teaser',
				),
			);
		} elseif ( preg_match( '#/2/users/me#', $path ) ) {
			$status = 200;
			$body   = array(
				'data' => array(
					'id'       => (string) $config['user_id'],
					'username' => (string) $config['username'],
					'name'     => 'WPXA E2E',
				),
			);
		} elseif ( false !== strpos( $path, '/i/oauth2/authorize' ) ) {
			// Should not be fetched via HTTP API, but return a harmless page.
			return array(
				'headers'  => array( 'content-type' => 'text/html' ),
				'body'     => '<html><body>mock authorize</body></html>',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => self::status_message( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Default error JSON for forced statuses.
	 *
	 * @param int $status HTTP status.
	 */
	private static function error_body_for_status( int $status ): string {
		if ( 401 === $status ) {
			return wp_json_encode(
				array(
					'title'  => 'Unauthorized',
					'detail' => 'Unauthorized',
					'type'   => 'about:blank',
					'status' => 401,
				)
			);
		}
		if ( 429 === $status ) {
			return wp_json_encode(
				array(
					'title'  => 'Too Many Requests',
					'detail' => 'Rate limit exceeded',
					'type'   => 'about:blank',
					'status' => 429,
				)
			);
		}
		if ( 402 === $status || 403 === $status ) {
			return wp_json_encode(
				array(
					'title'  => 'Credits depleted',
					'detail' => 'Your X API credits are depleted.',
					'type'   => 'about:blank',
					'status' => $status,
				)
			);
		}
		return wp_json_encode(
			array(
				'title'  => 'Error',
				'detail' => 'Mock error',
				'type'   => 'about:blank',
				'status' => $status,
			)
		);
	}

	/**
	 * @param int $status Status code.
	 */
	private static function status_message( int $status ): string {
		$map = array(
			200 => 'OK',
			201 => 'Created',
			401 => 'Unauthorized',
			402 => 'Payment Required',
			403 => 'Forbidden',
			429 => 'Too Many Requests',
		);
		return $map[ $status ] ?? 'Error';
	}

	/**
	 * Redact secrets from token form bodies before logging.
	 *
	 * @param string $body Raw body.
	 */
	private static function redact_token_body( string $body ): string {
		$parsed = array();
		parse_str( $body, $parsed );
		foreach ( array( 'code', 'code_verifier', 'refresh_token', 'client_secret', 'client_id' ) as $key ) {
			if ( isset( $parsed[ $key ] ) && '' !== (string) $parsed[ $key ] ) {
				$parsed[ $key ] = '[redacted]';
			}
		}
		return http_build_query( $parsed );
	}

	/**
	 * @param string $text   Text.
	 * @param int    $limit  Max length.
	 */
	private static function truncate( string $text, int $limit ): string {
		if ( strlen( $text ) <= $limit ) {
			return $text;
		}
		return substr( $text, 0, $limit ) . '…';
	}

	/**
	 * Register inspect/control REST routes (admin only).
	 */
	public static function register_rest(): void {
		register_rest_route(
			self::REST_NS,
			'/requests',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'callback'            => static function () {
					$log = self::log();
					return rest_ensure_response(
						array(
							'count'    => count( $log ),
							'requests' => $log,
							'summary'  => self::summarize( $log ),
						)
					);
				},
			)
		);

		register_rest_route(
			self::REST_NS,
			'/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'callback'            => static function () {
					self::reset_log();
					self::update_config(
						array(
							'next_status'  => 0,
							'next_body'    => null,
							'next_headers' => array(),
							'fail_path'    => '',
						)
					);
					return rest_ensure_response( array( 'ok' => true ) );
				},
			)
		);

		register_rest_route(
			self::REST_NS,
			'/config',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'callback'            => static function ( \WP_REST_Request $request ) {
					$params = $request->get_json_params();
					if ( ! is_array( $params ) ) {
						$params = array();
					}
					$allowed = array(
						'enabled',
						'next_status',
						'next_body',
						'next_headers',
						'fail_path',
						'article_id',
						'post_id',
						'tweet_id',
						'media_id',
						'username',
						'user_id',
						'access_token',
						'refresh_token',
						'record_bodies',
					);
					$patch = array();
					foreach ( $allowed as $key ) {
						if ( array_key_exists( $key, $params ) ) {
							$patch[ $key ] = $params[ $key ];
						}
					}
					if ( isset( $patch['next_status'] ) ) {
						$patch['next_status'] = (int) $patch['next_status'];
					}
					if ( isset( $patch['next_headers'] ) && is_array( $patch['next_headers'] ) ) {
						// Support Retry-After simulation for 429.
						$patch['next_headers'] = $patch['next_headers'];
					}
					self::update_config( $patch );
					return rest_ensure_response( array( 'ok' => true, 'config' => self::config() ) );
				},
			)
		);

		register_rest_route(
			self::REST_NS,
			'/inject-tokens',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'callback'            => static function () {
					$result = self::inject_tokens_now();
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					return rest_ensure_response( $result );
				},
			)
		);
	}

	/**
	 * Summarize request counts by kind for assertions.
	 *
	 * @param array<int,array<string,mixed>> $log Log.
	 * @return array<string,int>
	 */
	public static function summarize( array $log ): array {
		$summary = array(
			'token'         => 0,
			'draft'         => 0,
			'publish'       => 0,
			'tweet'         => 0,
			'media'         => 0,
			'users_me'      => 0,
			'other'         => 0,
			'total'         => count( $log ),
		);
		foreach ( $log as $entry ) {
			$path = (string) ( $entry['path'] ?? '' );
			$url  = (string) ( $entry['url'] ?? '' );
			if ( false !== strpos( $path, 'oauth2/token' ) || false !== strpos( $url, 'oauth2/token' ) ) {
				++$summary['token'];
			} elseif ( preg_match( '#/2/articles/draft#', $path ) ) {
				++$summary['draft'];
			} elseif ( preg_match( '#/2/articles/[0-9]+/publish#', $path ) ) {
				++$summary['publish'];
			} elseif ( preg_match( '#/2/tweets#', $path ) ) {
				++$summary['tweet'];
			} elseif ( false !== strpos( $path, '/2/media/upload' ) ) {
				++$summary['media'];
			} elseif ( preg_match( '#/2/users/me#', $path ) ) {
				++$summary['users_me'];
			} else {
				++$summary['other'];
			}
		}
		return $summary;
	}

	/**
	 * Capability gate.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Shared token injection used by REST + admin-post + ajax.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function inject_tokens_now() {
		if ( ! class_exists( '\\WPXA\\Auth\\Token_Store' ) ) {
			return new \WP_Error( 'wpxa_missing', 'Plugin not loaded', array( 'status' => 500 ) );
		}
		$config = self::config();
		$store  = new \WPXA\Auth\Token_Store();
		$store->save(
			array(
				'access_token'  => (string) $config['access_token'],
				'refresh_token' => (string) $config['refresh_token'],
				'expires_at'    => time() + 7200,
				'scope'         => 'tweet.read tweet.write users.read media offline.access',
				'user_id'       => (string) $config['user_id'],
				'username'      => (string) $config['username'],
			)
		);
		return array(
			'ok'       => true,
			'username' => (string) $config['username'],
		);
	}

	/**
	 * admin-post fallback for token injection (no REST JSON required).
	 */
	public static function handle_inject_tokens_admin(): void {
		if ( ! self::can_manage() ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'wpxa_mock_inject_tokens' );
		$result = self::inject_tokens_now();
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), 500 );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'wpxa-settings',
					'wpxa_status' => 'connected',
					'wpxa_detail' => (string) ( $result['username'] ?? '' ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * admin-ajax control plane: action=wpxa_mock&cmd=reset|requests|config|inject-tokens
	 */
	public static function handle_ajax(): void {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}
		check_ajax_referer( 'wpxa_mock', 'nonce' );

		$cmd = isset( $_REQUEST['cmd'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['cmd'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'reset' === $cmd ) {
			self::reset_log();
			self::update_config(
				array(
					'next_status'  => 0,
					'next_body'    => null,
					'next_headers' => array(),
					'fail_path'    => '',
				)
			);
			wp_send_json_success( array( 'ok' => true ) );
		}

		if ( 'requests' === $cmd ) {
			$log = self::log();
			wp_send_json_success(
				array(
					'count'    => count( $log ),
					'requests' => $log,
					'summary'  => self::summarize( $log ),
				)
			);
		}

		if ( 'config' === $cmd ) {
			$raw = isset( $_POST['config'] ) ? wp_unslash( (string) $_POST['config'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$params = json_decode( $raw, true );
			if ( ! is_array( $params ) ) {
				$params = array();
			}
			self::update_config( $params );
			wp_send_json_success( array( 'ok' => true, 'config' => self::config() ) );
		}

		if ( 'inject-tokens' === $cmd ) {
			$result = self::inject_tokens_now();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
			}
			wp_send_json_success( $result );
		}

		if ( 'set-thumbnail' === $cmd ) {
			$post_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $post_id <= 0 ) {
				wp_send_json_error( array( 'message' => 'Missing id' ), 400 );
			}

			$upload = wp_upload_bits(
				'wpxa-e2e-cover.png',
				null,
				base64_decode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
				)
			);
			if ( ! empty( $upload['error'] ) ) {
				wp_send_json_error( array( 'message' => (string) $upload['error'] ), 500 );
			}

			$attach_id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/png',
					'post_title'     => 'WPXA E2E Cover',
					'post_content'   => '',
					'post_status'    => 'inherit',
				),
				$upload['file'],
				$post_id
			);
			if ( is_wp_error( $attach_id ) || ! $attach_id ) {
				wp_send_json_error( array( 'message' => 'Failed to create attachment' ), 500 );
			}

			require_once ABSPATH . 'wp-admin/includes/image.php';
			$meta = wp_generate_attachment_metadata( (int) $attach_id, $upload['file'] );
			if ( is_array( $meta ) ) {
				wp_update_attachment_metadata( (int) $attach_id, $meta );
			}
			set_post_thumbnail( $post_id, (int) $attach_id );

			wp_send_json_success(
				array(
					'id'            => $post_id,
					'thumbnail_id'  => (int) $attach_id,
					'cover_expected'=> (int) get_post_thumbnail_id( $post_id ) > 0,
				)
			);
		}

		if ( 'create-post' === $cmd ) {
			$title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['title'] ) ) : 'E2E Post'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$content = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( (string) $_POST['content'] ) ) : '<!-- wp:paragraph --><p>E2E body for RadianceLux Article Publisher for X.</p><!-- /wp:paragraph -->'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$status  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : 'draft'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$type    = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( (string) $_POST['type'] ) ) : 'post'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$parent  = isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$date    = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$meta_raw = isset( $_POST['meta'] ) ? wp_unslash( (string) $_POST['meta'] ) : '{}'; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$meta     = json_decode( $meta_raw, true );
			if ( ! is_array( $meta ) ) {
				$meta = array();
			}

			// Insert as draft first so meta exists before any publish transition.
			$args = array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'draft',
				'post_type'    => $type,
				'post_author'  => get_current_user_id(),
			);
			if ( $parent > 0 ) {
				$args['post_parent'] = $parent;
			}
			if ( '' !== $date && 'future' === $status ) {
				$args['post_date']     = $date;
				$args['post_date_gmt'] = get_gmt_from_date( $date );
			}

			$post_id = wp_insert_post( $args, true );
			if ( is_wp_error( $post_id ) ) {
				wp_send_json_error( array( 'message' => $post_id->get_error_message() ), 500 );
			}
			$post_id = (int) $post_id;
			$mode    = '';
			foreach ( $meta as $key => $value ) {
				$key = sanitize_key( (string) $key );
				if ( 0 === strpos( $key, '_wpxa_' ) ) {
					update_post_meta( $post_id, $key, sanitize_text_field( (string) $value ) );
					if ( '_wpxa_mode' === $key ) {
						$mode = sanitize_key( (string) $value );
					}
				}
			}

			if ( 'draft' !== $status ) {
				$update = array(
					'ID'          => $post_id,
					'post_status' => $status,
				);
				if ( '' !== $date ) {
					$update['post_date']     = $date;
					$update['post_date_gmt'] = get_gmt_from_date( $date );
				}
				$updated = wp_update_post( $update, true );
				if ( is_wp_error( $updated ) ) {
					wp_send_json_error( array( 'message' => $updated->get_error_message() ), 500 );
				}
			}

			// Safety net for Playground when transition hooks miss late meta.
			if (
				'publish' === $status &&
				class_exists( '\\WPXA\\Publish\\Publisher' ) &&
				in_array( $mode, array( 'publish', 'draft' ), true )
			) {
				$status_meta = (string) get_post_meta( $post_id, '_wpxa_status', true );
				if ( '' === $status_meta ) {
					$publisher = new \WPXA\Publish\Publisher();
					if ( 'draft' === $mode ) {
						$publisher->manual_draft( $post_id );
					} else {
						$publisher->manual_publish( $post_id );
					}
				}
			}

			wp_send_json_success(
				array(
					'id'     => $post_id,
					'status' => get_post_status( $post_id ),
					'link'   => '/?p=' . $post_id,
					'meta'   => array(
						'_wpxa_mode'   => (string) get_post_meta( $post_id, '_wpxa_mode', true ),
						'_wpxa_status' => (string) get_post_meta( $post_id, '_wpxa_status', true ),
					),
				)
			);
		}

		if ( 'update-post' === $cmd ) {
			$post_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $post_id <= 0 ) {
				wp_send_json_error( array( 'message' => 'Missing id' ), 400 );
			}
			$old_status = (string) get_post_status( $post_id );
			$args       = array( 'ID' => $post_id );
			if ( isset( $_POST['status'] ) && '' !== (string) $_POST['status'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$args['post_status'] = sanitize_key( wp_unslash( (string) $_POST['status'] ) );
				// WordPress keeps `future` when post_date is still ahead — pin date to now for go-live.
				if ( 'publish' === $args['post_status'] && 'future' === $old_status ) {
					$now = current_time( 'mysql' );
					$args['post_date']     = $now;
					$args['post_date_gmt'] = get_gmt_from_date( $now );
					$args['edit_date']     = true;
				}
			}
			if ( isset( $_POST['content'] ) && '' !== (string) $_POST['content'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$args['post_content'] = wp_kses_post( wp_unslash( (string) $_POST['content'] ) );
			}
			$meta_raw = isset( $_POST['meta'] ) ? wp_unslash( (string) $_POST['meta'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$mode     = '';
			if ( '' !== $meta_raw ) {
				$meta = json_decode( $meta_raw, true );
				if ( is_array( $meta ) ) {
					foreach ( $meta as $key => $value ) {
						$key = sanitize_key( (string) $key );
						if ( 0 === strpos( $key, '_wpxa_' ) ) {
							update_post_meta( $post_id, $key, sanitize_text_field( (string) $value ) );
							if ( '_wpxa_mode' === $key ) {
								$mode = sanitize_key( (string) $value );
							}
						}
					}
				}
			}

			$result = wp_update_post( $args, true );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
			}

			$new_status = (string) get_post_status( $post_id );
			if ( '' === $mode ) {
				$mode = sanitize_key( (string) get_post_meta( $post_id, '_wpxa_mode', true ) );
			}
			// Safety net if transition hooks did not run publish (Playground edge cases).
			if (
				'publish' === $new_status &&
				'publish' !== $old_status &&
				class_exists( '\\WPXA\\Publish\\Publisher' )
			) {
				$x_status = (string) get_post_meta( $post_id, '_wpxa_status', true );
				$post_obj = get_post( $post_id );
				$skip_toc = false;
				if (
					'' === $x_status &&
					$post_obj instanceof \WP_Post &&
					class_exists( '\\WPXA\\Compat\\Kh_Author_Suite' )
				) {
					$kh       = new \WPXA\Compat\Kh_Author_Suite();
					$skip_toc = $kh->should_skip_toc_parent( $post_obj, $mode );
					if ( $skip_toc ) {
						update_post_meta( $post_id, '_wpxa_status', 'skipped' );
						$x_status = 'skipped';
					}
				}
				if ( '' === $x_status && ! $skip_toc && in_array( $mode, array( 'publish', 'draft' ), true ) ) {
					$publisher = new \WPXA\Publish\Publisher();
					if ( 'draft' === $mode ) {
						$publisher->manual_draft( $post_id );
					} else {
						$publisher->manual_publish( $post_id );
					}
				}
			}

			wp_send_json_success(
				array(
					'id'     => $post_id,
					'status' => $new_status,
					'meta'   => array(
						'_wpxa_mode'   => (string) get_post_meta( $post_id, '_wpxa_mode', true ),
						'_wpxa_status' => (string) get_post_meta( $post_id, '_wpxa_status', true ),
					),
				)
			);
		}

		if ( 'post-status' === $cmd ) {
			$post_id        = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$cover_media_id = (string) get_post_meta( $post_id, '_wpxa_cover_media_id', true );
			$notices_raw    = (string) get_post_meta( $post_id, '_wpxa_last_notices', true );
			$notices        = array();
			if ( '' !== $notices_raw ) {
				$decoded = json_decode( $notices_raw, true );
				if ( is_array( $decoded ) ) {
					$notices = $decoded;
				}
			}
			wp_send_json_success(
				array(
					'id'             => $post_id,
					'mode'           => (string) get_post_meta( $post_id, '_wpxa_mode', true ),
					'article_id'     => (string) get_post_meta( $post_id, '_wpxa_article_id', true ),
					'post_id'        => (string) get_post_meta( $post_id, '_wpxa_post_id', true ),
					'article_url'    => (string) get_post_meta( $post_id, '_wpxa_article_url', true ),
					'status'         => (string) get_post_meta( $post_id, '_wpxa_status', true ),
					'last_error'     => (string) get_post_meta( $post_id, '_wpxa_last_error', true ),
					'notices'        => $notices,
					'cover_expected' => (int) get_post_thumbnail_id( $post_id ) > 0,
					'cover_attached' => '' !== $cover_media_id,
					'cover_media_id' => $cover_media_id,
					'teaser_post_id' => (string) get_post_meta( $post_id, '_wpxa_teaser_post_id', true ),
					'teaser_url'     => (string) get_post_meta( $post_id, '_wpxa_teaser_url', true ),
				)
			);
		}

		if ( 'teaser-preview' === $cmd ) {
			$post_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $post_id <= 0 || ! class_exists( '\\WPXA\\Publish\\Teaser' ) ) {
				wp_send_json_error( array( 'message' => 'Missing id or teaser class' ), 400 );
			}
			$result = ( new \WPXA\Publish\Teaser() )->preview( $post_id );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
						'data'    => $result->get_error_data(),
					),
					400
				);
			}
			wp_send_json_success( $result );
		}

		if ( 'teaser-post' === $cmd ) {
			$post_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$text    = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['text'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$attach  = ! empty( $_POST['attach_image'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$confirm = ! empty( $_POST['confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $post_id <= 0 || ! class_exists( '\\WPXA\\Publish\\Teaser' ) ) {
				wp_send_json_error( array( 'message' => 'Missing id or teaser class' ), 400 );
			}
			$result = ( new \WPXA\Publish\Teaser() )->post( $post_id, $text, $attach, $confirm );
			if ( is_wp_error( $result ) ) {
				$data = $result->get_error_data();
				$status = 400;
				if ( is_array( $data ) && isset( $data['status'] ) ) {
					$status = (int) $data['status'];
				}
				wp_send_json_error(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
						'data'    => $data,
					),
					$status > 0 ? $status : 400
				);
			}
			wp_send_json_success( $result );
		}

		if ( 'clear-tokens' === $cmd ) {
			if ( class_exists( '\\WPXA\\Auth\\Token_Store' ) ) {
				( new \WPXA\Auth\Token_Store() )->clear();
			}
			wp_send_json_success( array( 'ok' => true ) );
		}

		wp_send_json_error( array( 'message' => 'Unknown cmd' ), 400 );
	}
}

WPXA_Mock_X_API::boot();
