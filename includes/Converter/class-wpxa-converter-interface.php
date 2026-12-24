<?php
/**
 * Converter contract for WordPress content → X Articles content_state.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal surface for Publisher (Issue #3) to depend on.
 */
interface Converter_Interface {

	/**
	 * Convert a post into an X Articles draft payload fragment.
	 *
	 * @param object              $post    WP_Post-like object (post_content, post_title, ID, …).
	 * @param array<string,mixed> $options {
	 *     Optional conversion options.
	 *
	 *     @type bool                              $canonical_footer Append "Originally published at …".
	 *     @type string                            $permalink        Permalink for the canonical footer.
	 *     @type string                            $title_override   Per-post X title override.
	 *     @type string                            $subtitle         Optional first unstyled block (e.g. KH subtitle).
	 *     @type \WPXA\Api\Media_Uploader|null      $media_uploader   Uploader for cover/inline images.
	 *     @type int                               $featured_image_id Attachment id to use as cover_media.
	 * }
	 * @return array{
	 *     title: string,
	 *     content_state: array{blocks: array<int,array<string,mixed>>, entities: array<int,array<string,mixed>>},
	 *     cover_media: array{media_category: string, media_id: string}|null,
	 *     notices: array<int,string>
	 * }
	 */
	public function convert_post( object $post, array $options = array() ): array;

	/**
	 * Convert an HTML fragment into content_state (Classic / rendered HTML path).
	 *
	 * @param string              $html    HTML fragment.
	 * @param array<string,mixed> $options Same option keys as convert_post (subset).
	 * @return array{blocks: array<int,array<string,mixed>>, entities: array<int,array<string,mixed>>}
	 */
	public function convert_html( string $html, array $options = array() ): array;
}
