<?php
/**
 * Connected AI apps for the admin screens, from TetherPress\OAuth\Connections.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\OAuth\Connections;
use WP_Error;

/**
 * Names, colours and change counts for connected apps.
 */
final class Apps {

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

	/** Which known app a client name or key label means. The app named first wins: "Bagas laptop — Cursor + Claude Code" is Cursor. */
	public static function key_for( string $name ): string {
		$n        = strtolower( $name );
		$map      = array(
			'claude code'        => 'claude-code',
			'claude-code'        => 'claude-code',
			'claude'             => 'claude',
			'chatgpt'            => 'chatgpt',
			'openai'             => 'chatgpt',
			'codex'              => 'codex',
			'cursor'             => 'cursor',
			'gemini'             => 'gemini',
			'vs code'            => 'vscode',
			'vscode'             => 'vscode',
			'visual studio code' => 'vscode',
			'copilot'            => 'vscode',
			'zed'                => 'zed',
			'windsurf'           => 'windsurf',
		);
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
	 * Display name and colour for an app.
	 *
	 * @return array{key: string, name: string, color: string}
	 */
	public static function identity( string $client_name ): array {
		$key = self::key_for( $client_name );
		if ( 'other' !== $key ) {
			return array(
				'key'   => $key,
				'name'  => self::KNOWN[ $key ][0],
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
	 * Every connection with its app identity, change count and last-use time.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function connections(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$out = array();
		foreach ( Connections::all() as $c ) {
			$out[] = array(
				'id'          => $c['id'],
				'type'        => $c['type'],
				'client_name' => $c['client_name'],
				'app'         => self::identity( $c['client_name'] ),
				'user_id'     => $c['user_id'],
				'user_name'   => $c['user_name'],
				'label'       => $c['label'],
				'created'     => self::timestamp( $c['created'] ),
				'last_used'   => self::timestamp( $c['last_used'] ),
				'changes'     => ChangeLog::count_for( $c['user_id'], $c['client_name'] ),
			);
		}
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
	 * Which app made a journal or activity entry (both record the app's name as `client`).
	 *
	 * @param array<string, mixed> $entry Journal or audit entry.
	 * @return array{key: string, name: string, color: string}
	 */
	public static function for_entry( array $entry ): array {
		return self::identity( (string) ( $entry['client'] ?? '' ) );
	}

	/** @return true|WP_Error */
	public static function revoke( string $id ) {
		$ok = Connections::revoke( $id );
		self::flush();
		return $ok ? true : new WP_Error( 'tetherpress_revoke_failed', __( 'Could not disconnect this app. It may already be gone.', 'tetherpress' ), array( 'status' => 404 ) );
	}

	/**
	 * Creates an app key for a user.
	 *
	 * @return array{password: string, id: string}|WP_Error
	 */
	public static function create_key( int $user_id, string $label ) {
		$res = Connections::create_key( $user_id, $label );
		self::flush();
		if ( ! empty( $res['error'] ) || '' === $res['id'] ) {
			return new WP_Error( 'tetherpress_key_failed', (string) ( $res['error'] ?? __( 'Could not create the key.', 'tetherpress' ) ), array( 'status' => 400 ) );
		}
		return array(
			'password' => $res['password'],
			'id'       => $res['id'],
		);
	}

	/** UTC 'Y-m-d H:i:s' to a timestamp. */
	private static function timestamp( ?string $utc ): ?int {
		if ( null === $utc || '' === $utc ) {
			return null;
		}
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? null : $ts;
	}
}
