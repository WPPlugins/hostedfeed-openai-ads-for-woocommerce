<?php

defined( 'ABSPATH' ) || exit;

final class PF_OAI_Ads_Admin {
	const PAGE_SLUG   = 'hostedfeed-openai-ads-for-woocommerce';
	const SUPPORT_URL = 'mailto:hello@syntropicsignal.ai';
	const ADS_URL     = 'https://ads.openai.com/';
	const MESSAGE_KEY = 'pf_oai_ads_message_';

	private $plugin;

	public function __construct( PF_OAI_Ads_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function initialize() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 80 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'woocommerce_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PF_OAI_ADS_FILE ), array( $this, 'plugin_action_links' ) );
		add_action( 'admin_post_pf_oai_ads_generate', array( $this, 'handle_generate' ) );
		add_action( 'admin_post_pf_oai_ads_rotate', array( $this, 'handle_rotate' ) );
		add_action( 'admin_post_pf_oai_ads_categories', array( $this, 'handle_categories' ) );
		add_action( 'admin_post_pf_oai_ads_pixel', array( $this, 'handle_pixel' ) );
	}

	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'OpenAI Ads Product Feed', 'hostedfeed-openai-ads-for-woocommerce' ),
			__( 'OpenAI Ads Feed', 'hostedfeed-openai-ads-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function enqueue_assets( $hook_suffix ) {
		if ( 'woocommerce_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'pf-oai-ads-admin',
			PF_OAI_ADS_URL . 'assets/admin.css',
			array(),
			(string) filemtime( PF_OAI_ADS_DIR . 'assets/admin.css' )
		);
		wp_enqueue_script( 'pf-oai-ads-admin', PF_OAI_ADS_URL . 'assets/admin.js', array(), PF_OAI_ADS_VERSION, true );
		wp_enqueue_script(
			'pf-oai-ads-category-picker',
			PF_OAI_ADS_URL . 'assets/category-picker.js',
			array(),
			(string) filemtime( PF_OAI_ADS_DIR . 'assets/category-picker.js' ),
			true
		);
		wp_localize_script(
			'pf-oai-ads-admin',
			'pfOaiAdsAdmin',
			array(
				'copied'         => __( 'Copied', 'hostedfeed-openai-ads-for-woocommerce' ),
				'copyUrl'        => __( 'Copy URL', 'hostedfeed-openai-ads-for-woocommerce' ),
				'removeCategory' => __( 'Remove category', 'hostedfeed-openai-ads-for-woocommerce' ),
			)
		);
	}

	public function plugin_action_links( array $links ) {
		if ( $this->plugin->is_woocommerce_available() ) {
			array_unshift(
				$links,
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'hostedfeed-openai-ads-for-woocommerce' ) . '</a>'
			);
		}
		return $links;
	}

	public function woocommerce_notice() {
		if ( $this->plugin->is_woocommerce_available() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		?>
		<div class="notice notice-error"><p>
			<?php esc_html_e( 'HostedFeed requires WooCommerce to be installed and active.', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
		</p></div>
		<?php
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this feed.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}

		$status     = $this->plugin->get_status();
		$message_key = self::MESSAGE_KEY . get_current_user_id();
		$message     = get_transient( $message_key );
		delete_transient( $message_key );
		?>
		<div class="wrap pf-oai-ads-wrap">
			<header class="pf-oai-ads-header">
				<div class="pf-oai-ads-mark" aria-hidden="true">OAI<br>Ads</div>
				<div>
					<h1><?php esc_html_e( 'HostedFeed – Product Feed for OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h1>
					<p><?php esc_html_e( 'Generate a hosted WooCommerce product feed and keep it current automatically.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				</div>
			</header>

			<?php $this->render_message( $message, $status ); ?>

			<?php if ( $this->plugin->has_feed() ) : ?>
				<?php $this->render_dashboard( $status ); ?>
			<?php else : ?>
				<?php $this->render_setup(); ?>
			<?php endif; ?>

			<div class="pf-oai-ads-settings-grid">
				<?php $this->render_categories(); ?>
				<?php $this->render_pixel_settings(); ?>
			</div>
		</div>
		<?php
	}

	public function handle_generate() {
		$this->authorize_action( 'pf_oai_ads_generate' );
		$result = $this->plugin->generate_feed();
		$this->redirect( is_wp_error( $result ) ? 'error' : 'generated' );
	}

	public function handle_rotate() {
		$this->authorize_action( 'pf_oai_ads_rotate' );
		$result = $this->plugin->rotate_feed_url();
		$this->redirect( is_wp_error( $result ) ? 'error' : 'rotated' );
	}

	public function handle_categories() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this feed.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}
		check_admin_referer( 'pf_oai_ads_categories' );
		$category_ids = isset( $_POST['category_ids'] ) && is_array( $_POST['category_ids'] )
			? array_map( 'absint', wp_unslash( $_POST['category_ids'] ) )
			: array();
		$this->plugin->save_category_ids( $category_ids );

		if ( $this->plugin->has_feed() ) {
			$result = $this->plugin->generate_feed();
			$this->redirect( is_wp_error( $result ) ? 'error' : 'categories_saved' );
		}

		$this->redirect( 'categories_saved' );
	}

	public function handle_pixel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this feed.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}
		check_admin_referer( 'pf_oai_ads_pixel' );

		$current  = $this->plugin->get_pixel_settings();
		$enabled  = isset( $_POST['enabled'] );
		$pixel_id = isset( $_POST['pixel_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pixel_id'] ) ) ) : '';
		if ( $enabled && ( '' === $pixel_id || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $pixel_id ) ) ) {
			$this->redirect( 'pixel_invalid' );
		}

		$this->plugin->save_pixel_settings( $enabled, $enabled ? $pixel_id : $current['pixel_id'] );
		$this->redirect( 'pixel_saved' );
	}

	private function render_setup() {
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-setup-card">
			<div class="pf-oai-ads-panel-heading">
				<div>
					<span><?php esc_html_e( 'Setup', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<h2><?php esc_html_e( 'Create your hosted product feed', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
				</div>
				<strong class="pf-oai-ads-pill neutral"><?php esc_html_e( 'Not generated', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong>
			</div>

			<ol class="pf-oai-ads-steps" aria-label="<?php esc_attr_e( 'Setup', 'hostedfeed-openai-ads-for-woocommerce' ); ?>">
				<li><strong>1</strong><div><b><?php esc_html_e( 'Generate the feed', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><p><?php esc_html_e( 'The plugin creates a CSV file from published WooCommerce products and variations.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p></div></li>
				<li><strong>2</strong><div><b><?php esc_html_e( 'Copy the hosted URL', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><p><?php esc_html_e( 'The URL stays the same while the file is refreshed every day.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p></div></li>
				<li><strong>3</strong><div><b><?php esc_html_e( 'Add it in OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><p><?php esc_html_e( 'Create a feed using Hosted URL and paste the URL from this page.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p></div></li>
			</ol>

			<div class="pf-oai-ads-setup-footer">
				<?php $this->action_form( 'pf_oai_ads_generate', __( 'Generate product feed', 'hostedfeed-openai-ads-for-woocommerce' ), 'button button-primary' ); ?>
			</div>
		</section>
		<?php
	}

	private function render_dashboard( array $status ) {
		$has_error = ! empty( $status['last_error'] );
		$feed_url  = $this->plugin->get_feed_url();
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-dashboard-card">
			<div class="pf-oai-ads-panel-heading">
				<div>
					<span><?php esc_html_e( 'Hosted product feed', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<h2><?php echo esc_html( $has_error ? __( 'The latest update failed', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Your feed is ready', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></h2>
				</div>
				<strong class="pf-oai-ads-pill <?php echo $has_error ? 'warning' : 'success'; ?>"><?php echo esc_html( $has_error ? __( 'Needs attention', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Available', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></strong>
			</div>
			<?php if ( $has_error ) : ?>
				<p class="pf-oai-ads-helper pf-oai-ads-last-error"><?php echo esc_html( $status['last_error'] ); ?></p>
			<?php endif; ?>

			<label class="pf-oai-ads-label" for="pf-oai-ads-feed-url"><?php esc_html_e( 'Hosted URL', 'hostedfeed-openai-ads-for-woocommerce' ); ?></label>
			<div class="pf-oai-ads-url-row">
				<input id="pf-oai-ads-feed-url" class="large-text code" type="text" value="<?php echo esc_attr( $feed_url ); ?>" readonly>
				<button class="button" type="button" data-pf-oai-ads-copy="pf-oai-ads-feed-url"><?php esc_html_e( 'Copy URL', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
			</div>
			<p class="pf-oai-ads-helper"><?php esc_html_e( 'Add this address as a Hosted URL feed in OpenAI Ads. Treat the URL as private and rotate it if it is shared accidentally.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>

			<div class="pf-oai-ads-schedule">
				<div><span><?php esc_html_e( 'Last generated', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span><strong><?php echo esc_html( $this->format_time( isset( $status['last_generated_at'] ) ? $status['last_generated_at'] : '' ) ); ?></strong></div>
				<div><span><?php esc_html_e( 'Next scheduled update', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span><strong><?php echo esc_html( $this->format_time( isset( $status['next_generation_at'] ) ? $status['next_generation_at'] : '' ) ); ?></strong></div>
			</div>

			<div class="pf-oai-ads-counts">
				<?php $this->render_count( __( 'WooCommerce items', 'hostedfeed-openai-ads-for-woocommerce' ), $status, 'source_items' ); ?>
				<?php $this->render_count( __( 'Included in feed', 'hostedfeed-openai-ads-for-woocommerce' ), $status, 'output_items' ); ?>
				<?php $this->render_count( __( 'Excluded', 'hostedfeed-openai-ads-for-woocommerce' ), $status, 'excluded_items' ); ?>
			</div>
			<?php $exclusions = PF_OAI_Ads_Catalog::exclusion_summary( isset( $status['excluded_reasons'] ) && is_array( $status['excluded_reasons'] ) ? $status['excluded_reasons'] : array() ); ?>
			<?php if ( '' !== $exclusions ) : ?>
				<p class="pf-oai-ads-helper pf-oai-ads-exclusions"><?php echo esc_html( $exclusions ); ?></p>
			<?php endif; ?>

			<div class="pf-oai-ads-actions">
				<?php $this->action_form( 'pf_oai_ads_generate', __( 'Regenerate now', 'hostedfeed-openai-ads-for-woocommerce' ), 'button button-primary' ); ?>
				<a class="button" href="<?php echo esc_url( self::ADS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?> ↗</a>
			</div>
		</section>

		<details class="pf-oai-ads-danger-zone">
			<summary><?php esc_html_e( 'Feed URL', 'hostedfeed-openai-ads-for-woocommerce' ); ?></summary>
			<div>
				<p><?php esc_html_e( 'Rotating the URL creates a new address and removes the old feed file. Update the address in OpenAI Ads immediately after rotating it.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				<?php $this->action_form( 'pf_oai_ads_rotate', __( 'Rotate feed URL', 'hostedfeed-openai-ads-for-woocommerce' ), 'button button-link-delete', true ); ?>
			</div>
		</details>
		<?php
	}

	private function render_categories() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		$selected = $this->plugin->get_category_ids();
		$children = array();

		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$parent = absint( $term->parent );
				if ( ! isset( $children[ $parent ] ) ) {
					$children[ $parent ] = array();
				}
				$children[ $parent ][] = $term;
			}
		}
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-settings-card pf-oai-ads-category-card">
			<div class="pf-oai-ads-card-heading">
				<h2><?php esc_html_e( 'Choose product categories', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Leave every category unchecked to include all eligible products. Selecting a category also includes its subcategories.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			</div>
			<form
				class="pf-oai-ads-category-picker"
				action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				method="post"
			>
				<input type="hidden" name="action" value="pf_oai_ads_categories">
				<?php wp_nonce_field( 'pf_oai_ads_categories' ); ?>
				<?php if ( is_wp_error( $terms ) ) : ?>
					<p><?php esc_html_e( 'Product categories could not be loaded.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				<?php elseif ( empty( $terms ) ) : ?>
					<p><?php esc_html_e( 'This store does not have any product categories yet.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				<?php else : ?>
					<div
						class="pf-oai-ads-category-chips"
						aria-label="<?php esc_attr_e( 'Selected categories', 'hostedfeed-openai-ads-for-woocommerce' ); ?>"
					></div>
					<div class="pf-oai-ads-category-search-area">
						<label class="screen-reader-text" for="pf-oai-ads-category-search">
							<?php esc_html_e( 'Search product categories', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
						</label>
						<input
							id="pf-oai-ads-category-search"
							class="pf-oai-ads-category-search"
							type="search"
							placeholder="<?php esc_attr_e( 'Search categories…', 'hostedfeed-openai-ads-for-woocommerce' ); ?>"
							aria-controls="pf-oai-ads-category-options"
							aria-expanded="false"
							autocomplete="off"
						>
						<div class="pf-oai-ads-category-menu">
							<ul class="pf-oai-ads-category-list" id="pf-oai-ads-category-options">
								<?php $this->render_category_terms( $children, 0, $selected ); ?>
							</ul>
							<p class="pf-oai-ads-category-empty" hidden><?php esc_html_e( 'No matching categories.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
						</div>
					</div>
				<?php endif; ?>
				<div class="pf-oai-ads-card-footer">
					<button class="button button-primary" type="submit"><?php esc_html_e( 'Save categories', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
				</div>
			</form>
		</section>
		<?php
	}

	private function render_category_terms( array $children, $parent_id, array $selected, array $ancestors = array() ) {
		if ( empty( $children[ $parent_id ] ) ) {
			return;
		}

		foreach ( $children[ $parent_id ] as $term ) {
			$path         = array_merge( $ancestors, array( $term->name ) );
			$has_children = ! empty( $children[ $term->term_id ] );
			?>
			<li
				class="pf-oai-ads-category-option"
				data-path="<?php echo esc_attr( implode( ' › ', $path ) ); ?>"
				data-search="<?php echo esc_attr( implode( ' ', $path ) ); ?>"
			>
				<label>
					<input
						type="checkbox"
						name="category_ids[]"
						value="<?php echo esc_attr( $term->term_id ); ?>"
						<?php checked( in_array( absint( $term->term_id ), $selected, true ) ); ?>
					>
					<span class="pf-oai-ads-category-name"><?php echo esc_html( $term->name ); ?></span>
					<?php if ( ! empty( $ancestors ) ) : ?>
						<small><?php echo esc_html( implode( ' › ', $ancestors ) ); ?></small>
					<?php endif; ?>
					<?php if ( $has_children ) : ?>
						<small class="pf-oai-ads-category-descendants"><?php esc_html_e( 'Includes subcategories', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small>
					<?php endif; ?>
				</label>
			</li>
			<?php
			$this->render_category_terms( $children, $term->term_id, $selected, $path );
		}
	}

	private function render_pixel_settings() {
		$settings = $this->plugin->get_pixel_settings();
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-settings-card pf-oai-ads-pixel-card">
			<div class="pf-oai-ads-card-heading">
				<h2><?php esc_html_e( 'OpenAI Ads Pixel', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'The Pixel follows marketing consent set in the WordPress Consent API.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			</div>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="pf_oai_ads_pixel">
				<?php wp_nonce_field( 'pf_oai_ads_pixel' ); ?>
				<label class="pf-oai-ads-field-label" for="pf-oai-ads-pixel-id">
					<?php esc_html_e( 'Pixel ID', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
					<input id="pf-oai-ads-pixel-id" class="regular-text" type="text" name="pixel_id" value="<?php echo esc_attr( $settings['pixel_id'] ); ?>" maxlength="128" autocomplete="off">
				</label>
				<label class="pf-oai-ads-toggle">
					<input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>>
					<span class="pf-oai-ads-toggle-track" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Enable OpenAI Ads Pixel', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
				</label>
				<div class="pf-oai-ads-card-footer">
					<button class="button button-primary" type="submit"><?php esc_html_e( 'Save Pixel settings', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
				</div>
			</form>
		</section>
		<?php
	}

	private function render_message( $message, array $status ) {
		$messages = array(
			'generated'       => array( 'success', __( 'The product feed was generated.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'rotated'         => array( 'success', __( 'A new feed URL was generated and the old file was removed.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'categories_saved' => array( 'success', __( 'Product category selection was saved.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'pixel_saved'       => array( 'success', __( 'Pixel settings were saved.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
		);

		if ( 'pixel_invalid' === $message ) {
			$messages['pixel_invalid'] = array( 'error', __( 'Enter a valid Pixel ID before enabling the Pixel.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}

		if ( 'error' === $message ) {
			$text              = ! empty( $status['last_error'] ) ? $status['last_error'] : __( 'The feed could not be generated.', 'hostedfeed-openai-ads-for-woocommerce' );
			$messages['error'] = array( 'error', $text );
		}

		if ( ! isset( $messages[ $message ] ) ) {
			return;
		}
		?>
		<div class="notice notice-<?php echo esc_attr( $messages[ $message ][0] ); ?> inline"><p>
			<?php echo esc_html( $messages[ $message ][1] ); ?>
			<?php if ( 'error' === $messages[ $message ][0] ) : ?>
				<a href="<?php echo esc_url( self::SUPPORT_URL ); ?>"><?php esc_html_e( 'Contact support', 'hostedfeed-openai-ads-for-woocommerce' ); ?></a>
			<?php endif; ?>
		</p></div>
		<?php
	}

	private function render_count( $label, array $status, $key ) {
		$value = isset( $status[ $key ] ) ? absint( $status[ $key ] ) : '—';
		?>
		<div><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( $value ); ?></strong></div>
		<?php
	}

	private function action_form( $action, $label, $class, $confirm = false ) {
		?>
		<form class="pf-oai-ads-inline-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button class="<?php echo esc_attr( $class ); ?>" type="submit"<?php echo $confirm ? ' onclick="return confirm(\'' . esc_js( __( 'Rotate the feed URL?', 'hostedfeed-openai-ads-for-woocommerce' ) ) . '\')"' : ''; ?>><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	private function authorize_action( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this feed.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}
		check_admin_referer( $action );
	}

	private function redirect( $message ) {
		set_transient( self::MESSAGE_KEY . get_current_user_id(), sanitize_key( $message ), MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) ) );
		exit;
	}

	private function format_time( $value ) {
		$timestamp = $value ? strtotime( $value ) : false;
		if ( false === $timestamp ) {
			return __( 'Not yet', 'hostedfeed-openai-ads-for-woocommerce' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
