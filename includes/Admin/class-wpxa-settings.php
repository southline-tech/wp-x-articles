<?php
/**
 * Settings page and option sanitization.
 *
 * @package WPXA
 */

namespace WPXA\Admin;

use WPXA\Auth\Accounts;
use WPXA\Auth\Crypto;
use WPXA\Auth\OAuth;
use WPXA\Auth\Token_Store;
use WPXA\Compat\Kh_Author_Suite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the top-level X Articles admin menu and settings UI.
 */
final class Settings {

	public const OPTION = 'wpxa_settings';
	public const PAGE   = 'wpxa-settings';

	public const MODES = array( 'publish', 'draft', 'manual' );

	/**
	 * Official X API host. Custom bases require WPXA_ALLOW_CUSTOM_API_BASE.
	 */
	public const OFFICIAL_API_BASE = 'https://api.x.com';

	/**
	 * Pro pricing / upgrade URL (WordPress.org Guideline 11 compliant placement).
	 */
	public const PRICING_URL = 'https://xarticles.pub/#pricing';

	/**
	 * Pricing URL with the optional Managed (+$10/mo) add-on pre-toggled.
	 */
	public const MANAGED_PRICING_URL = 'https://xarticles.pub/?managed=1#pricing';

	/**
	 * Step-by-step X Developer Console OAuth app setup guide.
	 */
	public const DEV_APP_DOCS_URL = 'https://xarticles.pub/docs/x-developer-app';

	/**
	 * Crypto for client_secret.
	 *
	 * @var Crypto
	 */
	private Crypto $crypto;

	/**
	 * @param Crypto|null $crypto Optional crypto.
	 */
	public function __construct( ?Crypto $crypto = null ) {
		$this->crypto = $crypto ?? new Crypto();
	}

	/**
	 * Default settings array.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'client_id'              => '',
			'client_secret'          => '',
			'post_types'             => array( 'post' ),
			'default_mode'           => 'manual',
			'canonical_footer'       => false,
			'crosslink_enabled'      => false,
			'crosslink_auto_append'  => false,
			'kh_publish_toc_parents' => false,
			'api_base'               => self::OFFICIAL_API_BASE,
		);
	}

	/**
	 * Whether the Pro add-on is active (filterable).
	 */
	public static function is_pro_active(): bool {
		/**
		 * Filter whether X Articles Publisher Pro is active.
		 *
		 * @param bool $active Whether Pro is considered active.
		 */
		return (bool) apply_filters( 'wpxa_is_pro_active', defined( 'WPXAP_VERSION' ) );
	}

