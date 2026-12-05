<?php
/**
 * Works out how many credits a cart or order needs.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Credit requirement calculations.
 */
class FLXC_Cart {

	/**
	 * Credits needed per type for a list of [product, quantity] pairs.
	 * Returns null when any line cannot be paid with credits, because an order is
	 * paid either entirely with credits or entirely with money.
	 *
	 * @param array<int,array{0:WC_Product,1:int}> $lines Lines.
	 * @return array<string,int>|null
	 */
	public static function requirements( array $lines ) {
		if ( empty( $lines ) ) {
			return null;
		}
		$needed = array();
		foreach ( $lines as $line ) {
			list( $product, $qty ) = $line;
			$redeem                = $product ? FLXC_Product::get_redeem( $product ) : null;
			if ( ! $redeem || ! FLXC_Credit_Types::exists( $redeem['type'] ) ) {
				return null;
			}
			if ( ! isset( $needed[ $redeem['type'] ] ) ) {
				$needed[ $redeem['type'] ] = 0;
			}
			$needed[ $redeem['type'] ] += $redeem['cost'] * max( 1, (int) $qty );
		}
		return $needed;
	}

	/**
	 * Requirements for the current cart.
	 *
	 * @return array<string,int>|null
	 */
	public static function cart_requirements() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}
		// Credits cover the items only, so carts that need shipping must be paid with money.
		if ( WC()->cart->needs_shipping() ) {
			return null;
		}
		$lines = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$lines[] = array( $item['data'], (int) $item['quantity'] );
		}
		return self::requirements( $lines );
	}

	/**
	 * Requirements for an existing order.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,int>|null
	 */
	public static function order_requirements( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			/** @var WC_Order_Item_Product $item */
			// Refunded quantities are stored as negative numbers.
			$qty = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id );
			if ( $qty > 0 ) {
				$lines[] = array( $item->get_product(), $qty );
			}
		}
		return self::requirements( $lines );
	}

	/**
	 * Whether a user can cover the requirements.
	 *
	 * @param int                $user_id User ID.
	 * @param array<string,int> $needed  Requirements.
	 * @return bool
	 */
	public static function can_afford( $user_id, array $needed ) {
		foreach ( $needed as $type => $amount ) {
			if ( FLXC_Ledger::get_balance( $user_id, $type ) < $amount ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * "2 × Group class (balance 8)" style summary.
	 *
	 * @param int                $user_id User ID.
	 * @param array<string,int> $needed  Requirements.
	 * @return string
	 */
	public static function describe( $user_id, array $needed ) {
		$parts = array();
		foreach ( $needed as $type => $amount ) {
			$parts[] = sprintf(
				/* translators: 1: credits needed, 2: credit type, 3: current balance */
				__( '%1$d × %2$s (you have %3$d)', 'tikreda' ),
				$amount,
				FLXC_Credit_Types::label( $type ),
				FLXC_Ledger::get_balance( $user_id, $type )
			);
		}
		return implode( ', ', $parts );
	}
}
