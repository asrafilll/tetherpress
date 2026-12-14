<?php
/**
 * The admin REST API: who may use it, the activity list, undo/redo, settings and abilities.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Admin\Apps;
use TetherPress\Admin\ChangeLog;
use TetherPress\Admin\Describe;
use TetherPress\Admin\RestController;
use TetherPress\Install;
use TetherPress\Journal;
use WP_REST_Request;

/**
 * @covers \TetherPress\Admin\RestController
 * @covers \TetherPress\Admin\ChangeLog
 * @covers \TetherPress\Admin\Describe
 * @covers \TetherPress\Admin\Apps
 * @covers \TetherPress\Admin\SiteSettings
 * @covers \TetherPress\Admin\AbilityList
 */
final class AdminTest extends TestCase {

	/**
	 * Starts the REST server once, before tests track deprecations: mcp-adapter
	 * reports itself as bundled the first time it boots, which is expected.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		rest_get_server();
	}

	/** Runs an admin route as a person in wp-admin (not an agent). */
	private function call( string $method, string $path, array $body = array() ): \WP_REST_Response {
		remove_filter( 'tetherpress_is_agent_request', '__return_true' );
		$req = new WP_REST_Request( $method, '/tetherpress/v1/admin' . $path );
		if ( 'GET' === $method ) {
			$req->set_query_params( $body );
		} else {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( $body ) );
		}
		$res = rest_do_request( $req );
		add_filter( 'tetherpress_is_agent_request', '__return_true' );
		return $res;
	}

	/** An agent edit of a post, journaled like tetherpress/update-post does. */
	private function agent_edit( int $post_id, string $title ): string {
		$res = Journal::write(
			'tetherpress/update-post',
			static function ( $cs ) use ( $post_id, $title ) {
				$cs->post_before( $post_id );
				wp_update_post(
					array(
						'ID'         => $post_id,
						'post_title' => $title,
					)
				);
				return array( 'ok' => true );
			}
		);
		$this->assertIsArray( $res );
		return (string) $res['change_id'];
	}

	public function test_agents_are_refused(): void {
		$this->login( 'administrator' );
		$req = new WP_REST_Request( 'POST', '/tetherpress/v1/admin/settings' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( '{"enabled":false}' );
		$res = rest_do_request( $req );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( '1', get_option( 'tetherpress_enabled' ) );
	}

	public function test_capabilities(): void {
		$this->login( 'editor' );
		$this->assertSame( 200, $this->call( 'GET', '/home' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/abilities' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/settings' )->get_status() );
		$this->login( 'subscriber' );
		$this->assertSame( 403, $this->call( 'GET', '/home' )->get_status() );
	}

	public function test_activity_lists_a_change_in_plain_words(): void {
		$this->login( 'administrator' );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About',
			)
		);
		$id   = $this->agent_edit( $page, 'About us' );

		$res = $this->call( 'GET', '/changes', array( 'range' => 'all' ) );
		$this->assertSame( 200, $res->get_status() );
		$item = $res->get_data()['items'][0];
		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Edited page “About us”', $item['title'] );
		$this->assertSame( 'Title', $item['detail'] );
		$this->assertTrue( $item['can_undo'] );

		$detail = $this->call( 'GET', '/changes/' . $id )->get_data();
		$this->assertSame( 'post_title', $detail['fields'][0]['key'] );
		$this->assertSame( 'About', $detail['fields'][0]['before'] );
		$this->assertSame( 'About us', $detail['fields'][0]['after'] );
	}

	public function test_failures_show_in_activity_and_home(): void {
		$user = $this->login( 'administrator' );
		global $wpdb;
		$wpdb->insert(
			Install::table( 'audit' ),
			array(
				'ability'    => 'woocommerce/update-product',
				'tier'       => 'write',
				'user_id'    => $user,
				'client'     => 'Claude',
				'status'     => 'error',
				'detail'     => 'WooCommerce needs the price as a number',
				'input'      => '{}',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$items = $this->call( 'GET', '/changes', array( 'type' => 'failed' ) )->get_data()['items'];
		$this->assertCount( 1, $items );
		$this->assertSame( 'failed', $items[0]['kind'] );
		$this->assertSame( 'Claude', $items[0]['app']['name'] );

		$todos = $this->call( 'GET', '/home' )->get_data()['todos'];
		$fail  = array_values( array_filter( $todos, static fn( $t ) => str_starts_with( $t['id'], 'fail-' ) ) );
		$this->assertCount( 1, $fail );
		$this->assertStringStartsWith( 'Claude couldn’t', $fail[0]['title'] );

		$this->assertSame( 200, $this->call( 'POST', '/todos/' . $fail[0]['id'] . '/dismiss' )->get_status() );
		$todos = $this->call( 'GET', '/home' )->get_data()['todos'];
		$this->assertEmpty( array_filter( $todos, static fn( $t ) => $t['id'] === $fail[0]['id'] ) );
	}

	public function test_undo_then_redo(): void {
		$this->login( 'administrator' );
		$post = self::factory()->post->create( array( 'post_title' => 'Old' ) );
		$id   = $this->agent_edit( $post, 'New' );

		$undo = $this->call( 'POST', '/changes/' . $id . '/undo' );
		$this->assertSame( 200, $undo->get_status() );
		$this->assertSame( 'Old', get_post( $post )->post_title );
		$this->assertNotEmpty( $undo->get_data()['redo_id'] );

		$redo = $this->call( 'POST', '/changes/' . $id . '/redo' );
		$this->assertSame( 200, $redo->get_status() );
		$this->assertSame( 'New', get_post( $post )->post_title );
	}

	public function test_undo_conflict_is_409_until_forced(): void {
		$this->login( 'administrator' );
		$post = self::factory()->post->create( array( 'post_title' => 'One' ) );
		$id   = $this->agent_edit( $post, 'Two' );
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Three',
			)
		);

		$conflicts = ChangeLog::conflicts( $id );
		$this->assertSame( array( 'post_title' ), $conflicts[0]['fields'] );

		$res = $this->call( 'POST', '/changes/' . $id . '/undo' );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'Three', get_post( $post )->post_title );

		$res = $this->call( 'POST', '/changes/' . $id . '/undo', array( 'force' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'One', get_post( $post )->post_title );
	}

	public function test_settings_validate_and_save(): void {
		$this->login( 'administrator' );
		$this->assertSame( 400, $this->call( 'POST', '/settings', array( 'connect_role' => 'subscriber' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/settings', array( 'history_days' => 7 ) )->get_status() );

		$res = $this->call(
			'POST',
			'/settings',
			array(
				'enabled'      => false,
				'connect_role' => 'administrator',
				'history_days' => 30,
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '0', get_option( 'tetherpress_enabled' ) );
		$this->assertSame( 'administrator', get_option( 'tetherpress_connect_role' ) );
		$this->assertSame( 30, (int) get_option( 'tetherpress_history_days' ) );
	}

	public function test_abilities_switch_one_group_and_all(): void {
		$this->login( 'administrator' );
		$this->call(
			'POST',
			'/abilities',
			array(
				'name'    => 'tetherpress/update-post',
				'enabled' => false,
			)
		);
		$this->assertSame( array( 'tetherpress/update-post' ), get_option( 'tetherpress_disabled_abilities' ) );

		$this->call(
			'POST',
			'/abilities',
			array(
				'group'   => 'tetherpress:posts',
				'enabled' => true,
			)
		);
		$this->assertSame( array(), get_option( 'tetherpress_disabled_abilities' ) );

		$data = $this->call(
			'POST',
			'/abilities',
			array(
				'all'     => true,
				'enabled' => false,
			)
		)->get_data();
		$this->assertSame( 0, $data['on'] );
		$this->assertNotContains( 'mcp-adapter/execute-ability', get_option( 'tetherpress_disabled_abilities' ) );
	}

	public function test_connections_list_and_disconnect(): void {
		$user = $this->login( 'administrator' );
		$key  = $this->call( 'POST', '/connections/key', array( 'label' => 'Zed on my laptop' ) );
		$this->assertSame( 200, $key->get_status() );
		$id = $key->get_data()['id'];
		$this->assertStringStartsWith( 'key:' . $user . ':', $id );

		$items = $this->call( 'GET', '/connections' )->get_data()['items'];
		$this->assertSame( 'Zed', $items[0]['app']['name'] );
		$this->assertSame( 0, $items[0]['changes'] );

		// The id has colons; the route must take it as typed.
		$this->assertSame( 200, $this->call( 'DELETE', '/connections/' . $id )->get_status() );
		$this->assertSame( array(), $this->call( 'GET', '/connections' )->get_data()['items'] );
		$this->assertSame( 404, $this->call( 'DELETE', '/connections/' . $id )->get_status() );
	}

	public function test_app_names(): void {
		$this->assertSame( 'cursor', Apps::key_for( 'Bagas laptop — Cursor + Claude Code (kantor)' ) );
		$this->assertSame( 'claude-code', Apps::key_for( 'claude-code' ) );
		$this->assertSame( 'Zed', Apps::identity( 'Zed on my laptop' )['name'] );
		$this->assertSame( 'My own agent', Apps::identity( 'My own agent' )['name'] );
		$this->assertSame( 'AI app', Apps::identity( '' )['name'] );
	}

	public function test_text_strips_block_markup(): void {
		$this->assertSame( "Hello\nWorld", Describe::text( '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph --><p>World</p>' ) );
		$this->assertSame( 'a', Describe::value( array( 'a' ) ) );
		$this->assertSame(
			'Tag',
			Describe::value(
				array(
					'value'    => 'Tag',
					'autoload' => 'on',
				)
			)
		);
	}

	public function test_csv_cells_cannot_run_formulas(): void {
		$this->assertSame( "'=SUM(A1)", RestController::csv_safe( '=SUM(A1)' ) );
		$this->assertSame( 'Plain', RestController::csv_safe( 'Plain' ) );
	}
}
