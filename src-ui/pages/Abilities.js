import { useMemo, useState } from 'react';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	Eye,
	Pencil,
	Trash2,
	ChevronDown,
	ChevronUp,
	Sparkles,
	ToggleLeft,
	SearchX,
	PauseCircle,
} from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { useApp } from '../lib/state';
import { cn, num } from '../lib/utils';
import {
	Card,
	EmptyState,
	ErrorState,
	PageHead,
	Page,
} from '../components/common';
import { Button } from '../components/ui/button';
import { Switch } from '../components/ui/switch';
import { SelectBox } from '../components/ui/select';
import { SearchInput } from '../components/ui/input';
import { Skeleton } from '../components/ui/skeleton';
import { ConfirmDialog } from '../components/ui/alert-dialog';
import { notify } from '../components/ui/toast';

function Tier( { tier } ) {
	const spec = {
		read: {
			Icon: Eye,
			cls: 'bg-chip text-ink2',
			label: __( 'Reads', 'tetherpress' ),
		},
		write: {
			Icon: Pencil,
			cls: 'bg-t-blue text-accent',
			label: __( 'Changes', 'tetherpress' ),
		},
		manage: {
			Icon: Trash2,
			cls: 'bg-t-amber text-amber-ink',
			label: __( 'Deletes', 'tetherpress' ),
		},
	}[ tier ] || {
		Icon: Pencil,
		cls: 'bg-t-blue text-accent',
		label: __( 'Changes', 'tetherpress' ),
	};
	const { Icon } = spec;
	return (
		<span
			className={ cn(
				'inline-flex shrink-0 items-center gap-[5px] rounded-md px-2 py-[3px] text-12 font-semibold',
				spec.cls
			) }
		>
			<Icon className="h-3 w-3" aria-hidden="true" />
			{ spec.label }
		</span>
	);
}

function Count( { on, total } ) {
	if ( on === total ) {
		return (
			<span className="whitespace-nowrap rounded-full bg-t-green px-2.5 py-1 text-12 font-semibold text-green-ink">
				{ sprintf(
					/* translators: %s: number. */ __(
						'All %s on',
						'tetherpress'
					),
					num( total )
				) }
			</span>
		);
	}
	if ( on === 0 ) {
		return (
			<span className="whitespace-nowrap rounded-full bg-chip px-2.5 py-1 text-12 font-semibold text-ink2">
				{ sprintf(
					/* translators: %s: number. */ __(
						'All %s off',
						'tetherpress'
					),
					num( total )
				) }
			</span>
		);
	}
	return (
		<span className="whitespace-nowrap rounded-full bg-t-amber px-2.5 py-1 text-12 font-semibold text-amber-ink">
			{ sprintf(
				/* translators: 1: on, 2: total. */ __(
					'%1$s of %2$s on',
					'tetherpress'
				),
				num( on ),
				num( total )
			) }
		</span>
	);
}

