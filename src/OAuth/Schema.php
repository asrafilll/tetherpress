<?php
/**
 * OAuth tables. Kept apart from Install so the OAuth schema versions on its own.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\OAuth;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin tables named from $wpdb->prefix; values are always prepared.

final class Schema {

	public const VERSION = '2';
	private const OPTION = 'cordwp_oauth_db_version';

	public static function clients(): string {
		global $wpdb;
		return $wpdb->prefix . 'cordwp_oauth_clients';
	}

	public static function tokens(): string {
		global $wpdb;
		return $wpdb->prefix . 'cordwp_oauth_tokens';
	}

	public static function codes(): string {
		global $wpdb;
		return $wpdb->prefix . 'cordwp_oauth_codes';
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) !== self::VERSION ) {
			self::create();
		}
	}

	public static function create(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$clients = self::clients();
		$tokens  = self::tokens();
		$codes   = self::codes();

		// One row per registered app. source: 'dcr' (registered here) or 'cimd' (client ID metadata document).
		dbDelta(
			"CREATE TABLE {$clients} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(191) NOT NULL,
				client_name varchar(200) NOT NULL DEFAULT '',
				client_uri varchar(255) NOT NULL DEFAULT '',
				logo_uri varchar(255) NOT NULL DEFAULT '',
				redirect_uris text NOT NULL,
				source varchar(10) NOT NULL DEFAULT 'dcr',
				created datetime NOT NULL,
				authorized datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id (client_id),
				KEY created (created)
			) {$charset};"
		);

		// One row per issued token pair. Rows that share grant_id belong to one sign-in;
		// refreshing adds a row and marks the old one rotated. Only sha256 hashes are stored.
		dbDelta(
			"CREATE TABLE {$tokens} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_id char(32) NOT NULL,
				grant_id char(32) NOT NULL,
				client_id varchar(191) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				scope varchar(191) NOT NULL DEFAULT '',
				resource varchar(255) NOT NULL DEFAULT '',
				access_hash char(64) NOT NULL,
				refresh_hash char(64) NOT NULL DEFAULT '',
				created datetime NOT NULL,
				last_used datetime NULL,
				expires datetime NOT NULL,
				refresh_expires datetime NULL,
				revoked tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY token_id (token_id),
				KEY access_hash (access_hash),
				KEY refresh_hash (refresh_hash),
				KEY grant_id (grant_id),
				KEY user_id (user_id)
			) {$charset};"
		);

		// One row per authorization code (sha256 hash only). Codes live 60 seconds and work once:
		// the exchange claims a row with one UPDATE … WHERE used = 0 and checks the affected rows,
		// so two concurrent exchanges cannot both succeed, whatever object cache the site runs.
		// used: 0 = fresh, 1 = exchanged, 2 = presented again (its grant is revoked).
		dbDelta(
			"CREATE TABLE {$codes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				code_hash char(64) NOT NULL,
				data longtext NOT NULL,
				expires datetime NOT NULL,
				used tinyint(1) NOT NULL DEFAULT 0,
				grant_id char(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY code_hash (code_hash),
				KEY expires (expires)
			) {$charset};"
		);

		update_option( self::OPTION, self::VERSION, false );
	}

	/** True when every OAuth table exists. */
	public static function exists(): bool {
		global $wpdb;
		foreach ( array( self::clients(), self::tokens(), self::codes() ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::clients() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::tokens() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::codes() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( self::OPTION );
	}
}
