import { clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';

export function cn( ...inputs ) {
	return twMerge( clsx( inputs ) );
}

const numberFormat = new Intl.NumberFormat( document.documentElement.lang || undefined );

export function num( n ) {
	return numberFormat.format( Number( n ) || 0 );
}

export function boot() {
	return window.tetherpressAdmin || { route: '/', pages: {}, site: {}, user: {}, enabled: true };
}