function Group( {
	group,
	abilities,
	open,
	locked,
	onOpenChange,
	onToggle,
	onToggleGroup,
} ) {
	const listId = `tp-group-list-${ group.id }`;
	const Chevron = open ? ChevronUp : ChevronDown;
	const heading = (
		<>
			<span
				className="flex h-10 w-10 shrink-0 items-center justify-center rounded-[11px] font-display text-17 font-bold text-white"
				style={ { background: group.color } }
				aria-hidden="true"
			>
				{ group.letter }
			</span>
			<span className="flex min-w-0 flex-1 flex-col gap-[3px]">
				<span
					className="truncate font-display text-15 font-bold text-ink"
					title={ group.name }
				>
					{ group.name }
				</span>
				{ group.description && (
					<span className="truncate text-13 font-normal text-ink3">
						{ group.description }
					</span>
				) }
			</span>
		</>
	);
	return (
		<Card
			as="section"
			className="overflow-hidden"
			aria-labelledby={ `tp-group-${ group.id }` }
		>
			<div className="flex items-center gap-3.5 px-5 py-4 max-sm:gap-2.5 max-sm:px-4">
				<h2
					id={ `tp-group-${ group.id }` }
					className="m-0 flex min-w-0 flex-1"
				>
					{ locked ? (
						<span className="flex min-w-0 flex-1 items-center gap-3.5">
							{ heading }
						</span>
					) : (
						<button
							type="button"
							className="-m-1.5 flex min-w-0 flex-1 items-center gap-3.5 rounded-lg p-1.5 text-left hover:bg-line-soft"
							aria-expanded={ open }
							aria-controls={ listId }
							onClick={ () => onOpenChange( group.id, ! open ) }
						>
							{ heading }
							<Chevron
								className="h-4 w-4 shrink-0 text-ink3"
								aria-hidden="true"
							/>
							<span className="sr-only">
								{ open
									? __( 'Hide the list', 'tetherpress' )
									: __( 'Show the list', 'tetherpress' ) }
							</span>
						</button>
					) }
				</h2>
				{ /* Fixed width, so the open/close arrows line up from group to group. */ }
				<span className="flex w-[104px] shrink-0 justify-end max-sm:w-auto">
					<Count on={ group.on } total={ group.total } />
				</span>
				<Switch
					checked={ group.on > 0 }
					onCheckedChange={ ( v ) => onToggleGroup( group, v ) }
					aria-label={
						/* translators: %s: group or plugin name. */ sprintf(
							__( 'Everything in %s', 'tetherpress' ),
							group.name
						)
					}
				/>
			</div>
			{ open && (
				<ul
					id={ listId }
					className="pb-2 pl-[74px] pr-5 max-sm:pl-4 max-sm:pr-4"
				>
					{ abilities.map( ( a ) => (
						<li
							key={ a.name }
							className="flex items-center gap-3 border-t border-line-soft py-[11px]"
						>
							<span
								className={ cn(
									'min-w-0 flex-1 text-14 font-medium [overflow-wrap:anywhere]',
									a.enabled ? 'text-ink' : 'text-ink3'
								) }
								title={ a.description || a.name }
							>
								{ a.label }
							</span>
							<Tier tier={ a.tier } />
							<Switch
								checked={ a.enabled }
								onCheckedChange={ ( v ) => onToggle( a, v ) }
								aria-label={ a.label }
							/>
						</li>
					) ) }
				</ul>
			) }
		</Card>
	);
}

function AbilitiesSkeleton() {
	return (
		<div
			className="flex flex-col gap-[18px]"
			aria-busy="true"
			aria-label={ __( 'Loading', 'tetherpress' ) }
		>
			<Card className="flex items-center gap-6 px-5 py-4">
				<Skeleton className="h-5 w-48" />
				<Skeleton className="h-2 flex-1" />
			</Card>
			{ [ 0, 1 ].map( ( g ) => (
				<Card key={ g } className="flex flex-col gap-3 px-5 py-4">
					<div className="flex items-center gap-3.5">
						<Skeleton className="h-10 w-10 rounded-[11px]" />
						<Skeleton className="h-4 w-40" />
					</div>
					{ [ 0, 1, 2 ].map( ( i ) => (
						<Skeleton key={ i } className="ml-[74px] h-4" />
					) ) }
				</Card>
			) ) }
		</div>
	);
}

