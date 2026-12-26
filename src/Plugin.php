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
		Server::register();
		OAuth\OAuth::register();
		Health\Checks::register();
		Admin\Admin::register();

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

	/** True on the Plugins screen for people who can manage plugins: the one place setup notices appear. */
	public static function on_plugins_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) && current_user_can( 'activate_plugins' );
	}
}
