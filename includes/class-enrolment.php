<?php
/**
 * Connects the site to the router.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Trades a one-time code for the site's key.
 */
final class Enrolment {

	/**
	 * Enrols the site.
	 *
	 * @param string $router    The router's URL.
	 * @param string $code      The one-time code.
	 * @param bool   $from_cli  Whether WP-CLI asked. It may change wp-config.php even where the admin may not change files.
	 *
	 * @return array{storage: string, environment: string}|WP_Error
	 */
	public static function enrol( string $router, string $code, bool $from_cli ) {
		$router = untrailingslashit( trim( $router ) );
		$scheme = wp_parse_url( $router, PHP_URL_SCHEME );
		$host   = wp_parse_url( $router, PHP_URL_HOST );
		if ( ! $host || ( 'https' !== $scheme && ! ( 'http' === $scheme && in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) ) ) {
			return new WP_Error( 'jcore_viesti_router_url', __( 'The router’s address must start with https://.', 'jcore-viesti' ), array( 'status' => 400 ) );
		}

		$answer = Router::call(
			'POST',
			'/v1/enrol',
			array(
				'code'     => trim( $code ),
				'site_url' => Config::site_url(),
			),
			$router
		);
		if ( is_wp_error( $answer ) ) {
			return new WP_Error( 'jcore_viesti_enrol', $answer->get_error_message(), array( 'status' => 400 ) );
		}
		$key = (string) ( $answer['key'] ?? '' );
		if ( '' === $key ) {
			return new WP_Error( 'jcore_viesti_enrol', __( 'The router’s answer has no key.', 'jcore-viesti' ), array( 'status' => 502 ) );
		}

		$may_write = $from_cli || wp_is_file_mod_allowed( 'jcore_viesti_config' );
		$in_file   = $may_write && Config_File::write_key( $key );
		if ( ! $in_file && 'wp-config' === Config::key_storage() ) {
			// The old constant would win over the database. The old key keeps
			// working, because the new one is never used.
			return new WP_Error( 'jcore_viesti_config', __( 'wp-config.php has an old key that can’t be replaced. Remove JCORE_VIESTI_KEY from it and enrol again.', 'jcore-viesti' ), array( 'status' => 500 ) );
		}
		Config::update(
			array(
				'router' => $router,
				'key'    => $in_file ? '' : $key,
			)
		);
		Config::use_key( $key );
		Config::set_error( '' );
		Router::forget_outage();

		return array(
			'storage'     => $in_file ? 'wp-config' : 'database',
			'environment' => (string) ( $answer['environment'] ?? '' ),
		);
	}
}
