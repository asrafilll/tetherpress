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
		Registry::register();

		// The gate is always on, so the master switch and per-ability switches
		// apply on every path. When AI access is off, the gate refuses agent calls.
		Gate::register();
		Audit::register();
		Server::register();
		OAuth\OAuth::register();
		Health\Checks::register();

		// Starts mcp-adapter. If the canonical MCP Adapter plugin is active it has
		// already done this and the call is a no-op (singleton).
		\WP\MCP\Core\McpAdapter::instance();
	}

	public static function notice_needs_wp_69(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'TetherPress needs WordPress 6.9 or newer (the Abilities API).', 'tetherpress' ) . '</p></div>';
	}
}
