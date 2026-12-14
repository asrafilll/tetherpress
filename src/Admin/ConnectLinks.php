<?php
/**
 * What the "Connect an AI" screen offers for each app, from TetherPress\Connect\Links.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Connect\Links;
use TetherPress\OAuth\Discovery;

/**
 * Shapes the connect links for the React app.
 */
final class ConnectLinks {

	/** Order of the app grid. */
	public const ORDER = array( 'claude', 'chatgpt', 'gemini', 'cursor', 'vscode', 'codex', 'claude-code', 'other' );

	/** @return array<string, mixed> */
	public static function all(): array {
		$mcp   = Discovery::mcp_url();
		$links = Links::all( $mcp, (string) get_bloginfo( 'name' ) );
		$keys  = array_values( array_unique( array_merge( array_intersect( self::ORDER, array_keys( $links ) ), array_keys( $links ) ) ) );

		$clients = array();
		foreach ( $keys as $key ) {
			$link      = $links[ $key ];
			$clients[] = array(
				'key'        => (string) $key,
				'name'       => (string) $link['name'],
				'url'        => (string) ( $link['url'] ?? '' ),
				'config'     => (string) $link['config'],
				'key_config' => (string) $link['key_config'],
				'steps'      => array_values( array_map( 'strval', (array) $link['steps'] ) ),
				'cloud'      => (bool) $link['cloud'],
				'reachable'  => (bool) $link['reachable'],
			);
		}

		return array(
			'mcp_url'  => $mcp,
			'local'    => Links::is_local_url( $mcp ),
			'username' => wp_get_current_user()->user_login,
			'clients'  => $clients,
		);
	}
}
