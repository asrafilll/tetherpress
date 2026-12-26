<?php
/**
 * Guideline 11: CordWP stays out of the way. The admin bar indicator is for
 * administrators in wp-admin only, setup notices appear on the Plugins screen
 * only, styles go through the WordPress styles API, and there are no
 * dashboard widgets.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\Admin\Admin;
use CordWP\OAuth\ConsentPage;
use CordWP\Plugin;

/**
 * @covers \CordWP\Admin\Admin
 * @covers \CordWP\OAuth\ConsentPage
 * @covers \CordWP\Plugin
 */
final class AdminScopeTest extends TestCase {

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	private function bar_nodes(): array {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new \WP_Admin_Bar();
		add_filter( 'show_admin_bar', '__return_true' );
		Admin::admin_bar( $bar );
		return array_keys( (array) $bar->get_nodes() );
	}

	public function test_admin_bar_indicator_only_for_administrators_in_wp_admin(): void {
		set_current_screen( 'dashboard' );
		$this->login( 'administrator' );
		$this->assertContains( 'cordwp-status', $this->bar_nodes() );

		foreach ( array( 'editor', 'author', 'contributor' ) as $role ) {
			$this->login( $role );
			$this->assertNotContains( 'cordwp-status', $this->bar_nodes(), $role );
		}

		// Front end: nothing, not even for administrators.
		unset( $GLOBALS['current_screen'] );
		$this->login( 'administrator' );
		$this->assertFalse( is_admin() );
		$this->assertNotContains( 'cordwp-status', $this->bar_nodes() );
		$this->assertFalse( has_action( 'wp_head', array( Admin::class, 'admin_bar_style' ) ) );
	}

	public function test_admin_bar_style_is_an_enqueued_inline_style(): void {
		set_current_screen( 'dashboard' );
		$this->login( 'administrator' );
		add_filter( 'show_admin_bar', '__return_true' );
		Admin::admin_bar_style();
		$this->assertTrue( wp_style_is( 'cordwp-admin-bar', 'enqueued' ) );
		$this->assertNotEmpty( wp_styles()->get_data( 'cordwp-admin-bar', 'after' ) );
	}

	public function test_wp_version_notice_only_on_the_plugins_screen(): void {
		$this->login( 'administrator' );
		set_current_screen( 'dashboard' );
		ob_start();
		Plugin::notice_needs_wp_69();
		$this->assertSame( '', ob_get_clean() );

		set_current_screen( 'plugins' );
		ob_start();
		Plugin::notice_needs_wp_69();
		$this->assertStringContainsString( 'notice-error', (string) ob_get_clean() );

		$this->login( 'editor' );
		ob_start();
		Plugin::notice_needs_wp_69();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_no_dashboard_widgets_or_global_notices(): void {
		$this->assertFalse( $this->hooked_by_cordwp( 'wp_dashboard_setup' ) );
		$this->assertFalse( $this->hooked_by_cordwp( 'admin_notices' ) );
		$this->assertFalse( $this->hooked_by_cordwp( 'all_admin_notices' ) );
		$this->assertFalse( $this->hooked_by_cordwp( 'network_admin_notices' ) );
	}

	private function hooked_by_cordwp( string $hook ): bool {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) ) {
			return false;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$fn = $cb['function'];
				if ( is_array( $fn ) && is_string( $fn[0] ) && str_starts_with( $fn[0], 'CordWP\\' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public function test_consent_page_prints_styles_through_the_styles_api(): void {
		$html = (string) ConsentPage::error( 'test' )->get_data();
		$this->assertStringContainsString( 'cordwp-consent-inline-css', $html );
		$this->assertSame( 1, substr_count( $html, '<style' ) );
		$this->assertStringNotContainsString( '<script', $html );

		// A second page in the same request still gets its styles.
		$again = (string) ConsentPage::paused()->get_data();
		$this->assertStringContainsString( 'cordwp-consent-inline-css', $again );
	}
}
