<?php
/**
 * Shared helpers for pack tests.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Journal;
use TetherPress\Packs\Packs;

/**
 * Base for pack tests. With TETHERPRESS_TESTS_NO_PACK_PLUGINS=1 the third-party
 * plugins are not loaded: tests that need them skip, and test_inactive runs.
 */
abstract class PackTestCase extends TestCase {

	/** Pack id under test. */
	abstract protected function pack_id(): string;

	/** Skips when the pack's plugin is not loaded in this run. */
	protected function need_plugin(): void {
		if ( ! TETHERPRESS_TESTS_PACK_PLUGINS ) {
			$this->markTestSkipped( 'Pack plugins are not loaded in this run.' );
		}
		$this->assertSame( Packs::STATUS_ACTIVE, Packs::all()[ $this->pack_id() ]['status'], 'The plugin is loaded, so the pack is active.' );
	}

	public function test_detection_matches_plugin(): void {
		$pack = Packs::all()[ $this->pack_id() ];
		$this->assertNotEmpty( $pack['abilities'] );
		foreach ( $pack['abilities'] as $name ) {
			$this->assertStringStartsWith( 'tetherpress/' . $this->pack_id() . '-', $name );
		}
		if ( TETHERPRESS_TESTS_PACK_PLUGINS ) {
			$this->assertSame( Packs::STATUS_ACTIVE, $pack['status'] );
			foreach ( $pack['abilities'] as $name ) {
				$this->assertTrue( wp_has_ability( $name ), "{$name} is registered" );
				$this->assertSame( Packs::category( $this->pack_id() ), wp_get_ability( $name )->get_category() );
			}
		} else {
			// Plugin missing: the pack reports it and registers nothing; the rest of TetherPress works.
			$this->assertSame( Packs::STATUS_NOT_INSTALLED, $pack['status'] );
			foreach ( $pack['abilities'] as $name ) {
				$this->assertFalse( wp_has_ability( $name ), "{$name} is not registered" );
			}
			$this->assertTrue( wp_has_ability( 'tetherpress/site-info' ) );
		}
	}

	/**
	 * Undoes a change through the ability, as an agent would.
	 *
	 * @param array<string, mixed> $extra Extra undo input.
	 * @return mixed
	 */
	protected function undo( string $change_id, array $extra = array() ) {
		return $this->run_ability( 'tetherpress/undo', array( 'change_id' => $change_id ) + $extra );
	}

	/** Asserts the result is a WP_Error with that code. */
	protected function assertErrorCode( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code(), $result->get_error_message() );
	}

	/** Asserts the journal adapter of a pack type refuses undo when the plugin is missing. */
	protected function assert_type_refuses_without_plugin( string $type, string $key ): void {
		$adapter = Journal::adapter( $type );
		$this->assertArrayHasKey( 'can', $adapter );
		$result = ( $adapter['can'] )( $key, 'restore', null );
		$this->assertErrorCode( 'tetherpress_pack_unavailable', $result );
	}

	/** Runs a callback as if the action were firing (registration functions check doing_action()). */
	protected function during( string $action, callable $callback ): void {
		global $wp_current_filter;
		$wp_current_filter[] = $action; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test: simulate the action.
		try {
			$callback();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/** Re-registers pack abilities, as on a new request. */
	protected function reload_pack_abilities(): void {
		foreach ( Packs::packs() as $pack ) {
			foreach ( $pack->abilities() as $name ) {
				if ( wp_has_ability( $name ) ) {
					wp_unregister_ability( $name );
				}
			}
		}
		$this->during( 'wp_abilities_api_init', array( Packs::class, 'abilities' ) );
	}

	/** An image attachment id. */
	protected function image(): int {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}
}
