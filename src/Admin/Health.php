<?php
/**
 * Health check. Uses \TetherPress\Health\Checks when present; otherwise runs a
 * small set of local checks that need no network access.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Install;
use TetherPress\Settings;
use WP_Error;

final class Health {

	private const CHECKS    = '\\TetherPress\\Health\\Checks';
	private const TRANSIENT = 'tetherpress_admin_health';

	/**
	 * @return array{checks: array<int, array<string, mixed>>, checked_at: string, passed: int, total: int}
	 */
	public static function checks( bool $fresh ): array {
		if ( class_exists( self::CHECKS ) && method_exists( self::CHECKS, 'run' ) ) {
			$raw = (array) call_user_func( array( self::CHECKS, 'run' ), $fresh );
			$checks = array();
			foreach ( $raw as $c ) {
				$c        = (array) $c;
				$status   = in_array( $c['status'] ?? '', array( 'ok', 'warn', 'fail' ), true ) ? $c['status'] : 'warn';
				$checks[] = array(
					'id'     => (string) ( $c['id'] ?? '' ),
					'status' => $status,
					'title'  => (string) ( $c['title'] ?? '' ),
					'detail' => (string) ( $c['detail'] ?? '' ),
					'fix'    => isset( $c['fix'] ) && '' !== $c['fix'] ? (string) $c['fix'] : null,
					'help'   => isset( $c['help'] ) ? (string) $c['help'] : null,
				);
			}
			$stamp = (int) get_option( 'tetherpress_health_checked', 0 );
			if ( $fresh || ! $stamp ) {
				$stamp = time();
				update_option( 'tetherpress_health_checked', $stamp, false );
			}
			return self::summary( $checks, $stamp );
		}

		$cached = get_transient( self::TRANSIENT );
		if ( ! $fresh && is_array( $cached ) && isset( $cached['checks'], $cached['stamp'] ) ) {
			return self::summary( $cached['checks'], (int) $cached['stamp'] );
		}
		$checks = self::local_checks();
		set_transient(
			self::TRANSIENT,
			array(
				'checks' => $checks,
				'stamp'  => time(),
			),
			HOUR_IN_SECONDS
		);
		return self::summary( $checks, time() );
	}

	/**
	 * @param array<int, array<string, mixed>> $checks
	 * @return array{checks: array<int, array<string, mixed>>, checked_at: string, passed: int, total: int}
	 */
	private static function summary( array $checks, int $stamp ): array {
		return array(
			'checks'     => $checks,
			'checked_at' => Time::day( gmdate( 'Y-m-d H:i:s', $stamp ) )['long'],
			'passed'     => count( array_filter( $checks, static fn( $c ) => 'ok' === $c['status'] ) ),
			'total'      => count( $checks ),
		);
	}

	/** @return true|WP_Error */
	public static function fix( string $id ) {
		delete_transient( self::TRANSIENT );
		if ( class_exists( self::CHECKS ) && method_exists( self::CHECKS, 'fix' ) ) {
			return call_user_func( array( self::CHECKS, 'fix' ), $id );
		}
		if ( 'access' === $id ) {
			update_option( 'tetherpress_enabled', '1' );
			return true;
		}
		return new WP_Error( 'not_implemented', __( 'This can’t be fixed automatically yet.', 'tetherpress' ), array( 'status' => 501 ) );
	}

	/** @return array<int, array<string, mixed>> */
	private static function local_checks(): array {
		global $wpdb, $wp_version;
		$checks = array();

		$checks[] = Settings::is_enabled()
			? self::ok( 'access', __( 'AI access is on', 'tetherpress' ) )
			: array(
				'id'     => 'access',
				'status' => 'warn',
				'title'  => __( 'AI access is paused', 'tetherpress' ),
				'detail' => __( 'AI apps can connect, but nothing they ask will run until you turn access back on.', 'tetherpress' ),
				'fix'    => 'resume',
				'help'   => null,
			);

		$probe    = wp_remote_post(
			rest_url( 'mcp/tetherpress' ),
			array(
				'timeout'   => 5,
				'sslverify' => false,
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => '{}',
			)
		);
		$checks[] = ! is_wp_error( $probe ) && wp_remote_retrieve_response_code( $probe ) > 0 && wp_remote_retrieve_response_code( $probe ) < 500
			? self::ok( 'reach', __( 'AI apps can reach your site', 'tetherpress' ) )
			: array(
				'id'     => 'reach',
				'status' => 'warn',
				'title'  => __( 'Your site couldn’t reach its own AI link', 'tetherpress' ),
				'detail' => __( 'A firewall or your host may block requests to /wp-json/. If AI apps can’t connect, ask your host to allow the REST API.', 'tetherpress' ),
				'fix'    => null,
				'help'   => null,
			);

		$keys     = function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();
		$checks[] = $keys
			? self::ok( 'keys', __( 'App keys work', 'tetherpress' ) )
			: array(
				'id'     => 'keys',
				'status' => 'fail',
				'title'  => __( 'App keys are turned off', 'tetherpress' ),
				'detail' => __( 'A security plugin or your host turned off application passwords, so apps that use a key can’t sign in. Allow application passwords in that plugin, or connect with a sign-in link instead.', 'tetherpress' ),
				'fix'    => null,
				'help'   => null,
			);

		$table   = Install::table( 'changes' );
		$exists  = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB
		$storage = ChangeLog::storage();
		$checks[] = $exists
			? array(
				'id'     => 'history',
				'status' => 'ok',
				/* translators: 1: number of changes, 2: size like "14 MB". */
				'title'  => sprintf( __( 'History is being saved · %1$s changes, %2$s', 'tetherpress' ), number_format_i18n( $storage['count'] ), size_format( max( $storage['bytes'], 0 ), 0 ) ),
				'detail' => '',
				'fix'    => null,
				'help'   => null,
			)
			: array(
				'id'     => 'history',
				'status' => 'fail',
				'title'  => __( 'History isn’t being saved', 'tetherpress' ),
				'detail' => __( 'The history table is missing, so changes can’t be undone. Deactivate and activate TetherPress to create it again.', 'tetherpress' ),
				'fix'    => null,
				'help'   => null,
			);

		$php_ok   = version_compare( PHP_VERSION, '8.1', '>=' );
		$wp_ok    = version_compare( (string) $wp_version, '6.9', '>=' );
		$checks[] = array(
			'id'     => 'versions',
			'status' => $php_ok && $wp_ok ? 'ok' : 'fail',
			/* translators: 1: PHP version, 2: WordPress version. */
			'title'  => sprintf( __( 'PHP %1$s and WordPress %2$s', 'tetherpress' ), preg_replace( '/^(\d+\.\d+).*/', '$1', PHP_VERSION ), $wp_version ),
			'detail' => $php_ok && $wp_ok ? '' : __( 'TetherPress needs PHP 8.1 and WordPress 6.9 or newer. Ask your host to update.', 'tetherpress' ),
			'fix'    => null,
			'help'   => null,
		);

		$https    = str_starts_with( home_url(), 'https://' );
		$checks[] = $https
			? self::ok( 'https', __( 'Your site uses HTTPS', 'tetherpress' ) )
			: array(
				'id'     => 'https',
				'status' => 'warn',
				'title'  => __( 'Your site doesn’t use HTTPS', 'tetherpress' ),
				'detail' => __( 'Most AI apps only connect to sites that start with https://. Ask your host to turn on a free SSL certificate.', 'tetherpress' ),
				'fix'    => null,
				'help'   => null,
			);

		return array_values( array_filter( $checks ) );
	}

	/** @return array<string, mixed> */
	private static function ok( string $id, string $title ): array {
		return array(
			'id'     => $id,
			'status' => 'ok',
			'title'  => $title,
			'detail' => '',
			'fix'    => null,
			'help'   => null,
		);
	}
}
