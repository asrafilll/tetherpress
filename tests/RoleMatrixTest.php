<?php
/**
 * Who can do what: role × (get, create, update, undo) × (own, others').
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\ChangeSet;
use TetherPress\Journal;

/**
 * @covers \TetherPress\Abilities\Posts
 * @covers \TetherPress\Abilities\Changes
 * @covers \TetherPress\Journal
 */
final class RoleMatrixTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: array<string, bool>}>
	 */
	public function roles(): array {
		$all = array(
			'get_own'      => true,
			'get_other'    => true,
			'create'       => true,
			'update_own'   => true,
			'update_other' => true,
			'undo_own'     => true,
			'undo_other'   => true,
		);
		return array(
			'administrator' => array( 'administrator', $all ),
			'editor'        => array( 'editor', array( 'undo_other' => false ) + $all ),
			'author'        => array(
				'author',
				array(
					'get_other'    => false,
					'update_other' => false,
					'undo_other'   => false,
				) + $all,
			),
			'contributor'   => array(
				'contributor',
				array(
					'get_other'    => false,
					'update_other' => false,
					'undo_other'   => false,
				) + $all,
			),
			'subscriber'    => array( 'subscriber', array_map( '__return_false', $all ) ),
		);
	}

	/**
	 * @dataProvider roles
	 * @param string             $role     Role.
	 * @param array<string,bool> $expected Expected outcome per action.
	 */
	public function test_role_matrix( string $role, array $expected ): void {
		$admin        = $this->login( 'administrator' );
		$other        = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Admin post',
			)
		);
		$other_change = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'    => $other,
				'title' => 'Admin edit',
			)
		);
		$this->assertIsArray( $other_change );

		$user   = $this->login( $role );
		$actual = array();
		if ( ! $expected['create'] || ! $expected['get_other'] || ! $expected['update_other'] ) {
			// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
			$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		}

		$created          = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Mine',
				'status' => 'draft',
			)
		);
		$actual['create'] = is_array( $created );
		if ( is_array( $created ) ) {
			$own        = (int) $created['id'];
			$own_change = $created['change_id'];
		} else {
			// Roles that cannot create still may own posts and change sets made some other way.
			$own        = self::factory()->post->create(
				array(
					'post_status' => 'draft',
					'post_author' => $user,
				)
			);
			$own_change = Journal::write(
				'test/own',
				static function ( ChangeSet $cs ) use ( $own ) {
					$cs->post_before( $own );
					wp_update_post(
						array(
							'ID'         => $own,
							'post_title' => 'Changed',
						)
					);
					return array();
				}
			)['change_id'];
		}

		$actual['get_own']   = is_array( $this->run_ability( 'tetherpress/get-post', array( 'id' => $own ) ) );
		$actual['get_other'] = is_array( $this->run_ability( 'tetherpress/get-post', array( 'id' => $other ) ) );

		// Before anyone edits the admin's post again, so the undo has no conflict.
		$actual['undo_other'] = is_array( $this->run_ability( 'tetherpress/undo', array( 'change_id' => $other_change['change_id'] ) ) );

		$update_own           = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'    => $own,
				'title' => 'Mine edited',
			)
		);
		$actual['update_own'] = is_array( $update_own );
		if ( is_array( $update_own ) ) {
			$own_change = $update_own['change_id'];
		}
		$actual['update_other'] = is_array(
			$this->run_ability(
				'tetherpress/update-post',
				array(
					'id'    => $other,
					'title' => 'Not mine',
				)
			)
		);

		$actual['undo_own'] = is_array( $this->run_ability( 'tetherpress/undo', array( 'change_id' => $own_change ) ) );

		ksort( $expected );
		ksort( $actual );
		$this->assertSame( $expected, $actual, "role {$role}" );
	}
}
