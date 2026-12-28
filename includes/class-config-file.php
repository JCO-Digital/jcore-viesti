<?php
/**
 * Writes the site's key to wp-config.php.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Changes one constant in wp-config.php and nothing else.
 */
final class Config_File {

	/**
	 * Finds wp-config.php the way wp-load.php does.
	 *
	 * @return string Path, or an empty string.
	 */
	private static function path(): string {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return (string) realpath( ABSPATH . 'wp-config.php' );
		}
		$above = dirname( ABSPATH );
		if ( file_exists( $above . '/wp-config.php' ) && ! file_exists( $above . '/wp-settings.php' ) ) {
			return (string) realpath( $above . '/wp-config.php' );
		}

		return '';
	}

	/**
	 * Sets the key constant. Leaves the file alone if anything looks unusual.
	 *
	 * @param string $key The key.
	 *
	 * @return bool Whether the file now has the key.
	 */
	public static function write_key( string $key ): bool {
		$path = self::path();
		if ( '' === $path || ! preg_match( '/^[A-Za-z0-9_-]+$/', $key ) ) {
			return false;
		}
		$old = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		if ( ! is_string( $old ) ) {
			return false;
		}
		$new = self::with_key( $old, $key );

		return null !== $new && self::replace( $path, $new );
	}

	/**
	 * Returns the file's code with the key in it.
	 *
	 * @param string $code The file's contents.
	 * @param string $key  The key.
	 *
	 * @return string|null Null when there's no safe place for it.
	 */
	public static function with_key( string $code, string $key ): ?string {
		$name = Config::KEY_CONSTANT;
		$line = "define( '{$name}', '{$key}' );";

		if ( str_contains( $code, $name ) ) {
			$new = preg_replace( "/^([ \\t]*)define\\(\\s*(['\"]){$name}\\2\\s*,\\s*(['\"])[A-Za-z0-9_-]*\\3\\s*\\)\\s*;/m", '${1}' . $line, $code, -1, $count );
			if ( 1 !== $count ) {
				return null;
			}
		} else {
			// Before WordPress loads, and before the comment that marks the end.
			$new = preg_replace( "/^(?=\\/\\*.*stop editing|[ \\t]*require(_once)?\\b.*wp-settings\\.php)/mi", $line . "\n\n", $code, 1, $count );
			if ( 1 !== $count ) {
				return null;
			}
		}

		try {
			token_get_all( (string) $new, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return null;
		}

		return $new;
	}

	/**
	 * Replaces the file in one step, so a request never sees half of it.
	 *
	 * @param string $path File to replace.
	 * @param string $code New contents.
	 *
	 * @return bool
	 */
	private static function replace( string $path, string $code ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem can't replace a file in one step. Failure is an expected answer here, not an error.
		if ( ! is_writable( $path ) ) {
			return false;
		}
		// The copy holds the database password, so it ends in .php: a web
		// server runs it instead of showing it.
		$copy  = dirname( $path ) . '/wp-config-' . wp_generate_password( 20, false ) . '.php';
		$perms = fileperms( $path );
		$ok    = false;
		$file  = @fopen( $copy, 'x' );
		if ( false !== $file ) {
			chmod( $copy, 0600 );
			$ok = strlen( $code ) === fwrite( $file, $code );
			$ok = fclose( $file ) && $ok;
			// Someone else's file would become ours. Leave that alone.
			$ok = $ok && fileowner( $copy ) === fileowner( $path ) && filegroup( $copy ) === filegroup( $path );
			$ok = $ok && chmod( $copy, $perms & 0777 ) && rename( $copy, $path );
			if ( ! $ok ) {
				unlink( $copy );
			}
		}
		// phpcs:enable
		if ( $ok && function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( $path, true );
		}

		return $ok;
	}
}
