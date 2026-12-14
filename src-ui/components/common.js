import { __ } from '@wordpress/i18n';
import {
	ArrowLeft,
	CircleAlert,
	FilePen,
	FilePlus,
	SlidersHorizontal,
	Plug,
	Images,
	Trash2,
	Eye,
	RotateCcw,
	Pause,
} from 'lucide-react';
import { cn } from '../lib/utils';
import { appColor, initial } from '../lib/apps';
import { href } from '../lib/router';
import { Button } from './ui/button';

export function Card( { className, as: Tag = 'div', ...props } ) {
	return (
		<Tag
			className={ cn(
				'rounded-xl border border-line bg-white shadow-card',
				className
			) }
			{ ...props }
		/>
	);
}

/**
 * Page title row: Jakarta 26/700 title, subtitle, optional actions on the right.
 * @param root0
 * @param root0.title
 * @param root0.subtitle
 * @param root0.actions
 * @param root0.className
 */
export function PageHead( { title, subtitle, actions, className } ) {
	return (
		<div className={ cn( 'flex flex-wrap items-end gap-4', className ) }>
			<div className="flex min-w-0 flex-1 flex-col gap-1">
				<h1 className="font-display text-26 font-bold text-ink max-sm:text-22">
					{ title }
				</h1>
				{ subtitle && (
					<p className="text-14 leading-[1.5] text-ink2">
						{ subtitle }
					</p>
				) }
			</div>
			{ actions && (
				<div className="flex flex-wrap items-center gap-3">
					{ actions }
				</div>
			) }
		</div>
	);
}

export function BackLink( { to, children } ) {
	return (
		<a
			href={ href( to ) }
			className="inline-flex w-fit items-center gap-1.5 text-13 font-semibold text-accent hover:text-accent-ink"
		>
			<ArrowLeft className="h-3.5 w-3.5" aria-hidden="true" />
			{ children }
		</a>
	);
}

/**
 * Small app pill: coloured dot with the first letter, then the name.
 * @param root0
 * @param root0.app
 * @param root0.label
 * @param root0.className
 */
export function AppChip( { app, label, className } ) {
	const name = label || app?.name || __( 'AI app', 'tetherpress' );
	return (
		<span
			className={ cn(
				'inline-flex max-w-[180px] items-center gap-1.5 rounded-full bg-chip py-[3px] pl-1 pr-2',
				className
			) }
			title={ name }
		>
			<span
				className="flex h-4 w-4 items-center justify-center rounded-full text-[9px] font-bold leading-none text-white"
				style={ { background: app?.color || appColor( app?.key ) } }
				aria-hidden="true"
			>
				{ initial( app?.name ) }
			</span>
			<span className="truncate text-12 font-medium text-ink2">
				{ name }
			</span>
		</span>
	);
}

export function AppLogo( { app, name, size = 44, radius = 12, className } ) {
	const color = app?.color || appColor( app?.key );
	return (
		<span
			className={ cn(
				'flex shrink-0 items-center justify-center font-display font-bold text-white',
				className
			) }
			style={ {
				width: size,
				height: size,
				borderRadius: radius,
				background: color,
				fontSize: Math.round( size * 0.41 ),
			} }
			aria-hidden="true"
		>
			{ initial( name || app?.name ) }
		</span>
	);
}

const ICONS = {
	edit: { Icon: FilePen, bg: 'bg-t-blue', fg: 'text-accent' },
	create: { Icon: FilePlus, bg: 'bg-t-green', fg: 'text-green-ink' },
	setting: {
		Icon: SlidersHorizontal,
		bg: 'bg-t-amber',
		fg: 'text-amber-ink',
	},
	plugin: { Icon: Plug, bg: 'bg-chip', fg: 'text-ink2' },
	failed: { Icon: CircleAlert, bg: 'bg-t-red', fg: 'text-red-ink' },
	media: { Icon: Images, bg: 'bg-t-violet', fg: 'text-purple-ink' },
	trash: { Icon: Trash2, bg: 'bg-chip', fg: 'text-ink3' },
	read: { Icon: Eye, bg: 'bg-chip', fg: 'text-ink2' },
	undone: { Icon: RotateCcw, bg: 'bg-chip', fg: 'text-ink3' },
	pause: { Icon: Pause, bg: 'bg-t-amber', fg: 'text-amber-ink' },
};

/**
 * Coloured square icon for a kind of change.
 * @param root0
 * @param root0.type
 * @param root0.muted
 * @param root0.size
 * @param root0.className
 */
export function TypeIcon( { type, muted = false, size = 32, className } ) {
	const spec = ICONS[ type ] || ICONS.edit;
	const { Icon } = spec;
	const radius = size >= 52 ? 14 : size >= 36 ? 10 : 9;
	const glyph = size >= 52 ? 24 : size >= 36 ? 17 : 15;
	return (
		<span
			className={ cn(
				'flex shrink-0 items-center justify-center',
				muted ? 'bg-chip text-ink3' : [ spec.bg, spec.fg ],
				className
			) }
			style={ { width: size, height: size, borderRadius: radius } }
			aria-hidden="true"
		>
			<Icon style={ { width: glyph, height: glyph } } strokeWidth={ 2 } />
		</span>
	);
}

export function EmptyState( { icon: Icon, title, children, action } ) {
	return (
		<Card className="flex flex-col items-center gap-3 px-6 py-14 text-center">
			{ Icon && (
				<Icon className="h-8 w-8 text-ink3" aria-hidden="true" />
			) }
			<h2 className="font-display text-17 font-bold text-ink">
				{ title }
			</h2>
			{ children && (
				<p className="max-w-[460px] text-14 leading-[1.5] text-ink2">
					{ children }
				</p>
			) }
			{ action && <div className="mt-1">{ action }</div> }
		</Card>
	);
}

export function ErrorState( { message, onRetry } ) {
	return (
		<Card
			className="flex flex-col items-center gap-3 px-6 py-12 text-center"
			role="alert"
		>
			<span className="flex h-10 w-10 items-center justify-center rounded-[10px] bg-t-red text-red-ink">
				<CircleAlert className="h-5 w-5" aria-hidden="true" />
			</span>
			<h2 className="font-display text-17 font-bold text-ink">
				{ __( 'This page didn’t load', 'tetherpress' ) }
			</h2>
			<p className="max-w-[460px] text-14 leading-[1.5] text-ink2">
				{ message }
			</p>
			{ onRetry && (
				<Button variant="secondary" size="sm" onClick={ onRetry }>
					{ __( 'Try again', 'tetherpress' ) }
				</Button>
			) }
		</Card>
	);
}

export function Page( { className, children } ) {
	return (
		<div
			className={ cn(
				'flex flex-col gap-[18px] px-10 py-6 max-md:px-4 max-md:py-4',
				className
			) }
		>
			{ children }
		</div>
	);
}
