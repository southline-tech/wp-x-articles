<?php
/**
 * KH Author Suite compatibility tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Compat;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;
use WPXA\Compat\Kh_Author_Suite;
use WPXA\Publish\Decision;
use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Compat\Kh_Author_Suite
 */
final class KhAuthorSuiteTest extends TestCase {

	private function settings( array $overrides = array() ): Settings {
		$this->options['wpxa_settings'] = array_merge( Settings::defaults(), $overrides );
		return new Settings( new Crypto() );
	}

	public function test_fallback_standalone(): void {
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		Functions\when( 'get_posts' )->justReturn( array() );
		$kh = new Kh_Author_Suite( $this->settings() );
		$this->assertSame( Kh_Author_Suite::VIEW_STANDALONE, $kh->fallback_view_mode( $post ) );
	}

	public function test_fallback_chapter(): void {
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 10,
			)
		);
		$kh = new Kh_Author_Suite( $this->settings() );
		$this->assertSame( Kh_Author_Suite::VIEW_CHAPTER, $kh->fallback_view_mode( $post ) );
	}

	public function test_fallback_toc_when_children_exist(): void {
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		Functions\when( 'get_posts' )->justReturn( array( 2 ) );
		$kh = new Kh_Author_Suite( $this->settings() );
		$this->assertSame( Kh_Author_Suite::VIEW_TOC, $kh->fallback_view_mode( $post ) );
	}

	public function test_toc_parent_skipped_by_default_via_fallback(): void {
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		Functions\when( 'get_posts' )->justReturn( array( 2 ) );

		$settings = $this->settings(
			array(
				'post_types'             => array( 'kh_short_story' ),
				'default_mode'           => 'publish',
				'kh_publish_toc_parents' => false,
			)
		);
		$decision = new Decision( $settings, new Kh_Author_Suite( $settings ) );
		$result   = $decision->for_transition( $post );

		$this->assertFalse( $result['should'] );
		$this->assertSame( 'kh_toc_parent', $result['reason'] );
	}

	public function test_toc_parent_allowed_when_setting_enabled(): void {
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		Functions\when( 'get_posts' )->justReturn( array( 2 ) );

		$settings = $this->settings(
			array(
				'post_types'             => array( 'kh_short_story' ),
				'default_mode'           => 'publish',
				'kh_publish_toc_parents' => true,
			)
		);
		$decision = new Decision( $settings, new Kh_Author_Suite( $settings ) );

		$this->assertTrue( $decision->for_transition( $post )['should'] );
	}

	public function test_toc_parent_opt_in_via_per_post_mode(): void {
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		Functions\when( 'get_posts' )->justReturn( array( 2 ) );
		Meta::set( (int) $post->ID, Meta::MODE, 'publish' );

		$settings = $this->settings(
			array(
				'post_types'             => array( 'kh_short_story' ),
				'default_mode'           => 'publish',
				'kh_publish_toc_parents' => false,
			)
		);
		$decision = new Decision( $settings, new Kh_Author_Suite( $settings ) );

		$this->assertTrue( $decision->for_transition( $post )['should'] );
	}

	public function test_chapter_and_standalone_eligible(): void {
		Functions\when( 'get_posts' )->justReturn( array() );

		$settings = $this->settings(
			array(
				'post_types'   => array( 'kh_short_story' ),
				'default_mode' => 'publish',
			)
		);
		$decision = new Decision( $settings, new Kh_Author_Suite( $settings ) );

		$standalone = $this->make_post(
			array(
				'ID'          => 1,
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		$chapter = $this->make_post(
			array(
				'ID'          => 2,
				'post_type'   => 'kh_short_story',
				'post_parent' => 1,
			)
		);

		$this->assertTrue( $decision->for_transition( $standalone )['should'] );
		$this->assertTrue( $decision->for_transition( $chapter )['should'] );
	}

	public function test_uses_kh_helper_when_class_exists(): void {
		if ( ! class_exists( '\\KH_Author_Suite_Short_Stories', false ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub for optional soft dependency.
			eval(
				'class KH_Author_Suite_Short_Stories {
					public static $mode = "chapter";
					public static function single_view_mode( $post ) {
						return self::$mode;
					}
					public static function has_child_chapters( $post ) {
						return false;
					}
				}'
			);
		}
		\KH_Author_Suite_Short_Stories::$mode = 'chapter';

		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_parent' => 0,
			)
		);
		$kh = new Kh_Author_Suite( $this->settings() );
		$this->assertSame( Kh_Author_Suite::VIEW_CHAPTER, $kh->single_view_mode( $post ) );
	}
}
