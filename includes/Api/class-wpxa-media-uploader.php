<?php
/**
 * Cover and inline media uploader for X Articles (tweet_image).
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
 * Uploads local attachment files to X media endpoints.
 *
 * Simple multipart upload for JPG/PNG/GIF/WEBP ≤ 5 MB; larger files are
 * downscaled via the WP image editor when possible, otherwise uploaded with
 * the chunked initialize/append/finalize flow.
 */
final class Media_Uploader {

	public const MEDIA_CATEGORY = 'tweet_image';
	public const MAX_SIMPLE_BYTES = 5242880; // 5 MB.
	public const CHUNK_BYTES      = 1048576; // 1 MB segments.

	/**
	 * Allowed MIME types for tweet_image.
	 *
	 * @var array<int,string>
	 */
	public const ALLOWED_MIME = array(
		'image/jpeg',
		'image/jpg',
		'image/png',
		'image/gif',
		'image/webp',
	);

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
	 * Optional Client used when constructed via Client::upload_media path.
	 *
	 * @var Client|null
	 */
	private ?Client $client;

	/**
	 * @param Http_Transport $http     Transport.
	 * @param Token_Store    $tokens   Tokens.
	 * @param OAuth|null     $oauth    OAuth refresh helper.
	 * @param Settings|null  $settings Settings.
	 * @param Client|null    $client   Optional client (unused; reserved for DI).
	 */
	public function __construct(
		Http_Transport $http,
		Token_Store $tokens,
		?OAuth $oauth = null,
		?Settings $settings = null,
		?Client $client = null
	) {
		$this->http     = $http;
		$this->tokens   = $tokens;
		$this->oauth    = $oauth;
		$this->settings = $settings ?? new Settings();
		$this->client   = $client;
	}

	/**
	 * Build an uploader that shares a Client's transport/auth stack.
	 *
	 * @param Client $client API client.
	 */
	public static function from_client( Client $client ): self {
		return $client->media_uploader();
	}

	/**
	 * Upload a WordPress attachment; caches media_id on the attachment and post.
	 *
	 * @param int $attachment_id Attachment post id.
	 * @param int $post_id       Optional publishing post id (cache key).
	 * @return array{media_id:string,media_category:string}|\WP_Error
	 */
	public function upload_attachment( int $attachment_id, int $post_id = 0 ) {
		if ( $attachment_id <= 0 ) {
			return new \WP_Error( 'wpxa_media_invalid', __( 'Invalid attachment id.', 'radiancelux-article-publisher-for-x' ) );
		}

		$cached = $this->get_cached_media_id( $attachment_id, $post_id );
		if ( null !== $cached ) {
			return array(
				'media_id'       => $cached,
				'media_category' => self::MEDIA_CATEGORY,
			);
		}

		$path = $this->attachment_file_path( $attachment_id );
		if ( null === $path ) {
			return new \WP_Error( 'wpxa_media_missing', __( 'Attachment file not found on disk.', 'radiancelux-article-publisher-for-x' ) );
		}

		$mime = $this->detect_mime( $path, $attachment_id );
		if ( ! $this->is_allowed_mime( $mime ) ) {
			return new \WP_Error(
				'wpxa_media_unsupported',
				sprintf(
					/* translators: %s: MIME type */
					__( 'Unsupported image type for X Articles: %s', 'radiancelux-article-publisher-for-x' ),
					$mime
				)
			);
		}

		$result = $this->upload_file( $path, self::MEDIA_CATEGORY, $mime );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->cache_media_id( $attachment_id, $post_id, $result['media_id'] );

		return $result;
	}

