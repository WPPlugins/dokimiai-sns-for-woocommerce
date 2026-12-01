<?php
/**
 * Plugin Name:          DokimiAI SNS for WooCommerce
 * Plugin URI:           https://sns.dokimiai.io/
 * Description:          Connects your WooCommerce store to DokimiAI SNS (https://sns.dokimiai.io/), a service that prepares social media posts for your products, which you review and schedule before they are published. Requires a DokimiAI SNS account.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               WPKNET Inc.
 * Author URI:           https://dokimiai.io/en/company/
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          dokimiai-sns-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package DokimiAI_SNS
 */

defined( 'ABSPATH' ) || exit;

define( 'DOKIMIAI_SNS_VERSION', '1.0.0' );
define( 'DOKIMIAI_SNS_FILE', __FILE__ );
define( 'DOKIMIAI_SNS_DIR', plugin_dir_path( __FILE__ ) );
define( 'DOKIMIAI_SNS_URL', plugin_dir_url( __FILE__ ) );

/** The DokimiAI SNS production service. The plugin connects to nothing else. */
define( 'DOKIMIAI_SNS_SERVICE_URL', 'https://sns.dokimiai.io' );

require_once DOKIMIAI_SNS_DIR . 'includes/class-dokimiai-sns-connection.php';
require_once DOKIMIAI_SNS_DIR . 'includes/class-dokimiai-sns-feed-client.php';
require_once DOKIMIAI_SNS_DIR . 'includes/class-dokimiai-sns-product-mapper.php';
require_once DOKIMIAI_SNS_DIR . 'includes/class-dokimiai-sns-sync.php';
require_once DOKIMIAI_SNS_DIR . 'includes/class-dokimiai-sns-admin.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			// The plugin reads products only; it never touches orders or the checkout.
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DOKIMIAI_SNS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DOKIMIAI_SNS_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			// No error: the Plugins screen shows how to fix it, on this plugin's row only.
			if ( is_admin() ) {
				add_action( 'after_plugin_row_' . plugin_basename( DOKIMIAI_SNS_FILE ), array( 'DokimiAI_SNS_Admin', 'woocommerce_missing_row' ), 10, 0 );
			}
			return;
		}
		DokimiAI_SNS_Sync::init();
		if ( is_admin() ) {
			DokimiAI_SNS_Admin::init();
		}
	}
);

register_deactivation_hook( __FILE__, array( 'DokimiAI_SNS_Sync', 'unschedule_all' ) );
