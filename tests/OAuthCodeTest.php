<?php
/**
 * OAuth authorization codes: single use decided by the database, and a replay
 * revokes the tokens the code issued (RFC 6749 section 4.1.2).
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\OAuth\Schema;
use CordWP\OAuth\Tokens;

/**
 * @covers \CordWP\OAuth\Tokens
 */
final class OAuthCodeTest extends TestCase {

	private const CLIENT   = 'cordwp_testclient';
	private const REDIRECT = 'https://app.example/callback';

	private int $user;

	public function set_up(): void {
		parent::set_up();
		Schema::maybe_upgrade();
		$this->user = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * A code plus its PKCE verifier.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function code(): array {
		$verifier  = str_repeat( 'v', 43 ) . wp_generate_password( 10, false, false );
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$code      = Tokens::create_code(
			array(
				'client_id'          => self::CLIENT,
				'redirect_uri'       => self::REDIRECT,
				'redirect_uri_given' => true,
				'code_challenge'     => $challenge,
				'resource'           => '',
				'scope'              => '',
				'user_id'            => $this->user,
			)
		);
		return array( $code, $verifier );
	}

	/** @return array<string, mixed>|\WP_Error */
	private function exchange( string $code, string $verifier ) {
		return Tokens::exchange_code( $code, self::CLIENT, self::REDIRECT, $verifier, '' );
	}

	public function test_code_is_stored_as_a_hash_in_its_table(): void {
		global $wpdb;
		list( $code ) = $this->code();
		$this->assertStringStartsWith( 'cordwp_c_', $code );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s', Schema::codes(), Tokens::hash( $code ) ), ARRAY_A );
		$this->assertIsArray( $row );
		$this->assertSame( Tokens::CODE_FRESH, (int) $row['used'] );
		$this->assertStringNotContainsString( $code, (string) $row['data'] );
		$this->assertFalse( get_transient( 'cordwp_oauth_code_' . substr( Tokens::hash( $code ), 0, 48 ) ), 'codes no longer live in transients' );
	}

	public function test_second_exchange_fails_and_revokes_the_first_tokens(): void {
		list( $code, $verifier ) = $this->code();

		$first = $this->exchange( $code, $verifier );
		$this->assertIsArray( $first, is_wp_error( $first ) ? $first->get_error_message() : '' );
		$this->assertNotNull( Tokens::validate_access( (string) $first['access_token'] ) );

		$second = $this->exchange( $code, $verifier );
		$this->assertWPError( $second );
		$this->assertSame( 'invalid_grant', $second->get_error_code() );

		$this->assertNull( Tokens::validate_access( (string) $first['access_token'] ), 'the replay revoked the first access token' );
		$refreshed = Tokens::refresh( (string) $first['refresh_token'], self::CLIENT, '' );
		$this->assertWPError( $refreshed, 'the replay revoked the first refresh token' );
	}

	public function test_concurrent_exchanges_only_one_claims_the_code(): void {
		list( $code, $verifier ) = $this->code();
		$hash                    = Tokens::hash( $code );

		// Both requests read the fresh row; then both try to claim it. The database lets one through.
		$this->assertTrue( Tokens::claim_code( $hash, str_repeat( 'a', 32 ) ) );
		$this->assertFalse( Tokens::claim_code( $hash, str_repeat( 'b', 32 ) ) );

		// The request that lost the claim is told the code was used, and gets no tokens.
		$loser = $this->exchange( $code, $verifier );
		$this->assertWPError( $loser );
		$this->assertSame( 'invalid_grant', $loser->get_error_code() );
	}

	public function test_replay_during_issue_revokes_the_winner(): void {
		global $wpdb;
		list( $code, $verifier ) = $this->code();
		$hash                    = Tokens::hash( $code );

		// The winner claims, then a replay marks the code before the winner checks it again.
		$self = $this;
		add_filter(
			'query',
			static function ( $query ) use ( $self, $hash, $wpdb ) {
				static $done = false;
				if ( ! $done && is_string( $query ) && str_starts_with( ltrim( $query ), 'INSERT INTO `' . Schema::tokens() . '`' ) ) {
					$done = true;
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = %d WHERE code_hash = %s', Schema::codes(), Tokens::CODE_REPLAYED, $hash ) );
					$self->addToAssertionCount( 1 );
				}
				return $query;
			}
		);
		$winner = $this->exchange( $code, $verifier );
		$this->assertWPError( $winner, 'tokens issued from a replayed code are not handed out' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND revoked = %d', Schema::tokens(), $this->user, Tokens::ACTIVE ) ) );
	}

	public function test_bad_verifier_does_not_burn_the_code(): void {
		list( $code, $verifier ) = $this->code();
		$bad                     = $this->exchange( $code, str_repeat( 'x', 43 ) );
		$this->assertWPError( $bad );
		$good = $this->exchange( $code, $verifier );
		$this->assertIsArray( $good, is_wp_error( $good ) ? $good->get_error_message() : '' );
	}

	public function test_expired_code_is_refused(): void {
		global $wpdb;
		list( $code, $verifier ) = $this->code();
		$wpdb->update( Schema::codes(), array( 'expires' => gmdate( 'Y-m-d H:i:s', time() - 5 ) ), array( 'code_hash' => Tokens::hash( $code ) ) );
		$this->assertWPError( $this->exchange( $code, $verifier ) );
		$this->assertFalse( Tokens::claim_code( Tokens::hash( $code ), str_repeat( 'c', 32 ) ) );
	}
}
