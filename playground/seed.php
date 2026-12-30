<?php
/**
 * Playground seed for RadianceLux Article Publisher for X E2E / manual QA.
 *
 * Loaded via blueprint runPHP after plugins are activated.
 *
 * @package WPXA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Install the mock X API mu-plugin from the mounted plugin tree.
 */
function wpxa_seed_install_mock_mu_plugin(): void {
	$src = WP_PLUGIN_DIR . '/radiancelux-article-publisher-for-x/playground/mu-plugins/wpxa-mock-x-api.php';
	$dest_dir = WP_CONTENT_DIR . '/mu-plugins';
	$dest     = $dest_dir . '/wpxa-mock-x-api.php';

	if ( ! is_dir( $dest_dir ) ) {
		wp_mkdir_p( $dest_dir );
	}

	if ( is_readable( $src ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		copy( $src, $dest );
	}

	if ( is_readable( $dest ) && ! class_exists( 'WPXA_Mock_X_API', false ) ) {
		require_once $dest;
	}
}

/**
 * Configure plugin settings for deterministic E2E.
 *
 * @param bool $with_kh Whether KH Author Suite is expected.
 */
function wpxa_seed_settings( bool $with_kh = false ): void {
	$post_types = array( 'post' );
	if ( $with_kh && post_type_exists( 'kh_short_story' ) ) {
		$post_types[] = 'kh_short_story';
	}

	$settings = array(
		'client_id'             => 'e2e-client-id',
		'client_secret'         => '',
		'post_types'            => $post_types,
		'default_mode'          => 'manual',
		'canonical_footer'      => false,
		'crosslink_enabled'     => true,
		'crosslink_auto_append' => false,
		'kh_publish_toc_parents'=> false,
		'api_base'              => 'https://api.x.com',
	);

	// Encrypt client_secret when Crypto is available.
	if ( class_exists( '\\WPXA\\Auth\\Crypto' ) ) {
		$crypto = new \WPXA\Auth\Crypto();
		$settings['client_secret'] = $crypto->encrypt( 'e2e-client-secret' );
	}

	update_option( 'wpxa_settings', $settings, false );

	if ( class_exists( 'WPXA_Mock_X_API' ) ) {
		WPXA_Mock_X_API::reset_log();
		WPXA_Mock_X_API::update_config( WPXA_Mock_X_API::default_config() );
	}
}

/**
 * Prefer plain permalinks for deterministic single-post routing in Playground CLI.
 *
 * Pretty permalinks can resolve single posts to the blog index unless rewrite
 * rules flush reliably; `/?p=ID` is always correct.
 */
function wpxa_seed_permalinks(): void {
	update_option( 'permalink_structure', '' );
	global $wp_rewrite;
	if ( $wp_rewrite instanceof WP_Rewrite ) {
		$wp_rewrite->set_permalink_structure( '' );
		$wp_rewrite->init();
	}
	delete_option( 'rewrite_rules' );
	flush_rewrite_rules( true );
}

/**
 * Create baseline posts used by cross-link specs.
 *
 * @return array<string,int|string>
 */
function wpxa_seed_content(): array {
	$urls = array();

	$crosslink_id = wp_insert_post(
		array(
			'post_title'   => 'WPXA Crosslink Demo',
			'post_name'    => 'wpxa-crosslink-demo',
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_content' => "<!-- wp:paragraph --><p>Seeded post with a Read on X shortcode and block.</p><!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[wpxa_read_on_x]\n<!-- /wp:shortcode -->\n\n<!-- wp:radiancelux-article-publisher-for-x/read-on-x /-->",
		),
		true
	);

	if ( ! is_wp_error( $crosslink_id ) ) {
		update_post_meta( (int) $crosslink_id, '_wpxa_article_id', '1900123456789012345' );
		update_post_meta( (int) $crosslink_id, '_wpxa_post_id', '1987654321098765432' );
		update_post_meta( (int) $crosslink_id, '_wpxa_article_url', 'https://x.com/i/article/1900123456789012345' );
		update_post_meta( (int) $crosslink_id, '_wpxa_status', 'published' );
		update_post_meta( (int) $crosslink_id, '_wpxa_published_at', gmdate( 'Y-m-d H:i:s' ) );

		// Pre-render a dark e-reader shell (shortcodes inside core/html are not expanded,
		// and do_shortcode needs a current post — build markup directly).
		$post = get_post( (int) $crosslink_id );
		if ( $post instanceof WP_Post && class_exists( '\\WPXA\\Frontend\\Crosslink' ) ) {
			$dark_link = ( new \WPXA\Frontend\Crosslink() )->render( $post, 'Discuss in dark mode' );
			if ( '' !== $dark_link ) {
				wp_update_post(
					array(
						'ID'           => (int) $crosslink_id,
						'post_content' => $post->post_content . "\n\n<!-- wp:html -->\n<div class=\"kh-ereader\" data-theme=\"dark\"><p>Dark e-reader shell</p>" . $dark_link . "</div>\n<!-- /wp:html -->",
					)
				);
			}
		}

		$urls['crosslinkPostId']  = (int) $crosslink_id;
		$urls['crosslinkPostUrl'] = '/?p=' . (int) $crosslink_id;
	}

	return $urls;
}

/**
 * Seed KH Author Suite hierarchical stories when the CPT exists.
 *
 * @param array<string,int|string> $urls URL map.
 * @return array<string,int|string>
 */
function wpxa_seed_kh_stories( array $urls ): array {
	if ( ! post_type_exists( 'kh_short_story' ) ) {
		return $urls;
	}

	$standalone = wp_insert_post(
		array(
			'post_title'   => 'WPXA Standalone Story',
			'post_name'    => 'wpxa-standalone-story',
			'post_status'  => 'draft',
			'post_type'    => 'kh_short_story',
			'post_content' => '<!-- wp:paragraph --><p>A standalone short story for X Articles.</p><!-- /wp:paragraph -->',
		),
		true
	);
	if ( ! is_wp_error( $standalone ) ) {
		$urls['khStandaloneId'] = (int) $standalone;
	}

	$toc = wp_insert_post(
		array(
			'post_title'   => 'WPXA Serialized TOC',
			'post_name'    => 'wpxa-serialized-toc',
			'post_status'  => 'draft',
			'post_type'    => 'kh_short_story',
			'post_content' => '<!-- wp:paragraph --><p>Table of contents parent — skipped by default.</p><!-- /wp:paragraph -->',
			'post_parent'  => 0,
		),
		true
	);
	if ( is_wp_error( $toc ) ) {
		return $urls;
	}
	$toc_id = (int) $toc;
	$urls['khTocId'] = $toc_id;

	$chapter = wp_insert_post(
		array(
			'post_title'   => 'WPXA Chapter One',
			'post_name'    => 'wpxa-chapter-one',
			'post_status'  => 'draft',
			'post_type'    => 'kh_short_story',
			'post_parent'  => $toc_id,
			'menu_order'   => 1,
			'post_content' => '<!-- wp:paragraph --><p>Chapter one body for X Articles.</p><!-- /wp:paragraph -->',
		),
		true
	);
	if ( ! is_wp_error( $chapter ) ) {
		$urls['khChapterId'] = (int) $chapter;
	}

	return $urls;
}

/**
 * Write seed URL map for Playwright helpers.
 *
 * @param array<string,int|string> $urls URLs.
 */
function wpxa_seed_write_urls( array $urls ): void {
	$urls['settings']     = '/wp-admin/admin.php?page=wpxa-settings';
	$urls['admin']        = '/wp-admin/';
	$urls['newPost']      = '/wp-admin/post-new.php';
	$urls['newClassic']   = '/wp-admin/post-new.php?classic-editor';
	$urls['hasKh']        = post_type_exists( 'kh_short_story' ) ? '1' : '0';

	$json = wp_json_encode( $urls, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	$path = WP_PLUGIN_DIR . '/radiancelux-article-publisher-for-x/playground/seed-urls.json';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	file_put_contents( $path, $json ? $json : '{}' );
}

// --- run ---
wpxa_seed_install_mock_mu_plugin();
$with_kh = post_type_exists( 'kh_short_story' );
wpxa_seed_settings( $with_kh );
wpxa_seed_permalinks();
$urls = wpxa_seed_content();
$urls = wpxa_seed_kh_stories( $urls );
wpxa_seed_write_urls( $urls );
