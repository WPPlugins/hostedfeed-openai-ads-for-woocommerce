<?php

defined( 'ABSPATH' ) || exit;

/**
 * The OpenAI Ads Pixel in the storefront and the store's REST endpoints behind it:
 * the relay that forwards events when a browser blocks OpenAI's SDK, and the one-time
 * browser check started from the Pixel tab.
 */
final class PF_OAI_Ads_Measurement {
	const SCRIPT            = 'pf-oai-ads-measurement-pixel';
	const REST_NAMESPACE    = 'hostedfeed/v1';
	const EVENT_KEY_OPTION  = 'pf_oai_ads_event_key';
	const REGISTERED_META   = '_pf_oai_ads_registered';
	const ADDED_SESSION_KEY = 'pf_oai_ads_added';
	const DIAGNOSTIC_PREFIX = 'pf_oai_ads_diagnostic_';
	const DIAGNOSTIC_TTL    = 180;
	const RATE_PREFIX       = 'pf_oai_ads_rate_';
	const RATE_PER_MINUTE   = 120;
	const RELAY_ENDPOINT    = 'https://bzr.openai.com/v1/sdk/events';
	const RELAY_EVENTS      = array( 'page_viewed', 'contents_viewed', 'checkout_started', 'items_added', 'order_created' );
	const MAX_CONTENTS      = 20;
	const REPORT_WINDOW     = 86400;
	const MAX_URL           = 7000;
	const MAX_TEXT          = 256;
	// ISO 4217 exponents other than 2.
	const CURRENCY_DIGITS = array(
		'BIF' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'ISK' => 0,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'PYG' => 0,
		'RWF' => 0,
		'UGX' => 0,
		'UYI' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'BHD' => 3,
		'IQD' => 3,
		'JOD' => 3,
		'KWD' => 3,
		'LYD' => 3,
		'OMR' => 3,
		'TND' => 3,
	);
	const SIGNALS           = array(
		'adapter_loaded',
		'consent_api_unavailable',
		'consent_type_missing',
		'marketing_consent_not_granted',
		'marketing_consent_granted',
		'marketing_consent_withdrawn',
		'sdk_script_started',
		'sdk_script_loaded',
		'sdk_script_failed',
		'sdk_already_present',
		'sdk_call_invoked',
		'relay_sent',
	);

	private $plugin;

