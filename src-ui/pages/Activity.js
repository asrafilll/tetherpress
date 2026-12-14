import { useEffect, useMemo, useState } from 'react';
import { __, sprintf, _n } from '@wordpress/i18n';
import { ChevronRight, History, SearchX } from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { href, useRouter } from '../lib/router';
import { boot, cn, num } from '../lib/utils';
import {
	Card,
	TypeIcon,
	AppChip,
	EmptyState,
	ErrorState,
	PageHead,
	Page,
} from '../components/common';
import { Button } from '../components/ui/button';
import { SelectBox } from '../components/ui/select';
import { SearchInput } from '../components/ui/input';
import { Skeleton } from '../components/ui/skeleton';
import { notify } from '../components/ui/toast';
import { useUndo, RowAction } from '../components/undo';

const DEFAULTS = {
	app: 'all',
	type: 'all',
	range: '7d',
	search: '',
	page: '1',
};

function typeOptions() {
	return [
		{ value: 'all', label: __( 'All changes', 'tetherpress' ) },
		{ value: 'posts', label: __( 'Posts and pages', 'tetherpress' ) },
		{ value: 'settings', label: __( 'Settings', 'tetherpress' ) },
		{ value: 'undone', label: __( 'Undone', 'tetherpress' ) },
		{ value: 'failed', label: __( 'Failed', 'tetherpress' ) },
	];
}

function rangeOptions( short = false ) {
	return [
		{ value: 'today', label: __( 'Today', 'tetherpress' ) },
		{
			value: '7d',
			label: short
				? __( '7 days', 'tetherpress' )
				: __( 'Last 7 days', 'tetherpress' ),
		},
		{
			value: '30d',
			label: short
				? __( '30 days', 'tetherpress' )
				: __( 'Last 30 days', 'tetherpress' ),
		},
		{
			value: '90d',
			label: short
				? __( '90 days', 'tetherpress' )
				: __( 'Last 90 days', 'tetherpress' ),
		},
		{ value: 'all', label: __( 'All time', 'tetherpress' ) },
	];
}

/**
 * Desktop row (Lembar "Activity v2").
 * @param root0
 * @param root0.item
 * @param root0.onUndo
 */
function Row( { item, onUndo } ) {
	const muted = item.undone;
	const failed = item.kind === 'failed';
	return (
		<li className="relative flex items-center gap-3.5 px-5 py-3 transition-colors hover:bg-[#FAFAFB]">
			<TypeIcon type={ item.icon } muted={ muted } size={ 36 } />
			<div className="flex min-w-0 flex-1 flex-col gap-1">
				<a
					href={ href( `/activity/${ item.id }` ) }
					className={ cn(
						'tp-focus-inset truncate text-14 font-semibold after:absolute after:inset-0 after:content-[""]',
						muted ? 'text-ink3 line-through' : 'text-ink'
					) }
					title={ item.title }
				>
					{ item.title }
				</a>
				<p
					className={ cn(
						'truncate text-13',
						failed ? 'text-red-ink' : 'text-ink3'
					) }
					title={ item.detail }
				>
					{ item.detail }
				</p>
			</div>
			<div className="flex w-[206px] shrink-0 items-center justify-end gap-2.5">
				<AppChip app={ item.app } className="relative" />
				<span className="w-14 shrink-0 whitespace-nowrap text-right text-12 font-medium text-ink3">
					{ item.when }
				</span>
			</div>
			<div className="relative flex w-24 shrink-0 items-center justify-end">
				<RowAction item={ item } onUndo={ onUndo } failedTone="bad" />
			</div>
			<ChevronRight className="h-4 w-4 text-ink3" aria-hidden="true" />
		</li>
	);
}

/**
 * Phone row (Lembar "Activity · Mobile 390").
 * @param root0
 * @param root0.item
 * @param root0.onUndo
 */
