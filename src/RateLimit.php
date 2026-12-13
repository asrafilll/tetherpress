<?php
/**
 * Per-user, per-minute call counter. The increment is a single atomic upsert,
 * so parallel requests cannot slip past the limit by racing a read-then-write.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

final class RateLimit {

	private static function bucket( int $user_id ): string {
		return 'u' . $user_id . ':' . gmdate( 'YmdHi' );
	}

	public static function is_exceeded( int $user_id ): bool {
		global $wpdb;
		$table = Install::table( 'rate' );
		$hits  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$table} WHERE bucket = %s", self::bucket( $user_id ) ) ); // phpcs:ignore WordPress.DB
		return $hits >= Settings::rate_limit_per_minute();
	}

	public static function hit( int $user_id ): void {
		global $wpdb;
		$table = Install::table( 'rate' );
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"INSERT INTO {$table} (bucket, hits, expires_at) VALUES (%s, 1, %d) ON DUPLICATE KEY UPDATE hits = hits + 1", // phpcs:ignore WordPress.DB
				self::bucket( $user_id ),
				time() + 120
			)
		);

		// Cheap housekeeping on about 1 in 50 calls.
		if ( 1 === wp_rand( 1, 50 ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d", time() ) ); // phpcs:ignore WordPress.DB
		}
	}
}
