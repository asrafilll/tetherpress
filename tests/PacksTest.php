<?php
/**
 * Pack framework: loader, third-party packs, statuses, off switch.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Packs\Pack;
use TetherPress\Packs\Packs;

/**
 * @group packs
 * @covers \TetherPress\Packs\Packs
 * @covers \TetherPress\Packs\BasePack
 */
final class PacksTest extends PackTestCase {

	private Fake_Pack $fake;

	protected function pack_id(): string {
		return 'kadence';
	}

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		$this->fake = new Fake_Pack();
		Packs::reset();
	}

	public function tear_down(): void {
		if ( wp_has_ability( 'tetherpress/fake-get-thing' ) ) {
			wp_unregister_ability( 'tetherpress/fake-get-thing' );
		}
		remove_all_filters( 'tetherpress_packs' );
		update_option( 'tetherpress_packs_disabled', array() );
		Packs::reset();
		parent::tear_down();
	}

	private function add_fake(): void {
		$fake = $this->fake;
		add_filter(
			'tetherpress_packs',
			static function ( array $packs ) use ( $fake ): array {
				$packs['fake'] = $fake;
				return $packs;
			}
		);
		Packs::reset();
		if ( ! wp_has_ability_category( Packs::category( 'fake' ) ) ) {
			$this->during(
				'wp_abilities_api_categories_init',
				static function (): void {
					wp_register_ability_category(
						Packs::category( 'fake' ),
						array(
							'label'       => 'Fake',
							'description' => 'Test pack.',
						)
					);
				}
			);
		}
	}

	public function test_builtin_packs_are_listed_with_status(): void {
		$all = Packs::all();
		foreach ( array( 'yoast', 'rankmath', 'slimseo', 'polylang', 'woocommerce', 'acf', 'kadence' ) as $id ) {
			$this->assertArrayHasKey( $id, $all );
			$this->assertContains( $all[ $id ]['status'], array( Packs::STATUS_ACTIVE, Packs::STATUS_NOT_INSTALLED, Packs::STATUS_OFF ) );
			$this->assertSame( 'tetherpress-pack-' . $id, $all[ $id ]['category'] );
			$this->assertNotSame( '', $all[ $id ]['label'] );
			$this->assertTrue( $all[ $id ]['enabled'] );
		}
	}

	public function test_third_party_pack_registers_through_filter(): void {
		$this->add_fake();
		$this->assertSame( Packs::STATUS_ACTIVE, Packs::all()['fake']['status'] );
		$this->assertSame( array( 'tetherpress/fake-get-thing' ), Packs::all()['fake']['abilities'] );

		$this->reload_pack_abilities();
		$ability = wp_get_ability( 'tetherpress/fake-get-thing' );
		$this->assertNotNull( $ability );
		$this->assertSame( 'tetherpress-pack-fake', $ability->get_category() );
		$this->assertTrue( $ability->get_meta()['mcp']['public'] );
		$this->assertSame( array( 'thing' => 42 ), $this->run_ability( 'tetherpress/fake-get-thing' ) );
	}

	public function test_turned_off_pack_is_not_registered(): void {
		$this->add_fake();
		update_option( 'tetherpress_packs_disabled', array( 'fake' ) );
		$this->assertSame( Packs::STATUS_OFF, Packs::all()['fake']['status'] );
		$this->assertFalse( Packs::all()['fake']['enabled'] );
		$this->reload_pack_abilities();
		$this->assertFalse( wp_has_ability( 'tetherpress/fake-get-thing' ) );

		update_option( 'tetherpress_packs_disabled', array() );
		$this->reload_pack_abilities();
		$this->assertTrue( wp_has_ability( 'tetherpress/fake-get-thing' ) );
	}

	public function test_turned_off_builtin_pack_drops_its_abilities(): void {
		$this->need_plugin();
		update_option( 'tetherpress_packs_disabled', array( 'kadence' ) );
		$this->reload_pack_abilities();
		$this->assertFalse( wp_has_ability( 'tetherpress/kadence-list-blocks' ) );
		$this->assertTrue( wp_has_ability( 'tetherpress/yoast-get-seo' ) );
		update_option( 'tetherpress_packs_disabled', array() );
		$this->reload_pack_abilities();
		$this->assertTrue( wp_has_ability( 'tetherpress/kadence-list-blocks' ) );
	}

	public function test_missing_plugin_reports_not_installed(): void {
		$this->fake->present = false;
		$this->add_fake();
		$this->assertSame( Packs::STATUS_NOT_INSTALLED, Packs::all()['fake']['status'] );
		$this->assertFalse( Packs::all()['fake']['detected'] );
		$this->reload_pack_abilities();
		$this->assertFalse( wp_has_ability( 'tetherpress/fake-get-thing' ) );
	}

	public function test_broken_packs_are_skipped(): void {
		$throwing = $this->getMockBuilder( Pack::class )->getMock();
		$throwing->method( 'id' )->willReturn( 'throws' );
		$throwing->method( 'detect' )->willThrowException( new \RuntimeException( 'boom' ) );
		$throwing->method( 'abilities' )->willReturn( array() );
		$throwing->method( 'label' )->willReturn( 'Throws' );
		$throwing->method( 'description' )->willReturn( '' );
		$bad_id = $this->getMockBuilder( Pack::class )->getMock();
		$bad_id->method( 'id' )->willReturn( 'Bad Id!' );

		add_filter(
			'tetherpress_packs',
			static function ( array $packs ) use ( $throwing, $bad_id ): array {
				$packs['throws']  = $throwing;
				$packs['bad']     = $bad_id;
				$packs['nothing'] = new \stdClass();
				$packs['dupe']    = new Fake_Pack();
				$packs['dupe2']   = new Fake_Pack();
				return $packs;
			}
		);
		Packs::reset();
		$all = Packs::all();
		$this->assertSame( Packs::STATUS_NOT_INSTALLED, $all['throws']['status'] );
		$this->assertArrayNotHasKey( 'bad', $all );
		$this->assertArrayNotHasKey( 'nothing', $all );
		$this->assertArrayHasKey( 'fake', $all );
		$errors = Packs::errors();
		$this->assertArrayHasKey( 'throws', $errors );
		$this->assertArrayHasKey( 'bad', $errors );
		$this->assertArrayHasKey( 'nothing', $errors );
		$this->assertArrayHasKey( 'fake', $errors, 'duplicate id reported' );
	}

	public function test_site_info_lists_active_packs(): void {
		$info = $this->run_ability( 'tetherpress/site-info' );
		$ids  = array_column( $info['tetherpress']['packs'], 'id' );
		if ( TETHERPRESS_TESTS_PACK_PLUGINS ) {
			$this->assertEqualsCanonicalizing( array( 'yoast', 'rankmath', 'slimseo', 'polylang', 'woocommerce', 'acf', 'kadence' ), $ids );
		} else {
			$this->assertSame( array(), $ids );
		}
	}
}
