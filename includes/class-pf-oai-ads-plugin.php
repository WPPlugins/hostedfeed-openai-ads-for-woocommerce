<?php

defined( 'ABSPATH' ) || exit;

final class PF_OAI_Ads_Plugin {
	const STATUS_OPTION   = 'pf_oai_ads_status';
	const CATEGORY_OPTION = 'pf_oai_ads_categories';
	const PIXEL_OPTION    = 'pf_oai_ads_pixel';
	const DAILY_HOOK      = 'pf_oai_ads_daily_sync';
	const PIXEL_SCRIPT    = 'pf-oai-ads-measurement-pixel';

	private static $instance = null;

	private $catalog;

	private $feed_file;

	private $admin = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->catalog   = new PF_OAI_Ads_Catalog();
		$this->feed_file = new PF_OAI_Ads_Feed_File();
	}

	public function initialize() {
		add_action( self::DAILY_HOOK, array( $this, 'run_scheduled_generation' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_pixel' ), PHP_INT_MAX );
		add_action( 'woocommerce_thankyou', array( $this, 'add_order_pixel_data' ), 10, 1 );
		if ( $this->get_pixel_settings()['enabled'] ) {
			add_filter( 'wp_consent_api_registered_' . plugin_basename( PF_OAI_ADS_FILE ), '__return_true' );
		}

		if ( is_admin() ) {
			$this->admin = new PF_OAI_Ads_Admin( $this );
			$this->admin->initialize();
		}
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
	}

	public function is_woocommerce_available() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' );
	}

	public function get_status() {
		$value = get_option( self::STATUS_OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	public function get_feed_url() {
		return $this->feed_file->get_url();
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

		$snapshot = $this->catalog->build_snapshot( $this->get_category_ids() );
		if ( is_wp_error( $snapshot ) ) {
			return $this->failure( $snapshot );
		}

		$file = $rotate ? $this->feed_file->rotate( $snapshot['csv'] ) : $this->feed_file->publish( $snapshot['csv'] );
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
			'last_error_code'    => '',
			'last_error'         => '',
		);

		update_option( self::STATUS_OPTION, $status, false );
		return $status;
	}

	private function failure( WP_Error $error ) {
		$status                    = $this->get_status();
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

	public function enqueue_pixel() {
		$settings = $this->get_pixel_settings();
		if ( ! $settings['enabled'] || is_admin() || ! $this->is_woocommerce_available() || is_feed() ) {
			return;
		}

		$dependencies = array();
		if ( wp_script_is( 'wp-consent-api', 'registered' ) ) {
			$dependencies[] = 'wp-consent-api';
		}
		if ( wp_script_is( 'jquery', 'registered' ) ) {
			$dependencies[] = 'jquery';
		}

		wp_enqueue_script(
			self::PIXEL_SCRIPT,
			PF_OAI_ADS_URL . 'assets/openai-ads-pixel.js',
			$dependencies,
			PF_OAI_ADS_VERSION,
			true
		);

		$data = array(
			'pixelId' => $settings['pixel_id'],
			'page'    => array(
				'name'        => wp_get_document_title(),
				'content_type' => 'page',
			),
			'checkout' => function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page(),
		);

		$canonical = wp_get_canonical_url();
		if ( $canonical ) {
			$data['page']['id'] = esc_url_raw( $canonical );
		}

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product instanceof WC_Product ) {
				$data['product'] = array(
					'id'           => 'wc_product_' . $product->get_id(),
					'name'         => wp_strip_all_tags( $product->get_name() ),
					'content_type' => 'product',
				);
			}
		}

		wp_add_inline_script(
			self::PIXEL_SCRIPT,
			'window.PF_OAI_ADS_PIXEL = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';',
			'before'
		);
	}

	public function add_order_pixel_data( $order_id ) {
		$settings = $this->get_pixel_settings();
		if ( ! $settings['enabled'] || ! function_exists( 'wc_get_order' ) || ! wp_script_is( self::PIXEL_SCRIPT, 'enqueued' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof WC_Order ) || ! $order->is_paid() ) {
			return;
		}

		$contents = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$product_id = $product->get_id();
			$contents[] = array(
				'id'       => ( $product instanceof WC_Product_Variation ? 'wc_variation_' : 'wc_product_' ) . $product_id,
				'quantity' => absint( $item->get_quantity() ),
			);
		}

		$currency   = strtoupper( $order->get_currency() );
		$order_data = array(
			'eventId' => 'wc_order_' . $order->get_id(),
			'data'    => array(
				'type'     => 'contents',
				'amount'   => (string) $order->get_total(),
				'currency' => $currency,
				'contents' => $contents,
			),
		);

		wp_add_inline_script(
			self::PIXEL_SCRIPT,
			'window.PF_OAI_ADS_ORDER = ' . wp_json_encode( $order_data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';',
			'before'
		);
	}
}
