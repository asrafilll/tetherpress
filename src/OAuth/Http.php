<?php
/**
 * HTTP helpers: CORS for browser-based MCP clients, OAuth-shaped JSON responses.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

use WP_REST_Response;

final class Http {

	public const ALLOW_HEADERS  = 'Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version, Last-Event-ID';
	public const EXPOSE_HEADERS = 'WWW-Authenticate, Mcp-Session-Id';

	/** Sends CORS headers for a public, credential-less endpoint (no cookies are ever used). */
	public static function send_cors(): void {
		if ( headers_sent() ) {
			return;
		}
		header_remove( 'Access-Control-Allow-Credentials' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS' );
		header( 'Access-Control-Allow-Headers: ' . self::ALLOW_HEADERS );
		header( 'Access-Control-Expose-Headers: ' . self::EXPOSE_HEADERS );
		header( 'Access-Control-Max-Age: 600' );
	}

	/**
	 * True for REST routes browser clients call without cookies: OAuth endpoints
	 * (except the consent page), metadata, MCP.
	 */
	public static function is_cors_route( string $route ): bool {
		if ( str_starts_with( $route, '/mcp/' ) ) {
			return true;
		}
		$prefix = '/' . Discovery::NS . '/oauth/';
		return str_starts_with( $route, $prefix ) && ! str_starts_with( $route, $prefix . 'authorize' );
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function json( array $data, int $status = 200 ): WP_REST_Response {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/** RFC 6749 section 5.2 error body. */
	public static function error( string $error, string $description, int $status = 400 ): WP_REST_Response {
		return self::json(
			array(
				'error'             => $error,
				'error_description' => $description,
			),
			$status
		);
	}

	/** Remote address, used only as a hashed rate-limit key. */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'tetherpress_oauth_client_ip', $ip );
	}
}
