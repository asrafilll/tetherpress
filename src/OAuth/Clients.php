<?php
/**
 * OAuth clients: dynamic registration (RFC 7591, public clients only) and
 * Client ID Metadata Documents (client_id is an https URL that describes the app).
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables named from $wpdb->prefix; values are always prepared.

use WP_Error;

final class Clients {

	public const REGISTRATIONS_PER_IP_HOUR = 20;
	public const MAX_UNUSED                = 200;
	public const UNUSED_TTL                = DAY_IN_SECONDS;
	private const MAX_REDIRECT_URIS        = 10;
	private const CIMD_TTL                 = HOUR_IN_SECONDS;
	private const BLOCKED_SCHEMES          = array( 'javascript', 'data', 'vbscript', 'file', 'about', 'blob', 'ftp', 'ws', 'wss', 'mailto', 'tel', 'http', 'https' );

	/**
	 * Registers a public client from an RFC 7591 request body.
	 *
	 * @param array<string, mixed> $meta Client metadata.
	 * @return array<string, mixed>|WP_Error Registration response, or an error whose code is the OAuth error.
	 */
	public static function register( array $meta ) {
		$ip_key = 'tp_oauth_reg_' . md5( Http::client_ip() . wp_salt( 'nonce' ) );
		$count  = (int) get_transient( $ip_key );
		if ( $count >= self::REGISTRATIONS_PER_IP_HOUR ) {
			return new WP_Error( 'too_many_requests', __( 'Too many apps registered from this address. Try again in an hour.', 'tetherpress' ), array( 'status' => 429 ) );
		}

		$uris = $meta['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || ! $uris || count( $uris ) > self::MAX_REDIRECT_URIS ) {
			return new WP_Error( 'invalid_redirect_uri', __( 'redirect_uris must list 1 to 10 addresses.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$uris = array_values( array_map( 'strval', $uris ) );
		foreach ( $uris as $uri ) {
			if ( ! self::valid_redirect_uri( $uri ) ) {
				return new WP_Error( 'invalid_redirect_uri', __( 'Each redirect URI must be https, http on localhost, or an app scheme, without a #fragment.', 'tetherpress' ), array( 'status' => 400 ) );
			}
		}

		$method = (string) ( $meta['token_endpoint_auth_method'] ?? 'none' );
		if ( 'none' !== $method ) {
			return new WP_Error( 'invalid_client_metadata', __( 'Only public clients are supported: token_endpoint_auth_method must be "none".', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$grants = isset( $meta['grant_types'] ) && is_array( $meta['grant_types'] ) ? array_map( 'strval', $meta['grant_types'] ) : array( 'authorization_code', 'refresh_token' );
		if ( array_diff( $grants, array( 'authorization_code', 'refresh_token' ) ) ) {
			return new WP_Error( 'invalid_client_metadata', __( 'Supported grant types: authorization_code and refresh_token.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$types = isset( $meta['response_types'] ) && is_array( $meta['response_types'] ) ? array_map( 'strval', $meta['response_types'] ) : array( 'code' );
		if ( array( 'code' ) !== array_values( array_unique( $types ) ) ) {
			return new WP_Error( 'invalid_client_metadata', __( 'The only supported response type is "code".', 'tetherpress' ), array( 'status' => 400 ) );
		}

		global $wpdb;
		if ( self::count_unused() >= self::MAX_UNUSED ) {
			self::cleanup();
			if ( self::count_unused() >= self::MAX_UNUSED ) {
				return new WP_Error( 'too_many_requests', __( 'Too many apps are waiting to be approved on this site. Try again tomorrow.', 'tetherpress' ), array( 'status' => 429 ) );
			}
		}

		$client_id = 'tp_' . strtolower( wp_generate_password( 32, false, false ) );
		$name      = self::clean_name( (string) ( $meta['client_name'] ?? '' ) );
		$row       = array(
			'client_id'     => $client_id,
			'client_name'   => $name,
			'client_uri'    => self::clean_https( (string) ( $meta['client_uri'] ?? '' ) ),
			'logo_uri'      => self::clean_https( (string) ( $meta['logo_uri'] ?? '' ) ),
			'redirect_uris' => (string) wp_json_encode( $uris, JSON_UNESCAPED_SLASHES ),
			'source'        => 'dcr',
			'created'       => current_time( 'mysql', true ),
		);
		$ok        = $wpdb->insert( Schema::clients(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $ok ) {
			return new WP_Error( 'server_error', __( 'Could not save the app.', 'tetherpress' ), array( 'status' => 500 ) );
		}
		set_transient( $ip_key, $count + 1, HOUR_IN_SECONDS );

		$response = array(
			'client_id'                  => $client_id,
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => $uris,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
		);
		if ( '' !== $row['client_uri'] ) {
			$response['client_uri'] = $row['client_uri'];
		}
		if ( '' !== $row['logo_uri'] ) {
			$response['logo_uri'] = $row['logo_uri'];
		}
		if ( isset( $meta['scope'] ) ) {
			$response['scope'] = Discovery::SCOPE;
		}
		return $response;
	}

	/**
	 * Finds a client by id. An https client_id is treated as a Client ID Metadata Document.
	 *
	 * @return array{client_id:string, client_name:string, redirect_uris:string[], source:string, client_uri:string}|null
	 */
	public static function find( string $client_id ): ?array {
		if ( '' === $client_id || strlen( $client_id ) > 191 ) {
			return null;
		}
		if ( str_starts_with( $client_id, 'https://' ) ) {
			return self::from_metadata_document( $client_id );
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::clients() . ' WHERE client_id = %s AND source = %s', $client_id, 'dcr' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? self::shape( $row ) : null;
	}

	/** Display name for a client id, from the table (works after the client went away). */
	public static function name( string $client_id ): string {
		global $wpdb;
		$name = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT client_name FROM ' . Schema::clients() . ' WHERE client_id = %s', $client_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== $name ) {
			return $name;
		}
		$host = (string) wp_parse_url( $client_id, PHP_URL_HOST );
		return '' !== $host ? $host : __( 'AI app', 'tetherpress' );
	}

	/**
	 * Is $uri one of the client's registered redirect URIs? Exact match, except that
	 * loopback http URIs may use any port (RFC 8252 section 7.3).
	 *
	 * @param array{redirect_uris:string[]} $client
	 */
	public static function redirect_allowed( array $client, string $uri ): bool {
		if ( '' === $uri || ! self::valid_redirect_uri( $uri ) ) {
			return false;
		}
		foreach ( $client['redirect_uris'] as $registered ) {
			if ( hash_equals( $registered, $uri ) ) {
				return true;
			}
			if ( self::is_loopback_http( $registered ) && self::is_loopback_http( $uri ) && self::without_port( $registered ) === self::without_port( $uri ) ) {
				return true;
			}
		}
		return false;
	}

	public static function valid_redirect_uri( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > 2000 || str_contains( $uri, '#' ) || preg_match( '/\s/', $uri ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return ! empty( $parts['host'] );
		}
		if ( 'http' === $scheme ) {
			return self::is_loopback_http( $uri );
		}
		return (bool) preg_match( '/^[a-z][a-z0-9+.\-]*$/', $scheme ) && ! in_array( $scheme, self::BLOCKED_SCHEMES, true );
	}

	/** True for app schemes (cursor://, vscode://, com.example.app:/...) rather than web addresses. */
	public static function is_app_scheme( string $uri ): bool {
		$scheme = strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) );
		return '' !== $scheme && 'http' !== $scheme && 'https' !== $scheme;
	}

	public static function is_loopback_http( string $uri ): bool {
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || 'http' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}
		$host = strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) );
		return 'localhost' === $host || '::1' === $host || (bool) preg_match( '/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host );
	}

	private static function without_port( string $uri ): string {
		return (string) preg_replace( '#^(http://(?:\[[^\]]+\]|[^/:?]+)):\d+#i', '$1', $uri );
	}

	public static function mark_authorized( string $client_id ): void {
		global $wpdb;
		$wpdb->update( Schema::clients(), array( 'authorized' => current_time( 'mysql', true ) ), array( 'client_id' => $client_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function count_unused(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::clients() . " WHERE authorized IS NULL AND source = 'dcr'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Deletes clients that were registered but never approved within 24 hours. */
	public static function cleanup(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::UNUSED_TTL );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::clients() . ' WHERE authorized IS NULL AND created < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{client_id:string, client_name:string, redirect_uris:string[], source:string, client_uri:string}
	 */
	private static function shape( array $row ): array {
		$uris = json_decode( (string) $row['redirect_uris'], true );
		return array(
			'client_id'     => (string) $row['client_id'],
			'client_name'   => '' !== (string) $row['client_name'] ? (string) $row['client_name'] : __( 'AI app', 'tetherpress' ),
			'redirect_uris' => is_array( $uris ) ? array_map( 'strval', $uris ) : array(),
			'source'        => (string) $row['source'],
			'client_uri'    => (string) $row['client_uri'],
		);
	}

	/**
	 * Fetches and validates a Client ID Metadata Document. Private, loopback and
	 * reserved addresses are refused, redirects are not followed, the result is
	 * cached for an hour and the document must name itself as client_id.
	 *
	 * @return array{client_id:string, client_name:string, redirect_uris:string[], source:string, client_uri:string}|null
	 */
	private static function from_metadata_document( string $url ): ?array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) || '/' === $parts['path'] || ! empty( $parts['fragment'] ) || isset( $parts['user'] ) ) {
			return null;
		}

		$cache_key = 'tp_oauth_cimd_' . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}

		$client = null;
		if ( self::is_public_host( (string) $parts['host'] ) ) {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'limit_response_size' => 65536,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$doc = json_decode( (string) wp_remote_retrieve_body( $response ), true );
				if ( is_array( $doc ) ) {
					$client = self::validate_document( $url, $doc );
				}
			}
		}

		// Cache misses too (as an empty array), so a bad URL cannot be used to make us fetch repeatedly.
		set_transient( $cache_key, $client ?? array(), $client ? self::CIMD_TTL : 5 * MINUTE_IN_SECONDS );
		return $client;
	}

	/**
	 * @param string               $url
	 * @param array<string, mixed> $doc
	 * @return array{client_id:string, client_name:string, redirect_uris:string[], source:string, client_uri:string}|null
	 */
	private static function validate_document( string $url, array $doc ): ?array {
		if ( ( $doc['client_id'] ?? null ) !== $url ) {
			return null;
		}
		$method = (string) ( $doc['token_endpoint_auth_method'] ?? 'none' );
		if ( 'none' !== $method ) {
			return null;
		}
		$uris = $doc['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || ! $uris || count( $uris ) > self::MAX_REDIRECT_URIS ) {
			return null;
		}
		$uris = array_values( array_map( 'strval', $uris ) );
		foreach ( $uris as $uri ) {
			if ( ! self::valid_redirect_uri( $uri ) ) {
				return null;
			}
		}
		$name = self::clean_name( (string) ( $doc['client_name'] ?? '' ) );
		return array(
			'client_id'     => $url,
			'client_name'   => '' !== $name ? $name : (string) wp_parse_url( $url, PHP_URL_HOST ),
			'redirect_uris' => $uris,
			'source'        => 'cimd',
			'client_uri'    => self::clean_https( (string) ( $doc['client_uri'] ?? '' ) ),
		);
	}

	/**
	 * Saves a metadata-document client once a user approves it, so its name stays
	 * known for the connections list.
	 *
	 * @param array{client_id:string, client_name:string, redirect_uris:string[], source:string, client_uri:string} $client
	 */
	public static function remember( array $client ): void {
		if ( 'cimd' !== $client['source'] ) {
			return;
		}
		global $wpdb;
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::clients() . ' WHERE client_id = %s', $client['client_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row    = array(
			'client_name'   => $client['client_name'],
			'client_uri'    => $client['client_uri'],
			'redirect_uris' => (string) wp_json_encode( $client['redirect_uris'], JSON_UNESCAPED_SLASHES ),
		);
		if ( $exists ) {
			$wpdb->update( Schema::clients(), $row, array( 'client_id' => $client['client_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::clients(),
			$row + array(
				'client_id' => $client['client_id'],
				'source'    => 'cimd',
				'created'   => current_time( 'mysql', true ),
			)
		);
	}

	/** Resolves the host and refuses private, loopback, link-local and reserved addresses. */
	public static function is_public_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $host );
		}
		$ips = array();
		$v4  = gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$ips = $v4;
		}
		if ( function_exists( 'dns_get_record' ) ) {
			$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $v6 ) ) {
				foreach ( $v6 as $record ) {
					if ( ! empty( $record['ipv6'] ) ) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}
		if ( ! $ips ) {
			return false;
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( (string) $ip ) ) {
				return false;
			}
		}
		return true;
	}

	public static function is_public_ip( string $ip ): bool {
		$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if ( defined( 'FILTER_FLAG_GLOBAL_RANGE' ) ) {
			$flags |= FILTER_FLAG_GLOBAL_RANGE;
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = ip2long( $ip );
			// 100.64.0.0/10 (carrier-grade NAT) and 198.18.0.0/15 (benchmarking).
			if ( ( $long & 0xFFC00000 ) === ip2long( '100.64.0.0' ) || ( $long & 0xFFFE0000 ) === ip2long( '198.18.0.0' ) ) {
				return false;
			}
			return true;
		}
		$lower = strtolower( $ip );
		// IPv4-mapped, unique local, link-local and documentation ranges.
		return ! preg_match( '/^(::ffff:|fc|fd|fe[89ab]|2001:db8)/', $lower );
	}

	private static function clean_name( string $name ): string {
		$name = trim( wp_strip_all_tags( $name ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 80 ) : substr( $name, 0, 80 );
	}

	private static function clean_https( string $url ): string {
		return str_starts_with( $url, 'https://' ) && strlen( $url ) <= 255 ? esc_url_raw( $url, array( 'https' ) ) : '';
	}
}
