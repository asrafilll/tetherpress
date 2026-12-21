<?php
/**
 * The TetherPress MCP server: POST /wp-json/mcp/tetherpress
 *
 * Core abilities are exposed as direct tools (small, predictable tool list for any
 * model). Every other public ability on the site, including other plugins', is
 * reachable through mcp-adapter's discover / get-info / execute tools.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

use TetherPress\Abilities\Registry;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler;
use WP\MCP\Transport\HttpTransport;

final class Server {

	public const ID    = 'tetherpress';
	public const ROUTE = 'tetherpress';

	public static function register(): void {
		add_action( 'mcp_adapter_init', array( self::class, 'create' ) );
	}

	public static function create( McpAdapter $adapter ): void {
		$tools = array_merge(
			Registry::CORE,
			array(
				'mcp-adapter/discover-abilities',
				'mcp-adapter/get-ability-info',
				'mcp-adapter/execute-ability',
			)
		);

		$result = $adapter->create_server(
			self::ID,
			'mcp',
			self::ROUTE,
			'TetherPress',
			self::instructions(),
			TETHERPRESS_VERSION,
			array( HttpTransport::class ),
			ErrorLogMcpErrorHandler::class,
			NullMcpObservabilityHandler::class,
			(array) apply_filters( 'tetherpress_server_tools', $tools )
		);

		if ( is_wp_error( $result ) ) {
			_doing_it_wrong( __METHOD__, esc_html( $result->get_error_message() ), '1.0.1' );
		}
	}

	/** Sent to the client as the MCP "instructions" at initialize. Short and model-agnostic. */
	public static function instructions(): string {
		return (string) apply_filters(
			'tetherpress_instructions',
			'WordPress site via TetherPress. Start with tetherpress-site-info. '
			. 'Every write is recorded: writes return a change_id, tetherpress-list-changes shows history, tetherpress-undo reverts one. '
			. 'Pass dry_run=true to preview a write. To change one block of a page, use tetherpress-get-blocks then tetherpress-update-block. '
			. 'Media, categories and tags, menus, comments, site settings, users, plugins and themes, and tools from other plugins, are listed by mcp-adapter-discover-abilities.'
		);
	}
}
