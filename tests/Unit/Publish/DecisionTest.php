<?php
/**
 * Publish decision tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Publish;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;
use WPXA\Compat\Kh_Author_Suite;
use WPXA\Publish\Decision;
use WPXA\Publish\Meta;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Publish\Decision
 */
final class DecisionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	private function decision( array $settings = array() ): Decision {
		$this->options['wpxa_settings'] = array_merge( Settings::defaults(), $settings );
		$settings_obj = new Settings( new Crypto() );
		return new Decision( $settings_obj, new Kh_Author_Suite( $settings_obj ) );
	}

	public function test_disabled_post_type(): void {
		$post = $this->make_post( array( 'post_type' => 'page' ) );
		$result = $this->decision( array( 'post_types' => array( 'post' ) ) )->for_transition( $post );
		$this->assertFalse( $result['should'] );
		$this->assertSame( 'post_type_disabled', $result['reason'] );
	}

	public function test_manual_mode_skips_transition(): void {
		$post = $this->make_post();
		$result = $this->decision( array( 'default_mode' => 'manual' ) )->for_transition( $post );
		$this->assertFalse( $result['should'] );
		$this->assertSame( 'manual', $result['mode'] );
	}

	public function test_skip_per_post_override(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::MODE, 'skip' );
		$result = $this->decision( array( 'default_mode' => 'publish' ) )->for_transition( $post );
		$this->assertFalse( $result['should'] );
		$this->assertSame( 'skip', $result['mode'] );
	}

	public function test_per_post_publish_overrides_manual_default(): void {
		$post = $this->make_post();
		Meta::set( (int) $post->ID, Meta::MODE, 'publish' );
		$result = $this->decision( array( 'default_mode' => 'manual' ) )->for_transition( $post );
		$this->assertTrue( $result['should'] );
		$this->assertSame( 'publish', $result['mode'] );
	}

	public function test_should_publish_filter_can_block(): void {
		$post = $this->make_post();
		add_filter(
			'wpxa_should_publish_post',
			static function () {
				return false;
			}
		);
		$result = $this->decision( array( 'default_mode' => 'publish' ) )->for_transition( $post );
		$this->assertFalse( $result['should'] );
		$this->assertSame( 'filtered_out', $result['reason'] );
	}

	public function test_manual_action_bypasses_manual_default_mode(): void {
		$post = $this->make_post();
		$result = $this->decision( array( 'default_mode' => 'manual' ) )->for_manual( $post, 'draft' );
		$this->assertTrue( $result['should'] );
		$this->assertSame( 'draft', $result['mode'] );
	}

	public function test_publish_capability_for_kh_short_story(): void {
		Functions\when( 'get_post_type_object' )->alias(
			static function ( $post_type ) {
				if ( 'kh_short_story' !== $post_type ) {
					return null;
				}
				return (object) array(
					'name' => 'kh_short_story',
					'cap'  => (object) array(
						'publish_posts' => 'publish_kh_short_stories',
					),
				);
			}
		);
		$post = $this->make_post(
			array(
				'post_type'   => 'kh_short_story',
				'post_status' => 'draft',
			)
		);
		$this->assertSame(
			'publish_kh_short_stories',
			Decision::publish_capability_for_post( (int) $post->ID )
		);
	}

	public function test_manual_publish_requires_edit_even_when_user_can_publish_posts(): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, $id = null ) {
				unset( $id );
				return 'publish_posts' === $cap;
			}
		);
		$post   = $this->make_post( array( 'post_status' => 'draft' ) );
		$result = $this->decision()->for_manual( $post, 'publish' );
		$this->assertFalse( $result['should'] );
		$this->assertSame( 'cannot_publish', $result['reason'] );
	}
}
