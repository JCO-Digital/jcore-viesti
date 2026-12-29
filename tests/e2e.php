<?php
/**
 * The WordPress side of tests/e2e.sh. Run by it with `wp eval-file`.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti\Tests;

use Jcore\Viesti\Config;
use Jcore\Viesti\Config_File;
use Jcore\Viesti\Queue;
use Jcore\Viesti\Status;

// phpcs:disable -- A test script, never shipped.

function ok( bool $ok, string $what, $got = null ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $what: " . var_export( $got, true ) . "\n" );
		exit( 1 );
	}
	echo "  ok: $what\n";
}

function pit( string $path ) {
	global $args;
	return json_decode( wp_remote_retrieve_body( wp_remote_get( "http://127.0.0.1:{$args[1]}/api/v1/$path" ) ), true );
}

/** Waits for the mail with a subject. */
function received( string $subject, bool $expected = true ): ?array {
	for ( $i = 0; $i < ( $expected ? 50 : 15 ); $i++ ) {
		foreach ( pit( 'messages' )['messages'] as $m ) {
			if ( str_contains( $m['Subject'], $subject ) ) {
				return pit( 'message/' . $m['ID'] );
			}
		}
		usleep( 100000 );
	}
	return null;
}

// `wp eval-file` runs this inside a method, so its variables aren't global.
$GLOBALS['args'] = $args;

