<?php
/**
 * Weekly summary email for site administrators.
 *
 * Every Monday morning (site time) each administrator gets a short email about the
 * past 7 days: changes per AI app, failed calls and what needs them. Nothing is sent
 * in a week without AI activity. The job is scheduled only while the "Email me a weekly
 * summary" setting is on.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

use TetherPress\Admin\Apps;
use TetherPress\Admin\ChangeLog;
use TetherPress\Admin\Menu;
use TetherPress\Admin\Todos;

/**
 * Schedules, builds and sends the weekly summary.
 */
final class WeeklyEmail {

	public const HOOK = 'tetherpress_weekly_email';

	/** Failed calls listed by name; the rest are counted. */
	private const MAX_FAILURES = 5;

	/** Hooks the job and keeps the schedule in line with the setting. */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( 'init', array( self::class, 'sync' ) );
		add_action( 'add_option_tetherpress_weekly_email', array( self::class, 'sync' ), 10, 0 );
		add_action( 'update_option_tetherpress_weekly_email', array( self::class, 'sync' ), 10, 0 );
		add_action( 'delete_option_tetherpress_weekly_email', array( self::class, 'unschedule' ), 10, 0 );
	}

	/** Schedules the job when the setting is on, removes it when it is off. */
	public static function sync(): void {
		if ( Settings::weekly_email() ) {
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( self::next_monday(), 'weekly', self::HOOK );
			}
			return;
		}
		self::unschedule();
	}

	/** Removes the scheduled job. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** Next Monday, 9:00 site time, as a Unix timestamp. */
	public static function next_monday(): int {
		$now  = new \DateTimeImmutable( 'now', wp_timezone() );
		$next = $now->modify( 'monday this week' )->setTime( 9, 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 week' );
		}
		return $next->getTimestamp();
	}

	/** Cron callback. */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Sends the summary to every administrator, unless the week was quiet.
	 *
	 * @return int Emails sent.
	 */
	public static function run(): int {
		if ( ! Settings::weekly_email() ) {
			return 0;
		}
		$until   = time();
		$since   = $until - WEEK_IN_SECONDS;
		$summary = self::summary( $since, $until );
		if ( ! $summary['changes'] && ! $summary['failures'] ) {
			return 0;
		}

		$previous = get_current_user_id();
		$sent     = 0;
		foreach ( self::recipients() as $user ) {
			// "Needs you" is personal: it skips what this administrator dismissed.
			wp_set_current_user( $user->ID );
			$summary['needs_you'] = self::needs_you();
			if ( self::send( $user, $summary ) ) {
				++$sent;
			}
		}
		wp_set_current_user( $previous );
		return $sent;
	}

	/**
	 * Administrators of this site.
	 *
	 * @return \WP_User[]
	 */
	public static function recipients(): array {
		$users = get_users(
			array(
				'capability' => 'manage_options',
				'fields'     => 'all',
				'number'     => 50,
			)
		);
		$users = array_values( array_filter( $users, static fn( $u ) => $u instanceof \WP_User && is_email( $u->user_email ) ) );
		/**
		 * Filters who gets the weekly summary.
		 *
		 * @param \WP_User[] $users Administrators with a valid email address.
		 */
		$users = apply_filters( 'tetherpress_weekly_email_recipients', $users );
		return array_values( array_filter( (array) $users, static fn( $u ) => $u instanceof \WP_User ) );
	}

	/**
	 * What AI apps did between two times.
	 *
	 * @return array{since: int, until: int, changes: int, undone: int, apps: array<int, array{name: string, changes: int, undone: int}>, failures: int, failed: array<int, string>, needs_you: array<int, array{title: string, body: string}>}
	 */
	public static function summary( int $since, int $until ): array {
		global $wpdb;
		$table = Install::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table from $wpdb->prefix; values prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT client, COUNT(DISTINCT change_set) AS sets, COUNT(DISTINCT CASE WHEN undone_at IS NOT NULL THEN change_set END) AS undone FROM {$table} WHERE undo_of = '' AND created_at >= %s AND created_at <= %s GROUP BY client", gmdate( 'Y-m-d H:i:s', $since ), gmdate( 'Y-m-d H:i:s', $until ) ), ARRAY_A );

		// Merge rows that are the same app under different client names ("claude-ai", "Claude").
		$apps = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$name = Apps::identity( (string) $row['client'] )['name'];
			if ( ! isset( $apps[ $name ] ) ) {
				$apps[ $name ] = array(
					'name'    => $name,
					'changes' => 0,
					'undone'  => 0,
				);
			}
			$apps[ $name ]['changes'] += (int) $row['sets'];
			$apps[ $name ]['undone']  += (int) $row['undone'];
		}
		$apps = array_values( $apps );
		usort( $apps, static fn( $a, $b ) => 0 !== ( $b['changes'] <=> $a['changes'] ) ? $b['changes'] <=> $a['changes'] : strcasecmp( $a['name'], $b['name'] ) );

		$failed = array();
		$fails  = array_values( array_filter( Audit::failures( $since ), static fn( $f ) => strtotime( (string) $f['created_at'] ) <= $until ) );
		foreach ( array_slice( $fails, 0, self::MAX_FAILURES ) as $row ) {
			$item     = ChangeLog::item_from_audit( $row );
			$failed[] = Audit::scrub(
				sprintf(
					/* translators: 1: app name, 2: what it tried, e.g. "Tried to update post “About”", 3: why it failed. */
					__( '%1$s: %2$s. %3$s', 'tetherpress' ),
					$item['app']['name'],
					rtrim( (string) $item['title'], '. ' ),
					(string) $item['detail']
				)
			);
		}

		return array(
			'since'     => $since,
			'until'     => $until,
			'changes'   => (int) array_sum( array_column( $apps, 'changes' ) ),
			'undone'    => (int) array_sum( array_column( $apps, 'undone' ) ),
			'apps'      => $apps,
			'failures'  => count( $fails ),
			'failed'    => $failed,
			'needs_you' => array(),
		);
	}

	/**
	 * Home's "Needs you" list for the current user, without failed calls (the email lists those already).
	 *
	 * @return array<int, array{title: string, body: string}>
	 */
	private static function needs_you(): array {
		$out = array();
		foreach ( Todos::all() as $todo ) {
			if ( str_starts_with( (string) $todo['id'], 'fail-' ) ) {
				continue;
			}
			$out[] = array(
				'title' => Audit::scrub( (string) $todo['title'] ),
				'body'  => Audit::scrub( (string) $todo['body'] ),
			);
		}
		return $out;
	}

	/**
	 * Sends one email with an HTML part and a plain-text fallback.
	 *
	 * @param \WP_User             $user    Recipient.
	 * @param array<string, mixed> $summary From summary(), with needs_you.
	 */
	public static function send( \WP_User $user, array $summary ): bool {
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$site    = '' !== trim( $site ) ? $site : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$subject = sprintf(
			/* translators: %s: site name. */
			__( '[%s] What AI apps did this week', 'tetherpress' ),
			$site
		);
		$text = self::text( $user, $summary, $site );
		$html = self::html( $user, $summary, $site );

		$alt = static function ( $phpmailer ) use ( $text ): void {
			if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'AltBody' ) ) {
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
		};
		add_action( 'phpmailer_init', $alt );
		$ok = wp_mail( $user->user_email, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_action( 'phpmailer_init', $alt );
		return (bool) $ok;
	}

	/** Link to the TetherPress Home screen. */
	public static function home_url(): string {
		return admin_url( 'admin.php?page=' . Menu::SLUG );
	}

	/**
	 * The lines both versions share, as [heading, items] sections.
	 *
	 * @param array<string, mixed> $summary Summary.
	 * @return array<int, array{heading: string, items: string[]}>
	 */
	private static function sections( array $summary ): array {
		$sections = array();

		$items = array();
		foreach ( $summary['apps'] as $app ) {
			$line = sprintf(
				/* translators: 1: app name, 2: number of changes. */
				_n( '%1$s made %2$s change', '%1$s made %2$s changes', $app['changes'], 'tetherpress' ),
				$app['name'],
				number_format_i18n( $app['changes'] )
			);
			if ( $app['undone'] ) {
				$line .= ' ' . sprintf(
					/* translators: %s: number of changes. */
					_n( '(%s was undone)', '(%s were undone)', $app['undone'], 'tetherpress' ),
					number_format_i18n( $app['undone'] )
				);
			}
			$items[] = $line;
		}
		$sections[] = array(
			'heading' => __( 'Changes by app', 'tetherpress' ),
			'items'   => $items ? $items : array( __( 'No changes this week.', 'tetherpress' ) ),
		);

		if ( $summary['failures'] ) {
			$items = $summary['failed'];
			$more  = $summary['failures'] - count( $items );
			if ( $more > 0 ) {
				$items[] = sprintf(
					/* translators: %s: number. */
					_n( 'And %s more. Activity lists them all.', 'And %s more. Activity lists them all.', $more, 'tetherpress' ),
					number_format_i18n( $more )
				);
			}
			$sections[] = array(
				'heading' => sprintf(
					/* translators: %s: number. */
					_n( '%s call failed', '%s calls failed', $summary['failures'], 'tetherpress' ),
					number_format_i18n( $summary['failures'] )
				),
				'items'   => $items,
			);
		}

		if ( ! empty( $summary['needs_you'] ) ) {
			$sections[] = array(
				'heading' => __( 'Needs you', 'tetherpress' ),
				'items'   => array_map( static fn( $t ) => trim( $t['title'] . '. ' . $t['body'] ), $summary['needs_you'] ),
			);
		}
		return $sections;
	}

	/**
	 * First paragraph: who, which site, which days.
	 *
	 * @param array<string, mixed> $summary Summary.
	 */
	private static function intro( array $summary, string $site ): string {
		return sprintf(
			/* translators: 1: site name, 2: start date, 3: end date. */
			__( 'Here is what AI apps did on %1$s from %2$s to %3$s.', 'tetherpress' ),
			$site,
			wp_date( 'j F', (int) $summary['since'] ),
			wp_date( 'j F Y', (int) $summary['until'] )
		);
	}

	/** Why they get this and how to stop it. */
	private static function footer(): string {
		return __( 'You get this email because “Email me a weekly summary” is on in TetherPress › Settings › History. Turn it off there to stop these emails.', 'tetherpress' );
	}

	/**
	 * Plain-text version.
	 *
	 * @param \WP_User             $user    Recipient.
	 * @param array<string, mixed> $summary Summary.
	 * @param string               $site    Site name.
	 */
	public static function text( \WP_User $user, array $summary, string $site ): string {
		/* translators: %s: person's name. */
		$lines = array( sprintf( __( 'Hi %s,', 'tetherpress' ), $user->display_name ), '', self::intro( $summary, $site ), '' );
		foreach ( self::sections( $summary ) as $section ) {
			$lines[] = $section['heading'];
			foreach ( $section['items'] as $item ) {
				$lines[] = '- ' . $item;
			}
			$lines[] = '';
		}
		/* translators: %s: link to the TetherPress Home screen. */
		$lines[] = sprintf( __( 'See everything and undo changes on the TetherPress Home screen: %s', 'tetherpress' ), self::home_url() );
		$lines[] = '';
		$lines[] = self::footer();
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * HTML version: one column, inline styles, no images.
	 *
	 * @param \WP_User             $user    Recipient.
	 * @param array<string, mixed> $summary Summary.
	 * @param string               $site    Site name.
	 */
	public static function html( \WP_User $user, array $summary, string $site ): string {
		$p    = 'margin:0 0 16px;font-size:15px;line-height:1.5;color:#1E1E1E';
		$html = '<!doctype html><html><body style="margin:0;padding:24px;background:#F6F7F7;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif">'
			. '<div style="max-width:560px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E4E7;border-radius:12px;padding:28px">'
			/* translators: %s: person's name. */
			. '<p style="' . $p . '">' . esc_html( sprintf( __( 'Hi %s,', 'tetherpress' ), $user->display_name ) ) . '</p>'
			. '<p style="' . $p . '">' . esc_html( self::intro( $summary, $site ) ) . '</p>';
		foreach ( self::sections( $summary ) as $section ) {
			$html .= '<h2 style="margin:24px 0 8px;font-size:16px;color:#1E1E1E">' . esc_html( $section['heading'] ) . '</h2><ul style="margin:0 0 16px;padding-left:20px">';
			foreach ( $section['items'] as $item ) {
				$html .= '<li style="margin:0 0 6px;font-size:15px;line-height:1.5;color:#1E1E1E">' . esc_html( $item ) . '</li>';
			}
			$html .= '</ul>';
		}
		$html .= '<p style="margin:24px 0"><a href="' . esc_url( self::home_url() ) . '" style="display:inline-block;background:#3858E9;color:#FFFFFF;text-decoration:none;font-weight:600;font-size:15px;padding:10px 18px;border-radius:8px">' . esc_html__( 'Open TetherPress', 'tetherpress' ) . '</a></p>'
			. '<p style="margin:0;font-size:13px;line-height:1.5;color:#646970">' . esc_html( self::footer() ) . '</p>'
			. '</div></body></html>';
		return $html;
	}
}
