<?php

defined( 'ABSPATH' ) || exit;

/**
 * Where a purchase's visit came from, as the Pixel adapter read it when the visit began: the
 * referring host, the campaign tags, which ad-click parameters the landing address carried
 * (never their values) and the public catalog page the visit began on. The store classifies it
 * into a channel, ChatGPT first, keeps it with the order and writes it to the WooCommerce log.
 * Nothing of it reaches OpenAI.
 */
final class PF_OAI_Ads_Visit_Source {
	const ORDER_META    = '_pf_oai_ads_source';
	const LOG_SOURCE    = 'hostedfeed-openai-ads';
	const CLICKS        = array( 'oppref', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'srsltid' );
	const CAMPAIGN_KEYS = array( 'utm_source', 'utm_medium', 'utm_campaign' );
	const PAID_MEDIA    = array( 'cpc', 'ppc', 'paid', 'paidsearch', 'paid_search', 'paid-search', 'paidsocial', 'paid_social', 'paid-social', 'cpm', 'cpa', 'cpv', 'display', 'ads', 'ad', 'banner', 'retargeting', 'remarketing' );
	const EMAIL_MEDIA   = array( 'email', 'e-mail', 'e_mail', 'newsletter', 'mailing' );
	// A host or a utm_source value, matched by its family; ordered from specific to general.
	const FAMILIES = array(
		'chatgpt'          => '/(?:^|\.)(?:chatgpt\.com|chat\.openai\.com)$|^(?:chatgpt|openai)$/',
		'ai_assistant'     => '/(?:^|\.)(?:perplexity\.ai|gemini\.google\.com|copilot\.microsoft\.com|claude\.ai|chat\.mistral\.ai|chat\.deepseek\.com|you\.com|meta\.ai|grok\.com)$|^(?:perplexity|gemini|copilot|claude|mistral|deepseek|grok)$/',
		'meta'             => '/(?:^|\.)(?:facebook\.com|fb\.com|fb\.me|instagram\.com|messenger\.com|threads\.net)$|^(?:facebook|fb|instagram|ig|meta|messenger|threads)$/',
		'google'           => '/(?:^|\.)google\.[a-z]{2,3}(?:\.[a-z]{2})?$|^(?:google|adwords)$/',
		'microsoft'        => '/(?:^|\.)bing\.com$|^(?:bing|microsoft|msn)$/',
		'tiktok'           => '/(?:^|\.)tiktok\.com$|^tiktok$/',
		'other_search'     => '/(?:^|\.)(?:duckduckgo\.com|yahoo\.com|yandex\.[a-z]{2,3}|ecosia\.org|search\.brave\.com|qwant\.com|startpage\.com)$|^(?:duckduckgo|yahoo|yandex|ecosia)$/',
		'price_comparison' => '/(?:^|\.)(?:ceneo\.pl|skapiec\.pl|nokaut\.pl|idealo\.[a-z]{2}|okazje\.info\.pl)$|^(?:ceneo|skapiec|nokaut|idealo)$/',
		'social'           => '/(?:^|\.)(?:youtube\.com|youtu\.be|linkedin\.com|lnkd\.in|pinterest\.[a-z.]+|x\.com|t\.co|twitter\.com|reddit\.com|wykop\.pl|snapchat\.com)$|^(?:youtube|linkedin|pinterest|twitter|x|reddit|wykop|snapchat)$/',
	);

