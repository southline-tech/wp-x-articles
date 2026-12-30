<?php
/**
 * Single-post X teaser (draft-first tweet) builder and poster.
 *
 * @package WPXA
 */

namespace WPXA\Publish;

use WPXA\Admin\Settings;
use WPXA\Api\Client;
use WPXA\Api\Media_Uploader;
use WPXA\Api\Wp_Http_Transport;
use WPXA\Auth\Accounts;
use WPXA\Auth\OAuth;
use WPXA\Auth\Token_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds weighted teaser text and posts via POST /2/tweets.
 */
final class Teaser {

	public const MAX_WEIGHTED_LENGTH = 280;
	public const URL_WEIGHT          = 23;

	/**
	 * API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Media uploader.
	 *
	 * @var Media_Uploader
	 */
	private Media_Uploader $media;

	/**
	 * Token store.
	 *
	 * @var Token_Store
	 */
	private Token_Store $tokens;

	/**
	 * @param Client|null         $client API client.
	 * @param Media_Uploader|null $media  Media uploader.
	 * @param Token_Store|null    $tokens Token store.
	 * @param Settings|null       $settings Settings (for default client).
	 */
	public function __construct(
		?Client $client = null,
		?Media_Uploader $media = null,
		?Token_Store $tokens = null,
		?Settings $settings = null
	) {
		$this->tokens = $tokens ?? new Token_Store();
		$settings     = $settings ?? new Settings();
		$this->client = $client ?? new Client( new Wp_Http_Transport(), $this->tokens, new OAuth(), $settings );
		$this->media  = $media ?? $this->client->media_uploader();
	}

