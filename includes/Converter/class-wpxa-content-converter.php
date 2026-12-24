<?php
/**
 * Contract for building an X Articles draft payload from a WP post.
 *
 * Publisher (Issue #3) depends on this surface. The production implementation
 * wraps Issue #2's Html_To_Draft_Js_Converter; Plain_Paragraph_Converter is
 * the last-resort fallback when that class is absent.
 *
 * @package WPXA
 */

namespace WPXA\Converter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts a WordPress post into an ArticleCreateDraftRequest payload.
 */
interface Content_Converter {

	/**
	 * Build the draft API payload for a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{title:string,content_state:array{blocks:array<int,array<string,mixed>>,entities:array<int,array<string,mixed>>},cover_media?:array{media_category:string,media_id:string}}|\WP_Error
	 */
	public function to_draft_payload( \WP_Post $post );
}
