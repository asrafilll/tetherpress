import { useCallback, useEffect, useRef, useState } from 'react';
import { api, errorMessage } from './api';

/**
 * Loads one admin endpoint, with loading and error states and a reload function.
 * @param path
 * @param query
 */
export function useData( path, query ) {
	const [ state, setState ] = useState( {
		data: null,
		error: null,
		loading: true,
	} );
	const key = path + JSON.stringify( query || {} );
	const seq = useRef( 0 );

	const load = useCallback(
		( { quiet = false } = {} ) => {
			const id = ++seq.current;
			if ( ! quiet ) {
				setState( ( s ) => ( { ...s, loading: true, error: null } ) );
			}
			return api( path, { query } )
				.then( ( data ) => {
					if ( id === seq.current ) {
						setState( { data, error: null, loading: false } );
					}
					return data;
				} )
				.catch( ( e ) => {
					if ( id === seq.current ) {
						setState( ( s ) => ( {
							...s,
							error: errorMessage( e ),
							loading: false,
						} ) );
					}
				} );
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ key ]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	return {
		...state,
		reload: load,
		setData: ( fn ) =>
			setState( ( s ) => ( {
				...s,
				data: typeof fn === 'function' ? fn( s.data ) : fn,
			} ) ),
	};
}