	public function initialize() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );
	}

	/**
	 * The source as the adapter reported it, or null when it is anything else.
	 */
	public static function parse( $value ) {
		$keys = array_merge( array( 'direct', 'unknown', 'referrer', 'clicks', 'page' ), self::CAMPAIGN_KEYS );
		if ( ! is_array( $value ) || ( $value && array_values( $value ) === $value ) || array_diff( array_keys( $value ), $keys ) ) {
			return null;
		}
		$source = array();
		foreach ( array( 'direct', 'unknown' ) as $flag ) {
			if ( isset( $value[ $flag ] ) ) {
				if ( ! is_bool( $value[ $flag ] ) ) {
					return null;
				}
				if ( $value[ $flag ] ) {
					$source[ $flag ] = true;
				}
			}
		}
		if ( isset( $value['referrer'] ) ) {
			$host = $value['referrer'];
			if ( ! is_string( $host ) || strlen( $host ) > 253 || ! preg_match( '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $host ) ) {
				return null;
			}
			$source['referrer'] = $host;
		}
		foreach ( self::CAMPAIGN_KEYS as $key ) {
			if ( isset( $value[ $key ] ) ) {
				if ( ! is_string( $value[ $key ] ) || ! preg_match( '#^[a-z0-9 ._:/+-]{1,100}$#', $value[ $key ] ) ) {
					return null;
				}
				$source[ $key ] = $value[ $key ];
			}
		}
		if ( isset( $value['clicks'] ) ) {
			$clicks = $value['clicks'];
			if ( ! is_array( $clicks ) || array_values( $clicks ) !== $clicks || count( array_filter( $clicks, 'is_string' ) ) !== count( $clicks ) || count( array_unique( $clicks ) ) !== count( $clicks ) || array_diff( $clicks, self::CLICKS ) ) {
				return null;
			}
			if ( $clicks ) {
				$source['clicks'] = $clicks;
			}
		}
		// A landing page that is not a public catalog page is left out; the rest of the source stays.
		if ( isset( $value['page'] ) && self::valid_page( $value['page'] ) ) {
			$source['page'] = $value['page'];
		}
		return $source;
	}

	/**
	 * A catalog page path: never the cart, checkout, account, payment or search addresses.
	 */
	public static function valid_page( $page ) {
		return is_string( $page ) && strlen( $page ) <= 256
			&& (bool) preg_match( '#^(?:/[A-Za-z0-9%._~+,-]{1,200}){1,6}/?$|^/$#', $page )
			&& ! preg_match( '#^(?:/[a-z]{2})?/(?:cart|basket|checkout|order|orders|order-received|order-pay|my-account|account|panel|login|signup|register|password|lost-password|payment|newsletter|s|search|searchquery|wp-admin|wp-login\.php)(?:/|$)#i', $page );
	}

	/**
	 * The channel of a visit; an ad click a browser kept from earlier counts as ChatGPT Ads.
	 */
	public static function channel( $source, $click_ref ) {
		$clicks = is_array( $source ) && isset( $source['clicks'] ) ? $source['clicks'] : array();
		if ( $click_ref || in_array( 'oppref', $clicks, true ) ) {
			return 'chatgpt_ads';
		}
		if ( ! is_array( $source ) ) {
			return 'unknown';
		}
		if ( array_intersect( $clicks, array( 'gclid', 'gbraid', 'wbraid' ) ) ) {
			return 'google_ads';
		}
		if ( in_array( 'msclkid', $clicks, true ) ) {
			return 'microsoft_ads';
		}
		if ( in_array( 'ttclid', $clicks, true ) ) {
			return 'tiktok_ads';
		}
		$utm_source = isset( $source['utm_source'] ) ? $source['utm_source'] : '';
		$medium     = isset( $source['utm_medium'] ) ? $source['utm_medium'] : '';
		$referrer   = isset( $source['referrer'] ) ? $source['referrer'] : '';
		$family     = self::family( $utm_source );
		if ( null === $family ) {
			$family = self::family( $referrer );
		}
		if ( in_array( 'fbclid', $clicks, true ) ) {
			$family = 'meta';
		}
		$paid = in_array( $medium, self::PAID_MEDIA, true );
		if ( in_array( $family, array( 'google', 'microsoft', 'tiktok', 'meta' ), true ) && $paid ) {
			return $family . '_ads';
		}
		if ( in_array( $family, array( 'chatgpt', 'ai_assistant', 'meta' ), true ) ) {
			return $family;
		}
		if ( in_array( $medium, self::EMAIL_MEDIA, true ) ) {
			return 'email';
		}
		if ( $paid ) {
			return 'other_ads';
		}
		if ( 'google' === $family || in_array( 'srsltid', $clicks, true ) ) {
			return in_array( 'srsltid', $clicks, true ) ? 'google_shopping' : 'google';
		}
		if ( null !== $family ) {
			return $family;
		}
		if ( '' !== $utm_source ) {
			return 'campaign';
		}
		if ( '' !== $referrer ) {
			return 'referral';
		}
		if ( ! empty( $source['direct'] ) ) {
			return 'direct';
		}
		return 'unknown';
	}

	public static function channel_label( $channel ) {
		$labels = array(
			'chatgpt_ads'      => __( 'ChatGPT Ads', 'hostedfeed-openai-ads-for-woocommerce' ),
			'chatgpt'          => __( 'ChatGPT', 'hostedfeed-openai-ads-for-woocommerce' ),
			'ai_assistant'     => __( 'Another AI assistant', 'hostedfeed-openai-ads-for-woocommerce' ),
			'google_ads'       => __( 'Google Ads', 'hostedfeed-openai-ads-for-woocommerce' ),
			'google_shopping'  => __( 'Google Shopping', 'hostedfeed-openai-ads-for-woocommerce' ),
			'google'           => __( 'Google search', 'hostedfeed-openai-ads-for-woocommerce' ),
			'microsoft_ads'    => __( 'Microsoft Ads', 'hostedfeed-openai-ads-for-woocommerce' ),
			'microsoft'        => __( 'Bing', 'hostedfeed-openai-ads-for-woocommerce' ),
			'meta_ads'         => __( 'Meta ads', 'hostedfeed-openai-ads-for-woocommerce' ),
			'meta'             => __( 'Facebook or Instagram', 'hostedfeed-openai-ads-for-woocommerce' ),
			'tiktok_ads'       => __( 'TikTok ads', 'hostedfeed-openai-ads-for-woocommerce' ),
			'tiktok'           => __( 'TikTok', 'hostedfeed-openai-ads-for-woocommerce' ),
			'other_search'     => __( 'Another search engine', 'hostedfeed-openai-ads-for-woocommerce' ),
			'price_comparison' => __( 'Price comparison site', 'hostedfeed-openai-ads-for-woocommerce' ),
			'social'           => __( 'Social media', 'hostedfeed-openai-ads-for-woocommerce' ),
			'email'            => __( 'E-mail', 'hostedfeed-openai-ads-for-woocommerce' ),
			'other_ads'        => __( 'Other ads', 'hostedfeed-openai-ads-for-woocommerce' ),
			'campaign'         => __( 'Campaign link', 'hostedfeed-openai-ads-for-woocommerce' ),
			'referral'         => __( 'Another website', 'hostedfeed-openai-ads-for-woocommerce' ),
			'direct'           => __( 'Direct visit', 'hostedfeed-openai-ads-for-woocommerce' ),
			'unknown'          => __( 'Unknown', 'hostedfeed-openai-ads-for-woocommerce' ),
		);
		return isset( $labels[ $channel ] ) ? $labels[ $channel ] : $labels['unknown'];
	}

	/**
	 * Keeps the source with the order the consenting browser reported, and writes the order to
	 * the WooCommerce log with its value and the names of the bought products. An order paid
	 * later (a bank transfer) is logged as an order, a paid one as a purchase.
	 */
	public static function record( WC_Order $order, $source, $click_ref ) {
		if ( is_array( $order->get_meta( self::ORDER_META ) ) ) {
			return;
		}
		$source              = is_array( $source ) ? $source : array( 'unknown' => true );
		$source['channel']   = self::channel( $source, $click_ref );
		$source['click_ref'] = (bool) $click_ref;
		$order->update_meta_data( self::ORDER_META, $source );
		$order->save_meta_data();

		if ( function_exists( 'wc_get_logger' ) ) {
			$products = array();
			foreach ( array_slice( $order->get_items( 'line_item' ), 0, 20 ) as $item ) {
				$products[] = function_exists( 'mb_substr' ) ? mb_substr( wp_strip_all_tags( $item->get_name() ), 0, 100 ) : substr( wp_strip_all_tags( $item->get_name() ), 0, 100 );
			}
			$fields = array_merge(
				array(
					'event'    => PF_OAI_Ads_Plugin::instance()->counts_as_purchase( $order ) ? 'purchase' : 'order',
					'order'    => $order->get_id(),
					'status'   => $order->get_status(),
					'value'    => (string) $order->get_total(),
					'currency' => $order->get_currency(),
					'products' => $products,
				),
				$source
			);
			wc_get_logger()->info( wp_json_encode( $fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), array( 'source' => self::LOG_SOURCE ) );
		}
	}

	public function add_meta_box( $screen, $order = null ) {
		$screen_id = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( $screen !== $screen_id && 'shop_order' !== $screen ) {
			return;
		}
		$order = $order instanceof WP_Post ? wc_get_order( $order->ID ) : $order;
		if ( ! $order instanceof WC_Order || ! is_array( $order->get_meta( self::ORDER_META ) ) ) {
			return;
		}
		add_meta_box(
			'pf-oai-ads-visit-source',
			__( 'OpenAI Ads: visit source', 'hostedfeed-openai-ads-for-woocommerce' ),
			array( $this, 'render_meta_box' ),
			$screen,
			'side',
			'low'
		);
	}

	public function render_meta_box( $post_or_order ) {
		$order  = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		$source = $order instanceof WC_Order ? $order->get_meta( self::ORDER_META ) : null;
		if ( ! is_array( $source ) ) {
			return;
		}
		$campaign = array();
		foreach ( self::CAMPAIGN_KEYS as $key ) {
			if ( ! empty( $source[ $key ] ) ) {
				$campaign[] = $source[ $key ];
			}
		}
		$rows = array(
			__( 'Channel', 'hostedfeed-openai-ads-for-woocommerce' )       => self::channel_label( isset( $source['channel'] ) ? $source['channel'] : 'unknown' ),
			__( 'Landing page', 'hostedfeed-openai-ads-for-woocommerce' )  => isset( $source['page'] ) ? $source['page'] : '',
			__( 'Campaign', 'hostedfeed-openai-ads-for-woocommerce' )      => implode( ' / ', $campaign ),
			__( 'Referring site', 'hostedfeed-openai-ads-for-woocommerce' ) => isset( $source['referrer'] ) ? $source['referrer'] : '',
			__( 'Ad click', 'hostedfeed-openai-ads-for-woocommerce' )      => ! empty( $source['clicks'] ) || ! empty( $source['click_ref'] ) ? __( 'yes', 'hostedfeed-openai-ads-for-woocommerce' ) : __( 'no', 'hostedfeed-openai-ads-for-woocommerce' ),
		);
		?>
		<dl class="pf-oai-ads-visit-source">
			<?php foreach ( $rows as $label => $value ) : ?>
				<?php if ( '' !== $value ) : ?>
					<dt><strong><?php echo esc_html( $label ); ?></strong></dt>
					<dd><?php echo esc_html( $value ); ?></dd>
				<?php endif; ?>
			<?php endforeach; ?>
		</dl>
		<p class="description"><?php esc_html_e( 'Recorded by the Pixel after marketing consent. It stays in the store and is not sent to OpenAI.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
		<?php
	}

	private static function family( $name ) {
		if ( '' === $name ) {
			return null;
		}
		foreach ( self::FAMILIES as $family => $pattern ) {
			if ( preg_match( $pattern, $name ) ) {
				return $family;
			}
		}
		return null;
	}
}
