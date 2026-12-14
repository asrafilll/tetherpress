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
			'wp-admin-bar-tetherpress-status'
		);
		if ( node ) {
			node.classList.toggle( 'tp-ab-on', !! on );
			node.classList.toggle( 'tp-ab-off', ! on );
			const label = node.querySelector( '.tp-ab-label' );
			if ( label ) {
				label.textContent = on
					? __( 'AI access on', 'tetherpress' )
					: __( 'AI access paused', 'tetherpress' );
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
