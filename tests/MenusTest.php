<?php
/**
 * Menu abilities: list, add, update, delete, reorder, with undo.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @covers \TetherPress\Abilities\Menus
 */
final class MenusTest extends TestCase {

	private int $menu;

	/** @var int[] */
	private array $items = array();

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		$this->menu  = (int) wp_create_nav_menu( 'Main menu' );
		$this->items = array();
		foreach ( array( 'Home', 'About', 'Contact' ) as $i => $title ) {
			$this->items[] = (int) wp_update_nav_menu_item(
				$this->menu,
				0,
				array(
					'menu-item-type'     => 'custom',
					'menu-item-url'      => 'https://example.test/' . strtolower( $title ),
					'menu-item-title'    => $title,
					'menu-item-status'   => 'publish',
					'menu-item-position' => $i + 1,
				)
			);
		}
	}

	/** @return string[] Titles in display order. */
	private function titles(): array {
		$list = $this->run_ability( 'tetherpress/list-menu-items', array( 'menu' => $this->menu ) );
		return array_column( $list['items'], 'title' );
	}

	public function test_list_menus_and_items(): void {
		$menus = $this->run_ability( 'tetherpress/list-menus' );
		$this->assertIsArray( $menus, is_wp_error( $menus ) ? $menus->get_error_message() : '' );
		$this->assertContains( 'Main menu', array_column( $menus['menus'], 'name' ) );
		$this->assertSame( array( 'Home', 'About', 'Contact' ), $this->titles() );

		$by_name = $this->run_ability( 'tetherpress/list-menu-items', array( 'menu' => 'Main menu' ) );
		$this->assertCount( 3, $by_name['items'] );

		$missing = $this->run_ability( 'tetherpress/list-menu-items', array( 'menu' => 'nope' ) );
		$this->assertWPError( $missing );
	}

	public function test_permission_denied_for_editors(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->login( 'editor' );
		$this->assertWPError( $this->run_ability( 'tetherpress/list-menus' ) );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/add-menu-item',
				array(
					'menu'  => $this->menu,
					'url'   => 'https://example.test',
					'title' => 'x',
				)
			)
		);
	}

	public function test_add_at_position_and_undo(): void {
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Services',
				'post_status' => 'publish',
			)
		);
		$none = $this->run_ability( 'tetherpress/add-menu-item', array( 'menu' => $this->menu ) );
		$this->assertWPError( $none );
		$this->assertSame( 'tetherpress_bad_target', $none->get_error_code() );
		$untitled = $this->run_ability(
			'tetherpress/add-menu-item',
			array(
				'menu' => $this->menu,
				'url'  => 'https://example.test/x',
			)
		);
		$this->assertWPError( $untitled, 'custom links need a title' );

		$result = $this->run_ability(
			'tetherpress/add-menu-item',
			array(
				'menu'     => $this->menu,
				'post_id'  => $page,
				'position' => 2,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'Services', $result['title'] );
		$this->assertSame( array( 'Home', 'Services', 'About', 'Contact' ), $this->titles() );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( array( 'Home', 'About', 'Contact' ), $this->titles() );
		$this->assertSame( array( 1, 2, 3 ), array_map( static fn( $id ) => (int) get_post_field( 'menu_order', $id ), $this->items ) );
	}

	public function test_update_round_trip_and_conflict(): void {
		$id     = $this->items[1];
		$result = $this->run_ability(
			'tetherpress/update-menu-item',
			array(
				'id'           => $id,
				'title'        => 'About us',
				'open_new_tab' => true,
				'parent'       => $this->items[0],
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertTrue( $result['open_new_tab'] );
		$this->assertSame( $this->items[0], $result['parent'] );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$item = wp_setup_nav_menu_item( get_post( $id ) );
		$this->assertSame( 'About', $item->title );
		$this->assertSame( '', $item->target );
		$this->assertSame( '0', (string) $item->menu_item_parent );

		$self = $this->run_ability(
			'tetherpress/update-menu-item',
			array(
				'id'     => $id,
				'parent' => $id,
			)
		);
		$this->assertWPError( $self );

		$again = $this->run_ability(
			'tetherpress/update-menu-item',
			array(
				'id'    => $id,
				'title' => 'Agent title',
			)
		);
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Human title',
			)
		);
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $again['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );
	}

	public function test_delete_moves_children_up_and_undo_restores(): void {
		update_post_meta( $this->items[2], '_menu_item_menu_item_parent', (string) $this->items[1] );
		$result = $this->run_ability( 'tetherpress/delete-menu-item', array( 'id' => $this->items[1] ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( array( $this->items[2] ), $result['moved_up'] );
		$this->assertSame( array( 'Home', 'Contact' ), $this->titles() );
		$this->assertSame( '0', get_post_meta( $this->items[2], '_menu_item_menu_item_parent', true ) );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( array( 'Home', 'About', 'Contact' ), $this->titles() );
		$this->assertSame( (string) $this->items[1], get_post_meta( $this->items[2], '_menu_item_menu_item_parent', true ) );
	}

	public function test_reorder_validates_and_undo(): void {
		$partial = $this->run_ability(
			'tetherpress/reorder-menu-items',
			array(
				'menu'  => $this->menu,
				'items' => array( array( 'id' => $this->items[0] ) ),
			)
		);
		$this->assertWPError( $partial, 'every item must be listed' );

		$child_first = $this->run_ability(
			'tetherpress/reorder-menu-items',
			array(
				'menu'  => $this->menu,
				'items' => array(
					array(
						'id'     => $this->items[0],
						'parent' => $this->items[1],
					),
					array( 'id' => $this->items[1] ),
					array( 'id' => $this->items[2] ),
				),
			)
		);
		$this->assertWPError( $child_first, 'parents come before their sub-items' );

		$result = $this->run_ability(
			'tetherpress/reorder-menu-items',
			array(
				'menu'  => $this->menu,
				'items' => array(
					array( 'id' => $this->items[2] ),
					array(
						'id'     => $this->items[0],
						'parent' => $this->items[2],
					),
					array( 'id' => $this->items[1] ),
				),
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( array( 'Contact', 'Home', 'About' ), $this->titles() );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( array( 'Home', 'About', 'Contact' ), $this->titles() );
		$this->assertSame( '0', get_post_meta( $this->items[0], '_menu_item_menu_item_parent', true ) );
	}
}
