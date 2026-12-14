<?php
/**
 * Shared helpers for TetherPress tests.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Audit;
use TetherPress\Gate;
use TetherPress\Install;

/**
 * Base test case: every test runs as an agent request, inside the suite's transaction.
 */
abstract class TestCase extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'tetherpress_journal_in_transaction', '__return_true' );
		add_filter( 'tetherpress_is_agent_request', '__return_true' );
		update_option( 'tetherpress_enabled', '1' );
		update_option( 'tetherpress_disabled_abilities', array() );
		Audit::reset();
		Gate::reset();
	}

	public function tear_down(): void {
		Audit::reset();
		Gate::reset();
		parent::tear_down();
	}

	/** Logs in a new user with a role and returns the id. */
	protected function login( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * Runs an ability the way MCP and REST do (validation, permission, execute).
	 *
	 * @param array<string, mixed>|null $input Input.
	 * @return mixed
	 */
	protected function run_ability( string $name, ?array $input = null ) {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, "Ability {$name} is registered" );
		return $ability->execute( $input );
	}

	/**
	 * Raw post row.
	 *
	 * @return array<string, string>
	 */
	protected function raw_post( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
	}

	/**
	 * Raw meta values.
	 *
	 * @return string[]
	 */
	protected function raw_meta( int $id, string $key ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $id, $key ) );
	}

	/** Number of journal rows for a change id. */
	protected function journal_rows( string $change_id ): int {
		global $wpdb;
		$table = Install::table( 'changes' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE change_set = %s", $change_id ) );
	}

	/**
	 * Audit rows for an ability, oldest first.
	 *
	 * @return array<int, array<string, string>>
	 */
	protected function audit_rows( string $ability ): array {
		global $wpdb;
		$table = Install::table( 'audit' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ability = %s ORDER BY id", $ability ), ARRAY_A );
	}

	/**
	 * Strings that break naive storage.
	 *
	 * @return string[]
	 */
	protected static function nasty_strings(): array {
		return array(
			'plain',
			'back\\slash \\\\ double \\n not-newline',
			"quotes \" ' ` and ''",
			'unicode ñ ü 漢字 עברית',
			'emoji 😀👍🏽👩‍👩‍👧',
			'a:1:{s:1:"x";i:1;}',
			's:3:"foo";',
			'b:0;',
			'i:42;',
			'{"url":"https:\/\/example.test\/a?b=1","u":"<script>"}',
			'<!-- wp:paragraph {"className":"x\\"y"} --><p>Block &amp; <strong>markup</strong></p><!-- /wp:paragraph -->',
			"tabs\tand\nnewlines\r\n",
			'%s %d %1$s {placeholder} %%',
			'',
			' leading and trailing spaces ',
			'0',
			str_repeat( 'long ✓ value ', 4000 ), // ~60 KB, fits a TEXT column.
		);
	}

	/** A nasty string picked with mt_rand (seed it first). */
	protected static function pick(): string {
		$list = self::nasty_strings();
		return $list[ mt_rand( 0, count( $list ) - 1 ) ] . ( mt_rand( 0, 1 ) ? '' : ' #' . mt_rand( 1, 999 ) );
	}
}
