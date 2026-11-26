<?php

defined( 'ABSPATH' ) || exit;

/**
 * Optional e-mail alerts and a weekly summary of sales from ChatGPT, sent by the plugin author's
 * notification service. Nothing leaves the store until the owner turns them on.
 */
final class PF_OAI_Ads_Notifications {
	const OPTION           = 'pf_oai_ads_notifications';
	const SIGNALS_OPTION   = 'pf_oai_ads_pixel_signals';
	const CHECK_HOOK       = 'pf_oai_ads_notifications_check';
	const ACTION           = 'pf_oai_ads_notifications';
	const RESULT_ARG       = 'pf-oai-ads-notifications';
	const ENDPOINT         = 'https://notify.syntropicsignal.ai/v1/';
	const PRIVACY_URL      = 'https://syntropicsignal.ai/privacy/';
	const ALERT_REPEAT     = 259200;
	const WEEKLY_REPEAT    = 518400;
	const WEEKLY_LATEST    = 691200;
	const STALE_AFTER      = 172800;
	const SILENT_ORDERS    = 10;
	const SIGNAL_WITHIN    = 604800;
	const STUCK_AFTER      = 86400;
	const ORDERS_PER_PAGE  = 200;
	const MAX_WEEK_ORDERS  = 10000;
	const AI_CHANNELS      = array( 'chatgpt_ads', 'chatgpt', 'ai_assistant' );

	/** @var PF_OAI_Ads_Plugin */
	private $plugin;

	public function __construct( PF_OAI_Ads_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function initialize() {
		add_action( self::CHECK_HOOK, array( $this, 'run_checks' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'schedule' ) );
			add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_form' ) );
			add_action( 'admin_notices', array( $this, 'render_notice' ) );
		}
	}

	public function schedule() {
		if ( ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CHECK_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CHECK_HOOK );
	}

	/** The service address; a filter points tests and local runs at their own copy. */
	public static function endpoint() {
		return (string) apply_filters( 'pf_oai_ads_notifications_endpoint', self::ENDPOINT );
	}

