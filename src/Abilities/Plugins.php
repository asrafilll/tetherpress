<?php
/**
 * Plugins: list with status and available updates, turn on, turn off.
 *
 * Installing, updating and deleting code is not part of 1.0. TetherPress never turns itself off.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\ChangeSet;
use TetherPress\CoreTypes;
use TetherPress\Journal;
use WP_Error;

/**
 * Plugin abilities. Undo uses the `plugin` journal type from CoreTypes.
 */
final class Plugins {

	/** Registers the abilities. */
	public static function register(): void {
		$plugin = array(
			'type'        => 'string',
			'minLength'   => 1,
			'description' => 'Plugin file like akismet/akismet.php, or its folder name like akismet.',
		);
		$out    = Shape::write_out(
			array(
				'plugin' => array( 'type' => 'string' ),
				'name'   => array( 'type' => 'string' ),
				'active' => array( 'type' => 'boolean' ),
			),
			array( 'plugin' )
		);

		Registry::add(
			'tetherpress/list-plugins',
			__( 'List plugins', 'tetherpress' ),
			__( 'List installed plugins: name, version, whether each is on, and whether an update is available.', 'tetherpress' ),
			Registry::schema(
				array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array( 'all', 'active', 'inactive', 'update_available' ),
						'default' => 'all',
					),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'activate_plugins' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'plugins' => Shape::list_of(
						Shape::out(
							array(
								'plugin'           => array( 'type' => 'string' ),
								'name'             => array( 'type' => 'string' ),
								'version'          => array( 'type' => 'string' ),
								'author'           => array( 'type' => 'string' ),
								'description'      => array( 'type' => 'string' ),
								'active'           => array( 'type' => 'boolean' ),
								'network_active'   => array( 'type' => 'boolean' ),
								'update_available' => array( 'type' => 'boolean' ),
								'new_version'      => Shape::maybe( 'string' ),
								'can_turn_off'     => array( 'type' => 'boolean' ),
							),
							array( 'plugin', 'name', 'active' )
						)
					),
				),
				array( 'plugins' )
			)
		);

		Registry::add(
			'tetherpress/activate-plugin',
			__( 'Activate plugin', 'tetherpress' ),
			__( 'Turn on an installed plugin. Returns a change_id; tetherpress/undo turns it off again.', 'tetherpress' ),
			Registry::schema(
				array(
					'plugin'  => $plugin,
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'plugin' )
			),
			static fn( array $input ) => self::set( $input, true ),
			static fn(): bool => current_user_can( 'activate_plugins' ),
			array( 'idempotent' => true ),
			$out
		);

		Registry::add(
			'tetherpress/deactivate-plugin',
			__( 'Deactivate plugin', 'tetherpress' ),
			__( 'Turn off a plugin (it stays installed). Returns a change_id; tetherpress/undo turns it back on. TetherPress cannot turn itself off.', 'tetherpress' ),
			Registry::schema(
				array(
					'plugin'  => $plugin,
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'plugin' )
			),
			static fn( array $input ) => self::set( $input, false ),
			static fn(): bool => current_user_can( 'activate_plugins' ),
			array(
				'idempotent'  => true,
				'destructive' => true,
			),
			$out
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function list( array $input = array() ): array {
		$status  = (string) ( $input['status'] ?? 'all' );
		$updates = get_site_transient( 'update_plugins' );
		$out     = array();
		foreach ( CoreTypes::plugins() as $file => $data ) {
			$file    = (string) $file;
			$active  = is_plugin_active( $file );
			$network = is_multisite() && is_plugin_active_for_network( $file );
			$update  = is_object( $updates ) && isset( $updates->response[ $file ] ) ? $updates->response[ $file ] : null;
			$item    = array(
				'plugin'           => $file,
				'name'             => (string) $data['Name'],
				'version'          => (string) $data['Version'],
				'author'           => wp_strip_all_tags( (string) $data['Author'] ),
				'description'      => wp_strip_all_tags( (string) $data['Description'] ),
				'active'           => $active,
				'network_active'   => $network,
				'update_available' => null !== $update,
				'new_version'      => is_object( $update ) && isset( $update->new_version ) ? (string) $update->new_version : null,
				'can_turn_off'     => $active && ! $network && ! CoreTypes::is_self( $file ),
			);
			if ( ( 'active' === $status && ! $active ) || ( 'inactive' === $status && $active ) || ( 'update_available' === $status && null === $update ) ) {
				continue;
			}
			$out[] = $item;
		}//end foreach
		return array( 'plugins' => $out );
	}

	/**
	 * Turns a plugin on or off.
	 *
	 * @param array<string, mixed> $input  Input.
	 * @param bool                 $active Target state.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function set( array $input, bool $active ) {
		$file = self::resolve( (string) $input['plugin'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! current_user_can( $active ? 'activate_plugin' : 'deactivate_plugin', $file ) ) {
			return Shape::forbidden( __( 'You cannot turn this plugin on or off. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ) );
		}
		if ( ! $active && CoreTypes::is_self( $file ) ) {
			return Shape::forbidden( __( 'TetherPress cannot turn itself off. An administrator can pause AI access or deactivate it in wp-admin.', 'tetherpress' ) );
		}
		if ( is_multisite() && is_plugin_active_for_network( $file ) ) {
			return Shape::forbidden( __( 'This plugin is turned on for the whole network. Only a network administrator can change that.', 'tetherpress' ) );
		}
		$name = (string) CoreTypes::plugins()[ $file ]['Name'];
		if ( ( 'active' === CoreTypes::plugin_current( $file ) ) === $active ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'plugin'  => $file,
				'name'    => $name,
				'active'  => $active,
				'message' => $active ? 'Already active.' : 'Already inactive.',
			);
		}
		if ( $active ) {
			$valid = validate_plugin( $file );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'plugin'  => $file,
				'name'    => $name,
				'active'  => $active,
				'message' => $active ? 'Will turn this plugin on.' : 'Will turn this plugin off.',
			);
		}
		$ability = $active ? 'tetherpress/activate-plugin' : 'tetherpress/deactivate-plugin';
		return Journal::write(
			$ability,
			static function ( ChangeSet $cs ) use ( $file, $name, $active ) {
				$cs->capture( 'plugin', $file );
				$done = CoreTypes::set_plugin_state( $file, $active );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				return array(
					'dry_run' => false,
					'plugin'  => $file,
					'name'    => $name,
					'active'  => 'active' === CoreTypes::plugin_current( $file ),
				);
			}
		);
	}

	/**
	 * Plugin file from a file path or folder name.
	 *
	 * @return string|WP_Error
	 */
	private static function resolve( string $ref ) {
		$ref     = trim( $ref );
		$plugins = CoreTypes::plugins();
		if ( isset( $plugins[ $ref ] ) ) {
			return $ref;
		}
		$slug = sanitize_title( $ref );
		foreach ( array_keys( $plugins ) as $file ) {
			$file = (string) $file;
			if ( strtok( $file, '/' ) === $slug || basename( $file, '.php' ) === $slug ) {
				return $file;
			}
		}
		return Shape::not_found( __( 'Plugin not installed. tetherpress/list-plugins lists the installed plugins.', 'tetherpress' ) );
	}
}
