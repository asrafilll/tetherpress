import { createContext, useContext } from 'react';

// Radix portals render here (inside #cordwp-root) so the scoped styles apply.
export const PortalContext = createContext( null );

export function usePortalContainer() {
	return (
		useContext( PortalContext ) ||
		document.getElementById( 'cordwp-root' ) ||
		undefined
	);
}
