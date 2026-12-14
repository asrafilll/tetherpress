<?php
/**
 * Database tables, activation and deactivation.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

/**
 * Creates and upgrades the TetherPress tables.
 */
final class Install {

	public const DB_VERSION = '3';

	/** Tables this plugin owns, without prefix. */
	public const TABLES = array( 'changes', 'audit' );

	/** Runs on plugin activation. */
	public static function activate(): void {
		self::create_tables();
		Settings::activate();
		Retention::schedule();
		WeeklyEmail::sync();
	}

	/** Runs on plugin deactivation. Data stays; only scheduled jobs stop. */
	public static function deactivate(): void {
		Retention::unschedule();
		WeeklyEmail::unschedule();
	}

	/** Creates or upgrades tables when the stored schema version is older. */
	public static function maybe_upgrade(): void {
		if ( get_option( 'tetherpress_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
			self::drop_removed();
		}
	}

	/** Removes what older versions created: the rate-limit table and the site lock options. */
	private static function drop_removed(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Table name is built from $wpdb->prefix.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( 'rate' ) );
		foreach ( array( 'tetherpress_site_host', 'tetherpress_allowed_tiers', 'tetherpress_rate_limit', 'tetherpress_tier_overrides' ) as $old ) {
			delete_option( $old );
		}
	}

	/** Full table name with the site prefix. */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'tetherpress_' . $name;
	}

	/** Creates or alters the tables with dbDelta. */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$changes = self::table( 'changes' );
		$audit   = self::table( 'audit' );

		// One row per object touched. Rows that share change_set were written by one ability call.
		// before_value / after_value hold "b64:" + base64(serialize(value)), so stored bytes come back exactly.
		dbDelta(
			"CREATE TABLE {$changes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				change_set char(36) NOT NULL,
				ability varchar(191) NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client varchar(191) NOT NULL DEFAULT '',
				object_type varchar(64) NOT NULL,
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_key varchar(255) NOT NULL DEFAULT '',
				label varchar(255) NOT NULL DEFAULT '',
				existed tinyint(1) NOT NULL DEFAULT 1,
				before_value longtext NULL,
				after_value longtext NULL,
				created_at datetime NOT NULL,
				undone_at datetime NULL,
				undone_by bigint(20) unsigned NOT NULL DEFAULT 0,
				redo_id char(36) NOT NULL DEFAULT '',
				undo_of char(36) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY change_set (change_set),
				KEY created_at (created_at),
				KEY object (object_type,object_id),
				KEY user_id (user_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$audit} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				ability varchar(191) NOT NULL,
				tier varchar(10) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client varchar(191) NOT NULL DEFAULT '',
				status varchar(10) NOT NULL,
				detail varchar(255) NOT NULL DEFAULT '',
				input text NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY ability (ability),
				KEY status (status)
			) {$charset};"
		);

		update_option( 'tetherpress_db_version', self::DB_VERSION, false );
	}
}
