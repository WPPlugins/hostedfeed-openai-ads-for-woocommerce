<?php

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce screen: a header with the feed and Pixel status, then the Overview, Feed,
 * Categories, Pixel and Help tabs.
 */
final class PF_OAI_Ads_Admin {
	const PAGE_SLUG           = 'hostedfeed-openai-ads-for-woocommerce';
	const SUPPORT_EMAIL       = 'hello@syntropicsignal.ai';
	const SITE_URL            = 'https://syntropicsignal.ai/';
	const ADS_FEEDS_URL       = 'https://ads.openai.com/manage/feeds';
	const ADS_CONVERSIONS_URL = 'https://ads.openai.com/settings/conversions';
	const BUSINESS_HUB_URL    = 'https://chatgpt.com/business-hub';
	const MESSAGE_KEY         = 'pf_oai_ads_message_';
	const TABS                = array( 'overview', 'feed', 'categories', 'pixel', 'help' );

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
		add_action( 'admin_post_pf_oai_ads_pixel_test', array( $this, 'handle_pixel_test' ) );
		add_action( 'admin_post_pf_oai_ads_capi', array( $this, 'handle_capi' ) );
		add_action( 'wp_ajax_pf_oai_ads_pixel_test_status', array( $this, 'pixel_test_status' ) );
	}

	public static function app_name() {
		return __( 'OpenAI Ads and ChatGPT Ads for WooCommerce', 'hostedfeed-openai-ads-for-woocommerce' );
	}

	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'OpenAI Ads and ChatGPT Ads – HostedFeed', 'hostedfeed-openai-ads-for-woocommerce' ),
			__( 'OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ),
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
		wp_enqueue_script(
			'pf-oai-ads-admin',
			PF_OAI_ADS_URL . 'assets/admin.js',
			array(),
			(string) filemtime( PF_OAI_ADS_DIR . 'assets/admin.js' ),
			true
		);
		wp_enqueue_script(
			'pf-oai-ads-category-picker',
			PF_OAI_ADS_URL . 'assets/category-picker.js',
			array(),
			(string) filemtime( PF_OAI_ADS_DIR . 'assets/category-picker.js' ),
			true
		);
		wp_enqueue_script(
			'pf-oai-ads-pixel-test',
			PF_OAI_ADS_URL . 'assets/pixel-test.js',
			array(),
			(string) filemtime( PF_OAI_ADS_DIR . 'assets/pixel-test.js' ),
			true
		);
		wp_localize_script(
			'pf-oai-ads-pixel-test',
			'pfOaiAdsPixelTest',
			array(
				'statusUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'pf_oai_ads_pixel_test_status' ),
				'timeoutMs'  => PF_OAI_Ads_Measurement::DIAGNOSTIC_TTL * 1000,
				'opening'    => __( 'Opening a test page of the store. If you see the consent banner, give marketing consent in this test session only.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'waiting'    => __( 'Waiting for the test result…', 'hostedfeed-openai-ads-for-woocommerce' ),
				'done'       => __( 'Page test finished.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'readFailed' => __( 'The result could not be read. Refresh this screen and run the test again.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'noAnswer'   => __( 'No answer. Check that the Pixel script loads in the store and is not blocked.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'noConsent'  => __( 'No marketing consent. The Pixel paused measurement. Give consent and run the test again.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'withdrawn'  => __( 'Marketing consent withdrawn. The Pixel paused measurement.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'partial'    => __( 'Incomplete result. Run the test again or check consent and script blocking.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'noToken'    => __( 'This browser cannot create a secure test token. Use a current browser.', 'hostedfeed-openai-ads-for-woocommerce' ),
				'signals'    => array(
					'adapter_loaded'                => __( 'The Pixel code started in this browser.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'consent_api_unavailable'       => __( 'The WordPress Consent API is not available in the store. The Pixel does not measure; install a consent plugin that supports it.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'consent_type_missing'          => __( 'No consent plugin set the consent type in the WordPress Consent API. The Pixel does not measure; install a consent banner that supports the WordPress Consent API.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'marketing_consent_not_granted' => __( 'Marketing consent was not given. This is normal; the Pixel did not start measuring. In the test session you can give consent on the banner.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'marketing_consent_granted'     => __( 'Marketing consent is active in this browser.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'marketing_consent_withdrawn'   => __( 'Marketing consent was withdrawn. The Pixel stopped measuring.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'sdk_script_started'            => __( 'The browser started loading the OpenAI library.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'sdk_script_loaded'             => __( 'The OpenAI library loaded. This does not confirm that an event was received.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'sdk_script_failed'             => __( 'The OpenAI library did not load, for example because of a script blocker. The store forwards the events instead.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'sdk_already_present'           => __( 'Another integration already runs this Pixel ID. The plugin stands down so events are not counted twice.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'sdk_call_invoked'              => __( 'The Pixel measured the page view. The call may still be queued; it does not confirm receipt by OpenAI Ads.', 'hostedfeed-openai-ads-for-woocommerce' ),
					'relay_sent'                    => __( 'The page view went to the store, which forwards it to OpenAI Ads.', 'hostedfeed-openai-ads-for-woocommerce' ),
				),
			)
		);
		wp_localize_script(
			'pf-oai-ads-admin',
			'pfOaiAdsAdmin',
			array(
				'copied'         => __( 'Copied', 'hostedfeed-openai-ads-for-woocommerce' ),
				'copy'           => __( 'Copy', 'hostedfeed-openai-ads-for-woocommerce' ),
				'processing'     => __( 'Processing…', 'hostedfeed-openai-ads-for-woocommerce' ),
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

		$message_key = self::MESSAGE_KEY . get_current_user_id();
		$stored      = get_transient( $message_key );
		delete_transient( $message_key );
		$message = is_array( $stored ) && isset( $stored['message'] ) ? (string) $stored['message'] : '';
		$tab     = is_array( $stored ) && isset( $stored['tab'] ) ? (string) $stored['tab'] : '';

		$view = $this->view( $message, $tab );
		$tabs = array(
			'overview'   => __( 'Overview', 'hostedfeed-openai-ads-for-woocommerce' ),
			'feed'       => __( 'Feed', 'hostedfeed-openai-ads-for-woocommerce' ),
			'categories' => __( 'Categories', 'hostedfeed-openai-ads-for-woocommerce' ),
			'pixel'      => __( 'Pixel', 'hostedfeed-openai-ads-for-woocommerce' ),
			'help'       => __( 'Help', 'hostedfeed-openai-ads-for-woocommerce' ),
		);
		?>
		<div class="wrap pf-oai-ads-wrap" data-tab="<?php echo esc_attr( $view['active_tab'] ); ?>">
			<hr class="wp-header-end">
			<header class="pf-oai-ads-masthead">
				<div class="pf-oai-ads-mark" aria-hidden="true"><span>OAI</span><span>Ads</span></div>
				<div class="pf-oai-ads-title">
					<h1><?php echo esc_html( self::app_name() ); ?></h1>
					<p><?php esc_html_e( 'Daily catalog sync and the OpenAI Ads Pixel', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				</div>
				<div class="pf-oai-ads-mast-status">
					<?php $this->chip( $view['feed_status'], $view['feed_tone'], true ); ?>
					<?php $this->pixel_chip( $view ); ?>
				</div>
			</header>

			<nav class="pf-oai-ads-tabbar">
				<div class="pf-oai-ads-tabs" role="tablist" aria-label="<?php echo esc_attr( self::app_name() ); ?>">
					<?php foreach ( $tabs as $id => $label ) : ?>
						<a
							class="pf-oai-ads-tab"
							id="pf-oai-ads-tab-<?php echo esc_attr( $id ); ?>"
							href="#<?php echo esc_attr( $id ); ?>"
							role="tab"
							data-tab="<?php echo esc_attr( $id ); ?>"
							aria-controls="pf-oai-ads-pane-<?php echo esc_attr( $id ); ?>"
							aria-selected="<?php echo $id === $view['active_tab'] ? 'true' : 'false'; ?>"
						><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</div>
			</nav>

			<?php $this->render_banners( $view ); ?>
			<?php $this->plugin->notifications()->render_card(); ?>

			<?php foreach ( $tabs as $id => $label ) : ?>
				<section
					class="pf-oai-ads-pane<?php echo $id === $view['active_tab'] ? ' active' : ''; ?>"
					id="pf-oai-ads-pane-<?php echo esc_attr( $id ); ?>"
					role="tabpanel"
					aria-labelledby="pf-oai-ads-tab-<?php echo esc_attr( $id ); ?>"
				>
					<?php
					switch ( $id ) {
						case 'overview':
							$this->render_overview( $view );
							break;
						case 'feed':
							$this->render_feed( $view );
							break;
						case 'categories':
							$this->render_categories( $view );
							break;
						case 'pixel':
							$this->render_pixel( $view );
							break;
						default:
							$this->plugin->notifications()->render_settings();
							$this->render_help();
					}
					?>
				</section>
			<?php endforeach; ?>

			<footer class="pf-oai-ads-pagefoot">
				<a class="pf-oai-ads-wordmark" href="<?php echo esc_url( self::SITE_URL ); ?>" target="_blank" rel="noopener noreferrer">SYNTROPIC</a>
				<span>
					<?php
					/* translators: %s: plugin name. */
					echo esc_html( sprintf( __( '%s · AI for e-commerce ·', 'hostedfeed-openai-ads-for-woocommerce' ), self::app_name() ) );
					?>
					<a href="<?php echo esc_url( 'mailto:' . self::SUPPORT_EMAIL ); ?>"><?php echo esc_html( self::SUPPORT_EMAIL ); ?></a>
				</span>
			</footer>
		</div>
		<?php
	}

	public function handle_generate() {
		$this->require_capability();
		check_admin_referer( 'pf_oai_ads_generate' );
		$tab    = isset( $_POST['pf_oai_ads_tab'] ) ? sanitize_key( wp_unslash( $_POST['pf_oai_ads_tab'] ) ) : '';
		$result = $this->plugin->generate_feed();
		$this->redirect( is_wp_error( $result ) ? 'error' : 'generated', $tab );
	}

	public function handle_rotate() {
		$this->require_capability();
		check_admin_referer( 'pf_oai_ads_rotate' );
		$result = $this->plugin->rotate_feed_url();
		$this->redirect( is_wp_error( $result ) ? 'error' : 'rotated', 'feed' );
	}

	public function handle_categories() {
		$this->require_capability();
		check_admin_referer( 'pf_oai_ads_categories' );
		$all          = isset( $_POST['mode'] ) && 'all' === sanitize_key( wp_unslash( $_POST['mode'] ) );
		$category_ids = ! $all && isset( $_POST['category_ids'] ) && is_array( $_POST['category_ids'] )
			? array_map( 'absint', wp_unslash( $_POST['category_ids'] ) )
			: array();
		$this->plugin->save_category_ids( $category_ids );
		$saved = empty( $this->plugin->get_category_ids() ) ? 'categories_all' : 'categories_saved';

		if ( $this->plugin->has_feed() ) {
			$result = $this->plugin->generate_feed();
			$this->redirect( is_wp_error( $result ) ? 'categories_error' : $saved, 'categories' );
		}

		$this->redirect( $saved, 'categories' );
	}

	public function handle_pixel() {
		$this->require_capability();
		check_admin_referer( 'pf_oai_ads_pixel' );

		$enabled  = isset( $_POST['enabled'] );
		$pixel_id = isset( $_POST['pixel_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pixel_id'] ) ) ) : '';
		// The ID is kept as typed, also while the Pixel stays off; only a valid one is saved.
		if ( ( $enabled && '' === $pixel_id ) || ( '' !== $pixel_id && ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $pixel_id ) ) ) {
			$this->redirect( 'pixel_invalid', 'pixel' );
		}

		$this->plugin->save_pixel_settings( $enabled, $pixel_id );
		$this->redirect( $enabled ? 'pixel_on' : 'pixel_off', 'pixel' );
	}

	public function handle_capi() {
		$this->require_capability();
		check_admin_referer( 'pf_oai_ads_capi' );
		$conversions = $this->plugin->conversions();
		if ( isset( $_POST['mode'] ) && 'remove' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ) {
			$conversions->remove_key();
			$this->redirect( 'capi_removed', 'pixel' );
		}

		$key = isset( $_POST['capi_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['capi_key'] ) ) ) : '';
		if ( ! PF_OAI_Ads_Conversions::valid_key( $key ) ) {
			$this->redirect( 'capi_invalid', 'pixel' );
		}
		$conversions->save_key( $key );
		$this->redirect( 'capi_saved', 'pixel' );
	}

	/**
	 * Starts the one-time browser check and opens the store with the token in the fragment,
	 * which never reaches the server; the store reports only fixed signals for three minutes.
	 */
	public function handle_pixel_test() {
		$this->require_capability();
		check_admin_referer( 'pf_oai_ads_pixel_test' );
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( ! $this->plugin->get_pixel_settings()['enabled'] || ! PF_OAI_Ads_Measurement::start_diagnostic( $token ) ) {
			$this->redirect( 'pixel_test_unavailable', 'pixel' );
		}
		// The store's own home page; the token stays in the fragment.
		wp_safe_redirect( home_url( '/' ) . '#_oai_pixel_diagnostic=' . $token );
		exit;
	}

	public function pixel_test_status() {
		check_ajax_referer( 'pf_oai_ads_pixel_test_status' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		wp_send_json_success( array( 'signals' => PF_OAI_Ads_Measurement::diagnostic_signals( $token ) ) );
	}

	/**
	 * What every tab shows: feed state, its status words and the tab to open.
	 */
	private function view( $message, $tab = '' ) {
		$status   = $this->plugin->get_status();
		$has_feed = $this->plugin->has_feed();
		$error    = ! empty( $status['last_error'] );

		if ( ! $has_feed ) {
			$feed_status = __( 'Not generated', 'hostedfeed-openai-ads-for-woocommerce' );
			$feed_tone   = 'muted';
			$status_copy = __( 'Generate the first file to get the feed address.', 'hostedfeed-openai-ads-for-woocommerce' );
		} elseif ( $error ) {
			$feed_status = __( 'Needs attention', 'hostedfeed-openai-ads-for-woocommerce' );
			$feed_tone   = 'warn';
			$status_copy = __( 'The latest update failed. The previous file is still available.', 'hostedfeed-openai-ads-for-woocommerce' );
		} else {
			$feed_status = __( 'File ready', 'hostedfeed-openai-ads-for-woocommerce' );
			$feed_tone   = 'ok';
			$status_copy = __( 'The catalog is ready to add as a Hosted URL in OpenAI Ads.', 'hostedfeed-openai-ads-for-woocommerce' );
		}

		$tabs_by_message = array(
			'generated'              => 'feed',
			'rotated'                => 'feed',
			'error'                  => 'feed',
			'categories_saved'       => 'categories',
			'categories_all'         => 'categories',
			'categories_error'       => 'categories',
			'pixel_on'               => 'pixel',
			'pixel_off'              => 'pixel',
			'pixel_invalid'          => 'pixel',
			'pixel_test_unavailable' => 'pixel',
			'capi_saved'             => 'pixel',
			'capi_removed'           => 'pixel',
			'capi_invalid'           => 'pixel',
		);

		return array(
			'message'       => $message,
			'status'        => $status,
			'has_feed'      => $has_feed,
			'feed_status'   => $feed_status,
			'feed_tone'     => $feed_tone,
			'status_copy'   => $status_copy,
			'pixel'         => $this->plugin->get_pixel_settings(),
			'pixel_enabled' => $this->plugin->get_pixel_settings()['enabled'],
			// On, but the store has no WordPress Consent API, so the Pixel measures nothing.
			'pixel_blocked' => $this->plugin->get_pixel_settings()['enabled'] && 'missing' === PF_OAI_Ads_Measurement::consent_state(),
			'categories'    => $this->plugin->get_category_ids(),
			// The message shows in the tab where the action was made.
			'active_tab'    => in_array( $tab, self::TABS, true ) ? $tab : ( isset( $tabs_by_message[ $message ] ) ? $tabs_by_message[ $message ] : 'overview' ),
		);
	}

	private function render_banners( array $view ) {
		if ( empty( $view['status']['last_error'] ) ) {
			return;
		}
		?>
		<div class="pf-oai-ads-banners">
			<p class="pf-oai-ads-alert" role="alert">
				<strong><?php echo esc_html( $view['has_feed'] ? __( 'The latest feed update failed', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'The feed could not be generated', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></strong>
				<span>
					<?php echo esc_html( $view['status']['last_error'] ); ?>
					<?php if ( $view['has_feed'] ) : ?>
						<?php esc_html_e( 'The previous file stays available at the feed address.', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
					<?php endif; ?>
					<a href="<?php echo esc_url( 'mailto:' . self::SUPPORT_EMAIL ); ?>"><?php echo esc_html( self::SUPPORT_EMAIL ); ?></a>
				</span>
			</p>
		</div>
		<?php
	}

	private function render_overview( array $view ) {
		$status   = $view['status'];
		$output   = isset( $status['output_items'] ) ? absint( $status['output_items'] ) : 0;
		$filtered = ! empty( $view['categories'] );
		?>
		<div class="pf-oai-ads-stack">
			<?php $this->render_message( $view, 'overview' ); ?>
			<div class="pf-oai-ads-stats">
				<div class="pf-oai-ads-stat">
					<span class="pf-oai-ads-stat-label"><?php esc_html_e( 'Feed', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<span class="pf-oai-ads-stat-value">
						<?php if ( $view['has_feed'] ) : ?>
							<?php echo esc_html( number_format_i18n( $output ) ); ?><small><?php echo esc_html( _n( 'item', 'items', $output, 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></small>
						<?php else : ?>
							—
						<?php endif; ?>
					</span>
					<span class="pf-oai-ads-stat-sub"><?php echo esc_html( $view['status_copy'] ); ?></span>
					<div class="pf-oai-ads-stat-foot">
						<?php $this->chip( $view['feed_status'], $view['feed_tone'], true ); ?>
						<?php $this->goto_link( 'feed', __( 'Feed address', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
					</div>
				</div>
				<div class="pf-oai-ads-stat">
					<span class="pf-oai-ads-stat-label"><?php echo esc_html( $filtered ? __( 'Items after filter', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Catalog items', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></span>
					<span class="pf-oai-ads-stat-value"><?php echo esc_html( isset( $status['source_items'] ) ? number_format_i18n( absint( $status['source_items'] ) ) : '—' ); ?></span>
					<span class="pf-oai-ads-stat-sub">
						<?php
						/* translators: %s: number of excluded items. */
						echo esc_html( sprintf( __( 'Excluded: %s', 'hostedfeed-openai-ads-for-woocommerce' ), number_format_i18n( isset( $status['excluded_items'] ) ? absint( $status['excluded_items'] ) : 0 ) ) );
						?>
						<?php if ( $filtered ) : ?>
							·
							<?php
							/* translators: %s: number of products outside the selected categories. */
							echo esc_html( sprintf( __( 'filtered out products: %s', 'hostedfeed-openai-ads-for-woocommerce' ), number_format_i18n( isset( $status['filtered_products'] ) ? absint( $status['filtered_products'] ) : 0 ) ) );
							?>
						<?php endif; ?>
					</span>
					<div class="pf-oai-ads-stat-foot">
						<?php $this->goto_link( 'categories', $filtered ? __( 'Categories: selected', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Categories: all', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
					</div>
				</div>
				<div class="pf-oai-ads-stat">
					<span class="pf-oai-ads-stat-label"><?php esc_html_e( 'Last update', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<span class="pf-oai-ads-stat-value pf-oai-ads-stat-text"><?php echo esc_html( $this->format_time( isset( $status['last_generated_at'] ) ? $status['last_generated_at'] : '' ) ); ?></span>
					<span class="pf-oai-ads-stat-sub">
						<?php
						/* translators: %s: date and time of the next scheduled feed update. */
						echo esc_html( sprintf( __( 'Next: %s', 'hostedfeed-openai-ads-for-woocommerce' ), $this->next_update() ) );
						?>
					</span>
					<div class="pf-oai-ads-stat-foot">
						<?php $this->action_form( 'pf_oai_ads_generate', $view['has_feed'] ? __( 'Sync now', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Generate now', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost', 'overview' ); ?>
					</div>
				</div>
				<div class="pf-oai-ads-stat">
					<span class="pf-oai-ads-stat-label"><?php esc_html_e( 'Conversion measurement', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<span class="pf-oai-ads-stat-value pf-oai-ads-stat-text"><?php echo esc_html( $view['pixel_blocked'] ? __( 'Pixel not measuring', 'hostedfeed-openai-ads-for-woocommerce' ) : ( $view['pixel_enabled'] ? __( 'Pixel on', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Pixel off', 'hostedfeed-openai-ads-for-woocommerce' ) ) ); ?></span>
					<span class="pf-oai-ads-stat-sub"><?php echo esc_html( $view['pixel_blocked'] ? __( 'The WordPress Consent API was not found. The Pixel does not measure until a consent plugin that supports it is active.', 'hostedfeed-openai-ads-for-woocommerce' ) : ( $view['pixel_enabled'] ? __( 'Measures views, the cart and orders after marketing consent.', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Turn on the Pixel so that OpenAI Ads sees events from the store.', 'hostedfeed-openai-ads-for-woocommerce' ) ) ); ?></span>
					<div class="pf-oai-ads-stat-foot">
						<?php $this->goto_link( 'pixel', __( 'Pixel settings', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
					</div>
				</div>
			</div>

			<div class="pf-oai-ads-card">
				<h2><?php esc_html_e( 'How it works', 'hostedfeed-openai-ads-for-woocommerce' ); ?><small><?php esc_html_e( '3 steps', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></h2>
				<ol class="pf-oai-ads-howto">
					<li>
						<span><b><?php esc_html_e( 'Feed file', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'Store products in the OpenAI Ads format, updated every day.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side">
							<?php $this->chip( $view['feed_status'], $view['feed_tone'] ); ?>
							<?php $this->goto_link( 'feed', __( 'Feed address', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
						</span>
					</li>
					<li>
						<span><b><?php esc_html_e( 'Hosted URL in OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'In Feeds choose Create Feed, then Hosted URL, and paste the feed address.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side"><?php $this->external_link( self::ADS_FEEDS_URL, __( 'Open OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost' ); ?></span>
					</li>
					<li>
						<span><b><?php esc_html_e( 'Pixel and conversions', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'The Pixel measures store events. Connect the “Order created” conversion to a campaign in OpenAI Ads.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side">
							<?php $this->chip( $view['pixel_blocked'] ? __( 'no consent plugin', 'hostedfeed-openai-ads-for-woocommerce' ) : ( $view['pixel_enabled'] ? __( 'on', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'off', 'hostedfeed-openai-ads-for-woocommerce' ) ), $view['pixel_blocked'] ? 'warn' : ( $view['pixel_enabled'] ? 'ok' : 'muted' ) ); ?>
							<?php $this->goto_link( 'pixel', __( 'Settings', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
						</span>
					</li>
				</ol>
			</div>
		</div>
		<?php
	}

	private function render_feed( array $view ) {
		$this->render_message( $view, 'feed' );
		if ( ! $view['has_feed'] ) {
			?>
			<section class="pf-oai-ads-panel pf-oai-ads-sync-panel">
				<div>
					<span class="pf-oai-ads-eyebrow"><?php esc_html_e( 'Product catalog', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<h2><?php esc_html_e( 'Create the first file', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'The plugin reads published products and variations and checks the required data. In a large catalog this can take a few minutes.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				</div>
				<?php $this->action_form( 'pf_oai_ads_generate', __( 'Generate now', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn', 'feed' ); ?>
			</section>
			<?php
			return;
		}

		$status     = $view['status'];
		$output     = isset( $status['output_items'] ) ? absint( $status['output_items'] ) : 0;
		$excluded   = isset( $status['excluded_items'] ) ? absint( $status['excluded_items'] ) : 0;
		$exclusions = PF_OAI_Ads_Catalog::exclusion_summary( isset( $status['excluded_reasons'] ) && is_array( $status['excluded_reasons'] ) ? $status['excluded_reasons'] : array() );
		$feed_url   = $this->plugin->get_feed_url();
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-dashboard-panel">
			<div class="pf-oai-ads-dashboard-heading">
				<div>
					<span class="pf-oai-ads-eyebrow"><?php esc_html_e( 'Product catalog', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
					<h2>
						<?php
						/* translators: %s: number of items in the feed file. */
						echo esc_html( sprintf( _n( '%s item in the file', '%s items in the file', $output, 'hostedfeed-openai-ads-for-woocommerce' ), number_format_i18n( $output ) ) );
						?>
					</h2>
					<p><?php echo esc_html( $view['status_copy'] ); ?></p>
				</div>
				<?php $this->chip( $view['feed_status'], $view['feed_tone'], true ); ?>
			</div>

			<div class="pf-oai-ads-schedule">
				<div><span><?php esc_html_e( 'Last update', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span><strong><?php echo esc_html( $this->format_time( isset( $status['last_generated_at'] ) ? $status['last_generated_at'] : '' ) ); ?></strong></div>
				<div><span><?php esc_html_e( 'Next update', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span><strong><?php echo esc_html( $this->next_update() ); ?></strong></div>
			</div>

			<div class="pf-oai-ads-catalog-summary" aria-label="<?php esc_attr_e( 'Catalog details', 'hostedfeed-openai-ads-for-woocommerce' ); ?>">
				<div><span><?php echo esc_html( empty( $view['categories'] ) ? __( 'Catalog items', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Items after filter', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></span><strong><?php echo esc_html( number_format_i18n( isset( $status['source_items'] ) ? absint( $status['source_items'] ) : 0 ) ); ?></strong></div>
				<div><span><?php esc_html_e( 'In the file', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $output ) ); ?></strong></div>
				<div><span><?php esc_html_e( 'Excluded', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $excluded ) ); ?></strong></div>
			</div>

			<?php if ( $excluded ) : ?>
				<details class="pf-oai-ads-issue-details">
					<summary>
						<?php
						/* translators: %s: number of excluded items. */
						echo esc_html( sprintf( __( 'Excluded items: %s', 'hostedfeed-openai-ads-for-woocommerce' ), number_format_i18n( $excluded ) ) );
						?>
					</summary>
					<?php if ( '' !== $exclusions ) : ?>
						<p class="pf-oai-ads-exclusions"><?php echo esc_html( $exclusions ); ?></p>
					<?php endif; ?>
					<p><?php esc_html_e( 'Products or variations without the required data were not added to the file. The other items are available at the feed address.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				</details>
			<?php endif; ?>

			<?php if ( ! empty( $view['categories'] ) ) : ?>
				<p class="pf-oai-ads-help">
					<?php
					/* translators: %s: number of products outside the selected categories. */
					echo esc_html( sprintf( __( 'Filtered out products: %s', 'hostedfeed-openai-ads-for-woocommerce' ), number_format_i18n( isset( $status['filtered_products'] ) ? absint( $status['filtered_products'] ) : 0 ) ) );
					?>
				</p>
			<?php endif; ?>

			<div class="pf-oai-ads-setup-steps">
				<div class="pf-oai-ads-setup-step">
					<strong>1</strong>
					<div>
						<b><label for="pf-oai-ads-feed-url"><?php esc_html_e( 'Copy the OpenAI Ads feed address', 'hostedfeed-openai-ads-for-woocommerce' ); ?></label></b>
						<div class="pf-oai-ads-url-row">
							<input id="pf-oai-ads-feed-url" class="code" type="text" value="<?php echo esc_attr( $feed_url ); ?>" readonly>
							<button class="pf-oai-ads-btn ghost" type="button" data-pf-oai-ads-copy="pf-oai-ads-feed-url"><?php esc_html_e( 'Copy', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
						</div>
						<p class="pf-oai-ads-help"><?php esc_html_e( 'This address gives access to the catalog. Do not publish it.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
					</div>
				</div>
				<div class="pf-oai-ads-setup-step">
					<strong>2</strong>
					<div>
						<b><?php esc_html_e( 'Add the Hosted URL in OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b>
						<p><?php esc_html_e( 'In Feeds choose Create Feed, then Hosted URL, and paste the address.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
						<?php $this->external_link( self::ADS_FEEDS_URL, __( 'Open OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost' ); ?>
					</div>
				</div>
			</div>

			<div class="pf-oai-ads-dashboard-actions">
				<?php $this->action_form( 'pf_oai_ads_generate', __( 'Sync now', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost', 'feed' ); ?>
			</div>

			<details class="pf-oai-ads-url-security">
				<summary><?php esc_html_e( 'Feed address security', 'hostedfeed-openai-ads-for-woocommerce' ); ?></summary>
				<p><?php esc_html_e( 'If the address was shared with the wrong person, generate a new one. After the change, update the addresses in OpenAI Ads and Business Hub.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				<?php $this->action_form( 'pf_oai_ads_rotate', __( 'Change feed address', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost small', 'feed', __( 'Change the feed address? The ChatGPT Business Hub file address changes too, and both old addresses stop working.', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
			</details>
		</section>
		<?php $this->render_business_hub(); ?>
		<?php
	}

	/**
	 * ChatGPT Business Hub is set up apart from OpenAI Ads: its own steps and its own export.
	 */
	private function render_business_hub() {
		$url       = $this->plugin->get_business_feed_url();
		$code      = PF_OAI_Ads_Catalog::business_hub_country();
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		$country   = isset( $countries[ $code ] ) ? html_entity_decode( $countries[ $code ], ENT_QUOTES, 'UTF-8' ) : $code;
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-business-panel" aria-labelledby="pf-oai-ads-business-heading">
			<span class="pf-oai-ads-eyebrow"><?php esc_html_e( 'Company profile and products in ChatGPT', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
			<h2 id="pf-oai-ads-business-heading"><?php esc_html_e( 'ChatGPT Business Hub', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Business Hub is a separate panel for managing the company profile and the product catalog in ChatGPT. It works independently of OpenAI Ads campaigns.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<?php $this->external_link( self::BUSINESS_HUB_URL, __( 'Start in Business Hub', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost pf-oai-ads-business-start' ); ?>
			<?php if ( '' === $url ) : ?>
				<p class="pf-oai-ads-help"><?php esc_html_e( 'The Business Hub export appears here after the next feed update. It needs the store country set in WooCommerce settings.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p class="pf-oai-ads-business-instructions"><?php esc_html_e( 'Sign in with a ChatGPT account, add or claim your company profile and complete verification. Then, in the products section, choose the hosted URL (Hosted URL) and paste the address below.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				<div class="pf-oai-ads-url-row">
					<input id="pf-oai-ads-business-url" class="code" type="text" value="<?php echo esc_attr( $url ); ?>" readonly aria-label="<?php esc_attr_e( 'ChatGPT Business Hub feed address', 'hostedfeed-openai-ads-for-woocommerce' ); ?>">
					<button class="pf-oai-ads-btn ghost" type="button" data-pf-oai-ads-copy="pf-oai-ads-business-url"><?php esc_html_e( 'Copy', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
				</div>
				<p class="pf-oai-ads-help">
					<?php
					/* translators: %s: country name. */
					echo esc_html( sprintf( __( 'The same products and prices, with %s as the target country. The export updates with the catalog. The product domain must be verified in the company profile. This address gives access to the catalog. Do not publish it.', 'hostedfeed-openai-ads-for-woocommerce' ), $country ) );
					?>
				</p>
			<?php endif; ?>
		</section>
		<?php
	}

	private function render_categories( array $view ) {
		$terms    = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		$selected = $view['categories'];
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
		<section class="pf-oai-ads-panel pf-oai-ads-category-panel">
			<span class="pf-oai-ads-eyebrow"><?php esc_html_e( 'Feed settings', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
			<h2><?php esc_html_e( 'Product categories', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
			<p><?php echo esc_html( empty( $selected ) ? __( 'Currently: all categories.', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Currently: selected categories.', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></p>
			<?php $this->render_message( $view, 'categories' ); ?>
			<?php if ( is_wp_error( $terms ) ) : ?>
				<p><?php esc_html_e( 'Product categories could not be loaded.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<?php elseif ( empty( $terms ) ) : ?>
				<p><?php esc_html_e( 'This store does not have any product categories yet.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Select the product categories to include in the feed. Selecting a parent category also includes its subcategories. No selection means the whole catalog.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				<form
					class="pf-oai-ads-category-picker"
					action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					method="post"
					data-pf-oai-ads-lock
				>
					<input type="hidden" name="action" value="pf_oai_ads_categories">
					<?php wp_nonce_field( 'pf_oai_ads_categories' ); ?>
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
					<div class="pf-oai-ads-form-actions">
						<button class="pf-oai-ads-btn" type="submit" name="mode" value="selected"><?php esc_html_e( 'Save selected', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
						<button class="pf-oai-ads-btn ghost" type="submit" name="mode" value="all"><?php esc_html_e( 'Include all', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
					</div>
					<p class="pf-oai-ads-save-progress" role="status" hidden><?php esc_html_e( 'Saving and updating the feed…', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
				</form>
			<?php endif; ?>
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

	private function render_pixel( array $view ) {
		$settings = $view['pixel'];
		$consent  = PF_OAI_Ads_Measurement::consent_state();
		?>
		<section class="pf-oai-ads-panel pf-oai-ads-pixel-panel">
			<span class="pf-oai-ads-eyebrow"><?php esc_html_e( 'Conversion measurement', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
			<h2><?php esc_html_e( 'OpenAI Ads Pixel', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Connect the store with OpenAI Ads to measure page and product views, additions to the cart, checkout starts and placed orders.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<p class="pf-oai-ads-help"><?php esc_html_e( 'Measurement uses the official OpenAI library after marketing consent in the WordPress Consent API. Customer data such as e-mail, phone, first and last name is passed as SHA-256 hashes; postal code, city, region and country are passed without hashing. The library stores the __oppref and __obref cookies. When a browser blocks the library, the store forwards the basic events to OpenAI itself, without customer data. Include this measurement in the store’s cookie notice and privacy policy.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>

			<div class="pf-oai-ads-setup-steps">
				<div class="pf-oai-ads-setup-step">
					<strong>1</strong>
					<div>
						<b><?php esc_html_e( 'Create a data source in OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b>
						<p><?php esc_html_e( 'In Conversions click Create → Data source. In “Data source name” enter the store name, for example “My WooCommerce store”. If the store already has a data source, use it.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
						<?php $this->external_link( self::ADS_CONVERSIONS_URL, __( 'Open Conversions', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost' ); ?>
					</div>
				</div>
				<div class="pf-oai-ads-setup-step">
					<strong>2</strong>
					<div>
						<b><?php esc_html_e( 'Copy the pixel ID', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b>
						<p><?php esc_html_e( 'Copy only the “Pixel ID” of the data source. Do not paste the “Setup code” or a script into WordPress.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
					</div>
				</div>
				<div class="pf-oai-ads-setup-step">
					<strong>3</strong>
					<div>
						<b><?php esc_html_e( 'Turn on the Pixel in the plugin', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b>
						<p><?php esc_html_e( 'Paste the ID below, turn on the Pixel and save the settings.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
					</div>
				</div>
			</div>

			<?php $this->render_message( $view, 'pixel' ); ?>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-pf-oai-ads-lock>
				<input type="hidden" name="action" value="pf_oai_ads_pixel">
				<?php wp_nonce_field( 'pf_oai_ads_pixel' ); ?>
				<label class="pf-oai-ads-field-label" for="pf-oai-ads-pixel-id"><?php esc_html_e( 'Pixel ID', 'hostedfeed-openai-ads-for-woocommerce' ); ?></label>
				<div class="pf-oai-ads-url-row">
					<input id="pf-oai-ads-pixel-id" type="text" name="pixel_id" value="<?php echo esc_attr( $settings['pixel_id'] ); ?>" maxlength="128" autocomplete="off" placeholder="<?php esc_attr_e( 'Paste the pixel ID from OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?>">
				</div>
				<label class="pf-oai-ads-toggle">
					<input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>>
					<span class="pf-oai-ads-toggle-track" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Turn on the Pixel', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span>
				</label>
				<div class="pf-oai-ads-form-actions">
					<button class="pf-oai-ads-btn" type="submit"><?php esc_html_e( 'Save Pixel settings', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
				</div>
			</form>
			<p class="pf-oai-ads-help"><?php esc_html_e( 'To count orders as conversions in a campaign, create a conversion in OpenAI Ads: choose this data source and the base event “Order created” (order_created), then connect the conversion to a campaign. This is a separate step from turning on the Pixel.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>

			<div class="pf-oai-ads-config-status">
				<p>
					<strong><?php esc_html_e( 'Plugin configuration:', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong>
					<?php echo esc_html( $settings['enabled'] ? __( 'The Pixel is on and has a saved ID.', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'The Pixel is off. Turn it on and save the settings to start measuring.', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Consent:', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong>
					<?php
					if ( 'ready' === $consent ) {
						esc_html_e( 'The WordPress Consent API is active. The Pixel measures after marketing consent.', 'hostedfeed-openai-ads-for-woocommerce' );
					} elseif ( 'no_type' === $consent ) {
						esc_html_e( 'The WordPress Consent API is active, but no consent plugin set the consent type on the server. The Pixel measures only once a consent banner connected to the WordPress Consent API sets it; “Check in the store” shows whether it does.', 'hostedfeed-openai-ads-for-woocommerce' );
					} else {
						esc_html_e( 'The WordPress Consent API was not found. The Pixel does not measure until a consent plugin that supports it is active.', 'hostedfeed-openai-ads-for-woocommerce' );
					}
					?>
				</p>
			</div>
			<?php $this->render_conversions_api( $view ); ?>

			<h3><?php esc_html_e( 'Test in the browser', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
			<?php if ( $settings['enabled'] ) : ?>
				<div class="pf-oai-ads-pixel-test" data-pf-oai-ads-pixel-test>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" target="_blank" rel="noopener noreferrer">
						<input type="hidden" name="action" value="pf_oai_ads_pixel_test">
						<input type="hidden" name="token" value="">
						<?php wp_nonce_field( 'pf_oai_ads_pixel_test' ); ?>
						<button class="pf-oai-ads-btn" type="submit"><?php esc_html_e( 'Check in the store', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
					</form>
					<p class="pf-oai-ads-help"><?php esc_html_e( 'The test opens the store in a new tab. After marketing consent it measures a page view. The plugin does not change consent.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
					<p class="pf-oai-ads-test-progress" role="status" aria-live="polite"></p>
					<ul class="pf-oai-ads-test-signals" aria-live="polite"></ul>
				</div>
			<?php else : ?>
				<p class="pf-oai-ads-help"><?php esc_html_e( 'The store test is available after you turn on the Pixel.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<div class="pf-oai-ads-config-status">
				<p>
					<strong><?php esc_html_e( 'Receipt by OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong><br>
					<?php esc_html_e( 'Confirm receipt in OpenAI Ads Conversions.', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
					<?php $this->external_link( self::ADS_CONVERSIONS_URL, __( 'Open Conversions', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-link' ); ?>
				</p>
			</div>
		</section>
		<?php
	}

	private function render_conversions_api( array $view ) {
		$conversions = $this->plugin->conversions();
		$key_saved   = '' !== $conversions->get_key();
		if ( ! $key_saved ) {
			$state = __( 'off.', 'hostedfeed-openai-ads-for-woocommerce' );
		} elseif ( ! $view['pixel_enabled'] ) {
			$state = __( 'the key is saved. Sending starts after you turn on the Pixel with a valid ID.', 'hostedfeed-openai-ads-for-woocommerce' );
		} elseif ( PF_OAI_Ads_Conversions::STATUS_REJECTED === $conversions->get_status() ) {
			$state = __( 'OpenAI Ads rejected the key. Paste a current key and save. Orders from the last seven days will be sent after saving.', 'hostedfeed-openai-ads-for-woocommerce' );
		} else {
			$state = __( 'on.', 'hostedfeed-openai-ads-for-woocommerce' );
		}
		$messages = array(
			'capi_saved'   => __( 'Conversions API key saved.', 'hostedfeed-openai-ads-for-woocommerce' ),
			'capi_removed' => __( 'Conversions API key removed.', 'hostedfeed-openai-ads-for-woocommerce' ),
		);
		?>
		<h3><?php esc_html_e( 'Orders sent from the server', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
		<p class="pf-oai-ads-config-status pf-oai-ads-capi-status"><strong><?php esc_html_e( 'Sending from the server:', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong> <?php echo esc_html( $state ); ?></p>
		<p><?php esc_html_e( 'The plugin also sends every order placed at checkout from your store’s server to OpenAI Ads. The conversion then arrives even when the customer’s browser blocks the Pixel or the customer closes the tab. The server passes the order value, the currency and the product names. For an order the Pixel reported after marketing consent it also adds SHA-256 hashes of the customer data, location data and the available measurement identifiers, IP address and browser information. Without such a report it sends the order without customer data and measurement identifiers. When the Pixel sends the same order too, OpenAI Ads counts it once.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
		<?php if ( isset( $messages[ $view['message'] ] ) ) : ?>
			<p class="pf-oai-ads-save-success" role="status"><?php echo esc_html( $messages[ $view['message'] ] ); ?></p>
		<?php elseif ( 'capi_invalid' === $view['message'] ) : ?>
			<p class="pf-oai-ads-alert" role="alert"><strong><?php esc_html_e( 'Invalid key', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong><span><?php esc_html_e( 'Paste the whole Conversions API key from OpenAI Ads, without spaces.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span></p>
		<?php endif; ?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-pf-oai-ads-lock>
			<input type="hidden" name="action" value="pf_oai_ads_capi">
			<input type="hidden" name="mode" value="save">
			<?php wp_nonce_field( 'pf_oai_ads_capi' ); ?>
			<label class="pf-oai-ads-field-label" for="pf-oai-ads-capi-key"><?php esc_html_e( 'Conversions API key', 'hostedfeed-openai-ads-for-woocommerce' ); ?></label>
			<div class="pf-oai-ads-url-row">
				<input id="pf-oai-ads-capi-key" type="password" name="capi_key" maxlength="512" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( $key_saved ? __( 'Key saved. Paste a new one to change it.', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Paste the Conversions API key', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?>">
				<button class="pf-oai-ads-btn" type="submit"><?php esc_html_e( 'Save key', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
			</div>
			<p class="pf-oai-ads-help">
				<?php esc_html_e( 'Create the key in OpenAI Ads Conversions, in the Conversion keys section.', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
				<?php $this->external_link( self::ADS_CONVERSIONS_URL, __( 'Open Conversions', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-link' ); ?>
			</p>
		</form>
		<?php if ( $key_saved ) : ?>
			<form class="pf-oai-ads-capi-remove" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-pf-oai-ads-lock data-pf-oai-ads-confirm="<?php esc_attr_e( 'Remove the Conversions API key?', 'hostedfeed-openai-ads-for-woocommerce' ); ?>">
				<input type="hidden" name="action" value="pf_oai_ads_capi">
				<input type="hidden" name="mode" value="remove">
				<?php wp_nonce_field( 'pf_oai_ads_capi' ); ?>
				<button class="pf-oai-ads-btn ghost small" type="submit"><?php esc_html_e( 'Remove key', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
			</form>
		<?php endif; ?>
		<?php
	}

	private function render_help() {
		?>
		<div class="pf-oai-ads-stack">
			<div class="pf-oai-ads-card">
				<h2><?php esc_html_e( 'Help', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
				<ol class="pf-oai-ads-howto">
					<li>
						<span><b><?php esc_html_e( 'Step-by-step guide', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'Setting up the feed, the Pixel and conversions.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side"><a class="pf-oai-ads-btn ghost" href="#pf-oai-ads-guide"><?php esc_html_e( 'Open the guide', 'hostedfeed-openai-ads-for-woocommerce' ); ?></a></span>
					</li>
					<li>
						<span><b><?php esc_html_e( 'OpenAI Ads', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'Product feeds and conversions in your account.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side">
							<?php $this->external_link( self::ADS_FEEDS_URL, __( 'Feeds', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost' ); ?>
							<?php $this->external_link( self::ADS_CONVERSIONS_URL, __( 'Conversions', 'hostedfeed-openai-ads-for-woocommerce' ), 'pf-oai-ads-btn ghost' ); ?>
						</span>
					</li>
					<li>
						<span><b><?php esc_html_e( 'Catalog updates', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'The file refreshes automatically once a day with WP-Cron. After larger changes in the store use “Sync now”. In a store with little traffic, have a system cron job call wp-cron.php.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side"><?php $this->goto_link( 'feed', __( 'Feed', 'hostedfeed-openai-ads-for-woocommerce' ) ); ?></span>
					</li>
					<li>
						<span><b><?php esc_html_e( 'Contact', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b><small><?php esc_html_e( 'Questions and problems: we reply on business days.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></small></span>
						<span class="pf-oai-ads-side"><a href="<?php echo esc_url( 'mailto:' . self::SUPPORT_EMAIL ); ?>"><?php echo esc_html( self::SUPPORT_EMAIL ); ?></a></span>
					</li>
				</ol>
			</div>

			<div class="pf-oai-ads-card pf-oai-ads-guide" id="pf-oai-ads-guide">
				<h2><?php esc_html_e( 'Guide', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>

				<h3><?php esc_html_e( 'Connect the product catalog', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
				<ol class="pf-oai-ads-guide-steps">
					<li><b><?php esc_html_e( 'Generate the file.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'In the Feed tab choose “Generate now”. Optionally limit the feed to selected categories first.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Copy the catalog address.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'When you see “File ready”, click “Copy”.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Add the catalog in OpenAI Ads.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Open Feeds in OpenAI Ads, choose Create Feed and Hosted URL. Paste the address, check the preview and set daily fetching.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Check the import.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'OpenAI Ads shows the fetch result and any remarks about products. The Feed tab lists the products left out of the file and why, so that you can complete their data in WooCommerce.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
				</ol>

				<h3><?php esc_html_e( 'Measure with the OpenAI Ads Pixel', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
				<ol class="pf-oai-ads-guide-steps">
					<li><b><?php esc_html_e( 'Prepare consent.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Install a consent plugin that supports the WordPress Consent API and add the OpenAI Ads measurement to the cookie notice and privacy policy.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Create a data source.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'In OpenAI Ads Conversions choose Create → Data source, enter the store name and copy the Pixel ID.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Turn on the Pixel in the plugin.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Paste only the Pixel ID in the Pixel tab, turn on the Pixel and save. The setup code from OpenAI Ads is not needed.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Check the events.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Use “Check in the store” in the Pixel tab. Then, after giving marketing consent, visit a product page and add it to the cart. In the OpenAI Ads data source open the check of recent events.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Set up the campaign conversion.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'In OpenAI Ads create a conversion for “Order created” (order_created) and connect it to a campaign.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
				</ol>

				<h3><?php esc_html_e( 'ChatGPT Business Hub', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
				<ol class="pf-oai-ads-guide-steps">
					<li><b><?php esc_html_e( 'Set up the company profile.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Open Business Hub, sign in with a ChatGPT account, add or claim the company profile and complete verification, including the store domain.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Add the products.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'In the products section choose Hosted URL and paste the Business Hub address from the Feed tab. It is a separate export from the OpenAI Ads feed and updates with it.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
				</ol>

				<h3><?php esc_html_e( 'Orders sent from the server', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
				<ol class="pf-oai-ads-guide-steps">
					<li><b><?php esc_html_e( 'Create a key.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'In OpenAI Ads Conversions open the data source of the store and create a key in the Conversion keys section.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Save it in the plugin.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Paste the key in the Pixel tab under “Orders sent from the server” and save. The Pixel must be on.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
					<li><b><?php esc_html_e( 'Check the status.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></b> <?php esc_html_e( 'Orders go out about ten minutes after they are placed. If OpenAI Ads rejects the key, the plugin holds the orders and sends them after you save a current key.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></li>
				</ol>

				<h3><?php esc_html_e( 'How to read the results', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'page_viewed is a visit to a page and contents_viewed a product view. items_added is an addition to the cart, checkout_started the start of checkout and order_created a placed order. registration_completed is a new customer account and search_results_viewed a product search. Receiving an event does not yet mean a conversion attributed to an ad.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>

				<h3><?php esc_html_e( 'Consent and privacy', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'The Pixel works after marketing consent and does not add its own banner. The official OpenAI library stores the __oppref cookie for 30 days and __obref for 365 days; withdrawing consent stops measurement. After consent the Pixel passes e-mail, phone, first and last name as SHA-256 hashes, and postal code, city, region and country without hashing. When the library is blocked, the store forwards the basic events to OpenAI. If another integration already runs the same Pixel ID, the plugin stands down so events are not counted twice.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * The outcome of the last action, in the tab where it was made.
	 */
	private function render_message( array $view, $tab ) {
		if ( $tab !== $view['active_tab'] ) {
			return;
		}
		$messages = array(
			'generated'        => __( 'The product feed was generated.', 'hostedfeed-openai-ads-for-woocommerce' ),
			'rotated'          => __( 'New addresses were generated for the OpenAI Ads feed and the ChatGPT Business Hub file, and the old files were removed. Update both addresses.', 'hostedfeed-openai-ads-for-woocommerce' ),
			'categories_saved' => $view['has_feed'] ? __( 'Category selection saved and the feed updated.', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Category selection saved.', 'hostedfeed-openai-ads-for-woocommerce' ),
			'categories_all'   => __( 'The feed includes all categories again.', 'hostedfeed-openai-ads-for-woocommerce' ),
			'pixel_on'         => __( 'Settings saved. The Pixel is on.', 'hostedfeed-openai-ads-for-woocommerce' ),
			'pixel_off'        => __( 'Settings saved. The Pixel is off.', 'hostedfeed-openai-ads-for-woocommerce' ),
		);
		$errors   = array(
			'categories_error'       => array( __( 'The selection was saved, but the feed was not updated', 'hostedfeed-openai-ads-for-woocommerce' ), __( 'The reason is shown above the tabs.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'pixel_invalid'          => array( __( 'Invalid Pixel ID', 'hostedfeed-openai-ads-for-woocommerce' ), __( 'Use 1 to 128 letters, digits, hyphens or underscores.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'pixel_test_unavailable' => array( __( 'The test did not start', 'hostedfeed-openai-ads-for-woocommerce' ), __( 'Turn on the Pixel, save the settings and use a current browser.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
		);

		if ( isset( $messages[ $view['message'] ] ) ) {
			?>
			<p class="pf-oai-ads-save-success" role="status"><?php echo esc_html( $messages[ $view['message'] ] ); ?></p>
			<?php
		} elseif ( isset( $errors[ $view['message'] ] ) ) {
			?>
			<p class="pf-oai-ads-alert" role="alert">
				<strong><?php echo esc_html( $errors[ $view['message'] ][0] ); ?></strong>
				<span><?php echo esc_html( $errors[ $view['message'] ][1] ); ?></span>
			</p>
			<?php
		}
	}

	private function pixel_chip( array $view ) {
		if ( $view['pixel_blocked'] ) {
			$this->chip( __( 'Pixel: no consent plugin', 'hostedfeed-openai-ads-for-woocommerce' ), 'warn' );
			return;
		}
		$this->chip( $view['pixel_enabled'] ? __( 'Pixel on', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'Pixel off', 'hostedfeed-openai-ads-for-woocommerce' ), $view['pixel_enabled'] ? 'ok' : 'muted' );
	}

	private function chip( $text, $tone = 'muted', $dot = false ) {
		?>
		<span class="pf-oai-ads-chip <?php echo esc_attr( $tone ); ?>"><?php if ( $dot ) : ?><span class="pf-oai-ads-dot" aria-hidden="true"></span><?php endif; ?><?php echo esc_html( $text ); ?></span>
		<?php
	}

	private function goto_link( $tab, $label ) {
		?>
		<a class="pf-oai-ads-link" href="#<?php echo esc_attr( $tab ); ?>" data-goto="<?php echo esc_attr( $tab ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php
	}

	private function external_link( $url, $label, $class ) {
		?>
		<a class="<?php echo esc_attr( $class ); ?>" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $label ); ?> <span aria-hidden="true">↗</span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'hostedfeed-openai-ads-for-woocommerce' ); ?></span></a>
		<?php
	}

	private function action_form( $action, $label, $class, $tab = '', $confirm = '' ) {
		?>
		<form class="pf-oai-ads-inline-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-pf-oai-ads-lock<?php echo '' !== $confirm ? ' data-pf-oai-ads-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php if ( '' !== $tab ) : ?>
				<input type="hidden" name="pf_oai_ads_tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php endif; ?>
			<?php wp_nonce_field( $action ); ?>
			<button class="<?php echo esc_attr( $class ); ?>" type="submit"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	private function require_capability() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this feed.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}
	}

	/**
	 * Back to the screen; the tab the action belongs to opens, so a save returns where it was made.
	 */
	private function redirect( $message, $tab = '' ) {
		set_transient(
			self::MESSAGE_KEY . get_current_user_id(),
			array(
				'message' => sanitize_key( $message ),
				'tab'     => in_array( $tab, self::TABS, true ) ? $tab : '',
			),
			MINUTE_IN_SECONDS
		);
		$url = add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) );
		if ( in_array( $tab, self::TABS, true ) ) {
			$url .= '#' . $tab;
		}
		wp_safe_redirect( $url );
		exit;
	}

	private function next_update() {
		$next = wp_next_scheduled( PF_OAI_Ads_Plugin::DAILY_HOOK );
		return $next ? $this->format_time( gmdate( 'c', $next ) ) : __( 'Not scheduled', 'hostedfeed-openai-ads-for-woocommerce' );
	}

	/**
	 * Store time: "today, 14:05", "tomorrow, 03:00" or the date with the time.
	 */
	private function format_time( $value ) {
		$timestamp = $value ? strtotime( $value ) : false;
		if ( false === $timestamp ) {
			return __( 'Not yet', 'hostedfeed-openai-ads-for-woocommerce' );
		}

		$time  = wp_date( get_option( 'time_format' ), $timestamp );
		$day   = wp_date( 'Y-m-d', $timestamp );
		$today = wp_date( 'Y-m-d' );
		if ( $day === $today ) {
			/* translators: %s: time of day. */
			return sprintf( __( 'today, %s', 'hostedfeed-openai-ads-for-woocommerce' ), $time );
		}
		if ( wp_date( 'Y-m-d', strtotime( '+1 day', $timestamp ) ) === $today ) {
			/* translators: %s: time of day. */
			return sprintf( __( 'yesterday, %s', 'hostedfeed-openai-ads-for-woocommerce' ), $time );
		}
		if ( wp_date( 'Y-m-d', strtotime( '-1 day', $timestamp ) ) === $today ) {
			/* translators: %s: time of day. */
			return sprintf( __( 'tomorrow, %s', 'hostedfeed-openai-ads-for-woocommerce' ), $time );
		}
		return wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $timestamp );
	}
}
