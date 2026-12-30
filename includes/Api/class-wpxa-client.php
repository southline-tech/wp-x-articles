<?php
/**
 * X API v2 client for Articles and identity.
 *
 * @package WPXA
 */

namespace WPXA\Api;

use WPXA\Admin\Settings;
use WPXA\Auth\OAuth;
use WPXA\Auth\Token_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated X API client.
 */
final class Client {

	/**
	 * HTTP transport.
	 *
	 * @var Http_Transport
	 */
	private Http_Transport $http;

	/**
	 * Token store.
	 *
	 * @var Token_Store
	 */
	private Token_Store $tokens;

	/**
	 * OAuth helper for refresh.
	 *
	 * @var OAuth|null
	 */
	private ?OAuth $oauth;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * @param Http_Transport  $http     Transport.
	 * @param Token_Store     $tokens   Token store.
	 * @param OAuth|null      $oauth    OAuth (for refresh); null skips refresh.
	 * @param Settings|null   $settings Settings.
	 */
	public function __construct(
		Http_Transport $http,
		Token_Store $tokens,
		?OAuth $oauth = null,
		?Settings $settings = null
	) {
		$this->http     = $http;
		$this->tokens   = $tokens;
		$this->oauth    = $oauth;
		$this->settings = $settings ?? new Settings();
	}

	/**
	 * Create an article draft.
	 *
	 * @param array<string,mixed> $payload ArticleCreateDraftRequest.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create_draft( array $payload ) {
		return $this->authorized_json( 'POST', '/2/articles/draft', $payload, 201 );
	}

	/**
	 * Publish an article by id.
	 *
	 * @param string $article_id Numeric article id.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function publish( string $article_id ) {
		if ( ! preg_match( '/^[0-9]{1,19}$/', $article_id ) ) {
			return new \WP_Error( 'wpxa_invalid_article_id', __( 'Invalid article id.', 'radiancelux-article-publisher-for-x' ) );
		}

		return $this->authorized_json( 'POST', '/2/articles/' . rawurlencode( $article_id ) . '/publish', null, 200 );
	}

	/**
	 * Current authenticated user (connection test).
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function me() {
		return $this->authorized_json( 'GET', '/2/users/me', null, 200 );
	}

	/**
	 * Create a tweet / X post (teaser).
	 *
	 * @param array<string,mixed> $payload TweetCreateRequest (text, optional media).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create_tweet( array $payload ) {
		return $this->authorized_json( 'POST', '/2/tweets', $payload, 201 );
	}

	/**
	 * Upload a local media file (cover / inline image).
	 *
	 * @param string $file_path      Absolute filesystem path.
	 * @param string $media_category Media category (default tweet_image).
	 * @return array{media_id:string,media_category:string}|\WP_Error
	 */
	public function upload_media( string $file_path, string $media_category = Media_Uploader::MEDIA_CATEGORY ) {
		return $this->media_uploader()->upload_file( $file_path, $media_category );
	}

	/**
	 * Shared Media_Uploader bound to this client's transport and tokens.
	 */
	public function media_uploader(): Media_Uploader {
		return new Media_Uploader( $this->http, $this->tokens, $this->oauth, $this->settings, $this );
	}

	/**
	 * Perform a Bearer-authenticated JSON request.
	 *
	 * @param string                   $method        HTTP method.
	 * @param string                   $path          Path beginning with /2/.
	 * @param array<string,mixed>|null $json_body     JSON body or null.
	 * @param int                      $expect_status Expected success status.
	 * @param array<string,mixed>      $context       Optional request context for add-ons.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function authorized_json( string $method, string $path, ?array $json_body, int $expect_status, array $context = array() ) {
		/**
		 * Short-circuit an authenticated X API JSON request.
		 *
		 * Return a non-null value (response array or WP_Error) to skip the free
		 * plugin Token_Store transport. Return null to fall through.
		 *
		 * @param array<string,mixed>|\WP_Error|null $pre            Short-circuit result or null.
		 * @param string                             $method         HTTP method.
		 * @param string                             $path           Path beginning with /2/.
		 * @param array<string,mixed>|null           $json_body      JSON body or null.
		 * @param int                                $expect_status  Expected success status.
		 * @param array<string,mixed>                $context        Optional request context.
		 */
		$pre = apply_filters( 'wpxa_pre_api_request', null, $method, $path, $json_body, $expect_status, $context );
		if ( null !== $pre ) {
			return $pre;
		}

