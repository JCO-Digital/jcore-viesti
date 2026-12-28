<?php
/**
 * HTTP client for the mail router.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Calls the router's API.
 */
final class Router {

	/**
	 * The router has the message.
	 */
	public const ACCEPTED = 'accepted';

	/**
	 * The router will never take this message.
	 */
	public const REFUSED = 'refused';

	/**
	 * It didn't work this time.
	 */
	public const RETRY = 'retry';

	/**
	 * Transient with the error while the router can't be reached, so page loads
	 * don't each wait for a timeout.
	 */
	private const DOWN = 'jcore_viesti_router_down';

	/**
	 * Calls the API.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path below the router's URL.
	 * @param array<string, mixed>|null $body    Data to send as JSON.
	 * @param string|null               $router  Router URL, if not the saved one.
	 * @param int                       $timeout Seconds to wait.
	 *
	 * @return array<string, mixed>|WP_Error The answer. An error's data has the HTTP status, or 0 without an answer.
	 */
	public static function call( string $method, string $path, ?array $body = null, ?string $router = null, int $timeout = 15 ) {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			// A redirect would turn a POST into a GET, and pass on the key.
			'redirection' => 0,
			'headers'     => array( 'Accept' => 'application/json' ),
		);
		if ( null === $router ) {
			$router                           = Config::router();
			$args['headers']['Authorization'] = 'Bearer ' . Config::key();
		}
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $router . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'jcore_viesti_unreachable', $response->get_error_message(), array( 'status' => 0 ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status > 299 || ! is_array( $data ) ) {
			$message = is_array( $data ) && is_string( $data['error'] ?? null ) ? $data['error'] : 'HTTP ' . $status;
			return new WP_Error( 'jcore_viesti_router', $message, array( 'status' => $status ) );
		}

		return $data;
	}

	/**
	 * Hands a message to the router.
	 *
	 * @param array{key: string, kind: string, recipients: string[], mime: string} $mail  The message; `mime` is base64.
	 * @param bool                                                                 $force Try even if the router was just down.
	 *
	 * @return array{result: string, message: string, id: string, status: string}
	 */
	public static function send( array $mail, bool $force = false ): array {
		$answer = array(
			'result'  => self::RETRY,
			'message' => '',
			'id'      => '',
			'status'  => '',
		);
		if ( '' === Config::router() || '' === Config::key() ) {
			$answer['message'] = __( 'The site is not connected to the mail router.', 'jcore-viesti' );
			return $answer;
		}
		$down = get_site_transient( self::DOWN );
		if ( ! $force && $down ) {
			$answer['message'] = (string) $down;
			return $answer;
		}

		$response = self::call(
			'POST',
			'/v1/send',
			array(
				'idempotency_key' => $mail['key'],
				'site_url'        => Config::site_url(),
				'kind'            => $mail['kind'],
				'recipients'      => $mail['recipients'],
				'mime'            => $mail['mime'],
			)
		);

		if ( ! is_wp_error( $response ) ) {
			self::forget_outage();
			$answer['result'] = self::ACCEPTED;
			$answer['id']     = (string) ( $response['id'] ?? '' );
			$answer['status'] = (string) ( $response['status'] ?? '' );
			return $answer;
		}

		$status            = (int) $response->get_error_data()['status'];
		$answer['message'] = $response->get_error_message();
		// These are about the message. Anything else, such as a revoked key or a
		// limit, can be fixed, so the message is worth keeping.
		if ( in_array( $status, array( 400, 413, 422 ), true ) ) {
			$answer['result'] = self::REFUSED;
		} elseif ( 0 === $status || $status >= 500 || 429 === $status ) {
			set_site_transient( self::DOWN, $answer['message'], MINUTE_IN_SECONDS );
		}

		return $answer;
	}

	/**
	 * Lets the next message try the router again.
	 *
	 * @return void
	 */
	public static function forget_outage(): void {
		if ( get_site_transient( self::DOWN ) ) {
			delete_site_transient( self::DOWN );
		}
	}
}
