<?php
/**
 * Product settings: "this product grants credits" and "this product can be paid with credits".
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product meta fields.
 */
class FLXC_Product {

	const META_GRANT_TYPE   = '_flxc_grant_type';
	const META_GRANT_AMOUNT = '_flxc_grant_amount';
	const META_REDEEM_TYPE  = '_flxc_redeem_type';
	const META_REDEEM_COST  = '_flxc_redeem_cost';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'render_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_fields' ) );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_badge' ), 11 );
	}

	/**
	 * Fields in the product "General" tab.
	 */
	public static function render_fields() {
		echo '<div class="options_group flxc-product-fields">';
		echo '<p class="form-field"><strong>' . esc_html__( 'Tikreda', 'tikreda' ) . '</strong></p>';

		woocommerce_wp_select(
			array(
				'id'          => self::META_GRANT_TYPE,
				'label'       => __( 'Buying this gives', 'tikreda' ),
				'options'     => FLXC_Credit_Types::options(),
				'desc_tip'    => true,
				'description' => __( 'Turn this product into a credit pack. Credits are added when the order is paid.', 'tikreda' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => self::META_GRANT_AMOUNT,
				'label'             => __( 'Credits per pack', 'tikreda' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
			)
		);
		woocommerce_wp_select(
			array(
				'id'          => self::META_REDEEM_TYPE,
				'label'       => __( 'Can be paid with', 'tikreda' ),
				'options'     => FLXC_Credit_Types::options(),
				'desc_tip'    => true,
				'description' => __( 'Let customers pay for this product with credits instead of money. Use the same credit type on many products so one pack covers all of them.', 'tikreda' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => self::META_REDEEM_COST,
				'label'             => __( 'Credits needed', 'tikreda' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
			)
		);
		echo '</div>';
	}

	/**
	 * Saves the fields. WooCommerce has already verified the nonce and capability.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function save_fields( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$grant_type  = isset( $_POST[ self::META_GRANT_TYPE ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_GRANT_TYPE ] ) ) : '';
		$grant_amt   = isset( $_POST[ self::META_GRANT_AMOUNT ] ) ? absint( $_POST[ self::META_GRANT_AMOUNT ] ) : 0;
		$redeem_type = isset( $_POST[ self::META_REDEEM_TYPE ] ) ? sanitize_key( wp_unslash( $_POST[ self::META_REDEEM_TYPE ] ) ) : '';
		$redeem_cost = isset( $_POST[ self::META_REDEEM_COST ] ) ? absint( $_POST[ self::META_REDEEM_COST ] ) : 0;
		// phpcs:enable

		if ( $grant_type && FLXC_Credit_Types::exists( $grant_type ) && $grant_amt > 0 ) {
			$product->update_meta_data( self::META_GRANT_TYPE, $grant_type );
			$product->update_meta_data( self::META_GRANT_AMOUNT, $grant_amt );
		} else {
			$product->delete_meta_data( self::META_GRANT_TYPE );
			$product->delete_meta_data( self::META_GRANT_AMOUNT );
		}

		if ( $redeem_type && FLXC_Credit_Types::exists( $redeem_type ) && $redeem_cost > 0 ) {
			$product->update_meta_data( self::META_REDEEM_TYPE, $redeem_type );
			$product->update_meta_data( self::META_REDEEM_COST, $redeem_cost );
		} else {
			$product->delete_meta_data( self::META_REDEEM_TYPE );
			$product->delete_meta_data( self::META_REDEEM_COST );
		}
	}

	/**
	 * Settings are stored on the parent product; variations inherit them.
	 *
	 * @param WC_Product|int $product Product or ID.
	 * @return WC_Product|null
	 */
	private static function settings_product( $product ) {
		$product = $product instanceof WC_Product ? $product : wc_get_product( $product );
		if ( ! $product ) {
			return null;
		}
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent ? $parent : null;
		}
		return $product;
	}

	/**
	 * Credits one unit of this product grants.
	 *
	 * @param WC_Product|int $product Product.
	 * @return array{type:string,amount:int}|null
	 */
	public static function get_grant( $product ) {
		$product = self::settings_product( $product );
		if ( ! $product ) {
			return null;
		}
		$type   = (string) $product->get_meta( self::META_GRANT_TYPE );
		$amount = (int) $product->get_meta( self::META_GRANT_AMOUNT );
		return ( $type && $amount > 0 ) ? array(
			'type'   => $type,
			'amount' => $amount,
		) : null;
	}

	/**
	 * Credits needed to pay for one unit of this product.
	 *
	 * @param WC_Product|int $product Product.
	 * @return array{type:string,cost:int}|null
	 */
	public static function get_redeem( $product ) {
		$product = self::settings_product( $product );
		if ( ! $product ) {
			return null;
		}
		$type = (string) $product->get_meta( self::META_REDEEM_TYPE );
		$cost = (int) $product->get_meta( self::META_REDEEM_COST );
		return ( $type && $cost > 0 ) ? array(
			'type' => $type,
			'cost' => $cost,
		) : null;
	}

	/**
	 * Small "Bookable with N credits" line on the product page.
	 */
	public static function render_badge() {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$redeem = self::get_redeem( $product );
		if ( $redeem ) {
			printf(
				'<p class="flxc-badge">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: number of credits, 2: credit type label */
						__( 'Or use %1$d × %2$s', 'tikreda' ),
						$redeem['cost'],
						FLXC_Credit_Types::label( $redeem['type'] )
					)
				)
			);
		}
		$grant = self::get_grant( $product );
		if ( $grant ) {
			printf(
				'<p class="flxc-badge">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: number of credits, 2: credit type label */
						__( 'Includes %1$d × %2$s', 'tikreda' ),
						$grant['amount'],
						FLXC_Credit_Types::label( $grant['type'] )
					)
				)
			);
		}
	}
}
