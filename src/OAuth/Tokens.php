<?php
/**
 * Authorization codes and opaque tokens.
 *
 * Codes live 60 seconds in a transient and work once. Access tokens live an hour,
 * refresh tokens 90 days and rotate on every use: the old refresh token stops
 * working, and presenting a rotated one again revokes the whole sign-in (grant),
 * because it means the token leaked. Only sha256 hashes are stored.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables named from $wpdb->prefix; values are always prepared.

use WP_Error;

final class Tokens {

	public const CODE_TTL    = 60;
	public const ACCESS_TTL  = HOUR_IN_SECONDS;
	public const REFRESH_TTL = 90 * DAY_IN_SECONDS;

	public const ACTIVE  = 0;
	public const ROTATED = 1;
	public const REVOKED = 2;

	private const TOUCH_EVERY = 60;

	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	private static function random( string $prefix ): string {
		return $prefix . bin2hex( random_bytes( 32 ) );
	}

	private static function code_key( string $code ): string {
		return 'tp_oauth_code_' . substr( self::hash( $code ), 0, 48 );
	}

	/**
	 * @param array{client_id:string, redirect_uri:string, redirect_uri_given:bool, code_challenge:string, resource:string, scope:string, user_id:int} $data
	 */
	public static function create_code( array $data ): string {
		$code             = self::random( 'tpc_' );
		$data['expires']  = time() + self::CODE_TTL;
		$data['used']     = false;
		$data['grant_id'] = '';
		set_transient( self::code_key( $code ), $data, self::CODE_TTL );
		return $code;
	}

	/**
	 * Exchanges a code for tokens (RFC 6749 4.1.3 with PKCE and resource indicators).
	 *
	 * @return array<string, mixed>|WP_Error Token response, or an error whose code is the OAuth error.
	 */
	public static function exchange_code( string $code, string $client_id, string $redirect_uri, string $verifier, string $resource_url ) {
		$key  = self::code_key( $code );
		$data = '' !== $code ? get_transient( $key ) : false;
		if ( ! is_array( $data ) || (int) $data['expires'] < time() ) {
			return new WP_Error( 'invalid_grant', __( 'The sign-in code is invalid or expired. Start the connection again.', 'tetherpress' ) );
		}
		if ( ! empty( $data['used'] ) ) {
			// A code used twice: revoke what the first use issued (RFC 6749 section 4.1.2).
			if ( '' !== $data['grant_id'] ) {
				self::revoke_grant( (string) $data['grant_id'] );
			}
			delete_transient( $key );
			return new WP_Error( 'invalid_grant', __( 'This sign-in code was already used.', 'tetherpress' ) );
		}
		if ( ! hash_equals( (string) $data['client_id'], $client_id ) ) {
			return new WP_Error( 'invalid_grant', __( 'The code was issued to another app.', 'tetherpress' ) );
		}
		if ( ! empty( $data['redirect_uri_given'] ) && ! hash_equals( (string) $data['redirect_uri'], $redirect_uri ) ) {
			return new WP_Error( 'invalid_grant', __( 'redirect_uri does not match the sign-in request.', 'tetherpress' ) );
		}
		if ( ! self::pkce_ok( $verifier, (string) $data['code_challenge'] ) ) {
			return new WP_Error( 'invalid_grant', __( 'PKCE check failed: code_verifier does not match.', 'tetherpress' ) );
		}
		if ( '' !== $resource_url && ! Discovery::is_our_resource( $resource_url ) ) {
			return new WP_Error( 'invalid_target', __( 'Tokens are only issued for this site\'s MCP endpoint.', 'tetherpress' ) );
		}
		$user = get_userdata( (int) $data['user_id'] );
		if ( ! $user ) {
			return new WP_Error( 'invalid_grant', __( 'The user who approved this app no longer exists.', 'tetherpress' ) );
		}

		$grant_id         = strtolower( wp_generate_password( 32, false, false ) );
		$data['used']     = true;
		$data['grant_id'] = $grant_id;
		set_transient( $key, $data, self::CODE_TTL );

		return self::issue( $grant_id, $client_id, (int) $data['user_id'], (string) $data['scope'], (string) $data['resource'] );
	}

	public static function pkce_ok( string $verifier, string $challenge ): bool {
		if ( '' === $challenge || ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) ) {
			return false;
		}
		$computed = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return hash_equals( $challenge, $computed );
	}

	/** @return array<string, mixed> */
	private static function issue( string $grant_id, string $client_id, int $user_id, string $scope, string $resource_url ): array {
		global $wpdb;
		$access  = self::random( 'tpa_' );
		$refresh = self::random( 'tpr_' );
		$now     = time();

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::tokens(),
			array(
				'token_id'        => strtolower( wp_generate_password( 32, false, false ) ),
				'grant_id'        => $grant_id,
				'client_id'       => $client_id,
				'user_id'         => $user_id,
				'scope'           => $scope,
				'resource'        => $resource_url,
				'access_hash'     => self::hash( $access ),
				'refresh_hash'    => self::hash( $refresh ),
				'created'         => gmdate( 'Y-m-d H:i:s', $now ),
				'expires'         => gmdate( 'Y-m-d H:i:s', $now + self::ACCESS_TTL ),
				'refresh_expires' => gmdate( 'Y-m-d H:i:s', $now + self::REFRESH_TTL ),
				'revoked'         => self::ACTIVE,
			)
		);

		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => $scope,
		);
	}

	/**
	 * Refresh with rotation.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function refresh( string $refresh, string $client_id, string $resource_url ) {
		global $wpdb;
		if ( '' === $refresh ) {
			return new WP_Error( 'invalid_request', __( 'refresh_token is missing.', 'tetherpress' ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::tokens() . ' WHERE refresh_hash = %s', self::hash( $refresh ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return new WP_Error( 'invalid_grant', __( 'The refresh token is not valid. Connect the app again.', 'tetherpress' ) );
		}
		if ( self::ROTATED === (int) $row['revoked'] ) {
			// Someone presented an old refresh token: assume it leaked and end the whole sign-in.
			self::revoke_grant( (string) $row['grant_id'] );
			return new WP_Error( 'invalid_grant', __( 'This refresh token was already used, so the connection was ended for safety. Connect the app again.', 'tetherpress' ) );
		}
		if ( self::ACTIVE !== (int) $row['revoked'] || strtotime( (string) $row['refresh_expires'] . ' UTC' ) < time() ) {
			return new WP_Error( 'invalid_grant', __( 'The connection ended. Connect the app again.', 'tetherpress' ) );
		}
		if ( ! hash_equals( (string) $row['client_id'], $client_id ) ) {
			return new WP_Error( 'invalid_grant', __( 'The refresh token was issued to another app.', 'tetherpress' ) );
		}
		if ( '' !== $resource_url && ! Discovery::is_our_resource( $resource_url ) ) {
			return new WP_Error( 'invalid_target', __( 'Tokens are only issued for this site\'s MCP endpoint.', 'tetherpress' ) );
		}
		if ( ! get_userdata( (int) $row['user_id'] ) ) {
			self::revoke_grant( (string) $row['grant_id'] );
			return new WP_Error( 'invalid_grant', __( 'The user who approved this app no longer exists.', 'tetherpress' ) );
		}

		// Rotate: only one request can flip ACTIVE -> ROTATED, so a race cannot mint two token pairs.
		$flipped = $wpdb->update(
			Schema::tokens(),
			array( 'revoked' => self::ROTATED ),
			array(
				'id'      => (int) $row['id'],
				'revoked' => self::ACTIVE,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== $flipped ) {
			return new WP_Error( 'invalid_grant', __( 'The refresh token was just used. Try again.', 'tetherpress' ) );
		}

		return self::issue( (string) $row['grant_id'], (string) $row['client_id'], (int) $row['user_id'], (string) $row['scope'], (string) $row['resource'] );
	}

	/**
	 * Looks up a valid access token.
	 *
	 * @return array<string, mixed>|null Token row.
	 */
	public static function validate_access( string $token ): ?array {
		if ( ! str_starts_with( $token, 'tpa_' ) || strlen( $token ) > 100 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::tokens() . ' WHERE access_hash = %s', self::hash( $token ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || self::ACTIVE !== (int) $row['revoked'] || strtotime( (string) $row['expires'] . ' UTC' ) < time() ) {
			return null;
		}
		if ( '' !== (string) $row['resource'] && ! Discovery::is_our_resource( (string) $row['resource'] ) ) {
			return null;
		}
		return $row;
	}

	/** @param array<string, mixed> $row */
	public static function touch( array $row ): void {
		$last = $row['last_used'] ? strtotime( (string) $row['last_used'] . ' UTC' ) : 0;
		if ( time() - (int) $last < self::TOUCH_EVERY ) {
			return;
		}
		global $wpdb;
		$wpdb->update( Schema::tokens(), array( 'last_used' => current_time( 'mysql', true ) ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * RFC 7009. Unknown tokens are not an error. A refresh token ends the whole
	 * sign-in; an access token ends just that token.
	 */
	public static function revoke_token( string $token, string $client_id ): void {
		global $wpdb;
		$hash = self::hash( $token );
		$col  = str_starts_with( $token, 'tpr_' ) ? 'refresh_hash' : 'access_hash';
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, grant_id, client_id FROM ' . Schema::tokens() . " WHERE {$col} = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || ( '' !== $client_id && ! hash_equals( (string) $row['client_id'], $client_id ) ) ) {
			return;
		}
		if ( 'refresh_hash' === $col ) {
			self::revoke_grant( (string) $row['grant_id'] );
			return;
		}
		$wpdb->update( Schema::tokens(), array( 'revoked' => self::REVOKED ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function revoke_grant( string $grant_id ): bool {
		global $wpdb;
		$count = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens() . ' SET revoked = %d WHERE grant_id = %s', self::REVOKED, $grant_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $count;
	}

	/** Drops rows whose refresh token expired more than a day ago. Rotated rows stay until then, to catch reuse. */
	public static function cleanup(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::tokens() . ' WHERE refresh_expires < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
