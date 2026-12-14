import { useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	Check,
	ExternalLink,
	TriangleAlert,
	KeyRound,
	LifeBuoy,
	LoaderCircle,
	Plug,
	Smartphone,
} from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { href, useRouter } from '../lib/router';
import { appColor, clientInfo } from '../lib/apps';
import { boot, cn } from '../lib/utils';
import {
	Card,
	AppLogo,
	BackLink,
	ErrorState,
	PageHead,
	Page,
} from '../components/common';
import { Button } from '../components/ui/button';
import { Badge } from '../components/ui/badge';
import { Input } from '../components/ui/input';
import { Skeleton } from '../components/ui/skeleton';
import { RadioGroup, RadioCard } from '../components/ui/radio-group';
import { notify } from '../components/ui/toast';

/**
 * Upper-cases the first letter, for sentences that start with an app name ("your app" → "Your app").
 * @param {string} text Sentence.
 */
const ucfirst = ( text ) => text.charAt( 0 ).toUpperCase() + text.slice( 1 );

function copy( text, message ) {
	const done = () =>
		notify.success( message || __( 'Copied.', 'tetherpress' ) );
	if ( navigator.clipboard?.writeText ) {
		return navigator.clipboard
			.writeText( text )
			.then( done, () =>
				notify.error(
					__(
						'Couldn’t copy. Select the text and copy it yourself.',
						'tetherpress'
					)
				)
			);
	}
	const ta = document.createElement( 'textarea' );
	ta.value = text;
	document.body.appendChild( ta );
	ta.select();
	document.execCommand( 'copy' ); // eslint-disable-line @wordpress/no-unused-vars-before-return
	ta.remove();
	done();
	return Promise.resolve();
}

function Stepper( { step } ) {
	const steps = [
		__( 'Choose your app', 'tetherpress' ),
		__( 'Add your site', 'tetherpress' ),
		__( 'Allow access', 'tetherpress' ),
	];
	return (
		<ol
			className="flex flex-wrap items-center gap-3"
			aria-label={ __( 'Steps', 'tetherpress' ) }
		>
			{ steps.map( ( label, i ) => {
				const n = i + 1;
				const done = n < step;
				const current = n === step;
				return (
					<li
						key={ label }
						className="flex items-center gap-3"
						aria-current={ current ? 'step' : undefined }
					>
						{ i > 0 && (
							<span
								className="h-px w-10 bg-border max-sm:w-4"
								aria-hidden="true"
							/>
						) }
						<span
							className={ cn(
								'flex h-6 w-6 items-center justify-center rounded-full text-12 font-semibold',
								done && 'bg-green-ink text-white',
								current && 'bg-accent text-white',
								! done &&
									! current &&
									'border border-border bg-white text-subtle'
							) }
						>
							{ done ? (
								<Check
									className="h-3.5 w-3.5"
									aria-hidden="true"
								/>
							) : (
								n
							) }
						</span>
						<span
							className={ cn(
								'text-14',
								current
									? 'font-semibold text-text'
									: 'text-subtle'
							) }
						>
							{ label }
						</span>
					</li>
				);
			} ) }
		</ol>
	);
}

