<?php
/**
 * Plugin and theme abilities: read-only lists. Turning plugins on or off and
 * switching themes is remote administration and is not offered.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

/**
 * @covers \CordWP\Abilities\Plugins
 * @covers \CordWP\Abilities\Themes
 */
final class PluginsThemesTest extends TestCase {

	private const PLUGIN = 'hello.php';

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		deactivate_plugins( self::PLUGIN, true );
	}

	public function test_list_plugins(): void {
		$list = $this->run_ability( 'cordwp/list-plugins' );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$files = array_column( $list['plugins'], 'plugin' );
		$this->assertContains( self::PLUGIN, $files );

		$inactive = $this->run_ability( 'cordwp/list-plugins', array( 'status' => 'inactive' ) );
		$this->assertContains( self::PLUGIN, array_column( $inactive['plugins'], 'plugin' ) );
	}

	public function test_list_themes(): void {
		$list = $this->run_ability( 'cordwp/list-themes' );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$active = wp_list_filter( $list['themes'], array( 'active' => true ) );
		$this->assertCount( 1, $active );
		$this->assertSame( get_stylesheet(), array_values( $active )[0]['theme'] );
	}

	public function test_no_remote_administration_abilities(): void {
		foreach ( array( 'cordwp/activate-plugin', 'cordwp/deactivate-plugin', 'cordwp/switch-theme', 'cordwp/install-plugin', 'cordwp/delete-plugin' ) as $name ) {
			$this->assertFalse( wp_has_ability( $name ), $name . ' must not be registered' );
		}
		// No CordWP ability is allowed to change plugins, themes or users.
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( ! str_starts_with( $name, 'cordwp/' ) || ! preg_match( '/plugin|theme|user/', $name ) ) {
				continue;
			}
			$this->assertMatchesRegularExpression( '#^cordwp/(list|get)-#', $name, $name . ' must be read-only' );
			$this->assertTrue( (bool) ( $ability->get_meta()['annotations']['readonly'] ?? false ), $name . ' must be annotated read-only' );
		}
		$this->assertFalse( \CordWP\Journal::has_type( 'plugin' ) );
		$this->assertFalse( \CordWP\Journal::has_type( 'theme' ) );
	}

	public function test_permission_denied_for_editors(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->login( 'editor' );
		$this->assertWPError( $this->run_ability( 'cordwp/list-plugins' ) );
		$this->assertWPError( $this->run_ability( 'cordwp/list-themes' ) );
	}
}
