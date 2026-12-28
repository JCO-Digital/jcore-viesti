<?php
/**
 * Puts the router's mailer in place of WordPress's own.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_User;

/**
 * Hooks into wp_mail() and labels login mail.
 *
 * The router holds mail from staging sites, except login mail to the account
 * that is logging in. That label is set here, from hooks that run right before
 * such a mail is sent, and never guessed from what the mail says.
 */
final class Mail {

	/**
	 * Address the next mail is login mail for.
	 *
	 * @var string
	 */
	private static string $login_address = '';

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( Config::is_local() ) {
			return;
		}
		add_filter( 'two_factor_token_email_message', array( self::class, 'label_two_factor' ), PHP_INT_MAX, 3 );
		add_filter( 'retrieve_password_notification_email', array( self::class, 'label_password_reset' ), PHP_INT_MAX, 4 );
		// Last, after other plugins have put in their own mailer.
		add_filter( 'wp_mail', array( self::class, 'use_router' ), PHP_INT_MAX );
	}

	/**
	 * Expects the login code the Two Factor plugin is about to send.
	 *
	 * @param mixed $message The mail's text.
	 * @param mixed $token   The code.
	 * @param mixed $user_id The user it is for.
	 *
	 * @return mixed The text, unchanged.
	 */
	public static function label_two_factor( $message, $token = '', $user_id = 0 ) {
		$user                = get_userdata( (int) $user_id );
		self::$login_address = $user ? $user->user_email : '';

		return $message;
	}

	/**
	 * Expects the password reset mail WordPress is about to send.
	 *
	 * Only for users who can edit content: a staging site often has a copy of
	 * the real customers, who must not get mail from it.
	 *
	 * @param mixed $email      The mail's arguments.
	 * @param mixed $key        The reset key.
	 * @param mixed $user_login The user name.
	 * @param mixed $user       The user.
	 *
	 * @return mixed The arguments, unchanged.
	 */
	public static function label_password_reset( $email, $key = '', $user_login = '', $user = null ) {
		self::$login_address = $user instanceof WP_User && user_can( $user, 'edit_posts' ) ? $user->user_email : '';

		return $email;
	}

	/**
	 * Swaps the mailer. Runs on the `wp_mail` filter because that is the last
	 * hook before wp_mail() creates its own.
	 *
	 * @param mixed $args The arguments of wp_mail().
	 *
	 * @return mixed The arguments, unchanged.
	 */
	public static function use_router( $args ) {
		global $phpmailer;

		// The label only counts for the very next mail, and only if it goes to
		// that user and nobody else.
		$login               = self::$login_address;
		self::$login_address = '';

		if ( ! Config::enabled() ) {
			if ( $phpmailer instanceof Mailer ) {
				$phpmailer = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Turned off during this request; wp_mail() makes its own.
			}
			return $args;
		}

		self::load_phpmailer();
		if ( ! $phpmailer instanceof Mailer ) {
			$phpmailer = Mailer::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The way to replace the mailer.
		}

		$to                    = is_array( $args ) ? ( $args['to'] ?? '' ) : '';
		$to                    = is_array( $to ) && 1 === count( $to ) ? reset( $to ) : $to;
		$is_login              = '' !== $login && is_string( $to ) && 0 === strcasecmp( trim( $to ), $login );
		$phpmailer->jcore_kind = $is_login ? 'login' : 'normal';

		return $args;
	}

	/**
	 * Sends a test mail. Works in standby and doesn't use wp_mail(), which
	 * another mail plugin may have replaced.
	 *
	 * @param string $to Recipient.
	 *
	 * @return array{result: string, message: string, id: string, status: string}
	 */
	public static function send_test( string $to ): array {
		self::load_phpmailer();
		$mailer = Mailer::create();
		$host   = (string) wp_parse_url( Config::site_url(), PHP_URL_HOST );
		$from   = 'wordpress@' . preg_replace( '/^www\./', '', $host );

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's names.
		try {
			/** This filter is documented in wp-includes/pluggable.php */
			$from = apply_filters( 'wp_mail_from', $from ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, for the same sender as real mail.
			$mailer->setFrom( $from, wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ), false );
			$mailer->addAddress( $to );
			$mailer->CharSet = 'UTF-8';
			$mailer->Subject = sprintf(
				/* translators: %s: the site's host name */
				__( 'Test mail from %s', 'jcore-viesti' ),
				$host
			);
			$mailer->Body       = __( 'This test went through the J&Co Digital mail router. If you can read it, the site can send mail.', 'jcore-viesti' );
			$mailer->jcore_kind = 'test';
			$mailer->send();
		} catch ( \PHPMailer\PHPMailer\Exception $e ) {
			if ( null === $mailer->jcore_answer ) {
				return array(
					'result'  => Router::REFUSED,
					'message' => $e->getMessage(),
					'id'      => '',
					'status'  => '',
				);
			}
		}
		// phpcs:enable

		return $mailer->jcore_answer;
	}

	/**
	 * Loads PHPMailer, which WordPress only does inside wp_mail().
	 *
	 * @return void
	 */
	private static function load_phpmailer(): void {
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
	}
}
