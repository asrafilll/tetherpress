<?php
/**
 * Dates for people, in the site's time zone. Journal and log times are stored in UTC.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

final class Time {

	private static function ts( string $utc ): int {
		if ( '' === $utc ) {
			return 0;
		}
		if ( is_numeric( $utc ) ) {
			return (int) $utc;
		}
		$utc = rtrim( $utc, 'Z' );
		$ts  = strtotime( str_replace( 'T', ' ', $utc ) . ' UTC' );
		return false === $ts ? 0 : $ts;
	}

	public static function iso( string $utc ): string {
		$ts = self::ts( $utc );
		return $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : '';
	}

	public static function sortable( string $utc ): string {
		$ts = self::ts( $utc );
		return $ts ? gmdate( 'YmdHis', $ts ) : '0';
	}

	public static function time( string $utc ): string {
		$ts = self::ts( $utc );
		return $ts ? (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $ts ) : '';
	}

	/** "14:32" today, "Yesterday", otherwise a short date. */
	public static function short( string $utc ): string {
		$ts = self::ts( $utc );
		if ( ! $ts ) {
			return '';
		}
		$day = self::day_key( $ts );
		if ( wp_date( 'Y-m-d' ) === $day ) {
			return self::time( $utc );
		}
		if ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $day ) {
			return __( 'Yesterday', 'tetherpress' );
		}
		return (string) wp_date( _x( 'j M', 'short date in lists', 'tetherpress' ), $ts );
	}

	/**
	 * Day group for lists.
	 *
	 * @return array{key: string, label: string, long: string}
	 */
	public static function day( string $utc ): array {
		$ts  = self::ts( $utc );
		$key = $ts ? self::day_key( $ts ) : '';
		if ( wp_date( 'Y-m-d' ) === $key ) {
			$label = __( 'Today', 'tetherpress' );
			/* translators: %s: time. */
			$long = sprintf( __( 'Today at %s', 'tetherpress' ), self::time( $utc ) );
		} elseif ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $key ) {
			$label = __( 'Yesterday', 'tetherpress' );
			/* translators: %s: time. */
			$long = sprintf( __( 'Yesterday at %s', 'tetherpress' ), self::time( $utc ) );
		} else {
			$label = $ts ? (string) wp_date( (string) get_option( 'date_format', 'F j, Y' ), $ts ) : '';
			/* translators: 1: date, 2: time. */
			$long = $ts ? sprintf( __( '%1$s at %2$s', 'tetherpress' ), $label, self::time( $utc ) ) : '';
		}
		return array(
			'key'   => $key,
			'label' => $label,
			'long'  => $long,
		);
	}

	private static function day_key( int $ts ): string {
		return (string) wp_date( 'Y-m-d', $ts );
	}

	/** "Active now", "14 min ago", "Yesterday", "41 days ago". */
	public static function ago( ?int $ts ): string {
		if ( ! $ts ) {
			return __( 'Not used yet', 'tetherpress' );
		}
		$diff = time() - $ts;
		if ( $diff < 10 * MINUTE_IN_SECONDS ) {
			return __( 'Active now', 'tetherpress' );
		}
		if ( $diff < HOUR_IN_SECONDS ) {
			/* translators: %d: minutes. */
			return sprintf( __( '%d min ago', 'tetherpress' ), (int) floor( $diff / MINUTE_IN_SECONDS ) );
		}
		if ( wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d' ) ) {
			/* translators: %d: hours. */
			return sprintf( _n( '%d hour ago', '%d hours ago', (int) floor( $diff / HOUR_IN_SECONDS ), 'tetherpress' ), (int) floor( $diff / HOUR_IN_SECONDS ) );
		}
		if ( wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) ) {
			return __( 'Yesterday', 'tetherpress' );
		}
		$days = max( 2, (int) floor( $diff / DAY_IN_SECONDS ) );
		/* translators: %d: days. */
		return sprintf( _n( '%d day ago', '%d days ago', $days, 'tetherpress' ), $days );
	}
}
