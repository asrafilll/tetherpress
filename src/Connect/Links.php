<?php
/**
 * "Connect an AI" links and setup text for each popular MCP client.
 *
 * One-click links are only offered where the app documents a handler for them.
 * Everything else gets a config snippet and short steps.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Connect;

final class Links {

	private const LOCAL_SUFFIXES = array( '.localhost', '.local', '.test', '.example', '.invalid', '.internal', '.lan', '.home.arpa' );

	/**
	 * @return array<string, array{name:string, url:?string, config:string, key_config:string, steps:string[], auth:string, cloud:bool, reachable:bool}>
	 *         Keyed by client id: claude, chatgpt, cursor, vscode, codex, gemini, claude-code, other.
	 *         url is a one-click link or null; config is the manual setup; key_config is the
	 *         app-key fallback (mcp-wordpress-remote) for apps or hosts where sign-in links fail.
	 *         reachable is false when the app runs in the cloud and the site is local.
	 */
	public static function all( string $mcp_url, string $site_name ): array {
		$name  = '' !== trim( $site_name ) ? trim( $site_name ) : 'WordPress';
		$slug  = sanitize_title( $name );
		$slug  = '' !== $slug ? $slug : 'WordPress';
		$local = self::is_local_url( $mcp_url );
		$json  = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$key   = self::key_config( $mcp_url, $slug );

		$links = array(
			'claude'      => array(
				'name'   => 'Claude',
				'url'    => 'https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=' . rawurlencode( $name ) . '&connectorUrl=' . rawurlencode( $mcp_url ),
				'config' => $mcp_url,
				'steps'  => array(
					__( 'Press Add to Claude. Claude opens with your site’s name and link filled in.', 'tetherpress' ),
					__( 'Check it and press Add.', 'tetherpress' ),
					__( 'Your site opens. Check it shows your name, then press Allow.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => true,
			),
			'chatgpt'     => array(
				'name'   => 'ChatGPT',
				'url'    => null,
				'config' => $mcp_url,
				'steps'  => array(
					__( 'In ChatGPT, open Settings › Apps & Connectors › Advanced and turn on Developer mode.', 'tetherpress' ),
					__( 'Press Create, give it your site’s name and paste the link.', 'tetherpress' ),
					__( 'Choose OAuth, save, then press Allow on your site.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => true,
			),
			'cursor'      => array(
				'name'   => 'Cursor',
				'url'    => 'cursor://anysphere.cursor-deeplink/mcp/install?name=' . rawurlencode( $slug ) . '&config=' . rawurlencode( base64_encode( (string) wp_json_encode( array( 'url' => $mcp_url ), JSON_UNESCAPED_SLASHES ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'config' => (string) wp_json_encode( array( 'mcpServers' => array( $slug => array( 'url' => $mcp_url ) ) ), $json ),
				'steps'  => array(
					__( 'Press Add to Cursor and confirm in Cursor.', 'tetherpress' ),
					__( 'In Cursor’s MCP settings, press Connect next to your site.', 'tetherpress' ),
					__( 'Your site opens. Press Allow.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => false,
			),
			'vscode'      => array(
				'name'   => 'VS Code',
				'url'    => 'vscode:mcp/install?' . rawurlencode(
					(string) wp_json_encode(
						array(
							'name' => $slug,
							'type' => 'http',
							'url'  => $mcp_url,
						),
						JSON_UNESCAPED_SLASHES
					)
				),
				'config' => (string) wp_json_encode(
					array(
						'servers' => array(
							$slug => array(
								'type' => 'http',
								'url'  => $mcp_url,
							),
						),
					),
					$json
				),
				'steps'  => array(
					__( 'Press Add to VS Code and press Install.', 'tetherpress' ),
					__( 'When VS Code asks to sign in, allow it.', 'tetherpress' ),
					__( 'Your site opens. Press Allow.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => false,
			),
			'codex'       => array(
				'name'   => 'Codex',
				'url'    => null,
				'config' => 'codex mcp add ' . $slug . ' --url ' . $mcp_url . "\ncodex mcp login " . $slug,
				'steps'  => array(
					__( 'Run the two commands in a terminal.', 'tetherpress' ),
					__( 'Your site opens in the browser. Press Allow.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => false,
			),
			'gemini'      => array(
				'name'   => 'Gemini CLI',
				'url'    => null,
				'config' => (string) wp_json_encode( array( 'mcpServers' => array( $slug => array( 'httpUrl' => $mcp_url ) ) ), $json ),
				'steps'  => array(
					__( 'Add this to ~/.gemini/settings.json.', 'tetherpress' ),
					__( 'Start Gemini CLI and run /mcp auth with your site’s name.', 'tetherpress' ),
					__( 'Your site opens. Press Allow.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => false,
			),
			'claude-code' => array(
				'name'   => 'Claude Code',
				'url'    => null,
				'config' => 'claude mcp add --transport http ' . $slug . ' ' . $mcp_url,
				'steps'  => array(
					__( 'Run the command in a terminal.', 'tetherpress' ),
					__( 'In Claude Code, type /mcp and pick your site to sign in.', 'tetherpress' ),
					__( 'Your site opens. Press Allow.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => false,
			),
			'other'       => array(
				'name'   => __( 'Another app', 'tetherpress' ),
				'url'    => null,
				'config' => $mcp_url,
				'steps'  => array(
					__( 'If the app can add a remote MCP server by link, paste this link and press Allow when your site opens.', 'tetherpress' ),
					__( 'If it can’t sign in, create an app key in TetherPress and use the app-key setup instead.', 'tetherpress' ),
				),
				'auth'   => 'oauth',
				'cloud'  => false,
			),
		);

		foreach ( $links as $id => $link ) {
			$links[ $id ]['key_config'] = $key;
			$links[ $id ]['reachable']  = ! ( $local && $link['cloud'] );
		}

		return (array) apply_filters( 'tetherpress_connect_links', $links, $mcp_url, $site_name );
	}

	/** App-key fallback through the mcp-wordpress-remote proxy. */
	private static function key_config( string $mcp_url, string $slug ): string {
		return (string) wp_json_encode(
			array(
				'mcpServers' => array(
					$slug => array(
						'command' => 'npx',
						'args'    => array( '-y', '@automattic/mcp-wordpress-remote@0.5' ),
						'env'     => array(
							'WP_API_URL'      => $mcp_url,
							'WP_API_USERNAME' => 'your-username',
							'WP_API_PASSWORD' => 'paste-your-app-key',
						),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/** True for addresses cloud apps can't reach: localhost, .local/.test names, private and reserved IPs. */
	public static function is_local_url( string $url ): bool {
		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );
		if ( '' === $host || 'localhost' === $host ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		if ( ! str_contains( $host, '.' ) ) {
			return true;
		}
		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		return false;
	}
}
