<?php
/**
 * Tells administrators when mail isn't working.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Jcore\Viesti\Config;
use Jcore\Viesti\Queue;
use Jcore\Viesti\Status;

/**
 * Shows a notice on the dashboard, the Plugins screen and our own screen.
 */
final class Notice {

	/**
	 * How long mail can wait before we say so, in seconds.
	 */
	private const PATIENCE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'network_admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Outputs the notice.
	 *
	 * @return void
	 */
	public static function render(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->base, array( 'dashboard', 'plugins', 'dashboard-network', 'plugins-network' ), true ) ) {
			return;
		}
		if ( ! Config::enabled() || Config::is_local() || ! current_user_can( Menu::capability() ) ) {
			return;
		}

		$problem = '';
		$oldest  = Queue::stats()['oldest'];
		if ( '' === Config::key() ) {
			$problem = __( 'This site is not connected to the mail router, so its mail is waiting.', 'jcore-viesti' );
		} elseif ( '' !== Status::wp_mail_replaced_by() || Status::other_mail_plugins() ) {
			$problem = __( 'Another mail plugin is active and may send mail past the mail router. Deactivate it.', 'jcore-viesti' );
		} elseif ( $oldest > 0 && time() - $oldest > self::PATIENCE ) {
			$problem = __( 'Mail from this site is waiting, because the mail router doesn’t take it.', 'jcore-viesti' );
		}
		if ( '' === $problem ) {
			return;
		}

		wp_admin_notice(
			sprintf( '%s <a href="%s">%s</a>', esc_html( $problem ), esc_url( Menu::url() ), esc_html__( 'Mail settings', 'jcore-viesti' ) ),
			array( 'type' => 'error' )
		);
	}
}
