<?php
/**
 * Plugin Name: OpenAI Ads and ChatGPT Ads for WooCommerce – HostedFeed
 * Plugin URI: https://syntropicsignal.ai/hostedfeed-openai-ads-for-woocommerce/
 * Description: Connect WooCommerce to OpenAI Ads and ChatGPT Ads with a daily product feed, the OpenAI Ads Pixel and the Conversions API.
 * Version: 1.4.0
 * Requires at least: 6.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * WC tested up to: 11.1
 * Author: Syntropic
 * Author URI: https://syntropicsignal.ai/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: hostedfeed-openai-ads-for-woocommerce
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'PF_OAI_ADS_VERSION', '1.4.0' );
define( 'PF_OAI_ADS_PLUGIN_LOCALE_FILTER', 'plugin_locale' );
define( 'PF_OAI_ADS_FILE', __FILE__ );
define( 'PF_OAI_ADS_DIR', plugin_dir_path( __FILE__ ) );
define( 'PF_OAI_ADS_URL', plugin_dir_url( __FILE__ ) );

require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-catalog.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-feed-file.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-customer.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-measurement.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-conversions.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-visit-source.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-notifications.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-plugin.php';
require_once PF_OAI_ADS_DIR . 'includes/class-pf-oai-ads-admin.php';

register_activation_hook( __FILE__, array( 'PF_OAI_Ads_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PF_OAI_Ads_Plugin', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				PF_OAI_ADS_FILE,
				true
			);
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		PF_OAI_Ads_Plugin::instance()->initialize();
	}
);

add_filter(
	'load_textdomain_mofile',
	static function ( $mofile, $domain ) {
		if ( 'hostedfeed-openai-ads-for-woocommerce' !== $domain || is_readable( $mofile ) ) {
			return $mofile;
		}

		$locale       = apply_filters( PF_OAI_ADS_PLUGIN_LOCALE_FILTER, determine_locale(), $domain );
		$bundled_file = PF_OAI_ADS_DIR . 'languages/' . $domain . '-' . $locale . '.mo';

		return is_readable( $bundled_file ) ? $bundled_file : $mofile;
	},
	10,
	2
);
