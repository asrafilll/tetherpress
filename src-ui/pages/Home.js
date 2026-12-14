import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Check, ArrowRight, History } from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { href, useRouter } from '../lib/router';
import { useApp } from '../lib/state';
import { boot, cn } from '../lib/utils';
import {
	Card,
	TypeIcon,
	AppChip,
	EmptyState,
	ErrorState,
} from '../components/common';
import { Button } from '../components/ui/button';
import { Skeleton } from '../components/ui/skeleton';
import { notify } from '../components/ui/toast';
import { useUndo, RowAction } from '../components/undo';

const TONE_ICON = { red: 'failed', amber: 'setting', blue: 'edit' };

function Todo( { todo, onAction, onDismiss, busy } ) {
	const primary =
		todo.action?.type === 'fix' || todo.action?.type === 'resume';
	return (
		<Card
			as="li"
			className="flex items-center gap-4 px-5 py-4 max-sm:flex-wrap"
		>
			<TypeIcon
				type={
					todo.icon === 'pause'
						? 'pause'
						: TONE_ICON[ todo.tone ] || todo.icon
				}
				size={ 36 }
			/>
			<div className="flex min-w-0 flex-1 flex-col gap-1">
				<h3 className="text-15 font-semibold text-ink [overflow-wrap:anywhere]">
					{ todo.title }
				</h3>
				{ todo.body && (
					<p className="text-13 leading-[1.5] text-ink2">
						{ todo.body }
					</p>
				) }
			</div>
			<div className="flex items-center gap-4 max-sm:w-full max-sm:justify-end">
				{ todo.action && (
					<Button
						size="sm"
						variant={ primary ? 'primary' : 'secondary' }
						loading={ busy }
						onClick={ () => onAction( todo ) }
						className={ primary ? 'font-semibold' : '' }
					>
						{ todo.action.label }
					</Button>
				) }
				{ todo.dismissible && (
					<button
						type="button"
						className="rounded text-13 font-medium text-ink3 hover:text-ink"
						onClick={ () => onDismiss( todo ) }
					>
						{ __( 'Dismiss', 'tetherpress' ) }
					</button>
				) }
			</div>
		</Card>
	);
}

export function LatestRow( { item, onUndo } ) {
	const muted = item.undone;
	return (
		<li className="group relative flex items-center gap-3.5 px-5 py-2.5 transition-colors hover:bg-[#FAFAFB] max-sm:flex-wrap">
			<TypeIcon type={ item.icon } muted={ muted } size={ 32 } />
			<a
				href={ href( `/activity/${ item.id }` ) }
				className={ cn(
					'tp-focus-inset min-w-0 flex-1 truncate text-14 font-medium after:absolute after:inset-0 after:content-[""]',
					muted ? 'text-ink3 line-through' : 'text-ink'
				) }
				title={ item.title }
			>
				{ item.title }
			</a>
			<AppChip app={ item.app } className="relative max-sm:hidden" />
			<span className="w-16 shrink-0 whitespace-nowrap text-right text-12 font-medium text-ink3">
				{ item.when }
			</span>
			<span className="relative flex w-[84px] shrink-0 justify-end">
				<RowAction item={ item } onUndo={ onUndo } />
			</span>
		</li>
	);
}

function HomeSkeleton() {
	return (
		<div
			className="flex flex-col gap-7"
			aria-busy="true"
			aria-label={ __( 'Loading', 'tetherpress' ) }
		>
			<Skeleton className="h-6 w-32" />
			<Card className="flex items-center gap-4 px-5 py-4">
				<Skeleton className="h-9 w-9 rounded-[10px]" />
				<div className="flex flex-1 flex-col gap-2">
					<Skeleton className="h-4 w-1/3" />
					<Skeleton className="h-3 w-2/3" />
				</div>
			</Card>
			<Skeleton className="h-6 w-40" />
			<Card className="py-1.5">
				{ Array.from( { length: 6 } ).map( ( _, i ) => (
					<div
						key={ i }
						className="flex items-center gap-3.5 px-5 py-2.5"
					>
						<Skeleton className="h-8 w-8 rounded-[9px]" />
						<Skeleton className="h-4 flex-1" />
						<Skeleton className="h-5 w-20 rounded-full" />
						<Skeleton className="h-7 w-16" />
					</div>
				) ) }
			</Card>
		</div>
	);
}