function ChooseApp( { clients } ) {
	const info = clientInfo();
	const { navigate } = useRouter();
	const [ choice, setChoice ] = useState( 'claude' );
	const chosen = clients.find( ( c ) => c.key === choice );
	return (
		<Page className="gap-6">
			<PageHead
				title={ __( 'Connect an AI app', 'tetherpress' ) }
				subtitle={ __(
					'Your AI app gets its own access. You can disconnect it any time.',
					'tetherpress'
				) }
			/>
			<Stepper step={ 1 } />
			<RadioGroup
				value={ choice }
				onValueChange={ setChoice }
				aria-label={ __( 'AI app', 'tetherpress' ) }
				className="grid-cols-[repeat(auto-fill,minmax(240px,1fr))]"
			>
				{ clients.map( ( c ) => (
					<RadioCard
						key={ c.key }
						value={ c.key }
						onDoubleClick={ () =>
							navigate( `/connect/${ c.key }` )
						}
					>
						<span className="flex w-full items-center">
							{ c.key === 'other' ? (
								<span
									className="flex h-9 w-9 items-center justify-center rounded-lg bg-tp-bg text-muted"
									aria-hidden="true"
								>
									<Plug className="h-[18px] w-[18px]" />
								</span>
							) : (
								<AppLogo
									app={ {
										key: c.key,
										color: appColor( c.key ),
									} }
									name={ c.name }
									size={ 36 }
									radius={ 9 }
								/>
							) }
							<span className="flex-1" />
							{ c.key === 'claude' && (
								<Badge tone="ok">
									{ __( 'Easiest', 'tetherpress' ) }
								</Badge>
							) }
						</span>
						<span className="text-15 font-semibold text-text">
							{ c.name }
						</span>
						<span className="text-13 text-muted">
							{ info[ c.key ]?.subtitle || '' }
						</span>
					</RadioCard>
				) ) }
			</RadioGroup>
			<div className="flex flex-wrap items-center gap-3">
				<p className="flex-1 text-13 text-subtle">
					{ __(
						'Not sure? Pick the app you already chat with every day.',
						'tetherpress'
					) }
				</p>
				<Button
					variant="primary"
					onClick={ () => navigate( `/connect/${ choice }` ) }
				>
					{
						/* translators: %s: app name. */ sprintf(
							__( 'Continue with %s', 'tetherpress' ),
							chosen?.name || ''
						)
					}
				</Button>
			</div>
		</Page>
	);
}

/**
 * Watches Connected apps for a new connection (or a key's first use).
 * @param root0
 * @param root0.active
 * @param root0.keyId
 */
function useWaitForConnection( { active, keyId } ) {
	const [ connected, setConnected ] = useState( null );
	const known = useRef( null );
	useEffect( () => {
		if ( ! active || connected ) {
			return;
		}
		let stop = false;
		const tick = () =>
			api( '/connections' )
				.then( ( res ) => {
					if ( stop ) {
						return;
					}
					const items = res.items || [];
					if ( keyId ) {
						const mine = items.find( ( c ) => c.id === keyId );
						if ( mine?.last_used ) {
							setConnected( mine );
						}
						return;
					}
					if ( known.current === null ) {
						known.current = new Set( items.map( ( c ) => c.id ) );
						return;
					}
					const fresh = items.find(
						( c ) => ! known.current.has( c.id )
					);
					if ( fresh ) {
						setConnected( fresh );
					}
				} )
				.catch( () => {} );
		tick();
		const t = setInterval( tick, 3000 );
		return () => {
			stop = true;
			clearInterval( t );
		};
	}, [ active, keyId, connected ] );
	return connected;
}

function Connected( { client } ) {
	const { navigate } = useRouter();
	return (
		<Card
			className="flex flex-col items-center gap-4 px-10 py-10 text-center shadow-raised"
			role="status"
		>
			<span
				className="flex h-14 w-14 items-center justify-center rounded-full bg-t-green text-green-ink"
				aria-hidden="true"
			>
				<Check className="h-7 w-7" strokeWidth={ 2.25 } />
			</span>
			<h2 className="font-display text-22 font-bold text-ink">
				{ ucfirst(
					sprintf(
						/* translators: %s: app name. */
						__( '%s is connected', 'tetherpress' ),
						client.name
					)
				) }
			</h2>
			<p className="max-w-[560px] text-14 leading-[1.5] text-ink2">
				{ sprintf(
					/* translators: %1$s: app name. */ __(
						'Try asking %1$s: “Show me my last 5 blog posts” or “Fix the typos on my About page”. Every change %1$s makes appears in Activity, with an Undo button.',
						'tetherpress'
					),
					client.name
				) }
			</p>
			<div className="flex flex-wrap justify-center gap-3">
				<Button
					variant="primary"
					onClick={ () => navigate( '/activity' ) }
				>
					{ __( 'Go to Activity', 'tetherpress' ) }
				</Button>
				<Button onClick={ () => navigate( '/connect' ) }>
					{ __( 'Connect another app', 'tetherpress' ) }
				</Button>
			</div>
		</Card>
	);
}

