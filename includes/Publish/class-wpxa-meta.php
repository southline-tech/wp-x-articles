<?php
/**
 * Post meta keys and registration for X Articles publishing state.
 *
 * @package WPXA
 */

namespace WPXA\Publish;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta key constants and register_post_meta helpers.
 */
final class Meta {

	public const MODE            = '_wpxa_mode';
	public const TITLE           = '_wpxa_title';
	public const ARTICLE_ID      = '_wpxa_article_id';
	public const POST_ID         = '_wpxa_post_id';
	public const ARTICLE_URL     = '_wpxa_article_url';
	public const PUBLISHED_AT    = '_wpxa_published_at';
	public const STATUS          = '_wpxa_status';
	public const LAST_ERROR      = '_wpxa_last_error';
	public const LAST_NOTICES    = '_wpxa_last_notices';
	public const LOCK            = '_wpxa_lock';
	public const TEASER_POST_ID  = '_wpxa_teaser_post_id';
	public const TEASER_URL      = '_wpxa_teaser_url';
	public const COVER_MEDIA_ID  = '_wpxa_cover_media_id';

	public const STATUS_DRAFT_CREATED = 'draft_created';
	public const STATUS_PUBLISHED     = 'published';
	public const STATUS_FAILED        = 'failed';
	public const STATUS_SKIPPED       = 'skipped';

	public const MODES = array( '', 'publish', 'draft', 'skip' );

	/**
	 * Register post meta for enabled (and potentially enabled) public types.
	 */
	public static function register(): void {
		$types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( (array) $types as $type ) {
			self::register_for_type( (string) $type );
		}
	}

	/**
	 * Register meta for one post type.
	 *
	 * @param string $post_type Post type.
	 */
	public static function register_for_type( string $post_type ): void {
		$editable = array(
			self::MODE  => array(
				'type'              => 'string',
				'description'       => 'Per-post X Articles mode override.',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_mode' ),
				'show_in_rest'      => true,
				'auth_callback'     => array( __CLASS__, 'auth_edit_post' ),
			),
			self::TITLE => array(
				'type'              => 'string',
				'description'       => 'Custom X Article title.',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'auth_callback'     => array( __CLASS__, 'auth_edit_post' ),
			),
		);

		$readonly = array(
			self::ARTICLE_ID     => 'string',
			self::POST_ID        => 'string',
			self::ARTICLE_URL    => 'string',
			self::PUBLISHED_AT   => 'string',
			self::STATUS         => 'string',
			self::LAST_ERROR     => 'string',
			self::LAST_NOTICES   => 'string',
			self::TEASER_POST_ID => 'string',
			self::TEASER_URL     => 'string',
			self::COVER_MEDIA_ID => 'string',
		);

		foreach ( $editable as $key => $args ) {
			register_post_meta( $post_type, $key, $args );
		}

		foreach ( $readonly as $key => $type ) {
			register_post_meta(
				$post_type,
				$key,
				array(
					'type'          => $type,
					'single'        => true,
					'default'       => '',
					'show_in_rest'  => true,
					'auth_callback' => array( __CLASS__, 'auth_read_only' ),
				)
			);
		}
	}

	/**
	 * Sanitize per-post mode.
	 *
	 * @param mixed $value Raw.
	 */
	public static function sanitize_mode( $value ): string {
		$mode = sanitize_key( (string) $value );
		return in_array( $mode, self::MODES, true ) ? $mode : '';
	}

