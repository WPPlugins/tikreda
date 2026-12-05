<?php
/**
 * REST API used by the React admin screen.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes under /wp-json/tikreda/v1.
 */
class FLXC_Rest {

	const NS = 'tikreda/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Only shop managers and admins.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Registers routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/types',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						return FLXC_Credit_Types::all();
					},
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_types' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/customers',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'customers' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'search' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'   => array(
						'type'    => 'integer',
						'default' => 1,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/customers/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'customer' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/customers/(?P<id>\d+)/adjust',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'adjust' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'credit_type' => array(
						'type'     => 'string',
						'required' => true,
					),
					'amount'      => array(
						'type'     => 'integer',
						'required' => true,
					),
					'note'        => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * POST /types.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function save_types( WP_REST_Request $request ) {
		$types = $request->get_json_params();
		if ( ! is_array( $types ) ) {
			return new WP_Error( 'flxc_bad_request', __( 'Expected a list of credit types.', 'tikreda' ), array( 'status' => 400 ) );
		}
		$saved = FLXC_Credit_Types::save( $types );
		if ( is_wp_error( $saved ) ) {
			$saved->add_data( array( 'status' => 400 ) );
		}
		return $saved;
	}

	/**
	 * GET /customers — with a search term, searches all users; otherwise lists users with credit activity.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function customers( WP_REST_Request $request ) {
		$search = (string) $request['search'];
		$page   = max( 1, (int) $request['page'] );

		if ( '' !== $search ) {
			$users = get_users(
				array(
					'search'         => '*' . $search . '*',
					'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
					'number'         => 20,
					'fields'         => 'ID',
				)
			);
			return array(
				'items' => array_map(
					function ( $id ) {
						return FLXC_Ledger::customer_summary( (int) $id );
					},
					$users
				),
				'total' => count( $users ),
			);
		}

		return FLXC_Ledger::get_customers_with_balances( 20, $page );
	}

	/**
	 * GET /customers/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function customer( WP_REST_Request $request ) {
		$user_id = (int) $request['id'];
		if ( ! get_userdata( $user_id ) ) {
			return new WP_Error( 'flxc_not_found', __( 'Customer not found.', 'tikreda' ), array( 'status' => 404 ) );
		}
		$page    = max( 1, (int) $request->get_param( 'page' ) );
		$summary = FLXC_Ledger::customer_summary( $user_id );
		$history = FLXC_Ledger::get_user_entries( $user_id, 50, $page );

		$summary['history'] = array_map(
			function ( $row ) {
				$row['reason_label'] = FLXC_Ledger::reason_label( $row['reason'] );
				$row['type_label']   = FLXC_Credit_Types::label( $row['credit_type'] );
				$row['order_url']    = $row['order_id'] ? self::order_edit_url( (int) $row['order_id'] ) : '';
				return $row;
			},
			$history['items']
		);
		$summary['history_total'] = $history['total'];
		return $summary;
	}

	/**
	 * POST /customers/{id}/adjust.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function adjust( WP_REST_Request $request ) {
		$user_id = (int) $request['id'];
		if ( ! get_userdata( $user_id ) ) {
			return new WP_Error( 'flxc_not_found', __( 'Customer not found.', 'tikreda' ), array( 'status' => 404 ) );
		}
		$result = FLXC_Ledger::add_entry(
			array(
				'user_id'     => $user_id,
				'credit_type' => sanitize_key( $request['credit_type'] ),
				'amount'      => (int) $request['amount'],
				'reason'      => FLXC_Ledger::REASON_MANUAL,
				'note'        => sanitize_text_field( $request['note'] ),
				'created_by'  => get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return self::customer( $request );
	}

	/**
	 * Admin edit link that works with and without HPOS.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private static function order_edit_url( $order_id ) {
		$order = wc_get_order( $order_id );
		return $order ? $order->get_edit_order_url() : '';
	}
}
