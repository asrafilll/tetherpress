<?php
/**
 * URLs and metadata documents: protected resource metadata (RFC 9728) and
 * authorization server metadata (RFC 8414).
 *
 * The documents are served from REST routes (always work where the REST API works)
 * and from the /.well-known/ paths clients probe first. Many hosts break
 * /.well-known (trailing-slash redirects, host-level interception), so the
 * well-known paths are answered early on `init`, before canonical redirects,
 * and the WWW-Authenticate header points at the REST copy.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

final class Discovery {

	public const NS    = 'tetherpress/v1';
	public const SCOPE = 'mcp';
	private const BASE = 'oauth';

	/** The MCP endpoint, which is also the token audience (RFC 8707). */
	public static function mcp_url(): string {
		return untrailingslashit( rest_url( 'mcp/' . \TetherPress\Server::ROUTE ) );
	}

	public static function rest( string $path ): string {
		return rest_url( self::NS . '/' . self::BASE . '/' . ltrim( $path, '/' ) );
	}

	public static function pretty_permalinks(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * Issuer identifier. RFC 8414 forbids a query string, so with pretty permalinks
	 * the issuer is the REST base (its metadata is then also reachable at
	 * {issuer}/.well-known/openid-configuration, a REST route that always works).
	 * With plain permalinks it falls back to the site root.
	 */
	public static function issuer(): string {
		if ( self::pretty_permalinks() ) {
			return untrailingslashit( self::rest( '' ) );
		}
		return untrailingslashit( home_url() );
	}

	public static function resource_metadata_url(): string {
		return self::rest( 'protected-resource' );
	}

	/** @return array<string, mixed> */
	public static function protected_resource(): array {
		return array(
			'resource'                 => self::mcp_url(),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => array( self::SCOPE ),
			'resource_name'            => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'resource_documentation'   => 'https://github.com/asrafilll/tetherpress',
		);
	}

	/** @return array<string, mixed> */
	public static function authorization_server(): array {
		return array(
			'issuer'                                     => self::issuer(),
			'authorization_endpoint'                     => self::rest( 'authorize' ),
			'token_endpoint'                             => self::rest( 'token' ),
			'registration_endpoint'                      => self::rest( 'register' ),
			'revocation_endpoint'                        => self::rest( 'revoke' ),
			'response_types_supported'                   => array( 'code' ),
			'response_modes_supported'                   => array( 'query' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                           => array( self::SCOPE ),
			'client_id_metadata_document_supported'      => true,
			'service_documentation'                      => 'https://github.com/asrafilll/tetherpress',
		);
	}

	/**
	 * Every URL a client may use for the MCP endpoint, reduced to a comparable key.
	 * Clients send the URL the user pasted as `resource`; it may differ from
	 * rest_url() in scheme, trailing slash or permalink form.
	 */
	public static function is_our_resource( string $resource_url ): bool {
		$key = self::resource_key( $resource_url );
		if ( '' === $key ) {
			return false;
		}
		$route      = '/mcp/' . \TetherPress\Server::ROUTE;
		$candidates = array(
			self::mcp_url(),
			home_url( '/' . rest_get_url_prefix() . $route ),
			site_url( '/' . rest_get_url_prefix() . $route ),
			add_query_arg( 'rest_route', $route, home_url( '/' ) ),
			add_query_arg( 'rest_route', $route, home_url( '/index.php' ) ),
		);
		foreach ( $candidates as $candidate ) {
			if ( self::resource_key( $candidate ) === $key ) {
				return true;
			}
		}
		return false;
	}

	private static function resource_key( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! empty( $parts['fragment'] ) ) {
			return '';
		}
		$key  = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$path = (string) ( $parts['path'] ?? '' );
		$path = preg_replace( '#/index\.php$#', '', $path );
		$path = rtrim( (string) $path, '/' );
		$rr   = '';
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			$rr = isset( $query['rest_route'] ) && is_string( $query['rest_route'] ) ? rtrim( $query['rest_route'], '/' ) : '';
		}
		return $key . $path . ( '' !== $rr ? '?rest_route=' . $rr : '' );
	}

	/**
	 * Answers the /.well-known/ paths before WordPress routes the request, so no
	 * canonical redirect or 404 template gets in the way. Works with plain
	 * permalinks too, as long as the web server hands the request to WordPress.
	 */
	public static function intercept_well_known(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! str_contains( $uri, '/.well-known/' ) ) {
			return;
		}
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$doc  = self::well_known_document( $path );
		if ( null === $doc ) {
			return;
		}

		Http::send_cors();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'OPTIONS' === $method ) {
			status_header( 204 );
			exit;
		}
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		if ( 'HEAD' !== $method ) {
			echo wp_json_encode( $doc, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		exit;
	}

	/**
	 * @return array<string, mixed>|null The document for a well-known path, or null when it is not ours.
	 */
	public static function well_known_document( string $path ): ?array {
		$path = rtrim( $path, '/' );
		if ( ! preg_match( '#/\.well-known/(oauth-protected-resource|oauth-authorization-server|openid-configuration)(/.*)?$#', $path, $m ) ) {
			return null;
		}
		$suffix = rtrim( $m[2] ?? '', '/' );

		if ( 'oauth-protected-resource' === $m[1] ) {
			$ours = '' === $suffix || str_ends_with( $suffix, '/mcp/' . \TetherPress\Server::ROUTE );
			return $ours ? self::protected_resource() : null;
		}

		$ours = '' === $suffix || str_ends_with( $suffix, '/' . self::NS . '/' . self::BASE );
		return $ours ? self::authorization_server() : null;
	}
}
