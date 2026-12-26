<?php
/**
 * Journal types the built-in packs need for undo.
 *
 * Registered on every request, also when the plugin is not active, so the change
 * history can still describe these changes. Undo then refuses politely (each
 * adapter's `can` reports that the plugin is not active).
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Packs;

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
		PolylangPack::register_types();
		WooCommercePack::register_types();
	}
}
