<?php
/**
 * "Needs you" on Home: things a person should look at, newest first.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Gate;
use TetherPress\Settings;

/**
 * Builds and dismisses the Home to-do list.
 */
final class Todos {

	public const META = 'tetherpress_dismissed_todos';

	/** @return array<int, array<string, mixed>> */
	public static function all(): array {
		$dismissed = self::dismissed();
		$todos     = array();

		if ( ! Settings::is_enabled() && Access::is_admin() ) {
			$todos[] = array(
				'id'          => 'paused',
				'tone'        => 'amber',
				'icon'        => 'pause',
				'title'       => __( 'AI access is paused', 'tetherpress' ),
				'body'        => __( 'AI apps can’t do anything on your site until you turn access back on. Connections stay saved.', 'tetherpress' ),
				'action'      => array(
					'type'  => 'resume',
					'label' => __( 'Turn back on', 'tetherpress' ),
				),
				'dismissible' => false,
			);
		}

		foreach ( self::failure_groups( $dismissed ) as $group ) {
			$fail  = $group['latest'];
			$title = trim(
				sprintf(
					/* translators: 1: app name, 2: what it tried, e.g. "update post", 3: quoted title (may be empty). */
					__( '%1$s couldn’t %2$s %3$s', 'tetherpress' ),
					$fail['app']['name'],
					$fail['action'],
					$fail['target']
				)
			);
			if ( $group['count'] > 1 ) {
				/* translators: 1: sentence like "Claude couldn’t read a post", 2: number of times. */
				$title = sprintf( __( '%1$s (%2$s times)', 'tetherpress' ), $title, number_format_i18n( $group['count'] ) );
			}
			$todos[] = array(
				'id'          => $group['id'],
				'tone'        => 'red',
				'icon'        => 'failed',
				'title'       => $title,
				'body'        => $fail['detail'],
				'action'      => array(
					'type'  => 'link',
					'label' => __( 'See details', 'tetherpress' ),
					'to'    => '/activity/' . $fail['id'],
				),
				'dismissible' => true,
			);
		}//end foreach

		if ( Access::is_admin() ) {
			// Problems with a fix get their own card. Other problems share one card that opens the health check.
			$other = array();
			foreach ( Health::checks( false )['checks'] as $check ) {
				if ( 'ok' === $check['status'] ) {
					continue;
				}
				if ( empty( $check['fix'] ) ) {
					if ( 'fail' === $check['status'] ) {
						$other[] = $check;
					}
					continue;
				}
				$todos[] = array(
					'id'          => 'health-' . $check['id'],
					'tone'        => 'fail' === $check['status'] ? 'red' : 'amber',
					'icon'        => 'setting',
					'title'       => $check['title'],
					'body'        => $check['detail'],
					'action'      => array(
						'type'  => 'fix',
						'label' => __( 'Fix it for me', 'tetherpress' ),
						'id'    => (string) $check['fix'],
					),
					'dismissible' => true,
				);
			}//end foreach
			if ( $other ) {
				$todos[] = array(
					'id'          => 'health-' . md5( implode( ',', array_column( $other, 'id' ) ) ),
					'tone'        => 'red',
					'icon'        => 'setting',
					'title'       => 1 === count( $other ) ? $other[0]['title'] : sprintf(
						/* translators: %d: number of problems. */
						_n( 'The health check found %d problem', 'The health check found %d problems', count( $other ), 'tetherpress' ),
						count( $other )
					),
					'body'        => 1 === count( $other ) ? $other[0]['detail'] : implode( ' · ', array_column( $other, 'title' ) ),
					'action'      => array(
						'type'  => 'link',
						'label' => __( 'See details', 'tetherpress' ),
						'to'    => '/health',
					),
					'dismissible' => true,
				);
			}
		}//end if

		$recent = ChangeLog::list(
			array(
				'range'    => '30d',
				'per_page' => 10,
				'user_id'  => Access::activity_scope(),
			)
		)['items'];
		foreach ( $recent as $item ) {
			if ( 'change' !== $item['kind'] || $item['undone'] || $item['is_undo'] || ! $item['can_undo'] ) {
				continue;
			}
			$conflicts = ChangeLog::conflicts( $item['id'] );
			if ( ! $conflicts ) {
				continue;
			}
			$by      = $conflicts[0]['by'] ? $conflicts[0]['by'] : __( 'Someone', 'tetherpress' );
			$title   = $item['object']['title'] ?? '';
			$app     = $item['app']['name'];
			$todos[] = array(
				'id'          => 'conflict-' . $item['id'],
				'tone'        => 'blue',
				'icon'        => 'edit',
				/* translators: 1: person, 2: quoted page title, 3: app name. */
				'title'       => sprintf( __( '%1$s edited %2$s after %3$s', 'tetherpress' ), $by, Describe::quote( $title ), $app ),
				/* translators: 1: app name, 2: person. */
				'body'        => sprintf( __( 'If you undo %1$s’s change now, %2$s’s edit goes too. Check the page before you undo.', 'tetherpress' ), $app, $by ),
				'action'      => array(
					'type'  => 'link',
					'label' => __( 'Review', 'tetherpress' ),
					'to'    => '/activity/' . $item['id'],
				),
				'dismissible' => true,
			);
		}//end foreach

		return array_values( array_filter( $todos, static fn( $t ) => ! isset( $dismissed[ $t['id'] ] ) ) );
	}

