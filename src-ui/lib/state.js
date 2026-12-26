import { createContext, useContext, useState, useCallback } from 'react';
import { __ } from '@wordpress/i18n';
import { boot } from './utils';

const AppContext = createContext( null );

/**
 * Shared state: whether AI access is on, so the header and admin bar stay in step.
 * @param root0
 * @param root0.children
 */
export function AppProvider( { children } ) {
	const [ enabled, setEnabledState ] = useState( !! boot().enabled );
	const setEnabled = useCallback( ( on ) => {
		setEnabledState( !! on );
		const node = document.getElementById(
			'wp-admin-bar-cordwp-status'
		);
		if ( node ) {
			node.classList.toggle( 'cordwp-ab-on', !! on );
			node.classList.toggle( 'cordwp-ab-off', ! on );
			const label = node.querySelector( '.cordwp-ab-label' );
			if ( label ) {
				label.textContent = on
					? __( 'AI access on', 'cordwp' )
					: __( 'AI access paused', 'cordwp' );
			}
		}
	}, [] );
	return (
		<AppContext.Provider value={ { enabled, setEnabled } }>
			{ children }
		</AppContext.Provider>
	);
}

export function useApp() {
	return useContext( AppContext );
}