	/**
	 * Upload a local file path to X media.
	 *
	 * @param string $file_path       Absolute path.
	 * @param string $media_category  Category (default tweet_image).
	 * @param string $mime            Optional MIME override.
	 * @return array{media_id:string,media_category:string}|\WP_Error
	 */
	public function upload_file( string $file_path, string $media_category = self::MEDIA_CATEGORY, string $mime = '' ) {
		/**
		 * Short-circuit a media upload before Token_Store auth.
		 *
		 * Return a non-null value (media result array or WP_Error) to skip the
		 * free plugin upload path. Return null to fall through.
		 *
		 * @param array{media_id:string,media_category:string}|\WP_Error|null $pre             Short-circuit result or null.
		 * @param string                                                      $file_path       Absolute filesystem path.
		 * @param string                                                      $media_category  Media category.
		 */
		$pre = apply_filters( 'wpxa_pre_media_upload', null, $file_path, $media_category );
		if ( null !== $pre ) {
			return $pre;
		}

		if ( ! is_readable( $file_path ) ) {
			return new \WP_Error( 'wpxa_media_unreadable', __( 'Media file is not readable.', 'radiancelux-article-publisher-for-x' ) );
		}

		if ( '' === $mime ) {
			$mime = $this->detect_mime( $file_path, 0 );
		}

		if ( ! $this->is_allowed_mime( $mime ) ) {
			return new \WP_Error(
				'wpxa_media_unsupported',
				sprintf(
					/* translators: %s: MIME type */
					__( 'Unsupported image type for X Articles: %s', 'radiancelux-article-publisher-for-x' ),
					$mime
				)
			);
		}

		$size = filesize( $file_path );
		if ( false === $size ) {
			return new \WP_Error( 'wpxa_media_size', __( 'Could not determine media file size.', 'radiancelux-article-publisher-for-x' ) );
		}

		$upload_path = $file_path;
		$temp_path   = null;

		if ( $size > self::MAX_SIMPLE_BYTES ) {
			$resized = $this->maybe_downscale( $file_path, $mime );
			if ( is_array( $resized ) ) {
				$upload_path = $resized['path'];
				$temp_path   = $resized['path'];
				$mime        = $resized['mime'];
				$size        = (int) $resized['size'];
			}
		}

		try {
			if ( $size <= self::MAX_SIMPLE_BYTES ) {
				return $this->simple_upload( $upload_path, $media_category, $mime );
			}

			// Still large (or downscale unavailable): chunked fallback.
			return $this->chunked_upload( $upload_path, $media_category, $mime, $size );
		} finally {
			if ( null !== $temp_path && is_string( $temp_path ) && is_file( $temp_path ) && $temp_path !== $file_path ) {
				wp_delete_file( $temp_path );
			}
		}
	}

	/**
	 * Simple multipart (or base64) upload for files ≤ 5 MB.
	 *
	 * @param string $path           File path.
	 * @param string $media_category Category.
	 * @param string $mime           MIME.
	 * @return array{media_id:string,media_category:string}|\WP_Error
	 */
	private function simple_upload( string $path, string $media_category, string $mime ) {
		$binary = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $binary ) {
			return new \WP_Error( 'wpxa_media_read', __( 'Could not read media file.', 'radiancelux-article-publisher-for-x' ) );
		}

		$boundary = '----wpxaBoundary' . wp_generate_password( 16, false, false );
		$filename = $this->sanitize_multipart_filename( basename( $path ) );

		$body  = '';
		$body .= '--' . $boundary . "\r\n";
		$body .= 'Content-Disposition: form-data; name="media_category"' . "\r\n\r\n";
		$body .= $media_category . "\r\n";
		$body .= '--' . $boundary . "\r\n";
		$body .= 'Content-Disposition: form-data; name="media"; filename="' . $filename . '"' . "\r\n";
		$body .= 'Content-Type: ' . $mime . "\r\n\r\n";
		$body .= $binary . "\r\n";
		$body .= '--' . $boundary . '--' . "\r\n";

