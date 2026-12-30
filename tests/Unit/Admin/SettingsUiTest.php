<?php
/**
 * Settings UI / menu / tabs tests.
 *
 * @package WPXA
 */

declare(strict_types=1);

namespace WPXA\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use WPXA\Admin\Settings;
use WPXA\Auth\Crypto;
use WPXA\Tests\Unit\TestCase;

/**
 * @covers \WPXA\Admin\Settings
 */
final class SettingsUiTest extends TestCase {

	/** @var array<int,array<int,mixed>> */
	private array $menu_pages = array();

	/** @var array<string,mixed>|null */
	private ?array $last_redirect = null;

	protected function setUp(): void {
		parent::setUp();
		$this->menu_pages   = array();
		$this->last_redirect = null;
		$this->options['wpxa_settings'] = Settings::defaults();

		$pages = &$this->menu_pages;
		Functions\when( 'add_menu_page' )->alias(
			static function ( ...$args ) use ( &$pages ) {
				$pages[] = $args;
				return 'toplevel_page_wpxa-settings';
			}
		);
		Functions\when( 'add_options_page' )->alias(
			static function () {
				throw new \RuntimeException( 'add_options_page must not be used for the settings menu' );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url = '' ) {
				if ( is_array( $args ) ) {
					return (string) $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
				}
				return (string) $url;
			}
		);
		$redirect = &$this->last_redirect;
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) use ( &$redirect ) {
				$redirect = array( 'url' => (string) $url );
				return true;
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function ( $message = '' ) {
				throw new \RuntimeException( (string) $message );
			}
		);
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'settings_fields' )->justReturn( null );
		Functions\when( 'submit_button' )->justReturn( null );
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( $url ) {
				return (string) $url;
			}
		);
		Functions\when( 'wp_kses' )->alias(
			static function ( $content ) {
				return (string) $content;
			}
		);
	}

	private function settings(): Settings {
		return new Settings( new Crypto() );
	}

	public function test_is_pro_active_defaults_and_filter(): void {
		$this->assertFalse( Settings::is_pro_active() );

		add_filter( 'wpxa_is_pro_active', static fn() => true );
		$this->assertTrue( Settings::is_pro_active() );
	}

	public function test_add_menu_registers_top_level_page(): void {
		$this->settings()->add_menu();

		$this->assertCount( 1, $this->menu_pages );
		$args = $this->menu_pages[0];
		$this->assertSame( 'RadianceLux Article Publisher for X', $args[0] );
		$this->assertSame( 'RadianceLux', $args[1] );
		$this->assertSame( 'manage_options', $args[2] );
		$this->assertSame( Settings::PAGE, $args[3] );
		$this->assertSame( 58, $args[6] );
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', (string) $args[5] );
	}

	public function test_page_title_filter(): void {
		add_filter(
			'wpxa_settings_page_title',
			static function () {
				return 'X Articles Publisher Pro';
			}
		);
		$this->assertSame( 'X Articles Publisher Pro', Settings::page_title() );
	}

	public function test_settings_tabs_include_upgrade_unless_pro(): void {
		$tabs = $this->settings()->settings_tabs();
		$this->assertArrayHasKey( 'connection', $tabs );
		$this->assertArrayHasKey( 'publishing', $tabs );
		$this->assertArrayHasKey( 'upgrade', $tabs );
		$this->assertTrue( $tabs['connection']['has_save_button'] );
		$this->assertTrue( $tabs['publishing']['has_save_button'] );
		$this->assertFalse( $tabs['upgrade']['has_save_button'] );

		add_filter( 'wpxa_is_pro_active', static fn() => true );
		$tabs = $this->settings()->settings_tabs();
		$this->assertArrayNotHasKey( 'upgrade', $tabs );
	}

	public function test_custom_tabs_default_has_save_button_false(): void {
		add_filter(
			'wpxa_settings_tabs',
			static function ( array $tabs ) {
				$tabs['accounts'] = array(
					'id'      => 'accounts',
					'label'   => 'Accounts',
					'enabled' => true,
				);
				return $tabs;
			}
		);
		$tabs = $this->settings()->settings_tabs();
		$this->assertFalse( $tabs['accounts']['has_save_button'] );
	}

	public function test_public_post_type_slugs_exclude_attachment(): void {
		Functions\when( 'get_post_types' )->justReturn(
			array(
				'post'       => 'post',
				'page'       => 'page',
				'attachment' => 'attachment',
			)
		);
		$slugs = $this->settings()->public_post_type_slugs();
		$this->assertContains( 'post', $slugs );
		$this->assertContains( 'page', $slugs );
		$this->assertNotContains( 'attachment', $slugs );
	}

	public function test_settings_url_points_at_admin_php(): void {
		$url = Settings::settings_url( array( 'tab' => 'publishing' ) );
		$this->assertStringContainsString( 'admin.php', $url );
		$this->assertStringContainsString( 'page=wpxa-settings', $url );
		$this->assertStringContainsString( 'tab=publishing', $url );
		$this->assertStringNotContainsString( 'options-general.php', $url );
	}

	public function test_legacy_redirect_method_targets_admin_php(): void {
		$path = WPXA_DIR . 'includes/Admin/class-wpxa-settings.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertStringContainsString( 'function maybe_redirect_legacy_settings', $src );
		$this->assertStringContainsString( "options-general.php' !== \$pagenow", $src );
		$this->assertStringContainsString( "admin_url( 'admin.php' )", $src );
		$this->assertStringContainsString( 'wp_safe_redirect', $src );
	}

	public function test_plugin_action_links_include_settings_and_upgrade(): void {
		$links = $this->settings()->plugin_action_links( array( 'deactivate' => '<a>Deactivate</a>' ) );
		$this->assertArrayHasKey( 0, array_values( $links ) );
		$joined = implode( ' ', $links );
		$this->assertStringContainsString( 'Settings', $joined );
		$this->assertStringContainsString( 'admin.php', $joined );
		$this->assertStringContainsString( 'Upgrade to Pro', $joined );
		$this->assertStringContainsString( 'xarticles.pub/#pricing', $joined );
		$this->assertStringContainsString( 'noopener noreferrer', $joined );

		add_filter( 'wpxa_is_pro_active', static fn() => true );
		$links = $this->settings()->plugin_action_links( array() );
		$joined = implode( ' ', $links );
		$this->assertStringContainsString( 'Settings', $joined );
		$this->assertStringNotContainsString( 'Upgrade to Pro', $joined );
	}

	public function test_sanitize_connection_tab_does_not_wipe_publishing(): void {
		$crypto = new Crypto();
		$this->options['wpxa_settings'] = array_merge(
			Settings::defaults(),
			array(
				'client_id'         => 'old',
				'client_secret'     => $crypto->encrypt( 'sec' ),
				'post_types'        => array( 'post', 'page' ),
				'default_mode'      => 'draft',
				'canonical_footer'  => true,
				'crosslink_enabled' => true,
			)
		);

		$_POST['wpxa_active_tab'] = 'connection';
		$settings                 = new Settings( $crypto );
		$out                      = $settings->sanitize(
			array(
				'client_id'     => 'new-id',
				'client_secret' => '',
			)
		);

		$this->assertSame( 'new-id', $out['client_id'] );
		$this->assertSame( array( 'post', 'page' ), $out['post_types'] );
		$this->assertSame( 'draft', $out['default_mode'] );
		$this->assertTrue( $out['canonical_footer'] );
		$this->assertTrue( $out['crosslink_enabled'] );
		unset( $_POST['wpxa_active_tab'] );
	}

	public function test_menu_icon_is_monochrome_svg_data_uri(): void {
		$icon = Settings::menu_icon();
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $icon );
		$raw = base64_decode( substr( $icon, strlen( 'data:image/svg+xml;base64,' ) ), true );
		$this->assertIsString( $raw );
		$this->assertStringContainsString( 'fill="#a7aaad"', $raw );
		$this->assertStringContainsString( '<svg', $raw );
	}

	public function test_oauth_redirect_uri_unchanged(): void {
		$this->assertSame(
			'http://example.test/wp-admin/admin-post.php?action=wpxa_oauth_callback',
			\WPXA\Auth\OAuth::redirect_uri()
		);
	}

	public function test_render_page_calls_settings_errors(): void {
		$path = WPXA_DIR . 'includes/Admin/class-wpxa-settings.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertMatchesRegularExpression( '/settings_errors\s*\(\s*\)/', $src );
	}

	public function test_upgrade_tab_lists_free_auto_publish(): void {
		$path = WPXA_DIR . 'includes/Admin/class-wpxa-settings.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );

		$pos = strpos( $src, "__( 'Auto-publish on WordPress publish'" );
		$this->assertNotFalse( $pos );
		$snippet = substr( $src, $pos, 420 );
		$this->assertStringContainsString( "__( 'Yes', 'radiancelux-article-publisher-for-x' )", $snippet );
		$this->assertDoesNotMatchRegularExpression(
			"/Auto-publish on WordPress publish[\s\S]{0,280}__\(\s*'—'/",
			$snippet
		);
	}

	public function test_enqueue_assets_loads_settings_script_with_saving_i18n(): void {
		/** @var array<int,array<int,mixed>> $styles */
		$styles = array();
		/** @var array<int,array<int,mixed>> $scripts */
		$scripts = array();
		/** @var array<int,array<int,mixed>> $localized */
		$localized = array();

		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( ...$args ) use ( &$styles ) {
				$styles[] = $args;
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( ...$args ) use ( &$scripts ) {
				$scripts[] = $args;
			}
		);
		Functions\when( 'wp_localize_script' )->alias(
			static function ( ...$args ) use ( &$localized ) {
				$localized[] = $args;
			}
		);

		// v1.1.3 top-level menu → hook_suffix is toplevel_page_wpxa-settings.
		$this->assertSame( 'wpxa-settings', Settings::PAGE );
		$this->settings()->enqueue_assets( 'toplevel_page_' . Settings::PAGE );

		$this->assertNotEmpty( $styles );
		$this->assertSame( 'wpxa-admin', $styles[0][0] );

		$this->assertCount( 1, $scripts );
		$this->assertSame( 'wpxa-admin-settings', $scripts[0][0] );
		$this->assertStringContainsString( 'assets/js/admin-settings.js', (string) $scripts[0][1] );
		$this->assertTrue( (bool) $scripts[0][4] );

		$this->assertCount( 1, $localized );
		$this->assertSame( 'wpxa-admin-settings', $localized[0][0] );
		$this->assertSame( 'wpxaAdminSettings', $localized[0][1] );
		$this->assertIsArray( $localized[0][2] );
		$this->assertSame( 'Saving…', $localized[0][2]['i18n']['saving'] );

		$styles    = array();
		$scripts   = array();
		$localized = array();
		$this->settings()->enqueue_assets( 'index.php' );
		$this->assertSame( array(), $styles );
		$this->assertSame( array(), $scripts );
		$this->assertSame( array(), $localized );

		// Legacy Settings → options-general.php hook must not enqueue.
		$this->settings()->enqueue_assets( 'settings_page_' . Settings::PAGE );
		$this->assertSame( array(), $styles );
		$this->assertSame( array(), $scripts );
		$this->assertSame( array(), $localized );
	}

	public function test_connection_tab_renders_managed_addon_and_dev_guide_links(): void {
		$html = $this->render_connection_fields_html();

		$this->assertStringContainsString( 'https://xarticles.pub/?managed=1#pricing', $html );
		$this->assertStringContainsString( 'Skip dev setup with Pro + the optional Managed add-on (+$10/mo)', $html );
		$this->assertStringContainsString( 'https://xarticles.pub/docs/x-developer-app', $html );
		$this->assertStringContainsString( 'Follow the step-by-step X Developer Console guide', $html );
		$this->assertStringContainsString( 'Need help finding your OAuth 2.0 Client ID and Client Secret?', $html );

		// General Pro upgrade links stay on the plain pricing hash (no managed pre-toggle).
		$this->assertSame( 'https://xarticles.pub/#pricing', Settings::PRICING_URL );
		$this->assertSame( 'https://xarticles.pub/?managed=1#pricing', Settings::MANAGED_PRICING_URL );
		$this->assertSame( 'https://xarticles.pub/docs/x-developer-app', Settings::DEV_APP_DOCS_URL );
	}

	public function test_connection_tab_hides_managed_upsell_when_pro_active(): void {
		add_filter( 'wpxa_is_pro_active', static fn() => true );
		$html = $this->render_connection_fields_html();

		$this->assertStringNotContainsString( 'https://xarticles.pub/?managed=1#pricing', $html );
		$this->assertStringContainsString( 'https://xarticles.pub/docs/x-developer-app', $html );
	}

	public function test_save_settings_markup_includes_spinner_beside_submit(): void {
		$path = WPXA_DIR . 'includes/Admin/class-wpxa-settings.php';
		$src  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $src );
		$this->assertStringContainsString( 'class="wpxa-settings-form"', $src );
		$this->assertStringContainsString( 'class="submit"', $src );
		$this->assertStringContainsString( '<span class="spinner wpxa-save-spinner" aria-hidden="true"></span>', $src );
		$this->assertMatchesRegularExpression(
			"/submit_button\s*\(\s*__\(\s*'Save settings',\s*'radiancelux-article-publisher-for-x'\s*\)\s*,\s*'primary'\s*,\s*'submit'\s*,\s*false\s*\)/",
			$src
		);
		$this->assertStringContainsString( "'toplevel_page_' . self::PAGE", $src );
	}

	/**
	 * Capture Connection tab credential panel HTML.
	 */
	private function render_connection_fields_html(): string {
		$settings = $this->settings();
		$method   = new \ReflectionMethod( Settings::class, 'render_connection_fields' );
		$method->setAccessible( true );

		ob_start();
		$method->invoke( $settings );
		$html = (string) ob_get_clean();

		$this->assertNotSame( '', $html );
		return $html;
	}
}
