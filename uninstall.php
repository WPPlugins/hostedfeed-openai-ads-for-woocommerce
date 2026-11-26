<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$pf_oai_ads_token = sanitize_key( get_option( 'pf_oai_ads_feed_token', '' ) );
if ( preg_match( '/^[a-z0-9]{40}$/', $pf_oai_ads_token ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
	$pf_oai_ads_filesystem = new WP_Filesystem_Direct( null );
	$pf_oai_ads_uploads    = wp_upload_dir();
	$pf_oai_ads_base       = trailingslashit( $pf_oai_ads_uploads['basedir'] ) . 'hostedfeed-openai-ads-for-woocommerce';
	$pf_oai_ads_directory  = trailingslashit( $pf_oai_ads_base ) . $pf_oai_ads_token;

	foreach ( array( 'products.csv', 'business.csv', 'index.html' ) as $pf_oai_ads_filename ) {
		$pf_oai_ads_path = trailingslashit( $pf_oai_ads_directory ) . $pf_oai_ads_filename;
		if ( file_exists( $pf_oai_ads_path ) ) {
			wp_delete_file( $pf_oai_ads_path );
		}
	}
	if ( is_dir( $pf_oai_ads_directory ) ) {
		$pf_oai_ads_filesystem->delete( $pf_oai_ads_directory, false, 'd' );
	}

	$pf_oai_ads_index = trailingslashit( $pf_oai_ads_base ) . 'index.html';
	if ( file_exists( $pf_oai_ads_index ) ) {
		wp_delete_file( $pf_oai_ads_index );
	}
	if ( is_dir( $pf_oai_ads_base ) ) {
		$pf_oai_ads_filesystem->delete( $pf_oai_ads_base, false, 'd' );
	}
}

delete_option( 'pf_oai_ads_feed_token' );
delete_option( 'pf_oai_ads_status' );
delete_option( 'pf_oai_ads_categories' );
delete_option( 'pf_oai_ads_pixel' );
delete_option( 'pf_oai_ads_event_key' );
delete_option( 'pf_oai_ads_capi' );
delete_option( 'pf_oai_ads_capi_waiting' );
delete_option( 'pf_oai_ads_notifications' );
delete_option( 'pf_oai_ads_pixel_signals' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'pf_oai_ads_send_order' );
	as_unschedule_all_actions( 'pf_oai_ads_forget_browser' );
}
// The browser data and send records kept on orders, in batches.
if ( function_exists( 'wc_get_orders' ) ) {
	foreach ( array( '_pf_oai_ads_browser', '_pf_oai_ads_capi' ) as $pf_oai_ads_meta ) {
		for ( $pf_oai_ads_batch = 0; $pf_oai_ads_batch < 1000; $pf_oai_ads_batch++ ) {
			$pf_oai_ads_orders = wc_get_orders(
				array(
					'limit'      => 100,
					'type'       => 'shop_order',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs once, on uninstall.
						array(
							'key'     => $pf_oai_ads_meta,
							'compare' => 'EXISTS',
						),
					),
				)
			);
			foreach ( $pf_oai_ads_orders as $pf_oai_ads_order ) {
				$pf_oai_ads_order->delete_meta_data( $pf_oai_ads_meta );
				$pf_oai_ads_order->save_meta_data();
			}
			if ( count( $pf_oai_ads_orders ) < 100 ) {
				break;
			}
		}
	}
}
delete_metadata( 'user', 0, '_pf_oai_ads_registered', '', true );
wp_clear_scheduled_hook( 'pf_oai_ads_daily_sync' );
wp_clear_scheduled_hook( 'pf_oai_ads_notifications_check' );
