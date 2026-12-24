<?php
/**
 * Settings sanitization tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit;

use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;

/**
 * @covers \WPXA\Admin\Settings
 */
final class SettingsSanitizationTest extends TestCase {

	public function test_defaults(): void {
		$defaults = Settings::defaults();
		$this->assertSame( array( 'post' ), $defaults['post_types'] );
		$this->assertSame( 'manual', $defaults['default_mode'] );
		$this->assertFalse( $defaults['canonical_footer'] );
		$this->assertSame( 'https://api.x.com', $defaults['api_base'] );
	}

	public function test_sanitize_rejects_custom_api_base_without_opt_in(): void {
		$settings = new Settings( new Crypto() );
		$out      = $settings->sanitize(
			array(
				'api_base' => 'https://evil.example/api',
			)
		);
		$this->assertSame( Settings::OFFICIAL_API_BASE, $out['api_base'] );
	}

	public function test_sanitize_post_types_and_mode(): void {
		$settings = new Settings( new Crypto() );
		$out      = $settings->sanitize(
			array(
				'client_id'        => ' cid-1 ',
				'client_secret'    => 'secret-value',
				'post_types'       => array( 'post', 'kh_short_story', 'evil<script>' ),
				'default_mode'     => 'publish',
				'canonical_footer' => '1',
			)
		);

		$this->assertSame( 'cid-1', $out['client_id'] );
		$this->assertSame( array( 'post', 'kh_short_story' ), $out['post_types'] );
		$this->assertSame( 'publish', $out['default_mode'] );
		$this->assertTrue( $out['canonical_footer'] );
		$this->assertNotSame( 'secret-value', $out['client_secret'] );
		$this->assertNotSame( '', $out['client_secret'] );
	}

	public function test_blank_secret_keeps_existing(): void {
		$crypto = new Crypto();
		$existing_secret = $crypto->encrypt( 'keep-me' );
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'client_secret' => $existing_secret )
		);

		$settings = new Settings( $crypto );
		$out      = $settings->sanitize(
			array(
				'client_id'     => 'id',
				'client_secret' => '',
				'post_types'    => array( 'post' ),
				'default_mode'  => 'manual',
			)
		);

		$this->assertSame( $existing_secret, $out['client_secret'] );
	}

	public function test_masked_placeholder_keeps_existing(): void {
		$crypto = new Crypto();
		$existing_secret = $crypto->encrypt( 'keep-me' );
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array( 'client_secret' => $existing_secret )
		);

		$settings = new Settings( $crypto );
		$out      = $settings->sanitize(
			array(
				'client_secret' => '********',
				'post_types'    => array( 'post' ),
			)
		);

		$this->assertSame( $existing_secret, $out['client_secret'] );
	}

	public function test_invalid_mode_falls_back_to_manual(): void {
		$settings = new Settings( new Crypto() );
		$out      = $settings->sanitize(
			array(
				'default_mode' => 'auto',
				'post_types'   => array( 'post' ),
			)
		);
		$this->assertSame( 'manual', $out['default_mode'] );
	}

	public function test_get_decrypts_client_secret(): void {
		$crypto = new Crypto();
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'client_id'     => 'abc',
				'client_secret' => $crypto->encrypt( 'plain-secret' ),
			)
		);

		$settings = new Settings( $crypto );
		$got      = $settings->get();
		$this->assertSame( 'plain-secret', $got['client_secret'] );
		$this->assertSame( 'abc', $got['client_id'] );
	}

	/**
	 * WordPress update_option() → add_option() sanitizes twice when the option
	 * does not yet exist. The second pass must not re-encrypt client_secret.
	 */
	public function test_sanitize_is_idempotent_for_client_secret(): void {
		$crypto  = new Crypto();
		$plain   = 'exact-original-plaintext-secret';
		$settings = new Settings( $crypto );

		$input = array(
			'client_id'     => 'cid-double',
			'client_secret' => $plain,
			'post_types'    => array( 'post' ),
			'default_mode'  => 'manual',
		);

		$once  = $settings->sanitize( $input );
		$twice = $settings->sanitize( $once );

		$this->assertTrue( $crypto->is_encrypted( (string) $once['client_secret'] ) );
		$this->assertSame( $once['client_secret'], $twice['client_secret'] );

		$this->options['wpxa_settings'] = $twice;
		$got = $settings->get();
		$this->assertSame( $plain, $got['client_secret'] );
	}
}
