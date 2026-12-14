import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { RouterProvider, useRouter, match } from './lib/router';
import { AppProvider } from './lib/state';
import { boot } from './lib/utils';
import { Header } from './components/Header';
import { PortalContext } from './components/ui/portal';
import { Toaster } from './components/ui/toast';
import { Page, ErrorState } from './components/common';
import Home from './pages/Home';
import Activity from './pages/Activity';
import ChangeDetail from './pages/ChangeDetail';
import Abilities from './pages/Abilities';
import ConnectedApps from './pages/ConnectedApps';
import Connect from './pages/Connect';
import Settings from './pages/Settings';
import Health from './pages/Health';

function NoAccess() {
	return (
		<Page>
			<ErrorState
				message={ __(
					'You don’t have permission to see this page. Ask a site administrator.',
					'tetherpress'
				) }
			/>
		</Page>
	);
}

function Routes() {
	const { path } = useRouter();
	const user = boot().user || {};
	const admin = ( el ) => ( user.isAdmin ? el : <NoAccess /> );
	let m;

	if ( path === '/' || path === '' ) {
		return <Home />;
	}
	if ( path === '/activity' ) {
		return <Activity />;
	}
	if ( ( m = match( '/activity/:id', path ) ) ) {
		return <ChangeDetail key={ m.id } id={ m.id } />;
	}
	if ( path === '/abilities' ) {
		return admin( <Abilities /> );
	}
	if ( path === '/apps' ) {
		return admin( <ConnectedApps /> );
	}
	if ( path === '/connect' ) {
		return user.canConnect ? <Connect /> : <NoAccess />;
	}
	if ( ( m = match( '/connect/:client', path ) ) ) {
		return user.canConnect ? (
			<Connect key={ m.client } client={ m.client } />
		) : (
			<NoAccess />
		);
	}
	if ( path === '/settings' ) {
		return admin( <Settings /> );
	}
	if ( ( m = match( '/settings/:tab', path ) ) ) {
		return admin( <Settings tab={ m.tab } /> );
	}
	if ( path === '/health' ) {
		return admin( <Health /> );
	}
	return (
		<Page>
			<ErrorState
				message={ __( 'This page doesn’t exist.', 'tetherpress' ) }
			/>
		</Page>
	);
}

export default function App( { root } ) {
	const [ ready, setReady ] = useState( false );
	useEffect( () => setReady( true ), [] );
	return (
		<PortalContext.Provider value={ root }>
			<AppProvider>
				<RouterProvider>
					<Header />
					<main className={ ready ? 'animate-fade-in' : '' }>
						<Routes />
					</main>
					<Toaster />
				</RouterProvider>
			</AppProvider>
		</PortalContext.Provider>
	);
}