export default function Abilities() {
	const { data, error, loading, reload, setData } = useData( '/abilities' );
	const { enabled: master, setEnabled } = useApp();
	const [ search, setSearch ] = useState( '' );
	const [ plugin, setPlugin ] = useState( 'all' );
	const [ state, setState ] = useState( 'any' );
	const [ expanded, setExpanded ] = useState( {} );
	const [ confirmOff, setConfirmOff ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const q = search.trim().toLowerCase();
	// While searching or filtering by on/off, every matching group is open.
	const filtering = !! q || state !== 'any';
	const groups = useMemo( () => {
		if ( ! data ) {
			return [];
		}
		return data.groups
			.filter( ( g ) => plugin === 'all' || g.id === plugin )
			.map( ( g ) => ( {
				group: g,
				abilities: g.abilities.filter(
					( a ) =>
						( state === 'any' ||
							( state === 'on' ? a.enabled : ! a.enabled ) ) &&
						( ! q ||
							a.label.toLowerCase().includes( q ) ||
							a.description.toLowerCase().includes( q ) ||
							a.name.toLowerCase().includes( q ) ||
							g.name.toLowerCase().includes( q ) )
				),
			} ) )
			.filter( ( x ) => x.abilities.length );
	}, [ data, plugin, state, q ] );

	const save = ( body, message ) => {
		const previous = data;
		return api( '/abilities', { method: 'POST', data: body } )
			.then( ( next ) => {
				setData( next );
				if ( message ) {
					notify.success( message );
				}
			} )
			.catch( ( e ) => {
				setData( previous );
				notify.error( errorMessage( e ) );
			} );
	};

	// Switch first, then save, so the switch moves right away.
	const optimistic = ( match, value ) =>
		setData( ( d ) => {
			const groupsNext = d.groups.map( ( g ) => {
				const abilities = g.abilities.map( ( a ) =>
					match( a, g ) ? { ...a, enabled: value } : a
				);
				return {
					...g,
					abilities,
					on: abilities.filter( ( a ) => a.enabled ).length,
				};
			} );
			const on = groupsNext.reduce( ( n, g ) => n + g.on, 0 );
			return { ...d, groups: groupsNext, on };
		} );

	const toggle = ( a, value ) => {
		optimistic( ( x ) => x.name === a.name, value );
		save(
			{ name: a.name, enabled: value },
			value
				? sprintf(
						/* translators: %s: ability. */ __(
							'“%s” is on.',
							'tetherpress'
						),
						a.label
				  )
				: sprintf(
						/* translators: %s: ability. */ __(
							'“%s” is off. AI apps can’t use it now.',
							'tetherpress'
						),
						a.label
				  )
		);
	};

	const toggleGroup = ( g, value ) => {
		optimistic( ( x, grp ) => grp.id === g.id, value );
		save(
			{ group: g.id, enabled: value },
			value
				? sprintf(
						/* translators: %s: plugin. */ __(
							'Everything in %s is on.',
							'tetherpress'
						),
						g.name
				  )
				: sprintf(
						/* translators: %s: plugin. */ __(
							'Everything in %s is off. AI apps can’t use it now.',
							'tetherpress'
						),
						g.name
				  )
		);
	};

	const setAll = ( value ) => {
		setBusy( true );
		return save(
			{ all: true, enabled: value },
			value
				? __( 'Everything is on again.', 'tetherpress' )
				: __(
						'Everything is off. AI apps can still connect, but can’t do anything.',
						'tetherpress'
				  )
		).finally( () => {
			setBusy( false );
			setConfirmOff( false );
		} );
	};

	const resume = () =>
		api( '/settings', { method: 'POST', data: { enabled: true } } )
			.then( () => {
				setEnabled( true );
				notify.success( __( 'AI access is back on.', 'tetherpress' ) );
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) );

	const dismissNew = () => {
		setData( ( d ) => ( { ...d, new: [] } ) );
		api( '/abilities', { method: 'POST', data: { seen: true } } ).catch(
			( e ) => notify.error( errorMessage( e ) )
		);
	};

	const allOff = data && data.total > 0 && data.on === 0;
	const allOpen =
		groups.length > 0 && groups.every( ( g ) => expanded[ g.group.id ] );
	const head = (
		<PageHead
			title={ __( 'Abilities', 'tetherpress' ) }
			subtitle={ __(
				'What AI apps can do on your site. Everything starts on. Switch off anything you’d rather they didn’t touch.',
				'tetherpress'
			) }
			actions={
				data &&
				data.total > 0 &&
				( allOff ? (
					<Button
						size="lg"
						variant="primary"
						loading={ busy }
						onClick={ () => setAll( true ) }
					>
						{ __( 'Turn all on', 'tetherpress' ) }
					</Button>
				) : (
					<Button size="lg" onClick={ () => setConfirmOff( true ) }>
						{ __( 'Turn all off', 'tetherpress' ) }
					</Button>
				) )
			}
		/>
	);

	if ( loading && ! data ) {
		return (
			<Page>
				{ head }
				<AbilitiesSkeleton />
			</Page>
		);
	}
	if ( error && ! data ) {
		return (
			<Page>
				{ head }
				<ErrorState message={ error } onRetry={ () => reload() } />
			</Page>
		);
	}

	const total = data.total || 0;
	const pct = ( n ) => ( total ? ( n / total ) * 100 : 0 );
	const onTiers = data.groups.reduce(
		( acc, g ) => {
			g.abilities.forEach(
				( a ) =>
					a.enabled && ( acc[ a.tier ] = ( acc[ a.tier ] || 0 ) + 1 )
			);
			return acc;
		},
		{ read: 0, write: 0, manage: 0 }
	);

	return (
		<Page>
			{ head }

			{ ! master && (
				<div
					className="flex flex-wrap items-center gap-3 rounded-xl border border-amber-line bg-warn-soft px-[18px] py-3.5"
					role="status"
				>
					<PauseCircle
						className="h-[18px] w-[18px] text-warn"
						aria-hidden="true"
					/>
					<p className="flex-1 text-13 leading-[1.5] text-text">
						<strong className="font-semibold">
							{ __( 'AI access is paused.', 'tetherpress' ) }
						</strong>{ ' ' }
						{ __(
							'AI apps can’t do anything right now. These switches apply when you turn access back on.',
							'tetherpress'
						) }
					</p>
					<Button size="sm" variant="primary" onClick={ resume }>
						{ __( 'Turn back on', 'tetherpress' ) }
					</Button>
				</div>
			) }

			{ data.new?.map( ( n ) => (
				<div
					key={ n.group }
					className="flex flex-wrap items-center gap-3 rounded-xl border border-[#C5D0FA] bg-accent-soft px-[18px] py-3.5"
				>
					<Sparkles
						className="h-[18px] w-[18px] text-accent"
						aria-hidden="true"
					/>
					<div className="flex min-w-[240px] flex-1 flex-col gap-0.5">
						<h2 className="text-14 font-semibold text-text">
							{ sprintf(
								/* translators: 1: plugin, 2: number. */ _n(
									'%1$s added %2$s new thing AI apps can do',
									'%1$s added %2$s new things AI apps can do',
									n.count,
									'tetherpress'
								),
								n.name,
								num( n.count )
							) }
						</h2>
						<p className="text-13 leading-[1.5] text-muted">
							{ __(
								'They’re on, like everything else. Turn off any you’d rather AI apps didn’t use.',
								'tetherpress'
							) }
						</p>
					</div>
					<Button
						onClick={ () => {
							const ids = n.groups || [ n.group ];
							setPlugin( ids.length === 1 ? ids[ 0 ] : 'all' );
							setExpanded( ( e ) => ( {
								...e,
								...Object.fromEntries(
									ids.map( ( id ) => [ id, true ] )
								),
							} ) );
							dismissNew();
							setTimeout(
								() =>
									document
										.getElementById(
											`tp-group-${ ids[ 0 ] }`
										)
										?.scrollIntoView( {
											behavior: 'smooth',
											block: 'start',
										} ),
								50
							);
						} }
					>
						{ __( 'Review them', 'tetherpress' ) }
					</Button>
					<button
						type="button"
						className="rounded text-13 font-medium text-muted hover:text-text"
						onClick={ dismissNew }
					>
						{ __( 'Dismiss', 'tetherpress' ) }
					</button>
				</div>
			) ) }

			{ allOff ? (
				<EmptyState
					icon={ ToggleLeft }
					title={ __( 'All abilities are off', 'tetherpress' ) }
				>
					{ __(
						'AI apps can still connect, but they can’t read or change anything. Turn things back on one by one, or all at once.',
						'tetherpress'
					) }
				</EmptyState>
			) : (
				<Card className="flex flex-wrap items-center gap-x-6 gap-y-3 px-5 py-4">
					<p className="font-display text-15 font-bold text-ink">
						{ sprintf(
							/* translators: 1: on, 2: total. */ _n(
								'%1$s of %2$s ability is on',
								'%1$s of %2$s abilities are on',
								total,
								'tetherpress'
							),
							num( data.on ),
							num( total )
						) }
					</p>
					<div
						className="flex h-2 min-w-[160px] flex-1 overflow-hidden rounded bg-[#EDEEF1]"
						role="img"
						aria-label={ sprintf(
							/* translators: 1: on, 2: total. */ __(
								'%1$s of %2$s on',
								'tetherpress'
							),
							num( data.on ),
							num( total )
						) }
					>
						<span
							className="h-full bg-[#9AA1AE] transition-[width] duration-300"
							style={ { width: pct( onTiers.read ) + '%' } }
						/>
						<span
							className="h-full bg-accent transition-[width] duration-300"
							style={ { width: pct( onTiers.write ) + '%' } }
						/>
						<span
							className="h-full bg-amber-bar transition-[width] duration-300"
							style={ { width: pct( onTiers.manage ) + '%' } }
						/>
					</div>
					<ul className="flex gap-3.5">
						{ [
							[
								'#9AA1AE',
								sprintf(
									/* translators: %s: number. */ __(
										'%s read',
										'tetherpress'
									),
									num( data.tiers.read )
								),
							],
							[
								'#3858E9',
								sprintf(
									/* translators: %s: number. */ __(
										'%s change',
										'tetherpress'
									),
									num( data.tiers.write )
								),
							],
							[
								'#E0A030',
								sprintf(
									/* translators: %s: number. */ __(
										'%s delete',
										'tetherpress'
									),
									num( data.tiers.manage )
								),
							],
						].map( ( [ c, label ] ) => (
							<li
								key={ label }
								className="flex items-center gap-1.5 whitespace-nowrap text-12 font-medium text-ink2"
							>
								<span
									className="h-2 w-2 rounded-full"
									style={ { background: c } }
									aria-hidden="true"
								/>
								{ label }
							</li>
						) ) }
					</ul>
				</Card>
			) }

			<div className="flex flex-wrap items-center gap-2.5" role="search">
				<SearchInput
					className="w-[320px] max-md:w-full"
					label={ __( 'Search abilities', 'tetherpress' ) }
					placeholder={ __( 'Search abilities', 'tetherpress' ) }
					value={ search }
					onChange={ ( e ) => setSearch( e.target.value ) }
				/>
				<SelectBox
					className="w-[180px] max-sm:flex-1"
					label={ __( 'Plugin', 'tetherpress' ) }
					value={ plugin }
					onValueChange={ setPlugin }
					options={ [
						{
							value: 'all',
							label: __( 'All plugins', 'tetherpress' ),
						},
						...data.groups.map( ( g ) => ( {
							value: g.id,
							label: g.name,
						} ) ),
					] }
				/>
				<SelectBox
					className="w-[180px] max-sm:flex-1"
					label={ __( 'On or off', 'tetherpress' ) }
					value={ state }
					onValueChange={ setState }
					options={ [
						{
							value: 'any',
							label: __( 'On and off', 'tetherpress' ),
						},
						{ value: 'on', label: __( 'Only on', 'tetherpress' ) },
						{
							value: 'off',
							label: __( 'Only off', 'tetherpress' ),
						},
					] }
				/>
				{ ! filtering && groups.length > 1 && (
					<button
						type="button"
						className="ml-auto rounded px-1 py-2 text-13 font-semibold text-accent hover:text-accent-ink max-sm:ml-0"
						onClick={ () =>
							setExpanded(
								allOpen
									? {}
									: Object.fromEntries(
											groups.map( ( g ) => [
												g.group.id,
												true,
											] )
									  )
							)
						}
					>
						{ allOpen
							? __( 'Close all groups', 'tetherpress' )
							: __( 'Open all groups', 'tetherpress' ) }
					</button>
				) }
			</div>

			{ groups.length ? (
				groups.map( ( { group, abilities } ) => (
					<Group
						key={ group.id }
						group={ group }
						abilities={ abilities }
						locked={ filtering || groups.length === 1 }
						open={
							filtering ||
							groups.length === 1 ||
							!! expanded[ group.id ]
						}
						onOpenChange={ ( id, value ) =>
							setExpanded( ( e ) => ( {
								...e,
								[ id ]: value,
							} ) )
						}
						onToggle={ toggle }
						onToggleGroup={ toggleGroup }
					/>
				) )
			) : (
				<EmptyState
					icon={ SearchX }
					title={
						q
							? sprintf(
									/* translators: %s: search text. */ __(
										'Nothing matches “%s”',
										'tetherpress'
									),
									search.trim()
							  )
							: __(
									'Nothing matches these filters',
									'tetherpress'
							  )
					}
					action={
						<Button
							onClick={ () => {
								setSearch( '' );
								setPlugin( 'all' );
								setState( 'any' );
							} }
						>
							{ q
								? __( 'Clear search', 'tetherpress' )
								: __( 'Clear filters', 'tetherpress' ) }
						</Button>
					}
				>
					{ __(
						'Try one word, like “order” or “delete”.',
						'tetherpress'
					) }
				</EmptyState>
			) }

			<ConfirmDialog
				open={ confirmOff }
				onOpenChange={ setConfirmOff }
				title={ __( 'Turn everything off?', 'tetherpress' ) }
				confirmLabel={ __( 'Turn all off', 'tetherpress' ) }
				tone="danger"
				busy={ busy }
				onConfirm={ () => setAll( false ) }
			>
				{ __(
					'AI apps stay connected, but they can’t read or change anything until you turn things back on here. To stop everything for a while, you can also pause AI access in Settings.',
					'tetherpress'
				) }
			</ConfirmDialog>
		</Page>
	);
}
