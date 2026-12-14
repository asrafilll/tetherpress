<?php
/**
 * Weekly summary email: schedule, content, recipients, quiet weeks, redaction; developer log.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Audit;
use TetherPress\Install;
use TetherPress\Journal;
use TetherPress\WeeklyEmail;

/**
 * @covers \TetherPress\WeeklyEmail
 * @covers \TetherPress\Audit
 */
final class WeeklyEmailTest extends TestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
		// The test site is "localhost", which makes WordPress's default sender address invalid.
		add_filter( 'wp_mail_from', static fn() => 'wordpress@example.test' );
		WeeklyEmail::unschedule();
		update_option( 'tetherpress_weekly_email', '0' );
		update_option( 'tetherpress_dev_log', '0' );
		$this->admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Dewi',
				'user_email'   => 'dewi@example.test',
			)
		);
		// Health results without loopback requests: one problem with a fix.
		set_transient(
			'tetherpress_health',
			array(
				array(
					'id'     => 'authorization_header',
					'status' => 'fail',
					'title'  => 'Your server removes the sign-in header',
					'detail' => 'AI apps can’t sign in until this is fixed.',
					'fix'    => 'authorization_header',
				),
			),
			600
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'tetherpress_audit_client' );
		remove_all_filters( 'wp_mail_from' );
		WeeklyEmail::unschedule();
		delete_transient( 'tetherpress_health' );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/** Two changes by Claude (one undone) and one failed call. */
	private function make_activity(): void {
		wp_set_current_user( $this->admin );
		add_filter( 'tetherpress_audit_client', static fn() => 'claude-ai' );
		$a = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Spring menu',
				'status' => 'draft',
			)
		);
		$b = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Opening hours',
				'status' => 'draft',
			)
		);
		$this->assertIsArray( $a );
		$this->assertIsArray( $b );
		$this->assertIsArray( Journal::undo( $a['change_id'] ) );
		$this->assertWPError( $this->run_ability( 'tetherpress-test/fail' ) );
		Audit::reset();
		wp_set_current_user( 0 );
	}

	/** @return array<int, \MockPHPMailer|object> */
	private function sent(): array {
		$mailer = tests_retrieve_phpmailer_instance();
		return $mailer ? $mailer->mock_sent : array();
	}

	public function test_turning_the_setting_on_schedules_monday_morning_and_off_unschedules(): void {
		$this->assertFalse( wp_next_scheduled( WeeklyEmail::HOOK ) );

		update_option( 'tetherpress_weekly_email', '1' );
		$next = wp_next_scheduled( WeeklyEmail::HOOK );
		$this->assertIsInt( $next );
		$this->assertGreaterThan( time(), $next );
		$this->assertLessThanOrEqual( time() + WEEK_IN_SECONDS, $next );
		$local = ( new \DateTimeImmutable( '@' . $next ) )->setTimezone( wp_timezone() );
		$this->assertSame( '1 09:00', $local->format( 'N H:i' ) );
		$this->assertSame( 'weekly', wp_get_schedule( WeeklyEmail::HOOK ) );

		update_option( 'tetherpress_weekly_email', '0' );
		$this->assertFalse( wp_next_scheduled( WeeklyEmail::HOOK ) );
	}

	public function test_activation_schedules_and_deactivation_unschedules(): void {
		update_option( 'tetherpress_weekly_email', '1' );
		WeeklyEmail::unschedule();

		Install::activate();
		$this->assertIsInt( wp_next_scheduled( WeeklyEmail::HOOK ) );

		Install::deactivate();
		$this->assertFalse( wp_next_scheduled( WeeklyEmail::HOOK ) );
	}

	public function test_sync_on_init_repairs_a_missing_schedule(): void {
		update_option( 'tetherpress_weekly_email', '1' );
		WeeklyEmail::unschedule();
		WeeklyEmail::sync();
		$this->assertIsInt( wp_next_scheduled( WeeklyEmail::HOOK ) );
	}

	public function test_nothing_is_sent_in_a_quiet_week(): void {
		update_option( 'tetherpress_weekly_email', '1' );
		$this->assertSame( 0, WeeklyEmail::run() );
		$this->assertCount( 0, $this->sent() );
	}

	public function test_nothing_is_sent_when_the_setting_is_off(): void {
		$this->make_activity();
		$this->assertSame( 0, WeeklyEmail::run() );
		$this->assertCount( 0, $this->sent() );
	}

	public function test_summary_counts_changes_by_app_and_failures(): void {
		$this->make_activity();
		$summary = WeeklyEmail::summary( time() - WEEK_IN_SECONDS, time() + 1 );
		$this->assertSame( 2, $summary['changes'] );
		$this->assertSame( 1, $summary['undone'] );
		$this->assertSame( 'Claude', $summary['apps'][0]['name'] );
		$this->assertSame( 2, $summary['apps'][0]['changes'] );
		$this->assertSame( 1, $summary['failures'] );
		$this->assertStringStartsWith( 'Claude: Tried to ', $summary['failed'][0] );
	}

	public function test_sends_html_with_text_fallback_to_administrators_only(): void {
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'editor@example.test',
			)
		);
		$this->make_activity();
		update_option( 'tetherpress_weekly_email', '1' );

		// Every administrator (the test site's own admin and Dewi), never the editor.
		$this->assertSame( 2, WeeklyEmail::run() );
		$sent = $this->sent();
		$this->assertCount( 2, $sent );
		$to = array_map( static fn( $m ) => $m['to'][0][0], $sent );
		$this->assertContains( 'dewi@example.test', $to );
		$this->assertNotContains( 'editor@example.test', $to );
		$mail = $sent[ array_search( 'dewi@example.test', $to, true ) ];
		$this->assertStringContainsString( 'What AI apps did this week', $mail['subject'] );
		$this->assertStringContainsString( 'multipart/alternative', $mail['header'] );
		$this->assertStringContainsString( 'text/html', $mail['body'] );

		$html = $mail['body'];
		$this->assertStringContainsString( 'Hi Dewi,', $html );
		$this->assertStringContainsString( 'Changes by app', $html );
		$this->assertStringContainsString( 'Claude made 2 changes (1 was undone)', $html );
		$this->assertStringContainsString( '1 call failed', $html );
		$this->assertStringContainsString( 'Needs you', $html );
		$this->assertStringContainsString( 'Your server removes the sign-in header', $html );
		$this->assertStringContainsString( esc_url( admin_url( 'admin.php?page=tetherpress' ) ), $html );

		$mailer = tests_retrieve_phpmailer_instance();
		$text   = $mailer->AltBody; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertStringContainsString( '- Claude made 2 changes (1 was undone)', $text );
		$this->assertStringContainsString( admin_url( 'admin.php?page=tetherpress' ), $text );
		$this->assertStringNotContainsString( '<', $text );
	}

	public function test_dismissed_needs_you_items_are_left_out_per_person(): void {
		$this->make_activity();
		update_option( 'tetherpress_weekly_email', '1' );
		update_user_meta( $this->admin, 'tetherpress_dismissed_todos', array( 'health-authorization_header' => time() ) );
		$this->assertSame( 2, WeeklyEmail::run() );
		foreach ( $this->sent() as $mail ) {
			if ( 'dewi@example.test' === $mail['to'][0][0] ) {
				$this->assertStringNotContainsString( 'Needs you', $mail['body'] );
			} else {
				$this->assertStringContainsString( 'Needs you', $mail['body'], 'Other administrators still see it.' );
			}
		}
	}

	public function test_secrets_in_failure_details_are_masked(): void {
		global $wpdb;
		$wpdb->insert(
			Install::table( 'audit' ),
			array(
				'ability'    => 'tetherpress/get-post',
				'tier'       => 'read',
				'user_id'    => $this->admin,
				'client'     => 'Cursor',
				'status'     => 'error',
				'detail'     => 'Remote said: Authorization Bearer abcdef1234567890xyz with key abcd efgh ijkl mnop qrst uvwx',
				'input'      => '{"id":1}',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		update_option( 'tetherpress_weekly_email', '1' );
		$this->assertSame( 2, WeeklyEmail::run() );
		$body = $this->sent()[0]['body'] . tests_retrieve_phpmailer_instance()->AltBody; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertStringNotContainsString( 'abcdef1234567890xyz', $body );
		$this->assertStringNotContainsString( 'abcd efgh ijkl', $body );
		$this->assertStringContainsString( '[redacted]', $body );
	}

	public function test_scrub_masks_tokens_and_keeps_normal_text(): void {
		$this->assertSame( 'Bearer [redacted] ok', Audit::scrub( 'Bearer tpa_0123456789abcdef0123 ok' ) );
		$this->assertSame( 'token [redacted]', Audit::scrub( 'token tpr_0123456789abcdef0123456789' ) );
		$this->assertSame( 'Post not found.', Audit::scrub( 'Post not found.' ) );
	}

	public function test_developer_log_writes_one_line_per_failed_call(): void {
		$log      = (string) wp_tempnam( 'tp-devlog' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Capture error_log() in this test.
		try {
			wp_set_current_user( $this->admin );
			$this->assertWPError( $this->run_ability( 'tetherpress-test/fail' ) );
			$this->assertSame( '', (string) file_get_contents( $log ), 'Nothing is logged while the setting is off.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			update_option( 'tetherpress_dev_log', '1' );
			add_filter( 'tetherpress_audit_client', static fn() => 'Claude' );
			Audit::reset();
			$this->assertWPError( $this->run_ability( 'tetherpress-test/fail' ) );
			$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$this->assertCount( 1, $lines );
			$this->assertStringContainsString( '[TetherPress] failed tetherpress-test/fail', $lines[0] );
			$this->assertStringContainsString( 'Inner failure', $lines[0] );
			$this->assertStringContainsString( 'user ' . $this->admin, $lines[0] );
			$this->assertStringContainsString( 'app Claude', $lines[0] );
		} finally {
			ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			wp_delete_file( $log );
		}
	}

	public function test_developer_log_notes_refused_calls(): void {
		$log      = (string) wp_tempnam( 'tp-devlog' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Capture error_log() in this test.
		try {
			update_option( 'tetherpress_dev_log', '1' );
			update_option( 'tetherpress_disabled_abilities', array( 'tetherpress/site-info' ) );
			wp_set_current_user( $this->admin );
			$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
			$this->assertWPError( $this->run_ability( 'tetherpress/site-info' ) );
			Audit::flush_denials();
			$text = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$this->assertStringContainsString( '[TetherPress] refused tetherpress/site-info', $text );
		} finally {
			ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			wp_delete_file( $log );
		}
	}
}
