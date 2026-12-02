<?php

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI Ads Conversions API: the store's server sends every purchase as `order_created`, so the
 * conversion arrives even when a browser blocks the Pixel or the shopper closes the tab. The event
 * shares its id with the browser Pixel, so OpenAI keeps one of the two. Customer data, ad click
 * references, the IP address and the browser go with it only for orders that the consenting
 * browser reported; other orders carry the amount, the currency and the products alone.
 */
final class PF_OAI_Ads_Conversions {
	const OPTION            = 'pf_oai_ads_capi';
	const ORDER_META        = '_pf_oai_ads_capi';
	const BROWSER_META      = '_pf_oai_ads_browser';
	const SEND_HOOK         = 'pf_oai_ads_send_order';
	const FORGET_HOOK       = 'pf_oai_ads_forget_browser';
	// Orders that wait for sending to resume: a new key, or the plugin active again.
	const WAITING_OPTION    = 'pf_oai_ads_capi_waiting';
	const MAX_WAITING       = 500;
	const GROUP             = 'hostedfeed-openai-ads';
	const ENDPOINT          = 'https://bzr.openai.com/v1/events';
	const INTEGRATION       = 'syntropicsignal-woocommerce';
	const STATUS_REJECTED   = 'key_rejected';
	// Lets the browser event, which carries the click reference, reach OpenAI first.
	const SEND_DELAY        = 600;
	const MAX_ATTEMPTS      = 12;
	const RETRY_BASE        = 60;
	const RETRY_MAX         = 21600;
	// OpenAI accepts events from the last 7 days; the margin absorbs clock differences.
	const SEND_WINDOW       = 604200;
	const MAX_CONTENTS      = 100;
	// The WooCommerce checkouts and Breeze (Juspay), an external checkout that creates the order.
	const CHECKOUT_CHANNELS = array( 'checkout', 'store-api', 'breeze' );

	private $plugin;

	public function __construct( PF_OAI_Ads_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function initialize() {
		// An order is queued when it is placed: the classic checkout creates it as pending, the
		// block checkout turns its draft into a pending order, and Breeze moves its draft or
		// `abandoned` order to a paid status. Later status changes and the payment are checks
		// again, for an order placed while sending was off or failed earlier.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'queue_order' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'queue_order' ) );
		add_action( 'woocommerce_payment_complete', array( $this, 'queue_order' ) );
		add_action( self::SEND_HOOK, array( $this, 'send_order' ) );
		add_action( self::FORGET_HOOK, array( $this, 'forget_browser' ) );
		// WooCommerce's personal data export, erasure and order anonymisation cover the browser data.
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase_order' ) );
		add_filter( 'woocommerce_privacy_export_order_personal_data_props', array( $this, 'export_props' ), 10, 2 );
		add_filter( 'woocommerce_privacy_export_order_personal_data_prop', array( $this, 'export_prop' ), 10, 3 );
	}

	public function get_key() {
		$settings = get_option( self::OPTION, array() );
		return is_array( $settings ) && isset( $settings['key'] ) && is_string( $settings['key'] ) ? $settings['key'] : '';
	}

	public function get_status() {
		$settings = get_option( self::OPTION, array() );
		return is_array( $settings ) && isset( $settings['status'] ) ? (string) $settings['status'] : '';
	}

	/**
	 * The `created_via` values of orders a shopper placed in the storefront. Orders created in the
	 * admin, over the REST API or by an import are not purchases from a visit, so they are not sent.
	 * Another checkout that creates WooCommerce orders is allowed with the
	 * `pf_oai_ads_capi_checkout_channels` filter.
	 */
	public static function checkout_channels() {
		$channels = apply_filters( 'pf_oai_ads_capi_checkout_channels', self::CHECKOUT_CHANNELS );
		return is_array( $channels ) ? array_values( array_filter( $channels, 'is_string' ) ) : self::CHECKOUT_CHANNELS;
	}

	public static function valid_key( $key ) {
		return is_string( $key ) && (bool) preg_match( '/^[\x21-\x7e]{8,512}$/', $key );
	}

	/**
	 * Whether purchases go out from the server now: a saved key and a working Pixel.
	 */
	public function sending() {
		return '' !== $this->get_key() && $this->plugin->get_pixel_settings()['enabled'] && $this->plugin->is_woocommerce_available();
	}

	public function save_key( $key ) {
		update_option(
			self::OPTION,
			array(
				'key'    => $key,
				'status' => '',
			),
			false
		);
		// Orders held back by a rejected or removed key go out with the new one shortly.
		$this->resume();
	}

	/**
	 * Sending stops; the orders keep their send history, and those still waiting go out if a
	 * key is saved again within OpenAI's seven days.
	 */
	public function remove_key() {
		$this->pause();
		delete_option( self::OPTION );
	}

	/**
	 * Sending stops for now (the key is removed or the plugin deactivated): the scheduled sends
	 * are cancelled and their orders kept on the waiting list.
	 */
	public function pause() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		$this->wait_for( $this->pending_order_ids() );
		as_unschedule_all_actions( self::SEND_HOOK );
	}

