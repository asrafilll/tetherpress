<?php
/**
 * Plugins: a read-only list with status and available updates.
 *
 * CordWP never installs, updates, deletes, activates or deactivates plugins:
 * that is remote administration, and it stays in wp-admin.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Abilities;

use CordWP\CoreTypes;

/**
 * Plugin abilities (read only).
 */
final class Plugins {

	/** Registers the abilities. */
	public static function register(): void {
		Registry::add(
			'cordwp/list-plugins',
			__( 'List plugins', 'cordwp' ),
			__( 'List installed plugins: name, version, whether each is on, and whether an update is available.', 'cordwp' ),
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
							),
							array( 'plugin', 'name', 'active' )
						)
					),
				),
				array( 'plugins' )
			)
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
			);
			if ( ( 'active' === $status && ! $active ) || ( 'inactive' === $status && $active ) || ( 'update_available' === $status && null === $update ) ) {
				continue;
			}
			$out[] = $item;
		}//end foreach
		return array( 'plugins' => $out );
	}
}
