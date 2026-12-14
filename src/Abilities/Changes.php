<?php
/**
 * tetherpress/list-changes and tetherpress/undo.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\Journal;

final class Changes {

	public static function register(): void {
		Registry::add(
			'tetherpress/list-changes',
			__( 'List changes', 'tetherpress' ),
			__( 'Recent changes made through TetherPress, newest first, each with a change_id you can pass to tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		Registry::add(
			'tetherpress/undo',
			__( 'Undo change', 'tetherpress' ),
			__( 'Revert one change by change_id: restores earlier values and moves created posts to the trash. Refuses if things changed since (pass force or only). Returns redo_id; undo that to redo.', 'tetherpress' ),
			Registry::schema(
				array(
					'change_id' => array(
						'type'    => 'string',
						'pattern' => '^[0-9a-f-]{36}$',
					),
					'dry_run'   => Registry::dry_run_property(),
					'force'     => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Undo even if some objects changed after this change.',
					),
					'only'      => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Undo only these post fields (e.g. title, content) or row ids from the change.',
					),
				),
				array( 'change_id' )
			),
			array( self::class, 'undo' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array()
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function list( array $input = array() ): array {
		$filters = array( 'per_page' => (int) ( $input['limit'] ?? 20 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			$filters['user_id'] = get_current_user_id();
		}
		$changes = array();
		foreach ( Journal::recent( $filters )['items'] as $item ) {
			$changes[] = array(
				'change_id'  => $item['change_id'],
				'ability'    => $item['ability'],
				'user_id'    => $item['user_id'],
				'created_at' => $item['created_at'],
				'undone'     => $item['undone'],
				'redo_id'    => $item['redo_id'],
				'undo_of'    => $item['undo_of'],
				'objects'    => $item['objects'],
				'summary'    => $item['summary'],
			);
		}
		return array( 'changes' => $changes );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function undo( array $input ) {
		return Journal::undo(
			(string) $input['change_id'],
			array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'force'   => ! empty( $input['force'] ),
				'only'    => (array) ( $input['only'] ?? array() ),
			)
		);
	}
}
