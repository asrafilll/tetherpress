import { clsx } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// Teach tailwind-merge our numeric font sizes, so "text-13 text-ink3" keeps both.
const twMerge = extendTailwindMerge( {
	extend: {
		classGroups: {
			'font-size': [
				{
					text: [
						'11',
						'12',
						'13',
						'14',
						'15',
						'16',
						'17',
						'18',
						'20',
						'22',
						'24',
						'26',
					],
				},
			],
		},
	},
} );

export function cn( ...inputs ) {
	return twMerge( clsx( inputs ) );
}

const numberFormat = new Intl.NumberFormat(
	document.documentElement.lang || undefined
);

export function num( n ) {
	return numberFormat.format( Number( n ) || 0 );
}

export function boot() {
	return (
		window.tetherpressAdmin || {
			route: '/',
			pages: {},
			site: {},
			user: {},
			enabled: true,
		}
	);
}
