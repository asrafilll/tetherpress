<?php
/**
 * REST routes under tetherpress/v1/oauth: metadata, register, token, revoke and
 * the consent page (authorize).
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class Endpoints {

	public static function routes(): void {
		$ns     = Discovery::NS;
		$public = '__return_true';

		$prm = array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => static fn() => self::doc( Discovery::protected_resource() ),
			'permission_callback' => $public,
		);
		$asm = array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => static fn() => self::doc( Discovery::authorization_server() ),
			'permission_callback' => $public,
		);

		register_rest_route( $ns, '/oauth/protected-resource', $prm );
		register_rest_route( $ns, '/oauth/authorization-server', $asm );
		// {issuer}/.well-known/... forms, for clients that append the well-known suffix to the issuer.
		register_rest_route( $ns, '/oauth/\.well-known/oauth-authorization-server', $asm );
		register_rest_route( $ns, '/oauth/\.well-known/openid-configuration', $asm );

		register_rest_route(
			$ns,
			'/oauth/register',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'register_client' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			$ns,
			'/oauth/token',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'token' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			$ns,
			'/oauth/revoke',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'revoke' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			$ns,
			'/oauth/authorize',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( Authorize::class, 'handle' ),
				'permission_callback' => $public, // Checks the signed-in user itself; see Authorize.
			)
		);
	}

	/** @param array<string, mixed> $doc */
	private static function doc( array $doc ): WP_REST_Response {
		$response = new WP_REST_Response( $doc, 200 );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		return $response;
	}

	public static function register_client( WP_REST_Request $request ): WP_REST_Response {
		$meta = $request->get_json_params();
		if ( ! is_array( $meta ) ) {
			$meta = $request->get_body_params();
		}
		$result = Clients::register( is_array( $meta ) ? $meta : array() );
		if ( is_wp_error( $result ) ) {
			$data = (array) $result->get_error_data();
			return Http::error( (string) $result->get_error_code(), $result->get_error_message(), (int) ( $data['status'] ?? 400 ) );
		}
		return Http::json( $result, 201 );
	}

	public static function token( WP_REST_Request $request ): WP_REST_Response {
		$p     = self::params( $request );
		$grant = $p['grant_type'];

		$client_id = $p['client_id'];
		if ( '' === $client_id ) {
			return Http::error( 'invalid_request', __( 'client_id is required.', 'tetherpress' ) );
		}
		if ( 'authorization_code' === $grant || 'refresh_token' === $grant ) {
			$client = Clients::find( $client_id );
			if ( ! $client ) {
				return Http::error( 'invalid_client', __( 'Unknown app. Register it again.', 'tetherpress' ), 401 );
			}
		}

		if ( 'authorization_code' === $grant ) {
			$result = Tokens::exchange_code( $p['code'], $client_id, $p['redirect_uri'], $p['code_verifier'], $p['resource'] );
		} elseif ( 'refresh_token' === $grant ) {
			$result = Tokens::refresh( $p['refresh_token'], $client_id, $p['resource'] );
		} else {
			return Http::error( 'unsupported_grant_type', __( 'Supported grant types: authorization_code and refresh_token.', 'tetherpress' ) );
		}

		if ( is_wp_error( $result ) ) {
			return Http::error( (string) $result->get_error_code(), $result->get_error_message() );
		}
		return Http::json( $result );
	}

	public static function revoke( WP_REST_Request $request ): WP_REST_Response {
		$p = self::params( $request );
		if ( '' === $p['token'] ) {
			return Http::error( 'invalid_request', __( 'token is required.', 'tetherpress' ) );
		}
		Tokens::revoke_token( $p['token'], $p['client_id'] );
		// RFC 7009: answer 200 whether or not the token was known.
		return Http::json( array() );
	}

	/**
	 * Form-encoded (or JSON) token request parameters as plain strings.
	 *
	 * @return array<string, string>
	 */
	private static function params( WP_REST_Request $request ): array {
		$keys = array( 'grant_type', 'code', 'redirect_uri', 'client_id', 'code_verifier', 'refresh_token', 'resource', 'token', 'token_type_hint', 'scope' );
		$out  = array();
		$body = $request->get_body_params();
		$json = $request->get_json_params();
		foreach ( $keys as $key ) {
			// Body only: secrets such as codes and tokens never belong in a URL.
			$value = $body[ $key ] ?? ( is_array( $json ) ? ( $json[ $key ] ?? null ) : null ) ?? '';
			if ( is_array( $value ) ) {
				// RFC 8707 allows several resource values; we serve exactly one.
				$value = 'resource' === $key && 1 === count( $value ) ? reset( $value ) : '';
			}
			$out[ $key ] = is_scalar( $value ) ? trim( (string) $value ) : '';
		}
		// Public clients may also send client_id via HTTP Basic with an empty secret.
		if ( '' === $out['client_id'] ) {
			$header = Auth::authorization_header();
			if ( preg_match( '/^Basic\s+(.+)$/i', $header, $m ) ) {
				$decoded = base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				if ( is_string( $decoded ) && str_contains( $decoded, ':' ) ) {
					$out['client_id'] = urldecode( strstr( $decoded, ':', true ) );
				}
			}
		}
		return $out;
	}

	/**
	 * CORS for the public OAuth and MCP routes, and raw output for the consent page.
	 *
	 * @param bool             $served
	 * @param WP_REST_Response $result
	 */
	public static function pre_serve( $served, $result, WP_REST_Request $request ): bool {
		$route = $request->get_route();
		if ( Http::is_cors_route( $route ) || Auth::is_protected_route( $route ) ) {
			Http::send_cors();
		}
		if ( $served || ! $result instanceof WP_REST_Response ) {
			return (bool) $served;
		}
		$html = $result->get_headers()['X-TetherPress-Html'] ?? null;
		if ( null === $html ) {
			return false;
		}
		header_remove( 'X-TetherPress-Html' );
		$data = $result->get_data();
		if ( is_string( $data ) && 'HEAD' !== $request->get_method() ) {
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in ConsentPage.
		}
		return true;
	}
}
