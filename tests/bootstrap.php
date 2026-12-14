<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests environment) and TetherPress.
 *
 * Run: npx @wordpress/env@10 run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit
 *
 * @package TetherPress
 */

$tetherpress_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $tetherpress_tests_dir ) {
	$tetherpress_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $tetherpress_tests_dir . '/includes/functions.php' ) ) {
	echo "WordPress test suite not found in {$tetherpress_tests_dir}. Run the tests inside wp-env's tests-cli container." . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

require_once $tetherpress_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/tetherpress.php';
	}
);

// Test-only abilities: an outer ability that calls an inner one, and one that fails.
tests_add_filter(
	'wp_abilities_api_init',
	static function (): void {
		$base = array(
			'category'            => 'tetherpress',
			'permission_callback' => '__return_true',
			'meta'                => array( 'show_in_rest' => true ),
		);
		wp_register_ability(
			'tetherpress-test/fail',
			$base + array(
				'label'            => 'Fail',
				'description'      => 'Always returns an error.',
				'execute_callback' => static fn() => new WP_Error( 'test_fail', 'Inner failure ✓' ),
			)
		);
		wp_register_ability(
			'tetherpress-test/throw',
			$base + array(
				'label'            => 'Throw',
				'description'      => 'Always throws.',
				'execute_callback' => static function () {
					throw new RuntimeException( 'Boom' );
				},
			)
		);
		wp_register_ability(
			'tetherpress-test/outer',
			$base + array(
				'label'            => 'Outer',
				'description'      => 'Calls the failing ability, then succeeds.',
				'execute_callback' => static function () {
					$inner = wp_get_ability( 'tetherpress-test/fail' );
					$inner->execute();
					return array( 'ok' => true );
				},
			)
		);
	}
);

require $tetherpress_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/TestCase.php';
