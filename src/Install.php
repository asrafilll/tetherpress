<?php
/**
 * Database tables and activation.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

final class Install {

	public const DB_VERSION = '1';

	public static function activate(): void {
		self::create_tables();
		Settings::lock_to_current_site();
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'tetherpress_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
		}
	}

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'tetherpress_' . $name;
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$changes = self::table( 'changes' );
		$audit   = self::table( 'audit' );
		$rate    = self::table( 'rate' );

		// One row per object touched. Rows that share change_set were written by one ability call.
		dbDelta(
			"CREATE TABLE {$changes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				change_set char(36) NOT NULL,
				ability varchar(191) NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_type varchar(20) NOT NULL,
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_key varchar(191) NOT NULL DEFAULT '',
				existed tinyint(1) NOT NULL DEFAULT 1,
				before_value longtext NULL,
				created_at datetime NOT NULL,
				undone_at datetime NULL,
				PRIMARY KEY  (id),
				KEY change_set (change_set),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$audit} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				ability varchar(191) NOT NULL,
				tier varchar(10) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(10) NOT NULL,
				detail varchar(255) NOT NULL DEFAULT '',
				input text NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY ability (ability)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$rate} (
				bucket varchar(64) NOT NULL,
				hits int(10) unsigned NOT NULL DEFAULT 0,
				expires_at int(10) unsigned NOT NULL,
				PRIMARY KEY  (bucket)
			) {$charset};"
		);

		update_option( 'tetherpress_db_version', self::DB_VERSION, false );
	}
}
