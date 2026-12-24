<?php
/**
 * Block Editor sidebar assets and Classic Editor meta box.
 *
 * @package WPXA
 */

namespace WPXA\Editor;

use WPXA\Admin\Settings;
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
				'title'   => __( 'X Articles', 'wp-x-articles' ),
				'enabled' => true,
			),
			'teaser'   => array(
				'id'      => 'teaser',
				'title'   => __( 'X Teaser', 'wp-x-articles' ),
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
					(string) ( $panels['articles']['title'] ?? __( 'X Articles', 'wp-x-articles' ) ),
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
			if ( ! empty( $panels['teaser']['enabled'] ) ) {
				add_meta_box(
					'wpxa_teaser',
					(string) ( $panels['teaser']['title'] ?? __( 'X Teaser', 'wp-x-articles' ) ),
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

		$mode       = Meta::get( (int) $post->ID, Meta::MODE );
		$title      = Meta::get( (int) $post->ID, Meta::TITLE );
		$status     = Meta::get( (int) $post->ID, Meta::STATUS );
		$url        = Meta::get( (int) $post->ID, Meta::ARTICLE_URL );
		$error      = Meta::get( (int) $post->ID, Meta::LAST_ERROR );
		$article_id = Meta::get( (int) $post->ID, Meta::ARTICLE_ID );
		?>
		<p>
			<label for="wpxa_mode"><strong><?php echo esc_html__( 'Mode', 'wp-x-articles' ); ?></strong></label><br />
			<select name="wpxa_mode" id="wpxa_mode" class="widefat">
				<option value="" <?php selected( $mode, '' ); ?>><?php echo esc_html__( 'Inherit default', 'wp-x-articles' ); ?></option>
				<option value="publish" <?php selected( $mode, 'publish' ); ?>><?php echo esc_html__( 'Publish', 'wp-x-articles' ); ?></option>
				<option value="draft" <?php selected( $mode, 'draft' ); ?>><?php echo esc_html__( 'Draft', 'wp-x-articles' ); ?></option>
				<option value="skip" <?php selected( $mode, 'skip' ); ?>><?php echo esc_html__( 'Skip', 'wp-x-articles' ); ?></option>
			</select>
		</p>
		<p>
			<label for="wpxa_title"><strong><?php echo esc_html__( 'Custom X title', 'wp-x-articles' ); ?></strong></label><br />
			<input type="text" class="widefat" name="wpxa_title" id="wpxa_title" value="<?php echo esc_attr( $title ); ?>" />
		</p>
		<p class="wpxa-status-line">
			<strong><?php echo esc_html__( 'Status', 'wp-x-articles' ); ?>:</strong>
			<span class="wpxa-status-badge wpxa-status-badge--<?php echo esc_attr( $status ? $status : 'none' ); ?>">
				<?php echo esc_html( $this->status_label( $status ) ); ?>
			</span>
		</p>
		<?php if ( Meta::STATUS_PUBLISHED === $status ) : ?>
			<p class="description">
				<?php echo esc_html__( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'wp-x-articles' ); ?>
			</p>
		<?php endif; ?>
		<?php if ( '' !== $url ) : ?>
			<p>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html__( 'View on X', 'wp-x-articles' ); ?>
				</a>
			</p>
		<?php endif; ?>
		<?php if ( '' !== $error ) : ?>
			<p class="wpxa-last-error" style="color:#b32d2e;">
				<?php echo esc_html( $error ); ?>
			</p>
		<?php endif; ?>
		<p class="wpxa-classic-actions">
			<button type="button" class="button button-primary wpxa-action" data-wpxa-action="publish" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
				<?php echo esc_html__( 'Publish to X Articles now', 'wp-x-articles' ); ?>
			</button>
			<button type="button" class="button wpxa-action" data-wpxa-action="draft" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
				<?php echo esc_html__( 'Create X Draft', 'wp-x-articles' ); ?>
			</button>
			<?php if ( '' !== $article_id && Meta::STATUS_DRAFT_CREATED === $status ) : ?>
				<button type="button" class="button wpxa-action" data-wpxa-action="publish-draft" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
					<?php echo esc_html__( 'Publish existing X draft', 'wp-x-articles' ); ?>
				</button>
			<?php endif; ?>
		</p>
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
		?>
		<p class="description">
			<?php echo esc_html__( 'Draft-first: nothing posts until you click Post teaser to X.', 'wp-x-articles' ); ?>
		</p>
		<p>
			<label for="wpxa_teaser_text"><strong><?php echo esc_html__( 'Teaser text', 'wp-x-articles' ); ?></strong></label><br />
			<textarea
				class="widefat wpxa-teaser-text"
				id="wpxa_teaser_text"
				rows="6"
				data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
			><?php echo esc_textarea( $teaser_text ); ?></textarea>
		</p>
		<p class="wpxa-teaser-counter" aria-live="polite">
			<span class="wpxa-teaser-count"><?php echo esc_html( (string) $weighted ); ?></span>
			/
			<?php echo esc_html( (string) Teaser::MAX_WEIGHTED_LENGTH ); ?>
			<?php echo esc_html__( 'characters (URLs count as 23)', 'wp-x-articles' ); ?>
		</p>
		<?php if ( $has_image ) : ?>
			<p>
				<label>
					<input type="checkbox" class="wpxa-teaser-attach-image" value="1" />
					<?php echo esc_html__( 'Attach featured image', 'wp-x-articles' ); ?>
				</label>
			</p>
		<?php endif; ?>
		<?php if ( '' !== $teaser_id ) : ?>
			<p class="wpxa-status-line">
				<strong><?php echo esc_html__( 'Teaser status', 'wp-x-articles' ); ?>:</strong>
				<?php echo esc_html__( 'Posted', 'wp-x-articles' ); ?>
			</p>
			<?php if ( '' !== $teaser_url ) : ?>
				<p>
					<a class="wpxa-teaser-view-link" href="<?php echo esc_url( $teaser_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html__( 'View teaser on X', 'wp-x-articles' ); ?>
					</a>
				</p>
			<?php endif; ?>
			<p class="description wpxa-teaser-repost-note">
				<?php echo esc_html__( 'Posting again requires confirmation.', 'wp-x-articles' ); ?>
			</p>
		<?php else : ?>
			<p class="wpxa-status-line">
				<strong><?php echo esc_html__( 'Teaser status', 'wp-x-articles' ); ?>:</strong>
				<?php echo esc_html__( 'Not posted', 'wp-x-articles' ); ?>
			</p>
		<?php endif; ?>
		<p class="wpxa-classic-actions">
			<button
				type="button"
				class="button button-primary wpxa-teaser-post"
				data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
				data-already-posted="<?php echo '' !== $teaser_id ? '1' : '0'; ?>"
			>
				<?php echo esc_html__( 'Post teaser to X', 'wp-x-articles' ); ?>
			</button>
			<a
				class="button wpxa-teaser-intent"
				href="<?php echo esc_url( $intent ); ?>"
				target="_blank"
				rel="noopener noreferrer"
			>
				<?php echo esc_html__( 'Open in X', 'wp-x-articles' ); ?>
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

		wp_localize_script(
			'wpxa-editor-sidebar',
			'wpxaEditor',
			array(
				'restNamespace' => Rest_Controller::NAMESPACE,
				'postTypes'     => $this->enabled_post_types(),
				'defaultMode'   => (string) ( $this->settings->get()['default_mode'] ?? 'manual' ),
				'panels'        => array_values( $this->editor_panels( $post_id ) ),
				'teaser'        => array(
					'maxLength' => Teaser::MAX_WEIGHTED_LENGTH,
					'urlWeight' => Teaser::URL_WEIGHT,
				),
				'i18n'          => $this->i18n(),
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
			'panelTitle'         => __( 'X Articles', 'wp-x-articles' ),
			'teaserPanelTitle'   => __( 'X Teaser', 'wp-x-articles' ),
			'mode'               => __( 'Mode', 'wp-x-articles' ),
			'inherit'            => __( 'Inherit default', 'wp-x-articles' ),
			'publish'            => __( 'Publish', 'wp-x-articles' ),
			'draft'              => __( 'Draft', 'wp-x-articles' ),
			'skip'               => __( 'Skip', 'wp-x-articles' ),
			'customTitle'        => __( 'Custom X title', 'wp-x-articles' ),
			'status'             => __( 'Status', 'wp-x-articles' ),
			'viewOnX'            => __( 'View on X', 'wp-x-articles' ),
			'publishNow'         => __( 'Publish to X Articles now', 'wp-x-articles' ),
			'createDraft'        => __( 'Create X Draft', 'wp-x-articles' ),
			'publishDraft'       => __( 'Publish existing X draft', 'wp-x-articles' ),
			'noSync'             => __( 'Published to X Articles. Edits on WordPress do not sync to X yet.', 'wp-x-articles' ),
			'working'            => __( 'Working…', 'wp-x-articles' ),
			'error'              => __( 'Request failed.', 'wp-x-articles' ),
			'statusNone'         => __( 'Not sent', 'wp-x-articles' ),
			'statusDraft'        => __( 'Draft created', 'wp-x-articles' ),
			'statusPublished'    => __( 'Published', 'wp-x-articles' ),
			'statusFailed'       => __( 'Failed', 'wp-x-articles' ),
			'statusSkipped'      => __( 'Skipped', 'wp-x-articles' ),
			'teaserDraftFirst'   => __( 'Draft-first: nothing posts until you click Post teaser to X.', 'wp-x-articles' ),
			'teaserText'         => __( 'Teaser text', 'wp-x-articles' ),
			'teaserCounter'      => __( 'characters (URLs count as 23)', 'wp-x-articles' ),
			'attachImage'        => __( 'Attach featured image', 'wp-x-articles' ),
			'postTeaser'         => __( 'Post teaser to X', 'wp-x-articles' ),
			'openInX'            => __( 'Open in X', 'wp-x-articles' ),
			'teaserStatus'       => __( 'Teaser status', 'wp-x-articles' ),
			'teaserPosted'       => __( 'Posted', 'wp-x-articles' ),
			'teaserNotPosted'    => __( 'Not posted', 'wp-x-articles' ),
			'viewTeaser'         => __( 'View teaser on X', 'wp-x-articles' ),
			'teaserConfirm'      => __( 'A teaser was already posted for this post. Post another teaser?', 'wp-x-articles' ),
			'teaserRepostNote'   => __( 'Posting again requires confirmation.', 'wp-x-articles' ),
			'teaserTooLong'      => __( 'Teaser exceeds the 280 character weighted limit.', 'wp-x-articles' ),
		);
	}

	/**
	 * Human status label.
	 *
	 * @param string $status Status.
	 */
	private function status_label( string $status ): string {
		$map = array(
			Meta::STATUS_DRAFT_CREATED => __( 'Draft created', 'wp-x-articles' ),
			Meta::STATUS_PUBLISHED     => __( 'Published', 'wp-x-articles' ),
			Meta::STATUS_FAILED        => __( 'Failed', 'wp-x-articles' ),
			Meta::STATUS_SKIPPED       => __( 'Skipped', 'wp-x-articles' ),
		);
		return $map[ $status ] ?? __( 'Not sent', 'wp-x-articles' );
	}
}
