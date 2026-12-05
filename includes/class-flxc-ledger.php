<?php
/**
 * Credit ledger: the single source of truth for balances.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

// This class reads and writes the plugin's own ledger table. Direct queries are required
// (WordPress has no API for custom tables) and balances are deliberately not cached:
// a stale cached balance could let a customer spend the same credits twice.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Append-only ledger of credit movements.
 */
class FLXC_Ledger {

	const REASON_PURCHASE = 'purchase';
	const REASON_REDEEM   = 'redeem';
	const REASON_RESTORE  = 'restore';
	const REASON_REVOKE   = 'revoke';
	const REASON_MANUAL   = 'manual';

	/**
	 * Ledger table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'flxc_ledger';
	}

	/**
	 * Human readable label for a reason code.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason_label( $reason ) {
		$labels = array(
			self::REASON_PURCHASE => __( 'Purchase', 'tikreda' ),
			self::REASON_REDEEM   => __( 'Used', 'tikreda' ),
			self::REASON_RESTORE  => __( 'Returned (order cancelled/refunded)', 'tikreda' ),
			self::REASON_REVOKE   => __( 'Removed (pack refunded/cancelled)', 'tikreda' ),
			self::REASON_MANUAL   => __( 'Manual adjustment', 'tikreda' ),
		);
		$label = isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason;

		/**
		 * Filters the display label of a ledger reason code. Add-ons use this for their own reasons.
		 *
		 * @param string $label  Label.
		 * @param string $reason Reason code.
		 */
		return apply_filters( 'flxc_reason_label', $label, $reason );
	}

	/**
	 * Current balance for one user and credit type.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $credit_type Credit type slug.
	 * @return int
	 */
	public static function get_balance( $user_id, $credit_type ) {
		global $wpdb;
		$table = self::table();
		$sum = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM %i WHERE user_id = %d AND credit_type = %s', $table, $user_id, $credit_type ) );
		return (int) $sum;
	}

	/**
	 * All balances for a user, keyed by credit type. Includes configured types with zero balance.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,int>
	 */
	public static function get_balances( $user_id ) {
		global $wpdb;
		$table    = self::table();
		$balances = array();
		foreach ( FLXC_Credit_Types::all() as $type ) {
			$balances[ $type['slug'] ] = 0;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT credit_type, COALESCE(SUM(amount),0) AS balance FROM %i WHERE user_id = %d GROUP BY credit_type', $table, $user_id ) );
		foreach ( (array) $rows as $row ) {
			$balances[ $row->credit_type ] = (int) $row->balance;
		}
		return $balances;
	}

	/**
	 * Adds a single entry. See add_entries() for arguments.
	 *
	 * @param array $entry Entry.
	 * @return array|WP_Error Inserted (or already existing) entry IDs.
	 */
	public static function add_entry( array $entry ) {
		return self::add_entries( array( $entry ) );
	}

	/**
	 * Adds several entries for ONE user atomically: either all are written or none.
	 *
	 * Each entry: user_id (int), credit_type (string), amount (non-zero int), reason (string),
	 * optional order_id (int), ref (string idempotency key), note (string), created_by (int),
	 * allow_negative (bool, default false).
	 *
	 * Entries whose `ref` already exists are skipped, which makes retries safe.
	 *
	 * @param array $entries Entries.
	 * @return array|WP_Error Entry IDs on success.
	 */
	public static function add_entries( array $entries ) {
		global $wpdb;

		if ( empty( $entries ) ) {
			return array();
		}

		$user_id = (int) $entries[0]['user_id'];
		foreach ( $entries as $entry ) {
			if ( (int) $entry['user_id'] !== $user_id || $user_id <= 0 ) {
				return new WP_Error( 'flxc_invalid_user', __( 'Invalid customer for credit entry.', 'tikreda' ) );
			}
			if ( 0 === (int) $entry['amount'] ) {
				return new WP_Error( 'flxc_zero_amount', __( 'Credit amount cannot be zero.', 'tikreda' ) );
			}
			if ( ! FLXC_Credit_Types::exists( $entry['credit_type'] ) ) {
				return new WP_Error( 'flxc_unknown_type', __( 'Unknown credit type.', 'tikreda' ) );
			}
		}

		$table = self::table();
		$lock  = self::lock( $user_id );

		$wpdb->query( 'START TRANSACTION' );

		$ids      = array();
		$running  = array();
		$inserted = array();

		foreach ( $entries as $entry ) {
			$ref = isset( $entry['ref'] ) && '' !== $entry['ref'] ? substr( (string) $entry['ref'], 0, 191 ) : null;

			if ( null !== $ref ) {
				$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ref = %s', $table, $ref ) );
				if ( $existing ) {
					$ids[] = (int) $existing;
					continue;
				}
			}

			$type   = $entry['credit_type'];
			$amount = (int) $entry['amount'];

			if ( ! isset( $running[ $type ] ) ) {
				$running[ $type ] = self::get_balance( $user_id, $type );
			}
			$new_balance = $running[ $type ] + $amount;

			if ( $amount < 0 && $new_balance < 0 && empty( $entry['allow_negative'] ) ) {
				$wpdb->query( 'ROLLBACK' );
				self::unlock( $lock );
				return new WP_Error(
					'flxc_insufficient',
					sprintf(
						/* translators: 1: credit type label, 2: current balance */
						__( 'Not enough %1$s. Current balance: %2$d.', 'tikreda' ),
						FLXC_Credit_Types::label( $type ),
						$running[ $type ]
					)
				);
			}

			$row = array(
				'user_id'       => $user_id,
				'credit_type'   => $type,
				'amount'        => $amount,
				'balance_after' => $new_balance,
				'reason'        => sanitize_key( $entry['reason'] ),
				'order_id'      => isset( $entry['order_id'] ) ? (int) $entry['order_id'] : 0,
				'ref'           => $ref,
				'note'          => isset( $entry['note'] ) ? sanitize_text_field( $entry['note'] ) : '',
				'created_by'    => isset( $entry['created_by'] ) ? (int) $entry['created_by'] : get_current_user_id(),
				'created_at'    => current_time( 'mysql', true ),
			);

			$ok = $wpdb->insert( $table, $row, array( '%d', '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%d', '%s' ) );
			if ( false === $ok ) {
				$wpdb->query( 'ROLLBACK' );
				self::unlock( $lock );
				return new WP_Error( 'flxc_db_error', __( 'Could not save the credit entry.', 'tikreda' ) );
			}

			$running[ $type ] = $new_balance;
			$row['id']        = (int) $wpdb->insert_id;
			$ids[]            = $row['id'];
			$inserted[]       = $row;
		}

		$wpdb->query( 'COMMIT' );
		self::unlock( $lock );

		foreach ( $inserted as $row ) {
			/**
			 * Fires after a ledger entry is written.
			 *
			 * @param array $row The stored row.
			 */
			do_action( 'flxc_ledger_entry_added', $row );
		}

		return $ids;
	}

	/**
	 * Entries for an order, optionally filtered by reason.
	 *
	 * @param int         $order_id Order ID.
	 * @param string|null $reason   Reason filter.
	 * @return array
	 */
	public static function get_order_entries( $order_id, $reason = null ) {
		global $wpdb;
		$table = self::table();
		if ( $reason ) {
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d AND reason = %s ORDER BY id ASC', $table, $order_id, $reason ), ARRAY_A );
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id ASC', $table, $order_id ), ARRAY_A );
	}

	/**
	 * Paged entries for a user (newest first).
	 *
	 * @param int $user_id  User ID.
	 * @param int $per_page Rows per page.
	 * @param int $page     Page number, 1-based.
	 * @return array{items: array, total: int}
	 */
	public static function get_user_entries( $user_id, $per_page = 20, $page = 1 ) {
		global $wpdb;
		$table  = self::table();
		$offset = max( 0, ( (int) $page - 1 ) * (int) $per_page );
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d', $table, $user_id, $per_page, $offset ), ARRAY_A );
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $table, $user_id ) );
		return array(
			'items' => (array) $items,
			'total' => $total,
		);
	}

	/**
	 * Customers that have ledger activity, with their balances per type.
	 *
	 * @param int $per_page Rows per page.
	 * @param int $page     Page number.
	 * @return array{items: array, total: int}
	 */
	public static function get_customers_with_balances( $per_page = 20, $page = 1 ) {
		global $wpdb;
		$table  = self::table();
		$offset = max( 0, ( (int) $page - 1 ) * (int) $per_page );
		$user_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i GROUP BY user_id ORDER BY MAX(id) DESC LIMIT %d OFFSET %d', $table, $per_page, $offset ) );
		$total    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT user_id) FROM %i', $table ) );
		$items = array();
		foreach ( $user_ids as $user_id ) {
			$items[] = self::customer_summary( (int) $user_id );
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Summary of one customer for admin screens.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function customer_summary( $user_id ) {
		$user = get_userdata( $user_id );
		return array(
			'user_id'  => $user_id,
			'name'     => $user ? $user->display_name : sprintf( '#%d', $user_id ),
			'email'    => $user ? $user->user_email : '',
			'balances' => self::get_balances( $user_id ),
		);
	}

	/**
	 * Takes a per-user MySQL advisory lock so two requests cannot spend the same credits.
	 * Falls back gracefully on databases without GET_LOCK (the transaction still applies).
	 *
	 * @param int $user_id User ID.
	 * @return string|null Lock name when acquired.
	 */
	private static function lock( $user_id ) {
		global $wpdb;
		$name     = 'flxc_user_' . (int) $user_id;
		$suppress = $wpdb->suppress_errors( true );
		$got      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) );
		$wpdb->suppress_errors( $suppress );
		return '1' === (string) $got ? $name : null;
	}

	/**
	 * Releases the advisory lock.
	 *
	 * @param string|null $name Lock name.
	 */
	private static function unlock( $name ) {
		global $wpdb;
		if ( $name ) {
			$suppress = $wpdb->suppress_errors( true );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$wpdb->suppress_errors( $suppress );
		}
	}
}
