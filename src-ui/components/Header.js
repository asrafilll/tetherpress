import { __ } from '@wordpress/i18n';
import { Link2 } from 'lucide-react';
import { cn, boot } from '../lib/utils';
import { href, section, useRouter } from '../lib/router';
import { useApp } from '../lib/state';

export function BrandMark( { size = 32 } ) {
	return (
		<span
			className="flex shrink-0 items-center justify-center rounded-[9px] bg-[linear-gradient(135deg,#3858E9_0%,#7B61FF_100%)]"
			style={ { width: size, height: size } }
			aria-hidden="true"
		>
			<Link2
				className="h-[18px] w-[18px] text-white"
				strokeWidth={ 2.25 }
			/>
		</span>
	);
}

export function StatusPill() {
	const { enabled } = useApp();
	return (
		<span
			className={ cn(
				'inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-13 font-semibold',
				enabled ? 'bg-t-green text-green-ink' : 'bg-t-red text-red-ink'
			) }
			role="status"
		>
			<span
				className={ cn(
					'h-2 w-2 rounded-full',
					enabled ? 'bg-green-dot' : 'bg-[#D63638]'
				) }
				aria-hidden="true"
			/>
			{ enabled
				? __( 'AI access on', 'cordwp' )
				: __( 'AI access paused', 'cordwp' ) }
		</span>
	);
}

export function Header() {
	const { path } = useRouter();
	const user = boot().user || {};
	const current = path.startsWith( '/health' ) ? '/' : section( path );
	const tabs = [
		{ to: '/', label: __( 'Home', 'cordwp' ) },
		{ to: '/activity', label: __( 'Activity', 'cordwp' ) },
		user.isAdmin && {
			to: '/abilities',
			label: __( 'Abilities', 'cordwp' ),
		},
		user.isAdmin && {
			to: '/apps',
			label: __( 'Connected apps', 'cordwp' ),
		},
		user.isAdmin && {
			to: '/settings',
			label: __( 'Settings', 'cordwp' ),
		},
	].filter( Boolean );

	return (
		<header className="flex flex-col gap-3.5 border-b border-line bg-white px-10 pt-[18px] max-md:px-4 max-sm:hidden">
			<div className="flex items-center gap-3">
				<BrandMark />
				<span className="font-display text-17 font-bold text-ink">
					{ __( 'CordWP', 'cordwp' ) }
				</span>
				<span className="flex-1" />
				<StatusPill />
			</div>
			<nav
				aria-label={ __( 'CordWP sections', 'cordwp' ) }
				className="-mb-px flex gap-7 overflow-x-auto"
			>
				{ tabs.map( ( t ) => {
					const active = current === t.to;
					return (
						<a
							key={ t.to }
							href={ href( t.to ) }
							aria-current={ active ? 'page' : undefined }
							className={ cn(
								'cordwp-focus-inset whitespace-nowrap border-b-2 pb-2.5 text-14 transition-colors',
								active
									? 'border-accent font-semibold text-ink'
									: 'border-transparent font-medium text-ink2 hover:text-ink'
							) }
						>
							{ t.label }
						</a>
					);
				} ) }
			</nav>
		</header>
	);
}
