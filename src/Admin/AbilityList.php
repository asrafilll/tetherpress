<?php
/**
 * Every registered ability, grouped by the plugin (category) that added it,
 * with its on/off state. Off switches live in tetherpress_disabled_abilities.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Gate;
use TetherPress\Settings;

final class AbilityList {

	private const KNOWN = 'tetherpress_known_abilities';

	/** Logo colours for groups, picked by name so they stay stable. */
	private const PALETTE = array( '#7F54B3', '#A4286A', '#0E7C86', '#C2410C', '#1D4ED8', '#047857', '#B45309', '#6D28D9', '#BE123C', '#0369A1' );

	/** @return array<int, array<string, mixed>> Abilities a person can switch, as plain arrays. */
	public static function abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$disabled = Settings::disabled_abilities();
		$out      = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = (string) $ability->get_name();
			// mcp-adapter's dispatchers are never gated on their own; switching them does nothing.
			if ( str_starts_with( $name, 'mcp-adapter/' ) ) {
				continue;
			}
			$cat   = (string) $ability->get_category();
			$out[] = array(
				'name'        => $name,
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
				'tier'        => Gate::tier( $name ),
				'enabled'     => ! in_array( $name, $disabled, true ),
				'group'       => '' !== $cat ? $cat : (string) strstr( $name . '/', '/', true ),
			);
		}
		return $out;
	}

	/** @return array<string, mixed> */
	public static function all(): array {
		$abilities = self::abilities();
		$groups    = array();
		$tiers     = array(
			'read'   => 0,
			'write'  => 0,
			'manage' => 0,
		);
		$on_tiers  = $tiers;
		$on        = 0;

		foreach ( $abilities as $a ) {
			$g = $a['group'];
			if ( ! isset( $groups[ $g ] ) ) {
				$groups[ $g ] = self::group_info( $g, $a['name'] );
			}
			$groups[ $g ]['abilities'][] = $a;
			++$tiers[ $a['tier'] ];
			if ( $a['enabled'] ) {
				++$on;
				++$on_tiers[ $a['tier'] ];
			}
		}

		$order = array(
			'read'   => 0,
			'write'  => 1,
			'manage' => 2,
		);
		foreach ( $groups as &$group ) {
			usort( $group['abilities'], static fn( $x, $y ) => 0 !== ( $order[ $x['tier'] ] <=> $order[ $y['tier'] ] ) ? $order[ $x['tier'] ] <=> $order[ $y['tier'] ] : strcasecmp( $x['label'], $y['label'] ) );
			$group['on']    = count( array_filter( $group['abilities'], static fn( $a ) => $a['enabled'] ) );
			$group['total'] = count( $group['abilities'] );
		}
		unset( $group );

		$groups = array_values( $groups );
		usort(
			$groups,
			static function ( $x, $y ) {
				if ( 'tetherpress' === $x['id'] ) {
					return -1;
				}
				if ( 'tetherpress' === $y['id'] ) {
					return 1;
				}
				return strcasecmp( $x['name'], $y['name'] );
			}
		);

		return array(
			'master'   => Settings::is_enabled(),
			'total'    => count( $abilities ),
			'on'       => $on,
			'tiers'    => $tiers,
			'on_tiers' => $on_tiers,
			'groups'   => $groups,
			'new'      => self::new_since_last_visit( $abilities, $groups ),
		);
	}

	/** @return array<string, mixed> */
	private static function group_info( string $slug, string $sample ): array {
		$name = '';
		$desc = '';
		if ( function_exists( 'wp_get_ability_category' ) ) {
			$cat = wp_get_ability_category( $slug );
			if ( $cat ) {
				$name = (string) $cat->get_label();
				$desc = (string) $cat->get_description();
			}
		}
		if ( '' === $name ) {
			$name = Describe::provider( $sample );
		}
		if ( 'tetherpress' === $slug ) {
			$desc = __( 'Posts, pages, media and history', 'tetherpress' );
		}
		$color = 'tetherpress' === $slug ? '#5B5BF0' : self::PALETTE[ abs( crc32( $slug ) ) % count( self::PALETTE ) ];
		return array(
			'id'          => $slug,
			'name'        => $name,
			'description' => $desc,
			'letter'      => strtoupper( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 ) ),
			'color'       => $color,
			'abilities'   => array(),
		);
	}

	/**
	 * Groups that gained abilities since an admin last looked, for the "New plugin found" notice.
	 *
	 * @param array<int, array<string, mixed>> $abilities
	 * @param array<int, array<string, mixed>> $groups
	 * @return array<int, array<string, mixed>>
	 */
	private static function new_since_last_visit( array $abilities, array $groups ): array {
		$names = array_column( $abilities, 'name' );
		$known = get_option( self::KNOWN, null );
		if ( ! is_array( $known ) ) {
			update_option( self::KNOWN, $names, false );
			return array();
		}
		$fresh = array_diff( $names, $known );
		if ( ! $fresh ) {
			return array();
		}
		$by_group = array();
		foreach ( $abilities as $a ) {
			if ( in_array( $a['name'], $fresh, true ) ) {
				$by_group[ $a['group'] ][] = $a;
			}
		}
		$out = array();
		foreach ( $groups as $g ) {
			if ( empty( $by_group[ $g['id'] ] ) ) {
				continue;
			}
			$out[] = array(
				'group' => $g['id'],
				'name'  => $g['name'],
				'count' => count( $by_group[ $g['id'] ] ),
				'tiers' => array_values( array_unique( array_column( $by_group[ $g['id'] ], 'tier' ) ) ),
			);
		}
		return $out;
	}

	public static function mark_seen(): void {
		update_option( self::KNOWN, array_column( self::abilities(), 'name' ), false );
	}

	/**
	 * Switch one ability, one group, or everything.
	 *
	 * @param array<string, mixed> $req name | group | all, and enabled.
	 */
	public static function toggle( array $req ): void {
		$enabled   = ! empty( $req['enabled'] );
		$abilities = self::abilities();
		$targets   = array();
		if ( ! empty( $req['all'] ) ) {
			$targets = array_column( $abilities, 'name' );
		} elseif ( ! empty( $req['group'] ) ) {
			foreach ( $abilities as $a ) {
				if ( $a['group'] === $req['group'] ) {
					$targets[] = $a['name'];
				}
			}
		} elseif ( ! empty( $req['name'] ) ) {
			$targets = in_array( $req['name'], array_column( $abilities, 'name' ), true ) ? array( (string) $req['name'] ) : array();
		}

		$disabled = Settings::disabled_abilities();
		$disabled = $enabled ? array_diff( $disabled, $targets ) : array_unique( array_merge( $disabled, $targets ) );
		update_option( 'tetherpress_disabled_abilities', array_values( $disabled ) );
	}
}
