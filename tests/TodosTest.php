<?php
/**
 * Home "Needs you": repeated failures share one card; refusals the admin caused stay out.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Admin\Todos;
use TetherPress\Gate;
use TetherPress\Install;

/**
 * @covers \TetherPress\Admin\Todos
 */
final class TodosTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		set_transient( 'tetherpress_health', array(), 600 );
	}

	public function tear_down(): void {
		delete_transient( 'tetherpress_health' );
		parent::tear_down();
	}

	private function add_failure( string $ability, string $status, string $detail, string $client = 'Claude' ): int {
		global $wpdb;
		$wpdb->insert(
			Install::table( 'audit' ),
			array(
				'ability'    => $ability,
				'tier'       => 'read',
				'user_id'    => get_current_user_id(),
				'client'     => $client,
				'status'     => $status,
				'detail'     => $detail,
				'input'      => '{"id":987654}',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** @return array<int, array<string, mixed>> */
	private function failure_cards(): array {
		return array_values( array_filter( Todos::all(), static fn( $t ) => str_starts_with( $t['id'], 'fail-' ) ) );
	}

	public function test_repeated_failures_share_one_card_and_admin_choices_stay_out(): void {
		$this->add_failure( 'tetherpress/get-post', 'error', 'No post with that id.' );
		$this->add_failure( 'tetherpress/get-post', 'error', 'No post with that id.' );
		$last = $this->add_failure( 'tetherpress/get-post', 'error', 'No post with that id.' );
		$this->add_failure( 'tetherpress/update-post', 'error', 'The title is too long.' );
		$this->add_failure( 'tetherpress/site-info', 'denied', Gate::reason_paused() );
		$this->add_failure( 'tetherpress/delete-post', 'denied', Gate::reason_turned_off() );

		$cards = $this->failure_cards();
		$this->assertCount( 2, $cards );
		$this->assertStringContainsString( '(3 times)', $cards[0]['title'] . $cards[1]['title'] );
		$grouped = str_contains( $cards[0]['title'], '(3 times)' ) ? $cards[0] : $cards[1];
		$this->assertSame( '/activity/a-' . $last, $grouped['action']['to'], 'The card opens the newest failure.' );
	}

	public function test_dismissing_hides_the_group_until_it_happens_again(): void {
		$this->add_failure( 'tetherpress/get-post', 'error', 'No post with that id.' );
		$this->add_failure( 'tetherpress/get-post', 'error', 'No post with that id.' );
		$card = $this->failure_cards()[0];
		Todos::dismiss( $card['id'] );
		$this->assertCount( 0, $this->failure_cards() );

		$this->add_failure( 'tetherpress/get-post', 'error', 'No post with that id.' );
		$cards = $this->failure_cards();
		$this->assertCount( 1, $cards );
		$this->assertStringNotContainsString( 'times)', $cards[0]['title'] );
	}
}
