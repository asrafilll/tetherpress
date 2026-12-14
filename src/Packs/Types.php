<?php
/**
 * Journal types the built-in packs need for undo.
 *
 * Registered on every request, also when the plugin is not active, so the change
 * history can still describe these changes. Undo then refuses politely (each
 * adapter's `can` reports that the plugin is not active).
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

/**
 * Registers the pack journal types once.
 */
final class Types {

	private static bool $done = false;

	public static function register(): void {
		if ( self::$done ) {
			return;
		}
		self::$done = true;
		Polylang::register_types();
		WooCommerce::register_types();
	}
}
