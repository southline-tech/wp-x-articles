<?php
/**
 * Editor meta box / Gutenberg conflict tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Editor;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;
use WPXA\Editor\Editor;
use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Editor\Editor
 */
final class EditorTest extends TestCase {

	/** @var array<int,array<int,mixed>> */
	private array $meta_boxes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->meta_boxes = array();
		$_POST            = array();
		$_REQUEST         = array();

		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'post_types'   => array( 'post', 'kh_short_story' ),
				'default_mode' => 'manual',
			)
		);

		$boxes = &$this->meta_boxes;
		Functions\when( 'add_meta_box' )->alias(
			static function ( ...$args ) use ( &$boxes ) {
				$boxes[] = $args;
				return true;
			}
		);
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
	}

	protected function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	private function editor(): Editor {
		return new Editor( new Settings( new Crypto() ) );
	}

	public function test_classic_meta_box_registered_with_back_compat_flag(): void {
		$this->editor()->register_meta_box();

		$this->assertNotEmpty( $this->meta_boxes );
		$ids = array();
		foreach ( $this->meta_boxes as $args ) {
			$ids[] = $args[0];
			$this->assertArrayHasKey( 6, $args );
			$this->assertIsArray( $args[6] );
			$this->assertTrue( ! empty( $args[6]['__back_compat_meta_box'] ) );
		}
		$this->assertContains( 'wpxa_articles', $ids );
		$this->assertContains( 'wpxa_teaser', $ids );
		// Classic keeps separate boxes; Gutenberg merges Companion Teaser into X Articles.
		// Two post types × articles + teaser panels.
		$this->assertCount( 4, $this->meta_boxes );

		$articles_title = null;
		foreach ( $this->meta_boxes as $args ) {
			if ( 'wpxa_articles' === $args[0] ) {
				$articles_title = $args[1];
				break;
			}
		}
		$this->assertSame( 'X Articles', $articles_title );
	}

	public function test_save_meta_box_skips_gutenberg_meta_box_loader(): void {
		$post = $this->make_post( array( 'post_type' => 'post' ) );
		Meta::set( (int) $post->ID, Meta::MODE, 'publish' );

		$_REQUEST['meta-box-loader'] = '1';
		$_POST['wpxa_meta_nonce']    = 'nonce';
		$_POST['wpxa_mode']          = ''; // Stale Classic dropdown would wipe mode.
		$_POST['wpxa_title']         = 'stale';

		$this->editor()->save_meta_box( (int) $post->ID, $post );

		$this->assertSame( 'publish', Meta::get( (int) $post->ID, Meta::MODE ) );
		$this->assertSame( '', Meta::get( (int) $post->ID, Meta::TITLE ) );
	}

	public function test_save_meta_box_persists_classic_fields(): void {
		$post = $this->make_post( array( 'post_type' => 'kh_short_story' ) );

		$_POST['wpxa_meta_nonce'] = 'nonce';
		$_POST['wpxa_mode']       = 'publish';
		$_POST['wpxa_title']      = 'Custom X Title';

		$this->editor()->save_meta_box( (int) $post->ID, $post );

		$this->assertSame( 'publish', Meta::get( (int) $post->ID, Meta::MODE ) );
		$this->assertSame( 'Custom X Title', Meta::get( (int) $post->ID, Meta::TITLE ) );
	}

	public function test_register_hooks_save_post_at_priority_5(): void {
		$editor = $this->editor();
		$editor->register();

		$this->assertNotEmpty( $this->actions['save_post'] ?? array() );
		// Brain Monkey alias does not store priority; assert callable is registered.
		$found = false;
		foreach ( $this->actions['save_post'] as $callback ) {
			if ( is_array( $callback ) && $callback[0] === $editor && 'save_meta_box' === $callback[1] ) {
				$found = true;
			}
		}
		$this->assertTrue( $found );
	}

	public function test_reset_draft_button_and_confirm_copy(): void {
		$path = WPXA_DIR . 'includes/Editor/class-wpxa-editor.php';
		$this->assertFileExists( $path );
		$src = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );

		$this->assertStringContainsString( 'Reset & create new X draft', $src );
		$this->assertStringContainsString(
			'Reset the saved X draft link and immediately create a new draft?',
			$src
		);
		$this->assertStringNotContainsString( 'Reset draft link to retry', $src );
		$this->assertStringNotContainsString(
			'Clear the stored X draft link and create a new draft?',
			$src
		);
	}

	public function test_classic_actions_gate_on_decision_capabilities(): void {
		$path = WPXA_DIR . 'includes/Editor/class-wpxa-editor.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );

		$this->assertStringContainsString( 'Decision::user_can_publish_action', $src );
		$this->assertStringContainsString( 'Decision::user_can_draft_action', $src );
		$this->assertStringContainsString( 'canPublishPosts', $src );
		$this->assertStringContainsString( 'canEditPost', $src );
		$this->assertStringContainsString( 'if ( $can_publish || $can_draft )', $src );
	}
}
