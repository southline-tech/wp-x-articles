<?php
/**
 * Base test case with Brain Monkey.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Shared setup/teardown for WordPress function stubs.
 */
abstract class TestCase extends PHPUnitTestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * In-memory options store for tests.
	 *
	 * @var array<string,mixed>
	 */
	protected array $options = array();

	/**
	 * In-memory transients.
	 *
	 * @var array<string,mixed>
	 */
	protected array $transients = array();

	/**
	 * In-memory post meta: post_id => meta_key => value.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	protected array $post_meta = array();

	/**
	 * In-memory posts: id => WP_Post.
	 *
	 * @var array<int,\WP_Post>
	 */
	protected array $posts = array();

	/**
	 * Filter callbacks registered during a test.
	 *
	 * @var array<string,array<int,callable>>
	 */
	protected array $filters = array();

	/**
	 * Action callbacks registered during a test.
	 *
	 * @var array<string,array<int,callable>>
	 */
	protected array $actions = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options    = array();
		$this->transients = array();
		$this->post_meta  = array();
		$this->posts      = array();
		$this->filters    = array();
		$this->actions    = array();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_attr' )->returnArg( 1 );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url ) {
				return (string) $url;
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				if ( ! is_string( $value ) ) {
					return $value;
				}
				$value = wp_check_invalid_utf8( $value );
				$value = preg_replace( '/[\r\n\t]+/', ' ', $value ) ?? $value;
				return trim( strip_tags( $value ) );
			}
		);
		Functions\when( 'wp_check_invalid_utf8' )->returnArg( 1 );
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
			}
		);
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' ) . '/';
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $string, $remove_breaks = false ) {
				$string = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $string );
				$string = strip_tags( (string) $string );
				if ( $remove_breaks ) {
					$string = preg_replace( '/[\r\n\t ]+/', ' ', $string );
				}
				return trim( (string) $string );
			}
		);
		Functions\when( 'wp_generate_password' )->alias(
			static function ( $length = 12, $special_chars = true, $extra_special_chars = false ) {
				return substr( str_repeat( 'abcdef0123456789', 4 ), 0, (int) $length );
			}
		);
		Functions\when( 'wp_salt' )->justReturn( 'test-auth-salt-value-for-unit-tests' );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'http://example.test/wp-admin/' . ltrim( (string) $path, '/' );
			}
		);
		$filters = &$this->filters;
		$actions = &$this->actions;

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value, ...$args ) use ( &$filters ) {
				if ( empty( $filters[ $hook ] ) ) {
					return $value;
				}
				foreach ( $filters[ $hook ] as $callback ) {
					$value = $callback( $value, ...$args );
				}
				return $value;
			}
		);
		Functions\when( 'add_filter' )->alias(
			static function ( $hook, $callback, $priority = 10, $accepted = 1 ) use ( &$filters ) {
				$filters[ $hook ][] = $callback;
				return true;
			}
		);
		Functions\when( 'do_action' )->alias(
			static function ( $hook, ...$args ) use ( &$actions ) {
				if ( empty( $actions[ $hook ] ) ) {
					return;
				}
				foreach ( $actions[ $hook ] as $callback ) {
					$callback( ...$args );
				}
			}
		);
		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback, $priority = 10, $accepted = 1 ) use ( &$actions ) {
				$actions[ $hook ][] = $callback;
				return true;
			}
		);

		$options    = &$this->options;
		$transients = &$this->transients;
		$post_meta  = &$this->post_meta;
		$posts      = &$this->posts;

		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( &$options ) {
				return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$options ) {
				$options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			static function ( $key ) use ( &$options ) {
				unset( $options[ $key ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				return array_key_exists( $key, $transients ) ? $transients[ $key ] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value, $expiration = 0 ) use ( &$transients ) {
				$transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				unset( $transients[ $key ] );
				return true;
			}
		);
		Functions\when( 'get_post_types' )->justReturn( array( 'post' => 'post', 'page' => 'page', 'kh_short_story' => 'kh_short_story' ) );

		Functions\when( 'get_post_meta' )->alias(
			static function ( $post_id, $key = '', $single = false ) use ( &$post_meta ) {
				$post_id = (int) $post_id;
				if ( '' === $key ) {
					return $post_meta[ $post_id ] ?? array();
				}
				if ( ! isset( $post_meta[ $post_id ][ $key ] ) ) {
					return $single ? '' : array();
				}
				$value = $post_meta[ $post_id ][ $key ];
				return $single ? $value : array( $value );
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( $post_id, $key, $value, $prev = '' ) use ( &$post_meta ) {
				$post_meta[ (int) $post_id ][ (string) $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $post_id, $key, $value = '' ) use ( &$post_meta ) {
				unset( $post_meta[ (int) $post_id ][ (string) $key ] );
				return true;
			}
		);
		Functions\when( 'get_post' )->alias(
			static function ( $post = null, $output = null, $filter = 'raw' ) use ( &$posts ) {
				if ( $post instanceof \WP_Post ) {
					return $post;
				}
				$id = (int) $post;
				return $posts[ $id ] ?? null;
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				return trim( html_entity_decode( strip_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
			}
		);
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'has_blocks' )->alias(
			static function ( $content = '' ) {
				return false !== strpos( (string) $content, '<!-- wp:' );
			}
		);
		Functions\when( 'wpautop' )->returnArg( 1 );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.test/post' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					return unlink( $file );
				}
				return false;
			}
		);
		Functions\when( 'sanitize_textarea_field' )->alias(
			static function ( $value ) {
				if ( ! is_string( $value ) ) {
					$value = (string) $value;
				}
				$value = wp_check_invalid_utf8( $value );
				return trim( strip_tags( $value ) );
			}
		);
		Functions\when( 'esc_textarea' )->returnArg( 1 );
		Functions\when( 'wp_kses_post' )->alias(
			static function ( $content ) {
				return (string) $content;
			}
		);
		Functions\when( 'get_post_status' )->alias(
			static function ( $post = null ) use ( &$posts ) {
				if ( $post instanceof \WP_Post ) {
					return (string) $post->post_status;
				}
				$id = (int) $post;
				if ( isset( $posts[ $id ] ) ) {
					return (string) $posts[ $id ]->post_status;
				}
				return false;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_type_object' )->alias(
			static function ( $post_type ) {
				$type = (string) $post_type;
				if ( '' === $type ) {
					return null;
				}
				$publish = 'post' === $type || 'page' === $type
					? 'publish_posts'
					: 'publish_' . $type . 's';
				return (object) array(
					'name' => $type,
					'cap'  => (object) array(
						'publish_posts' => $publish,
					),
				);
			}
		);
		Functions\when( 'wp_attachment_is_image' )->justReturn( true );
		Functions\when( 'wp_tempnam' )->alias(
			static function ( $filename = '', $dir = '' ) {
				$base = '' !== $dir ? $dir : sys_get_temp_dir();
				$path = rtrim( $base, '/\\' ) . '/wpxa-' . uniqid( (string) $filename, true );
				file_put_contents( $path, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return $path;
			}
		);
	}

	/**
	 * Store a post fixture.
	 *
	 * @param array<string,mixed> $data Post fields.
	 */
	protected function make_post( array $data = array() ): \WP_Post {
		$id = (int) ( $data['ID'] ?? ( count( $this->posts ) + 1 ) );
		$post = new \WP_Post(
			array_merge(
				array(
					'ID'           => $id,
					'post_title'   => 'Test Post',
					'post_content' => 'Hello world',
					'post_excerpt' => '',
					'post_status'  => 'publish',
					'post_type'    => 'post',
					'post_parent'  => 0,
				),
				$data,
				array( 'ID' => $id )
			)
		);
		$this->posts[ $id ] = $post;
		return $post;
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
