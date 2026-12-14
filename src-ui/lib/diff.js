/**
 * Word-level diff for the change detail page. Trims the common start and end,
 * then runs LCS on the middle. Returns null when the texts are too long to diff
 * quickly; the page then shows them side by side.
 */
const LIMIT = 1600;

// Words, spaces and punctuation are separate tokens, so "Indonesia." → "Indonesia, from…" only marks the new part.
function tokens( text ) {
	return (
		String( text ?? '' ).match(
			/\s+|[\p{L}\p{N}_'’-]+|[^\s\p{L}\p{N}]/gu
		) || []
	);
}

const words = ( list ) => list.filter( ( t ) => ! /^\s+$/.test( t ) ).length;

export function wordDiff( before, after ) {
	const a = tokens( before );
	const b = tokens( after );

	// Short values (titles, settings) read better as "old → new" than word by word.
	if (
		a.length &&
		b.length &&
		words( a ) <= 6 &&
		words( b ) <= 6 &&
		before !== after
	) {
		return [
			{ type: 'del', text: String( before ), gap: true },
			{ type: 'add', text: String( after ) },
		];
	}
	let start = 0;
	while (
		start < a.length &&
		start < b.length &&
		a[ start ] === b[ start ]
	) {
		start++;
	}
	let endA = a.length;
	let endB = b.length;
	while ( endA > start && endB > start && a[ endA - 1 ] === b[ endB - 1 ] ) {
		endA--;
		endB--;
	}
	const midA = a.slice( start, endA );
	const midB = b.slice( start, endB );
	if (
		midA.length > LIMIT ||
		midB.length > LIMIT ||
		midA.length * midB.length > 1200000
	) {
		return null;
	}

	// LCS table, row by row.
	const n = midA.length;
	const m = midB.length;
	const table = Array.from(
		{ length: n + 1 },
		() => new Uint16Array( m + 1 )
	);
	for ( let i = n - 1; i >= 0; i-- ) {
		for ( let j = m - 1; j >= 0; j-- ) {
			table[ i ][ j ] =
				midA[ i ] === midB[ j ]
					? table[ i + 1 ][ j + 1 ] + 1
					: Math.max( table[ i + 1 ][ j ], table[ i ][ j + 1 ] );
		}
	}
	const parts = [];
	const push = ( type, text ) => {
		const last = parts[ parts.length - 1 ];
		if ( last && last.type === type ) {
			last.text += text;
		} else {
			parts.push( { type, text } );
		}
	};
	if ( start ) {
		push( 'same', a.slice( 0, start ).join( '' ) );
	}
	let i = 0;
	let j = 0;
	while ( i < n && j < m ) {
		if ( midA[ i ] === midB[ j ] ) {
			push( 'same', midA[ i ] );
			i++;
			j++;
		} else if ( table[ i + 1 ][ j ] >= table[ i ][ j + 1 ] ) {
			push( 'del', midA[ i++ ] );
		} else {
			push( 'add', midB[ j++ ] );
		}
	}
	while ( i < n ) {
		push( 'del', midA[ i++ ] );
	}
	while ( j < m ) {
		push( 'add', midB[ j++ ] );
	}
	if ( endA < a.length ) {
		push( 'same', a.slice( endA ).join( '' ) );
	}

	// Whitespace between a removed and an added word reads better as one space after the removal.
	return parts.map( ( p, k ) => {
		if ( p.type !== 'same' && /^\s+$/.test( p.text ) ) {
			return { type: 'same', text: p.text };
		}
		if ( p.type === 'del' && parts[ k + 1 ]?.type === 'add' ) {
			return { ...p, gap: true };
		}
		return p;
	} );
}
