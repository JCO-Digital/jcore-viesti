import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

const post = ( route, data ) =>
	apiFetch( {
		path: `/jcore-viesti/v1/${ route }`,
		method: 'POST',
		data,
	} );

function Section( { title, children } ) {
	return (
		<Card>
			<CardHeader>
				<h2>{ title }</h2>
			</CardHeader>
			<CardBody>{ children }</CardBody>
		</Card>
	);
}

function Warnings( { status } ) {
	const warnings = [];
	if ( status.local ) {
		warnings.push(
			__(
				'This is a local environment, so the plugin leaves its mail alone.',
				'jcore-viesti'
			)
		);
	}
	if ( status.connection_error ) {
		warnings.push(
			sprintf(
				/* translators: %s: error message */
				__( 'The mail router answers: %s', 'jcore-viesti' ),
				status.connection_error
			)
		);
	}
	if ( status.other_mail_plugins.length > 0 ) {
		warnings.push(
			sprintf(
				/* translators: %s: list of plugins */
				__(
					'Other mail plugins are active: %s. Deactivate them once the test mail has arrived.',
					'jcore-viesti'
				),
				status.other_mail_plugins.join( ', ' )
			)
		);
	}
	if ( status.wp_mail_replaced_by ) {
		warnings.push(
			sprintf(
				/* translators: %s: file name */
				__(
					'%s sends all mail itself. The mail router isn’t used until that plugin is deactivated.',
					'jcore-viesti'
				),
				status.wp_mail_replaced_by
			)
		);
	}
	if ( status.key_storage === 'database' ) {
		warnings.push(
			__(
				'The key is stored in the database, because wp-config.php can’t be changed. Copying the database to another site copies the key too.',
				'jcore-viesti'
			)
		);
	}
	return warnings.map( ( text ) => (
		<Notice key={ text } status="warning" isDismissible={ false }>
			{ text }
		</Notice>
	) );
}

function Connection( { status, run, busy } ) {
	const [ router, setRouter ] = useState( status.router );
	const [ code, setCode ] = useState( '' );
	const site = status.site;

	return (
		<Section title={ __( 'Connection', 'jcore-viesti' ) }>
			{ site && (
				<dl>
					<dt>{ __( 'Connected as', 'jcore-viesti' ) }</dt>
					<dd>{ `${ site.name } (${ site.environment })` }</dd>
					<dt>{ __( 'May send from', 'jcore-viesti' ) }</dt>
					<dd>{ ( site.domains || [] ).join( ', ' ) || '–' }</dd>
					<dt>{ __( 'Default sender', 'jcore-viesti' ) }</dt>
					<dd>{ site.default_from || '–' }</dd>
				</dl>
			) }
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					run( () => post( 'enrol', { router, code } ) ).then(
						( ok ) => ok && setCode( '' )
					);
				} }
			>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Router address', 'jcore-viesti' ) }
					type="url"
					value={ router }
					onChange={ setRouter }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'One-time code', 'jcore-viesti' ) }
					help={ __( 'Valid for 15 minutes.', 'jcore-viesti' ) }
					autoComplete="off"
					value={ code }
					onChange={ setCode }
				/>
				<Button
					__next40pxDefaultSize
					type="submit"
					variant={ site ? 'secondary' : 'primary' }
					disabled={ busy || ! router || ! code }
				>
					{ site
						? __( 'Replace the key', 'jcore-viesti' )
						: __( 'Connect', 'jcore-viesti' ) }
				</Button>
			</form>
		</Section>
	);
}

function Sending( { status, run, busy, setMessage } ) {
	const [ to, setTo ] = useState( '' );
	const waiting = status.queue.count;

	return (
		<Section title={ __( 'Sending', 'jcore-viesti' ) }>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __(
					'Send this site’s mail through the router',
					'jcore-viesti'
				) }
				checked={ status.enabled }
				disabled={ busy || ( ! status.enabled && ! status.connected ) }
				onChange={ ( enabled ) =>
					run( () => post( 'enabled', { enabled } ) )
				}
			/>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					run( async () => {
						const answer = await post( 'test', { to } );
						setMessage(
							answer.status === 'held'
								? __(
										'The router is holding the test mail, because this isn’t a production site.',
										'jcore-viesti'
								  )
								: __(
										'The router has the test mail. Check that it arrives.',
										'jcore-viesti'
								  )
						);
					} );
				} }
			>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Send a test mail to', 'jcore-viesti' ) }
					type="email"
					value={ to }
					onChange={ setTo }
				/>
				<Button
					__next40pxDefaultSize
					type="submit"
					variant="secondary"
					disabled={ busy || ! to || ! status.connected }
				>
					{ __( 'Send test', 'jcore-viesti' ) }
				</Button>
			</form>
			{ waiting > 0 && (
				<div>
					<p>
						{ sprintf(
							/* translators: %d: number of messages */
							_n(
								'%d message is waiting for the router.',
								'%d messages are waiting for the router.',
								waiting,
								'jcore-viesti'
							),
							waiting
						) }{ ' ' }
						{ status.last_error?.message }
					</p>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ busy }
						onClick={ () => run( () => post( 'flush' ) ) }
					>
						{ __( 'Try again now', 'jcore-viesti' ) }
					</Button>
				</div>
			) }
		</Section>
	);
}

export default function App() {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ message, setMessage ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		apiFetch( { path: '/jcore-viesti/v1/status' } )
			.then( setStatus )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	// Runs an action, shows its error and takes over the status it returns.
	const run = async ( action ) => {
		setBusy( true );
		setError( null );
		setMessage( null );
		try {
			const answer = await action();
			if ( answer ) {
				setStatus( answer );
			}
			return true;
		} catch ( e ) {
			setError( e.message );
			return false;
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="wrap jcore-viesti-admin">
			<h1>{ __( 'JCORE Viesti', 'jcore-viesti' ) }</h1>
			{ error && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }
			{ message && (
				<Notice status="success" onRemove={ () => setMessage( null ) }>
					{ message }
				</Notice>
			) }
			{ status ? (
				<>
					<Warnings status={ status } />
					<Connection status={ status } run={ run } busy={ busy } />
					<Sending
						status={ status }
						run={ run }
						busy={ busy }
						setMessage={ setMessage }
					/>
				</>
			) : (
				! error && <Spinner />
			) }
		</div>
	);
}