	/**
	 * Weighted character length (t.co URL weighting).
	 *
	 * Each http(s) URL counts as {@see self::URL_WEIGHT} characters.
	 *
	 * @param string $text Raw teaser text.
	 */
	public static function weighted_length( string $text ): int {
		$weight = self::URL_WEIGHT;
		$replaced = preg_replace_callback(
			'#https?://[^\s<>"\']+#iu',
			static function () use ( $weight ) {
				return str_repeat( 'x', $weight );
			},
			$text
		);
		if ( ! is_string( $replaced ) ) {
			$replaced = $text;
		}

		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $replaced, 'UTF-8' );
		}

		return strlen( $replaced );
	}

	/**
	 * Truncate text so its weighted length does not exceed the limit.
	 *
	 * Prefers keeping the trailing URL intact when present.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Weighted limit.
	 */
	public static function truncate_weighted( string $text, int $limit = self::MAX_WEIGHTED_LENGTH ): string {
		if ( self::weighted_length( $text ) <= $limit ) {
			return $text;
		}

		$url = '';
		if ( preg_match( '#(https?://[^\s<>"\']+)$#iu', $text, $m ) ) {
			$url  = $m[1];
			$text = rtrim( substr( $text, 0, -strlen( $url ) ) );
		}

		$url_cost = '' !== $url ? self::URL_WEIGHT + 1 : 0; // +1 for separating newline/space.
		$budget   = max( 0, $limit - $url_cost );

		while ( '' !== $text && self::weighted_length( $text ) > $budget ) {
			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, max( 0, mb_strlen( $text, 'UTF-8' ) - 1 ), 'UTF-8' );
			} else {
				$text = substr( $text, 0, max( 0, strlen( $text ) - 1 ) );
			}
		}

		$text = rtrim( $text );
		if ( '' !== $url ) {
			$text = ( '' === $text ) ? $url : $text . "\n\n" . $url;
		}

		// Final safety trim if still over (e.g. URL alone exceeds limit).
		while ( self::weighted_length( $text ) > $limit && '' !== $text ) {
			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, max( 0, mb_strlen( $text, 'UTF-8' ) - 1 ), 'UTF-8' );
			} else {
				$text = substr( $text, 0, max( 0, strlen( $text ) - 1 ) );
			}
		}

		return rtrim( $text );
	}

	/**
	 * Build default teaser text: title + excerpt/first paragraph + link.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function build_default_text( \WP_Post $post ): string {
		$title   = trim( wp_strip_all_tags( (string) $post->post_title ) );
		$snippet = self::snippet_for_post( $post );
		$link    = self::link_for_post( $post );

		$parts = array();
		if ( '' !== $title ) {
			$parts[] = $title;
		}
		if ( '' !== $snippet ) {
			$parts[] = $snippet;
		}
		if ( '' !== $link ) {
			$parts[] = $link;
		}

		$text = implode( "\n\n", $parts );

		/**
		 * Filter the default / editable teaser text before display or post.
		 *
		 * @param string   $text Teaser text.
		 * @param \WP_Post $post Post.
		 */
		$text = (string) apply_filters( 'wpxa_teaser_text', $text, $post );

		return self::truncate_weighted( $text );
	}

	/**
	 * Prefer published X Article URL; otherwise the WordPress permalink.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function link_for_post( \WP_Post $post ): string {
		$article_url = Meta::get( (int) $post->ID, Meta::ARTICLE_URL );
		$status      = Meta::get( (int) $post->ID, Meta::STATUS );
		if ( '' !== $article_url && Meta::STATUS_PUBLISHED === $status ) {
			return $article_url;
		}
		if ( '' !== $article_url && 0 === strpos( $article_url, 'https://x.com/i/article/' ) ) {
			return $article_url;
		}

		$permalink = get_permalink( $post );
		return is_string( $permalink ) ? $permalink : '';
	}

	/**
	 * Excerpt or first paragraph of content.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function snippet_for_post( \WP_Post $post ): string {
		$excerpt = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}

		$content = (string) $post->post_content;
		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) && function_exists( 'parse_blocks' ) ) {
			foreach ( parse_blocks( $content ) as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$name = (string) ( $block['blockName'] ?? '' );
				$inner = (string) ( $block['innerHTML'] ?? '' );
				if ( 'core/paragraph' === $name || ( '' === $name && '' !== trim( wp_strip_all_tags( $inner ) ) ) ) {
					$text = trim( wp_strip_all_tags( $inner ) );
					if ( '' !== $text ) {
						return $text;
					}
				}
			}
		}

		// Classic / fallback: first non-empty paragraph after stripping tags.
		$plain = wp_strip_all_tags( $content, true );
		$plain = preg_replace( '/\s+/u', ' ', (string) $plain ) ?? '';
		$plain = trim( $plain );
		if ( '' === $plain ) {
			return '';
		}

		// Soft-cap the snippet so title + link usually fit under 280 weighted.
		if ( function_exists( 'mb_substr' ) && mb_strlen( $plain, 'UTF-8' ) > 180 ) {
			$plain = rtrim( mb_substr( $plain, 0, 177, 'UTF-8' ) ) . '…';
		} elseif ( strlen( $plain ) > 180 ) {
			$plain = rtrim( substr( $plain, 0, 177 ) ) . '…';
		}

		return $plain;
	}

	/**
	 * Web intent fallback URL (Open in X).
	 *
	 * @param string $text Teaser text.
	 */
	public static function web_intent_url( string $text ): string {
		return 'https://x.com/intent/post?text=' . rawurlencode( $text );
	}

	/**
	 * Preview payload for the editor UI.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function preview( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wpxa_teaser_missing_post', __( 'Post not found.', 'radiancelux-article-publisher-for-x' ), array( 'status' => 404 ) );
		}

		$text = self::build_default_text( $post );

		return array(
			'text'              => $text,
			'weighted_length'   => self::weighted_length( $text ),
			'max_length'        => self::MAX_WEIGHTED_LENGTH,
			'url_weight'        => self::URL_WEIGHT,
			'web_intent_url'    => self::web_intent_url( $text ),
			'has_featured_image'=> (int) get_post_thumbnail_id( $post_id ) > 0,
			'teaser_post_id'    => Meta::get( $post_id, Meta::TEASER_POST_ID ),
			'teaser_url'        => Meta::get( $post_id, Meta::TEASER_URL ),
			'already_posted'    => '' !== Meta::get( $post_id, Meta::TEASER_POST_ID ),
			'link'              => self::link_for_post( $post ),
		);
	}

	/**
	 * Post a teaser to X (draft-first: only when explicitly invoked).
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $text         Editable teaser text.
	 * @param bool   $attach_image Attach featured image when available.
	 * @param bool   $confirm      Required when a teaser was already posted.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function post( int $post_id, string $text, bool $attach_image = false, bool $confirm = false ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wpxa_teaser_missing_post', __( 'Post not found.', 'radiancelux-article-publisher-for-x' ), array( 'status' => 404 ) );
		}

		$existing_id = Meta::get( $post_id, Meta::TEASER_POST_ID );
		if ( '' !== $existing_id && ! $confirm ) {
			return new \WP_Error(
				'wpxa_teaser_already_posted',
				__( 'A teaser was already posted for this post. Confirm to post another.', 'radiancelux-article-publisher-for-x' ),
				array(
					'status'         => 409,
					'teaser_post_id' => $existing_id,
					'teaser_url'     => Meta::get( $post_id, Meta::TEASER_URL ),
					'requires_confirm' => true,
				)
			);
		}

		$text = sanitize_textarea_field( $text );
		$text = trim( $text );
		if ( '' === $text ) {
			$text = self::build_default_text( $post );
		} else {
			/**
			 * Filter teaser text immediately before posting.
			 *
			 * @param string   $text Teaser text.
			 * @param \WP_Post $post Post.
			 */
			$text = (string) apply_filters( 'wpxa_teaser_text', $text, $post );
		}

		if ( self::weighted_length( $text ) > self::MAX_WEIGHTED_LENGTH ) {
			return new \WP_Error(
				'wpxa_teaser_too_long',
				sprintf(
					/* translators: %d: max weighted character count */
					__( 'Teaser exceeds the %d character weighted limit.', 'radiancelux-article-publisher-for-x' ),
					self::MAX_WEIGHTED_LENGTH
				),
				array( 'status' => 400 )
			);
		}

		$account = Accounts::resolve(
			array(
				'post_id'   => $post_id,
				'operation' => 'teaser',
			)
		);
		if ( is_wp_error( $account ) ) {
			return $account;
		}

		$payload = array(
			'text' => $text,
		);

		if ( $attach_image ) {
			$media_id = $this->resolve_featured_media_id( $post_id );
			if ( is_wp_error( $media_id ) ) {
				return $media_id;
			}
			if ( null !== $media_id ) {
				$payload['media'] = array(
					'media_ids' => array( $media_id ),
				);
			}
		}

		$result = $this->client->create_tweet( $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$tweet_id = '';
		if ( isset( $result['data']['id'] ) && is_scalar( $result['data']['id'] ) ) {
			$tweet_id = (string) $result['data']['id'];
		}

		$username = (string) ( $account['username'] ?? $this->tokens->get()['username'] ?? '' );
		$teaser_url = '';
		if ( '' !== $tweet_id ) {
			if ( '' !== $username ) {
				$teaser_url = 'https://x.com/' . rawurlencode( ltrim( $username, '@' ) ) . '/status/' . rawurlencode( $tweet_id );
			} else {
				$teaser_url = 'https://x.com/i/status/' . rawurlencode( $tweet_id );
			}
		}

		Meta::set( $post_id, Meta::TEASER_POST_ID, $tweet_id );
		Meta::set( $post_id, Meta::TEASER_URL, $teaser_url );

		$out = array(
			'ok'            => true,
			'teaser_post_id'=> $tweet_id,
			'teaser_url'    => $teaser_url,
			'text'          => $text,
			'weighted_length' => self::weighted_length( $text ),
			'web_intent_url'=> self::web_intent_url( $text ),
			'message'       => __( 'Teaser posted to X.', 'radiancelux-article-publisher-for-x' ),
		);

		/**
		 * Fires after a teaser was successfully posted to X.
		 *
		 * @param int               $post_id WP post ID.
		 * @param array<string,mixed> $result Result payload.
		 */
		do_action( 'wpxa_after_teaser_posted', $post_id, $out );

		return $out;
	}

	/**
	 * Resolve X media id for the featured image, reusing cached cover media when present.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null|\WP_Error Media id, null when no featured image, or error.
	 */
	private function resolve_featured_media_id( int $post_id ) {
		$cached = Meta::get( $post_id, Meta::COVER_MEDIA_ID );
		if ( '' !== $cached ) {
			return $cached;
		}

		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$from_post = get_post_meta( $post_id, '_wpxa_media_' . $attachment_id, true );
		if ( is_string( $from_post ) && '' !== $from_post ) {
			Meta::set( $post_id, Meta::COVER_MEDIA_ID, $from_post );
			return $from_post;
		}

		$uploaded = $this->media->upload_attachment( $attachment_id, $post_id );
		if ( is_wp_error( $uploaded ) ) {
			return $uploaded;
		}

		$media_id = (string) ( $uploaded['media_id'] ?? '' );
		if ( '' !== $media_id ) {
			Meta::set( $post_id, Meta::COVER_MEDIA_ID, $media_id );
		}

		return '' !== $media_id ? $media_id : null;
	}
}