	/**
	 * Auth: editors of the post may read/write editable meta.
	 *
	 * @param bool   $allowed  Default.
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post ID.
	 */
	public static function auth_edit_post( $allowed, $meta_key, $post_id ): bool {
		return current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * Auth: readable in REST for editors; never writable via REST.
	 *
	 * @param bool   $allowed  Default.
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post ID.
	 * @param int    $user_id  User.
	 * @param string $cap      Capability being checked (get_post_metadata vs update).
	 * @param array  $caps     Caps.
	 */
	public static function auth_read_only( $allowed, $meta_key, $post_id, $user_id = 0, $cap = '', $caps = array() ): bool {
		if ( 'update_post_meta' === $cap || 'delete_post_meta' === $cap || 'add_post_meta' === $cap ) {
			return false;
		}
		return current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * Read a string meta value.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 */
	public static function get( int $post_id, string $key ): string {
		$value = get_post_meta( $post_id, $key, true );
		return is_string( $value ) ? $value : ( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * Update string meta.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param string $value   Value.
	 */
	public static function set( int $post_id, string $key, string $value ): void {
		update_post_meta( $post_id, $key, $value );
	}

	/**
	 * Read sanitized non-fatal notices from the last publish/draft run.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public static function get_notices( int $post_id ): array {
		$raw = self::get( $post_id, self::LAST_NOTICES );
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded as $notice ) {
			if ( ! is_string( $notice ) ) {
				continue;
			}
			$clean = sanitize_text_field( $notice );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Persist sanitized non-fatal notices (JSON array string).
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $notices Notices.
	 */
	public static function set_notices( int $post_id, array $notices ): void {
		$clean = array();
		foreach ( $notices as $notice ) {
			if ( ! is_string( $notice ) ) {
				continue;
			}
			$notice = self::redact_secrets( $notice );
			$notice = sanitize_text_field( $notice );
			if ( '' !== $notice ) {
				$clean[] = $notice;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		self::set( $post_id, self::LAST_NOTICES, empty( $clean ) ? '' : (string) wp_json_encode( $clean ) );
	}

	/**
	 * Redact tokens/secrets from a message before logging or storing.
	 *
	 * @param string $message Raw message.
	 */
	public static function redact_secrets( string $message ): string {
		$message = preg_replace( '/Bearer\s+\S+/i', 'Bearer [redacted]', $message ) ?? $message;
		$message = preg_replace( '/(access_token|refresh_token|client_secret)=([^&\s]+)/i', '$1=[redacted]', $message ) ?? $message;
		$message = preg_replace( '/(Authorization:\s*)\S+/i', '$1[redacted]', $message ) ?? $message;
		return $message;
	}

	/**
	 * Clear draft linkage so a fresh X draft can be created.
	 *
	 * Only safe when status is draft_created (never clears a published article).
	 *
	 * @param int $post_id Post ID.
	 * @return bool True when draft meta was cleared.
	 */
	public static function clear_draft_link( int $post_id ): bool {
		$status = self::get( $post_id, self::STATUS );
		if ( self::STATUS_PUBLISHED === $status ) {
			return false;
		}
		if ( self::STATUS_DRAFT_CREATED !== $status ) {
			return false;
		}
		self::set( $post_id, self::ARTICLE_ID, '' );
		self::set( $post_id, self::ARTICLE_URL, '' );
		self::set( $post_id, self::POST_ID, '' );
		self::set( $post_id, self::COVER_MEDIA_ID, '' );
		self::set( $post_id, self::STATUS, '' );
		self::set( $post_id, self::LAST_ERROR, '' );
		self::set_notices( $post_id, array() );
		return true;
	}

	/**
	 * Build the compose/edit URL for an unpublished X Article draft.
	 *
	 * Unpublished drafts do not resolve at /i/article/{id}; editors must open
	 * https://x.com/compose/articles/edit/{article_id} instead.
	 *
	 * @param string $article_id Article id.
	 */
	public static function draft_url( string $article_id ): string {
		return self::article_url( $article_id, '', '', true );
	}

	/**
	 * Build article URL for an id.
	 *
	 * @param string $article_id Article id.
	 * @param string $seed_post  Optional seed post id.
	 * @param string $username   Optional @username without @.
	 * @param bool   $is_draft   When true, return the compose/edit URL for unpublished drafts.
	 */
	public static function article_url( string $article_id, string $seed_post = '', string $username = '', bool $is_draft = false ): string {
		if ( '' !== $article_id && preg_match( '/^[0-9]{1,19}$/', $article_id ) ) {
			if ( $is_draft ) {
				return 'https://x.com/compose/articles/edit/' . $article_id;
			}
			return 'https://x.com/i/article/' . $article_id;
		}
		if ( $is_draft ) {
			return '';
		}
		if ( '' !== $seed_post && '' !== $username ) {
			return 'https://x.com/' . rawurlencode( ltrim( $username, '@' ) ) . '/status/' . rawurlencode( $seed_post );
		}
		return '';
	}
}
