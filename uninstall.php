<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * @package Jcore\Viesti
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Everything is network-wide, so there is nothing to clean up per site. The key
// in wp-config.php stays: deleting a plugin shouldn't change that file. Revoke
// it on the router instead.
delete_site_option( 'jcore_viesti_settings' );
delete_site_option( 'jcore_viesti_last_error' );
delete_site_option( 'jcore_viesti_db_version' );
delete_site_transient( 'jcore_viesti_router_down' );
wp_clear_scheduled_hook( 'jcore_viesti_flush' );

global $wpdb;
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->base_prefix . 'jcore_viesti_queue' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
