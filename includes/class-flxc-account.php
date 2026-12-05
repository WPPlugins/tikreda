<?php
/**
 * Customer-facing pieces: My Account tab and balance shortcode.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * My Account > Credits.
 */
class FLXC_Account {

	const ENDPOINT = 'credits';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( __CLASS__, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render' ) );
		add_shortcode( 'tikreda_balance', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Rewrite endpoint.
	 */
	public static function add_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	/**
	 * Registers the query var with WooCommerce.
	 *
	 * @param array $vars Vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * Adds "Credits" after "Orders".
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function menu_item( $items ) {
		$new = array();
		foreach ( $items as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'orders' === $key ) {
				$new[ self::ENDPOINT ] = __( 'Credits', 'tikreda' );
			}
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = __( 'Credits', 'tikreda' );
		}
		return $new;
	}

	/**
	 * Page title.
	 *
	 * @return string
	 */
	public static function title() {
		return __( 'My credits', 'tikreda' );
	}

	/**
	 * Balance cards and history.
	 */
	public static function render() {
		$user_id  = get_current_user_id();
		$balances = FLXC_Ledger::get_balances( $user_id );
		$page     = isset( $_GET['flxc_page'] ) ? max( 1, absint( $_GET['flxc_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$history  = FLXC_Ledger::get_user_entries( $user_id, 20, $page );

		echo '<div class="flxc-balances" style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:24px">';
		foreach ( $balances as $type => $balance ) {
			printf(
				'<div class="flxc-balance" style="border:1px solid #ddd;border-radius:8px;padding:12px 16px;min-width:140px"><div style="font-size:0.9em;opacity:.8">%s</div><div style="font-size:1.8em;font-weight:600">%d</div></div>',
				esc_html( FLXC_Credit_Types::label( $type ) ),
				(int) $balance
			);
		}
		echo '</div>';

		/**
		 * Fires on My Account > Credits after the balance cards.
		 *
		 * @param int $user_id Customer ID.
		 */
		do_action( 'flxc_account_after_balances', $user_id );

		echo '<h3>' . esc_html__( 'History', 'tikreda' ) . '</h3>';

		if ( empty( $history['items'] ) ) {
			echo '<p>' . esc_html__( 'No credit activity yet.', 'tikreda' ) . '</p>';
			return;
		}

		echo '<table class="woocommerce-table shop_table flxc-history"><thead><tr>';
		echo '<th>' . esc_html__( 'Date', 'tikreda' ) . '</th>';
		echo '<th>' . esc_html__( 'Type', 'tikreda' ) . '</th>';
		echo '<th>' . esc_html__( 'What', 'tikreda' ) . '</th>';
		echo '<th>' . esc_html__( 'Change', 'tikreda' ) . '</th>';
		echo '<th>' . esc_html__( 'Balance', 'tikreda' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $history['items'] as $row ) {
			$what = FLXC_Ledger::reason_label( $row['reason'] );
			if ( $row['note'] ) {
				$what .= ' — ' . $row['note'];
			}
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d</td></tr>',
				esc_html( wp_date( get_option( 'date_format' ), strtotime( $row['created_at'] . ' UTC' ) ) ),
				esc_html( FLXC_Credit_Types::label( $row['credit_type'] ) ),
				esc_html( $what ),
				esc_html( sprintf( '%+d', (int) $row['amount'] ) ),
				(int) $row['balance_after']
			);
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $history['total'] / 20 );
		if ( $pages > 1 ) {
			echo '<p class="flxc-pagination">';
			if ( $page > 1 ) {
				printf( '<a class="button" href="%s">%s</a> ', esc_url( add_query_arg( 'flxc_page', $page - 1 ) ), esc_html__( 'Newer', 'tikreda' ) );
			}
			if ( $page < $pages ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( add_query_arg( 'flxc_page', $page + 1 ) ), esc_html__( 'Older', 'tikreda' ) );
			}
			echo '</p>';
		}
	}

	/**
	 * [tikreda_balance type="group-class"] — shows the logged-in customer's balance.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'type' => '' ), $atts, 'tikreda_balance' );
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$user_id = get_current_user_id();
		if ( $atts['type'] ) {
			$type = sanitize_key( $atts['type'] );
			return '<span class="flxc-balance-inline">' . (int) FLXC_Ledger::get_balance( $user_id, $type ) . '</span>';
		}
		$parts = array();
		foreach ( FLXC_Ledger::get_balances( $user_id ) as $type => $balance ) {
			$parts[] = esc_html( FLXC_Credit_Types::label( $type ) ) . ': <strong>' . (int) $balance . '</strong>';
		}
		return '<span class="flxc-balance-inline">' . implode( ' · ', $parts ) . '</span>';
	}
}