		if ( $this->oauth ) {
			$fresh = $this->oauth->ensure_fresh_access_token();
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
		}

		$tokens = $this->tokens->get();
		if ( '' === $tokens['access_token'] ) {
			return new \WP_Error( 'wpxa_not_connected', __( 'Not connected to X.', 'radiancelux-article-publisher-for-x' ) );
		}

		$settings = $this->settings->get();
		$base     = Settings::resolve_api_base( (string) $settings['api_base'] );
		$url      = untrailingslashit( $base ) . $path;

		$headers = array(
			'Authorization' => 'Bearer ' . $tokens['access_token'],
			'Accept'        => 'application/json',
		);

		$body = null;
		if ( null !== $json_body ) {
			$headers['Content-Type'] = 'application/json';
			$encoded                 = wp_json_encode( $json_body );
			if ( false === $encoded ) {
				return new \WP_Error( 'wpxa_json_encode', __( 'Could not encode request body.', 'radiancelux-article-publisher-for-x' ) );
			}
			$body = $encoded;
		}

		$response = $this->http->request( $method, $url, $headers, $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $this->normalize_response( $response, $expect_status );
	}

	/**
	 * Normalize success JSON or Error / problem+json failures.
	 *
	 * @param array{status:int,headers:array<string,string>,body:string} $response      Transport response.
	 * @param int                                                        $expect_status Expected status.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function normalize_response( array $response, int $expect_status ) {
		$status  = (int) $response['status'];
		$headers = $response['headers'];
		$decoded = json_decode( (string) $response['body'], true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		if ( $status === $expect_status ) {
			return $decoded;
		}

		$type   = '';
		$detail = __( 'X API request failed.', 'radiancelux-article-publisher-for-x' );

		if ( isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ) {
			$detail = $decoded['detail'];
		} elseif ( isset( $decoded['title'] ) && is_string( $decoded['title'] ) ) {
			$detail = $decoded['title'];
		} elseif ( isset( $decoded['errors'][0]['message'] ) && is_string( $decoded['errors'][0]['message'] ) ) {
			$detail = $decoded['errors'][0]['message'];
		} elseif ( isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) {
			$detail = $decoded['error'];
		}

		if ( isset( $decoded['type'] ) && is_string( $decoded['type'] ) ) {
			$type = $decoded['type'];
		}

		// Prefer clear, actionable copy for common billing / rate-limit failures.
		if ( 402 === $status ) {
			$detail = __( 'X API credits are required or depleted. Add credits in the X Developer Console, then try again.', 'radiancelux-article-publisher-for-x' );
		} elseif ( 429 === $status ) {
			$retry_hint = isset( $headers['retry-after'] ) ? (string) $headers['retry-after'] : '';
			$detail     = '' !== $retry_hint
				? sprintf(
					/* translators: %s: Retry-After seconds */
					__( 'X API rate limit reached. Wait %s seconds, then try again.', 'radiancelux-article-publisher-for-x' ),
					$retry_hint
				)
				: __( 'X API rate limit reached. Wait a moment, then try again.', 'radiancelux-article-publisher-for-x' );
		}

		$retry_after = isset( $headers['retry-after'] ) ? (string) $headers['retry-after'] : '';

		return new \WP_Error(
			'wpxa_api_error',
			$detail,
			array(
				'status'      => $status,
				'type'        => $type,
				'detail'      => $detail,
				'retry_after' => $retry_after,
			)
		);
	}
}