switch ( $args[0] ) {
	case 'symlink':
		ok( realpath( ABSPATH ) !== rtrim( ABSPATH, '/' ), 'WordPress runs through a symlink', ABSPATH );
		$file = Status::wp_mail_replaced_by();
		ok( $args[1] === $file, 'knows which file has wp_mail()', $file );
		break;

	case 'standby':
		$s = Status::get();
		ok( ! $s['enabled'] && $s['connected'] && 'wp-config' === $s['key_storage'], 'connected but in standby', $s );
		ok( array( 'mailgun' ) === $s['other_mail_plugins'], 'sees the Mailgun plugin', $s['other_mail_plugins'] );

		$base = "<?php\ndefine( 'DB_NAME', 'x' );\n";
		foreach ( array( "/* That's all, stop editing! Happy publishing. */\nrequire_once ABSPATH . 'wp-settings.php';\n", "require_once(ABSPATH . 'wp-settings.php');\n" ) as $end ) {
			$code = Config_File::with_key( $base . $end, 'mrs_a' );
			ok( $base . "define( 'JCORE_VIESTI_KEY', 'mrs_a' );\n\n" . $end === $code, 'adds the key before WordPress loads', $code );
			ok( str_replace( 'mrs_a', 'mrs_b', $code ) === Config_File::with_key( $code, 'mrs_b' ), 'replaces only the key' );
		}
		ok( null === Config_File::with_key( $base, 'k' ), 'leaves a file without the marker alone' );
		ok( null === Config_File::with_key( "<?php\ndefine( 'JCORE_VIESTI_KEY', getenv( 'K' ) );\nrequire 'wp-settings.php';", 'k' ), 'leaves a key from elsewhere alone' );
		ok( null === Config_File::with_key( "<?php\nif ( {\nrequire 'wp-settings.php';", 'k' ), 'leaves broken code alone' );
		break;

	case 'production':
		// A multilingual plugin puts a language in the URL.
		add_filter( 'home_url', fn( $url ) => $url . '/fi' );
		// Another plugin tries to send the mail over SMTP itself.
		add_action( 'phpmailer_init', fn( $m ) => $m->isSMTP(), 999 );
		// Mailpit may add a Bcc header of its own, so look at what we send.
		$sent = '';
		add_filter( 'http_request_args', function ( $request, $url ) use ( &$sent ) {
			if ( str_ends_with( $url, '/v1/send' ) ) {
				$sent = base64_decode( json_decode( $request['body'], true )['mime'] );
			}
			return $request;
		}, 10, 2 );
		$file = wp_tempnam( 'liite.txt' );
		file_put_contents( $file, "sisältö\n" );
		ok( wp_mail( 'Asiakas <a@x.fi>, b@x.fi', 'Tilaus ÅÄÖ', '<p>Hyvää päivää</p>', array( 'From: Kauppa <kauppa@example.com>', 'Cc: c@x.fi', 'Bcc: piilo@x.fi', 'Content-Type: text/html; charset=UTF-8' ), array( 'liite.txt' => $file ) ), 'wp_mail()' );
		$m = received( 'Tilaus ÅÄÖ' );
		ok( $m && 'kauppa@example.com' === $m['From']['Address'] && 'Kauppa' === $m['From']['Name'], 'sender', $m['From'] ?? null );
		ok( array( 'a@x.fi', 'b@x.fi' ) === array_column( $m['To'], 'Address' ) && array( 'c@x.fi' ) === array_column( $m['Cc'], 'Address' ), 'recipients' );
		ok( array( 'piilo@x.fi' ) === array_column( $m['Bcc'], 'Address' ) && '' !== $sent && ! str_contains( $sent, 'piilo@x.fi' ), 'Bcc is delivered and hidden', $sent );
		ok( str_contains( $m['HTML'], 'Hyvää päivää' ) && 'liite.txt' === ( $m['Attachments'][0]['FileName'] ?? '' ), 'HTML and attachment' );

		wp_mail( 'a@x.fi', 'Lomake', 'x', 'From: Vieras <vieras@gmail.com>' );
		$m = received( 'Lomake' );
		ok( 'wp@example.com' === $m['From']['Address'] && 'vieras@gmail.com' === $m['ReplyTo'][0]['Address'], 'form sender moves to Reply-To', $m['From'] );
		ok( 0 === Queue::stats()['count'] && null === Config::error(), 'nothing is waiting' );
		break;

	case 'outage-send':
		$failed = 0;
		add_action( 'wp_mail_failed', function () use ( &$failed ) { ++$failed; } );
		$start = microtime( true );
		foreach ( array( 1, 2, 3 ) as $n ) {
			ok( wp_mail( 'a@x.fi', "Katko $n", 'x' ), "wp_mail() $n while the router is down" );
		}
		ok( 3 === Queue::stats()['count'] && 0 === $failed, 'mail is waiting', Queue::stats() );
		ok( str_contains( Config::error()['message'], 'connect' ), 'the reason is kept', Config::error() );
		ok( (bool) wp_next_scheduled( Queue::EVENT ), 'cron is scheduled' );
		ok( microtime( true ) - $start < 5, 'pages are not slowed down' );
		break;

	case 'outage-after':
		foreach ( array( 1, 2, 3 ) as $n ) {
			ok( (bool) received( "Katko $n" ), "mail $n arrived" );
		}
		ok( ! wp_next_scheduled( Queue::EVENT ) && null === Config::error(), 'cron is gone and the error is cleared' );
		break;

	case 'revoked':
		ok( wp_mail( 'a@x.fi', 'Avain', 'x' ) && 1 === Queue::stats()['count'], 'mail waits while the key is invalid' );
		ok( 'invalid key' === Config::error()['message'], 'the reason is known', Config::error() );
		break;

	case 'refused':
		$error = null;
		add_action( 'wp_mail_failed', function ( $e ) use ( &$error ) { $error = $e->get_error_message(); } );
		ok( ! wp_mail( 'a@x.fi', 'Ei', 'x', 'From: v@gmail.com' ), 'wp_mail() fails' );
		ok( str_contains( (string) $error, 'gmail.com' ) && 0 === Queue::stats()['count'], 'with the reason, and nothing waits', $error );
		break;

	case 'staging':
		$user     = get_user_by( 'login', 'admin' );
		$customer = get_userdata( wp_insert_user( array( 'user_login' => 'asiakas', 'user_email' => 'asiakas@x.fi', 'user_pass' => 'x' ) ) );
		\Two_Factor_Email::get_instance()->generate_and_email_token( $user );
		$m = received( 'Login confirmation code' );
		ok( $m && array( 'admin@client.fi' ) === array_column( $m['To'], 'Address' ) && 'staging@our.fi' === $m['From']['Address'], 'the 2FA code arrives', $m['From'] ?? null );
		wp_mail( 'admin@client.fi', 'Seuraava', 'x' );
		ok( null === received( 'Seuraava', false ), 'the next mail to the same user is held' );
		apply_filters( 'two_factor_token_email_message', 'x', '1', $user->ID );
		wp_mail( 'muu@x.fi', 'Vaarin', 'x' );
		ok( null === received( 'Vaarin', false ), 'a label does not apply to someone else' );
		ok( true === retrieve_password( 'admin' ) && received( 'Password Reset' ), 'an editor gets a password reset' );
		$before = pit( 'messages' )['messages_count'] ?? pit( 'messages' )['total'];
		ok( true === retrieve_password( 'asiakas' ), 'a customer asks for one' );
		sleep( 2 );
		ok( $before === ( pit( 'messages' )['messages_count'] ?? pit( 'messages' )['total'] ), 'and it is held' );
		break;

	case 'copy':
		wp_mail( 'asiakas@x.fi', 'Kopiosta', 'x' );
		ok( null === received( 'Kopiosta', false ), 'mail from a copy is held' );
		break;

	case 'database-key':
		$s = Status::get();
		ok( 'database' === $s['key_storage'] && $s['connected'], 'the key is in the database', $s );
		$copies = preg_grep( '/wp-config-[A-Za-z0-9]{20}\.php$/', glob( ABSPATH . 'wp-config-*.php' ) );
		ok( ! $copies, 'no copies of wp-config.php left', $copies );
		break;

	case 'local':
		wp_mail( 'a@x.fi', 'Paikallinen', 'x' );
		ok( ! $GLOBALS['phpmailer'] instanceof \Jcore\Viesti\Mailer, 'local mail is left alone' );
		break;

	case 'multisite':
		ok( 'https://example.com/' === Config::site_url(), 'the network has one URL', Config::site_url() );
		ok( wp_mail( 'a@x.fi', 'Verkosta', 'x', 'From: a@example.com' ) && received( 'Verkosta' ), 'a subsite can send', Config::error() );
		break;

	default:
		ok( false, 'unknown test', $args[0] );
}
