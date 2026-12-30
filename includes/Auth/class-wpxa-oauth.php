<?php
/**
 * OAuth 2.0 Authorization Code with PKCE (S256) for X.
 *
 * @package WPXA
 */

namespace WPXA\Auth;

use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Api\Wp_Http_Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connect, disconnect, refresh, and callback handling.
 */
final class OAuth {

	public const AUTHORIZE_URL = 'https://x.com/i/oauth2/authorize';
	public const TOKEN_URL     = 'https://api.x.com/2/oauth2/token';
	public const SCOPES        = 'tweet.read tweet.write users.read media offline.access';

	public const ACTION_CONNECT    = 'wpxa_oauth_connect';
	public const ACTION_DISCONNECT = 'wpxa_oauth_disconnect';
	public const ACTION_CALLBACK   = 'wpxa_oauth_callback';
	public const ACTION_TEST       = 'wpxa_oauth_test';

	/**
	 * Transient key for serializing concurrent token refreshes.
	 */
	private const REFRESH_LOCK_KEY = 'wpxa_token_refresh_lock';

	/**
	 * Token store.
	 *
	 * @var Token_Store
	 */
	private Token_Store $tokens;

	/**
	 * Settings helper.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * @param Token_Store|null $tokens   Optional token store.
	 * @param Settings|null    $settings Optional settings.
	 */
	public function __construct( ?Token_Store $tokens = null, ?Settings $settings = null ) {
		$this->tokens   = $tokens ?? new Token_Store();
		$this->settings = $settings ?? new Settings();
	}

	/**
	 * Register admin-post handlers and notices.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION_CONNECT, array( $this, 'handle_connect' ) );
		add_action( 'admin_post_' . self::ACTION_DISCONNECT, array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_' . self::ACTION_CALLBACK, array( $this, 'handle_callback' ) );
		add_action( 'admin_post_' . self::ACTION_TEST, array( $this, 'handle_test' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
	}

	/**
	 * Redirect URI registered in the X Developer Console.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=' . self::ACTION_CALLBACK );
	}

	/**
	 * Generate a PKCE code verifier (43–128 unreserved chars).
	 */
	public static function generate_code_verifier(): string {
		$bytes = random_bytes( 64 );
		return self::base64url_encode( $bytes );
	}

