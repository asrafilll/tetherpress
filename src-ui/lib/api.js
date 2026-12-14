import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const BASE = '/tetherpress/v1/admin';

/**
 * Calls the TetherPress admin REST API. apiFetch adds the REST nonce, so only
 * signed-in people in wp-admin can use it.
 * @param path
 * @param root0
 * @param root0.method
 * @param root0.data
 * @param root0.query
 */
export function api( path, { method = 'GET', data, query } = {} ) {
	let url = BASE + path;
	if ( query ) {
		const params = new URLSearchParams();
		Object.entries( query ).forEach( ( [ k, v ] ) => {
			if ( v !== undefined && v !== null && v !== '' ) {
				params.set( k, String( v ) );
			}
		} );
		const qs = params.toString();
		if ( qs ) {
			url += ( url.includes( '?' ) ? '&' : '?' ) + qs;
		}
	}
	return apiFetch( { path: url, method, data } );
}

/**
 * A sentence people can read, whatever went wrong.
 * @param error
 */
export function errorMessage( error ) {
	if ( ! error ) {
		return __( 'Something went wrong. Please try again.', 'tetherpress' );
	}
	if ( error.code === 'fetch_error' || error.name === 'TypeError' ) {
		return __(
			'Couldn’t reach your site. Check your internet connection and try again.',
			'tetherpress'
		);
	}
	if ( error.code === 'rest_cookie_invalid_nonce' ) {
		return __(
			'Your session expired. Reload the page and try again.',
			'tetherpress'
		);
	}
	return (
		error.message ||
		__( 'Something went wrong. Please try again.', 'tetherpress' )
	);
}
