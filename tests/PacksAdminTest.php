<?php
/**
 * Packs on the admin screens: Settings › Plugin support and the Abilities list.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\Packs\Packs;
use WP_REST_Request;

/**
 * @group packs
 * @covers \CordWP\Admin\SiteSettings
 * @covers \CordWP\Admin\AbilityList
 */
final class PacksAdminTest extends PackTestCase {

	protected function pack_id(): string {
		return 'acf';
	}

	/** Starts the REST server before deprecations are tracked (mcp-adapter reports itself as bundled once). */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		rest_get_server();
	}

	public function tear_down(): void {
		update_option( 'cordwp_packs_disabled', array() );
		Packs::reset();
		parent::tear_down();
	}

	/** Runs an admin route as a person in wp-admin. */
	private function call( string $method, string $path, array $body = array() ): \WP_REST_Response {
		remove_filter( 'cordwp_is_agent_request', '__return_true' );
		$req = new WP_REST_Request( $method, '/cordwp/v1/admin' . $path );
		if ( 'POST' === $method ) {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( $body ) );
		}
		$res = rest_do_request( $req );
		add_filter( 'cordwp_is_agent_request', '__return_true' );
		return $res;
	}

	/** @return array<string, array<string, mixed>> Packs on the Plugin support tab, by id. */
	private function tab(): array {
		$data = $this->call( 'GET', '/settings' )->get_data();
		return array_column( $data['packs'], null, 'id' );
	}

	public function test_plugin_support_tab_shows_real_packs_and_turns_them_off(): void {
		$this->login( 'administrator' );
		$packs = $this->tab();
		$this->assertCount( 7, $packs );
		$this->assertSame( 'Yoast SEO', $packs['yoast']['name'] );
		$this->assertNotEmpty( $packs['woocommerce']['abilities'] );

		if ( ! CORDWP_TESTS_PACK_PLUGINS ) {
			$this->assertFalse( $packs['yoast']['plugin_active'] );
			$this->assertFalse( $packs['yoast']['enabled'] );
			$this->assertSame( Packs::STATUS_NOT_INSTALLED, $packs['yoast']['status'] );
			return;
		}

		$this->assertTrue( $packs['yoast']['plugin_active'] );
		$this->assertTrue( $packs['yoast']['enabled'] );
		$this->assertSame( Packs::STATUS_ACTIVE, $packs['yoast']['status'] );

		// The switch on the tab saves packs_disabled; the pack is then off everywhere.
		$this->assertSame( 200, $this->call( 'POST', '/settings', array( 'packs_disabled' => array( 'yoast' ) ) )->get_status() );
		$packs = $this->tab();
		$this->assertTrue( $packs['yoast']['plugin_active'] );
		$this->assertFalse( $packs['yoast']['enabled'] );
		$this->assertSame( Packs::STATUS_OFF, $packs['yoast']['status'] );
		$this->reload_pack_abilities();
		$this->assertFalse( wp_has_ability( 'cordwp/yoast-update-seo' ) );

		$this->call( 'POST', '/settings', array( 'packs_disabled' => array() ) );
		$this->assertSame( Packs::STATUS_ACTIVE, $this->tab()['yoast']['status'] );
		$this->reload_pack_abilities();
		$this->assertTrue( wp_has_ability( 'cordwp/yoast-update-seo' ) );
	}

	public function test_abilities_screen_groups_pack_abilities_under_the_plugin_name(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$groups = array_column( $this->call( 'GET', '/abilities' )->get_data()['groups'], null, 'id' );
		$group  = $groups['cordwp-pack-woocommerce'];
		$this->assertSame( 'WooCommerce', $group['name'] );
		$this->assertSame( 'woocommerce', $group['pack'] );
		$this->assertNotSame( '', $group['description'] );
		$this->assertContains( 'cordwp/woocommerce-update-order-status', array_column( $group['abilities'], 'name' ) );
		$this->assertSame( 8, $group['total'] );
	}
}