	public function settings() {
		$stored = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'state'       => '',
				'email'       => '',
				'token'       => '',
				'locale'      => '',
				'answered_at' => 0,
				'sent'        => array(),
				'weekly_at'   => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	private function save( array $settings ) {
		update_option( self::OPTION, $settings, false );
	}

	public function is_active() {
		$settings = $this->settings();
		return 'active' === $settings['state'] && '' !== $settings['token'];
	}

	/** The owner has not said yes or no yet. */
	public function awaits_answer() {
		return '' === $this->settings()['state'];
	}

	public function subscribe( $email ) {
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Enter a valid e-mail address.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}
		$locale = get_user_locale();
		$data   = array_merge(
			$this->site_meta(),
			array(
				'email'     => $email,
				'site_url'  => home_url( '/' ),
				'site_name' => $this->site_name(),
				'locale'    => $locale,
				'currency'  => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			)
		);
		$result = $this->request( 'POST', 'sites', $data );
		if ( is_wp_error( $result ) || 201 !== $result['code'] || empty( $result['data']['token'] ) || ! is_string( $result['data']['token'] ) ) {
			return new WP_Error( 'service_unavailable', __( 'The notification service could not be reached. Try again in a moment.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}

		$this->save(
			array(
				'state'       => 'active',
				'email'       => $email,
				'token'       => $result['data']['token'],
				'locale'      => $locale,
				'answered_at' => time(),
				'sent'        => array(),
				// The first summary covers the first full week after turning them on.
				'weekly_at'   => time(),
			)
		);
		$this->schedule();
		return true;
	}

	public function decline() {
		$settings                = $this->settings();
		$settings['state']       = 'declined';
		$settings['answered_at'] = time();
		$this->save( $settings );
	}

	public function turn_off() {
		$settings = $this->settings();
		if ( '' !== $settings['token'] ) {
			$this->request( 'DELETE', 'sites', null, $settings['token'] );
		}
		$settings['state']       = 'off';
		$settings['token']       = '';
		$settings['answered_at'] = time();
		$this->save( $settings );
	}

	/** Lets the service tell the plugin's author that the store turned the plugin off. */
	public function report_deactivation() {
		if ( $this->is_active() ) {
			$this->report( array( 'kind' => 'deactivated' ), 3 );
		}
	}

	/**
	 * Daily: problems found in the store go out at most once in three days each, and on Mondays
	 * the summary of the previous week.
	 */
	public function run_checks() {
		if ( ! $this->is_active() || ! $this->plugin->is_woocommerce_available() ) {
			return;
		}
		$settings = $this->settings();
		$switched = '' !== $settings['locale'] && switch_to_locale( $settings['locale'] );
		try {
			$now    = time();
			$alerts = array();
			foreach ( $this->alerts() as $alert ) {
				$last = isset( $settings['sent'][ $alert['code'] ] ) ? (int) $settings['sent'][ $alert['code'] ] : 0;
				if ( $now - $last >= self::ALERT_REPEAT ) {
					$alerts[] = $alert;
				}
			}
			if ( $alerts && $this->report(
				array(
					'kind'   => 'alert',
					'alerts' => $alerts,
				)
			) ) {
				$settings = $this->settings();
				foreach ( $alerts as $alert ) {
					$settings['sent'][ $alert['code'] ] = $now;
				}
				$this->save( $settings );
			}

			$since_weekly = $now - (int) $this->settings()['weekly_at'];
			$monday       = 1 === (int) wp_date( 'N', $now );
			if ( $this->is_active() && $since_weekly >= self::WEEKLY_REPEAT && ( $monday || $since_weekly >= self::WEEKLY_LATEST ) ) {
				$current = $this->alerts();
				if ( $this->report(
					array(
						'kind'   => 'weekly',
						'week'   => $this->weekly_summary( $now ),
						'alerts' => wp_list_pluck( $current, 'code' ),
					)
				) ) {
					$settings              = $this->settings();
					$settings['weekly_at'] = $now;
					$this->save( $settings );
				}
			}
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Problems the store can see itself, from the cases seen with the same app on other platforms:
	 * a feed that stops updating or loses most products, a Pixel that measures nothing or runs
	 * twice, and orders the Conversions API cannot send.
	 */
	public function alerts() {
		$alerts    = array();
		$status    = $this->plugin->get_status();
		$generated = ! empty( $status['last_generated_at'] ) ? strtotime( $status['last_generated_at'] ) : 0;
		if ( ! empty( $status['last_error'] ) ) {
			$alerts[] = array(
				'code'    => 'feed_failed',
				'message' => (string) $status['last_error'],
				'since'   => $generated ? gmdate( 'c', $generated ) : null,
			);
		} elseif ( $generated && time() - $generated > self::STALE_AFTER ) {
			$alerts[] = array(
				'code'  => 'feed_stale',
				'since' => gmdate( 'c', $generated ),
			);
		}
		if ( $generated && empty( $status['last_error'] ) ) {
			$output   = isset( $status['output_items'] ) ? (int) $status['output_items'] : 0;
			$excluded = isset( $status['excluded_items'] ) ? (int) $status['excluded_items'] : 0;
			$reasons  = isset( $status['excluded_reasons'] ) && is_array( $status['excluded_reasons'] ) ? PF_OAI_Ads_Catalog::exclusion_summary( $status['excluded_reasons'] ) : '';
			if ( 0 === $output && $excluded > 0 ) {
				$alerts[] = array(
					'code'    => 'feed_empty',
					'reasons' => $reasons,
				);
			} elseif ( $output + $excluded >= 10 && $excluded * 2 > $output + $excluded ) {
				$alerts[] = array(
					'code'    => 'feed_excluded',
					'count'   => $excluded,
					'total'   => $output + $excluded,
					'reasons' => $reasons,
				);
			}
		}

		if ( $this->plugin->get_pixel_settings()['enabled'] ) {
			if ( 'missing' === PF_OAI_Ads_Measurement::consent_state() ) {
				$alerts[] = array( 'code' => 'pixel_no_consent' );
			} else {
				$recent = $this->order_counts( time() - WEEK_IN_SECONDS, time() );
				if ( $recent['orders'] >= self::SILENT_ORDERS && 0 === $recent['measured'] ) {
					$alerts[] = array(
						'code'  => 'pixel_silent',
						'count' => $recent['orders'],
					);
				}
			}
			$seen = self::signal_seen( 'sdk_already_present' );
			if ( $seen && time() - $seen < self::SIGNAL_WITHIN ) {
				$alerts[] = array(
					'code'  => 'pixel_duplicate',
					'since' => gmdate( 'c', $seen ),
				);
			}
		}

		$conversions = $this->plugin->conversions();
		if ( '' !== $conversions->get_key() ) {
			if ( PF_OAI_Ads_Conversions::STATUS_REJECTED === $conversions->get_status() ) {
				$alerts[] = array( 'code' => 'capi_key_rejected' );
			} else {
				$stuck = $conversions->waiting_longer_than( self::STUCK_AFTER );
				if ( $stuck > 0 ) {
					$alerts[] = array(
						'code'  => 'capi_stuck',
						'count' => $stuck,
					);
				}
			}
		}
		return $alerts;
	}

	/**
	 * The previous full week (Monday to Sunday, store time): every order counted as a purchase,
	 * those whose visit came from ChatGPT Ads, ChatGPT or another AI assistant, and the products
	 * bought most through them. Sums only, no customer data.
	 */
	public function weekly_summary( $now ) {
		$timezone = wp_timezone();
		$monday   = ( new DateTimeImmutable( '@' . (int) $now ) )->setTimezone( $timezone )->setTime( 0, 0 );
		$monday   = $monday->modify( '-' . ( (int) $monday->format( 'N' ) - 1 ) . ' days' );
		$start    = $monday->modify( '-7 days' );
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';

		$totals = array(
			'orders'        => array(
				'count' => 0,
				'value' => 0.0,
			),
			'chatgpt_ads'   => array(
				'count' => 0,
				'value' => 0.0,
			),
			'chatgpt'       => array(
				'count' => 0,
				'value' => 0.0,
			),
			'ai_assistant'  => array(
				'count' => 0,
				'value' => 0.0,
			),
		);
		$measured  = 0;
		$capi_sent = 0;
		$products  = array();
		$this->each_order(
			$start->getTimestamp(),
			$monday->getTimestamp() - 1,
			function ( WC_Order $order ) use ( $currency, &$totals, &$measured, &$capi_sent, &$products ) {
				$value = $order->get_currency() === $currency ? (float) $order->get_total() : 0.0;
				++$totals['orders']['count'];
				$totals['orders']['value'] += $value;
				$capi = $order->get_meta( PF_OAI_Ads_Conversions::ORDER_META );
				if ( is_array( $capi ) && isset( $capi['outcome'] ) && 'sent' === $capi['outcome'] ) {
					++$capi_sent;
				}
				$source = $order->get_meta( PF_OAI_Ads_Visit_Source::ORDER_META );
				if ( ! is_array( $source ) ) {
					return;
				}
				++$measured;
				$channel = isset( $source['channel'] ) ? (string) $source['channel'] : '';
				if ( ! in_array( $channel, self::AI_CHANNELS, true ) ) {
					return;
				}
				++$totals[ $channel ]['count'];
				$totals[ $channel ]['value'] += $value;
				foreach ( $order->get_items( 'line_item' ) as $item ) {
					$name              = wp_strip_all_tags( $item->get_name() );
					$products[ $name ] = ( isset( $products[ $name ] ) ? $products[ $name ] : 0 ) + max( 1, (int) $item->get_quantity() );
				}
			}
		);
		arsort( $products );

		$status = $this->plugin->get_status();
		$round  = static function ( array $figures ) {
			return array(
				'count' => $figures['count'],
				'value' => round( $figures['value'], 2 ),
			);
		};
		return array(
			'from'            => $start->format( 'Y-m-d' ),
			'to'              => $monday->modify( '-1 day' )->format( 'Y-m-d' ),
			'currency'        => $currency,
			'orders'          => $round( $totals['orders'] ),
			'measured'        => $measured,
			'chatgpt_ads'     => $round( $totals['chatgpt_ads'] ),
			'chatgpt'         => $round( $totals['chatgpt'] ),
			'ai_assistants'   => $round( $totals['ai_assistant'] ),
			'top_products'    => array_slice( array_map( 'strval', array_keys( $products ) ), 0, 3 ),
			'capi_enabled'    => '' !== $this->plugin->conversions()->get_key(),
			'capi_sent'       => $capi_sent,
			'feed_items'      => isset( $status['output_items'] ) ? (int) $status['output_items'] : null,
			'feed_excluded'   => isset( $status['excluded_items'] ) ? (int) $status['excluded_items'] : null,
			'feed_updated_at' => ! empty( $status['last_generated_at'] ) ? (string) $status['last_generated_at'] : null,
			'pixel_enabled'   => $this->plugin->get_pixel_settings()['enabled'],
		);
	}

	/** Orders counted as purchases in a period, and how many of them have a measured visit. */
	private function order_counts( $from, $to ) {
		$counts = array(
			'orders'   => 0,
			'measured' => 0,
		);
		$this->each_order(
			$from,
			$to,
			function ( WC_Order $order ) use ( &$counts ) {
				++$counts['orders'];
				if ( is_array( $order->get_meta( PF_OAI_Ads_Visit_Source::ORDER_META ) ) ) {
					++$counts['measured'];
				}
			}
		);
		return $counts;
	}

	private function each_order( $from, $to, callable $visit ) {
		$seen = 0;
		for ( $page = 1; $seen < self::MAX_WEEK_ORDERS; $page++ ) {
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'limit'        => self::ORDERS_PER_PAGE,
					'page'         => $page,
					'date_created' => (int) $from . '...' . (int) $to,
					'orderby'      => 'ID',
					'order'        => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				if ( $order instanceof WC_Order && $this->plugin->counts_as_purchase( $order ) ) {
					$visit( $order );
				}
			}
			$seen += count( $orders );
			if ( count( $orders ) < self::ORDERS_PER_PAGE ) {
				break;
			}
		}
	}

	/** The storefront reports that another integration runs the same Pixel ID. */
	public static function record_signal( $signal ) {
		$signals = get_option( self::SIGNALS_OPTION, array() );
		$signals = is_array( $signals ) ? $signals : array();
		$last    = isset( $signals[ $signal ] ) ? (int) $signals[ $signal ] : 0;
		if ( time() - $last >= HOUR_IN_SECONDS ) {
			$signals[ $signal ] = time();
			update_option( self::SIGNALS_OPTION, $signals, false );
		}
	}

	public static function signal_seen( $signal ) {
		$signals = get_option( self::SIGNALS_OPTION, array() );
		return is_array( $signals ) && isset( $signals[ $signal ] ) ? (int) $signals[ $signal ] : 0;
	}

	private function report( array $body, $timeout = 15 ) {
		$settings     = $this->settings();
		$body['site'] = $this->site_meta();
		$result       = $this->request( 'POST', 'reports', $body, $settings['token'], $timeout );
		if ( is_wp_error( $result ) ) {
			return false;
		}
		// Turned off from the link in an e-mail, or the registration was replaced.
		if ( 401 === $result['code'] || ( isset( $result['data']['active'] ) && false === $result['data']['active'] ) ) {
			$settings          = $this->settings();
			$settings['state'] = 'off';
			$settings['token'] = '';
			$this->save( $settings );
			return false;
		}
		return 200 === $result['code'];
	}

	private function request( $method, $path, $body = null, $token = '', $timeout = 15 ) {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ),
		);
		if ( '' !== $token ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::endpoint() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'data' => is_array( $data ) ? $data : array(),
		);
	}

	private function site_meta() {
		return array(
			'plugin_version' => PF_OAI_ADS_VERSION,
			'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'admin_url'      => admin_url( 'admin.php?page=' . PF_OAI_Ads_Admin::PAGE_SLUG ),
		);
	}

	private function site_name() {
		$name = trim( wp_specialchars_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES ) );
		return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	public function handle_form() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this feed.', 'hostedfeed-openai-ads-for-woocommerce' ) );
		}
		check_admin_referer( self::ACTION );
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		$result = 'declined';
		if ( 'on' === $choice ) {
			$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			$done   = $this->subscribe( $email );
			$result = is_wp_error( $done ) ? $done->get_error_code() : 'on';
		} elseif ( 'off' === $choice ) {
			$this->turn_off();
			$result = 'off';
		} else {
			$this->decline();
		}
		$back = wp_get_referer();
		$back = $back ? $back : admin_url( 'admin.php?page=' . PF_OAI_Ads_Admin::PAGE_SLUG );
		wp_safe_redirect( add_query_arg( self::RESULT_ARG, $result, remove_query_arg( self::RESULT_ARG, $back ) ) );
		exit;
	}

