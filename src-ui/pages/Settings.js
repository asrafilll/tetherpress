import { useRef, useState } from 'react';
import { __, sprintf, _n } from '@wordpress/i18n';
import { SlidersHorizontal, History, Puzzle, Code } from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { useRouter } from '../lib/router';
import { useApp } from '../lib/state';
import { cn, num } from '../lib/utils';
import { Card, ErrorState, PageHead, Page } from '../components/common';
import { Button } from '../components/ui/button';
import { Switch } from '../components/ui/switch';
import { Badge } from '../components/ui/badge';
import { SelectBox } from '../components/ui/select';
import { Skeleton } from '../components/ui/skeleton';
import {
	Tabs,
	TabsList,
	TabsTrigger,
	TabsContent,
} from '../components/ui/tabs';
import { ConfirmDialog } from '../components/ui/alert-dialog';
import { notify } from '../components/ui/toast';

function Section( { title, children, className } ) {
	return (
		<Card as="section" className={ cn( 'overflow-hidden', className ) }>
			{ title && (
				<h2 className="px-6 pb-1.5 pt-[18px] font-display text-15 font-bold text-ink">
					{ title }
				</h2>
			) }
			<div className="[&>*+*]:border-t [&>*+*]:border-line-soft">
				{ children }
			</div>
		</Card>
	);
}

function Row( { id, title, help, control } ) {
	return (
		<div className="flex flex-wrap items-center gap-x-6 gap-y-3 px-6 py-4">
			<div className="flex min-w-[220px] flex-1 flex-col gap-1">
				<span
					id={ `${ id }-label` }
					className="text-14 font-semibold text-ink"
				>
					{ title }
				</span>
				{ help && (
					<span
						id={ `${ id }-help` }
						className="text-13 leading-[1.5] text-ink3"
					>
						{ help }
					</span>
				) }
			</div>
			{ control }
		</div>
	);
}

function SettingSwitch( { id, checked, onChange } ) {
	return (
		<Switch
			checked={ checked }
			onCheckedChange={ onChange }
			aria-labelledby={ `${ id }-label` }
			aria-describedby={ `${ id }-help` }
		/>
	);
}

function historyLabel( days ) {
	switch ( days ) {
		case 30:
			return __( '30 days', 'tetherpress' );
		case 90:
			return __( '90 days', 'tetherpress' );
		case 180:
			return __( '6 months', 'tetherpress' );
		case 365:
			return __( '1 year', 'tetherpress' );
		default:
			return __( '10 years', 'tetherpress' );
	}
}

