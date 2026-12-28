<?php
/**
 * WP-CLI commands.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_CLI;

/**
 * Manages how the site sends mail.
 *
 * These commands are what jman uses to roll the plugin out.
 */
final class Cli {

	/**
	 * Connects the site to the router with a one-time code.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : The one-time code from the router.
	 *
	 * [--router=<url>]
	 * : The router's address. Defaults to the one used before.
	 *
	 * @param string[]              $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 *
	 * @return void
	 */
	public function enrol( array $args, array $assoc ): void {
		$router = $assoc['router'] ?? Config::router();
		if ( '' === $router ) {
			WP_CLI::error( 'Give the router\'s address with --router=<url>.' );
		}
		$result = Enrolment::enrol( $router, $args[0], true );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}
		if ( 'database' === $result['storage'] ) {
			WP_CLI::warning( 'wp-config.php could not be changed, so the key is in the database. Copying the database to another site copies the key too.' );
		}
		WP_CLI::success( "Connected as a {$result['environment']} site." );
	}

	/**
	 * Shows the status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: yaml
	 * options:
	 *   - yaml
	 *   - json
	 * ---
	 *
	 * @param string[]              $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 *
	 * @return void
	 */
	public function status( array $args, array $assoc ): void {
		WP_CLI::print_value( Status::get(), array( 'format' => $assoc['format'] ?? 'yaml' ) );
	}

	/**
	 * Sends a test mail and waits until a provider has accepted it.
	 *
	 * Works in standby. On a staging site the router may hold the mail; that
	 * counts as a success, since the site did its part.
	 *
	 * ## OPTIONS
	 *
	 * <address>
	 * : Who gets the mail.
	 *
	 * @param string[] $args Arguments.
	 *
	 * @return void
	 */
	public function test( array $args ): void {
		$answer = Mail::send_test( $args[0] );
		if ( Router::ACCEPTED !== $answer['result'] ) {
			WP_CLI::error( $answer['message'] );
		}
		$message = array( 'status' => $answer['status'] );
		for ( $i = 0; $i < 30 && 'queued' === $message['status']; $i++ ) {
			sleep( 1 );
			$message = Router::call( 'GET', '/v1/send/' . rawurlencode( $answer['id'] ) );
			if ( is_wp_error( $message ) ) {
				WP_CLI::error( $message );
			}
		}
		switch ( $message['status'] ) {
			case 'sent':
				WP_CLI::success( 'The provider accepted the mail.' );
				break;
			case 'held':
				WP_CLI::success( 'The router has the mail and is holding it, because this isn\'t a production site.' );
				break;
			default:
				WP_CLI::error( sprintf( 'The mail is %s: %s', $message['status'], $message['last_error'] ?? 'no answer from the provider yet' ) );
		}
	}

	/**
	 * Sends the site's mail through the router from now on.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Don't check the connection first.
	 *
	 * @param string[]              $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 *
	 * @return void
	 */
	public function enable( array $args, array $assoc ): void {
		$result = Status::set_enabled( true, isset( $assoc['force'] ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}
		$others = Status::other_mail_plugins();
		if ( $others ) {
			WP_CLI::warning( 'Deactivate these too, or they may still send the mail: ' . implode( ', ', $others ) );
		}
		WP_CLI::success( 'Mail goes through the router.' );
	}

	/**
	 * Goes back to standby. WordPress or another plugin sends the mail again.
	 *
	 * @return void
	 */
	public function disable(): void {
		Status::set_enabled( false );
		WP_CLI::success( 'The plugin is in standby.' );
	}

	/**
	 * Tries to send all waiting mail now.
	 *
	 * @return void
	 */
	public function flush(): void {
		$done = Queue::flush( true );
		$left = Queue::stats()['count'];
		$text = sprintf( '%d sent, %d dropped, %d waiting.', $done['sent'], $done['dropped'], $left );
		if ( $left > 0 ) {
			WP_CLI::error( $text . ' ' . ( Config::error()['message'] ?? '' ) );
		}
		WP_CLI::success( $text );
	}
}