export default function Home() {
	const { data, error, loading, reload, setData } = useData( '/home' );
	const { navigate } = useRouter();
	const { setEnabled } = useApp();
	const [ busyTodo, setBusyTodo ] = useState( null );
	const undo = useUndo( {
		onChanged: () => reload( { quiet: true } ),
		supportsRedo: data?.supports_redo,
	} );

	const onAction = ( todo ) => {
		const a = todo.action;
		if ( a.type === 'link' ) {
			navigate( a.to );
			return;
		}
		setBusyTodo( todo.id );
		const req =
			a.type === 'resume'
				? api( '/settings', {
						method: 'POST',
						data: { enabled: true },
				  } ).then( () => {
						setEnabled( true );
						notify.success(
							__( 'AI access is back on.', 'tetherpress' )
						);
				  } )
				: api( `/health/fix/${ a.id }`, { method: 'POST' } ).then( () =>
						notify.success(
							__(
								'Fixed. AI apps can sign in now.',
								'tetherpress'
							)
						)
				  );
		req.then( () => reload( { quiet: true } ) )
			.catch( ( e ) => notify.error( errorMessage( e ) ) )
			.finally( () => setBusyTodo( null ) );
	};

	const onDismiss = ( todo ) => {
		setData( ( d ) => ( {
			...d,
			todos: d.todos.filter( ( t ) => t.id !== todo.id ),
		} ) );
		api( `/todos/${ todo.id }/dismiss`, { method: 'POST' } )
			.then( () =>
				notify.success( __( 'Hidden from Needs you.', 'tetherpress' ) )
			)
			.catch( ( e ) => {
				notify.error( errorMessage( e ) );
				reload( { quiet: true } );
			} );
	};

	if ( loading && ! data ) {
		return (
			<div className="px-10 py-7 max-md:px-4">
				<HomeSkeleton />
			</div>
		);
	}
	if ( error && ! data ) {
		return (
			<div className="px-10 py-7 max-md:px-4">
				<ErrorState message={ error } onRetry={ () => reload() } />
			</div>
		);
	}

	const todos = data.todos || [];
	const latest = data.latest || [];
	const user = boot().user || {};

	return (
		<div className="flex flex-col gap-7 px-10 py-7 max-md:px-4 max-md:py-5">
			<section
				className="flex flex-col gap-7"
				aria-labelledby="tp-needs-you"
			>
				<div className="flex items-center gap-2.5">
					<h2
						id="tp-needs-you"
						className="font-display text-18 font-bold text-ink"
					>
						{ __( 'Needs you', 'tetherpress' ) }
					</h2>
					{ todos.length > 0 && (
						<span
							className="rounded-full bg-t-amber px-2 py-0.5 text-12 font-bold text-amber-ink"
							aria-label={ sprintf(
								/* translators: %d: count. */ __(
									'%d things',
									'tetherpress'
								),
								todos.length
							) }
						>
							{ todos.length }
						</span>
					) }
				</div>
				{ todos.length ? (
					<ul className="flex flex-col gap-3">
						{ todos.map( ( t ) => (
							<Todo
								key={ t.id }
								todo={ t }
								onAction={ onAction }
								onDismiss={ onDismiss }
								busy={ busyTodo === t.id }
							/>
						) ) }
					</ul>
				) : (
					<Card className="flex items-center gap-3 px-5 py-[18px]">
						<span
							className="flex h-9 w-9 items-center justify-center rounded-[10px] bg-t-green text-green-ink"
							aria-hidden="true"
						>
							<Check
								className="h-[18px] w-[18px]"
								strokeWidth={ 2.25 }
							/>
						</span>
						<p className="text-14 font-medium text-ink2">
							{ __(
								'Nothing needs you right now.',
								'tetherpress'
							) }
						</p>
					</Card>
				) }
			</section>

			<section
				className="flex flex-col gap-7"
				aria-labelledby="tp-latest"
			>
				<div className="flex items-center gap-2.5">
					<h2
						id="tp-latest"
						className="flex-1 font-display text-18 font-bold text-ink"
					>
						{ __( 'Latest activity', 'tetherpress' ) }
					</h2>
					{ latest.length > 0 && (
						<a
							href={ href( '/activity' ) }
							className="inline-flex items-center gap-1 text-13 font-semibold text-accent hover:text-accent-ink"
						>
							{ __( 'See all activity', 'tetherpress' ) }
							<ArrowRight
								className="h-3.5 w-3.5"
								aria-hidden="true"
							/>
						</a>
					) }
				</div>
				{ latest.length ? (
					<Card as="ul" className="overflow-hidden py-1.5">
						{ latest.map( ( item ) => (
							<LatestRow
								key={ item.id }
								item={ item }
								onUndo={ undo.ask }
							/>
						) ) }
					</Card>
				) : (
					<div className="">
						<EmptyState
							icon={ History }
							title={ __( 'No changes yet', 'tetherpress' ) }
							action={
								user.canConnect && (
									<Button
										variant="primary"
										onClick={ () => navigate( '/connect' ) }
									>
										{ __(
											'Connect an AI app',
											'tetherpress'
										) }
									</Button>
								)
							}
						>
							{ __(
								'When an AI app edits a post, uploads an image or changes a setting, you’ll see it here with a button to undo it.',
								'tetherpress'
							) }
						</EmptyState>
					</div>
				) }
			</section>
			{ undo.dialog }
		</div>
	);
}
