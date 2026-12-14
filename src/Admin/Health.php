<?php
/**
 * Health check for the admin screens, from TetherPress\Health\Checks.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Health\Checks;
use WP_Error;

/**
 * Adds the summary the Health check screen shows.
 */
final class Health {

	private const STAMP = 'tetherpress_health_checked';

	/**
	 * @return array{checks: array<int, array<string, mixed>>, checked_at: string, passed: int, total: int, fixed: string[]}
	 */
	public static function checks( bool $fresh ): array {
		$checks = Checks::run( $fresh );
		$stamp  = (int) get_option( self::STAMP, 0 );
		if ( $fresh || ! $stamp ) {
			$stamp = time();
			update_option( self::STAMP, $stamp, false );
		}
		return array(
			'checks'     => array_values( $checks ),
			'checked_at' => Time::day( gmdate( 'Y-m-d H:i:s', $stamp ) )['long'],
			'passed'     => count( array_filter( $checks, static fn( $c ) => 'ok' === $c['status'] ) ),
			'total'      => count( $checks ),
			// Fixes that changed a file and can be taken back.
			'fixed'      => Checks::is_fixed( 'authorization_header' ) ? array( 'authorization_header' ) : array(),
		);
	}

	/** @return true|WP_Error */
	public static function fix( string $id ) {
		return Checks::fix( $id );
	}

	/** @return true|WP_Error */
	public static function unfix( string $id ) {
		return Checks::unfix( $id );
	}
}
