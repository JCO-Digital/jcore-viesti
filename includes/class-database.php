<?php
/**
 * The table for mail that is waiting.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the queue table.
 */
final class Database {

	/**
	 * Bump this when the table changes.
	 */
	private const DB_VERSION = '1.0';

	/**
	 * Option with the version of the installed table.
	 */
	private const DB_VERSION_OPTION = 'jcore_viesti_db_version';

	/**
	 * Returns the table's name. There is one for a whole network.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->base_prefix . 'jcore_viesti_queue';
	}

	/**
	 * Creates or updates the table when the plugin has a newer one. Updates
	 * arrive without an activation, so this runs on every load.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION === get_site_option( self::DB_VERSION_OPTION ) ) {
			return;
		}
		self::install();
	}

	/**
	 * Creates the table.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_key varchar(36) NOT NULL,
			kind varchar(10) NOT NULL,
			recipients longtext NOT NULL,
			mime longtext NOT NULL,
			created_at bigint(20) unsigned NOT NULL,
			next_attempt_at bigint(20) unsigned NOT NULL,
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			last_error text NOT NULL,
			PRIMARY KEY  (id),
			KEY next_attempt_at (next_attempt_at)
			) {$charset};"
		);

		update_site_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}
}
