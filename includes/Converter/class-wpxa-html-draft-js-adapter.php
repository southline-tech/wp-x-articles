<?php
/**
 * Adapts Issue #2's Html_To_Draft_Js_Converter to Content_Converter.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

use WPXA\Admin\Settings;
use WPXA\Api\Media_Uploader;
use WPXA\Publish\Meta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a schema-valid draft payload using the full Gutenberg/HTML converter.
 */
final class Html_Draft_Js_Adapter implements Content_Converter {

	/**
	 * Underlying converter.
	 *
	 * @var Converter_Interface
	 */
	private Converter_Interface $converter;

	/**
	 * Media uploader for cover and inline images.
	 *
	 * @var Media_Uploader|null
	 */
	private ?Media_Uploader $media;

	/**
	 * Settings (canonical footer).
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Notices from the last conversion (skipped images, truncation, …).
	 *
	 * @var string[]
	 */
	private array $notices = array();

	/**
	 * @param Converter_Interface|null $converter Converter.
	 * @param Media_Uploader|null      $media     Uploader.
	 * @param Settings|null            $settings  Settings.
	 */
	public function __construct(
		?Converter_Interface $converter = null,
		?Media_Uploader $media = null,
		?Settings $settings = null
	) {
		$this->converter = $converter ?? new Html_To_Draft_Js_Converter();
		$this->media     = $media;
		$this->settings  = $settings ?? new Settings();
	}

	/**
	 * Notices produced by the last to_draft_payload() call.
	 *
	 * @return string[]
	 */
	public function last_notices(): array {
		return $this->notices;
	}

	/**
	 * {@inheritdoc}
	 */
	public function to_draft_payload( \WP_Post $post ) {
		$settings = $this->settings->get();
		$title    = Meta::get( (int) $post->ID, Meta::TITLE );

		$permalink = '';
		if ( function_exists( 'get_permalink' ) ) {
			$permalink = (string) get_permalink( $post );
		}

		$featured_id = 0;
		if ( function_exists( 'get_post_thumbnail_id' ) ) {
			$featured_id = (int) get_post_thumbnail_id( (int) $post->ID );
		}

		$subtitle = '';
		if ( 'kh_short_story' === $post->post_type ) {
			$raw = get_post_meta( (int) $post->ID, '_kh_subtitle', true );
			if ( is_string( $raw ) ) {
				$subtitle = $raw;
			}
		}

		$result = $this->converter->convert_post(
			$post,
			array(
				'canonical_footer'  => ! empty( $settings['canonical_footer'] ),
				'permalink'         => $permalink,
				'title_override'    => $title,
				'subtitle'          => $subtitle,
				'media_uploader'    => $this->media,
				'featured_image_id' => $featured_id,
			)
		);

		$this->notices = array();
		if ( isset( $result['notices'] ) && is_array( $result['notices'] ) ) {
			foreach ( $result['notices'] as $notice ) {
				if ( is_string( $notice ) && '' !== $notice ) {
					$this->notices[] = $notice;
				}
			}
		}

		if ( empty( $result['title'] ) || empty( $result['content_state'] ) || ! is_array( $result['content_state'] ) ) {
			return new \WP_Error( 'wpxa_invalid_payload', __( 'Converter returned an invalid draft payload.', 'radiancelux-article-publisher-for-x' ) );
		}

		$payload = array(
			'title'         => (string) $result['title'],
			'content_state' => array(
				'blocks'   => array_values( $result['content_state']['blocks'] ?? array() ),
				'entities' => array_values( $result['content_state']['entities'] ?? array() ),
			),
		);

		if ( ! empty( $result['cover_media'] ) && is_array( $result['cover_media'] ) ) {
			$cover = $result['cover_media'];
			if ( isset( $cover['media_id'], $cover['media_category'] ) ) {
				$payload['cover_media'] = array(
					'media_category' => (string) $cover['media_category'],
					'media_id'       => (string) $cover['media_id'],
				);
			}
		}

		return $payload;
	}
}
