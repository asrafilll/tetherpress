import {
	createContext,
	useContext,
	useEffect,
	useState,
	useCallback,
} from 'react';
import { boot } from './utils';

const RouterContext = createContext( null );

function read() {
	const raw = window.location.hash.replace( /^#/, '' );
	const value = raw || boot().route || '/';
	const [ path, search = '' ] = value.split( '?' );
	return {
		path: path || '/',
		query: Object.fromEntries( new URLSearchParams( search ) ),
	};
}

export function href( path, query ) {
	const qs = query
		? new URLSearchParams(
				Object.entries( query ).filter(
					( [ , v ] ) => v !== undefined && v !== null && v !== ''
				)
		  ).toString()
		: '';
	return '#' + path + ( qs ? '?' + qs : '' );
}

/**
 * Which top-level section a path belongs to (for tabs and the WP submenu).
 * @param path
 */
export function section( path ) {
	if ( path.startsWith( '/activity' ) ) {
		return '/activity';
	}
	if ( path.startsWith( '/abilities' ) ) {
		return '/abilities';
	}
	if ( path.startsWith( '/apps' ) ) {
		return '/apps';
	}
	if ( path.startsWith( '/settings' ) ) {
		return '/settings';
	}
	if ( path.startsWith( '/connect' ) ) {
		return '/connect';
	}
	return '/';
}

/**
 * Keeps the WordPress left menu in step with the app and opens our pages without a reload.
 * @param path
 */
function syncSubmenu( path ) {
	const pages = boot().pages || {};
	const menu = document.getElementById( 'toplevel_page_tetherpress' );
	if ( ! menu ) {
		return;
	}
	const current = pages[ section( path ) ];
	menu.querySelectorAll( '.wp-submenu li' ).forEach( ( li ) => {
		const a = li.querySelector( 'a' );
		const isCurrent =
			a &&
			current &&
			new URL( a.href, window.location.href ).searchParams.get(
				'page'
			) === current;
		li.classList.toggle( 'current', !! isCurrent );
		if ( a ) {
			a.classList.toggle( 'current', !! isCurrent );
			if ( isCurrent ) {
				a.setAttribute( 'aria-current', 'page' );
			} else {
				a.removeAttribute( 'aria-current' );
			}
		}
	} );
}

export function RouterProvider( { children } ) {
	const [ route, setRoute ] = useState( read );

	useEffect( () => {
		const onChange = () => {
			setRoute( read() );
			window.scrollTo( 0, 0 );
		};
		window.addEventListener( 'hashchange', onChange );

		// Clicking our own submenu items switches route in place.
		const menu = document.getElementById( 'toplevel_page_tetherpress' );
		const routes = Object.fromEntries(
			Object.entries( boot().pages || {} ).map( ( [ r, slug ] ) => [
				slug,
				r,
			] )
		);
		const onClick = ( e ) => {
			const a = e.target.closest( 'a' );
			if (
				! a ||
				e.metaKey ||
				e.ctrlKey ||
				e.shiftKey ||
				e.button !== 0
			) {
				return;
			}
			const url = new URL( a.href, window.location.href );
			const target = routes[ url.searchParams.get( 'page' ) ];
			if ( target && url.pathname === window.location.pathname ) {
				e.preventDefault();
				window.location.hash = target;
			}
		};
		menu?.addEventListener( 'click', onClick );
		return () => {
			window.removeEventListener( 'hashchange', onChange );
			menu?.removeEventListener( 'click', onClick );
		};
	}, [] );

	useEffect( () => {
		syncSubmenu( route.path );
	}, [ route.path ] );

	const navigate = useCallback( ( path, query, { replace = false } = {} ) => {
		const next = href( path, query );
		if ( replace ) {
			window.history.replaceState( null, '', next );
			setRoute( read() );
		} else {
			window.location.hash = next.slice( 1 );
		}
	}, [] );

	return (
		<RouterContext.Provider value={ { ...route, navigate } }>
			{ children }
		</RouterContext.Provider>
	);
}

export function useRouter() {
	return useContext( RouterContext );
}

/**
 * Matches "/activity/:id" style patterns.
 * @param pattern
 * @param path
 */
export function match( pattern, path ) {
	const p = pattern.split( '/' );
	const s = path.split( '/' );
	if ( p.length !== s.length ) {
		return null;
	}
	const params = {};
	for ( let i = 0; i < p.length; i++ ) {
		if ( p[ i ].startsWith( ':' ) ) {
			params[ p[ i ].slice( 1 ) ] = decodeURIComponent( s[ i ] );
		} else if ( p[ i ] !== s[ i ] ) {
			return null;
		}
	}
	return params;
}
