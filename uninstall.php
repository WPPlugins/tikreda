<?php
/**
 * Uninstall. Credit balances are customers' prepaid value, so data is kept unless the
 * site owner explicitly opts in by setting the `flxc_delete_data_on_uninstall` option to "yes".
 *
 * @package Tikreda
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( 'yes' !== get_option( 'flxc_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;
// Removing the plugin's own table on an explicit opt-in; there is no WordPress API for this.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'flxc_ledger' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
delete_option( 'flxc_credit_types' );
delete_option( 'flxc_db_version' );
delete_option( 'woocommerce_tikreda_settings' );
delete_option( 'flxc_delete_data_on_uninstall' );
