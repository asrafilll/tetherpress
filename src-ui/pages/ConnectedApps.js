import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Info, PlugZap } from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { useRouter } from '../lib/router';
import { cn, num } from '../lib/utils';
import {
	Card,
	AppLogo,
	EmptyState,
	ErrorState,
	PageHead,
	Page,
} from '../components/common';
import { Button } from '../components/ui/button';
import { Skeleton } from '../components/ui/skeleton';
import { ConfirmDialog } from '../components/ui/alert-dialog';
import { notify } from '../components/ui/toast';

function Status( { conn } ) {
	if ( conn.status === 'active' ) {
		return (
			<span className="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full bg-t-green px-2.5 py-1 text-12 font-semibold text-green-ink">
				<span
					className="h-[7px] w-[7px] rounded-full bg-green-dot"
					aria-hidden="true"
				/>
				{ conn.ago }
			</span>
		);
	}
	return (
		<span
			className={ cn(
				'shrink-0 whitespace-nowrap rounded-full px-2.5 py-1 text-12 font-semibold',
				conn.status === 'stale'
					? 'bg-t-amber text-amber-ink'
					: 'bg-chip text-ink2'
			) }
		>
			{ conn.ago }
		</span>
	);
}

function AppCard( { conn, onDisconnect, onSeeChanges } ) {
	const stale = conn.status === 'stale';
	const signIn =
		conn.type === 'oauth'
			? __( 'Sign-in link', 'tetherpress' )
			: sprintf(
					/* translators: %s: key name. */ __(
						'Key “%s”',
						'tetherpress'
					),
					conn.label
			  );
	return (
		<Card
			as="li"
			className={ cn(
				'flex min-w-0 flex-col gap-4 p-5',
				stale && 'border-amber-line'
			) }
		>
			<div className="flex items-center gap-3.5">
				<AppLogo app={ conn.app } />
				<div className="flex min-w-0 flex-1 flex-col gap-[3px]">
					<h2 className="truncate font-display text-16 font-bold text-ink">
						{ conn.app.name }
					</h2>
					<p
						className="truncate text-13 text-ink3"
						title={ conn.user_name }
					>
						{ conn.user_name
							? sprintf(
									/* translators: %s: person. */ __(
										'for %s',
										'tetherpress'
									),
									conn.user_name
							  )
							: '' }
					</p>
				</div>
				<Status conn={ conn } />
			</div>
			<dl className="flex rounded-[10px] bg-tp-bg px-3.5 py-3">
				<div className="flex w-[110px] shrink-0 flex-col gap-0.5">
					<dt className="text-11 font-semibold text-ink3">
						{ __( 'Changes', 'tetherpress' ) }
					</dt>
					<dd className="m-0 text-14 font-semibold text-accent">
						{ conn.changes === null ? '—' : num( conn.changes ) }
					</dd>
				</div>
				<div className="flex min-w-0 flex-1 flex-col gap-0.5">
					<dt className="text-11 font-semibold text-ink3">
						{ __( 'Signs in with', 'tetherpress' ) }
					</dt>
					<dd
						className="m-0 truncate text-14 font-semibold text-ink"
						title={ signIn }
					>
						{ signIn }
					</dd>
				</div>
			</dl>
			<div className="flex flex-wrap items-center gap-2">
				{ stale && (
					<span className="flex items-center gap-1.5 text-12 font-medium text-amber-ink">
						<Info className="h-3.5 w-3.5" aria-hidden="true" />
						{ __( 'Not used for a while', 'tetherpress' ) }
					</span>
				) }
				<span className="flex-1" />
				<Button size="sm" onClick={ () => onSeeChanges( conn ) }>
					{ __( 'See changes', 'tetherpress' ) }
				</Button>
				<Button size="sm" onClick={ () => onDisconnect( conn ) }>
					{ __( 'Disconnect', 'tetherpress' ) }
				</Button>
			</div>
		</Card>
	);
}

