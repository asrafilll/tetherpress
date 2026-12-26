<?php
/**
 * One list of everything AI apps did, for Home and Activity: change sets from the
 * Journal (undoable) merged with activity-log rows that have no journal entry
 * (failures, other plugins' tools that cannot be undone, and reads when shown).
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Admin;

use CordWP\Audit;
use CordWP\Install;
use CordWP\Journal;
use CordWP\Settings;
use WP_Error;

/**
 * Reads the Journal and the activity log for the admin screens.
 */
final class ChangeLog {

	public const PER_PAGE = 25;

	/** Kinds of change people can filter by. */
	public const TYPES = array( 'all', 'posts', 'settings', 'undone', 'failed' );

	/** Date ranges people can filter by, in days (0 = all time, -1 = today). */
	public const RANGES = array(
		'today' => -1,
		'7d'    => 7,
		'30d'   => 30,
		'90d'   => 90,
		'all'   => 0,
	);

	/** Start of a date range in site time ('Y-m-d H:i:s'), or '' for all time. */
	public static function since( string $range ): string {
		$days = self::RANGES[ $range ] ?? 7;
		if ( 0 === $days ) {
			return '';
		}
		if ( -1 === $days ) {
			return wp_date( 'Y-m-d' ) . ' 00:00:00';
		}
		return (string) wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Filters for Journal::recent() and the activity log, from the screen's filters.
	 *
	 * @param array<string, mixed> $f app (connection id), type, range, search, user_id.
	 * @return array<string, mixed>|null Null when the filters can match nothing.
	 */
	private static function base_filters( array $f ): ?array {
		$out = array(
			'user_id'   => (int) ( $f['user_id'] ?? 0 ),
			'date_from' => self::since( (string) ( $f['range'] ?? '7d' ) ),
			'search'    => trim( (string) ( $f['search'] ?? '' ) ),
		);
		$app = (string) ( $f['app'] ?? '' );
		if ( '' !== $app ) {
			$conn = Apps::find( $app );
			if ( ! $conn || ( $out['user_id'] && $out['user_id'] !== $conn['user_id'] ) ) {
				return null;
			}
			$out['user_id'] = $conn['user_id'];
			$out['client']  = $conn['client_name'];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $f app, type, range, search, page, per_page, user_id.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function list( array $f ): array {
		$page     = max( 1, (int) ( $f['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $f['per_page'] ?? self::PER_PAGE ) ) );
		$need     = min( 2500, $page * $per_page );
		$type     = (string) ( $f['type'] ?? 'all' );
		$type     = in_array( $type, self::TYPES, true ) ? $type : 'all';
		$base     = self::base_filters( $f );
		$empty    = array(
			'items' => array(),
			'total' => 0,
		);
		if ( null === $base ) {
			return $empty;
		}

		$journal = $empty;
		if ( 'failed' !== $type ) {
			$filters = $base;
			if ( 'posts' === $type ) {
				$filters['object_type'] = 'post';
			} elseif ( 'settings' === $type ) {
				$filters['object_type'] = 'option';
			} elseif ( 'undone' === $type ) {
				$filters['status'] = 'undone';
			}
			$journal = self::journal_items( $filters, $need );
		}
		$audit = $empty;
		if ( in_array( $type, array( 'all', 'failed' ), true ) ) {
			$audit = self::audit_items( $base, $need, 'failed' === $type );
		}

		$merged = array_merge( $journal['items'], $audit['items'] );
		usort( $merged, static fn( $a, $b ) => strcmp( (string) $b['sort'], (string) $a['sort'] ) );
		$slice = array_slice( $merged, ( $page - 1 ) * $per_page, $per_page );
		foreach ( $slice as &$item ) {
			unset( $item['sort'] );
		}
		unset( $item );

		return array(
			'items' => $slice,
			'total' => $journal['total'] + $audit['total'],
		);
	}

	/** Number of change sets, for "1,284 changes by AI apps". */
	public static function total( int $user_id = 0 ): int {
		return Journal::recent(
			array(
				'user_id'  => $user_id,
				'per_page' => 1,
			)
		)['total'];
	}

	/** Change sets one app made: same person, same app name. */
	public static function count_for( int $user_id, string $client ): int {
		return Journal::recent(
			array(
				'user_id'  => $user_id,
				'client'   => $client,
				'per_page' => 1,
			)
		)['total'];
	}

	/** @return array{count: int, bytes: int} */
	public static function storage(): array {
		global $wpdb;
		$bytes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = %s AND table_name IN (%s, %s)', $wpdb->dbname, Install::table( 'changes' ), Install::table( 'audit' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'count' => self::total(),
			'bytes' => $bytes,
		);
	}

	/**
	 * The newest $need change sets, as list items.
	 *
	 * @param array<string, mixed> $filters Journal::recent() filters.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	private static function journal_items( array $filters, int $need ): array {
		$items  = array();
		$total  = 0;
		$have   = 0;
		$hidden = 0;
		for ( $page = 1; $have < $need; $page++ ) {
			$res   = Journal::recent(
				$filters + array(
					'page'     => $page,
					'per_page' => min( 100, $need ),
				)
			);
			$total = $res['total'];
			foreach ( $res['items'] as $set ) {
				$full = Journal::get( (string) $set['change_id'] );
				if ( $full && ! Journal::can_view( $full ) ) {
					++$hidden;
					continue;
				}
				if ( $full ) {
					$items[] = self::item_from_set( $full );
					++$have;
				}
			}
			if ( count( $res['items'] ) < min( 100, $need ) ) {
				break;
			}
		}//end for
		return array(
			'items' => array_slice( $items, 0, $need ),
			'total' => max( 0, $total - $hidden ),
		);
	}

	/**
	 * Activity-log rows that have no journal entry: failures, other plugins' writes, and reads when shown.
	 *
	 * Audit::recent() filters one status at a time, so this one combined query lives here.
	 *
	 * @param array<string, mixed> $base Shared filters.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	private static function audit_items( array $base, int $need, bool $failed_only ): array {
		global $wpdb;
		$table   = Install::table( 'audit' );
		$changes = Install::table( 'changes' );
		$where   = array( '1 = %d' );
		$args    = array( $table, 1 );

		$kinds = array( "a.status IN ('error','denied')" );
		if ( ! $failed_only ) {
			// Writes by other plugins' tools, unless that tool journaled its own change.
			$kinds[] = "(a.status = 'done' AND a.tier <> 'read' AND a.ability NOT LIKE 'cordwp/%%'
				AND NOT EXISTS (SELECT 1 FROM %i j WHERE j.ability = a.ability AND j.user_id = a.user_id
					AND j.created_at BETWEEN a.created_at - INTERVAL 2 SECOND AND a.created_at + INTERVAL 10 SECOND))";
			$args[]  = $changes;
			if ( Settings::show_reads() ) {
				$kinds[] = "(a.status = 'done' AND a.tier = 'read')";
			}
		}
		$where[] = '(' . implode( ' OR ', $kinds ) . ')';
		if ( $base['user_id'] ) {
			$where[] = 'a.user_id = %d';
			$args[]  = (int) $base['user_id'];
		}
		if ( ! empty( $base['client'] ) ) {
			$where[] = 'a.client = %s';
			$args[]  = (string) $base['client'];
		}
		if ( '' !== $base['date_from'] ) {
			$where[] = 'a.created_at >= %s';
			$args[]  = get_gmt_from_date( (string) $base['date_from'] );
		}
		if ( '' !== $base['search'] ) {
			$like    = '%' . $wpdb->esc_like( (string) $base['search'] ) . '%';
			$where[] = '(a.ability LIKE %s OR a.detail LIKE %s OR a.input LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		$sql = 'FROM %i a WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin tables; $sql is fixed fragments with placeholders, every value goes through prepare().
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$sql}", $args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT a.* {$sql} ORDER BY a.id DESC LIMIT %d", array_merge( $args, array( $need ) ) ), ARRAY_A );
		// phpcs:enable

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['created_at'] = (string) $row['created_at'];
			$items[]           = self::item_from_audit( $row );
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * A change set from Journal::get() as a list item.
	 *
	 * @param array<string, mixed> $set Journal::get() result.
	 * @return array<string, mixed>
	 */
	public static function item_from_set( array $set ): array {
		$rows    = self::rows( $set );
		$undo_of = isset( $set['undo_of'] ) ? (string) $set['undo_of'] : '';
		$undone  = ! empty( $set['undone'] );
		$created = (string) ( $set['created_at'] ?? '' );
		$user_id = (int) ( $set['user_id'] ?? 0 );

		if ( '' !== $undo_of ) {
			// An undo is its own change set; undoing it again is a redo.
			$original = Journal::get( $undo_of );
			$what     = $original ? Describe::change( $original, self::rows( $original ) ) : null;
			$desc     = array(
				/* translators: %s: what was undone, e.g. Edited page “About us”. */
				'title'  => $what ? sprintf( __( 'Undid: %s', 'cordwp' ), $what['title'] ) : __( 'Undid a change', 'cordwp' ),
				'detail' => $what ? $what['detail'] : '',
				'icon'   => 'undone',
				'object' => $what ? $what['object'] : null,
			);
		} else {
			$desc = Describe::change( $set, $rows );
		}

		return array(
			'id'          => (string) $set['change_id'],
			'kind'        => 'change',
			'is_undo'     => '' !== $undo_of,
			'undo_of'     => '' !== $undo_of ? $undo_of : null,
			'ability'     => (string) ( $set['ability'] ?? '' ),
			'title'       => $desc['title'],
			'detail'      => $desc['detail'],
			'icon'        => $desc['icon'],
			'object'      => $desc['object'],
			'app'         => self::app_of( $set, '' !== $undo_of ),
			'user'        => array(
				'id'   => $user_id,
				'name' => (string) ( $set['user_name'] ?? '' ),
			),
			'undone'      => $undone,
			'undone_by'   => (string) ( $set['undone_by_name'] ?? '' ),
			'undone_at'   => $set['undone_at'] ?? null,
			'undone_when' => ! empty( $set['undone_at'] ) ? Time::time( (string) $set['undone_at'] ) : '',
			'redo_id'     => $set['redo_id'] ?? null,
			'can_undo'    => ! $undone && ( get_current_user_id() === $user_id || Access::is_admin() ),
			'created_at'  => Time::iso( $created ),
			'when'        => Time::short( $created ),
			'day'         => Time::day( $created ),
			'sort'        => Time::sortable( $created ),
		);
	}

	/**
	 * Which app made a change. An undo pressed in wp-admin has no app name, so it shows the person.
	 *
	 * @param array<string, mixed> $set     Journal::get() result.
	 * @param bool                 $is_undo Whether the set is an undo.
	 * @return array{key: string, name: string, color: string}
	 */
	private static function app_of( array $set, bool $is_undo ): array {
		if ( $is_undo && '' === (string) ( $set['client'] ?? '' ) && '' !== (string) ( $set['user_name'] ?? '' ) ) {
			return array(
				'key'   => 'person',
				'name'  => (string) $set['user_name'],
				'color' => '#5B6170',
			);
		}
		return Apps::for_entry( $set );
	}

	/**
	 * Rows of a Journal::get() result in the shape Describe expects.
	 *
	 * @param array<string, mixed> $set Journal::get() result.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $set ): array {
		$out = array();
		foreach ( (array) ( $set['rows'] ?? array() ) as $row ) {
			$out[] = array(
				'row'         => (string) ( $row['row'] ?? '' ),
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'key'         => (string) $row['key'],
				'label'       => (string) $row['label'],
				'existed'     => (bool) $row['existed'],
				'before'      => $row['before'],
				'after'       => $row['after'],
				'fields'      => isset( $row['fields'] ) && is_array( $row['fields'] ) ? $row['fields'] : null,
			);
		}
		return $out;
	}

	/**
	 * An activity-log row as a list item.
	 *
	 * @param array<string, mixed> $row Audit row (raw or formatted).
	 * @return array<string, mixed>
	 */
	public static function item_from_audit( array $row ): array {
		$desc    = Describe::audit( $row );
		$created = (string) ( $row['created_at'] ?? '' );
		$user_id = (int) ( $row['user_id'] ?? 0 );
		$user    = $user_id ? get_userdata( $user_id ) : false;
		return array(
			'id'          => 'a-' . (int) ( $row['id'] ?? 0 ),
			'kind'        => $desc['kind'],
			'is_undo'     => false,
			'undo_of'     => null,
			'ability'     => (string) ( $row['ability'] ?? '' ),
			'title'       => $desc['title'],
			'detail'      => $desc['detail'],
			'action'      => $desc['action'],
			'target'      => $desc['target'],
			'icon'        => $desc['icon'],
			'object'      => $desc['object'],
			'app'         => Apps::for_entry( $row ),
			'user'        => array(
				'id'   => $user_id,
				'name' => $user ? (string) $user->display_name : '',
			),
			'undone'      => false,
			'undone_by'   => '',
			'undone_at'   => null,
			'undone_when' => '',
			'redo_id'     => null,
			'can_undo'    => false,
			'created_at'  => Time::iso( $created ),
			'when'        => Time::short( $created ),
			'day'         => Time::day( $created ),
			'sort'        => Time::sortable( $created ),
		);
	}

	/**
	 * Failures since a time, for the Home to-do list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function failures( int $since_ts, int $user_id = 0 ): array {
		$out = array();
		foreach ( Audit::failures( $since_ts ) as $row ) {
			if ( $user_id && (int) $row['user_id'] !== $user_id ) {
				continue;
			}
			$item = self::item_from_audit( $row );
			unset( $item['sort'] );
			$item['status']     = (string) $row['status'];
			$item['raw_detail'] = (string) $row['detail'];
			$out[]              = $item;
		}
		return $out;
	}

	/**
	 * Everything the change detail page shows.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function detail( string $id ) {
		$scope = Access::activity_scope();
		if ( str_starts_with( $id, 'a-' ) ) {
			global $wpdb;
			$table = Install::table( 'audit' );
			$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, (int) substr( $id, 2 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! is_array( $row ) || ( $scope && (int) $row['user_id'] !== $scope ) ) {
				return self::not_found();
			}
			$item = self::item_from_audit( $row );
			unset( $item['sort'] );
			return array(
				'item'      => $item,
				'fields'    => array(),
				'conflicts' => array(),
				'tool'      => Describe::ability_label( (string) $row['ability'] ),
			);
		}

		$set = Journal::get( $id );
		if ( ! $set || ( $scope && (int) $set['user_id'] !== $scope ) || ! Journal::can_view( $set ) ) {
			return self::not_found();
		}
		$item = self::item_from_set( $set );
		unset( $item['sort'] );

		return array(
			'item'      => $item,
			'fields'    => self::fields( self::rows( $set ) ),
			'conflicts' => $item['undone'] ? array() : self::conflicts( $id ),
			'tool'      => Describe::ability_label( (string) $set['ability'] ),
		);
	}

	/**
	 * Field-level before/after for the diff view, as plain text.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function fields( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$type = $row['object_type'];
			if ( 'post' === $type ) {
				foreach ( Describe::post_field_changes( $row ) as $f => $pair ) {
					if ( in_array( $f, array( 'post_modified', 'post_modified_gmt', 'post_date_gmt' ), true ) ) {
						continue;
					}
					if ( 'post_password' === $f ) {
						// Never show the password itself.
						$pair['before'] = '' === (string) $pair['before'] ? __( '(none)', 'cordwp' ) : __( '(a password)', 'cordwp' );
						$pair['after']  = '' === (string) $pair['after'] ? __( '(none)', 'cordwp' ) : __( '(a new password)', 'cordwp' );
					}
					if ( 'post_status' === $f ) {
						$pair['before'] = null === $pair['before'] ? '' : Describe::status_label( (string) $pair['before'] );
						$pair['after']  = null === $pair['after'] ? '' : Describe::status_label( (string) $pair['after'] );
					}
					$out[] = array(
						'key'    => $f,
						'row'    => $row['row'],
						'label'  => Describe::field_label( $f ),
						'before' => Describe::text( $pair['before'] ),
						'after'  => Describe::text( $pair['after'] ),
						'object' => 'post',
					);
				}//end foreach
				continue;
			}//end if
			if ( 'option' === $type ) {
				$label = self::option_label( $row['key'] );
			} elseif ( str_starts_with( $type, 'meta:' ) ) {
				$label = Describe::meta_label( Describe::meta_key( $row['key'] ) );
			} else {
				$label = '' !== $row['label'] ? $row['label'] : $row['key'];
			}
			$out[] = array(
				'key'    => $row['row'],
				'row'    => $row['row'],
				'label'  => $label,
				'before' => $row['existed'] ? Describe::text( Describe::value( $row['before'] ) ) : '',
				'after'  => Describe::text( Describe::value( $row['after'] ) ),
				'object' => $type,
			);
		}//end foreach
		return array_values( array_filter( $out, static fn( $f ) => $f['before'] !== $f['after'] ) );
	}

	private static function option_label( string $key ): string {
		return Describe::option_label( $key );
	}

	/**
	 * Edits made after the change, so undo would overwrite them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function conflicts( string $id ): array {
		$out = array();
		foreach ( Journal::conflicts( $id ) as $c ) {
			$fields = array_keys( (array) ( $c['fields'] ?? array() ) );
			$fields = array_values( array_diff( $fields, array( 'post_modified', 'post_modified_gmt' ) ) );
			$out[]  = array(
				'row'          => (string) $c['row'],
				'object_type'  => (string) $c['object_type'],
				'label'        => (string) $c['label'],
				'by'           => (string) ( $c['changed_by']['name'] ?? '' ),
				'at'           => ! empty( $c['changed_at'] ) ? Time::time( (string) $c['changed_at'] ) : '',
				'fields'       => $fields,
				'field_labels' => array_map( array( Describe::class, 'field_label' ), $fields ),
			);
		}
		return $out;
	}

	/**
	 * Undo a change set.
	 *
	 * @param string                               $id   Change id.
	 * @param array{force?: bool, only?: string[]} $opts Undo options.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function undo( string $id, array $opts = array() ) {
		$set = Journal::get( $id );
		if ( ! $set ) {
			return self::not_found();
		}
		$args = array( 'force' => ! empty( $opts['force'] ) );
		if ( ! empty( $opts['only'] ) ) {
			$args['only'] = array_values( array_map( 'strval', (array) $opts['only'] ) );
		}
		$res = Journal::undo( $id, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$item = self::item_from_set( $set );
		return array(
			'ok'      => true,
			'redo_id' => (string) $res['redo_id'],
			'partial' => ! empty( $res['partial'] ),
			'title'   => $item['object']['title'] ?? '',
		);
	}

	/**
	 * Redo = undo the undo, which the journal records as its own change set.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function redo( string $id, string $redo_id = '' ) {
		if ( '' === $redo_id ) {
			$set     = Journal::get( $id );
			$redo_id = $set ? (string) ( $set['redo_id'] ?? '' ) : '';
		}
		if ( '' === $redo_id ) {
			return new WP_Error( 'cordwp_nothing_to_redo', __( 'This change hasn’t been undone, so there is nothing to redo.', 'cordwp' ), array( 'status' => 400 ) );
		}
		$res = Journal::undo( $redo_id, array( 'force' => true ) );
		return is_wp_error( $res ) ? $res : array( 'ok' => true );
	}

	private static function not_found(): WP_Error {
		return new WP_Error( 'cordwp_unknown_change', __( 'This change doesn’t exist anymore. It may be older than your history setting.', 'cordwp' ), array( 'status' => 404 ) );
	}
}
