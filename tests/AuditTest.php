<?php
/**
 * Activity log: statuses, nested calls, denials, redaction, truncation.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Audit;
use TetherPress\Journal;

/**
 * @covers \TetherPress\Audit
 * @covers \TetherPress\Gate
 */
final class AuditTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
	}

	public function test_success_is_done(): void {
		$this->run_ability( 'tetherpress/site-info' );
		$rows = $this->audit_rows( 'tetherpress/site-info' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'done', $rows[0]['status'] );
		$this->assertSame( 'read', $rows[0]['tier'] );
	}

	public function test_wp_error_result_is_error(): void {
		$this->assertWPError( $this->run_ability( 'tetherpress-test/fail' ) );
		$rows = $this->audit_rows( 'tetherpress-test/fail' );
		$this->assertSame( 'error', $rows[0]['status'] );
		$this->assertSame( 'Inner failure ✓', $rows[0]['detail'] );
	}

	public function test_exception_is_error(): void {
		// WordPress 6.9 and 7.0 let the exception through; 7.1+ catch it and return a WP_Error.
		try {
			$result = $this->run_ability( 'tetherpress-test/throw' );
			$this->assertWPError( $result );
			$this->assertStringContainsString( 'Boom', $result->get_error_message() );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Boom', $e->getMessage() );
		}
		$rows = $this->audit_rows( 'tetherpress-test/throw' );
		$this->assertSame( 'error', $rows[0]['status'] );
		$this->assertSame( 'Boom', $rows[0]['detail'] );
	}

	public function test_nested_calls_keep_the_stack_in_sync(): void {
		$this->assertSame( array( 'ok' => true ), $this->run_ability( 'tetherpress-test/outer' ) );
		$this->assertSame( 'done', $this->audit_rows( 'tetherpress-test/outer' )[0]['status'] );
		$this->assertSame( 'error', $this->audit_rows( 'tetherpress-test/fail' )[0]['status'] );

		// The next call is not mixed up with the earlier ones.
		$this->run_ability( 'tetherpress/site-info' );
		$this->assertSame( 'done', $this->audit_rows( 'tetherpress/site-info' )[0]['status'] );
	}

	public function test_denial_logged_once_and_permission_check_has_no_side_effects(): void {
		update_option( 'tetherpress_disabled_abilities', array( 'tetherpress/site-info' ) );
		$ability = wp_get_ability( 'tetherpress/site-info' );

		$this->assertWPError( $ability->check_permissions() );
		$this->assertWPError( $ability->check_permissions() );
		$this->assertSame( array(), $this->audit_rows( 'tetherpress/site-info' ), 'permission callback wrote nothing' );

		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->assertWPError( $ability->execute() );
		Audit::flush_denials();
		Audit::flush_denials();
		$rows = $this->audit_rows( 'tetherpress/site-info' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'denied', $rows[0]['status'] );
	}

	public function test_open_calls_are_closed_by_tool_result_and_shutdown(): void {
		Audit::tool_start( array() );
		Audit::before( 'tetherpress/site-info', array() );
		Audit::tool_result( new \WP_Error( 'x', 'Tool broke' ) );
		$rows = $this->audit_rows( 'tetherpress/site-info' );
		$this->assertSame( 'error', $rows[0]['status'] );
		$this->assertSame( 'Tool broke', $rows[0]['detail'] );

		Audit::before( 'tetherpress/list-posts', array() );
		Audit::shutdown();
		$this->assertSame( 'error', $this->audit_rows( 'tetherpress/list-posts' )[0]['status'] );
	}

	public function test_not_logged_for_people_in_wp_admin(): void {
		remove_filter( 'tetherpress_is_agent_request', '__return_true' );
		$this->run_ability( 'tetherpress/site-info' );
		$this->assertSame( array(), $this->audit_rows( 'tetherpress/site-info' ) );
	}

	public function test_client_name_is_recorded(): void {
		$client = static fn(): string => 'Claude Desktop';
		add_filter( 'tetherpress_audit_client', $client );
		$this->run_ability( 'tetherpress/site-info' );
		$result = $this->run_ability( 'tetherpress/create-post', array( 'title' => 'From Claude' ) );
		remove_filter( 'tetherpress_audit_client', $client );

		$this->assertSame( 'Claude Desktop', $this->audit_rows( 'tetherpress/site-info' )[0]['client'] );
		$this->assertSame( 'Claude Desktop', Journal::get( $result['change_id'] )['client'] );
		$this->assertSame( 1, Journal::recent( array( 'client' => 'Claude Desktop' ) )['total'] );
		$this->assertSame(
			1,
			Audit::recent(
				array(
					'client'  => 'Claude Desktop',
					'ability' => 'tetherpress/site-info',
				)
			)['total']
		);
	}

	public function test_recent_and_failures(): void {
		$this->run_ability( 'tetherpress/site-info' );
		$this->run_ability( 'tetherpress-test/fail' );

		$errors = Audit::recent( array( 'status' => 'error' ) );
		$this->assertSame( 1, $errors['total'] );
		$this->assertSame( 'tetherpress-test/fail', $errors['items'][0]['ability'] );

		$writes = Audit::recent( array( 'hide_reads' => true ) );
		$this->assertNotContains( 'tetherpress/site-info', array_column( $writes['items'], 'ability' ) );

		$failures = Audit::failures( time() - HOUR_IN_SECONDS );
		$this->assertSame( array( 'tetherpress-test/fail' ), array_column( $failures, 'ability' ) );
		$this->assertSame( array(), Audit::failures( time() + HOUR_IN_SECONDS ) );
	}

	/**
	 * @dataProvider redaction_cases
	 */
	public function test_redaction_table( string $key, bool $secret ): void {
		$this->assertSame( $secret, Audit::is_secret_key( $key ), $key );
		$json = Audit::redact( array( $key => 'value-123' ) );
		$this->assertSame( $secret, ! str_contains( $json, 'value-123' ), $key );
	}

	/** @return array<int, array{0: string, 1: bool}> */
	public function redaction_cases(): array {
		return array(
			array( 'author', false ),
			array( 'post_author', false ),
			array( 'authors', false ),
			array( 'title', false ),
			array( 'content', false ),
			array( 'keyword', false ),
			array( 'auth', true ),
			array( 'Authorization', true ),
			array( 'auth_token', true ),
			array( 'access_token', true ),
			array( 'refreshToken', true ),
			array( 'password', true ),
			array( 'user_pass', true ),
			array( 'new-password', true ),
			array( 'secret', true ),
			array( 'client_secret', true ),
			array( 'api_key', true ),
			array( 'apiKey', true ),
			array( 'X-API-Key', true ),
			array( 'cookie', true ),
			array( 'AUTH_SALT', true ),
			array( 'private_key', true ),
			array( 'privateKey', true ),
		);
	}

	public function test_nested_values_are_masked(): void {
		$json = Audit::redact(
			array(
				'parameters' => array(
					'author'   => 7,
					'settings' => array( 'smtp_password' => 'hunter2' ),
				),
			)
		);
		$this->assertStringContainsString( '"author":7', $json );
		$this->assertStringNotContainsString( 'hunter2', $json );
	}

	public function test_truncation_is_utf8_safe(): void {
		$json = Audit::redact( array( 'content' => str_repeat( '😀', 3000 ) ) );
		$this->assertTrue( mb_check_encoding( $json, 'UTF-8' ) );
		$this->assertStringEndsWith( '…[truncated]', $json );
		$this->assertLessThanOrEqual( 4000 + strlen( '…[truncated]' ), strlen( $json ) );
	}
}
