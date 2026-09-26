<?php
/**
 * Product feed lifecycle.
 *
 * @package ProductFeedForOpenAIAds
 */

defined( 'ABSPATH' ) || exit;

final class PF_OAI_Ads_Plugin {
	const STATUS_OPTION = 'pf_oai_ads_status';
	const DAILY_HOOK    = 'pf_oai_ads_daily_sync';

	/** @var PF_OAI_Ads_Plugin|null */
	private static $instance = null;

	/** @var PF_OAI_Ads_Catalog */
	private $catalog;

	/** @var PF_OAI_Ads_Feed_File */
	private $feed_file;

	/** @var PF_OAI_Ads_Admin|null */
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

		$snapshot = $this->catalog->build_snapshot();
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
}
