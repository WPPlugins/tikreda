<?php
/**
 * Order lifecycle: grant credits for paid packs, reverse on cancel/refund (full or partial),
 * and re-apply if a reversed order is made active again.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order hooks.
 *
 * Every order has a "cycle" counter. A full reversal bumps it, so if the shop owner later
 * moves the order back to processing/completed, credits are granted (or spent) again under
 * fresh idempotency keys instead of being silently skipped.
 */
class FLXC_Orders {

	const META_CYCLE = '_flxc_cycle';
	const META_PAID  = '_flxc_paid_with_credits';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid_status' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_paid_status' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'reverse_order' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'reverse_order' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_partial_refund' ), 10, 2 );
	}

	/**
	 * Current cycle of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private static function cycle( $order ) {
		return (int) $order->get_meta( self::META_CYCLE );
	}

	/**
	 * Suffix for idempotency keys in later cycles (empty in the first, so keys stay stable).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function suffix( $order ) {
		$cycle = self::cycle( $order );
		return $cycle ? ':r' . $cycle : '';
	}

	/**
	 * Backwards-compatible entry point.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function grant_for_order( $order_id ) {
		self::on_paid_status( $order_id );
	}

	/**
	 * Order became processing/completed.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_paid_status( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		self::grant( $order );
		if ( 'yes' === $order->get_meta( self::META_PAID ) && self::cycle( $order ) > 0 ) {
			self::respend( $order );
		}
	}

	/**
	 * Adds credits for every credit-pack line. Safe to call repeatedly.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function grant( $order ) {
		$entries = array();
		$suffix  = self::suffix( $order );
		foreach ( $order->get_items() as $item_id => $item ) {
			/** @var WC_Order_Item_Product $item */
			$grant = FLXC_Product::get_grant( $item->get_product() );
			if ( ! $grant ) {
				continue;
			}
			$qty = max( 0, (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id ) );
			if ( 0 === $qty ) {
				continue;
			}
			$entries[] = array(
				'user_id'     => $order->get_customer_id(),
				'credit_type' => $grant['type'],
				'amount'      => $grant['amount'] * $qty,
				'reason'      => FLXC_Ledger::REASON_PURCHASE,
				'order_id'    => $order->get_id(),
				'ref'         => 'grant:' . $order->get_id() . ':' . $item_id . $suffix,
				'note'        => $item->get_name(),
				'created_by'  => 0,
			);
		}

		if ( empty( $entries ) ) {
			return;
		}

		if ( ! $order->get_customer_id() ) {
			if ( ! $order->get_meta( '_flxc_guest_warned' ) ) {
				$order->add_order_note( __( 'Tikreda: this order contains a credit pack but was placed as a guest, so no credits were added. Assign the order to a customer account and add the credits manually.', 'tikreda' ) );
				$order->update_meta_data( '_flxc_guest_warned', 'yes' );
				$order->save();
			}
			return;
		}

		/* translators: %s: list of credit changes, e.g. "+10 Group class" */
		self::write( $order, self::only_new( $entries ), __( 'Tikreda added: %s.', 'tikreda' ) );
	}

	/**
	 * A credit-paid order that was reversed and then reactivated spends its credits again.
	 * The balance may go negative; the shop owner made this change deliberately and the note explains it.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function respend( $order ) {
		$needed = FLXC_Cart::order_requirements( $order );
		if ( ! $needed || ! $order->get_customer_id() ) {
			return;
		}
		$spent   = self::net( $order->get_id(), array( FLXC_Ledger::REASON_REDEEM, FLXC_Ledger::REASON_RESTORE ) );
		$entries = array();
		foreach ( $needed as $type => $amount ) {
			if ( ! empty( $spent[ $type ] ) ) {
				continue; // Still spent in this cycle.
			}
			$entries[] = array(
				'user_id'        => $order->get_customer_id(),
				'credit_type'    => $type,
				'amount'         => -1 * $amount,
				'reason'         => FLXC_Ledger::REASON_REDEEM,
				'order_id'       => $order->get_id(),
				'ref'            => 'redeem:' . $order->get_id() . ':' . $type . self::suffix( $order ),
				'note'           => sprintf( /* translators: %s: order number */ __( 'Order #%s (reactivated)', 'tikreda' ), $order->get_order_number() ),
				'allow_negative' => true,
			);
		}
		/* translators: %s: list of credit changes, e.g. "+10 Group class" */
		self::write( $order, self::only_new( $entries ), __( 'Tikreda used again because the order was reactivated: %s.', 'tikreda' ) );
	}

	/**
	 * Full cancel/refund: removes whatever is left of the credits bought in this order and
	 * returns whatever is still spent on it. Partial refunds already handled are netted out.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function reverse_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$user_id = self::order_user( $order );
		if ( ! $user_id ) {
			return;
		}

		$suffix  = self::suffix( $order );
		$entries = array();

		foreach ( self::net( $order_id, array( FLXC_Ledger::REASON_PURCHASE, FLXC_Ledger::REASON_REVOKE ) ) as $type => $left ) {
			if ( $left > 0 ) {
				$entries[] = array(
					'user_id'        => $user_id,
					'credit_type'    => $type,
					'amount'         => -1 * $left,
					'reason'         => FLXC_Ledger::REASON_REVOKE,
					'order_id'       => $order_id,
					'ref'            => 'revoke:' . $order_id . ':' . $type . $suffix,
					'note'           => sprintf( /* translators: %s: order number */ __( 'Order #%s', 'tikreda' ), $order->get_order_number() ),
					// The customer may already have used these credits; the balance then goes negative
					// so the books stay correct and the shop owner can see it.
					'allow_negative' => true,
				);
			}
		}

		foreach ( self::net( $order_id, array( FLXC_Ledger::REASON_REDEEM, FLXC_Ledger::REASON_RESTORE ) ) as $type => $spent ) {
			if ( $spent < 0 ) {
				$entries[] = array(
					'user_id'     => $user_id,
					'credit_type' => $type,
					'amount'      => -1 * $spent,
					'reason'      => FLXC_Ledger::REASON_RESTORE,
					'order_id'    => $order_id,
					'ref'         => 'restore:' . $order_id . ':' . $type . $suffix,
					'note'        => sprintf( /* translators: %s: order number */ __( 'Order #%s', 'tikreda' ), $order->get_order_number() ),
				);
			}
		}

		$entries = self::only_new( $entries );
		if ( empty( $entries ) ) {
			return;
		}
		/* translators: %s: list of credit changes, e.g. "+10 Group class" */
		if ( self::write( $order, $entries, __( 'Tikreda reversed: %s.', 'tikreda' ) ) ) {
			$order->update_meta_data( self::META_CYCLE, self::cycle( $order ) + 1 );
			$order->save();
		}
	}

	/**
	 * Partial refund of individual lines: removes credits for refunded pack quantities and
	 * returns credits for refunded classes on credit-paid orders.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function on_partial_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund ) {
			return;
		}
		$user_id = self::order_user( $order );
		if ( ! $user_id ) {
			return;
		}

		$granted = self::net( $order_id, array( FLXC_Ledger::REASON_PURCHASE, FLXC_Ledger::REASON_REVOKE ) );
		$spent   = self::net( $order_id, array( FLXC_Ledger::REASON_REDEEM, FLXC_Ledger::REASON_RESTORE ) );
		$entries = array();

		foreach ( $refund->get_items() as $refund_item ) {
			/** @var WC_Order_Item_Product $refund_item */
			$original_id = (int) $refund_item->get_meta( '_refunded_item_id' );
			$qty         = abs( (int) $refund_item->get_quantity() );
			$original    = $original_id ? $order->get_item( $original_id ) : null;
			if ( ! $qty || ! $original ) {
				continue;
			}
			$product = $original->get_product();

			$grant = FLXC_Product::get_grant( $product );
			if ( $grant && ! empty( $granted[ $grant['type'] ] ) && $granted[ $grant['type'] ] > 0 ) {
				$amount                     = min( $grant['amount'] * $qty, $granted[ $grant['type'] ] );
				$granted[ $grant['type'] ] -= $amount;
				$entries[]                  = array(
					'user_id'        => $user_id,
					'credit_type'    => $grant['type'],
					'amount'         => -1 * $amount,
					'reason'         => FLXC_Ledger::REASON_REVOKE,
					'order_id'       => $order_id,
					'ref'            => 'prevoke:' . $refund_id . ':' . $original_id,
					'note'           => sprintf( /* translators: 1: quantity, 2: item name */ __( 'Partial refund: %1$d × %2$s', 'tikreda' ), $qty, $original->get_name() ),
					'allow_negative' => true,
				);
			}

			$redeem = FLXC_Product::get_redeem( $product );
			if ( $redeem && ! empty( $spent[ $redeem['type'] ] ) && $spent[ $redeem['type'] ] < 0 ) {
				$amount                    = min( $redeem['cost'] * $qty, -1 * $spent[ $redeem['type'] ] );
				$spent[ $redeem['type'] ] += $amount;
				$entries[]                 = array(
					'user_id'     => $user_id,
					'credit_type' => $redeem['type'],
					'amount'      => $amount,
					'reason'      => FLXC_Ledger::REASON_RESTORE,
					'order_id'    => $order_id,
					'ref'         => 'prestore:' . $refund_id . ':' . $original_id,
					'note'        => sprintf( /* translators: 1: quantity, 2: item name */ __( 'Partial refund: %1$d × %2$s', 'tikreda' ), $qty, $original->get_name() ),
				);
			}
		}

		/* translators: %s: list of credit changes, e.g. "+10 Group class" */
		self::write( $order, self::only_new( $entries ), __( 'Tikreda adjusted for refund: %s.', 'tikreda' ) );
	}

	/**
	 * Net ledger amount per credit type for an order, over the given reasons.
	 *
	 * @param int      $order_id Order ID.
	 * @param string[] $reasons  Reasons.
	 * @return array<string,int>
	 */
	private static function net( $order_id, array $reasons ) {
		$net = array();
		foreach ( FLXC_Ledger::get_order_entries( $order_id ) as $row ) {
			if ( ! in_array( $row['reason'], $reasons, true ) ) {
				continue;
			}
			if ( ! isset( $net[ $row['credit_type'] ] ) ) {
				$net[ $row['credit_type'] ] = 0;
			}
			$net[ $row['credit_type'] ] += (int) $row['amount'];
		}
		return $net;
	}

	/**
	 * The customer whose ledger an order touched.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private static function order_user( $order ) {
		$rows = FLXC_Ledger::get_order_entries( $order->get_id() );
		return $rows ? (int) $rows[0]['user_id'] : (int) $order->get_customer_id();
	}

	/**
	 * Drops entries whose idempotency key was already written.
	 *
	 * @param array $entries Entries.
	 * @return array
	 */
	private static function only_new( array $entries ) {
		if ( empty( $entries ) ) {
			return array();
		}
		$existing = array();
		foreach ( FLXC_Ledger::get_order_entries( (int) $entries[0]['order_id'] ) as $row ) {
			if ( $row['ref'] ) {
				$existing[ $row['ref'] ] = true;
			}
		}
		return array_values(
			array_filter(
				$entries,
				function ( $entry ) use ( $existing ) {
					return ! isset( $existing[ $entry['ref'] ] );
				}
			)
		);
	}

	/**
	 * Writes entries and leaves an order note.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $entries Entries.
	 * @param string   $message Note format with one %s for the summary.
	 * @return bool Whether anything was written.
	 */
	private static function write( $order, array $entries, $message ) {
		if ( empty( $entries ) ) {
			return false;
		}
		$result = FLXC_Ledger::add_entries( $entries );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note( sprintf( /* translators: %s: error */ __( 'Tikreda error: %s', 'tikreda' ), $result->get_error_message() ) );
			return false;
		}
		$order->add_order_note( sprintf( $message, self::summarise( $entries ) ) );
		return true;
	}

	/**
	 * "+10 Group class, -2 Private lesson".
	 *
	 * @param array $rows Ledger rows or entries.
	 * @return string
	 */
	public static function summarise( array $rows ) {
		$totals = array();
		foreach ( $rows as $row ) {
			$type = $row['credit_type'];
			if ( ! isset( $totals[ $type ] ) ) {
				$totals[ $type ] = 0;
			}
			$totals[ $type ] += (int) $row['amount'];
		}
		$parts = array();
		foreach ( $totals as $type => $amount ) {
			$parts[] = sprintf( '%+d %s', $amount, FLXC_Credit_Types::label( $type ) );
		}
		return implode( ', ', $parts );
	}
}
