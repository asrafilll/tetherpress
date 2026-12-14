<?php
/**
 * Themes: list with status and available updates, switch the active theme.
 *
 * Installing, updating and deleting themes is not part of 1.0.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\ChangeSet;
use TetherPress\CoreTypes;
use TetherPress\Journal;
use WP_Error;
use WP_Theme;

/**
 * Theme abilities. Undo uses the `theme` journal type from CoreTypes.
 */
final class Themes {

	/** Registers the abilities. */
	public static function register(): void {
		Registry::add(
			'tetherpress/list-themes',
			__( 'List themes', 'tetherpress' ),
			__( 'List installed themes: which one is active, block or classic, parent theme, and whether an update is available.', 'tetherpress' ),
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

		Registry::add(
			'tetherpress/switch-theme',
			__( 'Switch theme', 'tetherpress' ),
			__( 'Make an installed theme the active theme. This changes how the whole site looks. Returns a change_id; tetherpress/undo switches back.', 'tetherpress' ),
			Registry::schema(
				array(
					'theme'   => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => 'Theme folder name from tetherpress/list-themes, like twentytwentyfive.',
					),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'theme' )
			),
			array( self::class, 'switch' ),
			static fn(): bool => current_user_can( 'switch_themes' ),
			array( 'idempotent' => true ),
			Shape::write_out(
				array(
					'theme'    => array( 'type' => 'string' ),
					'name'     => array( 'type' => 'string' ),
					'previous' => array( 'type' => 'string' ),
				),
				array( 'theme' )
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

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function switch( array $input ) {
		$theme = wp_get_theme( sanitize_file_name( (string) $input['theme'] ) );
		if ( ! $theme->exists() ) {
			return Shape::not_found( __( 'Theme not installed. tetherpress/list-themes lists the installed themes.', 'tetherpress' ) );
		}
		if ( $theme->errors() ) {
			/* translators: %s: error message. */
			return Shape::bad( 'tetherpress_broken_theme', sprintf( __( 'This theme is broken: %s', 'tetherpress' ), $theme->errors()->get_error_message() ) );
		}
		if ( ! $theme->is_allowed() ) {
			return Shape::forbidden( __( 'This theme is not allowed on this site.', 'tetherpress' ) );
		}
		$slug     = $theme->get_stylesheet();
		$previous = get_stylesheet();
		$name     = (string) $theme->get( 'Name' );
		if ( $slug === $previous ) {
			return array(
				'dry_run'  => ! empty( $input['dry_run'] ),
				'theme'    => $slug,
				'name'     => $name,
				'previous' => $previous,
				'message'  => 'This theme is already active.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'theme'    => $slug,
				'name'     => $name,
				'previous' => $previous,
			);
		}
		return Journal::write(
			'tetherpress/switch-theme',
			static function ( ChangeSet $cs ) use ( $slug, $name, $previous ) {
				$cs->capture( 'theme', 'active' );
				$done = CoreTypes::switch_theme( $slug );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				return array(
					'dry_run'  => false,
					'theme'    => $slug,
					'name'     => $name,
					'previous' => $previous,
				);
			}
		);
	}
}