	public function __construct( PF_OAI_Ads_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function initialize() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), PHP_INT_MAX );
		add_action( 'woocommerce_add_to_cart', array( $this, 'remember_added' ), 10, 4 );
		add_action( 'woocommerce_created_customer', array( $this, 'remember_registration' ), 10, 1 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * The purchase event id shared by the browser Pixel and the server copy of the order.
	 * It is keyed with this store's secret so OpenAI never learns the order number.
	 */
	public static function order_event_id( $order_id ) {
		$key = get_option( self::EVENT_KEY_OPTION, '' );
		if ( ! is_string( $key ) || strlen( $key ) < 64 ) {
			$key = wp_generate_password( 64, false, false );
			update_option( self::EVENT_KEY_OPTION, $key, false );
		}

		$bytes    = substr( hash_hmac( 'sha256', (string) absint( $order_id ), $key, true ), 0, 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x80 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}

	/**
	 * An amount in the currency's minor units (ISO 4217): the one number the browser and the
	 * server both send for an order.
	 */
	public static function minor_units( $amount, $currency ) {
		if ( ! is_numeric( $amount ) || ! is_string( $currency ) || ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return null;
		}
		$digits = isset( self::CURRENCY_DIGITS[ $currency ] ) ? self::CURRENCY_DIGITS[ $currency ] : 2;
		$value  = (int) round( (float) $amount * pow( 10, $digits ) );
		return $value >= 0 && $value <= 9007199254740991 ? $value : null;
	}

	/**
	 * Text as OpenAI should see it: entities decoded (WordPress writes a dash in titles as
	 * "&#8211;"), tags and repeated spaces removed, at most 256 bytes.
	 */
	public static function text( $value ) {
		return self::cut( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true ), self::MAX_TEXT );
	}

	/**
	 * At most this many bytes, without a character cut in half.
	 */
	public static function cut( $text, $bytes ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}
		$text = substr( $text, 0, $bytes );
		for ( $dropped = 0; $dropped < 3 && ! preg_match( '//u', $text ); $dropped++ ) {
			$text = substr( $text, 0, -1 );
		}
		return $text;
	}

	/**
	 * Whether a consent plugin works with the WordPress Consent API: without a consent type the
	 * API treats every visitor as consenting, so the Pixel does not measure then.
	 */
	public static function consent_state() {
		if ( ! function_exists( 'wp_has_consent' ) ) {
			return 'missing';
		}
		$type = function_exists( 'wp_get_consent_type' ) ? (string) wp_get_consent_type() : '';
		return '' !== $type || apply_filters( 'wp_consent_api_waitfor_consent_hook', false ) ? 'ready' : 'no_type'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The WP Consent API filter.
	}

	public function enqueue() {
		$settings = $this->plugin->get_pixel_settings();
		if ( ! $settings['enabled'] || is_admin() || ! $this->plugin->is_woocommerce_available() || is_feed() ) {
			return;
		}

		$dependencies = array();
		if ( wp_script_is( 'wp-consent-api', 'registered' ) ) {
			$dependencies[] = 'wp-consent-api';
		}
		if ( wp_script_is( 'jquery', 'registered' ) ) {
			$dependencies[] = 'jquery';
		}

		wp_enqueue_script( self::SCRIPT, PF_OAI_ADS_URL . 'assets/storefront.js', $dependencies, PF_OAI_ADS_VERSION, true );

		$data = array(
			'pixelId'       => $settings['pixel_id'],
			'relayUrl'      => esc_url_raw( rest_url( self::REST_NAMESPACE . '/e' ) ),
			'diagnosticUrl' => esc_url_raw( rest_url( self::REST_NAMESPACE . '/d' ) ),
			'reportUrl'     => esc_url_raw( rest_url( self::REST_NAMESPACE . '/o' ) ),
			'signalUrl'     => esc_url_raw( rest_url( self::REST_NAMESPACE . '/s' ) ),
			'page'          => array(
				'name'         => self::text( wp_get_document_title() ),
				'content_type' => 'page',
			),
			'checkout'      => function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page(),
			'search'        => is_search() && 'product' === get_query_var( 'post_type' ),
			'serverOrders'  => $this->plugin->conversions()->sending(),
			// Where a visit may begin, and pages that continue one (cart, checkout, account).
			'publicPage'    => ( is_front_page() || is_home() || is_singular() || is_archive() ) && ! $this->private_page(),
			'continuing'    => $this->private_page() && ! is_search(),
		);

		$canonical = wp_get_canonical_url();
		if ( $canonical && strlen( esc_url_raw( $canonical ) ) <= self::MAX_TEXT ) {
			$data['page']['id'] = esc_url_raw( $canonical );
		}

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product instanceof WC_Product ) {
				$data['product'] = array(
					'id'           => 'wc_product_' . $product->get_id(),
					'name'         => self::text( $product->get_name() ),
					'content_type' => 'product',
				);
			}
		}

		$user_id = get_current_user_id();
		if ( $user_id ) {
			try {
				$user = PF_OAI_Ads_Customer::from_customer( new WC_Customer( $user_id ) )->sdk_user();
			} catch ( Exception $error ) {
				$user = array();
			}
			if ( $user ) {
				$data['user'] = $user;
			}
			$registered = absint( get_user_meta( $user_id, self::REGISTERED_META, true ) );
			if ( $registered ) {
				delete_user_meta( $user_id, self::REGISTERED_META );
				$data['registered'] = $registered > time() - DAY_IN_SECONDS;
			}
		}

		$added = $this->take_added();
		if ( $added ) {
			$data['added'] = $added;
		}

		$this->add_data( 'PF_OAI_ADS_PIXEL', $data );

		$order = $this->confirmed_order();
		if ( $order ) {
			$this->add_data( 'PF_OAI_ADS_ORDER', $this->order_data( $order ) );
		}
	}

	/**
	 * The order on its confirmation page, read from the page address and checked with the order
	 * key as WooCommerce does. Block themes build the page before the scripts are added, so the
	 * order is not taken from the confirmation page hooks.
	 */
	public function confirmed_order() {
		global $wp;
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() || empty( $wp->query_vars['order-received'] ) ) {
			return null;
		}
		$order = wc_get_order( absint( $wp->query_vars['order-received'] ) );
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key proves the order, as on the WooCommerce confirmation page.
		if ( ! $order instanceof WC_Order || ! is_string( $key ) || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return null;
		}
		return $order->has_status( array( 'failed', 'cancelled', 'refunded', 'checkout-draft' ) ) ? null : $order;
	}

	/**
	 * The order on its confirmation page. A purchase carries the shared event id, the amount, the
	 * products and the customer's hashed matching data, sent by the browser only after consent.
	 * Every placed order carries its reference, so the consenting browser reports it to this
	 * store, also one paid later (a bank transfer, a payment confirmed after the return, a Breeze
	 * order still `abandoned` when the shopper arrives): the server copy then carries the click.
	 */
	public function order_data( WC_Order $order ) {
		// Lets the consenting browser report the order to this store; never sent to OpenAI.
		$ref = array(
			'order' => $order->get_id(),
			'key'   => $order->get_order_key(),
		);
		if ( ! $this->plugin->counts_as_purchase( $order ) ) {
			return array( 'ref' => $ref );
		}

		$currency = strtoupper( $order->get_currency() );
		$data     = array( 'type' => 'contents' );
		$amount   = self::minor_units( $order->get_total(), $currency );
		if ( null !== $amount ) {
			$data['amount']   = $amount;
			$data['currency'] = $currency;
		}
		$data['contents'] = self::order_contents( $order );

		$order_data = array(
			'eventId' => self::order_event_id( $order->get_id() ),
			'ref'     => $ref,
			'data'    => $data,
		);
		$user       = PF_OAI_Ads_Customer::from_order( $order )->sdk_user();
		if ( $user ) {
			$order_data['user'] = $user;
		}
		return $order_data;
	}

	public static function order_contents( WC_Order $order, $limit = 50 ) {
		$contents = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( count( $contents ) >= $limit ) {
				break;
			}
			$product = $item->get_product();
			$content = array(
				'name'     => self::text( $item->get_name() ),
				'quantity' => max( 1, absint( $item->get_quantity() ) ),
			);
			if ( $product instanceof WC_Product ) {
				$content = array_merge(
					array( 'id' => ( $product instanceof WC_Product_Variation ? 'wc_variation_' : 'wc_product_' ) . $product->get_id() ),
					$content
				);
			}
			$contents[] = $content;
		}
		return $contents;
	}

	/**
	 * Additions that reload the page (the product page form, the Cart block) are measured on
	 * the next page; additions over AJAX are measured by the adapter as they happen.
	 */
	public function remember_added( $cart_item_key, $product_id, $quantity, $variation_id ) {
		if ( wp_doing_ajax() || ! $this->plugin->get_pixel_settings()['enabled'] || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$id      = absint( $variation_id ) ? 'wc_variation_' . absint( $variation_id ) : 'wc_product_' . absint( $product_id );
		$product = wc_get_product( absint( $variation_id ) ? absint( $variation_id ) : absint( $product_id ) );
		$added   = WC()->session->get( self::ADDED_SESSION_KEY, array() );
		$added   = is_array( $added ) ? array_slice( $added, -9 ) : array();
		$added[] = array_filter(
			array(
				'id'       => $id,
				'name'     => $product instanceof WC_Product ? self::text( $product->get_name() ) : '',
				'quantity' => max( 1, absint( $quantity ) ),
			)
		);
		WC()->session->set( self::ADDED_SESSION_KEY, $added );
	}

	public function remember_registration( $customer_id ) {
		if ( $this->plugin->get_pixel_settings()['enabled'] ) {
			update_user_meta( absint( $customer_id ), self::REGISTERED_META, time() );
		}
	}

	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/e',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'relay' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/o',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'order_report' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/s',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'store_signal' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/d',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'diagnostic_report' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The fallback for browsers that block OpenAI's SDK: the adapter posts the event here and the
	 * store forwards it over OpenAI's image-event transport. It carries no customer data.
	 */
	public function relay( WP_REST_Request $request ) {
		$settings = $this->plugin->get_pixel_settings();
		if ( ! $settings['enabled'] ) {
			return new WP_Error( 'pixel_disabled', 'The Pixel is disabled.', array( 'status' => 409 ) );
		}
		if ( ! $this->allowed_origin( $request->get_header( 'origin' ) ) ) {
			return new WP_Error( 'invalid_origin', 'Invalid origin.', array( 'status' => 403 ) );
		}
		if ( ! $this->within_rate_limit() ) {
			return new WP_Error( 'rate_limited', 'Too many events.', array( 'status' => 429 ) );
		}

		$body = $request->get_body();
		if ( strlen( $body ) > 16384 ) {
			return new WP_Error( 'too_large', 'The event is too large.', array( 'status' => 413 ) );
		}
		$event = self::parse_relay_event( $body );
		if ( is_wp_error( $event ) ) {
			return $event;
		}

		$url = self::image_event_url( $settings['pixel_id'], $event );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 5,
					'redirection' => 0,
					'headers'     => array( 'Referer' => home_url( '/' ) ),
				)
			);
			$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $status && 0 === strpos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'image/gif' ) ) {
				return new WP_REST_Response( null, 204 );
			}
			if ( 0 !== $status && 429 !== $status && $status < 500 ) {
				return new WP_Error( 'rejected', 'OpenAI rejected the event.', array( 'status' => 400 ) );
			}
		}

		return new WP_Error( 'unavailable', 'OpenAI is unavailable.', array( 'status' => 503 ) );
	}

	/**
	 * The consenting browser reports the purchase it measured: the visit source stays with the
	 * order, and with a Conversions API key the click references go to the server copy. Only the
	 * customer who holds the order key can report, and only for a day after the order.
	 */
	public function order_report( WP_REST_Request $request ) {
		if ( ! $this->plugin->get_pixel_settings()['enabled'] ) {
			return new WP_Error( 'pixel_disabled', 'The Pixel is disabled.', array( 'status' => 409 ) );
		}
		$body     = json_decode( $request->get_body(), true );
		$order_id = is_array( $body ) && isset( $body['order'] ) ? absint( $body['order'] ) : 0;
		$key      = is_array( $body ) && isset( $body['key'] ) && is_string( $body['key'] ) ? $body['key'] : '';
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return new WP_Error( 'unknown_order', 'Unknown order.', array( 'status' => 403 ) );
		}
		$placed = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
		// Every placed order, also one paid later, keeps its visit and the browser's references.
		if ( time() - $placed > self::REPORT_WINDOW || $order->has_status( array( 'failed', 'cancelled', 'refunded', 'checkout-draft' ) ) ) {
			return new WP_REST_Response( null, 204 );
		}

		$references = array();
		foreach ( array( 'oppref', 'obref' ) as $reference ) {
			if ( isset( $body[ $reference ] ) && is_string( $body[ $reference ] ) && preg_match( '/^[A-Za-z0-9_-]{1,256}$/', $body[ $reference ] ) ) {
				$references[ $reference ] = $body[ $reference ];
			}
		}
		$source = isset( $body['source'] ) ? PF_OAI_Ads_Visit_Source::parse( $body['source'] ) : null;
		PF_OAI_Ads_Visit_Source::record( $order, $source, isset( $references['oppref'] ) );
		$this->plugin->conversions()->remember_browser( $order, $references, $request->get_header( 'user_agent' ) );
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * The relay accepts only the standard commerce events in the shape the adapter sends.
	 */
	public static function parse_relay_event( $body ) {
		$invalid = new WP_Error( 'invalid_event', 'Invalid event.', array( 'status' => 400 ) );
		$event   = json_decode( (string) $body, true );
		if ( ! is_array( $event ) || array_diff( array_keys( $event ), array( 'name', 'event_id', 'data', 'oppref', 'replay' ) ) ) {
			return $invalid;
		}
		if ( ! isset( $event['name'], $event['event_id'], $event['data'] ) || ! in_array( $event['name'], self::RELAY_EVENTS, true ) ) {
			return $invalid;
		}
		if ( ! is_string( $event['event_id'] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $event['event_id'] ) ) {
			return $invalid;
		}

		$data = $event['data'];
		if ( ! is_array( $data ) || ! isset( $data['type'] ) || 'contents' !== $data['type'] || array_diff( array_keys( $data ), array( 'type', 'amount', 'currency', 'contents' ) ) ) {
			return $invalid;
		}
		if ( isset( $data['amount'] ) || isset( $data['currency'] ) ) {
			if ( ! isset( $data['amount'], $data['currency'] ) || ! is_int( $data['amount'] ) || $data['amount'] < 0 || $data['amount'] > 9007199254740991 || ! is_string( $data['currency'] ) || ! preg_match( '/^[A-Z]{3}$/', $data['currency'] ) ) {
				return $invalid;
			}
		}
		if ( isset( $data['contents'] ) ) {
			if ( ! is_array( $data['contents'] ) || array_values( $data['contents'] ) !== $data['contents'] ) {
				return $invalid;
			}
			$data['contents'] = array_slice( $data['contents'], 0, self::MAX_CONTENTS );
			foreach ( $data['contents'] as $index => $item ) {
				if ( ! is_array( $item ) || array_diff( array_keys( $item ), array( 'id', 'name', 'quantity', 'content_type' ) ) ) {
					return $invalid;
				}
				foreach ( array( 'id', 'name' ) as $key ) {
					if ( isset( $item[ $key ] ) && ! is_string( $item[ $key ] ) ) {
						return $invalid;
					}
				}
				// A long name is shortened and a long page address left out; the event still counts.
				if ( isset( $item['name'] ) ) {
					$data['contents'][ $index ]['name'] = self::cut( $item['name'], self::MAX_TEXT );
				}
				if ( isset( $item['id'] ) && strlen( $item['id'] ) > self::MAX_TEXT ) {
					unset( $data['contents'][ $index ]['id'] );
				}
				if ( isset( $item['quantity'] ) && ( ! is_int( $item['quantity'] ) || $item['quantity'] < 1 || $item['quantity'] > 2147483647 ) ) {
					return $invalid;
				}
				if ( isset( $item['content_type'] ) && ! in_array( $item['content_type'], array( 'page', 'product' ), true ) ) {
					return $invalid;
				}
			}
		}
		if ( isset( $event['oppref'] ) && ( ! is_string( $event['oppref'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,256}$/', $event['oppref'] ) ) ) {
			return $invalid;
		}
		if ( isset( $event['replay'] ) && ! is_bool( $event['replay'] ) ) {
			return $invalid;
		}

		return array(
			'name'     => $event['name'],
			'event_id' => $event['event_id'],
			'data'     => $data,
			'oppref'   => isset( $event['oppref'] ) ? $event['oppref'] : '',
		);
	}

	/**
	 * The image-event address for one event. When it would be too long, product names are left
	 * out first and then the last products, so the event and its amount still reach OpenAI.
	 */
	public static function image_event_url( $pixel_id, array $event ) {
		$build = static function ( array $event ) use ( $pixel_id ) {
			return self::RELAY_ENDPOINT . '?' . http_build_query( self::image_event_parameters( $pixel_id, $event ), '', '&', PHP_QUERY_RFC3986 );
		};
		$url   = $build( $event );
		if ( strlen( $url ) > self::MAX_URL && ! empty( $event['data']['contents'] ) ) {
			foreach ( array_keys( $event['data']['contents'] ) as $index ) {
				unset( $event['data']['contents'][ $index ]['name'] );
			}
			$url = $build( $event );
			while ( strlen( $url ) > self::MAX_URL && count( $event['data']['contents'] ) > 1 ) {
				array_pop( $event['data']['contents'] );
				$url = $build( $event );
			}
		}
		if ( strlen( $url ) > self::MAX_URL ) {
			return new WP_Error( 'too_large', 'The event is too large.', array( 'status' => 413 ) );
		}
		return $url;
	}

	public static function image_event_parameters( $pixel_id, array $event ) {
		$params = array(
			'pid'      => $pixel_id,
			'event'    => $event['name'],
			'event_id' => $event['event_id'],
		);
		foreach ( $event['data'] as $key => $value ) {
			$params[ 'data[' . $key . ']' ] = is_array( $value ) ? wp_json_encode( $value ) : (string) $value;
		}
		if ( '' !== $event['oppref'] ) {
			$params['oppref'] = $event['oppref'];
		}
		return $params;
	}

	/**
	 * Opens a browser check: the token lives for three minutes and collects only fixed signals.
	 */
	public static function start_diagnostic( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) ) {
			return false;
		}
		set_transient( self::DIAGNOSTIC_PREFIX . hash( 'sha256', $token ), array(), self::DIAGNOSTIC_TTL );
		return true;
	}

	public static function diagnostic_signals( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) ) {
			return array();
		}
		$signals = get_transient( self::DIAGNOSTIC_PREFIX . hash( 'sha256', $token ) );
		return is_array( $signals ) ? array_values( $signals ) : array();
	}

	/**
	 * A storefront page tells the store that another integration runs the same Pixel ID, so the
	 * owner can be warned about counting twice. Only that one signal is accepted.
	 */
	public function store_signal( WP_REST_Request $request ) {
		$signal = (string) $request->get_param( 'signal' );
		if ( 'sdk_already_present' === $signal && $this->plugin->get_pixel_settings()['enabled'] && $this->allowed_origin( $request->get_header( 'origin' ) ) && $this->within_rate_limit() ) {
			PF_OAI_Ads_Notifications::record_signal( $signal );
		}
		return new WP_REST_Response( null, 204 );
	}

	public function diagnostic_report( WP_REST_Request $request ) {
		$token  = (string) $request->get_param( 'token' );
		$signal = (string) $request->get_param( 'signal' );
		if ( preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) && in_array( $signal, self::SIGNALS, true ) ) {
			$key     = self::DIAGNOSTIC_PREFIX . hash( 'sha256', $token );
			$signals = get_transient( $key );
			if ( is_array( $signals ) && ! in_array( $signal, $signals, true ) ) {
				$signals[] = $signal;
				set_transient( $key, $signals, self::DIAGNOSTIC_TTL );
			}
		}
		return new WP_REST_Response( null, 204 );
	}

	private function private_page() {
		return is_search() || is_404()
			|| ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) );
	}

	private function take_added() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}
		$added = WC()->session->get( self::ADDED_SESSION_KEY, array() );
		if ( empty( $added ) ) {
			return array();
		}
		WC()->session->set( self::ADDED_SESSION_KEY, null );
		return is_array( $added ) ? array_values( $added ) : array();
	}

	private function allowed_origin( $origin ) {
		if ( ! is_string( $origin ) || '' === $origin ) {
			return false;
		}
		foreach ( array( home_url(), site_url() ) as $url ) {
			$parts   = wp_parse_url( $url );
			$allowed = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
			if ( strtolower( $origin ) === strtolower( $allowed ) ) {
				return true;
			}
		}
		return false;
	}

	private function within_rate_limit() {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key     = self::RATE_PREFIX . md5( $address . '|' . floor( time() / MINUTE_IN_SECONDS ) );
		$count   = (int) get_transient( $key );
		if ( $count >= self::RATE_PER_MINUTE ) {
			return false;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	private function add_data( $name, array $data ) {
		wp_add_inline_script(
			self::SCRIPT,
			'window.' . $name . ' = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';',
			'before'
		);
	}
}
