<?php
/**
 * Plugin Name:       Tikreda – Class Credits for WooCommerce
 * Description:       Sell credit packs (classes, lessons, sessions) with WooCommerce and let customers spend them on any service you choose. Reliable ledger, manual adjustments, refund reversal.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            goktugzafer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tikreda
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

define( 'FLXC_VERSION', '0.1.0' );
define( 'FLXC_FILE', __FILE__ );
define( 'FLXC_DIR', plugin_dir_path( __FILE__ ) );
define( 'FLXC_URL', plugin_dir_url( __FILE__ ) );

require_once FLXC_DIR . 'includes/class-flxc-install.php';
require_once FLXC_DIR . 'includes/class-flxc-ledger.php';
require_once FLXC_DIR . 'includes/class-flxc-credit-types.php';
require_once FLXC_DIR . 'includes/class-flxc-product.php';
require_once FLXC_DIR . 'includes/class-flxc-cart.php';
require_once FLXC_DIR . 'includes/class-flxc-orders.php';
require_once FLXC_DIR . 'includes/class-flxc-checkout.php';
require_once FLXC_DIR . 'includes/class-flxc-account.php';
require_once FLXC_DIR . 'includes/class-flxc-rest.php';
require_once FLXC_DIR . 'includes/class-flxc-admin.php';

register_activation_hook( __FILE__, array( 'FLXC_Install', 'activate' ) );

// Declare compatibility with WooCommerce HPOS and block checkout.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		FLXC_Install::maybe_upgrade();

		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		FLXC_Product::init();
		FLXC_Orders::init();
		FLXC_Checkout::init();
		FLXC_Account::init();
		FLXC_Rest::init();
		FLXC_Admin::init();

		require_once FLXC_DIR . 'includes/class-flxc-gateway.php';
		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'FLXC_Gateway';
				return $gateways;
			}
		);
	}
);

add_action(
	'woocommerce_blocks_loaded',
	function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}
		require_once FLXC_DIR . 'includes/class-flxc-blocks-gateway.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				$registry->register( new FLXC_Blocks_Gateway() );
			}
		);
	}
);
