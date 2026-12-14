import { createContext, useContext } from 'react';

// Radix portals render here (inside #tetherpress-root) so the scoped styles apply.
export const PortalContext = createContext( null );

export function usePortalContainer() {
	return (
		useContext( PortalContext ) ||
		document.getElementById( 'tetherpress-root' ) ||
		undefined
	);
}