	private function result() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects which result message to show.
		return isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : '';
	}

	private function result_message( $result ) {
		$messages = array(
			'on'                  => array( 'success', __( 'Notifications are on. A confirmation is on its way to your inbox.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'off'                 => array( 'success', __( 'Notifications are off.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'invalid_email'       => array( 'error', __( 'Enter a valid e-mail address.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
			'service_unavailable' => array( 'error', __( 'The notification service could not be reached. Try again in a moment.', 'hostedfeed-openai-ads-for-woocommerce' ) ),
		);
		return isset( $messages[ $result ] ) ? $messages[ $result ] : null;
	}

	/** The question on the Dashboard and Plugins screens, until the owner answers it. */
	public function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( 'manage_woocommerce' ) || ! $this->plugin->is_woocommerce_available() ) {
			return;
		}
		$message = $this->result_message( $this->result() );
		if ( $message ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $message[0] ), esc_html( $message[1] ) );
		}
		if ( ! $this->awaits_answer() ) {
			return;
		}
		?>
		<div class="notice notice-info pf-oai-ads-notify-notice">
			<?php $this->render_question( 'notice' ); ?>
		</div>
		<?php
	}

	/** The question at the top of the plugin screen, until the owner answers it. */
	public function render_card() {
		$message = $this->result_message( $this->result() );
		if ( $message ) {
			printf( '<p class="pf-oai-ads-notify-result %1$s" role="status">%2$s</p>', esc_attr( $message[0] ), esc_html( $message[1] ) );
		}
		if ( ! $this->awaits_answer() ) {
			return;
		}
		?>
		<div class="pf-oai-ads-card pf-oai-ads-notify-card">
			<?php $this->render_question( 'card' ); ?>
		</div>
		<?php
	}

	private function render_question( $place ) {
		$user = wp_get_current_user();
		?>
		<form class="pf-oai-ads-notify-form" data-pf-oai-ads-lock action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<p class="pf-oai-ads-notify-title"><strong><?php esc_html_e( 'Get alerts and a weekly summary of sales from ChatGPT by e-mail', 'hostedfeed-openai-ads-for-woocommerce' ); ?></strong></p>
			<p><?php esc_html_e( 'We e-mail you when the product feed or the Pixel stops working, and every Monday we sum up the orders that came from ChatGPT Ads and ChatGPT. It is free and you can turn it off at any time.', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<p class="pf-oai-ads-notify-row">
				<label class="screen-reader-text" for="pf-oai-ads-notify-email-<?php echo esc_attr( $place ); ?>"><?php esc_html_e( 'E-mail address', 'hostedfeed-openai-ads-for-woocommerce' ); ?></label>
				<input id="pf-oai-ads-notify-email-<?php echo esc_attr( $place ); ?>" type="email" name="email" value="<?php echo esc_attr( $user->user_email ); ?>" required class="regular-text">
				<button class="button button-primary pf-oai-ads-btn" type="submit" name="choice" value="on"><?php esc_html_e( 'Turn on notifications', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
				<button class="button pf-oai-ads-btn ghost" type="submit" name="choice" value="decline" formnovalidate><?php esc_html_e( 'Not now', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
			</p>
			<p class="description">
				<?php esc_html_e( 'Turning them on sends this e-mail address, the store address and name, the plugin settings status and weekly order totals (no customer data) to Syntropic, the author of the plugin. Nothing is sent before you agree.', 'hostedfeed-openai-ads-for-woocommerce' ); ?>
				<a href="<?php echo esc_url( self::PRIVACY_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'hostedfeed-openai-ads-for-woocommerce' ); ?></a>
			</p>
		</form>
		<?php
	}

	/** The switch in the Help tab: who gets the e-mails, or turning them on later. */
	public function render_settings() {
		$settings = $this->settings();
		?>
		<div class="pf-oai-ads-card">
			<p class="pf-oai-ads-eyebrow"><?php esc_html_e( 'E-mail notifications', 'hostedfeed-openai-ads-for-woocommerce' ); ?></p>
			<h2><?php esc_html_e( 'Alerts and the weekly summary', 'hostedfeed-openai-ads-for-woocommerce' ); ?></h2>
			<?php if ( $this->is_active() ) : ?>
				<p>
					<?php
					/* translators: %s: e-mail address. */
					echo esc_html( sprintf( __( 'On. Alerts and the Monday summary go to %s.', 'hostedfeed-openai-ads-for-woocommerce' ), $settings['email'] ) );
					?>
				</p>
				<form data-pf-oai-ads-lock action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<?php wp_nonce_field( self::ACTION ); ?>
					<button class="pf-oai-ads-btn ghost" type="submit" name="choice" value="off"><?php esc_html_e( 'Turn off notifications', 'hostedfeed-openai-ads-for-woocommerce' ); ?></button>
				</form>
			<?php else : ?>
				<?php $this->render_question( 'settings' ); ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
