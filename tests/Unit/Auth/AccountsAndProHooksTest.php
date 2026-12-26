<?php
/**
 * Pro extension hook defaults.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Auth;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Auth\Accounts;
use WPXA\Auth\Crypto;
use WPXA\Auth\Token_Store;
use WPXA\Editor\Editor;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Auth\Accounts
 * @covers \WPXA\Editor\Editor::editor_panels
 * @covers \WPXA\Admin\Settings::settings_tabs
 */
final class AccountsAndProHooksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->options['wpxa_settings'] = Settings::defaults();
		Functions\when( 'add_meta_box' )->justReturn( true );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
	}

	public function test_wpxa_accounts_defaults_to_connected_account(): void {
		$store = new Token_Store( new Crypto() );
		$store->save(
			array(
				'access_token'  => 'tok',
				'refresh_token' => 'ref',
				'expires_at'    => time() + 1000,
				'user_id'       => '99',
				'username'      => 'free_user',
			)
		);

		$accounts = Accounts::list();
		$this->assertCount( 1, $accounts );
		$this->assertSame( '99', $accounts[0]['id'] );
		$this->assertSame( 'free_user', $accounts[0]['username'] );
		$this->assertTrue( $accounts[0]['is_default'] );
	}

	public function test_wpxa_accounts_filter_can_append(): void {
		$store = new Token_Store( new Crypto() );
		$store->save(
			array(
				'access_token' => 'tok',
				'user_id'      => '1',
				'username'     => 'main',
				'expires_at'   => time() + 1000,
			)
		);

		add_filter(
			'wpxa_accounts',
			static function ( array $accounts ) {
				$accounts[] = array(
					'id'         => 'pro-2',
					'username'   => 'pro_alt',
					'label'      => '@pro_alt',
					'is_default' => false,
				);
				return $accounts;
			}
		);

		$accounts = Accounts::list();
		$this->assertCount( 2, $accounts );
		$this->assertSame( 'pro-2', $accounts[1]['id'] );
	}

	public function test_wpxa_resolve_account_filter(): void {
		$store = new Token_Store( new Crypto() );
		$store->save(
			array(
				'access_token' => 'tok',
				'user_id'      => '1',
				'username'     => 'main',
				'expires_at'   => time() + 1000,
			)
		);

		add_filter(
			'wpxa_accounts',
			static function ( array $accounts ) {
				$accounts[] = array(
					'id'         => 'alt',
					'username'   => 'altuser',
					'label'      => '@altuser',
					'is_default' => false,
				);
				return $accounts;
			}
		);
		add_filter(
			'wpxa_resolve_account',
			static function ( $account, $context ) {
				unset( $account );
				return array(
					'id'         => 'alt',
					'username'   => 'altuser',
					'label'      => '@altuser',
					'is_default' => false,
				);
			},
			10,
			2
		);

		$resolved = Accounts::resolve( array( 'operation' => 'teaser', 'post_id' => 1 ) );
		$this->assertIsArray( $resolved );
		$this->assertSame( 'alt', $resolved['id'] );
	}

	public function test_editor_panels_filter_defaults_and_extension(): void {
		$editor = new Editor( new Settings( new Crypto() ) );
		$panels = $editor->editor_panels( 0 );
		$this->assertArrayHasKey( 'articles', $panels );
		$this->assertArrayHasKey( 'teaser', $panels );

		add_filter(
			'wpxa_editor_panels',
			static function ( array $panels ) {
				$panels['schedule'] = array(
					'id'      => 'schedule',
					'title'   => 'Schedule',
					'enabled' => true,
				);
				return $panels;
			}
		);

		$panels = $editor->editor_panels( 12 );
		$this->assertArrayHasKey( 'schedule', $panels );
		$this->assertSame( 'Schedule', $panels['schedule']['title'] );
	}

	public function test_settings_tabs_filter_defaults_and_extension(): void {
		$settings = new Settings( new Crypto() );
		$tabs     = $settings->settings_tabs();
		$this->assertArrayHasKey( 'connection', $tabs );
		$this->assertArrayHasKey( 'publishing', $tabs );
		$this->assertArrayHasKey( 'upgrade', $tabs );

		add_filter(
			'wpxa_settings_tabs',
			static function ( array $tabs ) {
				$tabs['accounts'] = array(
					'id'              => 'accounts',
					'label'           => 'Accounts',
					'enabled'         => true,
					'has_save_button' => true,
				);
				return $tabs;
			}
		);

		$tabs = $settings->settings_tabs();
		$this->assertArrayHasKey( 'accounts', $tabs );
		$this->assertSame( 'Accounts', $tabs['accounts']['label'] );
		$this->assertTrue( $tabs['accounts']['has_save_button'] );
	}

	public function test_resolve_without_connection_errors(): void {
		$result = Accounts::resolve( array( 'operation' => 'teaser' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_not_connected', $result->get_error_code() );
	}

	public function test_is_connected_when_wpxa_accounts_provides_account_without_tokens(): void {
		$store = new Token_Store( new Crypto() );
		$store->clear();
		$this->assertFalse( $store->is_connected() );
		$this->assertFalse( Accounts::is_connected() );

		add_filter(
			'wpxa_accounts',
			static function ( array $accounts ) {
				$accounts[] = array(
					'id'         => 'managed-1',
					'username'   => 'pro_managed',
					'label'      => '@pro_managed',
					'is_default' => true,
				);
				return $accounts;
			}
		);

		$this->assertTrue( Accounts::is_connected() );
		$accounts = Accounts::list();
		$this->assertCount( 1, $accounts );
		$this->assertSame( 'managed-1', $accounts[0]['id'] );
		// Token_Store remains empty / unchanged for free single-account path.
		$this->assertFalse( $store->is_connected() );
		$this->assertSame( '', $store->get()['access_token'] );
	}

	public function test_resolve_unknown_account_id_errors(): void {
		$store = new Token_Store( new Crypto() );
		$store->save(
			array(
				'access_token' => 'tok',
				'user_id'      => '1',
				'username'     => 'main',
				'expires_at'   => time() + 1000,
			)
		);

		$result = Accounts::resolve(
			array(
				'operation'             => 'teaser',
				'requested_account_id'  => 'does-not-exist',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpxa_unknown_account', $result->get_error_code() );
	}
}
