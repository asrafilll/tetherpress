<?php
/**
 * Health check: a site that cannot call itself is "not checked", never a scary failure.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Health\Checks;

/**
 * @covers \TetherPress\Health\Checks
 */
final class HealthChecksTest extends TestCase {

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_transient( 'tetherpress_health' );
		parent::tear_down();
	}

	/** @return array<string, array<string, mixed>> */
	private function run_checks(): array {
		$out = array();
		foreach ( Checks::run( true ) as $check ) {
			$out[ $check['id'] ] = $check;
		}
		return $out;
	}

	public function test_failed_loopback_is_not_checked_and_has_no_raw_error(): void {
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to localhost port 8896' ) );
		$checks = $this->run_checks();
		$this->assertSame( 'warn', $checks['rest_api']['status'] );
		$this->assertStringNotContainsString( 'cURL', $checks['rest_api']['detail'] );
		foreach ( $checks as $check ) {
			$this->assertNotSame( 'fail', $check['status'], $check['id'] . ' must not fail only because the site cannot call itself' );
		}
	}

	public function test_blocked_rest_api_is_a_failure_with_a_next_step(): void {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => 'Forbidden',
				'response' => array(
					'code'    => 403,
					'message' => 'Forbidden',
				),
				'cookies'  => array(),
			)
		);
		$checks = $this->run_checks();
		$this->assertSame( 'fail', $checks['rest_api']['status'] );
		$this->assertStringContainsString( '403', $checks['rest_api']['detail'] );
		$this->assertStringContainsString( 'Allow /wp-json/', $checks['rest_api']['detail'] );
	}
}