function ClientHead( { client } ) {
	const info = clientInfo()[ client.key ] || {};
	return (
		<div className="flex items-center gap-4">
			{ client.key === 'other' ? (
				<span
					className="flex h-[52px] w-[52px] shrink-0 items-center justify-center rounded-[14px] bg-chip text-ink2"
					aria-hidden="true"
				>
					<Plug className="h-6 w-6" />
				</span>
			) : (
				<AppLogo
					app={ { key: client.key, color: appColor( client.key ) } }
					name={ client.name }
					size={ 52 }
					radius={ 14.5 }
				/>
			) }
			<div className="flex min-w-0 flex-1 flex-col gap-1">
				<h1 className="font-display text-26 font-bold text-ink max-sm:text-22">
					{ client.key === 'other'
						? __( 'Connect another app', 'tetherpress' )
						: sprintf(
								/* translators: %s: app name. */ __(
									'Connect %s',
									'tetherpress'
								),
								client.name
						  ) }
				</h1>
				<p className="text-14 leading-[1.5] text-ink2">{ info.lead }</p>
			</div>
		</div>
	);
}

function Tips( { client } ) {
	const isAdmin = boot().user?.isAdmin;
	const host = clientInfo()[ client.key ]?.host;
	return (
		<div className="flex gap-4 max-md:flex-col">
			<Card className="flex flex-1 flex-col gap-2 p-[18px] shadow-none">
				<h2 className="flex items-center gap-2 text-14 font-semibold text-ink">
					<Smartphone
						className="h-4 w-4 text-accent"
						aria-hidden="true"
					/>
					{ __( 'On your phone?', 'tetherpress' ) }
				</h2>
				<p className="text-13 leading-[1.5] text-ink2">
					{ host
						? sprintf(
								/* translators: 1: website, 2: app name. */ __(
									'Add it once on %1$s in a browser. The %2$s app picks it up by itself.',
									'tetherpress'
								),
								host,
								client.name
						  )
						: __(
								'Add it once in a browser on your computer. The phone app picks it up by itself.',
								'tetherpress'
						  ) }
				</p>
			</Card>
			<Card className="flex flex-1 flex-col gap-2 p-[18px] shadow-none">
				<h2 className="flex items-center gap-2 text-14 font-semibold text-ink">
					<LifeBuoy
						className="h-4 w-4 text-accent"
						aria-hidden="true"
					/>
					{ __( 'Not working?', 'tetherpress' ) }
				</h2>
				<p className="text-13 leading-[1.5] text-ink2">
					{ isAdmin ? (
						<>
							<a
								href={ href( '/health' ) }
								className="font-semibold text-accent hover:underline"
							>
								{ __( 'Run the health check.', 'tetherpress' ) }
							</a>{ ' ' }
							{ __(
								'It finds host settings that block AI apps and can fix most of them.',
								'tetherpress'
							) }
						</>
					) : (
						__(
							'Ask your site administrator to run the TetherPress health check.',
							'tetherpress'
						)
					) }
				</p>
			</Card>
		</div>
	);
}

/**
 * One-click flow (Lembar "Connect · Claude v2").
 * @param root0
 * @param root0.client
 * @param root0.onUseKey
 */
