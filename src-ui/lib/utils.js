import { clsx } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';
import { __, sprintf } from '@wordpress/i18n';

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

/** "title", "title and content", "title, content and slug". */
export function listText( items ) {
	if ( items.length < 2 ) {
		return items[ 0 ] || '';
	}
	return sprintf(
		/* translators: 1: list of items separated by commas, 2: the last item. */
		__( '%1$s and %2$s', 'tetherpress' ),
		items.slice( 0, -1 ).join( ', ' ),
		items[ items.length - 1 ]
	);
}
