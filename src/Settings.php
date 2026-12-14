<?php
/**
 * Site settings. Stored as plain options so WP-CLI can manage them until the admin screen exists.
 *
 * Policy is allow-all: every ability is on until an administrator switches it off.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

final class Settings {

	public static function activate(): void {
		add_option( 'tetherpress_enabled', '1', '', false );
	}

	/** The master switch. When off, every agent call is refused. */
	public static function is_enabled(): bool {
		return '1' === (string) get_option( 'tetherpress_enabled', '1' );
	}

	/** @return string[] Ability names an admin switched off. */
	public static function disabled_abilities(): array {
		$list = get_option( 'tetherpress_disabled_abilities', array() );
		return is_array( $list ) ? array_map( 'strval', $list ) : array();
	}
}
