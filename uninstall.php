<?php
/**
 * Removes the gateway's settings when the plugin is deleted. Order notes and
 * order meta stay: they are the store's payment history.
 *
 * `cryptoinfra_wc_install_id` is deliberately KEPT: every payment this site made
 * carries it (metadata.install, and the default order_id prefix), and a new id
 * after a reinstall would put each older order's payment on hold as "another
 * store's" instead of completing it.
 *
 * @package Cryptoinfra\WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_cryptoinfra_settings' );
