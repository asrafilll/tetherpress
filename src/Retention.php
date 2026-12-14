<?php
/**
 * Daily clean-up of old change history and activity rows.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

/**
 * Deletes journal and audit rows older than tetherpress_history_days.
 */
final class Retention {

	public const HOOK = 'tetherpress_prune_history';

	/** Rows deleted per query, so big tables do not lock for long. */
	private const BATCH = 2000;

	/** Hooks the cron job and makes sure it is scheduled. */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/** Schedules the daily job once. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/** Removes the scheduled job. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** Cron callback. */
	public static function run(): void {
		self::prune();
	}

	/**
	 * Deletes rows older than the retention window.
	 *
	 * @param int|null $days Override the setting (tests, WP-CLI).
	 * @return array{changes: int, audit: int} Rows deleted per table.
	 */
	public static function prune( $days = null ): array {
		global $wpdb;
		$days   = null === $days ? Settings::history_days() : max( 1, (int) $days );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$done   = array(
			'changes' => 0,
			'audit'   => 0,
		);

		foreach ( array_keys( $done ) as $name ) {
			$table = Install::table( $name );
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table name from $wpdb->prefix.
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT %d", $cutoff, self::BATCH ) );
				$deleted = is_int( $deleted ) ? $deleted : 0;

				$done[ $name ] += $deleted;
			} while ( self::BATCH === $deleted );
		}

		return $done;
	}
}
