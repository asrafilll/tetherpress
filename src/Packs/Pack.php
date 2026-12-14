<?php
/**
 * A pack: abilities for one third-party plugin, loaded only when that plugin is active.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

/**
 * What every pack provides. Built-in packs extend BasePack; other plugins may
 * implement this interface directly and add their pack with the
 * `tetherpress_packs` filter.
 */
interface Pack {

	/** Stable id: lowercase letters, digits and dashes (for example "yoast"). Used in settings and the category name. */
	public function id(): string;

	/** Name people see, usually the plugin's name. */
	public function label(): string;

	/** One short sentence about what the pack lets an AI app do. */
	public function description(): string;

	/** Whether the plugin this pack is for is active. Must be cheap and must not change anything. */
	public function detect(): bool;

	/**
	 * Registers the pack's abilities with Packs::ability(). Called on `wp_abilities_api_init`,
	 * only when the pack is detected and not turned off.
	 */
	public function register(): void;

	/**
	 * Names of the abilities this pack adds, also when it is not active (for the admin screen).
	 *
	 * @return string[]
	 */
	public function abilities(): array;
}
