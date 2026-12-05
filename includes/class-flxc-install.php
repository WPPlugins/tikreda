<?php
/**
 * Installation and database schema.
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the ledger table.
 */
class FLXC_Install {

	const DB_VERSION = '1';

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		FLXC_Credit_Types::ensure_default();
		// Register the My Account endpoint before flushing so the rewrite rule exists.
		add_rewrite_endpoint( FLXC_Account::ENDPOINT, EP_ROOT | EP_PAGES );
		flush_rewrite_rules();
	}

	/**
	 * Runs table creation when the stored schema version is older than the code.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'flxc_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
			FLXC_Credit_Types::ensure_default();
		}
	}

	/**
	 * Creates the ledger table with dbDelta.
	 */
	public static function create_tables() {
		global $wpdb;

		$table           = FLXC_Ledger::table();
		$charset_collate = $wpdb->get_charset_collate();

		// Every change to a balance is one immutable row. The balance is the sum of rows.
		// `ref` is a unique idempotency key so the same order can never grant or spend twice.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			credit_type varchar(64) NOT NULL,
			amount int(11) NOT NULL,
			balance_after int(11) NOT NULL,
			reason varchar(32) NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ref varchar(191) DEFAULT NULL,
			note text NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY ref (ref),
			KEY user_type (user_id,credit_type),
			KEY order_id (order_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'flxc_db_version', self::DB_VERSION );
	}
}
