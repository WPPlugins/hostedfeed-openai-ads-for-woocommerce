<?php

defined( 'ABSPATH' ) || exit;

final class PF_OAI_Ads_Plugin {
	const STATUS_OPTION      = 'pf_oai_ads_status';
	const CATEGORY_OPTION    = 'pf_oai_ads_categories';
	const PIXEL_OPTION       = 'pf_oai_ads_pixel';
	const DAILY_HOOK         = 'pf_oai_ads_daily_sync';
	// A generation that has not finished after this long was stopped by the server.
	const GENERATION_TIMEOUT = 1800;

	private static $instance = null;

	private $catalog;

	private $feed_file;

	private $admin = null;

	private $measurement;

	private $conversions;

	private $notifications;

	private $generating = false;

	private $watching = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->catalog     = new PF_OAI_Ads_Catalog();
		$this->feed_file   = new PF_OAI_Ads_Feed_File();
		$this->measurement = new PF_OAI_Ads_Measurement( $this );
		$this->conversions = new PF_OAI_Ads_Conversions( $this );
		$this->notifications = new PF_OAI_Ads_Notifications( $this );
	}

	public function initialize() {
		add_action( self::DAILY_HOOK, array( $this, 'run_scheduled_generation' ) );
		$this->measurement->initialize();
		$this->conversions->initialize();
		$this->notifications->initialize();
		if ( $this->get_pixel_settings()['enabled'] ) {
			add_filter( 'wp_consent_api_registered_' . plugin_basename( PF_OAI_ADS_FILE ), '__return_true' );
		}

		if ( is_admin() ) {
			( new PF_OAI_Ads_Visit_Source() )->initialize();
			$this->admin = new PF_OAI_Ads_Admin( $this );
			$this->admin->initialize();
		}
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
		// Orders that waited while the plugin was off go out now.
		self::instance()->conversions()->resume();
		self::instance()->notifications()->schedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		// Scheduled sends would fail without the plugin; their orders wait for reactivation.
		self::instance()->conversions()->pause();
		self::instance()->notifications()->report_deactivation();
		PF_OAI_Ads_Notifications::unschedule();
	}

	public function is_woocommerce_available() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' );
	}

	public function get_status() {
		$value = get_option( self::STATUS_OPTION, array() );
		$value = is_array( $value ) ? $value : array();
		if ( ! empty( $value['started_at'] ) && strtotime( $value['started_at'] ) < time() - self::GENERATION_TIMEOUT ) {
			$value['last_error_code'] = 'interrupted';
			$value['last_error']      = self::interrupted_message();
		}
		return $value;
	}

	public static function interrupted_message() {
		return __( 'The latest update stopped before it finished, most likely because the server ran out of memory or time.', 'hostedfeed-openai-ads-for-woocommerce' );
	}

	/**
	 * A fatal error during generation (memory, time) ends the request: the screen then shows
	 * the failure instead of the previous status.
	 */
	public function interrupted_generation() {
		$error = error_get_last();
		if ( $this->generating && is_array( $error ) && in_array( $error['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			$this->generating = false;
			$this->failure( new WP_Error( 'interrupted', self::interrupted_message() ) );
		}
	}

	public function get_feed_url() {
		return $this->feed_file->get_url();
	}

	public function get_business_feed_url() {
		return $this->feed_file->get_url( PF_OAI_Ads_Feed_File::BUSINESS_FILENAME );
	}

	public function has_feed() {
		return $this->feed_file->exists();
	}

	public function generate_feed() {
		return $this->generate( false );
	}

	public function rotate_feed_url() {
		return $this->generate( true );
	}

	public function run_scheduled_generation() {
		if ( $this->has_feed() ) {
			$this->generate_feed();
		}
	}

	private function generate( $rotate ) {
		if ( ! $this->is_woocommerce_available() ) {
			return $this->failure( new WP_Error( 'woocommerce_required', __( 'WooCommerce must be active to generate the feed.', 'hostedfeed-openai-ads-for-woocommerce' ) ) );
		}

		$started               = $this->get_status();
		$started['started_at'] = gmdate( 'c' );
		update_option( self::STATUS_OPTION, $started, false );
		if ( ! $this->watching ) {
			$this->watching = true;
			register_shutdown_function( array( $this, 'interrupted_generation' ) );
		}
		$this->generating = true;
		try {
			return $this->publish( $rotate );
		} finally {
			$this->generating = false;
		}
	}

	private function publish( $rotate ) {
		$snapshot = $this->catalog->build_snapshot( $this->get_category_ids() );
		if ( is_wp_error( $snapshot ) ) {
			return $this->failure( $snapshot );
		}

		$file = $rotate ? $this->feed_file->rotate( $snapshot['csv'], $snapshot['business_csv'] ) : $this->feed_file->publish( $snapshot['csv'], $snapshot['business_csv'] );
		if ( is_wp_error( $file ) ) {
			return $this->failure( $file );
		}

		$next   = wp_next_scheduled( self::DAILY_HOOK );
		$status = array(
			'last_generated_at'  => gmdate( 'c' ),
			'next_generation_at' => gmdate( 'c', $next ? $next : time() + DAY_IN_SECONDS ),
			'source_items'       => absint( $snapshot['source_items'] ),
			'output_items'       => absint( $snapshot['output_items'] ),
			'excluded_items'     => absint( $snapshot['excluded_items'] ),
			'excluded_reasons'   => array_map( 'absint', $snapshot['excluded_reasons'] ),
			'filtered_products'  => absint( $snapshot['filtered_products'] ),
			'last_error_code'    => '',
			'last_error'         => '',
		);

		update_option( self::STATUS_OPTION, $status, false );
		return $status;
	}

	private function failure( WP_Error $error ) {
		$status = $this->get_status();
		unset( $status['started_at'] );
		$status['last_error_code'] = sanitize_key( $error->get_error_code() );
		$status['last_error']      = sanitize_text_field( $error->get_error_message() );
		update_option( self::STATUS_OPTION, $status, false );

		return $error;
	}

	public function get_category_ids() {
		$stored = get_option( self::CATEGORY_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $stored ) ) ) );
	}

	public function save_category_ids( array $category_ids ) {
		$category_ids = array_values( array_unique( array_filter( array_map( 'absint', $category_ids ) ) ) );
		update_option( self::CATEGORY_OPTION, $category_ids, false );
	}

	public function get_pixel_settings() {
		$settings = get_option( self::PIXEL_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			return array(
				'enabled'  => false,
				'pixel_id' => '',
			);
		}

		$pixel_id = isset( $settings['pixel_id'] ) ? sanitize_text_field( $settings['pixel_id'] ) : '';
		return array(
			'enabled'  => ! empty( $settings['enabled'] ) && (bool) preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $pixel_id ),
			'pixel_id' => $pixel_id,
		);
	}

	public function save_pixel_settings( $enabled, $pixel_id ) {
		$pixel_id = sanitize_text_field( $pixel_id );
		update_option(
			self::PIXEL_OPTION,
			array(
				'enabled'  => (bool) $enabled,
				'pixel_id' => $pixel_id,
			),
			false
		);
	}

	public function measurement() {
		return $this->measurement;
	}

	public function conversions() {
		return $this->conversions;
	}

	public function notifications() {
		return $this->notifications;
	}

	/**
	 * Which orders count as a purchase: every order a customer placed, also one that waits for
	 * its payment (a bank transfer, a payment confirmed after the return). Failed, cancelled and
	 * refunded orders and unfinished checkouts do not. Breeze, an external checkout, creates the
	 * order before the payment and keeps it as `abandoned` until the shopper pays.
	 */
	public function counts_as_purchase( WC_Order $order ) {
		return ! $order->has_status( array( 'failed', 'cancelled', 'refunded', 'checkout-draft', 'abandoned', 'trash' ) );
	}
}
