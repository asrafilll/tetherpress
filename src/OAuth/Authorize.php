<?php
/**
 * Authorization endpoint (consent page).
 *
 * Order matters: the client and redirect_uri are checked first, and until both
 * are verified every problem is shown on the page instead of redirecting, so the
 * endpoint can never send a browser to an address the app did not register.
 *
 * The page is a REST route so it works on hosts that break /.well-known and on
 * plain permalinks. The REST API drops cookie sessions that have no wp_rest
 * nonce, so the signed-in user is read from the logged_in cookie here and every
 * POST is protected by its own nonce (not named _wpnonce, which the REST cookie
 * check would claim).
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

use WP_REST_Request;
use WP_REST_Response;
use WP_User;

final class Authorize {

	private const NONCE_FIELD = 'tp_consent_nonce';
	private const PARAMS      = array( 'response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource' );

	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$is_post = 'POST' === $request->get_method();
		$source  = $is_post ? $request->get_body_params() : $request->get_query_params();
		$p       = array();
		foreach ( self::PARAMS as $key ) {
			$value     = $source[ $key ] ?? '';
			$p[ $key ] = is_scalar( $value ) ? trim( (string) $value ) : '';
		}

		// 1. Client and redirect URI. Problems here are shown, never redirected.
		$client = Clients::find( $p['client_id'] );
		if ( ! $client ) {
			return ConsentPage::error( __( 'The app is not registered on this site.', 'tetherpress' ) );
		}
		$redirect_given = '' !== $p['redirect_uri'];
		if ( ! $redirect_given ) {
			if ( 1 !== count( $client['redirect_uris'] ) ) {
				return ConsentPage::error( __( 'The app did not say where to return after sign-in.', 'tetherpress' ) );
			}
			$p['redirect_uri'] = $client['redirect_uris'][0];
		} elseif ( ! Clients::redirect_allowed( $client, $p['redirect_uri'] ) ) {
			return ConsentPage::error( __( 'The return address does not match the one the app registered.', 'tetherpress' ) );
		}
		$redirect = $p['redirect_uri'];

		// 2. From here on, problems go back to the app as OAuth errors.
		if ( 'code' !== $p['response_type'] ) {
			return self::redirect_error( $redirect, 'unsupported_response_type', 'Only response_type=code is supported.', $p['state'] );
		}
		if ( '' === $p['code_challenge'] || 'S256' !== $p['code_challenge_method'] ) {
			return self::redirect_error( $redirect, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.', $p['state'] );
		}
		if ( ! preg_match( '/^[A-Za-z0-9\-_]{43}$/', $p['code_challenge'] ) ) {
			return self::redirect_error( $redirect, 'invalid_request', 'code_challenge must be a base64url SHA-256 value.', $p['state'] );
		}
		if ( '' !== $p['resource'] && ! Discovery::is_our_resource( $p['resource'] ) ) {
			return self::redirect_error( $redirect, 'invalid_target', 'resource must be this site\'s MCP endpoint.', $p['state'] );
		}
		$resource = Discovery::mcp_url();

		// 3. The person.
		$user = self::signed_in_user();
		if ( ! $user ) {
			if ( $is_post ) {
				return ConsentPage::error( __( 'You were signed out. Start the connection again from the app.', 'tetherpress' ) );
			}
			return self::redirect( wp_login_url( self::self_url( $p ) ) );
		}
		if ( ! \TetherPress\Settings::is_enabled() ) {
			return ConsentPage::paused();
		}
		if ( ! self::can_connect( $user ) ) {
			$needed = 'administrator' === self::required_role() ? __( 'Administrator', 'tetherpress' ) : __( 'Editor', 'tetherpress' );
			return ConsentPage::no_rights( $user->display_name, self::role_name( $user ), $needed, wp_logout_url( self::self_url( $p ) ) );
		}

		$app          = $client['client_name'];
		$nonce_action = 'tetherpress_consent|' . $client['client_id'] . '|' . $redirect;

		if ( ! $is_post ) {
			$fields = $p;
			unset( $fields['redirect_uri'] );
			$fields['redirect_uri'] = $redirect_given ? $redirect : '';
			return ConsentPage::allow(
				array(
					'app'         => $app,
					'user'        => $user->display_name,
					'role'        => self::role_name( $user ),
					'action'      => Discovery::rest( 'authorize' ),
					'fields'      => array_filter( $fields, static fn( $v ) => '' !== $v ),
					'nonce_field' => self::NONCE_FIELD,
					'nonce'       => wp_create_nonce( $nonce_action ),
				)
			);
		}

		// 4. The decision.
		$nonce = isset( $source[ self::NONCE_FIELD ] ) && is_string( $source[ self::NONCE_FIELD ] ) ? $source[ self::NONCE_FIELD ] : '';
		if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			return ConsentPage::error( __( 'This page expired. Start the connection again from the app.', 'tetherpress' ) );
		}
		$decision = (string) $request->get_param( 'decision' );
		if ( 'allow' !== $decision ) {
			return self::redirect_error( $redirect, 'access_denied', 'The user cancelled.', $p['state'] );
		}

		$code = Tokens::create_code(
			array(
				'client_id'          => $client['client_id'],
				'redirect_uri'       => $redirect,
				'redirect_uri_given' => $redirect_given,
				'code_challenge'     => $p['code_challenge'],
				'resource'           => $resource,
				'scope'              => Discovery::SCOPE,
				'user_id'            => (int) $user->ID,
			)
		);
		Clients::remember( $client );
		Clients::mark_authorized( $client['client_id'] );

		$target = self::with_query(
			$redirect,
			array_filter(
				array(
					'code'  => $code,
					'state' => $p['state'],
					'iss'   => Discovery::issuer(),
				),
				static fn( $v ) => '' !== $v
			)
		);
		if ( Clients::is_app_scheme( $redirect ) ) {
			return ConsentPage::done( $app, $target );
		}
		return self::redirect( $target );
	}

	/** Option tetherpress_connect_role: 'editor' (editors and administrators, default) or 'administrator'. */
	public static function required_role(): string {
		return 'administrator' === get_option( 'tetherpress_connect_role', 'editor' ) ? 'administrator' : 'editor';
	}

	public static function can_connect( WP_User $user ): bool {
		$cap     = 'administrator' === self::required_role() ? 'manage_options' : 'edit_others_posts';
		$allowed = user_can( $user, $cap ) || is_super_admin( $user->ID );
		return (bool) apply_filters( 'tetherpress_can_connect', $allowed, $user );
	}

	private static function signed_in_user(): ?WP_User {
		$user_id = wp_validate_auth_cookie( '', 'logged_in' );
		if ( ! $user_id ) {
			return null;
		}
		wp_set_current_user( (int) $user_id );
		$user = wp_get_current_user();
		return $user->exists() ? $user : null;
	}

	private static function role_name( WP_User $user ): string {
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return __( 'Super Admin', 'tetherpress' );
		}
		$role  = (string) ( $user->roles[0] ?? '' );
		$names = wp_roles()->get_names();
		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : __( 'No role', 'tetherpress' );
	}

	/** @param array<string, string> $p */
	private static function self_url( array $p ): string {
		return self::with_query( Discovery::rest( 'authorize' ), array_filter( $p, static fn( $v ) => '' !== $v ) );
	}

	/**
	 * @param string                $url
	 * @param array<string, string> $params
	 */
	private static function with_query( string $url, array $params ): string {
		if ( ! $params ) {
			return $url;
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/** Only ever called with a redirect_uri already verified against the client. */
	private static function redirect_error( string $redirect, string $error, string $description, string $state ): WP_REST_Response {
		$params = array(
			'error'             => $error,
			'error_description' => $description,
			'iss'               => Discovery::issuer(),
		);
		if ( '' !== $state ) {
			$params['state'] = $state;
		}
		return self::redirect( self::with_query( $redirect, $params ) );
	}

	private static function redirect( string $url ): WP_REST_Response {
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