	/**
	 * S256 code challenge for a verifier.
	 *
	 * @param string $verifier Code verifier.
	 */
	public static function code_challenge( string $verifier ): string {
		return self::base64url_encode( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Base64-URL encode without padding.
	 *
	 * @param string $data Raw bytes.
	 */
	public static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Build the X authorize URL for the current site credentials.
	 *
	 * @param string $state          CSRF state.
	 * @param string $code_challenge S256 challenge.
	 * @return string|WP_Error
	 */
	public function build_authorize_url( string $state, string $code_challenge ) {
		$settings = $this->settings->get();
		$client_id = $settings['client_id'];
		if ( '' === $client_id ) {
			return new \WP_Error( 'wpxa_missing_client_id', __( 'Set a Client ID before connecting.', 'radiancelux-article-publisher-for-x' ) );
		}

		$query = array(
			'response_type'         => 'code',
			'client_id'             => $client_id,
			'redirect_uri'          => self::redirect_uri(),
			'scope'                 => self::SCOPES,
			'state'                 => $state,
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
		);

		return self::AUTHORIZE_URL . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Start OAuth: store verifier/state, redirect to X.
	 */
	public function handle_connect(): void {
		$this->assert_manage_options( self::ACTION_CONNECT );

		$user_id = get_current_user_id();
		$state   = bin2hex( random_bytes( 16 ) );
		$verifier = self::generate_code_verifier();
		$challenge = self::code_challenge( $verifier );

		set_transient(
			$this->pending_key( $user_id ),
			array(
				'state'         => $state,
				'code_verifier' => $verifier,
			),
			10 * MINUTE_IN_SECONDS
		);

		$url = $this->build_authorize_url( $state, $challenge );
		if ( is_wp_error( $url ) ) {
			$this->redirect_settings( 'error', $url->get_error_message() );
		}

		// External IdP — wp_safe_redirect would block x.com.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Clear tokens.
	 */
	public function handle_disconnect(): void {
		$this->assert_manage_options( self::ACTION_DISCONNECT );
		$this->tokens->clear();
		$this->redirect_settings( 'disconnected' );
	}

	/**
	 * Exchange authorization code for tokens.
	 */
	public function handle_callback(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect X.', 'radiancelux-article-publisher-for-x' ), 403 );
		}

		$user_id = get_current_user_id();
		$pending = get_transient( $this->pending_key( $user_id ) );
		delete_transient( $this->pending_key( $user_id ) );

		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $error ) {
			$desc = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : $error; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->redirect_settings( 'error', $desc );
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! is_array( $pending ) || empty( $pending['state'] ) || ! hash_equals( (string) $pending['state'], $state ) ) {
			$this->redirect_settings( 'error', __( 'Invalid OAuth state. Please try connecting again.', 'radiancelux-article-publisher-for-x' ) );
		}

		if ( '' === $code || empty( $pending['code_verifier'] ) ) {
			$this->redirect_settings( 'error', __( 'Missing authorization code.', 'radiancelux-article-publisher-for-x' ) );
		}

		$result = $this->exchange_code( $code, (string) $pending['code_verifier'] );
		if ( is_wp_error( $result ) ) {
			$this->redirect_settings( 'error', $result->get_error_message() );
		}

		$this->tokens->save_from_token_response( $result );

		$client = $this->make_client();
		$me     = $client->me();
		if ( ! is_wp_error( $me ) && isset( $me['data']['id'], $me['data']['username'] ) ) {
			$this->tokens->save(
				array(
					'user_id'  => (string) $me['data']['id'],
					'username' => (string) $me['data']['username'],
				)
			);
		}

		$this->redirect_settings( 'connected' );
	}

	/**
	 * Test connection via GET /2/users/me.
	 */
	public function handle_test(): void {
		$this->assert_manage_options( self::ACTION_TEST );

		$client = $this->make_client();
		$me     = $client->me();
		if ( is_wp_error( $me ) ) {
			$this->redirect_settings( 'error', $me->get_error_message() );
		}

		$username = isset( $me['data']['username'] ) ? (string) $me['data']['username'] : '';
		if ( '' !== $username ) {
			$this->tokens->save(
				array(
					'user_id'  => isset( $me['data']['id'] ) ? (string) $me['data']['id'] : '',
					'username' => $username,
				)
			);
		}

		$this->redirect_settings( 'tested', $username );
	}

	/**
	 * Exchange an authorization code at the token endpoint.
	 *
	 * @param string $code          Authorization code.
	 * @param string $code_verifier PKCE verifier.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function exchange_code( string $code, string $code_verifier ) {
		$settings = $this->settings->get();
		$body     = array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => self::redirect_uri(),
			'code_verifier' => $code_verifier,
		);

		return $this->request_token( $body, $settings );
	}

	/**
	 * Refresh the access token when near expiry.
	 *
	 * Uses a short transient lock so concurrent requests re-read a freshly
	 * rotated token instead of racing and invalidating each other. Stored
	 * tokens are cleared only when X explicitly rejects the refresh token.
	 *
	 * @return true|\WP_Error
	 */
	public function ensure_fresh_access_token() {
		$tokens = $this->tokens->get();
		if ( '' === $tokens['access_token'] ) {
			return new \WP_Error( 'wpxa_not_connected', __( 'Not connected to X.', 'radiancelux-article-publisher-for-x' ) );
		}

		if ( $tokens['expires_at'] - 60 > time() ) {
			return true;
		}

		$owns_lock = $this->acquire_refresh_lock();
		if ( ! $owns_lock ) {
			// Another request is refreshing — wait briefly, then use rotated tokens.
			$this->wait_for_refresh_lock();
			$tokens = $this->tokens->get();
			if ( '' !== $tokens['access_token'] && $tokens['expires_at'] - 60 > time() ) {
				return true;
			}
			$owns_lock = $this->acquire_refresh_lock();
			if ( ! $owns_lock ) {
				return new \WP_Error(
					'wpxa_refresh_busy',
					__( 'Token refresh is already in progress. Please try again.', 'radiancelux-article-publisher-for-x' )
				);
			}
		}

		try {
			// Re-read after acquiring the lock in case a peer finished first.
			$tokens = $this->tokens->get();
			if ( '' === $tokens['access_token'] ) {
				return new \WP_Error( 'wpxa_not_connected', __( 'Not connected to X.', 'radiancelux-article-publisher-for-x' ) );
			}
			if ( $tokens['expires_at'] - 60 > time() ) {
				return true;
			}

			if ( '' === $tokens['refresh_token'] ) {
				$this->tokens->clear();
				$this->queue_token_expired_notice(
					__( 'Your X OAuth token has expired and no refresh token is available. Reconnect under X Articles.', 'radiancelux-article-publisher-for-x' )
				);
				return new \WP_Error( 'wpxa_refresh_missing', __( 'Refresh token missing. Please reconnect.', 'radiancelux-article-publisher-for-x' ) );
			}

			$settings = $this->settings->get();
			$body     = array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $tokens['refresh_token'],
			);

			$result = $this->request_token( $body, $settings );
			if ( is_wp_error( $result ) ) {
				if ( $this->is_refresh_token_rejected( $result ) ) {
					$this->tokens->clear();
					$this->queue_token_expired_notice(
						__( 'Your X OAuth token could not be refreshed and has expired. Reconnect under X Articles.', 'radiancelux-article-publisher-for-x' )
					);
				}
				return $result;
			}

			$this->tokens->save_from_token_response( $result );
			return true;
		} finally {
			$this->release_refresh_lock();
		}
	}

	/**
	 * Acquire a short-lived refresh lock.
	 */
	private function acquire_refresh_lock(): bool {
		if ( false !== get_transient( self::REFRESH_LOCK_KEY ) ) {
			return false;
		}
		return (bool) set_transient( self::REFRESH_LOCK_KEY, 1, 15 );
	}

	/**
	 * Release the refresh lock.
	 */
	private function release_refresh_lock(): void {
		delete_transient( self::REFRESH_LOCK_KEY );
	}

	/**
	 * Briefly wait for a peer refresh to finish.
	 */
	private function wait_for_refresh_lock(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			if ( false === get_transient( self::REFRESH_LOCK_KEY ) ) {
				return;
			}
			usleep( 200000 ); // 200ms.
		}
	}

