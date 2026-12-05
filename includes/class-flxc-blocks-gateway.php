<?php
/**
 * Block (Cart & Checkout blocks) integration for the credits payment method.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the payment method with the block checkout.
 */
final class FLXC_Blocks_Gateway extends AbstractPaymentMethodType {

	/**
	 * Payment method name, must match the gateway ID.
	 *
	 * @var string
	 */
	protected $name = 'tikreda';

	/**
	 * Loads settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_tikreda_settings', array() );
	}

	/**
	 * Whether the method is enabled. Cart-level availability is decided by the PHP gateway.
	 *
	 * @return bool
	 */
	public function is_active() {
		return ! isset( $this->settings['enabled'] ) || 'yes' === $this->settings['enabled'];
	}

	/**
	 * Script handles.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'flxc-checkout-blocks',
			FLXC_URL . 'assets/js/checkout-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			FLXC_VERSION,
			true
		);
		return array( 'flxc-checkout-blocks' );
	}

	/**
	 * Data passed to the script.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$summary = '';
		$needed  = is_user_logged_in() ? FLXC_Cart::cart_requirements() : null;
		if ( $needed ) {
			$summary = FLXC_Cart::describe( get_current_user_id(), $needed );
		}
		return array(
			'title'       => isset( $this->settings['title'] ) ? $this->settings['title'] : __( 'Pay with my credits', 'tikreda' ),
			'description' => isset( $this->settings['description'] ) ? $this->settings['description'] : __( 'Use credits from your account.', 'tikreda' ),
			'summary'     => $summary,
			'supports'    => array( 'products' ),
		);
	}
}
