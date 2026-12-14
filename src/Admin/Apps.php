<?php
/**
 * Connected AI apps. Uses the OAuth engineer's Connections class when present,
 * otherwise falls back to application passwords (keys), which always exist.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use WP_Error;

final class Apps {

	private const OAUTH = '\\TetherPress\\OAuth\\Connections';

	/** @var array<int, array<string, mixed>>|null */
	private static ?array $cache = null;

	/** Known apps: key => [name, brand colour]. Colours are used for the small app dots. */
	public const KNOWN = array(
		'claude-code' => array( 'Claude Code', '#D97757' ),
		'claude'      => array( 'Claude', '#D97757' ),
		'chatgpt'     => array( 'ChatGPT', '#10A37F' ),
		'codex'       => array( 'Codex', '#14161A' ),
		'cursor'      => array( 'Cursor', '#14161A' ),
		'gemini'      => array( 'Gemini CLI', '#4285F4' ),
		'vscode'      => array( 'VS Code', '#007ACC' ),
		'zed'         => array( 'Zed', '#084CCF' ),
		'windsurf'    => array( 'Windsurf', '#0B9A8D' ),
	);

	public static function has_oauth(): bool {
		return class_exists( self::OAUTH ) && method_exists( self::OAUTH, 'all' );
	}

	/** Matches an app key from any client name or key label ("Bagas laptop — Cursor"). */
	public static function key_for( string $name ): string {
		$n = strtolower( $name );
		$map = array(
			'claude code' => 'claude-code',
			'claude-code' => 'claude-code',
			'claude'      => 'claude',
			'chatgpt'     => 'chatgpt',
			'openai'      => 'chatgpt',
			'codex'       => 'codex',
			'cursor'      => 'cursor',
			'gemini'      => 'gemini',
			'vs code'     => 'vscode',
			'vscode'      => 'vscode',
			'copilot'     => 'vscode',
			'zed'         => 'zed',
			'windsurf'    => 'windsurf',
		);
		// The app named first wins: "Bagas laptop — Cursor + Claude Code" is Cursor.
		$best     = 'other';
		$best_pos = PHP_INT_MAX;
		foreach ( $map as $needle => $key ) {
			$pos = strpos( $n, $needle );
			if ( false !== $pos && $pos < $best_pos ) {
				$best     = $key;
				$best_pos = $pos;
			}
		}
		return $best;
	}

	/**
	 * @return array{key: string, name: string, color: string}
	 */
	public static function identity( string $client_name ): array {
		$key = self::key_for( $client_name );
		if ( isset( self::KNOWN[ $key ] ) ) {
			return array(
				'key'   => $key,
				'name'  => 'other' === $key ? $client_name : self::KNOWN[ $key ][0],
				'color' => self::KNOWN[ $key ][1],
			);
		}
		return array(
			'key'   => 'other',
			'name'  => '' !== trim( $client_name ) ? $client_name : __( 'AI app', 'tetherpress' ),
			'color' => '#5B6170',
		);
	}

	/**
	 * Every connection, normalised.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function connections(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$raw = array();
		if ( self::has_oauth() ) {
			$all = call_user_func( array( self::OAUTH, 'all' ) );
			$raw = is_array( $all ) ? $all : array();
		} else {
			$raw = self::keys_fallback();
		}

		$out = array();
		foreach ( $raw as $c ) {
			$c       = (array) $c;
			$user_id = (int) ( $c['user_id'] ?? 0 );
			$user    = $user_id ? get_userdata( $user_id ) : false;
			$type    = 'oauth' === ( $c['type'] ?? '' ) ? 'oauth' : 'key';
			$label   = (string) ( $c['label'] ?? '' );
			$client  = (string) ( $c['client_name'] ?? '' );
			if ( '' === $client ) {
				$guess  = self::key_for( $label );
				$client = 'other' === $guess ? __( 'Another app', 'tetherpress' ) : self::KNOWN[ $guess ][0];
			}
			$out[] = array(
				'id'          => (string) ( $c['id'] ?? '' ),
				'type'        => $type,
				'client_name' => $client,
				'app'         => self::identity( $client ),
				'user_id'     => $user_id,
				'user_name'   => (string) ( $c['user_name'] ?? ( $user ? $user->display_name : '' ) ),
				'label'       => $label,
				'created'     => self::timestamp( $c['created'] ?? null ),
				'last_used'   => self::timestamp( $c['last_used'] ?? null ),
				'changes'     => isset( $c['changes'] ) ? (int) $c['changes'] : null,
			);
		}

		// Count changes per person when an app can be told apart by its user.
		$per_user = array_count_values( array_column( $out, 'user_id' ) );
		foreach ( $out as &$conn ) {
			if ( null === $conn['changes'] && 1 === ( $per_user[ $conn['user_id'] ] ?? 0 ) ) {
				$conn['changes'] = ChangeLog::count_for_user( (int) $conn['user_id'] );
			}
		}
		unset( $conn );

		usort( $out, static fn( $a, $b ) => ( $b['last_used'] ?? 0 ) <=> ( $a['last_used'] ?? 0 ) );
		self::$cache = $out;
		return $out;
	}

	public static function flush(): void {
		self::$cache = null;
	}

	/** @return array<string, mixed>|null */
	public static function find( string $id ): ?array {
		foreach ( self::connections() as $c ) {
			if ( $c['id'] === $id ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Which app made a change. Uses the journal's client name when it has one,
	 * then the person's only connection, then a generic label.
	 *
	 * @param array<string, mixed> $entry
	 * @return array{key: string, name: string, color: string}
	 */
	public static function for_entry( array $entry ): array {
		foreach ( array( 'client_name', 'client', 'app' ) as $field ) {
			if ( ! empty( $entry[ $field ] ) && is_string( $entry[ $field ] ) ) {
				return self::identity( $entry[ $field ] );
			}
		}
		$user_id = (int) ( $entry['user_id'] ?? 0 );
		$mine    = array_values( array_filter( self::connections(), static fn( $c ) => $c['user_id'] === $user_id ) );
		if ( 1 === count( $mine ) ) {
			return $mine[0]['app'];
		}
		return self::identity( '' );
	}

	/** @return true|WP_Error */
	public static function revoke( string $id ) {
		if ( self::has_oauth() && method_exists( self::OAUTH, 'revoke' ) ) {
			$ok = call_user_func( array( self::OAUTH, 'revoke' ), $id );
			self::flush();
			return $ok ? true : new WP_Error( 'tetherpress_revoke_failed', __( 'Could not disconnect this app. It may already be gone.', 'tetherpress' ), array( 'status' => 404 ) );
		}
		$parts = explode( ':', $id );
		if ( 3 !== count( $parts ) || 'key' !== $parts[0] ) {
			return new WP_Error( 'tetherpress_unknown_connection', __( 'No connection with that id.', 'tetherpress' ), array( 'status' => 404 ) );
		}
		$done = \WP_Application_Passwords::delete_application_password( (int) $parts[1], $parts[2] );
		self::flush();
		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Creates a key (application password) for the current user.
	 *
	 * @return array{password: string, id: string}|WP_Error
	 */
	public static function create_key( int $user_id, string $label ) {
		if ( self::has_oauth() && method_exists( self::OAUTH, 'create_key' ) ) {
			$res = call_user_func( array( self::OAUTH, 'create_key' ), $user_id, $label );
			self::flush();
			return $res;
		}
		if ( ! wp_is_application_passwords_available_for_user( $user_id ) ) {
			return new WP_Error( 'tetherpress_keys_unavailable', __( 'Keys are turned off on this site. Run the health check to see why.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$res = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => $label ) );
		self::flush();
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'password' => \WP_Application_Passwords::chunk_password( $res[0] ),
			'id'       => 'key:' . $user_id . ':' . $res[1]['uuid'],
		);
	}

	/** @return array<int, array<string, mixed>> */
	private static function keys_fallback(): array {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return array();
		}
		$users = get_users(
			array(
				'meta_key' => \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'   => array( 'ID', 'display_name' ),
				'number'   => 200,
			)
		);
		$out = array();
		foreach ( $users as $u ) {
			foreach ( \WP_Application_Passwords::get_user_application_passwords( (int) $u->ID ) as $item ) {
				$out[] = array(
					'id'          => 'key:' . (int) $u->ID . ':' . $item['uuid'],
					'type'        => 'key',
					'client_name' => '',
					'user_id'     => (int) $u->ID,
					'user_name'   => $u->display_name,
					'created'     => $item['created'] ?? null,
					'last_used'   => $item['last_used'] ?? null,
					'label'       => (string) $item['name'],
				);
			}
		}
		return $out;
	}

	/** @param mixed $value */
	private static function timestamp( $value ): ?int {
		if ( null === $value || '' === $value || 0 === $value ) {
			return null;
		}
		if ( is_numeric( $value ) ) {
			return (int) $value;
		}
		$ts = strtotime( (string) $value );
		return false === $ts ? null : $ts;
	}
}