	/**
	 * Whether X explicitly rejected the refresh token (vs transient failure).
	 *
	 * @param \WP_Error $error Token request error.
	 */
	private function is_refresh_token_rejected( \WP_Error $error ): bool {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) ) {
			return false;
		}

		$oauth_error = isset( $data['oauth_error'] ) ? (string) $data['oauth_error'] : '';
		if ( 'invalid_grant' === $oauth_error ) {
			return true;
		}

		$status = isset( $data['status'] ) ? (int) $data['status'] : 0;
		return in_array( $status, array( 400, 401 ), true );
	}

	/**
	 * Queue a dismissible admin notice for expired / failed OAuth tokens.
	 *
	 * @param string $message Notice text.
	 */
	private function queue_token_expired_notice( string $message ): void {
		set_transient(
			'wpxa_admin_notice_' . get_current_user_id(),
			array(
				'type'    => 'error',
				'message' => $message,
			),
			HOUR_IN_SECONDS
		);
	}

	/**
	 * Show flash notices after redirects.
	 */
	public function render_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$key    = 'wpxa_admin_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
			delete_transient( $key );
			$class = ( 'error' === ( $notice['type'] ?? '' ) ) ? 'notice-error' : 'notice-success';
			printf(
				'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $class ),
				esc_html( (string) $notice['message'] )
			);
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'toplevel_page_wpxa-settings' !== $screen->id ) {
			return;
		}

		$status = isset( $_GET['wpxa_status'] ) ? sanitize_key( wp_unslash( $_GET['wpxa_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$detail = isset( $_GET['wpxa_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['wpxa_detail'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'connected'    => __( 'Connected to X successfully.', 'radiancelux-article-publisher-for-x' ),
			'disconnected' => __( 'Disconnected from X.', 'radiancelux-article-publisher-for-x' ),
			'tested'       => '' !== $detail
				? sprintf(
					/* translators: %s: X username */
					__( 'Connection OK. Signed in as @%s.', 'radiancelux-article-publisher-for-x' ),
					$detail
				)
				: __( 'Connection OK.', 'radiancelux-article-publisher-for-x' ),
			'error'        => '' !== $detail ? $detail : __( 'Something went wrong.', 'radiancelux-article-publisher-for-x' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = ( 'error' === $status ) ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $status ] )
		);
	}

	/**
	 * POST to the token endpoint.
	 *
	 * @param array<string,string> $body     Form body.
	 * @param array<string,mixed>  $settings Plugin settings.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function request_token( array $body, array $settings ) {
		$client_id     = (string) ( $settings['client_id'] ?? '' );
		$client_secret = (string) ( $settings['client_secret'] ?? '' );
		$headers       = array(
			'Content-Type' => 'application/x-www-form-urlencoded',
			'Accept'       => 'application/json',
		);

		if ( '' !== $client_secret ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $client_id . ':' . $client_secret );
		} else {
			$body['client_id'] = $client_id;
		}

		$transport = new Wp_Http_Transport();
		$response  = $transport->request(
			'POST',
			self::TOKEN_URL,
			$headers,
			http_build_query( $body, '', '&' )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) ( $response['status'] ?? 0 );
		$data = json_decode( (string) ( $response['body'] ?? '' ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'wpxa_token_parse', __( 'Could not parse token response.', 'radiancelux-article-publisher-for-x' ) );
		}

		if ( $code < 200 || $code >= 300 || empty( $data['access_token'] ) ) {
			$oauth_error = isset( $data['error'] ) ? (string) $data['error'] : '';
			$detail      = isset( $data['error_description'] )
				? (string) $data['error_description']
				: ( '' !== $oauth_error ? $oauth_error : __( 'Token request failed.', 'radiancelux-article-publisher-for-x' ) );
			return new \WP_Error(
				'wpxa_token_http',
				$detail,
				array(
					'status'      => $code,
					'oauth_error' => $oauth_error,
				)
			);
		}

		return $data;
	}

	/**
	 * Build an authenticated API client.
	 */
	private function make_client(): Client {
		return new Client(
			new Wp_Http_Transport(),
			$this->tokens,
			$this,
			$this->settings
		);
	}

	/**
	 * Capability + nonce gate for admin-post actions.
	 *
	 * @param string $action Action name / nonce action.
	 */
	private function assert_manage_options( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage RadianceLux Article Publisher for X.', 'radiancelux-article-publisher-for-x' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Transient key for pending PKCE state.
	 *
	 * @param int $user_id User ID.
	 */
	private function pending_key( int $user_id ): string {
		return 'wpxa_oauth_pending_' . $user_id;
	}

	/**
	 * Redirect back to settings with a status flash.
	 *
	 * @param string $status Status key.
	 * @param string $detail Optional detail.
	 */
	private function redirect_settings( string $status, string $detail = '' ): void {
		$url = Settings::settings_url(
			array_filter(
				array(
					'wpxa_status' => $status,
					'wpxa_detail' => $detail,
				)
			)
		);
		wp_safe_redirect( $url );
		exit;
	}
}
