<?php
/**
 * Themes: a read-only list with status and available updates.
 *
 * CordWP never installs, updates, deletes or switches themes: that is remote
 * administration, and it stays in wp-admin.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Abilities;

use WP_Theme;

/**
 * Theme abilities (read only).
 */
final class Themes {

	/** Registers the abilities. */
	public static function register(): void {
		Registry::add(
			'cordwp/list-themes',
			__( 'List themes', 'cordwp' ),
			__( 'List installed themes: which one is active, block or classic, parent theme, and whether an update is available.', 'cordwp' ),
			Registry::schema( array() ),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'switch_themes' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'themes' => Shape::list_of(
						Shape::out(
							array(
								'theme'            => array( 'type' => 'string' ),
								'name'             => array( 'type' => 'string' ),
								'version'          => array( 'type' => 'string' ),
								'active'           => array( 'type' => 'boolean' ),
								'block_theme'      => array( 'type' => 'boolean' ),
								'parent'           => Shape::maybe( 'string' ),
								'update_available' => array( 'type' => 'boolean' ),
								'new_version'      => Shape::maybe( 'string' ),
								'allowed'          => array( 'type' => 'boolean' ),
							),
							array( 'theme', 'name', 'active' )
						)
					),
				),
				array( 'themes' )
			)
		);
	}

	/** @return array<string, mixed> */
	public static function list(): array {
		$updates = get_site_transient( 'update_themes' );
		$active  = get_stylesheet();
		$out     = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$slug   = (string) $slug;
			$update = is_object( $updates ) && isset( $updates->response[ $slug ] ) ? (array) $updates->response[ $slug ] : null;
			$parent = $theme->parent();
			$out[]  = array(
				'theme'            => $slug,
				'name'             => (string) $theme->get( 'Name' ),
				'version'          => (string) $theme->get( 'Version' ),
				'active'           => $slug === $active,
				'block_theme'      => $theme->is_block_theme(),
				'parent'           => $parent instanceof WP_Theme ? $parent->get_stylesheet() : null,
				'update_available' => null !== $update,
				'new_version'      => isset( $update['new_version'] ) ? (string) $update['new_version'] : null,
				'allowed'          => $theme->is_allowed(),
			);
		}
		return array( 'themes' => $out );
	}
}
