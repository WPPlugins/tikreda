<?php
/**
 * "Pay with credits" payment method.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Payment gateway that spends credits instead of money.
 */
class FLXC_Gateway extends WC_Payment_Gateway {

	const ID = 'tikreda';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Tikreda', 'tikreda' );
		$this->method_description = __( 'Customers pay with credits they bought earlier. Shown only when every item in the cart can be paid with credits and the customer has enough.', 'tikreda' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable', 'tikreda' ),
				'type'    => 'checkbox',
				'label'   => __( 'Let customers pay with credits', 'tikreda' ),
				'default' => 'yes',
			),
			'title'       => array(
				'title'   => __( 'Title', 'tikreda' ),
				'type'    => 'text',
				'default' => __( 'Pay with my credits', 'tikreda' ),
			),
			'description'  => array(
				'title'   => __( 'Description', 'tikreda' ),
				'type'    => 'textarea',
				'default' => __( 'Use credits from your account.', 'tikreda' ),
			),
			'skip_address' => array(
				'title'       => __( 'Address fields', 'tikreda' ),
				'type'        => 'checkbox',
				'label'       => __( 'Hide address fields when the whole cart can be paid with credits', 'tikreda' ),
				'description' => __( 'Classes and lessons do not need a postal address. Name and email are still asked.', 'tikreda' ),
				'default'     => 'yes',
			),
			'zero_total'   => array(
				'title'       => __( 'Order totals', 'tikreda' ),
				'type'        => 'checkbox',
				'label'       => __( 'Record orders paid with credits as 0', 'tikreda' ),
				'description' => __( 'The money was already counted when the credit pack was sold, so this keeps revenue reports from counting it twice. The list price is kept on the order for reference.', 'tikreda' ),
				'default'     => 'yes',
			),
		);
	}

	/**
	 * Only offered to logged-in customers whose whole cart is payable with credits they have.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || ! is_user_logged_in() ) {
			return false;
		}
		// On the order-pay page there is no cart; check the order instead.
		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( $order_id ) {
			$order  = wc_get_order( $order_id );
			$needed = $order ? FLXC_Cart::order_requirements( $order ) : null;
		} else {
			$needed = FLXC_Cart::cart_requirements();
		}
		return null !== $needed && FLXC_Cart::can_afford( get_current_user_id(), $needed );
	}

	/**
	 * Adds the live credit summary under the description at checkout.
	 *
	 * @return string
	 */
	public function get_description() {
		$description = parent::get_description();
		$needed      = FLXC_Cart::cart_requirements();
		if ( is_user_logged_in() && $needed ) {
			$description .= ' ' . FLXC_Cart::describe( get_current_user_id(), $needed );
		}
		return $description;
	}

	/**
	 * Spends the credits and marks the order paid.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order   = wc_get_order( $order_id );
		$user_id = get_current_user_id();

		if ( ! $order || ! $user_id || (int) $order->get_customer_id() !== $user_id ) {
			wc_add_notice( __( 'Please log in to pay with credits.', 'tikreda' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$needed = FLXC_Cart::order_requirements( $order );
		if ( null === $needed ) {
			wc_add_notice( __( 'Some items in this order cannot be paid with credits.', 'tikreda' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$entries = array();
		foreach ( $needed as $type => $amount ) {
			$entries[] = array(
				'user_id'     => $user_id,
				'credit_type' => $type,
				'amount'      => -1 * $amount,
				'reason'      => FLXC_Ledger::REASON_REDEEM,
				'order_id'    => $order->get_id(),
				'ref'         => 'redeem:' . $order->get_id() . ':' . $type,
				'note'        => sprintf( /* translators: %s: order number */ __( 'Order #%s', 'tikreda' ), $order->get_order_number() ),
			);
		}

		// The ledger checks the balance under a lock, so two tabs cannot spend the same credits.
		$result = FLXC_Ledger::add_entries( $entries );
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->add_order_note( sprintf( /* translators: %s: credits used */ __( 'Paid with Tikreda: %s.', 'tikreda' ), FLXC_Orders::summarise( FLXC_Ledger::get_order_entries( $order->get_id(), FLXC_Ledger::REASON_REDEEM ) ) ) );
		$order->update_meta_data( FLXC_Orders::META_PAID, 'yes' );
		if ( 'yes' === $this->get_option( 'zero_total', 'yes' ) ) {
			$this->zero_order_total( $order );
		}
		$order->save();
		$order->payment_complete();

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Sets line prices to 0 and keeps the original value as meta.
	 *
	 * @param WC_Order $order Order.
	 */
	private function zero_order_total( $order ) {
		if ( $order->get_meta( '_flxc_list_value' ) !== '' ) {
			return; // Already done (payment retried).
		}
		$order->update_meta_data( '_flxc_list_value', wc_format_decimal( $order->get_total() ) );
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$item->update_meta_data( '_flxc_list_price', wc_format_decimal( (float) $item->get_total() + (float) $item->get_total_tax() ) );
			$item->set_subtotal( 0 );
			$item->set_total( 0 );
			$item->set_taxes( false );
			$item->save();
		}
		$order->calculate_totals( false );
	}
}
