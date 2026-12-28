<?php
/**
 * The mailer that hands messages to the router.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * PHPMailer that builds the message as usual but sends it through the router.
 *
 * It replaces preSend() and postSend(), not just one transport, so another
 * plugin that sets up SMTP on `phpmailer_init` can't divert the mail.
 */
final class Mailer extends PHPMailer {

	/**
	 * What the message is: `normal`, `login` or `test`.
	 *
	 * @var string
	 */
	public string $jcore_kind = 'normal';

	/**
	 * The router's answer to the last message.
	 *
	 * @var array{result: string, message: string, id: string, status: string}|null
	 */
	public ?array $jcore_answer = null;

	/**
	 * Creates a mailer set up like the one in wp_mail().
	 *
	 * @return self
	 */
	public static function create(): self {
		$mailer             = new self( true );
		$mailer::$validator = static function ( $email ): bool {
			return (bool) is_email( $email );
		};

		return $mailer;
	}

	/**
	 * Builds the message.
	 *
	 * @return bool
	 */
	public function preSend() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPMailer's name.
		// For mail() PHPMailer leaves out To and Subject and writes Bcc into the
		// message. Any other name gives a complete message without Bcc.
		$this->Mailer = 'jcore'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's name.

		return parent::preSend();
	}

	/**
	 * Hands the message to the router, or to the local queue.
	 *
	 * @return bool
	 *
	 * @throws Exception When the message can't be sent; wp_mail() reports it.
	 */
	public function postSend() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPMailer's name.
		$mail = array(
			'key'        => wp_generate_uuid4(),
			'kind'       => $this->jcore_kind,
			// Keyed by address: To, Cc and Bcc without duplicates.
			'recipients' => array_map( 'strval', array_keys( $this->getAllRecipientAddresses() ) ),
			'mime'       => base64_encode( $this->getSentMIMEMessage() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The API takes the message as base64.
		);

		$is_test = 'test' === $mail['kind'];
		// Someone is waiting for a test or a login code, so always try those.
		$this->jcore_answer = Router::send( $mail, 'normal' !== $mail['kind'] );
		if ( Router::ACCEPTED === $this->jcore_answer['result'] ) {
			Config::set_error( '' );
			return true;
		}

		// A test is there to show the problem, so it's never queued.
		if ( Router::RETRY === $this->jcore_answer['result'] && ! $is_test ) {
			Config::set_error( $this->jcore_answer['message'] );
			if ( Queue::add( $mail, $this->jcore_answer['message'] ) ) {
				return true;
			}
		}

		$this->setError( $this->jcore_answer['message'] );
		throw new Exception( esc_html( $this->jcore_answer['message'] ), self::STOP_CRITICAL ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An integer constant.
	}
}
