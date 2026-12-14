import { useMemo, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { TriangleAlert, RotateCcw, CircleAlert, Info } from 'lucide-react';
import { useData } from '../lib/useData';
import { wordDiff } from '../lib/diff';
import { cn } from '../lib/utils';
import {
	Card,
	TypeIcon,
	AppChip,
	ErrorState,
	BackLink,
	Page,
} from '../components/common';
import { Button } from '../components/ui/button';
import { Badge } from '../components/ui/badge';
import { Skeleton } from '../components/ui/skeleton';
import { ConfirmDialog } from '../components/ui/alert-dialog';
import { useUndo, undoSentence } from '../components/undo';

function InlineDiff( { before, after } ) {
	const parts = useMemo( () => wordDiff( before, after ), [ before, after ] );
	if ( ! parts ) {
		return null;
	}
	return (
		<p className="whitespace-pre-wrap text-15 leading-[1.55] text-ink [overflow-wrap:anywhere]">
			{ parts.map( ( p, i ) => {
				if ( p.type === 'del' ) {
					return (
						<span key={ i }>
							<del className="text-diff-del decoration-diff-del">
								{ p.text }
							</del>
							{ p.gap ? ' ' : '' }
						</span>
					);
				}
				if ( p.type === 'add' ) {
					return (
						<ins
							key={ i }
							className="font-semibold text-diff-add no-underline"
						>
							{ p.text }
						</ins>
					);
				}
				return <span key={ i }>{ p.text }</span>;
			} ) }
		</p>
	);
}

function SideBySide( { fields } ) {
	return (
		<div className="flex flex-col">
			{ fields.map( ( f ) => (
				<div key={ f.key }>
					<div className="border-b border-[#EDEDEF] bg-diff-head px-5 py-2.5 text-12 font-semibold text-muted">
						{ f.label }
					</div>
					<div className="grid grid-cols-2 border-b border-[#EDEDEF] max-sm:grid-cols-1">
						<div className="flex flex-col gap-1.5 bg-diff-delbg px-5 py-3.5">
							<span className="text-12 font-medium text-subtle">
								{ __( 'Before', 'tetherpress' ) }
							</span>
							<p className="whitespace-pre-wrap text-14 leading-[1.5] text-text [overflow-wrap:anywhere]">
								{ f.before || (
									<em className="text-subtle">
										{ __( '(empty)', 'tetherpress' ) }
									</em>
								) }
							</p>
						</div>
						<div className="flex flex-col gap-1.5 bg-diff-addbg px-5 py-3.5">
							<span className="text-12 font-medium text-subtle">
								{ __( 'After', 'tetherpress' ) }
							</span>
							<p className="whitespace-pre-wrap text-14 leading-[1.5] text-text [overflow-wrap:anywhere]">
								{ f.after || (
									<em className="text-subtle">
										{ __( '(empty)', 'tetherpress' ) }
									</em>
								) }
							</p>
						</div>
					</div>
				</div>
			) ) }
		</div>
	);
}

function DiffCard( { fields } ) {
	const tooLong = fields.some(
		( f ) => wordDiff( f.before, f.after ) === null
	);
	const [ sideBySide, setSideBySide ] = useState( tooLong );
	return (
		<Card className="overflow-hidden">
			{ sideBySide ? (
				<SideBySide fields={ fields } />
			) : (
				fields.map( ( f ) => (
					<div
						key={ f.key }
						className="flex gap-6 border-b border-line px-6 py-[18px] max-sm:flex-col max-sm:gap-2"
					>
						<span className="w-[100px] shrink-0 pt-0.5 text-13 font-semibold text-ink3 [overflow-wrap:anywhere]">
							{ f.label }
						</span>
						<div className="min-w-0 flex-1">
							<InlineDiff before={ f.before } after={ f.after } />
						</div>
					</div>
				) )
			) }
			<div className="flex flex-wrap items-center gap-4 bg-[#FAFAFB] px-6 py-3">
				{ ! sideBySide && (
					<>
						<span className="flex items-center gap-1.5 text-12 font-medium text-ink3">
							<span
								className="h-2.5 w-2.5 rounded-[3px] bg-diff-del"
								aria-hidden="true"
							/>
							{ __( 'Removed', 'tetherpress' ) }
						</span>
						<span className="flex items-center gap-1.5 text-12 font-medium text-ink3">
							<span
								className="h-2.5 w-2.5 rounded-[3px] bg-diff-add"
								aria-hidden="true"
							/>
							{ __( 'Added', 'tetherpress' ) }
						</span>
					</>
				) }
				<span className="flex-1" />
				{ ! tooLong && (
					<button
						type="button"
						className="rounded text-12 font-semibold text-accent hover:text-accent-ink"
						onClick={ () => setSideBySide( ! sideBySide ) }
					>
						{ sideBySide
							? __( 'Switch to one view', 'tetherpress' )
							: __( 'Switch to side by side', 'tetherpress' ) }
					</button>
				) }
			</div>
		</Card>
	);
}

function InfoCard( { label, children } ) {
	return (
		<Card className="flex flex-1 flex-col gap-1 px-4 py-3.5 shadow-none">
			<span className="text-12 font-semibold text-ink3">{ label }</span>
			<p className="text-14 font-medium leading-[1.55] text-ink [overflow-wrap:anywhere]">
				{ children }
			</p>
		</Card>
	);
}

function Note( { icon: Icon, tone = 'neutral', children } ) {
	return (
		<Card
			className={ cn(
				'flex items-center gap-2.5 px-4 py-3 shadow-none',
				tone === 'bad' && 'border-red-line bg-red-soft'
			) }
		>
			<Icon
				className={ cn(
					'h-4 w-4',
					tone === 'bad' ? 'text-red-ink' : 'text-ink2'
				) }
				aria-hidden="true"
			/>
			<p
				className={ cn(
					'flex-1 text-13 leading-[1.5]',
					tone === 'bad' ? 'text-red-ink' : 'text-ink2'
				) }
			>
				{ children }
			</p>
		</Card>
	);
}

function DetailSkeleton() {
	return (
		<div
			className="flex flex-col gap-[18px]"
			aria-busy="true"
			aria-label={ __( 'Loading', 'tetherpress' ) }
		>
			<div className="flex items-center gap-4">
				<Skeleton className="h-[52px] w-[52px] rounded-[14px]" />
				<div className="flex flex-1 flex-col gap-2">
					<Skeleton className="h-6 w-1/3" />
					<Skeleton className="h-4 w-1/4" />
				</div>
			</div>
			<Card className="flex flex-col gap-4 p-6">
				<Skeleton className="h-4 w-1/2" />
				<Skeleton className="h-4 w-4/5" />
				<Skeleton className="h-4 w-3/5" />
			</Card>
		</div>
	);
}

export default function ChangeDetail( { id } ) {
	const { data, error, loading, reload } = useData( `/changes/${ id }` );
	const undo = useUndo( {
		onChanged: () => reload( { quiet: true } ),
		supportsRedo: data?.supports_redo,
	} );
	const [ partial, setPartial ] = useState( null );

	if ( loading && ! data ) {
		return (
			<Page>
				<BackLink to="/activity">
					{ __( 'All activity', 'tetherpress' ) }
				</BackLink>
				<DetailSkeleton />
			</Page>
		);
	}
	if ( error && ! data ) {
		return (
			<Page>
				<BackLink to="/activity">
					{ __( 'All activity', 'tetherpress' ) }
				</BackLink>
				<ErrorState message={ error } onRetry={ () => reload() } />
			</Page>
		);
	}

	const { item, fields = [], conflicts = [], tool } = data;
	const note = '';
	const app = item.app?.name || __( 'the AI app', 'tetherpress' );
	const obj = item.object;
	const isChange = item.kind === 'change';
	const conflict =
		isChange && ! item.undone && conflicts.length > 0
			? conflicts[ 0 ]
			: null;

	// Fields the other person changed, and the ones still safe to undo on their own.
	const touched = conflict
		? conflicts.flatMap( ( c ) => c.fields || [] )
		: [];
	const safe =
		conflict && touched.length
			? fields.filter( ( f ) => ! touched.includes( f.key ) )
			: [];

	let badge = <Badge tone="ok">{ __( 'Saved', 'tetherpress' ) }</Badge>;
	if ( item.kind === 'failed' ) {
		badge = <Badge tone="bad">{ __( 'Failed', 'tetherpress' ) }</Badge>;
	} else if ( item.kind === 'no_undo' ) {
		badge = <Badge>{ __( 'No undo', 'tetherpress' ) }</Badge>;
	} else if ( item.kind === 'read' ) {
		badge = <Badge>{ __( 'Read', 'tetherpress' ) }</Badge>;
	} else if ( item.undone ) {
		badge = <Badge>{ __( 'Undone', 'tetherpress' ) }</Badge>;
	}

	const savedBefore = () => {
		if ( item.icon === 'create' && obj ) {
			return sprintf(
				/* translators: %s: post type. */ __(
					'Nothing, this %s is new. Undo moves it to the trash.',
					'tetherpress'
				),
				obj.type
			);
		}
		if ( fields.length ) {
			return sprintf(
				/* translators: %s: list of fields, e.g. "title and content". */ __(
					'A copy of the old %s',
					'tetherpress'
				),
				fields
					.map( ( f ) => f.label.toLowerCase() )
					.join(
						fields.length === 2 ? __( 'and', 'tetherpress' ) : ', '
					)
			);
		}
		return __( 'A copy of everything it changed', 'tetherpress' );
	};

	const metaBits = [ item.day?.long ];
	if ( item.undone && item.undone_by ) {
		metaBits.push(
			item.undone_when
				? sprintf(
						/* translators: 1: person, 2: time. */ __(
							'Undone by %1$s at %2$s',
							'tetherpress'
						),
						item.undone_by,
						item.undone_when
				  )
				: sprintf(
						/* translators: %s: person. */ __(
							'Undone by %s',
							'tetherpress'
						),
						item.undone_by
				  )
		);
	}

	return (
		<Page>
			<BackLink to="/activity">
				{ __( 'All activity', 'tetherpress' ) }
			</BackLink>

			<div className="flex flex-wrap items-center gap-4">
				<TypeIcon
					type={ item.icon }
					muted={ item.undone }
					size={ 52 }
				/>
				<div className="flex min-w-0 flex-1 flex-col gap-2">
					<h1 className="font-display text-24 font-bold text-ink [overflow-wrap:anywhere]">
						{ item.title }
					</h1>
					<div className="flex flex-wrap items-center gap-2.5">
						<AppChip
							app={ item.app }
							label={
								item.user?.name
									? sprintf(
											/* translators: 1: app, 2: person. */ __(
												'%1$s for %2$s',
												'tetherpress'
											),
											app,
											item.user.name
									  )
									: app
							}
							className="max-w-[260px]"
						/>
						<span className="text-13 text-ink3">
							{ metaBits.filter( Boolean ).join( ' · ' ) }
						</span>
						{ badge }
					</div>
				</div>
				<div className="flex flex-wrap gap-3">
					{ obj?.view_url && (
						<Button size="lg" asChild>
							<a
								href={ obj.view_url }
								target="_blank"
								rel="noreferrer"
							>
								{
									/* translators: %s: post type. */ sprintf(
										__( 'View %s', 'tetherpress' ),
										obj.type
									)
								}
							</a>
						</Button>
					) }
					{ isChange &&
						! item.undone &&
						item.can_undo &&
						! conflict && (
							<Button
								size="lg"
								variant="primary"
								onClick={ () => undo.ask( item ) }
							>
								{ item.is_undo
									? __( 'Redo this change', 'tetherpress' )
									: __( 'Undo this change', 'tetherpress' ) }
							</Button>
						) }
				</div>
			</div>

			{ conflict && (
				<div
					className="flex flex-wrap items-center gap-3 rounded-xl border border-amber-strong bg-warn-soft px-[18px] py-3.5"
					role="alert"
				>
					<TriangleAlert
						className="h-[18px] w-[18px] text-warn"
						aria-hidden="true"
					/>
					<div className="flex min-w-[240px] flex-1 flex-col gap-0.5">
						<h2 className="text-14 font-semibold text-text">
							{
								/* translators: 1: post type, 2: app. */ sprintf(
									__(
										'Someone edited this %1$s after %2$s',
										'tetherpress'
									),
									obj?.type || __( 'item', 'tetherpress' ),
									app
								)
							}
						</h2>
						<p className="text-13 leading-[1.5] text-muted">
							{ ( conflict.by
								? conflict.field_labels?.length
									? sprintf(
											/* translators: 1: person, 2: fields, 3: time. */ __(
												'%1$s changed the %2$s at %3$s.',
												'tetherpress'
											),
											conflict.by,
											conflict.field_labels
												.join( ', ' )
												.toLowerCase(),
											conflict.at
									  )
									: sprintf(
											/* translators: 1: person, 2: time. */ __(
												'%1$s edited it at %2$s.',
												'tetherpress'
											),
											conflict.by,
											conflict.at
									  )
								: sprintf(
										/* translators: %s: time. */ __(
											'It was edited at %s.',
											'tetherpress'
										),
										conflict.at
								  ) ) +
								' ' +
								__(
									'Undoing now would also remove that edit.',
									'tetherpress'
								) +
								( safe.length
									? ' ' +
									  sprintf(
											/* translators: %s: fields. */ __(
												'You can undo only the %s, or undo everything.',
												'tetherpress'
											),
											safe
												.map( ( f ) =>
													f.label.toLowerCase()
												)
												.join( ', ' )
									  )
									: '' ) }
						</p>
					</div>
					{ safe.length > 0 && (
						<Button
							onClick={ () =>
								setPartial( {
									only: safe.map( ( f ) => f.key ),
									label: safe
										.map( ( f ) => f.label.toLowerCase() )
										.join( ', ' ),
								} )
							}
						>
							{
								/* translators: %s: fields. */ sprintf(
									__( 'Undo %s only', 'tetherpress' ),
									safe
										.map( ( f ) => f.label.toLowerCase() )
										.join( ', ' )
								)
							}
						</Button>
					) }
					<Button
						variant="primary"
						onClick={ () => setPartial( { force: true } ) }
					>
						{ __( 'Undo everything', 'tetherpress' ) }
					</Button>
				</div>
			) }

			{ item.kind === 'failed' && (
				<Note icon={ CircleAlert } tone="bad">
					{ item.detail }
				</Note>
			) }
			{ item.kind === 'no_undo' && (
				<Note icon={ Info }>
					{ __(
						'This tool comes from another plugin and doesn’t save a copy first, so it can’t be undone here.',
						'tetherpress'
					) }
				</Note>
			) }
			{ item.kind === 'read' && (
				<Note icon={ Info }>
					{ __(
						'The app only looked. Nothing on your site changed.',
						'tetherpress'
					) }
				</Note>
			) }

			{ fields.length > 0 && <DiffCard fields={ fields } /> }
			{ isChange && ! fields.length && ! item.undone && (
				<Note icon={ Info }>
					{ __(
						'The values from before and after aren’t available for this change, but it can still be undone.',
						'tetherpress'
					) }
				</Note>
			) }

			{ item.undone && (
				<Note icon={ RotateCcw }>
					{
						/* translators: %s: time. */ sprintf(
							__(
								'This is back to how it was before %s.',
								'tetherpress'
							),
							item.when
						) +
							' ' +
							( item.redo_id
								? __(
										'The undo itself is in Activity, so you can redo it from there.',
										'tetherpress'
								  )
								: '' )
					}
				</Note>
			) }

			<div className="flex gap-4 max-md:flex-col">
				<InfoCard label={ __( 'Asked by', 'tetherpress' ) }>
					{ item.user?.name
						? sprintf(
								/* translators: 1: person, 2: app. */ __(
									'%1$s, in %2$s',
									'tetherpress'
								),
								item.user.name,
								app
						  )
						: app }
				</InfoCard>
				{ note ? (
					<InfoCard
						label={
							/* translators: %s: app. */ sprintf(
								__( 'What %s said', 'tetherpress' ),
								app
							)
						}
					>
						“{ note }”
					</InfoCard>
				) : (
					<InfoCard label={ __( 'Tool used', 'tetherpress' ) }>
						{ tool }
					</InfoCard>
				) }
				{ isChange && (
					<InfoCard label={ __( 'Saved before', 'tetherpress' ) }>
						{ savedBefore() }
					</InfoCard>
				) }
			</div>

			<ConfirmDialog
				open={ !! partial }
				onOpenChange={ ( v ) => ! v && setPartial( null ) }
				title={
					partial?.only
						? sprintf(
								/* translators: %s: fields. */ __(
									'Undo only the %s?',
									'tetherpress'
								),
								partial.label
						  )
						: __( 'Undo everything?', 'tetherpress' )
				}
				confirmLabel={
					partial?.only
						? __( 'Undo change', 'tetherpress' )
						: __( 'Undo everything', 'tetherpress' )
				}
				busy={ undo.busy }
				onConfirm={ () =>
					undo
						.run( item, partial )
						.finally( () => setPartial( null ) )
				}
			>
				{ partial?.only
					? __(
							'The other edits stay as they are now.',
							'tetherpress'
					  )
					: undoSentence( item, data?.supports_redo ) +
					  ' ' +
					  __( 'The later edit is removed too.', 'tetherpress' ) }
			</ConfirmDialog>
			{ undo.dialog }
		</Page>
	);
}