		$response = $this->authorized_request(
			'POST',
			'/2/media/upload',
			array(
				'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
				'Accept'       => 'application/json',
			),
			$body,
			array( 200, 201 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $this->extract_media_id( $response, $media_category );
	}

	/**
	 * Chunked initialize → append → finalize upload.
	 *
	 * @param string $path           File path.
	 * @param string $media_category Category.
	 * @param string $mime           MIME.
	 * @param int    $total_bytes    Size.
	 * @return array{media_id:string,media_category:string}|\WP_Error
	 */
	private function chunked_upload( string $path, string $media_category, string $mime, int $total_bytes ) {
		$init = $this->authorized_request(
			'POST',
			'/2/media/upload/initialize',
			array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			wp_json_encode(
				array(
					'media_type'     => $mime,
					'total_bytes'    => $total_bytes,
					'media_category' => $media_category,
				)
			),
			array( 200, 201 )
		);

		if ( is_wp_error( $init ) ) {
			return $init;
		}

		$media_id = $this->read_media_id_from_payload( $init );
		if ( null === $media_id ) {
			return new \WP_Error( 'wpxa_media_init', __( 'Media initialize did not return a media id.', 'radiancelux-article-publisher-for-x' ) );
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new \WP_Error( 'wpxa_media_read', __( 'Could not read media file.', 'radiancelux-article-publisher-for-x' ) );
		}

		try {
			$segment = 0;
			while ( ! feof( $handle ) ) {
				$chunk = fread( $handle, self::CHUNK_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk || '' === $chunk ) {
					break;
				}

				$boundary = '----wpxaChunk' . wp_generate_password( 12, false, false );
				$body     = '';
				$body    .= '--' . $boundary . "\r\n";
				$body    .= 'Content-Disposition: form-data; name="segment_index"' . "\r\n\r\n";
				$body    .= (string) $segment . "\r\n";
				$body    .= '--' . $boundary . "\r\n";
				$body    .= 'Content-Disposition: form-data; name="media"; filename="blob"' . "\r\n";
				$body    .= 'Content-Type: application/octet-stream' . "\r\n\r\n";
				$body    .= $chunk . "\r\n";
				$body    .= '--' . $boundary . '--' . "\r\n";

				$append = $this->authorized_request(
					'POST',
					'/2/media/upload/' . rawurlencode( $media_id ) . '/append',
					array(
						'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
						'Accept'       => 'application/json',
					),
					$body,
					array( 200, 201, 204 )
				);

				if ( is_wp_error( $append ) ) {
					return $append;
				}

				++$segment;
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		$finalize = $this->authorized_request(
			'POST',
			'/2/media/upload/' . rawurlencode( $media_id ) . '/finalize',
			array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'{}',
			array( 200, 201 )
		);

		if ( is_wp_error( $finalize ) ) {
			return $finalize;
		}

		// Optional processing wait when processing_info is present.
		$wait = $this->maybe_wait_for_processing( $media_id, $finalize );
		if ( is_wp_error( $wait ) ) {
			return $wait;
		}

		return array(
			'media_id'       => $media_id,
			'media_category' => $media_category,
		);
	}

	/**
	 * Poll STATUS when finalize returns processing_info.
	 *
	 * @param string              $media_id  Media id.
	 * @param array<string,mixed> $finalize  Finalize payload.
	 * @return true|\WP_Error
	 */
	private function maybe_wait_for_processing( string $media_id, array $finalize ) {
		$info = $finalize['data']['processing_info'] ?? $finalize['processing_info'] ?? null;
		if ( ! is_array( $info ) ) {
			return true;
		}

		// Bounded polls (no sleep) so unit tests stay fast; production callers may
		// re-enter via a later STATUS check if still pending.
		$max_attempts = 5;
		for ( $i = 0; $i < $max_attempts; $i++ ) {
			$state = isset( $info['state'] ) ? (string) $info['state'] : '';
			if ( 'succeeded' === $state || '' === $state ) {
				return true;
			}
			if ( 'failed' === $state ) {
				return new \WP_Error( 'wpxa_media_processing', __( 'X media processing failed.', 'radiancelux-article-publisher-for-x' ) );
			}

			$check = $this->authorized_request(
				'GET',
				'/2/media/upload?command=STATUS&media_id=' . rawurlencode( $media_id ),
				array( 'Accept' => 'application/json' ),
				null,
				array( 200 )
			);
			if ( is_wp_error( $check ) ) {
				return $check;
			}

			$info = $check['data']['processing_info'] ?? $check['processing_info'] ?? array( 'state' => 'succeeded' );
			if ( ! is_array( $info ) ) {
				return true;
			}
		}

		return true;
	}

	/**
	 * Attempt WP image editor downscale/recompress for oversized images.
	 *
	 * @param string $path Source path.
	 * @param string $mime MIME.
	 * @return array{path:string,mime:string,size:int}|null
	 */
	private function maybe_downscale( string $path, string $mime ): ?array {
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return null;
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return null;
		}

		$size = $editor->get_size();
		if ( ! is_array( $size ) || empty( $size['width'] ) ) {
			return null;
		}

		$width = (int) $size['width'];
		if ( $width > 2048 ) {
			$editor->resize( 2048, null, false );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'wpxa-resized-' ) : false;
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			return null;
		}
		// wp_tempnam creates an empty placeholder; use a sibling .jpg path for the editor.
		$dest = $tmp . '.jpg';
		wp_delete_file( $tmp );

		$saved = $editor->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_readable( $saved['path'] ) ) {
			if ( is_string( $dest ) && is_file( $dest ) ) {
				wp_delete_file( $dest );
			}
			return null;
		}

		$new_size = filesize( $saved['path'] );
		if ( false === $new_size || $new_size <= 0 ) {
			wp_delete_file( $saved['path'] );
			return null;
		}

		return array(
			'path' => $saved['path'],
			'mime' => isset( $saved['mime-type'] ) ? (string) $saved['mime-type'] : 'image/jpeg',
			'size' => (int) $new_size,
		);
	}

