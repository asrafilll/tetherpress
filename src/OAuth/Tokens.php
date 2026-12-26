<?php
/**
 * Authorization codes and opaque tokens.
 *
 * Codes live 60 seconds in their own table and work once: the exchange claims the
 * row with a single conditional UPDATE, so two concurrent exchanges of one code
 * cannot both get tokens, and a code presented again revokes what it issued
 * (RFC 6749 section 4.1.2). Access tokens live an hour,
 * refresh tokens 90 days and rotate on every use: the old refresh token stops
 * working, and presenting a rotated one again revokes the whole sign-in (grant),
 * because it means the token leaked. Only sha256 hashes are stored.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\OAuth;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin tables named from $wpdb->prefix; values are always prepared.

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

	/** Code states in the codes table. */
	public const CODE_FRESH    = 0;
	public const CODE_USED     = 1;
	public const CODE_REPLAYED = 2;

	/**
	 * @param array{client_id:string, redirect_uri:string, redirect_uri_given:bool, code_challenge:string, resource:string, scope:string, user_id:int} $data
	 */
	public static function create_code( array $data ): string {
		global $wpdb;
		$code = self::random( 'cordwp_c_' );
		$wpdb->insert(
			Schema::codes(),
			array(
				'code_hash' => self::hash( $code ),
				'data'      => (string) wp_json_encode( $data ),
				'expires'   => gmdate( 'Y-m-d H:i:s', time() + self::CODE_TTL ),
				'used'      => self::CODE_FRESH,
				'grant_id'  => '',
			)
		);
		return $code;
	}

	/**
	 * Claims a fresh code for one grant. Only one caller can flip used from 0 to 1, so
	 * of two concurrent exchanges exactly one gets true. Works on the database itself,
	 * never on transients an object cache could race.
	 *
	 * @internal Public for tests.
	 */
	public static function claim_code( string $code_hash, string $grant_id ): bool {
		global $wpdb;
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET used = %d, grant_id = %s WHERE code_hash = %s AND used = %d AND expires >= %s',
				Schema::codes(),
				self::CODE_USED,
				$grant_id,
				$code_hash,
				self::CODE_FRESH,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return 1 === $claimed;
	}

	/**
	 * A code was presented after it was used: mark it, and revoke every token issued from it.
	 * If the first exchange is still issuing its tokens, it sees the mark afterwards and revokes them.
	 */
	private static function replayed( string $code_hash ): WP_Error {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = %d WHERE code_hash = %s', Schema::codes(), self::CODE_REPLAYED, $code_hash ) );
		$grant_id = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT grant_id FROM %i WHERE code_hash = %s', Schema::codes(), $code_hash ) );
		if ( '' !== $grant_id ) {
			self::revoke_grant( $grant_id );
		}
		return new WP_Error( 'invalid_grant', __( 'This sign-in code was already used, so the connection made with it was ended for safety. Start the connection again.', 'cordwp' ) );
	}

	/**
	 * Exchanges a code for tokens (RFC 6749 4.1.3 with PKCE and resource indicators).
	 *
	 * @return array<string, mixed>|WP_Error Token response, or an error whose code is the OAuth error.
	 */
	public static function exchange_code( string $code, string $client_id, string $redirect_uri, string $verifier, string $resource_url ) {
		global $wpdb;
		$invalid = new WP_Error( 'invalid_grant', __( 'The sign-in code is invalid or expired. Start the connection again.', 'cordwp' ) );
		if ( '' === $code || strlen( $code ) > 100 ) {
			return $invalid;
		}
		$code_hash = self::hash( $code );
		$row       = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s', Schema::codes(), $code_hash ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return $invalid;
		}
		if ( self::CODE_FRESH !== (int) $row['used'] ) {
			return self::replayed( $code_hash );
		}
		$data = json_decode( (string) $row['data'], true );
		if ( ! is_array( $data ) || strtotime( (string) $row['expires'] . ' UTC' ) < time() ) {
			return $invalid;
		}
		if ( ! hash_equals( (string) $data['client_id'], $client_id ) ) {
			return new WP_Error( 'invalid_grant', __( 'The code was issued to another app.', 'cordwp' ) );
		}
		if ( ! empty( $data['redirect_uri_given'] ) && ! hash_equals( (string) $data['redirect_uri'], $redirect_uri ) ) {
			return new WP_Error( 'invalid_grant', __( 'redirect_uri does not match the sign-in request.', 'cordwp' ) );
		}
		if ( ! self::pkce_ok( $verifier, (string) $data['code_challenge'] ) ) {
			return new WP_Error( 'invalid_grant', __( 'PKCE check failed: code_verifier does not match.', 'cordwp' ) );
		}
		if ( '' !== $resource_url && ! Discovery::is_our_resource( $resource_url ) ) {
			return new WP_Error( 'invalid_target', __( 'Tokens are only issued for this site\'s MCP endpoint.', 'cordwp' ) );
		}
		$user = get_userdata( (int) $data['user_id'] );
		if ( ! $user ) {
			return new WP_Error( 'invalid_grant', __( 'The user who approved this app no longer exists.', 'cordwp' ) );
		}

		// Single use, decided by the database: of two concurrent exchanges only one claims the row.
		$grant_id = strtolower( wp_generate_password( 32, false, false ) );
		if ( ! self::claim_code( $code_hash, $grant_id ) ) {
			$state = $wpdb->get_var( $wpdb->prepare( 'SELECT used FROM %i WHERE code_hash = %s', Schema::codes(), $code_hash ) );
			// Still fresh means it expired a moment ago; anything else is a second use.
			return null === $state || self::CODE_FRESH === (int) $state ? $invalid : self::replayed( $code_hash );
		}

		$tokens = self::issue( $grant_id, $client_id, (int) $data['user_id'], (string) $data['scope'], (string) $data['resource'] );

		// A replay that arrived while the tokens were being issued has marked the code: revoke them too.
		$state = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT used FROM %i WHERE code_hash = %s', Schema::codes(), $code_hash ) );
		if ( self::CODE_USED !== $state ) {
			self::revoke_grant( $grant_id );
			return new WP_Error( 'invalid_grant', __( 'This sign-in code was already used, so the connection made with it was ended for safety. Start the connection again.', 'cordwp' ) );
		}
		return $tokens;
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
		$access  = self::random( 'cordwp_a_' );
		$refresh = self::random( 'cordwp_r_' );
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
			return new WP_Error( 'invalid_request', __( 'refresh_token is missing.', 'cordwp' ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE refresh_hash = %s', Schema::tokens(), self::hash( $refresh ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $row ) {
			return new WP_Error( 'invalid_grant', __( 'The refresh token is not valid. Connect the app again.', 'cordwp' ) );
		}
		if ( self::ROTATED === (int) $row['revoked'] ) {
			// Someone presented an old refresh token: assume it leaked and end the whole sign-in.
			self::revoke_grant( (string) $row['grant_id'] );
			return new WP_Error( 'invalid_grant', __( 'This refresh token was already used, so the connection was ended for safety. Connect the app again.', 'cordwp' ) );
		}
		if ( self::ACTIVE !== (int) $row['revoked'] || strtotime( (string) $row['refresh_expires'] . ' UTC' ) < time() ) {
			return new WP_Error( 'invalid_grant', __( 'The connection ended. Connect the app again.', 'cordwp' ) );
		}
		if ( ! hash_equals( (string) $row['client_id'], $client_id ) ) {
			return new WP_Error( 'invalid_grant', __( 'The refresh token was issued to another app.', 'cordwp' ) );
		}
		if ( '' !== $resource_url && ! Discovery::is_our_resource( $resource_url ) ) {
			return new WP_Error( 'invalid_target', __( 'Tokens are only issued for this site\'s MCP endpoint.', 'cordwp' ) );
		}
		if ( ! get_userdata( (int) $row['user_id'] ) ) {
			self::revoke_grant( (string) $row['grant_id'] );
			return new WP_Error( 'invalid_grant', __( 'The user who approved this app no longer exists.', 'cordwp' ) );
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
			return new WP_Error( 'invalid_grant', __( 'The refresh token was just used. Try again.', 'cordwp' ) );
		}

		return self::issue( (string) $row['grant_id'], (string) $row['client_id'], (int) $row['user_id'], (string) $row['scope'], (string) $row['resource'] );
	}

	/**
	 * Looks up a valid access token.
	 *
	 * @return array<string, mixed>|null Token row.
	 */
	public static function validate_access( string $token ): ?array {
		if ( ! str_starts_with( $token, 'cordwp_a_' ) || strlen( $token ) > 100 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE access_hash = %s', Schema::tokens(), self::hash( $token ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
		$col  = str_starts_with( $token, 'cordwp_r_' ) ? 'refresh_hash' : 'access_hash';
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, grant_id, client_id FROM %i WHERE %i = %s', Schema::tokens(), $col, $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
		$count = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = %d WHERE grant_id = %s', Schema::tokens(), self::REVOKED, $grant_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $count;
	}

	/**
	 * Drops rows whose refresh token expired more than a day ago (rotated rows stay until
	 * then, to catch reuse), and codes that expired more than a day ago (kept that long so
	 * a late replay still revokes its grant).
	 */
	public static function cleanup(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE refresh_expires < %s', Schema::tokens(), $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires < %s', Schema::codes(), $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
