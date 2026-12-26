<?php
/**
 * Boots CordWP.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP;

use CordWP\Abilities\Registry;

/**
 * Wires every part of the plugin into WordPress.
 */
final class Plugin {

	private static bool $booted = false;

	/** The deprecation notice mcp-adapter raises when it runs as a bundled library (the supported way for us). */
	private const BUNDLED_NOTICE_FUNCTION = 'WP\MCP\Core\McpAdapter';

	private static bool $silence_next_deprecation = false;

	/** Oldest mcp-adapter whose server API CordWP uses. */
	public const MCP_ADAPTER_MIN = '0.7.0';

	/** Runs on plugins_loaded. */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! function_exists( 'wp_register_ability' ) ) {
			add_action( 'admin_notices', array( self::class, 'notice_needs_wp_69' ) );
			return;
		}

		// mcp-adapter is loaded through the Jetpack Autoloader, the way the mcp-adapter project
		// documents for plugins that bundle it: the Jetpack Autoloader loads one copy of
		// wordpress/mcp-adapter for the whole site, the newest version any plugin ships (the
		// canonical MCP Adapter plugin included), so two copies never collide. A copy that another
		// plugin loaded without the Jetpack Autoloader wins, because PHP cannot load a class twice;
		// CordWP then checks that it exists and is new enough before it starts the MCP server.
		$mcp_ok = self::mcp_adapter_ok();
		if ( ! $mcp_ok ) {
			add_action( 'admin_notices', array( self::class, 'notice_old_mcp_adapter' ) );
		}

		Install::maybe_upgrade();
		Settings::register();
		Retention::register();
		WeeklyEmail::register();
		Registry::register();
		CoreTypes::register();
		Packs\Packs::register();

		// The gate is always on, so the master switch and per-ability switches
		// apply on every path. When AI access is off, the gate refuses agent calls.
		Gate::register();
		Audit::register();
		if ( $mcp_ok ) {
			Server::register();
		}
		OAuth\OAuth::register();
		Health\Checks::register();
		Admin\Admin::register();

		if ( ! $mcp_ok ) {
			return;
		}
		self::silence_bundled_notice();

		// Starts mcp-adapter. If the canonical MCP Adapter plugin is active it has
		// already done this and the call is a no-op (singleton).
		\WP\MCP\Core\McpAdapter::instance();
	}

	/**
	 * mcp-adapter calls _deprecated_function( McpAdapter::class, ... ) when it is bundled.
	 * Shipping it bundled is how CordWP works on sites without the MCP Adapter plugin,
	 * so hide that one notice. The filter has no function name, so the action that fires
	 * just before it tells us which call it is. Every other deprecation notice still shows.
	 */
	private static function silence_bundled_notice(): void {
		add_action( 'deprecated_function_run', array( self::class, 'note_deprecation' ), 10, 2 );
		add_filter( 'deprecated_function_trigger_error', array( self::class, 'filter_deprecation' ), PHP_INT_MAX );
	}

	/**
	 * Remembers whether the deprecation about to be reported is mcp-adapter's bundled notice.
	 *
	 * @param mixed $function_name Deprecated function.
	 * @param mixed $replacement   Replacement text.
	 */
	public static function note_deprecation( $function_name, $replacement ): void {
		self::$silence_next_deprecation = self::BUNDLED_NOTICE_FUNCTION === $function_name
			&& is_string( $replacement ) && str_contains( $replacement, 'bundled dependency' );
	}

	/**
	 * Turns off the error for that one notice; leaves every other deprecation alone.
	 *
	 * @param mixed $trigger Whether to trigger the error.
	 * @return mixed
	 */
	public static function filter_deprecation( $trigger ) {
		if ( self::$silence_next_deprecation ) {
			self::$silence_next_deprecation = false;
			return false;
		}
		return $trigger;
	}

	/** Shown on WordPress older than 6.9, on the Plugins screen only, to people who manage plugins. */
	public static function notice_needs_wp_69(): void {
		if ( ! self::on_plugins_screen() ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'CordWP needs WordPress 6.9 or newer (the Abilities API).', 'cordwp' ) . '</p></div>';
	}

	/** Whether the loaded mcp-adapter (ours or another plugin's copy) exists and is new enough. */
	public static function mcp_adapter_ok(): bool {
		$class = \WP\MCP\Core\McpAdapter::class;
		return class_exists( $class ) && defined( $class . '::VERSION' ) && version_compare( (string) constant( $class . '::VERSION' ), self::MCP_ADAPTER_MIN, '>=' );
	}

	/** Shown on the Plugins screen when another plugin loaded an mcp-adapter that is too old. */
	public static function notice_old_mcp_adapter(): void {
		if ( ! self::on_plugins_screen() ) {
			return;
		}
		/* translators: %s: version number. */
		echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'CordWP cannot start its MCP server: another plugin loaded an older copy of MCP Adapter. CordWP needs MCP Adapter %s or newer. Update or turn off the plugin that bundles the older copy.', 'cordwp' ), self::MCP_ADAPTER_MIN ) ) . '</p></div>';
	}

	/** True on the Plugins screen for people who can manage plugins: the one place setup notices appear. */
	public static function on_plugins_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) && current_user_can( 'activate_plugins' );
	}
}
