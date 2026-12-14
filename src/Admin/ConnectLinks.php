<?php
/**
 * What the "Connect an AI" screen offers for each app. Uses \TetherPress\Connect\Links
 * when present (one-click sign-in links); otherwise every app connects with a key.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

final class ConnectLinks {

	private const LINKS = '\\TetherPress\\Connect\\Links';

	public const ORDER = array( 'claude', 'chatgpt', 'gemini', 'cursor', 'vscode', 'codex', 'claude-code', 'other' );

	/** @return array<string, mixed> */
	public static function all(): array {
		$mcp  = rest_url( 'mcp/tetherpress' );
		$site = get_bloginfo( 'name' );
		$raw  = array();
		if ( class_exists( self::LINKS ) && method_exists( self::LINKS, 'all' ) ) {
			$raw = (array) call_user_func( array( self::LINKS, 'all' ), $mcp, $site );
		}

		$clients = array();
		foreach ( self::ORDER as $key ) {
			$c               = (array) ( $raw[ $key ] ?? array() );
			$clients[ $key ] = array(
				'key'       => $key,
				'name'      => (string) ( $c['name'] ?? ( Apps::KNOWN[ $key ][0] ?? __( 'Another app', 'tetherpress' ) ) ),
				'url'       => (string) ( $c['url'] ?? '' ),
				'config'    => isset( $c['config'] ) ? ( is_string( $c['config'] ) ? $c['config'] : (string) wp_json_encode( $c['config'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) : self::key_config( $mcp, $site ),
				'steps'     => array_values( array_map( 'strval', (array) ( $c['steps'] ?? array() ) ) ),
				'reachable' => (bool) ( $c['reachable'] ?? true ),
			);
		}
		foreach ( $raw as $key => $c ) {
			if ( ! isset( $clients[ $key ] ) && is_array( $c ) ) {
				$clients[ $key ] = array(
					'key'       => (string) $key,
					'name'      => (string) ( $c['name'] ?? $key ),
					'url'       => (string) ( $c['url'] ?? '' ),
					'config'    => is_string( $c['config'] ?? null ) ? $c['config'] : self::key_config( $mcp, $site ),
					'steps'     => array_values( array_map( 'strval', (array) ( $c['steps'] ?? array() ) ) ),
					'reachable' => (bool) ( $c['reachable'] ?? true ),
				);
			}
		}

		$user = wp_get_current_user();
		return array(
			'mcp_url'   => $mcp,
			'site_name' => $site,
			'username'  => $user->user_login,
			'oauth'     => class_exists( self::LINKS ),
			'clients'   => array_values( $clients ),
		);
	}

	/** MCP settings for apps that sign in with a key. {{PASSWORD}} is filled in once the key exists. */
	public static function key_config( string $mcp, string $site ): string {
		$slug = sanitize_title( $site );
		$slug = '' !== $slug ? $slug : 'wordpress';
		$user = wp_get_current_user();
		$cfg  = array(
			'mcpServers' => array(
				$slug => array(
					'command' => 'npx',
					'args'    => array( '-y', '@automattic/mcp-wordpress-remote@0.5' ),
					'env'     => array(
						'WP_API_URL'      => $mcp,
						'WP_API_USERNAME' => $user->user_login,
						'WP_API_PASSWORD' => '{{PASSWORD}}',
					),
				),
			),
		);
		return (string) wp_json_encode( $cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}
}
