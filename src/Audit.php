<?php
/**
 * Audit log of agent calls. Inputs are redacted and truncated before storage.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

final class Audit {

	private const SECRET_KEY_PATTERN = '/pass|secret|token|api[_-]?key|auth|cookie|salt|private/i';
	private const MAX_INPUT_BYTES    = 4000;

	/** @var int[] Audit row ids of executions in progress (nested calls stack). */
	private static array $stack = array();

	public static function register(): void {
		add_action( 'wp_before_execute_ability', array( self::class, 'before' ), 10, 2 );
		add_action( 'wp_after_execute_ability', array( self::class, 'after' ), 10, 3 );
	}

	/** @param mixed $input */
	public static function before( string $name, $input ): void {
		if ( ! Gate::is_agent_request() || str_starts_with( $name, 'mcp-adapter/' ) ) {
			return;
		}
		RateLimit::hit( get_current_user_id() );
		self::$stack[] = self::insert( $name, 'started', '', $input );
	}

	/**
	 * @param mixed $input
	 * @param mixed $result
	 */
	public static function after( string $name, $input, $result ): void {
		if ( ! Gate::is_agent_request() || str_starts_with( $name, 'mcp-adapter/' ) || ! self::$stack ) {
			return;
		}
		$id = array_pop( self::$stack );
		global $wpdb;
		$wpdb->update( Install::table( 'audit' ), array( 'status' => 'done' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
	}

	/** @param mixed $input */
	private static function insert( string $name, string $status, string $detail, $input ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Install::table( 'audit' ),
			array(
				'ability'    => $name,
				'tier'       => Gate::tier( $name ),
				'user_id'    => get_current_user_id(),
				'status'     => $status,
				'detail'     => substr( $detail, 0, 255 ),
				'input'      => self::redact( $input ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** @param mixed $input */
	public static function redact( $input ): string {
		$clean = self::mask( $input );
		$json  = (string) wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( strlen( $json ) > self::MAX_INPUT_BYTES ) {
			$json = substr( $json, 0, self::MAX_INPUT_BYTES ) . '…[truncated]';
		}
		return $json;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function mask( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && preg_match( self::SECRET_KEY_PATTERN, $key ) ) {
				$value[ $key ] = '[redacted]';
				continue;
			}
			$value[ $key ] = self::mask( $item );
		}
		return $value;
	}
}