function MobileRow( { item, onUndo } ) {
	const failed = item.kind === 'failed';
	const who = [ item.when, item.app?.name ];
	if ( failed ) {
		who.push( __( 'Failed, nothing changed', 'tetherpress' ) );
	} else if ( item.undone ) {
		who.push(
			item.undone_by
				? sprintf(
						/* translators: %s: person. */ __(
							'Undone by %s',
							'tetherpress'
						),
						item.undone_by
				  )
				: __( 'Undone', 'tetherpress' )
		);
	} else if ( item.user?.name && item.app?.key !== 'person' ) {
		who.push( item.user.name );
	}
	return (
		<li className="relative flex flex-col gap-2 border-b border-[#EDEDEF] px-4 py-3.5 last:border-b-0">
			<a
				href={ href( `/activity/${ item.id }` ) }
				className={ cn(
					'tp-focus-inset line-clamp-2 text-15 font-medium leading-[1.4] after:absolute after:inset-0 after:content-[""]',
					item.undone ? 'text-subtle' : 'text-text'
				) }
			>
				{ item.title }
			</a>
			<div className="flex items-center gap-2">
				<p
					className={ cn(
						'min-w-0 flex-1 truncate text-13',
						failed ? 'text-red-bad' : 'text-subtle'
					) }
				>
					{ who.filter( Boolean ).join( ' · ' ) }
				</p>
				{ item.kind === 'change' && ! item.undone && item.can_undo && (
					<span className="relative">
						<RowAction item={ item } onUndo={ onUndo } />
					</span>
				) }
			</div>
		</li>
	);
}

function ListSkeleton() {
	return (
		<Card
			className="py-2"
			aria-busy="true"
			aria-label={ __( 'Loading', 'tetherpress' ) }
		>
			<div className="px-5 pb-1.5 pt-3.5">
				<Skeleton className="h-3 w-24" />
			</div>
			{ Array.from( { length: 7 } ).map( ( _, i ) => (
				<div key={ i } className="flex items-center gap-3.5 px-5 py-3">
					<Skeleton className="h-9 w-9 rounded-[10px]" />
					<div className="flex flex-1 flex-col gap-2">
						<Skeleton className="h-4 w-2/5" />
						<Skeleton className="h-3 w-1/4" />
					</div>
					<Skeleton className="h-5 w-20 rounded-full max-sm:hidden" />
					<Skeleton className="h-7 w-16" />
				</div>
			) ) }
		</Card>
	);
}