export default function Settings( { tab = 'general' } ) {
	const { data, error, loading, reload, setData } = useData( '/settings' );
	const { navigate } = useRouter();
	const { setEnabled } = useApp();
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const fileRef = useRef( null );

	const save = ( patch, message ) => {
		const previous = data;
		setData( ( d ) => ( { ...d, settings: { ...d.settings, ...patch } } ) );
		return api( '/settings', { method: 'POST', data: patch } )
			.then( ( next ) => {
				setData( next );
				if ( 'enabled' in patch ) {
					setEnabled( next.settings.enabled );
				}
				notify.success( message );
			} )
			.catch( ( e ) => {
				setData( previous );
				notify.error( errorMessage( e ) );
			} );
	};

	const head = (
		<PageHead
			title={ __( 'Settings', 'tetherpress' ) }
			subtitle={ __( 'Saved as you go.', 'tetherpress' ) }
		/>
	);

	if ( loading && ! data ) {
		return (
			<Page className="gap-5">
				{ head }
				<div className="flex gap-8 max-md:flex-col" aria-busy="true">
					<div className="flex w-[200px] flex-col gap-2">
						{ [ 0, 1, 2, 3 ].map( ( i ) => (
							<Skeleton key={ i } className="h-9" />
						) ) }
					</div>
					<Card className="flex flex-1 flex-col gap-4 p-6">
						<Skeleton className="h-4 w-24" />
						<Skeleton className="h-10" />
						<Skeleton className="h-10" />
					</Card>
				</div>
			</Page>
		);
	}
	if ( error && ! data ) {
		return (
			<Page className="gap-5">
				{ head }
				<ErrorState message={ error } onRetry={ () => reload() } />
			</Page>
		);
	}

	const s = data.settings;
	const tabs = [
		{
			id: 'general',
			label: __( 'General', 'tetherpress' ),
			Icon: SlidersHorizontal,
		},
		{ id: 'history', label: __( 'History', 'tetherpress' ), Icon: History },
		{
			id: 'plugins',
			label: __( 'Plugin support', 'tetherpress' ),
			Icon: Puzzle,
		},
		{ id: 'advanced', label: __( 'Advanced', 'tetherpress' ), Icon: Code },
	];
	const current = tabs.some( ( t ) => t.id === tab ) ? tab : 'general';

	const download = () =>
		api( '/settings/export' )
			.then( ( res ) => {
				const blob = new Blob( [ JSON.stringify( res, null, 2 ) ], {
					type: 'application/json',
				} );
				const a = document.createElement( 'a' );
				a.href = URL.createObjectURL( blob );
				a.download = 'tetherpress-settings.json';
				document.body.appendChild( a );
				a.click();
				a.remove();
				setTimeout( () => URL.revokeObjectURL( a.href ), 1000 );
				notify.success( __( 'Settings downloaded.', 'tetherpress' ) );
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) );

	const load = ( file ) => {
		if ( ! file ) {
			return;
		}
		file.text()
			.then( ( text ) => {
				let json;
				try {
					json = JSON.parse( text );
				} catch {
					throw {
						message: __(
							'This file isn’t a TetherPress settings file.',
							'tetherpress'
						),
					};
				}
				return api( '/settings/import', {
					method: 'POST',
					data: json,
				} );
			} )
			.then( ( next ) => {
				setData( next );
				setEnabled( next.settings.enabled );
				notify.success(
					__( 'Settings loaded from the file.', 'tetherpress' )
				);
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) )
			.finally( () => {
				if ( fileRef.current ) {
					fileRef.current.value = '';
				}
			} );
	};

	const deleteHistory = () => {
		setDeleting( true );
		api( '/settings/history/delete', { method: 'POST' } )
			.then( ( next ) => {
				setData( next );
				notify.success(
					sprintf(
						/* translators: %s: number. */ _n(
							'Deleted %s saved change.',
							'Deleted %s saved changes.',
							next.deleted,
							'tetherpress'
						),
						num( next.deleted )
					)
				);
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) )
			.finally( () => {
				setDeleting( false );
				setConfirmDelete( false );
			} );
	};

	return (
		<Page className="gap-5">
			{ head }
			<Tabs
				value={ current }
				onValueChange={ ( v ) =>
					navigate(
						v === 'general' ? '/settings' : `/settings/${ v }`,
						undefined,
						{ replace: true }
					)
				}
				orientation="vertical"
				className="flex items-start gap-8 max-md:flex-col max-md:gap-4"
			>
				<TabsList
					aria-label={ __( 'Settings sections', 'tetherpress' ) }
					className="w-[200px] shrink-0 flex-col gap-0.5 max-md:w-full max-md:flex-row max-md:overflow-x-auto"
				>
					{ tabs.map( ( { id, label, Icon } ) => (
						<TabsTrigger
							key={ id }
							value={ id }
							className="w-full max-md:w-auto"
						>
							<Icon
								className="h-4 w-4 text-ink3 group-data-[state=active]:text-accent"
								aria-hidden="true"
							/>
							{ label }
						</TabsTrigger>
					) ) }
				</TabsList>

				<div className="min-w-0 flex-1">
					<TabsContent
						value="general"
						className="flex flex-col gap-5"
					>
						<Section title={ __( 'Access', 'tetherpress' ) }>
							<Row
								id="tp-enabled"
								title={ __( 'AI access', 'tetherpress' ) }
								help={ __(
									'Pause every AI app at once. Connections stay saved.',
									'tetherpress'
								) }
								control={
									<SettingSwitch
										id="tp-enabled"
										checked={ s.enabled }
										onChange={ ( v ) =>
											save(
												{ enabled: v },
												v
													? __(
															'AI access is on.',
															'tetherpress'
													  )
													: __(
															'AI access is paused. AI apps can’t do anything until you turn it back on.',
															'tetherpress'
													  )
											)
										}
									/>
								}
							/>
							<Row
								id="tp-role"
								title={ __(
									'Who can connect AI apps',
									'tetherpress'
								) }
								help={ __(
									'An app gets the same rights as the person who connects it.',
									'tetherpress'
								) }
								control={
									<SelectBox
										className="w-[300px] max-sm:w-full"
										label={ __(
											'Who can connect AI apps',
											'tetherpress'
										) }
										value={ s.connect_role }
										onValueChange={ ( v ) =>
											save(
												{ connect_role: v },
												v === 'editor'
													? __(
															'Saved. Editors can now connect AI apps.',
															'tetherpress'
													  )
													: __(
															'Saved. Only administrators can connect AI apps now.',
															'tetherpress'
													  )
											)
										}
										options={ [
											{
												value: 'administrator',
												label: __(
													'Administrators only',
													'tetherpress'
												),
											},
											{
												value: 'editor',
												label: __(
													'Administrators and Editors',
													'tetherpress'
												),
											},
										] }
									/>
								}
							/>
						</Section>
					</TabsContent>

					<TabsContent
						value="history"
						className="flex flex-col gap-5"
					>
						<Section>
							<Row
								id="tp-days"
								title={ __(
									'Keep history for',
									'tetherpress'
								) }
								help={ sprintf(
									/* translators: %s: size like "14 MB". */ __(
										'Older changes can’t be undone after this. History uses %s now.',
										'tetherpress'
									),
									data.history.size
								) }
								control={
									<SelectBox
										className="w-[300px] max-sm:w-full"
										label={ __(
											'Keep history for',
											'tetherpress'
										) }
										value={ String( s.history_days ) }
										onValueChange={ ( v ) =>
											save(
												{ history_days: Number( v ) },
												sprintf(
													/* translators: %s: length like "90 days". */ __(
														'Saved. History is kept for %s.',
														'tetherpress'
													),
													historyLabel( Number( v ) )
												)
											)
										}
										options={ [
											30, 90, 180, 365, 3650,
										].map( ( d ) => ( {
											value: String( d ),
											label: historyLabel( d ),
										} ) ) }
									/>
								}
							/>
							<Row
								id="tp-reads"
								title={ __(
									'Show what AI apps only looked at',
									'tetherpress'
								) }
								help={ __(
									'Adds reads to Activity, like “Claude read 20 posts”. Useful for checking, but makes the list long.',
									'tetherpress'
								) }
								control={
									<SettingSwitch
										id="tp-reads"
										checked={ s.show_reads }
										onChange={ ( v ) =>
											save(
												{ show_reads: v },
												v
													? __(
															'Saved. Activity now shows reads too.',
															'tetherpress'
													  )
													: __(
															'Saved. Activity shows only changes.',
															'tetherpress'
													  )
											)
										}
									/>
								}
							/>
							<Row
								id="tp-weekly"
								title={ __(
									'Email me a weekly summary',
									'tetherpress'
								) }
								help={ __(
									'A short email to every administrator on Monday morning: what each app changed, anything that failed, and what needs you. No email in a quiet week.',
									'tetherpress'
								) }
								control={
									<SettingSwitch
										id="tp-weekly"
										checked={ s.weekly_email }
										onChange={ ( v ) =>
											save(
												{ weekly_email: v },
												v
													? __(
															'Saved. Administrators get a summary every Monday when AI apps were busy.',
															'tetherpress'
													  )
													: __(
															'Saved. No more weekly emails.',
															'tetherpress'
													  )
											)
										}
									/>
								}
							/>
						</Section>
						<Card
							as="section"
							className="flex flex-wrap items-center gap-x-6 gap-y-3 border-red-line px-6 py-[18px]"
						>
							<div className="flex min-w-[220px] flex-1 flex-col gap-1">
								<h2 className="text-14 font-semibold text-ink">
									{ __(
										'Delete all history',
										'tetherpress'
									) }
								</h2>
								<p className="text-13 leading-[1.5] text-ink3">
									{ sprintf(
										/* translators: %s: number. */ _n(
											'Removes %s saved change. Nothing on your site changes, but you can’t undo it anymore.',
											'Removes %s saved changes. Nothing on your site changes, but you can’t undo those changes anymore.',
											data.history.count,
											'tetherpress'
										),
										num( data.history.count )
									) }
								</p>
							</div>
							<Button
								variant="danger"
								disabled={ ! data.history.count }
								onClick={ () => setConfirmDelete( true ) }
							>
								{ __( 'Delete history', 'tetherpress' ) }
							</Button>
						</Card>
					</TabsContent>

					<TabsContent
						value="plugins"
						className="flex flex-col gap-5"
					>
						<p className="text-14 leading-[1.5] text-ink2">
							{ __(
								'TetherPress adds extra tools for plugins it finds on your site, so AI apps can work with them properly. They turn on by themselves.',
								'tetherpress'
							) }
						</p>
						{ data.packs.length ? (
							<Section>
								{ data.packs.map( ( p ) => (
									<div
										key={ p.id }
										className="flex items-center gap-4 px-6 py-4"
									>
										<span
											className={ cn(
												'flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-14 font-bold',
												p.plugin_active
													? 'bg-accent-soft text-accent-ink'
													: 'bg-chip text-subtle'
											) }
											aria-hidden="true"
										>
											{ (
												p.name[ 0 ] || '?'
											).toUpperCase() }
										</span>
										<div className="flex min-w-0 flex-1 flex-col gap-0.5">
											<div className="flex flex-wrap items-center gap-2">
												<span
													id={ `tp-pack-${ p.id }` }
													className={ cn(
														'text-14 font-semibold',
														p.plugin_active
															? 'text-ink'
															: 'text-subtle'
													) }
												>
													{ p.name }
												</span>
												{ p.plugin_active && (
													<Badge tone="ok">
														{ __(
															'Found on your site',
															'tetherpress'
														) }
													</Badge>
												) }
											</div>
											<span className="text-13 text-ink3">
												{ p.plugin_active
													? p.description
													: __(
															'Not installed',
															'tetherpress'
													  ) }
											</span>
										</div>
										{ p.plugin_active && (
											<Switch
												checked={ p.enabled }
												aria-labelledby={ `tp-pack-${ p.id }` }
												onCheckedChange={ ( v ) => {
													const list = v
														? s.packs_disabled.filter(
																( x ) =>
																	x !== p.id
														  )
														: [
																...s.packs_disabled,
																p.id,
														  ];
													setData( ( d ) => ( {
														...d,
														packs: d.packs.map(
															( x ) =>
																x.id === p.id
																	? {
																			...x,
																			enabled:
																				v,
																	  }
																	: x
														),
													} ) );
													save(
														{
															packs_disabled:
																list,
														},
														v
															? sprintf(
																	/* translators: %s: plugin. */ __(
																		'%s support is on.',
																		'tetherpress'
																	),
																	p.name
															  )
															: sprintf(
																	/* translators: %s: plugin. */ __(
																		'%s support is off.',
																		'tetherpress'
																	),
																	p.name
															  )
													);
												} }
											/>
										) }
									</div>
								) ) }
							</Section>
						) : (
							<Card className="flex flex-col items-center gap-2 px-6 py-12 text-center">
								<Puzzle
									className="h-8 w-8 text-ink3"
									aria-hidden="true"
								/>
								<h2 className="font-display text-17 font-bold text-ink">
									{ __(
										'No extra plugin support yet',
										'tetherpress'
									) }
								</h2>
								<p className="max-w-[460px] text-14 leading-[1.5] text-ink2">
									{ __(
										'AI apps can still use any tools your plugins add. When TetherPress has extra support for one of your plugins, it shows up here.',
										'tetherpress'
									) }
								</p>
							</Card>
						) }
					</TabsContent>

					<TabsContent
						value="advanced"
						className="flex flex-col gap-5"
					>
						<Section>
							<Row
								id="tp-link"
								title={ __(
									'Site link for AI apps',
									'tetherpress'
								) }
								help={ __(
									'Paste this into any app that supports MCP.',
									'tetherpress'
								) }
								control={
									<div className="flex min-w-0 max-w-full items-center gap-2">
										<code
											className="min-w-0 truncate rounded-md border border-border bg-[#F0F0F1] px-3 py-2 font-mono text-13 text-text"
											title={ data.mcp_url }
										>
											{ data.mcp_url }
										</code>
										<Button
											size="sm"
											onClick={ () =>
												navigator.clipboard
													?.writeText( data.mcp_url )
													.then(
														() =>
															notify.success(
																__(
																	'Link copied.',
																	'tetherpress'
																)
															),
														() =>
															notify.error(
																__(
																	'Couldn’t copy. Select the link and copy it yourself.',
																	'tetherpress'
																)
															)
													)
											}
										>
											{ __( 'Copy', 'tetherpress' ) }
										</Button>
									</div>
								}
							/>
							<Row
								id="tp-devlog"
								title={ __( 'Developer log', 'tetherpress' ) }
								help={ __(
									'Writes one line to the PHP error log for every failed call (wp-content/debug.log when WP_DEBUG_LOG is on). Turn on only when someone is fixing a problem.',
									'tetherpress'
								) }
								control={
									<SettingSwitch
										id="tp-devlog"
										checked={ s.dev_log }
										onChange={ ( v ) =>
											save(
												{ dev_log: v },
												v
													? __(
															'Developer log is on. Turn it off when you’re done.',
															'tetherpress'
													  )
													: __(
															'Developer log is off.',
															'tetherpress'
													  )
											)
										}
									/>
								}
							/>
							<Row
								id="tp-remove"
								title={ __(
									'Remove all TetherPress data when I delete the plugin',
									'tetherpress'
								) }
								help={ __(
									'History and settings are deleted with the plugin. Off means they stay, so reinstalling picks up where you left off. Sign-in connections always end when the plugin is deleted.',
									'tetherpress'
								) }
								control={
									<SettingSwitch
										id="tp-remove"
										checked={ s.remove_data }
										onChange={ ( v ) =>
											save(
												{ remove_data: v },
												v
													? __(
															'Saved. Deleting the plugin will remove all its data.',
															'tetherpress'
													  )
													: __(
															'Saved. Your data stays if you delete the plugin.',
															'tetherpress'
													  )
											)
										}
									/>
								}
							/>
							<Row
								id="tp-move"
								title={ __(
									'Move settings to another site',
									'tetherpress'
								) }
								help={ __(
									'Download your settings as a file, or load a file from another site.',
									'tetherpress'
								) }
								control={
									<div className="flex gap-2">
										<Button size="sm" onClick={ download }>
											{ __( 'Download', 'tetherpress' ) }
										</Button>
										<Button
											size="sm"
											onClick={ () =>
												fileRef.current?.click()
											}
										>
											{ __( 'Load file', 'tetherpress' ) }
										</Button>
										<input
											ref={ fileRef }
											type="file"
											accept="application/json,.json"
											className="sr-only"
											tabIndex={ -1 }
											aria-hidden="true"
											onChange={ ( e ) =>
												load( e.target.files?.[ 0 ] )
											}
										/>
									</div>
								}
							/>
						</Section>
					</TabsContent>
				</div>
			</Tabs>

			<ConfirmDialog
				open={ confirmDelete }
				onOpenChange={ setConfirmDelete }
				title={ __( 'Delete all history?', 'tetherpress' ) }
				confirmLabel={ __( 'Delete history', 'tetherpress' ) }
				tone="danger"
				busy={ deleting }
				onConfirm={ deleteHistory }
			>
				{ sprintf(
					/* translators: %s: number. */ _n(
						'This removes %s saved change. Nothing on your site changes, but you won’t be able to undo it.',
						'This removes %s saved changes. Nothing on your site changes, but you won’t be able to undo any of them.',
						data.history.count,
						'tetherpress'
					),
					num( data.history.count )
				) }
			</ConfirmDialog>
		</Page>
	);
}