	/**
	 * Admin URL for the settings screen.
	 *
	 * @param array<string,string> $args Optional query args (e.g. tab).
	 */
	public static function settings_url( array $args = array() ): string {
		$args = array_merge( array( 'page' => self::PAGE ), $args );
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Filterable settings page title.
	 */
	public static function page_title(): string {
		/**
		 * Filter the settings page <h1> / menu page title.
		 *
		 * Pro may return "X Articles Publisher Pro".
		 *
		 * @param string $title Page title.
		 */
		$title = (string) apply_filters(
			'wpxa_settings_page_title',
			__( 'RadianceLux Article Publisher for X', 'radiancelux-article-publisher-for-x' )
		);
		return '' !== $title ? $title : __( 'RadianceLux Article Publisher for X', 'radiancelux-article-publisher-for-x' );
	}

	/**
	 * Whether non-official api_base values are permitted (tests / local mocks).
	 */
	public static function allow_custom_api_base(): bool {
		if ( defined( 'WPXA_ALLOW_CUSTOM_API_BASE' ) && WPXA_ALLOW_CUSTOM_API_BASE ) {
			return true;
		}

		/**
		 * Filter whether a custom api_base is allowed.
		 *
		 * Prefer defining WPXA_ALLOW_CUSTOM_API_BASE in wp-config / mu-plugins.
		 *
		 * @param bool $allow Whether custom bases are allowed.
		 */
		return (bool) apply_filters( 'wpxa_allow_custom_api_base', false );
	}

	/**
	 * Normalize and allowlist an API base URL.
	 *
	 * @param string $base Candidate base URL.
	 */
	public static function normalize_api_base( string $base ): string {
		$base = untrailingslashit( esc_url_raw( $base ) );
		if ( '' === $base ) {
			return self::OFFICIAL_API_BASE;
		}
		if ( self::OFFICIAL_API_BASE === $base ) {
			return $base;
		}
		if ( self::allow_custom_api_base() ) {
			return $base;
		}
		return self::OFFICIAL_API_BASE;
	}

	/**
	 * Resolve the effective API base (settings → filter → allowlist).
	 *
	 * @param string $from_settings Stored / default api_base.
	 */
	public static function resolve_api_base( string $from_settings ): string {
		$filtered = (string) apply_filters( 'wpxa_api_base', $from_settings );
		return self::normalize_api_base( $filtered );
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_legacy_settings' ), 1 );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . WPXA_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Top-level X Articles menu.
	 */
	public function add_menu(): void {
		add_menu_page(
			self::page_title(),
			__( 'RadianceLux', 'radiancelux-article-publisher-for-x' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' ),
			self::menu_icon(),
			58
		);
	}

	/**
	 * Monochrome dashicon: ink page + send motif (admin-scheme compatible).
	 */
	public static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" d="M4.5 2.5A1.5 1.5 0 0 0 3 4v12a1.5 1.5 0 0 0 1.5 1.5h7.2c.2 0 .39-.08.53-.22l3.55-3.55c.14-.14.22-.33.22-.53V4A1.5 1.5 0 0 0 14.5 2.5h-10zm7.75 11.85V16H4.5V4h10v7.85h-1.75a.5.5 0 0 0-.5.5z"/><path fill="#a7aaad" d="M11.15 8.2 16.5 6.1l-1.55 5.4-1.65-1.65-2.35 2.35-.95-.95 2.35-2.35z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Menu icon data-URI.
	}

	/**
	 * Redirect Settings → X Articles Publisher bookmarks to the top-level menu.
	 */
	public function maybe_redirect_legacy_settings(): void {
		global $pagenow;

		if ( ! is_string( $pagenow ) || 'options-general.php' !== $pagenow ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy URL redirect.
		if ( ! isset( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( (string) $_GET['page'] ) ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$args      = array( 'page' => self::PAGE );
		$preserve  = array( 'tab', 'wpxa_status', 'wpxa_detail', 'settings-updated' );
		foreach ( $preserve as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! isset( $_GET[ $key ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Plugins list row actions.
	 *
	 * @param array<string,string> $links Existing links.
	 * @return array<string,string>
	 */
	public function plugin_action_links( array $links ): array {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::settings_url() ),
			esc_html__( 'Settings', 'radiancelux-article-publisher-for-x' )
		);
		array_unshift( $links, $settings );

		if ( ! self::is_pro_active() ) {
			$links['wpxa_upgrade'] = sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( self::PRICING_URL ),
				esc_html__( 'Upgrade to Pro', 'radiancelux-article-publisher-for-x' )
			);
		}

		return $links;
	}

	/**
	 * Register the option with sanitize callback.
	 */
	public function register_setting(): void {
		register_setting(
			'wpxa_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Enqueue admin CSS/JS on the settings page.
	 *
	 * @param string $hook Current admin hook.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'wpxa-admin',
			WPXA_URL . 'assets/css/admin.css',
			array(),
			WPXA_VERSION
		);

		wp_enqueue_script(
			'wpxa-admin-settings',
			WPXA_URL . 'assets/js/admin-settings.js',
			array(),
			WPXA_VERSION,
			true
		);

		wp_localize_script(
			'wpxa-admin-settings',
			'wpxaAdminSettings',
			array(
				'i18n' => array(
					'saving' => __( 'Saving…', 'radiancelux-article-publisher-for-x' ),
				),
			)
		);
	}

	/**
	 * Read merged settings (decrypting client_secret).
	 *
	 * @return array<string,mixed>
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$settings               = array_merge( self::defaults(), $stored );
		$encrypted              = (string) ( $settings['client_secret'] ?? '' );
		$settings['client_secret'] = $this->crypto->decrypt( $encrypted );

		$settings['post_types'] = array_values(
			array_filter(
				array_map( 'sanitize_key', (array) $settings['post_types'] )
			)
		);
		if ( empty( $settings['post_types'] ) ) {
			$settings['post_types'] = array( 'post' );
		}

		if ( ! in_array( (string) $settings['default_mode'], self::MODES, true ) ) {
			$settings['default_mode'] = 'manual';
		}

		$settings['canonical_footer']       = (bool) $settings['canonical_footer'];
		$settings['crosslink_enabled']      = (bool) $settings['crosslink_enabled'];
		$settings['crosslink_auto_append']  = (bool) $settings['crosslink_auto_append'];
		$settings['kh_publish_toc_parents'] = (bool) $settings['kh_publish_toc_parents'];
		$settings['api_base']               = self::normalize_api_base(
			(string) ( $settings['api_base'] ?: self::OFFICIAL_API_BASE )
		);

		return $settings;
	}

	/**
	 * Sanitize settings on save.
	 *
	 * Only updates fields belonging to the submitted tab so sibling tabs are not wiped.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$current = get_option( self::OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		$current = array_merge( self::defaults(), $current );

		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$out = $current;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Settings API verifies via options.php.
		$active_tab = isset( $_POST['wpxa_active_tab'] )
			? sanitize_key( wp_unslash( (string) $_POST['wpxa_active_tab'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: '';

		$saving_connection = ( 'connection' === $active_tab )
			|| isset( $input['client_id'] )
			|| array_key_exists( 'client_secret', $input );
		$saving_publishing = ( 'publishing' === $active_tab )
			|| isset( $input['post_types'] )
			|| isset( $input['default_mode'] );

		if ( $saving_connection ) {
			if ( isset( $input['client_id'] ) ) {
				$out['client_id'] = sanitize_text_field( (string) $input['client_id'] );
			}

			if ( array_key_exists( 'client_secret', $input ) ) {
				$secret = (string) $input['client_secret'];
				// Blank submit keeps the existing encrypted value.
				if ( '' !== $secret && '********' !== $secret ) {
					// update_option() → add_option() can sanitize twice on first save;
					// skip re-encrypting an already-encrypted payload.
					if ( $this->crypto->is_encrypted( $secret ) ) {
						$out['client_secret'] = $secret;
					} else {
						$out['client_secret'] = $this->crypto->encrypt( sanitize_text_field( $secret ) );
					}
				}
			}
		}

		if ( $saving_publishing ) {
			if ( isset( $input['post_types'] ) && is_array( $input['post_types'] ) ) {
				$allowed = $this->public_post_type_slugs();
				$picked  = array();
				foreach ( $input['post_types'] as $slug ) {
					$slug = sanitize_key( (string) $slug );
					if ( in_array( $slug, $allowed, true ) ) {
						$picked[] = $slug;
					}
				}
				$out['post_types'] = array_values( array_unique( $picked ) );
				if ( empty( $out['post_types'] ) ) {
					$out['post_types'] = array( 'post' );
				}
			}

			if ( isset( $input['default_mode'] ) ) {
				$mode                = sanitize_key( (string) $input['default_mode'] );
				$out['default_mode'] = in_array( $mode, self::MODES, true ) ? $mode : 'manual';
			}

			// Unchecked checkboxes are omitted from POST; treat missing as false on publishing save.
			$out['canonical_footer']       = ! empty( $input['canonical_footer'] );
			$out['crosslink_enabled']      = ! empty( $input['crosslink_enabled'] );
			$out['crosslink_auto_append']  = ! empty( $input['crosslink_auto_append'] );
			$out['kh_publish_toc_parents'] = ! empty( $input['kh_publish_toc_parents'] );
		}

		if ( isset( $input['api_base'] ) ) {
			$out['api_base'] = self::normalize_api_base( (string) $input['api_base'] );
		}

		return $out;
	}

	/**
	 * Public post type slugs available for publishing (excludes attachment).
	 *
	 * @return string[]
	 */
	public function public_post_type_slugs(): array {
		$types = get_post_types(
			array(
				'public' => true,
			),
			'names'
		);

		$slugs = array_values( array_map( 'strval', $types ) );
		$slugs = array_values(
			array_filter(
				$slugs,
				static function ( string $slug ): bool {
					return 'attachment' !== $slug;
				}
			)
		);
		sort( $slugs );
		return $slugs;
	}

	/**
	 * Settings page tabs (filterable for Pro).
	 *
	 * @return array<string,array{id:string,label:string,enabled:bool,has_save_button:bool}>
	 */
	public function settings_tabs(): array {
		$tabs = array(
			'connection' => array(
				'id'              => 'connection',
				'label'           => __( 'Connection', 'radiancelux-article-publisher-for-x' ),
				'enabled'         => true,
				'has_save_button' => true,
			),
			'publishing' => array(
				'id'              => 'publishing',
				'label'           => __( 'Publishing', 'radiancelux-article-publisher-for-x' ),
				'enabled'         => true,
				'has_save_button' => true,
			),
		);

		if ( ! self::is_pro_active() ) {
			$tabs['upgrade'] = array(
				'id'              => 'upgrade',
				'label'           => __( 'Upgrade to Pro', 'radiancelux-article-publisher-for-x' ),
				'enabled'         => true,
				'has_save_button' => false,
			);
		}

		/**
		 * Filter settings page tabs.
		 *
		 * Pro add-ons may append tabs. Custom tabs default to has_save_button=false.
		 *
		 * @param array<string,array{id:string,label:string,enabled:bool,has_save_button?:bool}> $tabs Tabs keyed by id.
		 */
		$filtered = apply_filters( 'wpxa_settings_tabs', $tabs );
		if ( ! is_array( $filtered ) ) {
			return $tabs;
		}

		$core_save = array( 'connection', 'publishing' );
		$out       = array();
		foreach ( $filtered as $key => $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}
			$id = isset( $tab['id'] ) ? sanitize_key( (string) $tab['id'] ) : sanitize_key( (string) $key );
			if ( '' === $id ) {
				continue;
			}
			$has_save = array_key_exists( 'has_save_button', $tab )
				? ! empty( $tab['has_save_button'] )
				: in_array( $id, $core_save, true );
			$out[ $id ] = array(
				'id'              => $id,
				'label'           => isset( $tab['label'] ) ? (string) $tab['label'] : $id,
				'enabled'         => ! array_key_exists( 'enabled', $tab ) || ! empty( $tab['enabled'] ),
				'has_save_button' => $has_save,
			);
		}

		return $out;
	}

	/**
	 * Render the settings page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'radiancelux-article-publisher-for-x' ) );
		}

		$tabs   = $this->settings_tabs();
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $active || empty( $tabs[ $active ]['enabled'] ) ) {
			foreach ( $tabs as $tab_id => $tab ) {
				if ( ! empty( $tab['enabled'] ) ) {
					$active = $tab_id;
					break;
				}
			}
		}
		if ( '' === $active ) {
			$active = 'connection';
		}

		$has_save = ! empty( $tabs[ $active ]['has_save_button'] );
		?>
		<div class="wrap wpxa-settings">
			<h1><?php echo esc_html( self::page_title() ); ?></h1>
			<?php
			// Required on top-level menu pages (unlike Settings → … screens).
			settings_errors();
			?>
			<p class="description">
				<?php echo esc_html__( 'Connect your X Developer App to publish WordPress content as native X Articles. This plugin sends post titles, content, and media to the X API (api.x.com), a third-party service.', 'radiancelux-article-publisher-for-x' ); ?>
			</p>

			<?php
			$enabled_tab_count = 0;
			foreach ( $tabs as $tab ) {
				if ( ! empty( $tab['enabled'] ) ) {
					++$enabled_tab_count;
				}
			}
			?>
			<?php if ( $enabled_tab_count > 1 ) : ?>
				<nav class="nav-tab-wrapper wpxa-settings-tabs" aria-label="<?php echo esc_attr__( 'RadianceLux settings tabs', 'radiancelux-article-publisher-for-x' ); ?>">
					<?php foreach ( $tabs as $tab_id => $tab ) : ?>
						<?php if ( empty( $tab['enabled'] ) ) : ?>
							<?php continue; ?>
						<?php endif; ?>
						<a
							href="<?php echo esc_url( self::settings_url( array( 'tab' => $tab_id ) ) ); ?>"
							class="nav-tab <?php echo $active === $tab_id ? 'nav-tab-active' : ''; ?>"
						>
							<?php echo esc_html( (string) $tab['label'] ); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<?php if ( $has_save ) : ?>
				<form method="post" action="options.php" class="wpxa-settings-form">
					<?php settings_fields( 'wpxa_settings_group' ); ?>
					<input type="hidden" name="wpxa_active_tab" value="<?php echo esc_attr( $active ); ?>" />
					<?php $this->render_active_tab_body( $active ); ?>
					<?php
					/**
					 * Render extra settings tab bodies registered by Pro via wpxa_settings_tabs.
					 *
					 * Invoked inside the Save form when the active tab has_save_button.
					 *
					 * @param string                                                                   $active Active tab id.
					 * @param array<string,array{id:string,label:string,enabled:bool,has_save_button:bool}> $tabs Tabs map.
					 */
					do_action( 'wpxa_render_settings_tab', $active, $tabs );
					?>
					<p class="submit">
						<?php
						submit_button(
							__( 'Save settings', 'radiancelux-article-publisher-for-x' ),
							'primary',
							'submit',
							false
						);
						?>
						<span class="spinner wpxa-save-spinner" aria-hidden="true"></span>
					</p>
				</form>
			<?php else : ?>
				<div class="wpxa-settings-panel is-active" data-wpxa-tab="<?php echo esc_attr( $active ); ?>">
					<?php $this->render_active_tab_body( $active ); ?>
					<?php
					/**
					 * Render extra settings tab bodies registered by Pro via wpxa_settings_tabs.
					 *
					 * Invoked outside a Save form when the active tab manages its own actions.
					 *
					 * @param string                                                                   $active Active tab id.
					 * @param array<string,array{id:string,label:string,enabled:bool,has_save_button:bool}> $tabs Tabs map.
					 */
					do_action( 'wpxa_render_settings_tab', $active, $tabs );
					?>
				</div>
			<?php endif; ?>

			<?php
			// Connection OAuth actions sit outside the credentials form.
			if ( 'connection' === $active ) {
				$this->render_connection_status();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render only the active tab’s fields / content.
	 *
	 * @param string $active Active tab id.
	 */
	private function render_active_tab_body( string $active ): void {
		switch ( $active ) {
			case 'connection':
				$this->render_connection_fields();
				break;
			case 'publishing':
				$this->render_publishing_fields();
				break;
			case 'upgrade':
				$this->render_upgrade_tab();
				break;
		}
	}

	/**
	 * Connection (BYO) credential fields.
	 */
	private function render_connection_fields(): void {
		$settings   = $this->get();
		$has_secret = '' !== $settings['client_secret'];
		$redirect   = OAuth::redirect_uri();
		?>
		<div class="wpxa-settings-panel is-active" data-wpxa-tab="connection">
			<h2><?php echo esc_html__( 'X Developer App', 'radiancelux-article-publisher-for-x' ); ?></h2>
			<?php if ( ! self::is_pro_active() ) : ?>
				<p class="description wpxa-upsell-note">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: Managed add-on pricing URL */
							__( 'Don\'t want to configure an X Developer App? <a href="%s" target="_blank" rel="noopener noreferrer">Skip dev setup with Pro + the optional Managed add-on (+$10/mo)</a>.', 'radiancelux-article-publisher-for-x' ),
							esc_url( self::MANAGED_PRICING_URL )
						),
						array(
							'a' => array(
								'href'   => true,
								'target' => true,
								'rel'    => true,
							),
						)
					);
					?>
				</p>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="wpxa_client_id"><?php echo esc_html__( 'Client ID', 'radiancelux-article-publisher-for-x' ); ?></label>
					</th>
					<td>
						<input
							type="text"
							class="regular-text"
							id="wpxa_client_id"
							name="<?php echo esc_attr( self::OPTION ); ?>[client_id]"
							value="<?php echo esc_attr( $settings['client_id'] ); ?>"
							autocomplete="off"
						/>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="wpxa_client_secret"><?php echo esc_html__( 'Client Secret', 'radiancelux-article-publisher-for-x' ); ?></label>
					</th>
					<td>
						<input
							type="password"
							class="regular-text"
							id="wpxa_client_secret"
							name="<?php echo esc_attr( self::OPTION ); ?>[client_secret]"
							value="<?php echo $has_secret ? '********' : ''; ?>"
							autocomplete="new-password"
							placeholder="<?php echo $has_secret ? esc_attr__( 'Saved — leave blank to keep', 'radiancelux-article-publisher-for-x' ) : ''; ?>"
						/>
						<p class="description">
							<?php echo esc_html__( 'Stored encrypted. Leave blank when saving to keep the existing secret.', 'radiancelux-article-publisher-for-x' ); ?>
						</p>
						<p class="description">
							<?php
							echo esc_html__( 'Need help finding your OAuth 2.0 Client ID and Client Secret? ', 'radiancelux-article-publisher-for-x' );
							printf(
								'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
								esc_url( self::DEV_APP_DOCS_URL ),
								esc_html__( 'Follow the step-by-step X Developer Console guide →', 'radiancelux-article-publisher-for-x' )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Redirect URI', 'radiancelux-article-publisher-for-x' ); ?></th>
					<td>
						<code class="wpxa-redirect-uri"><?php echo esc_html( $redirect ); ?></code>
						<p class="description">
							<?php echo esc_html__( 'Register this exact URI in the X Developer Console.', 'radiancelux-article-publisher-for-x' ); ?>
						</p>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Connection status + OAuth actions (outside the credentials form).
	 */
	private function render_connection_status(): void {
		$tokens          = ( new Token_Store( $this->crypto ) )->get();
		$accounts        = Accounts::list();
		$connected       = Accounts::is_connected();
		$token_connected = '' !== $tokens['access_token'];
		$connected_label = '';
		if ( $token_connected && '' !== $tokens['username'] ) {
			$connected_label = (string) $tokens['username'];
		} elseif ( ! empty( $accounts[0]['username'] ) ) {
			$connected_label = (string) $accounts[0]['username'];
		} elseif ( ! empty( $accounts[0]['label'] ) ) {
			$connected_label = ltrim( (string) $accounts[0]['label'], '@' );
		}
		?>
		<div class="wpxa-connection" data-wpxa-tab="connection">
			<hr />
			<h2><?php echo esc_html__( 'Account', 'radiancelux-article-publisher-for-x' ); ?></h2>
			<p>
				<?php if ( $connected ) : ?>
					<span class="wpxa-status wpxa-status--ok">
						<?php
						echo esc_html(
							'' !== $connected_label
								? sprintf(
									/* translators: %s: X username */
									__( 'Connected as @%s', 'radiancelux-article-publisher-for-x' ),
									$connected_label
								)
								: __( 'Connected', 'radiancelux-article-publisher-for-x' )
						);
						?>
					</span>
				<?php else : ?>
					<span class="wpxa-status wpxa-status--off"><?php echo esc_html__( 'Not connected', 'radiancelux-article-publisher-for-x' ); ?></span>
				<?php endif; ?>
			</p>

			<p class="wpxa-actions">
				<?php if ( ! $connected ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . OAuth::ACTION_CONNECT ), OAuth::ACTION_CONNECT ) ); ?>">
						<?php echo esc_html__( 'Connect to X', 'radiancelux-article-publisher-for-x' ); ?>
					</a>
				<?php elseif ( $token_connected ) : ?>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . OAuth::ACTION_TEST ), OAuth::ACTION_TEST ) ); ?>">
						<?php echo esc_html__( 'Test connection', 'radiancelux-article-publisher-for-x' ); ?>
					</a>
					<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . OAuth::ACTION_DISCONNECT ), OAuth::ACTION_DISCONNECT ) ); ?>">
						<?php echo esc_html__( 'Disconnect', 'radiancelux-article-publisher-for-x' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Publishing preference fields.
	 */
	private function render_publishing_fields(): void {
		$settings     = $this->get();
		$show_kh_opt  = Kh_Author_Suite::is_active();
		?>
		<div class="wpxa-settings-panel is-active" data-wpxa-tab="publishing">
			<h2><?php echo esc_html__( 'Publishing', 'radiancelux-article-publisher-for-x' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html__( 'Post types', 'radiancelux-article-publisher-for-x' ); ?></th>
					<td>
						<fieldset>
							<?php foreach ( $this->public_post_type_slugs() as $slug ) : ?>
								<label class="wpxa-checkbox">
									<input
										type="checkbox"
										name="<?php echo esc_attr( self::OPTION ); ?>[post_types][]"
										value="<?php echo esc_attr( $slug ); ?>"
										<?php checked( in_array( $slug, $settings['post_types'], true ) ); ?>
									/>
									<?php echo esc_html( $slug ); ?>
								</label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description">
							<?php echo esc_html__( 'Enable public post types to publish as X Articles. Includes kh_short_story when KH Author Suite is active.', 'radiancelux-article-publisher-for-x' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="wpxa_default_mode"><?php echo esc_html__( 'Default mode', 'radiancelux-article-publisher-for-x' ); ?></label>
					</th>
					<td>
						<select id="wpxa_default_mode" name="<?php echo esc_attr( self::OPTION ); ?>[default_mode]">
							<option value="manual" <?php selected( $settings['default_mode'], 'manual' ); ?>>
								<?php echo esc_html__( 'Manual', 'radiancelux-article-publisher-for-x' ); ?>
							</option>
							<option value="draft" <?php selected( $settings['default_mode'], 'draft' ); ?>>
								<?php echo esc_html__( 'Create X draft', 'radiancelux-article-publisher-for-x' ); ?>
							</option>
							<option value="publish" <?php selected( $settings['default_mode'], 'publish' ); ?>>
								<?php echo esc_html__( 'Publish to X', 'radiancelux-article-publisher-for-x' ); ?>
							</option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Canonical footer', 'radiancelux-article-publisher-for-x' ); ?></th>
					<td>
						<label>
							<input
								type="checkbox"
								name="<?php echo esc_attr( self::OPTION ); ?>[canonical_footer]"
								value="1"
								<?php checked( $settings['canonical_footer'] ); ?>
							/>
							<?php echo esc_html__( 'Append “Originally published at …” with a link to the WordPress permalink', 'radiancelux-article-publisher-for-x' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Cross-link', 'radiancelux-article-publisher-for-x' ); ?></th>
					<td>
						<label class="wpxa-checkbox">
							<input
								type="checkbox"
								name="<?php echo esc_attr( self::OPTION ); ?>[crosslink_enabled]"
								value="1"
								<?php checked( $settings['crosslink_enabled'] ); ?>
							/>
							<?php echo esc_html__( 'Enable “Read & Discuss on X” shortcode, block, and link output', 'radiancelux-article-publisher-for-x' ); ?>
						</label>
						<label class="wpxa-checkbox">
							<input
								type="checkbox"
								name="<?php echo esc_attr( self::OPTION ); ?>[crosslink_auto_append]"
								value="1"
								<?php checked( $settings['crosslink_auto_append'] ); ?>
							/>
							<?php echo esc_html__( 'Automatically append the cross-link to the content (off by default)', 'radiancelux-article-publisher-for-x' ); ?>
						</label>
					</td>
				</tr>
				<?php if ( $show_kh_opt ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html__( 'KH Author Suite', 'radiancelux-article-publisher-for-x' ); ?></th>
						<td>
							<label>
								<input
									type="checkbox"
									name="<?php echo esc_attr( self::OPTION ); ?>[kh_publish_toc_parents]"
									value="1"
									<?php checked( $settings['kh_publish_toc_parents'] ); ?>
								/>
								<?php echo esc_html__( 'Allow publishing TOC parent short stories (skipped by default)', 'radiancelux-article-publisher-for-x' ); ?>
							</label>
						</td>
					</tr>
				<?php endif; ?>
			</table>
		</div>
		<?php
	}

	/**
	 * Free → Pro upgrade comparison (hidden when Pro is active).
	 */
	private function render_upgrade_tab(): void {
		if ( self::is_pro_active() ) {
			return;
		}
		?>
		<div class="wpxa-upgrade">
			<h2><?php echo esc_html__( 'Upgrade to Pro', 'radiancelux-article-publisher-for-x' ); ?></h2>
			<p class="description">
				<?php echo esc_html__( 'Unlock automation, multi-account routing, and optional Managed hosting — while Free keeps full BYO X Developer App publishing.', 'radiancelux-article-publisher-for-x' ); ?>
			</p>

			<table class="widefat striped wpxa-upgrade-table">
				<thead>
					<tr>
						<th scope="col"><?php echo esc_html__( 'Feature', 'radiancelux-article-publisher-for-x' ); ?></th>
						<th scope="col"><?php echo esc_html__( 'Free', 'radiancelux-article-publisher-for-x' ); ?></th>
						<th scope="col"><?php echo esc_html__( 'Pro', 'radiancelux-article-publisher-for-x' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td><?php echo esc_html__( 'BYO X Developer App + Guided Setup Wizard', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Manual publish & Create X Draft', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Companion teaser posts', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Auto-publish on WordPress publish', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Multi-account routing', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( '—', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Bulk backfill', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( '—', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Yes', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Managed (“Skip dev setup”) add-on', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( '—', 'radiancelux-article-publisher-for-x' ); ?></td>
						<td><?php echo esc_html__( 'Optional +$10/mo', 'radiancelux-article-publisher-for-x' ); ?></td>
					</tr>
				</tbody>
			</table>

			<div class="wpxa-upgrade-pricing">
				<h3><?php echo esc_html__( 'Pro pricing', 'radiancelux-article-publisher-for-x' ); ?></h3>
				<ul>
					<li><?php echo esc_html__( 'Personal — $9/mo or $49/yr', 'radiancelux-article-publisher-for-x' ); ?></li>
					<li><?php echo esc_html__( 'Publisher — $19/mo or $99/yr', 'radiancelux-article-publisher-for-x' ); ?></li>
					<li><?php echo esc_html__( 'Agency — $39/mo or $199/yr', 'radiancelux-article-publisher-for-x' ); ?></li>
				</ul>
				<p>
					<?php echo esc_html__( 'Every Pro tier includes 40 link-free articles/mo, with $5 top-up packs for 50 more. Core Pro tiers work with BYO + the Guided Setup Wizard.', 'radiancelux-article-publisher-for-x' ); ?>
				</p>
				<p>
					<?php echo esc_html__( 'Managed (“Skip dev setup”) is an optional +$10/mo add-on on top of any Pro tier — not required for Pro features.', 'radiancelux-article-publisher-for-x' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::PRICING_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html__( 'View Pro pricing', 'radiancelux-article-publisher-for-x' ); ?>
					</a>
				</p>
			</div>
		</div>
		<?php
	}
}
