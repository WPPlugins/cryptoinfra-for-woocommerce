<?php
/**
 * Plugin Name:          Cryptoinfra Crypto Payments for WooCommerce
 * Plugin URI:           https://cryptoinfra.net/crypto-payment-gateway
 * Description:          Take crypto (USDT, USDC, BTC and more) for WooCommerce orders through the Cryptoinfra payment gateway — on its payment page, or embedded in your order page. The order is marked paid when the payment confirms.
 * Version:              1.1.2
 * Author:               SPDJ MEDIA LLC
 * Author URI:           https://spdjmedia.com
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          cryptoinfra-for-woocommerce
 * Requires at least:    5.8
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 6.0
 * WC tested up to:      11.3
 *
 * @package Cryptoinfra\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'CRYPTOINFRA_WC_VERSION', '1.1.2' );
define( 'CRYPTOINFRA_WC_FILE', __FILE__ );
define( 'CRYPTOINFRA_WC_DIR', plugin_dir_path( __FILE__ ) );

// The shared PHP core. Another Cryptoinfra plugin on the same site may already
// have loaded it; the file guards itself too, this only skips the disk read.
if ( ! class_exists( '\\Cryptoinfra\\Gateway\\Client', false ) ) {
	require_once CRYPTOINFRA_WC_DIR . 'lib/Client.php';
}

/**
 * HPOS (custom order tables) and the block checkout: this plugin only touches
 * orders through the WC_Order API, and ships a block payment method.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CRYPTOINFRA_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CRYPTOINFRA_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return; // WooCommerce is not active.
		}
		require_once CRYPTOINFRA_WC_DIR . 'includes/class-wc-gateway-cryptoinfra.php';
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'Cryptoinfra_WC_Gateway';
				return $gateways;
			}
		);
	},
	11
);

/** The block checkout's payment method. */
add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once CRYPTOINFRA_WC_DIR . 'includes/class-wc-cryptoinfra-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new Cryptoinfra_WC_Blocks() );
			}
		);
	}
);

/** A "Settings" link on the Plugins screen. */
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cryptoinfra' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'cryptoinfra-for-woocommerce' ) . '</a>' );
		return $links;
	}
);