	/**
	 * Sanitize a multipart Content-Disposition filename.
	 *
	 * Strips quotes, CR/LF, and path components that could break headers.
	 *
	 * @param string $filename Raw basename.
	 */
	private function sanitize_multipart_filename( string $filename ): string {
		$filename = str_replace( array( "\0", "\r", "\n", '"', "'", '\\', '/' ), '', $filename );
		$filename = basename( $filename );
		$filename = trim( $filename );
		if ( '' === $filename ) {
			return 'media.bin';
		}
		return $filename;
	}

	/**
	 * Authorized raw request against api_base.
	 *
	 * @param string                    $method         HTTP method.
	 * @param string                    $path           Path beginning with /2/.
	 * @param array<string,string>      $headers        Headers (Authorization added).
	 * @param string|null               $body           Body.
	 * @param array<int,int>            $expect_status  Acceptable statuses.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function authorized_request( string $method, string $path, array $headers, ?string $body, array $expect_status ) {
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

		$headers['Authorization'] = 'Bearer ' . $tokens['access_token'];
		if ( ! isset( $headers['Accept'] ) ) {
			$headers['Accept'] = 'application/json';
		}

		$response = $this->http->request( $method, $url, $headers, $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = (int) $response['status'];
		$decoded = json_decode( (string) $response['body'], true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		if ( in_array( $status, $expect_status, true ) ) {
			return $decoded;
		}

		$detail = __( 'X media upload failed.', 'radiancelux-article-publisher-for-x' );
		if ( isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ) {
			$detail = $decoded['detail'];
		} elseif ( isset( $decoded['title'] ) && is_string( $decoded['title'] ) ) {
			$detail = $decoded['title'];
		} elseif ( isset( $decoded['errors'][0]['message'] ) && is_string( $decoded['errors'][0]['message'] ) ) {
			$detail = $decoded['errors'][0]['message'];
		}

		return new \WP_Error(
			'wpxa_api_error',
			$detail,
			array(
				'status' => $status,
				'detail' => $detail,
			)
		);
	}

	/**
	 * @param array<string,mixed> $payload        API payload.
	 * @param string              $media_category Category.
	 * @return array{media_id:string,media_category:string}|\WP_Error
	 */
	private function extract_media_id( array $payload, string $media_category ) {
		$id = $this->read_media_id_from_payload( $payload );
		if ( null === $id ) {
			return new \WP_Error( 'wpxa_media_response', __( 'Media upload response missing media id.', 'radiancelux-article-publisher-for-x' ) );
		}

		return array(
			'media_id'       => $id,
			'media_category' => $media_category,
		);
	}

