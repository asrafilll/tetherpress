import { createRoot } from 'react-dom/client';
import App from './App';
import './styles.css';

function mount() {
	const root = document.getElementById( 'tetherpress-root' );
	if ( ! root ) {
		return;
	}
	root.textContent = '';
	createRoot( root ).render( <App root={ root } /> );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