export default function ConnectedApps() {
	const { data, error, loading, reload, setData } = useData( '/connections' );
	const { navigate } = useRouter();
	const [ target, setTarget ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const disconnect = () => {
		setBusy( true );
		api( `/connections/${ encodeURIComponent( target.id ) }`, {
			method: 'DELETE',
		} )
			.then( () => {
				setData( ( d ) => ( {
					...d,
					items: d.items.filter( ( c ) => c.id !== target.id ),
				} ) );
				notify.success(
					sprintf(
						/* translators: %s: app name. */ __(
							'%s is disconnected.',
							'tetherpress'
						),
						target.app.name
					)
				);
				setTarget( null );
			} )
			.catch( ( e ) => {
				notify.error( errorMessage( e ) );
				setTarget( null );
				reload( { quiet: true } );
			} )
			.finally( () => setBusy( false ) );
	};

	const head = (
		<PageHead
			title={ __( 'Connected apps', 'tetherpress' ) }
			subtitle={ __(
				'Each app works with the rights of the person who connected it.',
				'tetherpress'
			) }
			actions={
				<Button
					size="lg"
					variant="primary"
					onClick={ () => navigate( '/connect' ) }
				>
					{ __( 'Connect an AI app', 'tetherpress' ) }
				</Button>
			}
		/>
	);

	let body;
	if ( loading && ! data ) {
		body = (
			<ul
				className="grid grid-cols-2 gap-4 max-lg:grid-cols-1"
				aria-busy="true"
				aria-label={ __( 'Loading', 'tetherpress' ) }
			>
				{ [ 0, 1 ].map( ( i ) => (
					<Card as="li" key={ i } className="flex flex-col gap-4 p-5">
						<div className="flex items-center gap-3.5">
							<Skeleton className="h-11 w-11 rounded-xl" />
							<Skeleton className="h-4 w-32" />
						</div>
						<Skeleton className="h-14 rounded-[10px]" />
					</Card>
				) ) }
			</ul>
		);
	} else if ( error && ! data ) {
		body = <ErrorState message={ error } onRetry={ () => reload() } />;
	} else if ( ! data.items.length ) {
		body = (
			<EmptyState
				icon={ PlugZap }
				title={ __( 'No AI apps connected', 'tetherpress' ) }
				action={
					<Button
						variant="primary"
						onClick={ () => navigate( '/connect' ) }
					>
						{ __( 'Connect an AI app', 'tetherpress' ) }
					</Button>
				}
			>
				{ __(
					'Connect Claude, ChatGPT or another AI app so it can help you write posts, fix pages and keep your site tidy.',
					'tetherpress'
				) }
			</EmptyState>
		);
	} else {
		body = (
			<ul className="grid grid-cols-2 gap-4 max-lg:grid-cols-1">
				{ data.items.map( ( c ) => (
					<AppCard
						key={ c.id }
						conn={ c }
						onDisconnect={ setTarget }
						onSeeChanges={ ( conn ) =>
							navigate( '/activity', {
								app: conn.id,
								range: 'all',
							} )
						}
					/>
				) ) }
			</ul>
		);
	}

	return (
		<Page>
			{ head }
			{ body }
			<ConfirmDialog
				open={ !! target }
				onOpenChange={ ( v ) => ! v && setTarget( null ) }
				title={
					target
						? sprintf(
								/* translators: %s: app name. */ __(
									'Disconnect %s?',
									'tetherpress'
								),
								target.app.name
						  )
						: ''
				}
				confirmLabel={ __( 'Disconnect', 'tetherpress' ) }
				tone="danger"
				busy={ busy }
				onConfirm={ disconnect }
			>
				{ target &&
					( target.changes
						? sprintf(
								/* translators: 1: app name, 2: number of changes. */ __(
									'%1$s stops working with your site right away. The %2$s changes it made stay in Activity, and you can still undo them.',
									'tetherpress'
								),
								target.app.name,
								num( target.changes )
						  )
						: sprintf(
								/* translators: %s: app name. */ __(
									'%s stops working with your site right away. Any changes it made stay in Activity, and you can still undo them.',
									'tetherpress'
								),
								target.app.name
						  ) ) }
			</ConfirmDialog>
		</Page>
	);
}
