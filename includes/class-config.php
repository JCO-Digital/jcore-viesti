<?php
/**
 * The plugin's settings and the site's identity.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes what connects the site to the router.
 *
 * Everything is network-wide on multisite: a network has one key.
 */
final class Config {

	/**
	 * Option with the settings array.
	 */
	public const OPTION = 'jcore_viesti_settings';

	/**
	 * Option with the last problem, for the status and the admin notice.
	 */
	public const ERROR_OPTION = 'jcore_viesti_last_error';

	/**
	 * Constant in wp-config.php that holds the key.
	 */
	public const KEY_CONSTANT = 'JCORE_VIESTI_KEY';

	/**
	 * Default value of every setting.
	 *
	 * `key` is only used when wp-config.php can't be written.
	 */
	private const DEFAULTS = array(
		'enabled' => false,
		'router'  => '',
		'key'     => '',
	);

	/**
	 * Key saved during this request, which a constant can't show yet.
	 *
	 * @var string|null
	 */
	private static ?string $new_key = null;

	/**
	 * Returns the settings merged over the defaults.
	 *
	 * @return array{enabled: bool, router: string, key: string}
	 */
	public static function all(): array {
		$stored = get_site_option( self::OPTION, array() );

		return array_merge( self::DEFAULTS, is_array( $stored ) ? array_intersect_key( $stored, self::DEFAULTS ) : array() );
	}

	/**
	 * Changes some of the settings.
	 *
	 * @param array<string, mixed> $changes Settings to change.
	 *
	 * @return void
	 */
	public static function update( array $changes ): void {
		update_site_option( self::OPTION, array_merge( self::all(), array_intersect_key( $changes, self::DEFAULTS ) ) );
	}

	/**
	 * Whether the plugin sends the site's mail. Off means standby.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) self::all()['enabled'];
	}

	/**
	 * Returns the router's URL without a trailing slash.
	 *
	 * @return string
	 */
	public static function router(): string {
		$url = defined( 'JCORE_VIESTI_ROUTER' ) ? (string) constant( 'JCORE_VIESTI_ROUTER' ) : (string) self::all()['router'];

		return untrailingslashit( $url );
	}

	/**
	 * Returns the site's key, or an empty string.
	 *
	 * The constant wins, so a database copied from another environment never
	 * changes which key this site uses.
	 *
	 * @return string
	 */
	public static function key(): string {
		if ( null !== self::$new_key ) {
			return self::$new_key;
		}
		if ( defined( self::KEY_CONSTANT ) && '' !== (string) constant( self::KEY_CONSTANT ) ) {
			return (string) constant( self::KEY_CONSTANT );
		}

		return (string) self::all()['key'];
	}

	/**
	 * Says where the key is stored.
	 *
	 * @return string `wp-config`, `database` or an empty string.
	 */
	public static function key_storage(): string {
		if ( defined( self::KEY_CONSTANT ) && '' !== (string) constant( self::KEY_CONSTANT ) ) {
			return 'wp-config';
		}

		return '' !== (string) self::all()['key'] ? 'database' : '';
	}

	/**
	 * Uses a new key for the rest of this request.
	 *
	 * @param string $key The key.
	 *
	 * @return void
	 */
	public static function use_key( string $key ): void {
		self::$new_key = $key;
	}

	/**
	 * Returns the URL that identifies this site to the router.
	 *
	 * This reads the setting itself. Multilingual plugins filter home_url() and
	 * add a language to it, and the router would take that for another site and
	 * hold its mail.
	 *
	 * @return string
	 */
	public static function site_url(): string {
		if ( is_multisite() ) {
			$network = get_network();
			return ( is_ssl() || str_starts_with( (string) get_site_option( 'siteurl' ), 'https' ) ? 'https://' : 'http://' ) . $network->domain . $network->path;
		}

		return (string) get_option( 'home' );
	}

	/**
	 * Whether this is a developer's machine. Mail there is left alone, so it
	 * ends up in the local mail catcher.
	 *
	 * @return bool
	 */
	public static function is_local(): bool {
		return 'local' === wp_get_environment_type();
	}

	/**
	 * Remembers a problem, or forgets it when mail works again.
	 *
	 * @param string $message The problem, or an empty string.
	 *
	 * @return void
	 */
	public static function set_error( string $message ): void {
		if ( '' !== $message ) {
			update_site_option(
				self::ERROR_OPTION,
				array(
					'time'    => time(),
					'message' => $message,
				)
			);
		} elseif ( get_site_option( self::ERROR_OPTION ) ) {
			delete_site_option( self::ERROR_OPTION );
		}
	}

	/**
	 * Returns the last problem.
	 *
	 * @return array{time: int, message: string}|null
	 */
	public static function error(): ?array {
		$error = get_site_option( self::ERROR_OPTION );

		return is_array( $error ) ? $error : null;
	}
}
