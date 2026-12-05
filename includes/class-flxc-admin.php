<?php
/**
 * Admin menu and React app loader.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Tikreda.
 */
class FLXC_Admin {

	const PAGE = 'tikreda';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FLXC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Submenu under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Tikreda', 'tikreda' ),
			__( 'Tikreda', 'tikreda' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * React mount point.
	 */
	public static function render() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Tikreda', 'tikreda' ) . '</h1><div id="flxc-admin-root"></div></div>';
	}

	/**
	 * Loads the built React bundle on our page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		$asset_file = FLXC_DIR . 'build/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = include $asset_file;
		wp_enqueue_script( 'flxc-admin', FLXC_URL . 'build/index.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'wp-components' );
		if ( file_exists( FLXC_DIR . 'build/style-index.css' ) ) {
			wp_enqueue_style( 'flxc-admin', FLXC_URL . 'build/style-index.css', array( 'wp-components' ), $asset['version'] );
		}
		wp_add_inline_script(
			'flxc-admin',
			'window.flxcAdmin = ' . wp_json_encode(
				array(
					'productsUrl' => admin_url( 'edit.php?post_type=product' ),
				)
			) . ';',
			'before'
		);
		wp_set_script_translations( 'flxc-admin', 'tikreda' );
	}

	/**
	 * "Manage credits" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Manage credits', 'tikreda' ) . '</a>' );
		return $links;
	}
}
