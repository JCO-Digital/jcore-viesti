<?php
/**
 * REST routes for the settings screen.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Jcore\Viesti\Enrolment;
use Jcore\Viesti\Mail;
use Jcore\Viesti\Queue;
use Jcore\Viesti\Router;
use Jcore\Viesti\Status;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Shows the status and changes the set-up.
 */
final class Status_Controller extends Controller {

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$text = array(
			'type'     => 'string',
			'required' => true,
		);

		register_rest_route( $this->namespace, '/status', array( $this->route( WP_REST_Server::READABLE, 'get_status' ) ) );
		register_rest_route(
			$this->namespace,
			'/enabled',
			array(
				$this->route(
					WP_REST_Server::CREATABLE,
					'set_enabled',
					array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					)
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/enrol',
			array(
				$this->route(
					WP_REST_Server::CREATABLE,
					'enrol',
					array(
						'router' => $text,
						'code'   => $text,
					)
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/test',
			array( $this->route( WP_REST_Server::CREATABLE, 'test', array( 'to' => $text + array( 'format' => 'email' ) ) ) )
		);
		register_rest_route( $this->namespace, '/flush', array( $this->route( WP_REST_Server::CREATABLE, 'flush' ) ) );
	}

	/**
	 * Handles GET /status.
	 *
	 * @return WP_REST_Response
	 */
	public function get_status(): WP_REST_Response {
		return new WP_REST_Response( Status::get() );
	}

	/**
	 * Handles POST /enabled.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_enabled( WP_REST_Request $request ) {
		$result = Status::set_enabled( (bool) $request['enabled'] );

		return is_wp_error( $result ) ? $result : $this->get_status();
	}

	/**
	 * Handles POST /enrol.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function enrol( WP_REST_Request $request ) {
		$result = Enrolment::enrol( $request['router'], $request['code'], false );

		return is_wp_error( $result ) ? $result : $this->get_status();
	}

	/**
	 * Handles POST /test.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function test( WP_REST_Request $request ) {
		$answer = Mail::send_test( $request['to'] );
		if ( Router::ACCEPTED !== $answer['result'] ) {
			return new WP_Error( 'jcore_viesti_test', $answer['message'], array( 'status' => 502 ) );
		}

		return new WP_REST_Response( array( 'status' => $answer['status'] ) );
	}

	/**
	 * Handles POST /flush.
	 *
	 * @return WP_REST_Response
	 */
	public function flush(): WP_REST_Response {
		Queue::flush( true );

		return $this->get_status();
	}
}
