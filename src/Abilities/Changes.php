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
			__( 'Revert one change set by change_id: restores the previous values, and moves created posts to the trash. Use dry_run to see what will be reverted.', 'tetherpress' ),
			Registry::schema(
				array(
					'change_id' => array(
						'type'    => 'string',
						'pattern' => '^[0-9a-f-]{36}$',
					),
					'dry_run'   => Registry::dry_run_property(),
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
		$user = current_user_can( 'manage_options' ) ? 0 : get_current_user_id();
		return array( 'changes' => Journal::recent( (int) ( $input['limit'] ?? 20 ), $user ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function undo( array $input ) {
		return Journal::undo( (string) $input['change_id'], ! empty( $input['dry_run'] ) );
	}
}
