<?php
/**
 * Mail that is waiting for the router.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Keeps messages while the router can't take them, and tries again.
 */
final class Queue {

	/**
	 * Cron event that sends waiting mail. Only scheduled while there is some.
	 */
	public const EVENT = 'jcore_viesti_flush';

	/**
	 * Name of the cron schedule.
	 */
	private const SCHEDULE = 'jcore_viesti_minute';

	/**
	 * How long to keep trying, in seconds.
	 */
	private const MAX_AGE = WEEK_IN_SECONDS;

	/**
	 * The same for login mail. The code in it has expired by then.
	 */
	private const LOGIN_MAX_AGE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Scheduled only while mail is waiting.
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) );
		add_action( self::EVENT, array( self::class, 'flush' ) );
	}

	/**
	 * Adds a one-minute schedule.
	 *
	 * @param mixed $schedules Cron schedules.
	 *
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function add_schedule( $schedules ): array {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => 'JCORE Viesti',
		);

		return $schedules;
	}

	/**
	 * Saves a message for later.
	 *
	 * @param array{key: string, kind: string, recipients: string[], mime: string} $mail  The message.
	 * @param string                                                               $error Why it couldn't be sent now.
	 *
	 * @return bool Whether it was saved.
	 */
	public static function add( array $mail, string $error ): bool {
		global $wpdb;

		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			Database::table(),
			array(
				'message_key'     => $mail['key'],
				'kind'            => $mail['kind'],
				'recipients'      => wp_json_encode( $mail['recipients'] ),
				'mime'            => $mail['mime'],
				'created_at'      => time(),
				'next_attempt_at' => time() + MINUTE_IN_SECONDS,
				'last_error'      => $error,
			)
		);
		if ( ! $saved ) {
			return false;
		}
		self::on_main_site(
			static function (): void {
				if ( ! wp_next_scheduled( self::EVENT ) ) {
					wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::EVENT );
				}
			}
		);

		return true;
	}

	/**
	 * Tries to send the waiting mail that is due.
	 *
	 * @param bool $all Include mail that isn't due yet.
	 *
	 * @return array{sent: int, dropped: int}
	 */
	public static function flush( $all = false ): array {
		global $wpdb;

		$done  = array(
			'sent'    => 0,
			'dropped' => 0,
		);
		$table = Database::table();
		$until = time() + ( true === $all ? YEAR_IN_SECONDS : 0 );
		$stop  = time() + 30;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table that must be read fresh.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE next_attempt_at <= %d ORDER BY kind = 'login' DESC, id LIMIT 200", $table, $until ) );
		foreach ( $ids as $id ) {
			if ( time() >= $stop ) {
				break;
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
			// Take the message, so an overlapping run leaves it alone. Should
			// both get through, the router still sends it only once.
			if ( ! $row || ! $wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_attempt_at = %d WHERE id = %d AND next_attempt_at = %d', $table, time() + 5 * MINUTE_IN_SECONDS, $id, $row->next_attempt_at ) ) ) {
				continue;
			}

			$age    = time() - (int) $row->created_at;
			$answer = null;
			if ( 'login' !== $row->kind || $age <= self::LOGIN_MAX_AGE ) {
				$answer = Router::send(
					array(
						'key'        => $row->message_key,
						'kind'       => $row->kind,
						'recipients' => (array) json_decode( $row->recipients, true ),
						'mime'       => $row->mime,
					),
					true
				);
			}

			if ( null !== $answer && Router::ACCEPTED === $answer['result'] ) {
				$wpdb->delete( $table, array( 'id' => $id ), '%d' );
				Config::set_error( '' );
				++$done['sent'];
				continue;
			}

			$error = null === $answer ? $row->last_error : $answer['message'];
			if ( null === $answer || Router::REFUSED === $answer['result'] || $age > self::MAX_AGE ) {
				$wpdb->delete( $table, array( 'id' => $id ), '%d' );
				Config::set_error( $error );
				++$done['dropped'];
				/** This action is documented in wp-includes/pluggable.php */
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $error, array( 'to' => json_decode( $row->recipients, true ) ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, so logging plugins see it.
				continue;
			}

			// Waits 1, 2, 4 … up to 30 minutes, but a login code is urgent.
			$wait = 'login' === $row->kind ? MINUTE_IN_SECONDS : min( 30, 2 ** min( 5, (int) $row->attempts ) ) * MINUTE_IN_SECONDS;
			$wpdb->update(
				$table,
				array(
					'attempts'        => (int) $row->attempts + 1,
					'next_attempt_at' => time() + $wait,
					'last_error'      => $error,
				),
				array( 'id' => $id )
			);
			Config::set_error( $error );
			// The next message would run into the same problem.
			break;
		}
		// phpcs:enable

		if ( 0 === self::stats()['count'] ) {
			self::unschedule();
		}

		return $done;
	}

	/**
	 * Says how much mail is waiting.
	 *
	 * @return array{count: int, oldest: int} `oldest` is a Unix time, or 0.
	 */
	public static function stats(): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM %i', Database::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table that must be read fresh.

		return array(
			'count'  => (int) ( $row->n ?? 0 ),
			'oldest' => (int) ( $row->oldest ?? 0 ),
		);
	}

	/**
	 * Removes the cron event.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		self::on_main_site(
			static function (): void {
				wp_clear_scheduled_hook( self::EVENT );
			}
		);
	}

	/**
	 * Runs something on a network's main site, the one whose cron we use.
	 *
	 * @param callable $callback What to run.
	 *
	 * @return void
	 */
	private static function on_main_site( callable $callback ): void {
		$switch = is_multisite() && ! is_main_site();
		if ( $switch ) {
			switch_to_blog( get_main_site_id() );
		}
		$callback();
		if ( $switch ) {
			restore_current_blog();
		}
	}
}
