<?php
/**
 * Settings defaults, history retention, uninstall and the bundled-notice silencer.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Install;
use TetherPress\Plugin;
use TetherPress\Retention;
use TetherPress\Settings;

/**
 * @covers \TetherPress\Settings
 * @covers \TetherPress\Retention
 * @covers \TetherPress\Plugin
 */
final class SettingsTest extends TestCase {

	public function test_defaults(): void {
		foreach ( array_keys( Settings::DEFAULTS ) as $name ) {
			delete_option( $name );
		}
		$this->assertTrue( Settings::is_enabled() );
		$this->assertSame( array(), Settings::disabled_abilities() );
		$this->assertSame( 90, Settings::history_days() );
		$this->assertFalse( Settings::show_reads() );
		$this->assertSame( 'editor', Settings::connect_role() );
		$this->assertFalse( Settings::remove_data() );
		$this->assertFalse( Settings::dev_log() );
		$this->assertFalse( Settings::weekly_email() );
		$this->assertSame( array(), Settings::packs_disabled() );
		$this->assertSame( '1', get_option( 'tetherpress_enabled' ) );
		$this->assertSame( 90, get_option( 'tetherpress_history_days' ) );
	}

	public function test_sanitizers(): void {
		update_option( 'tetherpress_history_days', '-5' );
		$this->assertSame( 1, Settings::history_days() );
		update_option( 'tetherpress_connect_role', 'subscriber' );
		$this->assertSame( 'editor', Settings::connect_role() );
		update_option( 'tetherpress_connect_role', 'administrator' );
		$this->assertSame( 'administrator', Settings::connect_role() );
		update_option( 'tetherpress_disabled_abilities', array( 'a/b', '', 'a/b' ) );
		$this->assertSame( array( 'a/b' ), Settings::disabled_abilities() );
	}

	public function test_retention_deletes_old_rows_only(): void {
		global $wpdb;
		$changes = Install::table( 'changes' );
		$audit   = Install::table( 'audit' );
		$old     = gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS );
		$new     = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( $old, $new ) as $i => $date ) {
			$wpdb->insert(
				$changes,
				array(
					'change_set'  => 'retention-test-' . $i . str_repeat( 'x', 20 ),
					'ability'     => 'test/retention',
					'object_type' => 'option',
					'object_key'  => 'x',
					'created_at'  => $date,
				)
			);
			$wpdb->insert(
				$audit,
				array(
					'ability'    => 'test/retention',
					'status'     => 'done',
					'created_at' => $date,
				)
			);
		}
		update_option( 'tetherpress_history_days', 90 );
		$deleted = Retention::prune();
		$this->assertGreaterThanOrEqual( 1, $deleted['changes'] );
		$this->assertGreaterThanOrEqual( 1, $deleted['audit'] );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$changes} WHERE ability = 'test/retention'" ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$audit} WHERE ability = 'test/retention'" ) );
		$this->assertNotFalse( wp_next_scheduled( Retention::HOOK ) );
	}

	public function test_only_the_bundled_adapter_notice_is_silenced(): void {
		Plugin::note_deprecation( 'WP\MCP\Core\McpAdapter', 'WP\MCP\Core\McpAdapter is currently loaded as a bundled dependency instead of via the canonical MCP Adapter plugin.' );
		$this->assertFalse( Plugin::filter_deprecation( true ) );
		$this->assertTrue( Plugin::filter_deprecation( true ), 'one-shot' );

		Plugin::note_deprecation( 'WP\MCP\Core\McpAdapter', 'Some other reason' );
		$this->assertTrue( Plugin::filter_deprecation( true ) );
		Plugin::note_deprecation( 'some_other_function', '' );
		$this->assertTrue( Plugin::filter_deprecation( true ) );
		$this->assertNotFalse( has_filter( 'deprecated_function_trigger_error', array( Plugin::class, 'filter_deprecation' ) ) );
	}

	public function test_uninstall_keeps_data_by_default_and_removes_options_when_asked(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'core/tetherpress.php' );
		}
		update_option( 'tetherpress_remove_data', '0' );
		update_option( 'tetherpress_history_days', 30 );
		include dirname( __DIR__ ) . '/uninstall.php';
		$this->assertSame( 30, (int) get_option( 'tetherpress_history_days' ) );

		update_option( 'tetherpress_remove_data', '1' );
		tetherpress_uninstall_site();
		global $wpdb;
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'tetherpress\\_%'" );
		$this->assertSame( array(), $left );
	}
}