function SignIn( { client, onUseKey } ) {
	const info = clientInfo()[ client.key ] || {};
	const web = /^https?:/.test( client.url );
	const oneLine =
		! client.config.includes( '\n' ) && client.config.length < 120;
	const connected = useWaitForConnection( { active: true } );
	useEffect( () => {
		if ( connected ) {
			notify.success(
				ucfirst(
					sprintf(
						/* translators: %s: app name. */ __(
							'%s is connected.',
							'tetherpress'
						),
						client.name
					)
				)
			);
		}
	}, [ connected, client.name ] );

	if ( connected ) {
		return <Connected client={ client } />;
	}
	return (
		<>
			<Card className="overflow-hidden shadow-raised" as="ol">
				<li className="flex gap-[18px] p-7 max-sm:p-5">
					<span
						className="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-accent text-13 font-bold text-white"
						aria-hidden="true"
					>
						1
					</span>
					<div className="flex min-w-0 flex-1 flex-col gap-3">
						<h2 className="font-display text-17 font-bold text-ink">
							{
								/* translators: %s: app name. */ sprintf(
									__( 'Add your site to %s', 'tetherpress' ),
									client.name
								)
							}
						</h2>
						{ client.url ? (
							<>
								<p className="text-14 leading-[1.5] text-ink2">
									{ web
										? sprintf(
												/* translators: %s: app name. */ __(
													'%s opens with your site’s name and link already filled in. Check it and press Add.',
													'tetherpress'
												),
												client.name
										  )
										: sprintf(
												/* translators: %s: app name. */ __(
													'%s opens and asks to add your site. Press Install or Add.',
													'tetherpress'
												),
												client.name
										  ) }
								</p>
								<div className="flex flex-wrap items-center gap-3">
									<Button size="xl" variant="primary" asChild>
										<a
											href={ client.url }
											{ ...( web
												? {
														target: '_blank',
														rel: 'noreferrer',
												  }
												: {} ) }
										>
											{
												/* translators: %s: app name. */ sprintf(
													__(
														'Add to %s',
														'tetherpress'
													),
													client.name
												)
											}
										</a>
									</Button>
									<span className="flex items-center gap-2 text-13 text-ink3">
										<ExternalLink
											className="h-3.5 w-3.5"
											aria-hidden="true"
										/>
										{ web && info.host
											? sprintf(
													/* translators: %s: website. */ __(
														'Opens %s in a new tab',
														'tetherpress'
													),
													info.host
											  )
											: sprintf(
													/* translators: %s: app name. */ __(
														'Opens the %s app on this computer',
														'tetherpress'
													),
													client.name
											  ) }
									</span>
								</div>
							</>
						) : (
							<ol className="flex list-decimal flex-col gap-1.5 pl-5 text-14 leading-[1.5] text-ink2">
								{ client.steps.map( ( step, i ) => (
									<li key={ i }>{ step }</li>
								) ) }
							</ol>
						) }
						{ oneLine ? (
							<div className="flex flex-wrap items-center gap-2 rounded-[10px] border border-line bg-tp-bg py-2 pl-3.5 pr-2">
								<span className="text-13 text-ink3">
									{ client.url
										? __(
												'Or paste this link yourself:',
												'tetherpress'
										  )
										: __(
												'Your site’s link:',
												'tetherpress'
										  ) }
								</span>
								<code
									className="min-w-0 flex-1 truncate font-mono text-13 text-ink"
									title={ client.config }
								>
									{ client.config }
								</code>
								<Button
									size="sm"
									onClick={ () =>
										copy(
											client.config,
											__( 'Copied.', 'tetherpress' )
										)
									}
								>
									{ __( 'Copy', 'tetherpress' ) }
								</Button>
							</div>
						) : (
							<div className="flex flex-col gap-2">
								<pre className="overflow-x-auto rounded-[10px] bg-[#1E1E1E] p-4 font-mono text-13 leading-[1.55] text-[#E0E0E0]">
									<code>{ client.config }</code>
								</pre>
								<div>
									<Button
										size="sm"
										onClick={ () =>
											copy(
												client.config,
												__(
													'Copied. Paste it where the steps say.',
													'tetherpress'
												)
											)
										}
									>
										{ __( 'Copy', 'tetherpress' ) }
									</Button>
								</div>
							</div>
						) }
					</div>
				</li>
				<li className="flex gap-[18px] border-t border-line p-7 max-sm:p-5">
					<span
						className="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-t-blue text-13 font-bold text-accent"
						aria-hidden="true"
					>
						2
					</span>
					<div className="flex min-w-0 flex-1 flex-col gap-3">
						<h2 className="font-display text-17 font-bold text-ink">
							{ __( 'Press Allow', 'tetherpress' ) }
						</h2>
						<p className="text-14 leading-[1.5] text-ink2">
							{ ucfirst(
								sprintf(
									/* translators: %s: app name. */
									__(
										'%s opens a page on your site. Check it shows your name, then press Allow. You’ll see it here right away.',
										'tetherpress'
									),
									client.name
								)
							) }
						</p>
						<span
							className="inline-flex w-fit items-center gap-2.5 rounded-full bg-t-blue px-3.5 py-2.5 text-13 font-semibold text-accent"
							role="status"
						>
							<LoaderCircle
								className="h-4 w-4 animate-spin [animation-duration:1.4s]"
								aria-hidden="true"
							/>
							{
								/* translators: %s: app name. */ sprintf(
									__( 'Waiting for %s…', 'tetherpress' ),
									client.name
								)
							}
						</span>
					</div>
				</li>
			</Card>
			<p className="text-13 text-ink2">
				{ client.key === 'other'
					? __( 'App can’t sign in?', 'tetherpress' )
					: sprintf(
							/* translators: %s: app name. */
							__( '%s can’t sign in?', 'tetherpress' ),
							client.name
					  ) }{ ' ' }
				<button
					type="button"
					className="rounded font-semibold text-accent hover:text-accent-ink hover:underline"
					onClick={ onUseKey }
				>
					{ __( 'Use an app key instead', 'tetherpress' ) }
				</button>
			</p>
			<Tips client={ client } />
		</>
	);
}