export default function Activity() {
	const { query, navigate } = useRouter();
	const f = { ...DEFAULTS, ...query };
	const page = Math.max( 1, parseInt( f.page, 10 ) || 1 );
	const [ search, setSearch ] = useState( f.search );
	const [ exporting, setExporting ] = useState( false );

	const apiQuery = useMemo(
		() => ( {
			app: f.app === 'all' ? '' : f.app,
			type: f.type,
			range: f.range,
			search: f.search,
			page,
		} ),
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ f.app, f.type, f.range, f.search, page ]
	);
	const { data, error, loading, reload } = useData( '/changes', apiQuery );
	const undo = useUndo( {
		onChanged: () => reload( { quiet: true } ),
		supportsRedo: data?.supports_redo,
	} );

	const setFilter = ( patch ) => {
		const next = { ...f, ...patch, page: patch.page || '1' };
		const clean = Object.fromEntries(
			Object.entries( next ).filter(
				( [ k, v ] ) => v !== DEFAULTS[ k ] && v !== ''
			)
		);
		navigate( '/activity', clean, { replace: true } );
	};

	// Search as you type, without a request per key press.
	useEffect( () => {
		if ( search === f.search ) {
			return;
		}
		const t = setTimeout(
			() => setFilter( { search: search.trim() } ),
			300
		);
		return () => clearTimeout( t );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ search ] );

	const filtered =
		f.app !== 'all' ||
		f.type !== 'all' ||
		f.range !== DEFAULTS.range ||
		f.search !== '';
	const items = data?.items || [];
	const total = data?.total || 0;
	const perPage = data?.per_page || 25;
	const allTime = data?.all_time ?? 0;
	const appOptions = [
		{ value: 'all', label: __( 'All apps', 'tetherpress' ) },
		...( data?.apps || [] ),
	];
	if ( f.app !== 'all' && ! appOptions.some( ( o ) => o.value === f.app ) ) {
		appOptions.push( {
			value: f.app,
			label: __( 'Disconnected app', 'tetherpress' ),
		} );
	}

	// Group by day for the "TODAY · 5 changes" headings.
	const days = [];
	items.forEach( ( item ) => {
		const last = days[ days.length - 1 ];
		if ( last && last.key === item.day.key ) {
			last.items.push( item );
		} else {
			days.push( {
				key: item.day.key,
				label: item.day.label,
				items: [ item ],
			} );
		}
	} );

	const exportCsv = () => {
		setExporting( true );
		api( '/changes', { query: { ...apiQuery, format: 'csv', page: 1 } } )
			.then( ( res ) => {
				const blob = new Blob( [ res.csv ], {
					type: 'text/csv;charset=utf-8',
				} );
				const a = document.createElement( 'a' );
				a.href = URL.createObjectURL( blob );
				a.download = res.filename;
				document.body.appendChild( a );
				a.click();
				a.remove();
				setTimeout( () => URL.revokeObjectURL( a.href ), 1000 );
				notify.success(
					__(
						'Downloaded. The file has the changes that match your filters.',
						'tetherpress'
					)
				);
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) )
			.finally( () => setExporting( false ) );
	};

	const from = ( page - 1 ) * perPage + 1;
	const to = Math.min( total, page * perPage );
	const user = boot().user || {};

	let body;
	if ( loading && ! data ) {
		body = <ListSkeleton />;
	} else if ( error && ! data ) {
		body = <ErrorState message={ error } onRetry={ () => reload() } />;
	} else if ( ! items.length && ! filtered && allTime === 0 ) {
		body = (
			<EmptyState
				icon={ History }
				title={ __( 'No changes yet', 'tetherpress' ) }
				action={
					user.canConnect && (
						<Button
							variant="primary"
							onClick={ () => navigate( '/connect' ) }
						>
							{ __( 'Connect an AI app', 'tetherpress' ) }
						</Button>
					)
				}
			>
				{ __(
					'When an AI app edits a post, uploads an image or changes a setting, you’ll see it here with a button to undo it.',
					'tetherpress'
				) }
			</EmptyState>
		);
	} else if ( ! items.length ) {
		body = (
			<EmptyState
				icon={ SearchX }
				title={ __( 'Nothing matches these filters', 'tetherpress' ) }
				action={
					<Button
						variant="secondary"
						onClick={ () => {
							setSearch( '' );
							navigate( '/activity', {}, { replace: true } );
						} }
					>
						{ __( 'Clear filters', 'tetherpress' ) }
					</Button>
				}
			>
				{ __(
					'Try a different search or a longer time range.',
					'tetherpress'
				) }
			</EmptyState>
		);
	} else {
		body = (
			<>
				<Card
					className={ cn(
						'overflow-hidden transition-opacity max-sm:hidden',
						loading && 'opacity-60'
					) }
				>
					{ days.map( ( day ) => (
						<section key={ day.key } aria-label={ day.label }>
							<h2 className="flex items-center gap-2 px-5 pb-1.5 pt-3.5">
								<span className="text-11 font-bold uppercase tracking-[0.6px] text-ink3">
									{ day.label }
								</span>
								<span className="text-11 font-medium text-ink3">
									{ sprintf(
										/* translators: %s: number. */ _n(
											'%s change',
											'%s changes',
											day.items.length,
											'tetherpress'
										),
										num( day.items.length )
									) }
								</span>
							</h2>
							<ul>
								{ day.items.map( ( item ) => (
									<Row
										key={ item.id }
										item={ item }
										onUndo={ undo.ask }
									/>
								) ) }
							</ul>
						</section>
					) ) }
					<div className="h-2" />
				</Card>
				<ul
					className={ cn(
						'hidden overflow-hidden rounded-lg border border-border bg-white max-sm:block',
						loading && 'opacity-60'
					) }
				>
					{ items.map( ( item ) => (
						<MobileRow
							key={ item.id }
							item={ item }
							onUndo={ undo.ask }
						/>
					) ) }
				</ul>
				<nav
					className="flex flex-wrap items-center gap-2"
					aria-label={ __( 'Pages', 'tetherpress' ) }
				>
					<p className="flex-1 text-13 text-ink3">
						{ sprintf(
							/* translators: 1: first, 2: last, 3: total. */ __(
								'Showing %1$s–%2$s of %3$s',
								'tetherpress'
							),
							num( from ),
							num( to ),
							num( total )
						) }
					</p>
					<Button
						size="sm"
						disabled={ page <= 1 }
						onClick={ () =>
							setFilter( { page: String( page - 1 ) } )
						}
					>
						{ __( 'Previous', 'tetherpress' ) }
					</Button>
					<Button
						size="sm"
						disabled={ to >= total }
						onClick={ () =>
							setFilter( { page: String( page + 1 ) } )
						}
					>
						{ __( 'Next', 'tetherpress' ) }
					</Button>
				</nav>
			</>
		);
	}

	return (
		<Page className="max-sm:gap-3.5 max-sm:bg-[#F0F0F1]">
			<PageHead
				title={ __( 'Activity', 'tetherpress' ) }
				subtitle={
					data
						? sprintf(
								/* translators: %s: number of changes. */ _n(
									'%s change by AI apps. Open one to see exactly what changed.',
									'%s changes by AI apps. Open one to see exactly what changed.',
									allTime,
									'tetherpress'
								),
								num( allTime )
						  )
						: __(
								'Everything AI apps changed on your site.',
								'tetherpress'
						  )
				}
				className="max-sm:[&_p]:hidden"
				actions={
					<Button
						size="lg"
						onClick={ exportCsv }
						loading={ exporting }
						disabled={ ! total }
						className="max-sm:hidden"
					>
						{ __( 'Export CSV', 'tetherpress' ) }
					</Button>
				}
			/>
			<div
				className="flex flex-wrap items-center gap-2.5 max-sm:flex-nowrap max-sm:gap-2"
				role="search"
			>
				<SearchInput
					className="w-[300px] max-md:w-full max-sm:hidden"
					label={ __( 'Search changes', 'tetherpress' ) }
					placeholder={ __( 'Search changes', 'tetherpress' ) }
					value={ search }
					onChange={ ( e ) => setSearch( e.target.value ) }
				/>
				<SelectBox
					className="w-[168px] max-sm:w-auto max-sm:flex-1"
					label={ __( 'App', 'tetherpress' ) }
					value={ f.app }
					onValueChange={ ( v ) => setFilter( { app: v } ) }
					options={ appOptions }
				/>
				<SelectBox
					className="w-[168px] max-sm:hidden"
					label={ __( 'Kind of change', 'tetherpress' ) }
					value={ f.type }
					onValueChange={ ( v ) => setFilter( { type: v } ) }
					options={ typeOptions() }
				/>
				<SelectBox
					className="w-[168px] max-sm:hidden"
					label={ __( 'Time range', 'tetherpress' ) }
					value={ f.range }
					onValueChange={ ( v ) => setFilter( { range: v } ) }
					options={ rangeOptions() }
				/>
				<SelectBox
					className="hidden max-sm:flex max-sm:flex-1"
					label={ __( 'Time range', 'tetherpress' ) }
					value={ f.range }
					onValueChange={ ( v ) => setFilter( { range: v } ) }
					options={ rangeOptions( true ) }
				/>
			</div>
			{ body }
			{ undo.dialog }
		</Page>
	);
}
