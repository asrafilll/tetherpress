<?php
/**
 * Bearer token authentication for the MCP endpoint and the Abilities REST API,
 * plus the WWW-Authenticate challenge that starts OAuth discovery.
 *
 * Only `/mcp/...` and `/wp-abilities/...` requests read Bearer tokens, so the
 * rest of the REST API and application-password auth are untouched.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Auth {

	/** @var array<string, mixed>|null Token row of the current request. */
	private static ?array $token = null;

	/** True when the request carried a Bearer token that did not validate. */
	private static bool $invalid = false;

	public static function register(): void {
		add_filter( 'determine_current_user', array( self::class, 'determine_user' ), 30 );
		add_filter( 'rest_authentication_errors', array( self::class, 'authentication_errors' ), 90 );
		add_filter( 'rest_post_dispatch', array( self::class, 'challenge' ), 10, 3 );
		add_filter( 'tetherpress_is_agent_request', array( self::class, 'is_agent_request' ) );
		add_filter( 'tetherpress_audit_client', array( self::class, 'audit_client' ), 10, 1 );
	}

	/**
	 * @param int|false $user_id User found by earlier handlers (cookies, application passwords).
	 * @return int|false
	 */
	public static function determine_user( $user_id ) {
		if ( $user_id || ! self::is_protected_request() ) {
			return $user_id;
		}
		$token = self::bearer_token();
		if ( '' === $token ) {
			return $user_id;
		}
		$row = Tokens::validate_access( $token );
		if ( ! $row || ! get_userdata( (int) $row['user_id'] ) ) {
			self::$invalid = true;
			return $user_id;
		}
		self::$token = $row;
		Tokens::touch( $row );
		return (int) $row['user_id'];
	}

	/**
	 * A Bearer token that does not validate is an error, not an anonymous request.
	 *
	 * @param WP_Error|null|true $result
	 * @return WP_Error|null|true
	 */
	public static function authentication_errors( $result ) {
		if ( self::$invalid && ! is_wp_error( $result ) ) {
			return new WP_Error( 'invalid_token', __( 'The access token is invalid or expired.', 'tetherpress' ), array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * Adds `WWW-Authenticate: Bearer resource_metadata="..."` to 401 responses from
	 * the protected routes (MCP spec, RFC 9728 section 5.1).
	 *
	 * @param WP_REST_Response $response
	 * @param \WP_REST_Server  $server
	 */
	public static function challenge( $response, $server, WP_REST_Request $request ): WP_REST_Response {
		if ( ! $response instanceof WP_REST_Response || 401 !== $response->get_status() || ! self::is_protected_route( $request->get_route() ) ) {
			return $response;
		}
		$value = 'Bearer resource_metadata="' . Discovery::resource_metadata_url() . '"';
		if ( self::$invalid ) {
			$value .= ', error="invalid_token", error_description="The access token is invalid or expired"';
		}
		$response->header( 'WWW-Authenticate', $value );
		return $response;
	}

	/** OAuth-authenticated requests are agent requests for the Gate, on every protected route. */
	public static function is_agent_request( bool $is_agent ): bool {
		return $is_agent || null !== self::$token;
	}

	/** Name of the OAuth app making the current request, for the activity log. */
	public static function audit_client( ?string $name ): string {
		if ( null !== self::$token ) {
			return Clients::name( (string) self::$token['client_id'] );
		}
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( $uuid && get_current_user_id() ) {
			$item = \WP_Application_Passwords::get_user_application_password( get_current_user_id(), (string) $uuid );
			if ( $item ) {
				$label = (string) $item['name'];
				return str_starts_with( $label, Connections::KEY_PREFIX ) ? substr( $label, strlen( Connections::KEY_PREFIX ) ) : $label;
			}
		}
		return (string) $name;
	}

	/** @return array<string, mixed>|null */
	public static function current_token(): ?array {
		return self::$token;
	}

	public static function is_protected_route( string $route ): bool {
		return str_starts_with( $route, '/mcp/' ) || str_starts_with( $route, '/wp-abilities/' );
	}

	/** Decided from the raw request, because determine_current_user runs before REST routing. */
	public static function is_protected_request(): bool {
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' !== $route ) {
			return self::is_protected_route( '/' . ltrim( $route, '/' ) );
		}
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$prefix = '/' . rest_get_url_prefix() . '/';
		$pos    = strpos( $path, $prefix );
		if ( false === $pos ) {
			return false;
		}
		return self::is_protected_route( '/' . substr( $path, $pos + strlen( $prefix ) ) );
	}

	/** Reads the Bearer token, including from headers some hosts move or hide. */
	public static function bearer_token(): string {
		$header = self::authorization_header();
		if ( preg_match( '/^\s*Bearer\s+([A-Za-z0-9\-._~+\/]+=*)\s*$/i', $header, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public static function authorization_header(): string {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				return trim( (string) wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		$headers = array();
		if ( function_exists( 'getallheaders' ) ) {
			$headers = (array) getallheaders();
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$headers = (array) apache_request_headers();
		}
		foreach ( $headers as $name => $value ) {
			if ( 'authorization' === strtolower( (string) $name ) ) {
				return trim( (string) $value );
			}
		}
		return '';
	}
}
