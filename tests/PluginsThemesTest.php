<?php
/**
 * Plugin and theme abilities: list, activate, deactivate, switch, with undo.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

/**
 * @covers \CordWP\Abilities\Plugins
 * @covers \CordWP\Abilities\Themes
 * @covers \CordWP\CoreTypes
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

		$self = wp_list_filter( $list['plugins'], array( 'plugin' => plugin_basename( CORDWP_FILE ) ) );
		foreach ( $self as $item ) {
			$this->assertFalse( $item['can_turn_off'] );
		}

		$inactive = $this->run_ability( 'cordwp/list-plugins', array( 'status' => 'inactive' ) );
		$this->assertContains( self::PLUGIN, array_column( $inactive['plugins'], 'plugin' ) );
	}

	public function test_activate_undo_redo_and_conflict(): void {
		$preview = $this->run_ability(
			'cordwp/activate-plugin',
			array(
				'plugin'  => 'hello',
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertFalse( is_plugin_active( self::PLUGIN ) );

		$result = $this->run_ability( 'cordwp/activate-plugin', array( 'plugin' => 'hello' ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( self::PLUGIN, $result['plugin'] );
		$this->assertTrue( is_plugin_active( self::PLUGIN ) );

		$undo = $this->run_ability( 'cordwp/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertFalse( is_plugin_active( self::PLUGIN ) );

		$redo = $this->run_ability( 'cordwp/undo', array( 'change_id' => $undo['redo_id'] ) );
		$this->assertIsArray( $redo, is_wp_error( $redo ) ? $redo->get_error_message() : '' );
		$this->assertTrue( is_plugin_active( self::PLUGIN ) );

		// Someone turns it off in wp-admin; undoing the activation would now be a conflict.
		deactivate_plugins( self::PLUGIN, true );
		$conflict = $this->run_ability( 'cordwp/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'cordwp_conflict', $conflict->get_error_code() );
	}

	public function test_deactivate_refuses_cordwp_and_unknown_plugins(): void {
		$self = $this->run_ability( 'cordwp/deactivate-plugin', array( 'plugin' => plugin_basename( CORDWP_FILE ) ) );
		$this->assertWPError( $self );
		$this->assertSame( 'cordwp_forbidden', $self->get_error_code() );

		$unknown = $this->run_ability( 'cordwp/activate-plugin', array( 'plugin' => 'not-installed' ) );
		$this->assertWPError( $unknown );
		$this->assertSame( 'cordwp_not_found', $unknown->get_error_code() );

		$empty = $this->run_ability( 'cordwp/activate-plugin', array( 'plugin' => '' ) );
		$this->assertSame( 'ability_invalid_input', $empty->get_error_code() );

		activate_plugin( self::PLUGIN );
		$off = $this->run_ability( 'cordwp/deactivate-plugin', array( 'plugin' => self::PLUGIN ) );
		$this->assertIsArray( $off, is_wp_error( $off ) ? $off->get_error_message() : '' );
		$this->assertFalse( $off['active'] );
		$back = $this->run_ability( 'cordwp/undo', array( 'change_id' => $off['change_id'] ) );
		$this->assertIsArray( $back, is_wp_error( $back ) ? $back->get_error_message() : '' );
		$this->assertTrue( is_plugin_active( self::PLUGIN ) );
	}

	public function test_permission_denied_for_editors(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->login( 'editor' );
		$this->assertWPError( $this->run_ability( 'cordwp/list-plugins' ) );
		$this->assertWPError( $this->run_ability( 'cordwp/activate-plugin', array( 'plugin' => self::PLUGIN ) ) );
		$this->assertWPError( $this->run_ability( 'cordwp/list-themes' ) );
		$this->assertWPError( $this->run_ability( 'cordwp/switch-theme', array( 'theme' => 'twentytwentyfour' ) ) );
	}

	public function test_switch_theme_and_undo(): void {
		$original = get_stylesheet();
		$target   = 'twentytwentyfour' === $original ? 'twentytwentyfive' : 'twentytwentyfour';

		$list = $this->run_ability( 'cordwp/list-themes' );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$this->assertContains( $target, array_column( $list['themes'], 'theme' ) );

		$result = $this->run_ability( 'cordwp/switch-theme', array( 'theme' => $target ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $target, get_option( 'stylesheet' ) );
		$this->assertSame( $original, $result['previous'] );

		$undo = $this->run_ability( 'cordwp/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( $original, get_option( 'stylesheet' ) );

		$missing = $this->run_ability( 'cordwp/switch-theme', array( 'theme' => 'no-such-theme' ) );
		$this->assertWPError( $missing );
	}
}
