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

	foreach ( array( 'products.csv', 'index.html' ) as $pf_oai_ads_filename ) {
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
wp_clear_scheduled_hook( 'pf_oai_ads_daily_sync' );
