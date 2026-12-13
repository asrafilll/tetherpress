<?php
/**
 * Boots TetherPress.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

use TetherPress\Abilities\Registry;

final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! function_exists( 'wp_register_ability' ) ) {
			add_action( 'admin_notices', array( self::class, 'notice_needs_wp_69' ) );
			return;
		}

		Install::maybe_upgrade();
		Settings::register();

		// Our abilities are always registered so admins can inspect them; the gate
		// and the MCP server only act while TetherPress is enabled for this site.
		Registry::register();

		if ( ! Settings::is_enabled() ) {
			return;
		}

		Gate::register();
		Audit::register();
		Server::register();

		// Starts mcp-adapter. If the canonical MCP Adapter plugin is active it has
		// already done this and the call is a no-op (singleton).
		\WP\MCP\Core\McpAdapter::instance();
	}

	public static function notice_needs_wp_69(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'TetherPress needs WordPress 6.9 or newer (the Abilities API).', 'tetherpress' ) . '</p></div>';
	}
}
