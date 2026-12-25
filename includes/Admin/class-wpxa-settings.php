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

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers Settings → X Articles Publisher.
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
			'client_id'             => '',
			'client_secret'         => '',
			'post_types'            => array( 'post' ),
			'default_mode'          => 'manual',
			'canonical_footer'      => false,
			'crosslink_enabled'     => false,
			'crosslink_auto_append' => false,
			'kh_publish_toc_parents'=> false,
			'api_base'              => self::OFFICIAL_API_BASE,
		);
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
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Add settings submenu.
	 */
	public function add_menu(): void {
		add_options_page(
			__( 'X Articles Publisher', 'x-articles-publisher' ),
			__( 'X Articles Publisher', 'x-articles-publisher' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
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
	 * Enqueue admin CSS on the settings page.
	 *
	 * @param string $hook Current admin hook.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'wpxa-admin',
			WPXA_URL . 'assets/css/admin.css',
			array(),
			WPXA_VERSION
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

		$settings = array_merge( self::defaults(), $stored );
		$encrypted = (string) ( $settings['client_secret'] ?? '' );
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
		$settings['api_base'] = self::normalize_api_base(
			(string) ( $settings['api_base'] ?: self::OFFICIAL_API_BASE )
		);

		return $settings;
	}

	/**
	 * Sanitize settings on save.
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
			$mode = sanitize_key( (string) $input['default_mode'] );
			$out['default_mode'] = in_array( $mode, self::MODES, true ) ? $mode : 'manual';
		}

		// Unchecked checkboxes are omitted from POST; treat missing as false on save.
		$out['canonical_footer']        = ! empty( $input['canonical_footer'] );
		$out['crosslink_enabled']       = ! empty( $input['crosslink_enabled'] );
		$out['crosslink_auto_append']   = ! empty( $input['crosslink_auto_append'] );
		$out['kh_publish_toc_parents']  = ! empty( $input['kh_publish_toc_parents'] );

		if ( isset( $input['api_base'] ) ) {
			$out['api_base'] = self::normalize_api_base( (string) $input['api_base'] );
		}

		return $out;
	}

	/**
	 * Public post type slugs available for publishing.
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
		sort( $slugs );
		return $slugs;
	}

	/**
	 * Settings page tabs (filterable for Pro).
	 *
	 * @return array<string,array{id:string,label:string,enabled:bool}>
	 */
	public function settings_tabs(): array {
		$tabs = array(
			'connection' => array(
				'id'      => 'connection',
				'label'   => __( 'Connection', 'x-articles-publisher' ),
				'enabled' => true,
			),
			'publishing' => array(
				'id'      => 'publishing',
				'label'   => __( 'Publishing', 'x-articles-publisher' ),
				'enabled' => true,
			),
		);

		/**
		 * Filter settings page tabs.
		 *
		 * Pro add-ons may append tabs. The free plugin contains no Pro/locked settings UI.
		 *
		 * @param array<string,array{id:string,label:string,enabled:bool}> $tabs Tabs keyed by id.
		 */
		$filtered = apply_filters( 'wpxa_settings_tabs', $tabs );
		if ( ! is_array( $filtered ) ) {
			return $tabs;
		}

		$out = array();
		foreach ( $filtered as $key => $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}
			$id = isset( $tab['id'] ) ? sanitize_key( (string) $tab['id'] ) : sanitize_key( (string) $key );
			if ( '' === $id ) {
				continue;
			}
			$out[ $id ] = array(
				'id'      => $id,
				'label'   => isset( $tab['label'] ) ? (string) $tab['label'] : $id,
				'enabled' => ! array_key_exists( 'enabled', $tab ) || ! empty( $tab['enabled'] ),
			);
		}

		return $out;
	}

	/**
	 * Render the settings page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'x-articles-publisher' ) );
		}

		$settings         = $this->get();
		$tokens           = ( new Token_Store( $this->crypto ) )->get();
		$accounts         = Accounts::list();
		$connected        = Accounts::is_connected();
		$token_connected  = '' !== $tokens['access_token'];
		$connected_label  = '';
		if ( $token_connected && '' !== $tokens['username'] ) {
			$connected_label = (string) $tokens['username'];
		} elseif ( ! empty( $accounts[0]['username'] ) ) {
			$connected_label = (string) $accounts[0]['username'];
		} elseif ( ! empty( $accounts[0]['label'] ) ) {
			$connected_label = ltrim( (string) $accounts[0]['label'], '@' );
		}
		$has_secret = '' !== $settings['client_secret'];
		$redirect   = OAuth::redirect_uri();
		$tabs       = $this->settings_tabs();
		$active     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $active || empty( $tabs[ $active ]['enabled'] ) ) {
			foreach ( $tabs as $tab_id => $tab ) {
				if ( ! empty( $tab['enabled'] ) ) {
					$active = $tab_id;
					break;
				}
			}
		}
		// Free panels stay visible together so credentials + publishing remain actionable
		// (and E2E can reach #wpxa_default_mode). Only hide them when a Pro-only tab is active.
		$core_tabs      = array( 'connection', 'publishing' );
		$show_core_panels = in_array( $active, $core_tabs, true ) || empty( $tabs[ $active ] );
		?>
		<div class="wrap wpxa-settings">
			<h1><?php echo esc_html__( 'X Articles Publisher', 'x-articles-publisher' ); ?></h1>
			<p class="description">
				<?php echo esc_html__( 'Connect your X Developer App to publish WordPress content as native X Articles. This plugin sends post titles, content, and media to the X API (api.x.com), a third-party service.', 'x-articles-publisher' ); ?>
			</p>

			<?php if ( count( $tabs ) > 1 ) : ?>
				<nav class="nav-tab-wrapper wpxa-settings-tabs" aria-label="<?php echo esc_attr__( 'X Articles Publisher settings tabs', 'x-articles-publisher' ); ?>">
					<?php foreach ( $tabs as $tab_id => $tab ) : ?>
						<?php if ( empty( $tab['enabled'] ) ) : ?>
							<?php continue; ?>
						<?php endif; ?>
						<a
							href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => $tab_id ), admin_url( 'options-general.php' ) ) ); ?>"
							class="nav-tab <?php echo $active === $tab_id ? 'nav-tab-active' : ''; ?>"
						>
							<?php echo esc_html( (string) $tab['label'] ); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<form method="post" action="options.php" class="wpxa-settings-form">
				<?php settings_fields( 'wpxa_settings_group' ); ?>
				<input type="hidden" name="wpxa_active_tab" value="<?php echo esc_attr( $active ); ?>" />

				<div class="wpxa-settings-panel<?php echo 'connection' === $active ? ' is-active' : ''; ?>" data-wpxa-tab="connection" <?php echo $show_core_panels ? '' : 'hidden'; ?>>
				<h2><?php echo esc_html__( 'X Developer App', 'x-articles-publisher' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="wpxa_client_id"><?php echo esc_html__( 'Client ID', 'x-articles-publisher' ); ?></label>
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
							<label for="wpxa_client_secret"><?php echo esc_html__( 'Client Secret', 'x-articles-publisher' ); ?></label>
						</th>
						<td>
							<input
								type="password"
								class="regular-text"
								id="wpxa_client_secret"
								name="<?php echo esc_attr( self::OPTION ); ?>[client_secret]"
								value="<?php echo $has_secret ? '********' : ''; ?>"
								autocomplete="new-password"
								placeholder="<?php echo $has_secret ? esc_attr__( 'Saved — leave blank to keep', 'x-articles-publisher' ) : ''; ?>"
							/>
							<p class="description">
								<?php echo esc_html__( 'Stored encrypted. Leave blank when saving to keep the existing secret.', 'x-articles-publisher' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Redirect URI', 'x-articles-publisher' ); ?></th>
						<td>
							<code class="wpxa-redirect-uri"><?php echo esc_html( $redirect ); ?></code>
							<p class="description">
								<?php echo esc_html__( 'Register this exact URI in the X Developer Console.', 'x-articles-publisher' ); ?>
							</p>
						</td>
					</tr>
				</table>
				</div>

				<div class="wpxa-settings-panel<?php echo 'publishing' === $active ? ' is-active' : ''; ?>" data-wpxa-tab="publishing" <?php echo $show_core_panels ? '' : 'hidden'; ?>>
				<h2><?php echo esc_html__( 'Publishing', 'x-articles-publisher' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Post types', 'x-articles-publisher' ); ?></th>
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
								<?php echo esc_html__( 'Enable public post types to publish as X Articles. Includes kh_short_story when KH Author Suite is active.', 'x-articles-publisher' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="wpxa_default_mode"><?php echo esc_html__( 'Default mode', 'x-articles-publisher' ); ?></label>
						</th>
						<td>
							<select id="wpxa_default_mode" name="<?php echo esc_attr( self::OPTION ); ?>[default_mode]">
								<option value="manual" <?php selected( $settings['default_mode'], 'manual' ); ?>>
									<?php echo esc_html__( 'Manual', 'x-articles-publisher' ); ?>
								</option>
								<option value="draft" <?php selected( $settings['default_mode'], 'draft' ); ?>>
									<?php echo esc_html__( 'Create X draft', 'x-articles-publisher' ); ?>
								</option>
								<option value="publish" <?php selected( $settings['default_mode'], 'publish' ); ?>>
									<?php echo esc_html__( 'Publish to X', 'x-articles-publisher' ); ?>
								</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Canonical footer', 'x-articles-publisher' ); ?></th>
						<td>
							<label>
								<input
									type="checkbox"
									name="<?php echo esc_attr( self::OPTION ); ?>[canonical_footer]"
									value="1"
									<?php checked( $settings['canonical_footer'] ); ?>
								/>
								<?php echo esc_html__( 'Append “Originally published at …” with a link to the WordPress permalink', 'x-articles-publisher' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Cross-link', 'x-articles-publisher' ); ?></th>
						<td>
							<label class="wpxa-checkbox">
								<input
									type="checkbox"
									name="<?php echo esc_attr( self::OPTION ); ?>[crosslink_enabled]"
									value="1"
									<?php checked( $settings['crosslink_enabled'] ); ?>
								/>
								<?php echo esc_html__( 'Enable “Read & Discuss on X” shortcode, block, and link output', 'x-articles-publisher' ); ?>
							</label>
							<label class="wpxa-checkbox">
								<input
									type="checkbox"
									name="<?php echo esc_attr( self::OPTION ); ?>[crosslink_auto_append]"
									value="1"
									<?php checked( $settings['crosslink_auto_append'] ); ?>
								/>
								<?php echo esc_html__( 'Automatically append the cross-link to the content (off by default)', 'x-articles-publisher' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'KH Author Suite', 'x-articles-publisher' ); ?></th>
						<td>
							<label>
								<input
									type="checkbox"
									name="<?php echo esc_attr( self::OPTION ); ?>[kh_publish_toc_parents]"
									value="1"
									<?php checked( $settings['kh_publish_toc_parents'] ); ?>
								/>
								<?php echo esc_html__( 'Allow publishing TOC parent short stories (skipped by default)', 'x-articles-publisher' ); ?>
							</label>
						</td>
					</tr>
				</table>
				</div>

				<?php
				/**
				 * Render extra settings tab bodies registered by Pro via wpxa_settings_tabs.
				 *
				 * Free plugin always keeps connection + publishing fields in the form
				 * (inactive panels use the hidden attribute) so saves never wipe sibling tabs.
				 *
				 * @param string                                                      $active Active tab id.
				 * @param array<string,array{id:string,label:string,enabled:bool}> $tabs   Tabs map.
				 */
				do_action( 'wpxa_render_settings_tab', $active, $tabs );
				?>

				<?php submit_button( __( 'Save settings', 'x-articles-publisher' ) ); ?>
			</form>

			<div class="wpxa-settings-panel<?php echo 'connection' === $active ? ' is-active' : ''; ?>" data-wpxa-tab="connection" <?php echo $show_core_panels ? '' : 'hidden'; ?>>
			<hr />

			<h2><?php echo esc_html__( 'Connection', 'x-articles-publisher' ); ?></h2>
			<div class="wpxa-connection">
				<p>
					<?php if ( $connected ) : ?>
						<span class="wpxa-status wpxa-status--ok">
							<?php
							echo esc_html(
								'' !== $connected_label
									? sprintf(
										/* translators: %s: X username */
										__( 'Connected as @%s', 'x-articles-publisher' ),
										$connected_label
									)
									: __( 'Connected', 'x-articles-publisher' )
							);
							?>
						</span>
					<?php else : ?>
						<span class="wpxa-status wpxa-status--off"><?php echo esc_html__( 'Not connected', 'x-articles-publisher' ); ?></span>
					<?php endif; ?>
				</p>

				<p class="wpxa-actions">
					<?php if ( ! $connected ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . OAuth::ACTION_CONNECT ), OAuth::ACTION_CONNECT ) ); ?>">
							<?php echo esc_html__( 'Connect to X', 'x-articles-publisher' ); ?>
						</a>
					<?php elseif ( $token_connected ) : ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . OAuth::ACTION_TEST ), OAuth::ACTION_TEST ) ); ?>">
							<?php echo esc_html__( 'Test connection', 'x-articles-publisher' ); ?>
						</a>
						<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . OAuth::ACTION_DISCONNECT ), OAuth::ACTION_DISCONNECT ) ); ?>">
							<?php echo esc_html__( 'Disconnect', 'x-articles-publisher' ); ?>
						</a>
					<?php endif; ?>
				</p>
			</div>
			</div>
		</div>
		<?php
	}
}
