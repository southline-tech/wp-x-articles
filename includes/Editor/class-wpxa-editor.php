<?php
/**
 * Block Editor sidebar assets and Classic Editor meta box.
 *
 * @package WPXA
 */

namespace WPXA\Editor;

use WPXA\Admin\Settings;
use WPXA\Auth\Accounts;
use WPXA\Publish\Decision;
use WPXA\Publish\Meta;
use WPXA\Publish\Rest_Controller;
use WPXA\Publish\Teaser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers editor UI for enabled post types.
 */
final class Editor {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * @param Settings|null $settings Settings.
	 */
	public function __construct( ?Settings $settings = null ) {
		$this->settings = $settings ?? new Settings();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		// Priority 5: persist Classic meta before Publisher deferred publish (save_post @ 20).
		add_action( 'save_post', array( $this, 'save_meta_box' ), 5, 2 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_classic' ) );
	}

	/**
	 * Enabled post types from settings.
	 *
	 * @return string[]
	 */
	public function enabled_post_types(): array {
		$settings = $this->settings->get();
		$types    = isset( $settings['post_types'] ) && is_array( $settings['post_types'] )
			? $settings['post_types']
			: array( 'post' );
		return array_values( array_filter( array_map( 'sanitize_key', $types ) ) );
	}

	/**
	 * Editor panels available for Gutenberg / Classic (filterable for Pro).
	 *
	 * @param int $post_id Optional post id context.
	 * @return array<string,array{id:string,title:string,enabled:bool}>
	 */
	public function editor_panels( int $post_id = 0 ): array {
		$panels = array(
			'articles' => array(
				'id'      => 'articles',
				'title'   => __( 'X Articles', 'radiancelux-article-publisher-for-x' ),
				'enabled' => true,
			),
			'teaser'   => array(
				'id'      => 'teaser',
				'title'   => __( 'Companion Teaser', 'radiancelux-article-publisher-for-x' ),
				'enabled' => true,
			),
		);

		/**
		 * Filter editor panels shown in Gutenberg and Classic.
		 *
		 * Pro add-ons may append panels. The free plugin contains no Pro/locked UI.
		 *
		 * @param array<string,array{id:string,title:string,enabled:bool}> $panels  Panels keyed by id.
		 * @param int                                                        $post_id Post ID (0 when unknown).
		 */
		$filtered = apply_filters( 'wpxa_editor_panels', $panels, $post_id );
		if ( ! is_array( $filtered ) ) {
			return $panels;
		}

		$out = array();
		foreach ( $filtered as $key => $panel ) {
			if ( ! is_array( $panel ) ) {
				continue;
			}
			$id = isset( $panel['id'] ) ? sanitize_key( (string) $panel['id'] ) : sanitize_key( (string) $key );
			if ( '' === $id ) {
				continue;
			}
			$out[ $id ] = array(
				'id'      => $id,
				'title'   => isset( $panel['title'] ) ? (string) $panel['title'] : $id,
				'enabled' => ! array_key_exists( 'enabled', $panel ) || ! empty( $panel['enabled'] ),
			);
		}

		return $out;
	}

	/**
	 * Classic meta box (hidden in the block editor via __back_compat_meta_box).
	 */
	public function register_meta_box(): void {
		$panels = $this->editor_panels();
		foreach ( $this->enabled_post_types() as $type ) {
			if ( ! empty( $panels['articles']['enabled'] ) ) {
				add_meta_box(
					'wpxa_articles',
					(string) ( $panels['articles']['title'] ?? __( 'X Articles', 'radiancelux-article-publisher-for-x' ) ),
					array( $this, 'render_meta_box' ),
					$type,
					'side',
					'default',
					array(
						// Hide in Gutenberg so the block sidebar owns per-post settings,
						// and so meta-box-loader cannot overwrite REST-saved `_wpxa_mode`.
						'__back_compat_meta_box' => true,
					)
				);
			}
			// Classic keeps a separate Companion Teaser box; Gutenberg merges it into X Articles.
			if ( ! empty( $panels['teaser']['enabled'] ) ) {
				add_meta_box(
					'wpxa_teaser',
					(string) ( $panels['teaser']['title'] ?? __( 'Companion Teaser', 'radiancelux-article-publisher-for-x' ) ),
					array( $this, 'render_teaser_meta_box' ),
					$type,
					'side',
					'default',
					array(
						'__back_compat_meta_box' => true,
					)
				);
			}
		}
	}

	/**
	 * Render Classic meta box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function render_meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'wpxa_save_meta', 'wpxa_meta_nonce' );

		$mode            = Meta::get( (int) $post->ID, Meta::MODE );
		$title           = Meta::get( (int) $post->ID, Meta::TITLE );
		$status          = Meta::get( (int) $post->ID, Meta::STATUS );
		$url             = Meta::get( (int) $post->ID, Meta::ARTICLE_URL );
		$error           = Meta::get( (int) $post->ID, Meta::LAST_ERROR );
		$article_id      = Meta::get( (int) $post->ID, Meta::ARTICLE_ID );
		$notices         = Meta::get_notices( (int) $post->ID );
		$cover_media_id  = Meta::get( (int) $post->ID, Meta::COVER_MEDIA_ID );
		$cover_expected  = (int) get_post_thumbnail_id( $post ) > 0;
		$cover_attached  = '' !== $cover_media_id;
		$connected       = Accounts::is_connected();
		// Hide stale "Not connected to X" once an account (Token_Store or Pro) is available.
		$show_error      = '' !== $error && ! ( $connected && $this->is_not_connected_message( $error ) );
		$missing_cover   = $cover_expected && ! $cover_attached && Meta::STATUS_DRAFT_CREATED === $status;
		$show_notices    = ! empty( $notices ) && Meta::STATUS_DRAFT_CREATED === $status;
		$default_mode    = (string) ( $this->settings->get()['default_mode'] ?? 'manual' );
		$effective_mode  = '' !== $mode ? $mode : $default_mode;
		$primary_publish = 'publish' === $effective_mode;
		$can_publish     = Decision::user_can_publish_action( (int) $post->ID );
		$can_draft       = Decision::user_can_draft_action( (int) $post->ID );
		?>
		<p>
			<label for="wpxa_mode"><strong><?php echo esc_html__( 'Mode', 'radiancelux-article-publisher-for-x' ); ?></strong></label><br />
			<select name="wpxa_mode" id="wpxa_mode" class="widefat">
				<option value="" <?php selected( $mode, '' ); ?>><?php echo esc_html__( 'Inherit default', 'radiancelux-article-publisher-for-x' ); ?></option>
				<option value="publish" <?php selected( $mode, 'publish' ); ?>><?php echo esc_html__( 'Publish', 'radiancelux-article-publisher-for-x' ); ?></option>
				<option value="draft" <?php selected( $mode, 'draft' ); ?>><?php echo esc_html__( 'Draft', 'radiancelux-article-publisher-for-x' ); ?></option>
				<option value="skip" <?php selected( $mode, 'skip' ); ?>><?php echo esc_html__( 'Skip', 'radiancelux-article-publisher-for-x' ); ?></option>
			</select>
		</p>
		<p>
			<label for="wpxa_title"><strong><?php echo esc_html__( 'Custom X title', 'radiancelux-article-publisher-for-x' ); ?></strong></label><br />
			<input type="text" class="widefat" name="wpxa_title" id="wpxa_title" value="<?php echo esc_attr( $title ); ?>" />
		</p>
		<p class="wpxa-status-line">
			<strong><?php echo esc_html__( 'Status', 'radiancelux-article-publisher-for-x' ); ?>:</strong>
			<span class="wpxa-status-badge wpxa-status-badge--<?php echo esc_attr( $status ? $status : 'none' ); ?>">
				<?php echo esc_html( $this->status_label( $status ) ); ?>
			</span>
		</p>
		<?php if ( Meta::STATUS_PUBLISHED === $status ) : ?>
			<p class="description">
				<?php echo esc_html__( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'radiancelux-article-publisher-for-x' ); ?>
			</p>
		<?php endif; ?>
		<?php if ( '' !== $url ) : ?>
			<p>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html__( 'Open on X', 'radiancelux-article-publisher-for-x' ); ?>
				</a>
			</p>
		<?php endif; ?>
		<?php if ( $show_error ) : ?>
			<p class="wpxa-last-error" style="color:#b32d2e;">
				<?php echo esc_html( $error ); ?>
			</p>
		<?php endif; ?>
		<?php if ( $missing_cover ) : ?>
			<div class="notice notice-warning inline wpxa-cover-warning" style="margin:8px 0;">
				<p>
					<?php
					echo esc_html__(
						'X draft created (without cover image). The featured image could not be uploaded to X.',
						'radiancelux-article-publisher-for-x'
					);
					?>
				</p>
				<?php foreach ( $notices as $notice ) : ?>
					<p><?php echo esc_html( $notice ); ?></p>
				<?php endforeach; ?>
			</div>
		<?php elseif ( $show_notices ) : ?>
			<div class="notice notice-warning inline wpxa-notices" style="margin:8px 0;">
				<p><?php echo esc_html__( 'X draft created (with notices).', 'radiancelux-article-publisher-for-x' ); ?></p>
				<?php foreach ( $notices as $notice ) : ?>
					<p><?php echo esc_html( $notice ); ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php if ( $can_publish || $can_draft ) : ?>
			<p class="wpxa-classic-actions wpxa-classic-actions--primary">
				<?php if ( $primary_publish && $can_publish ) : ?>
					<button type="button" class="button button-primary wpxa-action" data-wpxa-action="publish" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Publish to X Articles', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php elseif ( ! $primary_publish && $can_draft ) : ?>
					<button type="button" class="button button-primary wpxa-action" data-wpxa-action="draft" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Create X Draft', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php elseif ( $can_publish ) : ?>
					<button type="button" class="button button-primary wpxa-action" data-wpxa-action="publish" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Publish to X Articles', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php else : ?>
					<button type="button" class="button button-primary wpxa-action" data-wpxa-action="draft" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Create X Draft', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php endif; ?>
			</p>
			<p class="wpxa-classic-actions wpxa-classic-actions--secondary">
				<?php if ( $primary_publish && $can_draft ) : ?>
					<button type="button" class="button wpxa-action" data-wpxa-action="draft" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Create X Draft', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php elseif ( ! $primary_publish && $can_publish ) : ?>
					<button type="button" class="button wpxa-action" data-wpxa-action="publish" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Publish to X Articles', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php endif; ?>
				<?php if ( $can_publish && '' !== $article_id && Meta::STATUS_DRAFT_CREATED === $status ) : ?>
					<button type="button" class="button wpxa-action" data-wpxa-action="publish-draft" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
						<?php echo esc_html__( 'Publish draft', 'radiancelux-article-publisher-for-x' ); ?>
					</button>
				<?php endif; ?>
			</p>
			<?php if ( $can_draft && '' !== $article_id && Meta::STATUS_DRAFT_CREATED === $status ) : ?>
				<details class="wpxa-classic-more">
					<summary><?php echo esc_html__( 'More actions', 'radiancelux-article-publisher-for-x' ); ?></summary>
					<p class="wpxa-classic-actions">
						<button
							type="button"
							class="button wpxa-action"
							data-wpxa-action="draft"
							data-wpxa-force="1"
							data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
						>
							<?php echo esc_html__( 'Reset & create new X draft', 'radiancelux-article-publisher-for-x' ); ?>
						</button>
					</p>
				</details>
			<?php endif; ?>
		<?php endif; ?>
		<p class="wpxa-classic-feedback" aria-live="polite"></p>
		<?php
	}

	/**
	 * Render Classic X Teaser meta box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function render_teaser_meta_box( \WP_Post $post ): void {
		$teaser_text = Teaser::build_default_text( $post );
		$weighted    = Teaser::weighted_length( $teaser_text );
		$intent      = Teaser::web_intent_url( $teaser_text );
		$teaser_id   = Meta::get( (int) $post->ID, Meta::TEASER_POST_ID );
		$teaser_url  = Meta::get( (int) $post->ID, Meta::TEASER_URL );
		$has_image   = (int) get_post_thumbnail_id( $post ) > 0;
		$can_publish = Decision::user_can_publish_action( (int) $post->ID );
		?>
		<p class="description">
			<?php echo esc_html__( 'Draft-first: nothing posts until you click Post teaser to X.', 'radiancelux-article-publisher-for-x' ); ?>
		</p>
		<p>
			<label for="wpxa_teaser_text"><strong><?php echo esc_html__( 'Teaser text', 'radiancelux-article-publisher-for-x' ); ?></strong></label><br />
			<textarea
				class="widefat wpxa-teaser-text"
				id="wpxa_teaser_text"
				rows="6"
				data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
				<?php disabled( ! $can_publish ); ?>
			><?php echo esc_textarea( $teaser_text ); ?></textarea>
		</p>
		<p class="wpxa-teaser-counter" aria-live="polite">
			<span class="wpxa-teaser-count"><?php echo esc_html( (string) $weighted ); ?></span>
			/
			<?php echo esc_html( (string) Teaser::MAX_WEIGHTED_LENGTH ); ?>
			<?php echo esc_html__( 'characters (URLs count as 23)', 'radiancelux-article-publisher-for-x' ); ?>
		</p>
		<?php if ( $has_image && $can_publish ) : ?>
			<p>
				<label>
					<input type="checkbox" class="wpxa-teaser-attach-image" value="1" />
					<?php echo esc_html__( 'Attach featured image', 'radiancelux-article-publisher-for-x' ); ?>
				</label>
			</p>
		<?php endif; ?>
		<?php if ( '' !== $teaser_id ) : ?>
			<p class="wpxa-status-line">
				<strong><?php echo esc_html__( 'Teaser status', 'radiancelux-article-publisher-for-x' ); ?>:</strong>
				<?php echo esc_html__( 'Posted', 'radiancelux-article-publisher-for-x' ); ?>
			</p>
			<?php if ( '' !== $teaser_url ) : ?>
				<p>
					<a class="wpxa-teaser-view-link" href="<?php echo esc_url( $teaser_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html__( 'View teaser on X', 'radiancelux-article-publisher-for-x' ); ?>
					</a>
				</p>
			<?php endif; ?>
			<?php if ( $can_publish ) : ?>
				<p class="description wpxa-teaser-repost-note">
					<?php echo esc_html__( 'Posting again requires confirmation.', 'radiancelux-article-publisher-for-x' ); ?>
				</p>
			<?php endif; ?>
		<?php else : ?>
			<p class="wpxa-status-line">
				<strong><?php echo esc_html__( 'Teaser status', 'radiancelux-article-publisher-for-x' ); ?>:</strong>
				<?php echo esc_html__( 'Not posted', 'radiancelux-article-publisher-for-x' ); ?>
			</p>
		<?php endif; ?>
		<p class="wpxa-classic-actions">
			<?php if ( $can_publish ) : ?>
				<button
					type="button"
					class="button button-primary wpxa-teaser-post"
					data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
					data-already-posted="<?php echo '' !== $teaser_id ? '1' : '0'; ?>"
				>
					<?php echo esc_html__( 'Post teaser to X', 'radiancelux-article-publisher-for-x' ); ?>
				</button>
			<?php endif; ?>
			<a
				class="button wpxa-teaser-intent"
				href="<?php echo esc_url( $intent ); ?>"
				target="_blank"
				rel="noopener noreferrer"
			>
				<?php echo esc_html__( 'Open in X', 'radiancelux-article-publisher-for-x' ); ?>
			</a>
		</p>
		<p class="wpxa-teaser-feedback" aria-live="polite"></p>
		<?php
	}

	/**
	 * Save Classic meta box fields.
	 *
	 * Skips Gutenberg's meta-box-loader request so a stale Classic form cannot
	 * overwrite `_wpxa_mode` / `_wpxa_title` already persisted via REST.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function save_meta_box( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		// Gutenberg re-posts registered metaboxes via meta-box-loader after REST.
		if ( isset( $_REQUEST['meta-box-loader'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! isset( $_POST['wpxa_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['wpxa_meta_nonce'] ) ), 'wpxa_save_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, $this->enabled_post_types(), true ) ) {
			return;
		}

		if ( isset( $_POST['wpxa_mode'] ) ) {
			Meta::set( $post_id, Meta::MODE, Meta::sanitize_mode( sanitize_text_field( wp_unslash( (string) $_POST['wpxa_mode'] ) ) ) );
		}
		if ( isset( $_POST['wpxa_title'] ) ) {
			Meta::set( $post_id, Meta::TITLE, sanitize_text_field( wp_unslash( (string) $_POST['wpxa_title'] ) ) );
		}
	}

	/**
	 * Enqueue Block Editor sidebar script.
	 */
	public function enqueue_block_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, $this->enabled_post_types(), true ) ) {
			return;
		}

		wp_enqueue_style(
			'wpxa-editor',
			WPXA_URL . 'assets/css/editor.css',
			array(),
			WPXA_VERSION
		);

		wp_enqueue_script(
			'wpxa-editor-sidebar',
			WPXA_URL . 'assets/js/editor-sidebar.js',
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n' ),
			WPXA_VERSION,
			true
		);

		$post_id = 0;
		if ( isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_id = absint( wp_unslash( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$post_type         = (string) $screen->post_type;
		$publish_cap       = Decision::publish_capability_for_post_type( $post_type );
		$can_publish_posts = '' !== $publish_cap && current_user_can( $publish_cap );
		$can_edit_post     = $post_id <= 0 || current_user_can( 'edit_post', $post_id );

		wp_localize_script(
			'wpxa-editor-sidebar',
			'wpxaEditor',
			array(
				'restNamespace'    => Rest_Controller::NAMESPACE,
				'postTypes'        => $this->enabled_post_types(),
				'defaultMode'      => (string) ( $this->settings->get()['default_mode'] ?? 'manual' ),
				'connected'        => Accounts::is_connected(),
				'accounts'         => Accounts::list(),
				'isProActive'      => Settings::is_pro_active(),
				'pricingUrl'       => Settings::PRICING_URL,
				'canPublishPosts'  => $can_publish_posts,
				'canEditPost'      => $can_edit_post,
				'panels'           => array_values( $this->editor_panels( $post_id ) ),
				'teaser'           => array(
					'maxLength' => Teaser::MAX_WEIGHTED_LENGTH,
					'urlWeight' => Teaser::URL_WEIGHT,
				),
				'i18n'             => $this->i18n(),
			)
		);
	}

	/**
	 * Enqueue Classic Editor action script.
	 *
	 * @param string $hook Admin hook.
	 */
	public function enqueue_classic( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, $this->enabled_post_types(), true ) ) {
			return;
		}
		// Block editor loads its own script via enqueue_block_editor_assets.
		if ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}

		wp_enqueue_style(
			'wpxa-editor',
			WPXA_URL . 'assets/css/editor.css',
			array(),
			WPXA_VERSION
		);

		wp_enqueue_script(
			'wpxa-classic-editor',
			WPXA_URL . 'assets/js/classic-editor.js',
			array(),
			WPXA_VERSION,
			true
		);

		wp_localize_script(
			'wpxa-classic-editor',
			'wpxaClassic',
			array(
				'restUrl' => esc_url_raw( rest_url( Rest_Controller::NAMESPACE . '/posts/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'teaser'  => array(
					'maxLength' => Teaser::MAX_WEIGHTED_LENGTH,
					'urlWeight' => Teaser::URL_WEIGHT,
				),
				'i18n'    => $this->i18n(),
			)
		);
	}

	/**
	 * Shared UI strings.
	 *
	 * @return array<string,string>
	 */
	private function i18n(): array {
		return array(
			'panelTitle'         => __( 'X Articles', 'radiancelux-article-publisher-for-x' ),
			'teaserPanelTitle'   => __( 'Companion Teaser', 'radiancelux-article-publisher-for-x' ),
			'companionTeaser'    => __( 'Companion Teaser', 'radiancelux-article-publisher-for-x' ),
			'moreActions'        => __( 'More actions', 'radiancelux-article-publisher-for-x' ),
			'mode'               => __( 'Mode', 'radiancelux-article-publisher-for-x' ),
			'inherit'            => __( 'Inherit default', 'radiancelux-article-publisher-for-x' ),
			'publish'            => __( 'Publish', 'radiancelux-article-publisher-for-x' ),
			'draft'              => __( 'Draft', 'radiancelux-article-publisher-for-x' ),
			'skip'               => __( 'Skip', 'radiancelux-article-publisher-for-x' ),
			'customTitle'        => __( 'Custom X title', 'radiancelux-article-publisher-for-x' ),
			'status'             => __( 'Status', 'radiancelux-article-publisher-for-x' ),
			'viewOnX'            => __( 'Open on X', 'radiancelux-article-publisher-for-x' ),
			'openOnX'            => __( 'Open on X', 'radiancelux-article-publisher-for-x' ),
			'publishNow'         => __( 'Publish to X Articles', 'radiancelux-article-publisher-for-x' ),
			'createDraft'        => __( 'Create X Draft', 'radiancelux-article-publisher-for-x' ),
			'publishDraft'       => __( 'Publish draft', 'radiancelux-article-publisher-for-x' ),
			'noSync'             => __( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'radiancelux-article-publisher-for-x' ),
			'working'            => __( 'Working…', 'radiancelux-article-publisher-for-x' ),
			'error'              => __( 'Request failed.', 'radiancelux-article-publisher-for-x' ),
			'statusNone'         => __( 'Not sent', 'radiancelux-article-publisher-for-x' ),
			'statusDraft'        => __( 'Draft created', 'radiancelux-article-publisher-for-x' ),
			'statusPublished'    => __( 'Published', 'radiancelux-article-publisher-for-x' ),
			'statusFailed'       => __( 'Failed', 'radiancelux-article-publisher-for-x' ),
			'statusSkipped'      => __( 'Skipped', 'radiancelux-article-publisher-for-x' ),
			'teaserDraftFirst'   => __( 'Draft-first: nothing posts until you click Post teaser to X.', 'radiancelux-article-publisher-for-x' ),
			'teaserText'         => __( 'Teaser text', 'radiancelux-article-publisher-for-x' ),
			'teaserCounter'      => __( 'characters (URLs count as 23)', 'radiancelux-article-publisher-for-x' ),
			'attachImage'        => __( 'Attach featured image', 'radiancelux-article-publisher-for-x' ),
			'postTeaser'         => __( 'Post teaser to X', 'radiancelux-article-publisher-for-x' ),
			'openInX'            => __( 'Open in X', 'radiancelux-article-publisher-for-x' ),
			'teaserStatus'       => __( 'Teaser status', 'radiancelux-article-publisher-for-x' ),
			'teaserPosted'       => __( 'Posted', 'radiancelux-article-publisher-for-x' ),
			'teaserNotPosted'    => __( 'Not posted', 'radiancelux-article-publisher-for-x' ),
			'viewTeaser'         => __( 'View teaser on X', 'radiancelux-article-publisher-for-x' ),
			'teaserConfirm'      => __( 'A teaser was already posted for this post. Post another teaser?', 'radiancelux-article-publisher-for-x' ),
			'teaserRepostNote'   => __( 'Posting again requires confirmation.', 'radiancelux-article-publisher-for-x' ),
			'teaserTooLong'      => __( 'Teaser exceeds the 280 character weighted limit.', 'radiancelux-article-publisher-for-x' ),
			'coverMissing'       => __( 'X draft created (without cover image). The featured image could not be uploaded to X.', 'radiancelux-article-publisher-for-x' ),
			'draftWithNotices'   => __( 'X draft created (with notices).', 'radiancelux-article-publisher-for-x' ),
			'resetDraft'         => __( 'Reset & create new X draft', 'radiancelux-article-publisher-for-x' ),
			'resetDraftConfirm'  => __( 'Reset the saved X draft link and immediately create a new draft? This does not delete the existing draft on X.', 'radiancelux-article-publisher-for-x' ),
			'proUpsell'          => __( 'Want multi-account routing or bulk backfill? See Pro', 'radiancelux-article-publisher-for-x' ),
		);
	}

	/**
	 * Human status label.
	 *
	 * @param string $status Status.
	 */
	private function status_label( string $status ): string {
		$map = array(
			Meta::STATUS_DRAFT_CREATED => __( 'Draft created', 'radiancelux-article-publisher-for-x' ),
			Meta::STATUS_PUBLISHED     => __( 'Published', 'radiancelux-article-publisher-for-x' ),
			Meta::STATUS_FAILED        => __( 'Failed', 'radiancelux-article-publisher-for-x' ),
			Meta::STATUS_SKIPPED       => __( 'Skipped', 'radiancelux-article-publisher-for-x' ),
		);
		return $map[ $status ] ?? __( 'Not sent', 'radiancelux-article-publisher-for-x' );
	}

	/**
	 * Whether an error message is the stale "Not connected to X" failure.
	 *
	 * @param string $message Error message.
	 */
	private function is_not_connected_message( string $message ): bool {
		return false !== stripos( $message, 'Not connected to X' );
	}
}
