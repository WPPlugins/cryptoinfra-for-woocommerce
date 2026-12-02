<?php
/**
 * The block checkout's side of the gateway: a label and a description. The
 * payment itself goes through Cryptoinfra_WC_Gateway::process_payment like the
 * classic checkout (the customer is redirected to the hosted page).
 *
 * @package Cryptoinfra\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Cryptoinfra_WC_Blocks extends AbstractPaymentMethodType {

	/** @var string */
	protected $name = 'cryptoinfra';

	public function initialize() {
		$settings       = get_option( 'woocommerce_cryptoinfra_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/** Same rule as the classic checkout (enabled, key set, store in USD). */
	public function is_active() {
		$gateway = $this->gateway();
		return $gateway ? (bool) $gateway->is_available() : false;
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'cryptoinfra-wc-blocks',
			plugins_url( 'assets/js/blocks.js', CRYPTOINFRA_WC_FILE ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element' ),
			CRYPTOINFRA_WC_VERSION,
			true
		);
		return array( 'cryptoinfra-wc-blocks' );
	}

	public function get_payment_method_data() {
		$gateway = $this->gateway();
		return array(
			'title'       => $gateway ? wp_strip_all_tags( $gateway->get_title() ) : wp_strip_all_tags( (string) $this->get_setting( 'title', __( 'Pay with crypto', 'cryptoinfra-for-woocommerce' ) ) ),
			'description' => $gateway ? wp_strip_all_tags( $gateway->get_description() ) : wp_strip_all_tags( (string) $this->get_setting( 'description', '' ) ),
			'supports'    => $gateway ? array_values( array_filter( $gateway->supports, array( $gateway, 'supports' ) ) ) : array( 'products' ),
		);
	}

	/** @return Cryptoinfra_WC_Gateway|null */
	private function gateway() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$all = WC()->payment_gateways()->payment_gateways();
		return isset( $all['cryptoinfra'] ) ? $all['cryptoinfra'] : null;
	}
}