	/**
	 * Sending resumes: waiting and scheduled orders go out shortly, each with a fresh retry budget.
	 */
	public function resume() {
		if ( ! function_exists( 'as_schedule_single_action' ) || '' === $this->get_key() ) {
			return;
		}
		$order_ids = array_unique( array_merge( $this->waiting_ids(), $this->pending_order_ids() ) );
		delete_option( self::WAITING_OPTION );
		foreach ( $order_ids as $order_id ) {
			$order  = wc_get_order( $order_id );
			$record = $order instanceof WC_Order ? $order->get_meta( self::ORDER_META ) : null;
			if ( ! is_array( $record ) || ! in_array( $record['state'], array( 'queued', 'waiting' ), true ) ) {
				continue;
			}
			$record['state']    = 'queued';
			$record['attempts'] = 0;
			$order->update_meta_data( self::ORDER_META, $record );
			$order->save_meta_data();
			as_unschedule_all_actions( self::SEND_HOOK, array( $order->get_id() ), self::GROUP );
			as_schedule_single_action( time() + 30, self::SEND_HOOK, array( $order->get_id() ), self::GROUP );
		}
	}

	public function queue_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $this->sending() || ! $order instanceof WC_Order || ! $this->plugin->counts_as_purchase( $order ) ) {
			return;
		}
		if ( ! in_array( $order->get_created_via(), self::checkout_channels(), true ) ) {
			return;
		}
		$record = $order->get_meta( self::ORDER_META );
		// It failed or was cancelled before sending and is a purchase again (paid on a retry).
		if ( is_array( $record ) && 'finished' === $record['state'] && isset( $record['outcome'] ) && 'not_purchase' === $record['outcome'] ) {
			$record = null;
		}
		if ( is_array( $record ) ) {
			// Queued earlier, but its send was cancelled while the plugin was off: it goes out now.
			if ( 'queued' === $record['state'] && false === as_next_scheduled_action( self::SEND_HOOK, array( $order->get_id() ), self::GROUP ) ) {
				as_schedule_single_action( time() + self::SEND_DELAY, self::SEND_HOOK, array( $order->get_id() ), self::GROUP );
			}
			return;
		}

		$order->update_meta_data(
			self::ORDER_META,
			array(
				'state'     => 'queued',
				'attempts'  => 0,
				'queued_at' => time(),
			)
		);
		$order->save_meta_data();
		as_schedule_single_action( time() + self::SEND_DELAY, self::SEND_HOOK, array( $order->get_id() ), self::GROUP );
	}

	public function send_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$record = $order->get_meta( self::ORDER_META );
		if ( ! is_array( $record ) || 'queued' !== $record['state'] ) {
			return;
		}
		if ( ! $this->sending() ) {
			$this->finish( $order, $record, 'not_configured' );
			return;
		}
		// Failed, cancelled or refunded while it waited: no longer a purchase.
		if ( ! $this->plugin->counts_as_purchase( $order ) ) {
			$this->finish( $order, $record, 'not_purchase' );
			return;
		}
		$placed = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		if ( time() - min( $placed, (int) $record['queued_at'] ) > self::SEND_WINDOW ) {
			$this->finish( $order, $record, 'expired' );
			return;
		}

		$event = $this->order_event( $order );
		if ( null === $event ) {
			$this->finish( $order, $record, 'unmappable' );
			return;
		}
		++$record['attempts'];
		$response = wp_remote_post(
			add_query_arg( 'pid', rawurlencode( $this->plugin->get_pixel_settings()['pixel_id'] ), self::ENDPOINT ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $this->get_key(),
					'Content-Type'  => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'events'             => array( $event ),
						'validate_only'      => false,
						'integration_source' => self::INTEGRATION,
					)
				),
			)
		);
		// Response bodies are undocumented and may echo the event, so only the status is kept.
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$record['status'] = $status;

		if ( $status >= 200 && $status < 300 ) {
			if ( self::STATUS_REJECTED === $this->get_status() ) {
				$this->set_status( '' );
			}
			$record['sent_at']  = time();
			$record['matching'] = isset( $event['user'] ) ? array_keys( $event['user'] ) : array();
			$this->finish( $order, $record, 'sent' );
			return;
		}
		if ( in_array( $status, array( 401, 403 ), true ) ) {
			// A wrong or revoked key: the order waits, within the retry budget, for a new key.
			$this->set_status( self::STATUS_REJECTED );
			$this->retry( $order, $record, 'key_rejected' );
			return;
		}
		if ( 0 === $status || 408 === $status || 429 === $status || $status >= 500 ) {
			$this->retry( $order, $record, 'openai_unavailable' );
			return;
		}
		$this->finish( $order, $record, 'rejected' );
	}

	/**
	 * The server `order_created` event for one order.
	 */
	public function order_event( WC_Order $order ) {
		$currency = strtoupper( $order->get_currency() );
		$amount   = PF_OAI_Ads_Measurement::minor_units( $order->get_total(), $currency );
		if ( null === $amount ) {
			return null;
		}

		$contents = array();
		foreach ( PF_OAI_Ads_Measurement::order_contents( $order, self::MAX_CONTENTS ) as $item ) {
			$contents[] = array_intersect_key( $item, array_flip( array( 'id', 'name', 'quantity' ) ) );
		}
		$data = array(
			'type'     => 'contents',
			'amount'   => $amount,
			'currency' => $currency,
		);
		if ( $contents ) {
			$data['contents'] = $contents;
		}

		$placed = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$event  = array(
			'id'            => PF_OAI_Ads_Measurement::order_event_id( $order->get_id() ),
			'type'          => 'order_created',
			'timestamp_ms'  => min( $placed, time() ) * 1000,
			'action_source' => 'web',
			'source_url'    => home_url( '/' ),
			'data'          => $data,
		);

		// Customer data only with marketing consent: the consenting browser reported this order.
		$browser = $order->get_meta( self::BROWSER_META );
		if ( is_array( $browser ) ) {
			$user = PF_OAI_Ads_Customer::from_order( $order )->capi_user();
			if ( ! empty( $browser['obref'] ) ) {
				$user['obref'] = $browser['obref'];
			}
			// WooCommerce records the checkout address behind proxies; the report only fills a gap.
			$address = $order->get_customer_ip_address();
			if ( ! filter_var( $address, FILTER_VALIDATE_IP ) && ! empty( $browser['ip_address'] ) ) {
				$address = $browser['ip_address'];
			}
			if ( $address && filter_var( $address, FILTER_VALIDATE_IP ) ) {
				$user['ip_address'] = $address;
			}
			$agent = ! empty( $browser['user_agent'] ) ? $browser['user_agent'] : $order->get_customer_user_agent();
			if ( $agent ) {
				$user['user_agent'] = substr( $agent, 0, 512 );
			}
			if ( $user ) {
				$event['user'] = $user;
			}
			if ( ! empty( $browser['oppref'] ) ) {
				$event['oppref'] = $browser['oppref'];
			}
		}

		return $event;
	}

	/**
	 * The consenting browser reported this order: keep its click references, IP address and
	 * browser so the server copy of the purchase can carry the customer.
	 */
	public function remember_browser( WC_Order $order, array $references, $user_agent ) {
		// Only a store sending orders from the server keeps the browser's references, and only
		// until the order is sent.
		$record = $order->get_meta( self::ORDER_META );
		if ( '' === $this->get_key() || is_array( $order->get_meta( self::BROWSER_META ) ) || ( is_array( $record ) && 'finished' === $record['state'] ) ) {
			return;
		}
		$browser = $references;
		$address = class_exists( 'WC_Geolocation' ) ? WC_Geolocation::get_ip_address() : '';
		if ( filter_var( $address, FILTER_VALIDATE_IP ) ) {
			$browser['ip_address'] = $address;
		}
		$user_agent = trim( sanitize_text_field( (string) $user_agent ) );
		if ( '' !== $user_agent ) {
			$browser['user_agent'] = substr( $user_agent, 0, 512 );
		}
		$order->update_meta_data( self::BROWSER_META, $browser );
		$order->save_meta_data();
		// Kept only while the order can still be sent; afterwards nothing needs it.
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::SEND_WINDOW + DAY_IN_SECONDS, self::FORGET_HOOK, array( $order->get_id() ), self::GROUP );
		}
	}

	public function forget_browser( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$this->erase_order( $order );
		}
	}

	public function erase_order( $order ) {
		if ( $order instanceof WC_Order && is_array( $order->get_meta( self::BROWSER_META ) ) ) {
			$order->delete_meta_data( self::BROWSER_META );
			$order->save_meta_data();
		}
	}

	public function export_props( $props, $order ) {
		if ( is_array( $props ) && $order instanceof WC_Order && is_array( $order->get_meta( self::BROWSER_META ) ) ) {
			$props[ self::BROWSER_META ] = __( 'OpenAI Ads measurement', 'hostedfeed-openai-ads-for-woocommerce' );
		}
		return $props;
	}

	public function export_prop( $value, $prop, $order ) {
		if ( self::BROWSER_META !== $prop || ! $order instanceof WC_Order ) {
			return $value;
		}
		$browser = $order->get_meta( self::BROWSER_META );
		$labels  = array(
			'ip_address' => __( 'IP address', 'hostedfeed-openai-ads-for-woocommerce' ),
			'user_agent' => __( 'Browser', 'hostedfeed-openai-ads-for-woocommerce' ),
			'oppref'     => __( 'Ad click', 'hostedfeed-openai-ads-for-woocommerce' ),
			'obref'      => __( 'Browser reference', 'hostedfeed-openai-ads-for-woocommerce' ),
		);
		$parts   = array();
		foreach ( $labels as $key => $label ) {
			if ( is_array( $browser ) && ! empty( $browser[ $key ] ) ) {
				$parts[] = $label . ': ' . $browser[ $key ];
			}
		}
		return implode( '; ', $parts );
	}

	private function retry( WC_Order $order, array $record, $outcome ) {
		if ( $record['attempts'] >= self::MAX_ATTEMPTS ) {
			if ( 'key_rejected' !== $outcome ) {
				$this->finish( $order, $record, 'gave_up' );
				return;
			}
			// The key stays rejected: the order waits for a new one, within OpenAI's seven days.
			$record['state']   = 'waiting';
			$record['outcome'] = $outcome;
			$order->update_meta_data( self::ORDER_META, $record );
			$order->save_meta_data();
			$this->wait_for( array( $order->get_id() ) );
			return;
		}
		$record['outcome'] = $outcome;
		$order->update_meta_data( self::ORDER_META, $record );
		$order->save_meta_data();
		$delay = min( self::RETRY_BASE * pow( 2, $record['attempts'] - 1 ), self::RETRY_MAX );
		as_schedule_single_action( time() + (int) $delay, self::SEND_HOOK, array( $order->get_id() ), self::GROUP );
	}

	private function finish( WC_Order $order, array $record, $outcome ) {
		$record['state']   = 'finished';
		$record['outcome'] = $outcome;
		$order->update_meta_data( self::ORDER_META, $record );
		// The browser's IP address, user agent and references are needed only to send the order.
		$order->delete_meta_data( self::BROWSER_META );
		$order->save_meta_data();
	}

	private function wait_for( array $order_ids ) {
		$waiting = array_values( array_unique( array_merge( $this->waiting_ids(), array_filter( array_map( 'absint', $order_ids ) ) ) ) );
		update_option( self::WAITING_OPTION, array_slice( $waiting, -self::MAX_WAITING ), false );
	}

	private function waiting_ids() {
		$order_ids = get_option( self::WAITING_OPTION, array() );
		return is_array( $order_ids ) ? array_values( array_filter( array_map( 'absint', $order_ids ) ) ) : array();
	}

	private function set_status( $status ) {
		$settings = get_option( self::OPTION, array() );
		if ( is_array( $settings ) && isset( $settings['key'] ) ) {
			$settings['status'] = $status;
			update_option( self::OPTION, $settings, false );
		}
	}

	/** Orders still waiting to be sent although they were queued more than the given seconds ago. */
	public function waiting_longer_than( $seconds ) {
		$count = 0;
		foreach ( array_unique( array_merge( $this->waiting_ids(), $this->pending_order_ids() ) ) as $order_id ) {
			$order  = wc_get_order( $order_id );
			$record = $order instanceof WC_Order ? $order->get_meta( self::ORDER_META ) : null;
			if ( is_array( $record ) && in_array( $record['state'], array( 'queued', 'waiting' ), true ) && isset( $record['queued_at'] ) && time() - (int) $record['queued_at'] > $seconds ) {
				++$count;
			}
		}
		return $count;
	}

	private function pending_order_ids() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}
		$ids = array();
		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => self::SEND_HOOK,
				'group'    => self::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 200,
			)
		) as $action ) {
			$args = $action->get_args();
			if ( isset( $args[0] ) ) {
				$ids[] = absint( $args[0] );
			}
		}
		return array_unique( $ids );
	}
}