	/**
	 * Failed calls of the last 3 days, one card per app, action, target and reason, newest first.
	 * Refusals that only follow the admin's own choice (AI access paused, something turned off)
	 * are left out: Activity lists them, and the paused card already says so.
	 *
	 * Card id: "fail-<hash of the group>-<newest audit id>". Dismissing a card hides every failure
	 * of that group up to then; a newer failure of the same kind brings the card back.
	 *
	 * @param array<string, int> $dismissed Dismissed ids.
	 * @return array<int, array{id: string, count: int, latest: array<string, mixed>}>
	 */
	private static function failure_groups( array $dismissed ): array {
		$hidden_upto = array();
		foreach ( array_keys( $dismissed ) as $id ) {
			if ( preg_match( '/^fail-([a-f0-9]{12})-(\d+)$/', (string) $id, $m ) ) {
				$hidden_upto[ $m[1] ] = max( $hidden_upto[ $m[1] ] ?? 0, (int) $m[2] );
			}
		}
		$expected = array( Gate::reason_paused(), Gate::reason_turned_off() );
		$groups   = array();
		foreach ( ChangeLog::failures( time() - 3 * DAY_IN_SECONDS, Access::activity_scope() ) as $fail ) {
			if ( 'denied' === ( $fail['status'] ?? '' ) && in_array( $fail['raw_detail'] ?? '', $expected, true ) ) {
				continue;
			}
			$hash = substr( md5( implode( '|', array( $fail['app']['name'], $fail['ability'], $fail['target'], $fail['detail'] ) ) ), 0, 12 );
			$num  = (int) substr( (string) $fail['id'], 2 );
			if ( $num <= ( $hidden_upto[ $hash ] ?? 0 ) ) {
				continue;
			}
			if ( ! isset( $groups[ $hash ] ) ) {
				// Failures come newest first, so the first one seen is the latest.
				$groups[ $hash ] = array(
					'id'     => 'fail-' . $hash . '-' . $num,
					'count'  => 0,
					'latest' => $fail,
				);
			}
			++$groups[ $hash ]['count'];
		}
		return array_values( $groups );
	}

	/** @return array<string, int> */
	public static function dismissed(): array {
		$list = get_user_meta( get_current_user_id(), self::META, true );
		return is_array( $list ) ? $list : array();
	}

	public static function dismiss( string $id ): void {
		$list        = self::dismissed();
		$list[ $id ] = time();
		// Keep the list short: forget dismissals older than 30 days.
		$list = array_filter( $list, static fn( $t ) => $t > time() - 30 * DAY_IN_SECONDS );
		update_user_meta( get_current_user_id(), self::META, $list );
	}
}
