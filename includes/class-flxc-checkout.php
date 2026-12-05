<?php
/**
 * Checkout tweaks for carts that are paid with credits.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hides address fields when the whole cart can be paid with the customer's credits,
 * and shows the credits used on order screens and emails.
 */
class FLXC_Checkout {

	/**
	 * Address parts that a class booking does not need.
	 *
	 * @var string[]
	 */
	const ADDRESS_KEYS = array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode' );

	/**
	 * Hooks.
	 */
	public static function init() {
		// Classic (shortcode) checkout.
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'classic_billing_fields' ), 20 );
		// Block checkout and the Store API read required/hidden flags from the country locale.
		add_filter( 'woocommerce_get_country_locale_default', array( __CLASS__, 'locale_default' ), 20 );
		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'locale_all' ), 20 );

		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'order_totals_row' ), 10, 2 );
	}

	/**
	 * Gateway setting, on by default.
	 *
	 * @return bool
	 */
	private static function enabled() {
		$settings = get_option( 'woocommerce_tikreda_settings', array() );
		if ( isset( $settings['enabled'] ) && 'yes' !== $settings['enabled'] ) {
			return false;
		}
		return ! isset( $settings['skip_address'] ) || 'yes' === $settings['skip_address'];
	}

	/**
	 * True when the current cart is fully payable with credits the customer has.
	 *
	 * @return bool
	 */
	public static function cart_is_credit_only() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->cart || ! did_action( 'woocommerce_cart_loaded_from_session' ) ) {
			return false;
		}
		$needed = FLXC_Cart::cart_requirements();
		$cache  = null !== $needed && FLXC_Cart::can_afford( get_current_user_id(), $needed );
		return $cache;
	}

	/**
	 * Removes address fields from the classic checkout.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public static function classic_billing_fields( $fields ) {
		if ( ! self::cart_is_credit_only() ) {
			return $fields;
		}
		foreach ( self::ADDRESS_KEYS as $key ) {
			unset( $fields[ 'billing_' . $key ] );
		}
		return $fields;
	}

	/**
	 * Hides address parts in the default locale.
	 *
	 * @param array $locale Default locale.
	 * @return array
	 */
	public static function locale_default( $locale ) {
		if ( ! self::cart_is_credit_only() ) {
			return $locale;
		}
		return self::hide( $locale );
	}

	/**
	 * Hides address parts in every country's locale (they override the default).
	 *
	 * @param array $locales Locales keyed by country.
	 * @return array
	 */
	public static function locale_all( $locales ) {
		if ( ! self::cart_is_credit_only() ) {
			return $locales;
		}
		foreach ( $locales as $country => $locale ) {
			$locales[ $country ] = self::hide( (array) $locale );
		}
		return $locales;
	}

	/**
	 * Marks address parts as optional and hidden.
	 *
	 * @param array $locale Locale fields.
	 * @return array
	 */
	private static function hide( array $locale ) {
		foreach ( self::ADDRESS_KEYS as $key ) {
			$locale[ $key ] = array_merge(
				isset( $locale[ $key ] ) ? (array) $locale[ $key ] : array(),
				array(
					'required' => false,
					'hidden'   => true,
				)
			);
		}
		return $locale;
	}

	/**
	 * Adds "Credits used: 2 × Group class" to thank-you page, My Account and emails.
	 *
	 * @param array    $rows  Total rows.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function order_totals_row( $rows, $order ) {
		$entries = FLXC_Ledger::get_order_entries( $order->get_id(), FLXC_Ledger::REASON_REDEEM );
		if ( empty( $entries ) ) {
			return $rows;
		}
		$parts = array();
		foreach ( $entries as $row ) {
			$parts[] = sprintf( '%d × %s', abs( (int) $row['amount'] ), FLXC_Credit_Types::label( $row['credit_type'] ) );
		}
		$rows['flxc_credits'] = array(
			'label' => __( 'Credits used:', 'tikreda' ),
			'value' => esc_html( implode( ', ', $parts ) ),
		);
		return $rows;
	}
}
