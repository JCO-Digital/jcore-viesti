<?php
/**
 * What the site's mail set-up looks like.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Collects the status for the settings screen, WP-CLI and jman.
 */
final class Status {

	/**
	 * Other plugins that take over a site's mail, by folder.
	 */
	private const MAIL_PLUGINS = array(
		'easy-wp-smtp',
		'fluent-smtp',
		'gravitysmtp',
		'mailgun',
		'post-smtp',
		'smtp2go',
		'wp-mail-smtp',
		'wp-mail-smtp-pro',
		'wp-ses',
	);

	/**
	 * Lists active plugins that also want to send the mail.
	 *
	 * @return string[] Plugin folders.
	 */
	public static function other_mail_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$folders = array_map(
			static function ( $plugin ): string {
				return explode( '/', (string) $plugin )[0];
			},
			$active
		);

		return array_values( array_unique( array_intersect( $folders, self::MAIL_PLUGINS ) ) );
	}

	/**
	 * Returns the file that replaced wp_mail(), if one did. Our mailer is never
	 * used then. The Mailgun plugin does this.
	 *
	 * @return string Path below the WordPress folder, or an empty string.
	 */
	public static function wp_mail_replaced_by(): string {
		$file = (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName();
		// PHP reports the real path, but ABSPATH can go through a symlink, as on
		// WP Engine.
		$root = (string) realpath( ABSPATH );
		if ( realpath( ABSPATH . WPINC . '/pluggable.php' ) === realpath( $file ) ) {
			return '';
		}

		return ltrim( str_replace( wp_normalize_path( $root ), '', wp_normalize_path( $file ) ), '/' );
	}

	/**
	 * Returns everything. Asks the router, so it can take a moment.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$site = null;
		$link = '';
		if ( '' !== Config::router() && '' !== Config::key() ) {
			$site = Router::call( 'GET', '/v1/self', null, null, 10 );
			if ( $site instanceof WP_Error ) {
				$link = $site->get_error_message();
				$site = null;
			}
		}

		return array(
			'version'             => JCORE_VIESTI_VERSION,
			'enabled'             => Config::enabled(),
			'local'               => Config::is_local(),
			'site_url'            => Config::site_url(),
			'router'              => Config::router(),
			'key_storage'         => Config::key_storage(),
			'connected'           => null !== $site,
			'connection_error'    => $link,
			'site'                => $site,
			'other_mail_plugins'  => self::other_mail_plugins(),
			'wp_mail_replaced_by' => self::wp_mail_replaced_by(),
			'queue'               => Queue::stats(),
			'last_error'          => Config::error(),
		);
	}

	/**
	 * Turns sending through the router on or off.
	 *
	 * @param bool $enabled On or off.
	 * @param bool $force   Turn it on without a working connection.
	 *
	 * @return true|WP_Error
	 */
	public static function set_enabled( bool $enabled, bool $force = false ) {
		if ( $enabled && ! $force ) {
			$site = '' === Config::router() || '' === Config::key()
				? new WP_Error( 'jcore_viesti_not_connected', __( 'The site is not connected to the mail router.', 'jcore-viesti' ) )
				: Router::call( 'GET', '/v1/self' );
			if ( is_wp_error( $site ) ) {
				return new WP_Error( $site->get_error_code(), $site->get_error_message(), array( 'status' => 409 ) );
			}
		}
		Config::update( array( 'enabled' => $enabled ) );

		return true;
	}
}