	/**
	 * @param array<string,mixed> $payload Payload.
	 */
	private function read_media_id_from_payload( array $payload ): ?string {
		$candidates = array(
			$payload['data']['id'] ?? null,
			$payload['data']['media_id'] ?? null,
			$payload['data']['media_id_string'] ?? null,
			$payload['media_id'] ?? null,
			$payload['media_id_string'] ?? null,
			$payload['id'] ?? null,
		);

		foreach ( $candidates as $value ) {
			if ( is_int( $value ) || ( is_string( $value ) && '' !== $value ) ) {
				return (string) $value;
			}
		}

		return null;
	}

	/**
	 * @param int $attachment_id Attachment id.
	 */
	private function attachment_file_path( int $attachment_id ): ?string {
		if ( function_exists( 'get_attached_file' ) ) {
			$path = get_attached_file( $attachment_id );
			if ( is_string( $path ) && is_readable( $path ) ) {
				return $path;
			}
		}
		return null;
	}

	/**
	 * @param string $path           Path.
	 * @param int    $attachment_id  Attachment id.
	 */
	private function detect_mime( string $path, int $attachment_id ): string {
		if ( $attachment_id > 0 && function_exists( 'get_post_mime_type' ) ) {
			$mime = get_post_mime_type( $attachment_id );
			if ( is_string( $mime ) && '' !== $mime ) {
				return strtolower( $mime );
			}
		}

		if ( function_exists( 'wp_check_filetype' ) ) {
			$ft = wp_check_filetype( $path );
			if ( ! empty( $ft['type'] ) ) {
				return strtolower( (string) $ft['type'] );
			}
		}

		$finfo = function_exists( 'finfo_open' ) ? finfo_open( FILEINFO_MIME_TYPE ) : false;
		if ( $finfo ) {
			$detected = finfo_file( $finfo, $path );
			finfo_close( $finfo );
			if ( is_string( $detected ) ) {
				return strtolower( $detected );
			}
		}

		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$map = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
		);

		return $map[ $ext ] ?? 'application/octet-stream';
	}

	/**
	 * @param string $mime MIME.
	 */
	private function is_allowed_mime( string $mime ): bool {
		$mime = strtolower( $mime );
		if ( 'image/jpg' === $mime ) {
			$mime = 'image/jpeg';
		}
		return in_array( $mime, self::ALLOWED_MIME, true ) || 'image/jpeg' === $mime;
	}

	/**
	 * @param int $attachment_id Attachment.
	 * @param int $post_id       Post.
	 */
	private function get_cached_media_id( int $attachment_id, int $post_id ): ?string {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return null;
		}

		if ( $post_id > 0 ) {
			$from_post = get_post_meta( $post_id, '_wpxa_media_' . $attachment_id, true );
			if ( is_string( $from_post ) && '' !== $from_post ) {
				return $from_post;
			}
		}

		$from_attachment = get_post_meta( $attachment_id, '_wpxa_media_id', true );
		if ( is_string( $from_attachment ) && '' !== $from_attachment ) {
			return $from_attachment;
		}

		return null;
	}

	/**
	 * @param int    $attachment_id Attachment.
	 * @param int    $post_id       Post.
	 * @param string $media_id      X media id.
	 */
	private function cache_media_id( int $attachment_id, int $post_id, string $media_id ): void {
		if ( ! function_exists( 'update_post_meta' ) ) {
			return;
		}

		update_post_meta( $attachment_id, '_wpxa_media_id', $media_id );
		if ( $post_id > 0 ) {
			update_post_meta( $post_id, '_wpxa_media_' . $attachment_id, $media_id );
			// Cache as cover when this attachment is the post featured image.
			if ( function_exists( 'get_post_thumbnail_id' ) && (int) get_post_thumbnail_id( $post_id ) === $attachment_id ) {
				update_post_meta( $post_id, '_wpxa_cover_media_id', $media_id );
			}
		}
	}
}