/**
 * Key flow (Lembar "Connect · Another app (manual)").
 * @param root0
 * @param root0.client
 * @param root0.username
 * @param root0.onBack
 */
function Manual( { client, username, onBack } ) {
	const [ label, setLabel ] = useState(
		client.key === 'other'
			? ''
			: sprintf(
					/* translators: %s: app name. */ __(
						'%s on my computer',
						'tetherpress'
					),
					client.name
			  )
	);
	const [ key, setKey ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	const connected = useWaitForConnection( {
		active: !! key,
		keyId: key?.id,
	} );

	useEffect( () => {
		if ( connected ) {
			notify.success(
				ucfirst(
					sprintf(
						/* translators: %s: app name. */ __(
							'%s is connected.',
							'tetherpress'
						),
						client.name
					)
				)
			);
		}
	}, [ connected, client.name ] );

	const create = ( e ) => {
		e.preventDefault();
		if ( ! label.trim() ) {
			setErr(
				__(
					'Give the key a name, like “Zed on my laptop”.',
					'tetherpress'
				)
			);
			return;
		}
		setBusy( true );
		setErr( '' );
		api( '/connections/key', {
			method: 'POST',
			data: { label: label.trim() },
		} )
			.then( ( res ) => {
				setKey( res );
				notify.success(
					__( 'Key created. Copy the settings now.', 'tetherpress' )
				);
			} )
			.catch( ( error ) => setErr( errorMessage( error ) ) )
			.finally( () => setBusy( false ) );
	};

	if ( connected ) {
		return <Connected client={ client } />;
	}

	const config = ( client.key_config || '' )
		.replace(
			'paste-your-app-key',
			key ? key.password : __( 'create a key first', 'tetherpress' )
		)
		.replace( 'your-username', key?.username || username );

	return (
		<>
			<Stepper step={ key ? 3 : 2 } />
			<Card className="flex flex-col gap-[18px] p-7 max-sm:p-5">
				<h2 className="text-15 font-semibold text-text">
					{ __( '1. Create a key for this app', 'tetherpress' ) }
				</h2>
				<form
					className="flex flex-wrap items-start gap-2"
					onSubmit={ create }
				>
					<div className="flex w-[320px] flex-col gap-1.5 max-sm:w-full">
						<label htmlFor="tp-key-name" className="sr-only">
							{ __( 'Key name', 'tetherpress' ) }
						</label>
						<Input
							id="tp-key-name"
							value={ label }
							maxLength={ 100 }
							placeholder={ __(
								'Zed editor on my laptop',
								'tetherpress'
							) }
							onChange={ ( e ) => setLabel( e.target.value ) }
							disabled={ !! key }
							aria-invalid={ !! err }
							aria-describedby={ err ? 'tp-key-err' : undefined }
						/>
						{ err && (
							<p
								id="tp-key-err"
								className="text-13 text-red-bad"
								role="alert"
							>
								{ err }
							</p>
						) }
					</div>
					<Button type="submit" loading={ busy } disabled={ !! key }>
						{ key
							? __( 'Key created', 'tetherpress' )
							: __( 'Create key', 'tetherpress' ) }
					</Button>
				</form>
				{ key && (
					<div
						className="flex items-center gap-2.5 rounded-md bg-warn-soft px-3.5 py-3"
						role="status"
					>
						<KeyRound
							className="h-4 w-4 text-warn"
							aria-hidden="true"
						/>
						<p className="text-13 font-medium text-text">
							{ __(
								'Copy it now. For your safety we show this key only once.',
								'tetherpress'
							) }
						</p>
					</div>
				) }
				<h2 className="text-15 font-semibold text-text">
					{ __(
						'2. Paste this into your app’s MCP settings',
						'tetherpress'
					) }
				</h2>
				<pre
					className={ cn(
						'overflow-x-auto rounded-md bg-[#1E1E1E] p-4 font-mono text-13 leading-[1.55] text-[#E0E0E0]',
						! key && 'opacity-80'
					) }
				>
					<code>{ config }</code>
				</pre>
				<div className="flex flex-wrap items-center gap-3">
					<Button
						variant="primary"
						disabled={ ! key }
						onClick={ () =>
							copy(
								config,
								__(
									'Settings copied. Paste them into your app.',
									'tetherpress'
								)
							)
						}
					>
						{ __( 'Copy settings', 'tetherpress' ) }
					</Button>
					<span className="text-13 text-subtle">
						{ __(
							'Needs Node.js on your computer.',
							'tetherpress'
						) }
					</span>
				</div>
				{ onBack && (
					<p className="text-13 text-ink2">
						<button
							type="button"
							className="rounded font-semibold text-accent hover:text-accent-ink hover:underline"
							onClick={ onBack }
						>
							{ client.key === 'other'
								? __(
										'Back to the sign-in link',
										'tetherpress'
								  )
								: sprintf(
										/* translators: %s: app name. */
										__(
											'Back to signing in with %s',
											'tetherpress'
										),
										client.name
								  ) }
						</button>
					</p>
				) }
				{ key && (
					<span
						className="inline-flex w-fit items-center gap-2.5 rounded-full bg-t-blue px-3.5 py-2.5 text-13 font-semibold text-accent"
						role="status"
					>
						<LoaderCircle
							className="h-4 w-4 animate-spin [animation-duration:1.4s]"
							aria-hidden="true"
						/>
						{ client.key === 'other'
							? __(
									'Waiting for the app to sign in…',
									'tetherpress'
							  )
							: sprintf(
									/* translators: %s: app name. */
									__(
										'Waiting for %s to sign in…',
										'tetherpress'
									),
									client.name
							  ) }
					</span>
				) }
			</Card>
			<Tips client={ client } />
		</>
	);
}

function ConnectSkeleton() {
	return (
		<Page className="gap-6" aria-busy="true">
			<Skeleton className="h-8 w-64" />
			<div className="grid grid-cols-[repeat(auto-fill,minmax(240px,1fr))] gap-4">
				{ Array.from( { length: 8 } ).map( ( _, i ) => (
					<Skeleton key={ i } className="h-[118px] rounded-xl" />
				) ) }
			</div>
		</Page>
	);
}

export default function Connect( { client: clientKey } ) {
	const { data, error, loading, reload } = useData( '/connect/links' );
	const [ useKey, setUseKey ] = useState( false );
	if ( loading && ! data ) {
		return <ConnectSkeleton />;
	}
	if ( error && ! data ) {
		return (
			<Page>
				<ErrorState message={ error } onRetry={ () => reload() } />
			</Page>
		);
	}
	if ( ! clientKey ) {
		return <ChooseApp clients={ data.clients } />;
	}
	const found = data.clients.find( ( c ) => c.key === clientKey );
	// "Another app" is a card label. Inside sentences it reads "your app".
	const client =
		found && found.key === 'other'
			? { ...found, name: __( 'your app', 'tetherpress' ) }
			: found;
	if ( ! client ) {
		return (
			<Page>
				<BackLink to="/connect">
					{ __( 'Choose another app', 'tetherpress' ) }
				</BackLink>
				<ErrorState
					message={ __(
						'That app isn’t in the list. Choose another one.',
						'tetherpress'
					) }
				/>
			</Page>
		);
	}
	return (
		<Page className="items-center gap-6 py-8">
			<div className="flex w-full max-w-[880px] flex-col gap-5">
				<BackLink to="/connect">
					{ __( 'Choose another app', 'tetherpress' ) }
				</BackLink>
				<ClientHead client={ client } />
				{ ! client.reachable && (
					<div
						className="flex items-start gap-3 rounded-xl border border-amber-line bg-warn-soft px-[18px] py-3.5"
						role="status"
					>
						<TriangleAlert
							className="mt-0.5 h-[18px] w-[18px] text-warn"
							aria-hidden="true"
						/>
						<p className="text-13 leading-[1.5] text-text">
							{
								/* translators: %s: app name. */ sprintf(
									__(
										'Your site is only on this computer, so %s on the web can’t reach it. Apps that run on this computer, like Cursor, VS Code or Claude Code, can.',
										'tetherpress'
									),
									client.name
								)
							}
						</p>
					</div>
				) }
				{ useKey ? (
					<Manual
						client={ client }
						username={ data.username }
						onBack={ () => setUseKey( false ) }
					/>
				) : (
					<SignIn
						client={ client }
						onUseKey={ () => setUseKey( true ) }
					/>
				) }
			</div>
		</Page>
	);
}
