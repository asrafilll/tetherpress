<?php
/**
 * One list of everything AI apps did, for Home and Activity: change sets from the
 * Journal (undoable) merged with activity-log rows that have no journal entry
 * (failures, plugin tools that cannot be undone, and optionally reads).
 *
 * Works with the current Journal API (recent($limit, $user_id), undo($set, $dry_run))
 * and the filtered API (recent(array $filters), get(), conflicts(), undo($id, $opts)).
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Install;
use TetherPress\Journal;
use WP_Error;

final class ChangeLog {

	public const PER_PAGE = 25;

	/** Journal types people can filter by. */
	public const TYPES = array( 'all', 'edited', 'created', 'deleted', 'settings', 'failed', 'undone' );

	/** Date ranges people can filter by, in days (0 = all time). */
	public const RANGES = array(
		'today' => -1,
		'7d'    => 7,
		'30d'   => 30,
		'90d'   => 90,
		'all'   => 0,
	);

	private static function has_filtered_journal(): bool {
		return self::first_param_is( 'recent', 'array' );
	}

	private static function has_undo_options(): bool {
		return self::first_param_is( 'undo', 'array', 1 );
	}

	private static function first_param_is( string $method, string $type, int $index = 0 ): bool {
		if ( ! method_exists( Journal::class, $method ) ) {
			return false;
		}
		$params = ( new \ReflectionMethod( Journal::class, $method ) )->getParameters();
		if ( ! isset( $params[ $index ] ) ) {
			return false;
		}
		$t = $params[ $index ]->getType();
		return $t instanceof \ReflectionNamedType && $t->getName() === $type;
	}

	/** Start of the date range as a UTC MySQL datetime, or '' for all time. */
	public static function since( string $range ): string {
		$days = self::RANGES[ $range ] ?? 7;
		if ( 0 === $days ) {
			return '';
		}
		if ( -1 === $days ) {
			$start = new \DateTimeImmutable( 'today', wp_timezone() );
			return $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * @param array<string, mixed> $f app, type, range, search, page, per_page, user_id
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function list( array $f ): array {
		$page     = max( 1, (int) ( $f['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $f['per_page'] ?? self::PER_PAGE ) ) );
		$need     = min( 2000, $page * $per_page );
		$type     = (string) ( $f['type'] ?? 'all' );
		$type     = in_array( $type, self::TYPES, true ) ? $type : 'all';

		$user_ids = array();
		if ( ! empty( $f['user_id'] ) ) {
			$user_ids = array( (int) $f['user_id'] );
		}
		$app = (string) ( $f['app'] ?? '' );
		if ( '' !== $app ) {
			$conn = Apps::find( $app );
			if ( $conn ) {
				if ( $user_ids && ! in_array( (int) $conn['user_id'], $user_ids, true ) ) {
					return array(
						'items' => array(),
						'total' => 0,
					);
				}
				$user_ids = array( (int) $conn['user_id'] );
			}
		}

		$journal = array(
			'items' => array(),
			'total' => 0,
		);
		if ( 'failed' !== $type ) {
			$journal = self::journal_sets( $f + array( 'type' => $type ), $user_ids, $need );
		}
		$audit = array(
			'items' => array(),
			'total' => 0,
		);
		if ( in_array( $type, array( 'all', 'failed' ), true ) ) {
			$audit = self::audit_rows( $f, $user_ids, $need, 'failed' === $type );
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

	/** Total change sets, for headings like "1,284 changes by AI apps". */
	public static function total( int $user_id = 0 ): int {
		global $wpdb;
		$table = Install::table( 'changes' );
		$where = $user_id ? $wpdb->prepare( 'WHERE user_id = %d', $user_id ) : '';
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT change_set) FROM {$table} {$where}" ); // phpcs:ignore WordPress.DB
	}

	public static function count_for_user( int $user_id ): int {
		return $user_id ? self::total( $user_id ) : 0;
	}

	/** @return array{count: int, bytes: int} */
	public static function storage(): array {
		global $wpdb;
		$table = Install::table( 'changes' );
		$bytes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = %s AND table_name IN (%s, %s)', DB_NAME, $table, Install::table( 'audit' ) ) ); // phpcs:ignore WordPress.DB
		return array(
			'count' => self::total(),
			'bytes' => $bytes,
		);
	}

	/**
	 * Change sets from the journal, normalised to list items.
	 *
	 * @param array<string, mixed> $f
	 * @param int[]                $user_ids
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	private static function journal_sets( array $f, array $user_ids, int $need ): array {
		if ( self::has_filtered_journal() ) {
			$res = Journal::recent(
				array(
					'user_id'  => $user_ids[0] ?? 0,
					'app'      => (string) ( $f['app'] ?? '' ),
					'type'     => (string) $f['type'],
					'since'    => self::since( (string) ( $f['range'] ?? '7d' ) ),
					'search'   => (string) ( $f['search'] ?? '' ),
					'limit'    => $need,
					'offset'   => 0,
					'page'     => 1,
					'per_page' => $need,
				)
			);
			$items = array();
			foreach ( (array) ( $res['items'] ?? array() ) as $set ) {
				$set  = (array) $set;
				$id   = (string) ( $set['change_id'] ?? $set['id'] ?? '' );
				$rows = isset( $set['rows'] ) && is_array( $set['rows'] ) ? $set['rows'] : self::rows_for( $id );
				$items[] = self::item_from_set( $set, self::normalise_rows( $rows ) );
			}
			return array(
				'items' => $items,
				'total' => (int) ( $res['total'] ?? count( $items ) ),
			);
		}

		[ $sql, $args ] = self::journal_query( $f, $user_ids );
		global $wpdb;
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ({$sql}) t", $args ) ); // phpcs:ignore WordPress.DB
		$sets  = $wpdb->get_results( $wpdb->prepare( "{$sql} ORDER BY created_at DESC, maxid DESC LIMIT %d", array_merge( $args, array( $need ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$sets  = $sets ? $sets : array();

		$rows_by_set = self::rows_for_sets( array_column( $sets, 'change_set' ) );
		$items       = array();
		foreach ( $sets as $set ) {
			$set['change_id'] = $set['change_set'];
			$items[]          = self::item_from_set( $set, $rows_by_set[ $set['change_set'] ] ?? array() );
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Grouped query over the changes table for the current journal API.
	 *
	 * @param array<string, mixed> $f
	 * @param int[]                $user_ids
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private static function journal_query( array $f, array $user_ids ): array {
		global $wpdb;
		$table  = Install::table( 'changes' );
		$where  = array( '1 = %d' );
		$having = array( '1=1' );
		$args   = array( 1 );

		if ( $user_ids ) {
			$where[] = 'c.user_id IN (' . implode( ',', array_map( 'intval', $user_ids ) ) . ')';
		}
		$since = self::since( (string) ( $f['range'] ?? '7d' ) );
		if ( '' !== $since ) {
			$where[] = 'c.created_at >= %s';
			$args[]  = $since;
		}

		switch ( (string) $f['type'] ) {
			case 'created':
				$having[] = 'SUM(c.existed = 0) > 0';
				break;
			case 'edited':
				$having[] = "SUM(c.existed = 1 AND c.object_type = 'post') > 0";
				break;
			case 'settings':
				$having[] = "SUM(c.object_type = 'option') > 0";
				break;
			case 'deleted':
				$having[] = "(MAX(c.ability LIKE '%%delete%%') = 1 OR MAX(c.ability LIKE '%%trash%%') = 1)";
				break;
			case 'undone':
				$having[] = 'MAX(c.undone_at) IS NOT NULL';
				break;
		}

		$search = trim( (string) ( $f['search'] ?? '' ) );
		$join   = '';
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$join     = "LEFT JOIN {$wpdb->posts} p ON p.ID = c.object_id AND c.object_type IN ('post', 'meta:post')";
			$having[] = 'SUM(COALESCE(p.post_title, \'\') LIKE %s OR c.object_key LIKE %s OR c.ability LIKE %s) > 0';
			array_push( $args, $like, $like, $like );
		}

		$sql = "SELECT c.change_set, MIN(c.ability) AS ability, MIN(c.user_id) AS user_id, MIN(c.created_at) AS created_at, MAX(c.undone_at) AS undone_at, MAX(c.id) AS maxid
			FROM {$table} c {$join}
			WHERE " . implode( ' AND ', $where ) . '
			GROUP BY c.change_set
			HAVING ' . implode( ' AND ', $having );

		return array( $sql, $args );
	}

	/**
	 * @param string[] $sets
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function rows_for_sets( array $sets ): array {
		if ( ! $sets ) {
			return array();
		}
		global $wpdb;
		$table        = Install::table( 'changes' );
		$placeholders = implode( ',', array_fill( 0, count( $sets ), '%s' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE change_set IN ({$placeholders}) ORDER BY id ASC", $sets ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$out          = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ $row['change_set'] ][] = $row;
		}
		foreach ( $out as $set => $list ) {
			$out[ $set ] = self::normalise_rows( $list );
		}
		return $out;
	}

	/** @return array<int, array<string, mixed>> */
	private static function rows_for( string $id ): array {
		if ( method_exists( Journal::class, 'get' ) ) {
			$set = Journal::get( $id );
			return is_array( $set ) ? (array) ( $set['rows'] ?? array() ) : array();
		}
		$by = self::rows_for_sets( array( $id ) );
		return $by[ $id ] ?? array();
	}

	/**
	 * Rows in one shape whatever API produced them.
	 *
	 * @param array<int, mixed> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalise_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$row    = (array) $row;
			$before = $row['before'] ?? null;
			if ( ! array_key_exists( 'before', $row ) && array_key_exists( 'before_value', $row ) ) {
				$before = null === $row['before_value'] ? null : json_decode( (string) $row['before_value'], true );
			}
			$after = $row['after'] ?? null;
			if ( ! array_key_exists( 'after', $row ) && array_key_exists( 'after_value', $row ) ) {
				$after = null === $row['after_value'] ? null : json_decode( (string) $row['after_value'], true );
			}
			$out[] = array(
				'object_type' => (string) ( $row['object_type'] ?? '' ),
				'object_id'   => (int) ( $row['object_id'] ?? 0 ),
				'key'         => (string) ( $row['key'] ?? $row['object_key'] ?? '' ),
				'label'       => (string) ( $row['label'] ?? '' ),
				'existed'     => ! empty( $row['existed'] ),
				'before'      => $before,
				'after'       => $after,
				'fields'      => isset( $row['fields'] ) && is_array( $row['fields'] ) ? $row['fields'] : null,
				'user_id'     => (int) ( $row['user_id'] ?? 0 ),
				'created_at'  => (string) ( $row['created_at'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * @param array<string, mixed>             $set
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<string, mixed>
	 */
	private static function item_from_set( array $set, array $rows ): array {
		$id        = (string) ( $set['change_id'] ?? $set['id'] ?? '' );
		$undone_at = $set['undone_at'] ?? null;
		$undone    = ! empty( $set['undone'] ) || ! empty( $undone_at );
		$set['undone'] = $undone;
		$desc      = Describe::change( $set, $rows );
		$created   = (string) ( $set['created_at'] ?? '' );
		$user_id   = (int) ( $set['user_id'] ?? 0 );
		$user      = $user_id ? get_userdata( $user_id ) : false;
		$undone_by = '';
		if ( ! empty( $set['undone_by'] ) ) {
			$by        = is_numeric( $set['undone_by'] ) ? get_userdata( (int) $set['undone_by'] ) : false;
			$undone_by = $by ? $by->display_name : (string) $set['undone_by'];
		}

		return array(
			'id'         => $id,
			'kind'       => 'change',
			'ability'    => (string) ( $set['ability'] ?? '' ),
			'title'      => $desc['title'],
			'detail'     => $desc['detail'],
			'icon'       => $desc['icon'],
			'object'     => $desc['object'],
			'app'        => Apps::for_entry( $set ),
			'user'       => array(
				'id'   => $user_id,
				'name' => $user ? $user->display_name : '',
			),
			'undone'     => $undone,
			'undone_by'  => $undone_by,
			'undone_at'  => $undone_at ? Time::iso( (string) $undone_at ) : null,
			'redo_id'    => isset( $set['redo_id'] ) ? (string) $set['redo_id'] : null,
			'can_undo'   => ! $undone && ( $user_id === get_current_user_id() || Access::is_admin() ),
			'created_at' => Time::iso( $created ),
			'when'       => Time::short( $created ),
			'day'        => Time::day( $created ),
			'sort'       => Time::sortable( $created ),
		);
	}

	/**
	 * Activity-log rows without a journal entry.
	 *
	 * @param array<string, mixed> $f
	 * @param int[]                $user_ids
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	private static function audit_rows( array $f, array $user_ids, int $need, bool $failed_only ): array {
		$show_reads = '1' === (string) get_option( 'tetherpress_show_reads', '0' ) && ! $failed_only;
		$since      = self::since( (string) ( $f['range'] ?? '7d' ) );
		$search     = trim( (string) ( $f['search'] ?? '' ) );

		global $wpdb;
		$table = Install::table( 'audit' );
		$where = array( '1 = %d' );
		$args  = array( 1 );

		$changes = Install::table( 'changes' );
		$kinds   = array( "status IN ('error','denied')" );
		if ( ! $failed_only ) {
			// Writes from other plugins' tools, unless that tool journaled its own change.
			$kinds[] = "(status = 'done' AND tier <> 'read' AND ability NOT LIKE 'tetherpress/%%'
				AND NOT EXISTS (SELECT 1 FROM {$changes} j WHERE j.ability = a.ability AND j.user_id = a.user_id
					AND j.created_at BETWEEN a.created_at - INTERVAL 2 SECOND AND a.created_at + INTERVAL 10 SECOND))";
		}
		if ( $show_reads ) {
			$kinds[] = "(status = 'done' AND tier = 'read')";
		}
		$where[] = '(' . implode( ' OR ', $kinds ) . ')';
		if ( $user_ids ) {
			$where[] = 'user_id IN (' . implode( ',', array_map( 'intval', $user_ids ) ) . ')';
		}
		if ( '' !== $since ) {
			$where[] = 'created_at >= %s';
			$args[]  = $since;
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(ability LIKE %s OR detail LIKE %s OR input LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		$sql = "FROM {$table} a WHERE " . implode( ' AND ', $where );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$sql}", $args ) ); // phpcs:ignore WordPress.DB
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * {$sql} ORDER BY id DESC LIMIT %d", array_merge( $args, array( $need ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB

		$items = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$items[] = self::item_from_audit( $row );
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function item_from_audit( array $row ): array {
		$desc    = Describe::audit( $row );
		$created = (string) ( $row['created_at'] ?? '' );
		$user_id = (int) ( $row['user_id'] ?? 0 );
		$user    = $user_id ? get_userdata( $user_id ) : false;
		return array(
			'id'         => 'a-' . (int) ( $row['id'] ?? 0 ),
			'kind'       => $desc['kind'],
			'ability'    => (string) ( $row['ability'] ?? '' ),
			'title'      => $desc['title'],
			'detail'     => $desc['detail'],
			'action'     => $desc['action'],
			'target'     => $desc['target'],
			'icon'       => $desc['icon'],
			'object'     => $desc['object'],
			'app'        => Apps::for_entry( $row ),
			'user'       => array(
				'id'   => $user_id,
				'name' => $user ? $user->display_name : '',
			),
			'undone'     => false,
			'undone_by'  => '',
			'undone_at'  => null,
			'redo_id'    => null,
			'can_undo'   => false,
			'created_at' => Time::iso( $created ),
			'when'       => Time::short( $created ),
			'day'        => Time::day( $created ),
			'sort'       => Time::sortable( $created ),
		);
	}

	/**
	 * Failures since a time, for the Home to-do list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function failures( int $since_ts, int $user_id = 0 ): array {
		$rows = array();
		if ( method_exists( \TetherPress\Audit::class, 'failures' ) ) {
			$rows = (array) \TetherPress\Audit::failures( $since_ts );
		} else {
			global $wpdb;
			$table = Install::table( 'audit' );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status IN ('error','denied') AND created_at >= %s ORDER BY id DESC LIMIT 20", gmdate( 'Y-m-d H:i:s', $since_ts ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		}
		$out = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$row = (array) $row;
			if ( $user_id && (int) ( $row['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}
			$item = self::item_from_audit( $row );
			unset( $item['sort'] );
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Everything the change detail page shows.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function detail( string $id ) {
		if ( str_starts_with( $id, 'a-' ) ) {
			global $wpdb;
			$table = Install::table( 'audit' );
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) substr( $id, 2 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( ! $row ) {
				return self::not_found();
			}
			if ( Access::activity_scope() && (int) $row['user_id'] !== Access::activity_scope() ) {
				return self::not_found();
			}
			$item = self::item_from_audit( $row );
			unset( $item['sort'] );
			return array(
				'item'      => $item,
				'fields'    => array(),
				'conflicts' => array(),
				'tool'      => Describe::ability_label( (string) $row['ability'] ),
				'note'      => '',
			);
		}

		$set = self::load_set( $id );
		if ( ! $set ) {
			return self::not_found();
		}
		if ( Access::activity_scope() && (int) $set['user_id'] !== Access::activity_scope() ) {
			return self::not_found();
		}
		$item = self::item_from_set( $set, $set['rows'] );
		unset( $item['sort'] );

		return array(
			'item'      => $item,
			'fields'    => self::fields( $set['rows'], $item['undone'], ! empty( $set['has_after'] ) ),
			'conflicts' => $item['undone'] ? array() : self::conflicts( $id, $set ),
			'tool'      => Describe::ability_label( (string) $set['ability'] ),
			'note'      => (string) ( $set['note'] ?? $set['summary'] ?? '' ),
		);
	}

	/** @return array<string, mixed>|null */
	private static function load_set( string $id ): ?array {
		if ( ! preg_match( '/^[0-9a-f-]{36}$/', $id ) ) {
			return null;
		}
		if ( method_exists( Journal::class, 'get' ) ) {
			$set = Journal::get( $id );
			if ( ! is_array( $set ) ) {
				return null;
			}
			$rows             = self::normalise_rows( (array) ( $set['rows'] ?? array() ) );
			$set['change_id'] = $id;
			$set['rows']      = $rows;
			$set['has_after'] = (bool) array_filter( $rows, static fn( $r ) => null !== $r['after'] || null !== $r['fields'] );
			if ( ! isset( $set['ability'] ) || ! isset( $set['user_id'] ) || ! isset( $set['created_at'] ) ) {
				$raw               = self::rows_for_sets( array( $id ) )[ $id ] ?? array();
				$set['user_id']    = $set['user_id'] ?? ( $raw[0]['user_id'] ?? 0 );
				$set['created_at'] = $set['created_at'] ?? ( $raw[0]['created_at'] ?? '' );
				$set['ability']    = $set['ability'] ?? self::ability_of( $id );
			}
			return $set;
		}

		global $wpdb;
		$table = Install::table( 'changes' );
		$raw   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE change_set = %s ORDER BY id ASC", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $raw ) {
			return null;
		}
		return array(
			'change_id'  => $id,
			'ability'    => (string) $raw[0]['ability'],
			'user_id'    => (int) $raw[0]['user_id'],
			'created_at' => (string) $raw[0]['created_at'],
			'undone_at'  => $raw[0]['undone_at'],
			'rows'       => self::normalise_rows( $raw ),
			'has_after'  => false,
		);
	}

	private static function ability_of( string $id ): string {
		global $wpdb;
		$table = Install::table( 'changes' );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT ability FROM {$table} WHERE change_set = %s LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Field-level before/after for the diff view.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function fields( array $rows, bool $undone, bool $has_after ): array {
		$out = array();
		// Without a stored after-state, an undone change looks like no change at all.
		if ( $undone && ! $has_after ) {
			return array();
		}
		foreach ( $rows as $row ) {
			$type = $row['object_type'];
			if ( 'post' === $type ) {
				if ( ! $row['existed'] ) {
					$post = get_post( $row['object_id'] );
					if ( ! $post ) {
						continue;
					}
					foreach ( array( 'post_title', 'post_status', 'post_content' ) as $f ) {
						$out[] = self::field( $row, $f, '', 'post_status' === $f ? Describe::status_label( (string) $post->{$f} ) : $post->{$f} );
					}
					continue;
				}
				foreach ( Describe::post_field_changes( $row ) as $f => $pair ) {
					if ( 'post_status' === $f ) {
						$pair['before'] = Describe::status_label( (string) $pair['before'] );
						$pair['after']  = Describe::status_label( (string) $pair['after'] );
					}
					$out[] = self::field( $row, $f, $pair['before'], $pair['after'] );
				}
				continue;
			}
			if ( 'option' === $type ) {
				$before = $row['existed'] ? Describe::option_value( $row['before'] ) : '';
				$after  = null !== $row['after'] ? Describe::option_value( $row['after'] ) : Describe::option_value_current( $row['key'] );
				$out[]  = array(
					'key'    => $row['key'],
					'label'  => self::option_label( $row['key'] ),
					'before' => Describe::text( $before ),
					'after'  => Describe::text( $after ),
					'object' => 'option',
				);
				continue;
			}
			if ( str_starts_with( $type, 'meta:' ) ) {
				$meta_type = substr( $type, 5 );
				$before    = array_map( 'maybe_unserialize', (array) ( $row['before'] ?? array() ) );
				$after     = null !== $row['after'] ? (array) $row['after'] : get_metadata( $meta_type, $row['object_id'], $row['key'] );
				$out[]     = array(
					'key'    => $row['key'],
					'label'  => $row['key'],
					'before' => Describe::text( 1 === count( $before ) ? $before[0] : ( $before ? $before : '' ) ),
					'after'  => Describe::text( 1 === count( (array) $after ) ? ( (array) $after )[0] : ( $after ? $after : '' ) ),
					'object' => 'meta',
				);
			}
		}
		return array_values( array_filter( $out, static fn( $f ) => $f['before'] !== $f['after'] ) );
	}

	/**
	 * @param array<string, mixed> $row
	 * @param mixed                $before
	 * @param mixed                $after
	 * @return array<string, mixed>
	 */
	private static function field( array $row, string $f, $before, $after ): array {
		return array(
			'key'    => $f,
			'label'  => Describe::field_label( $f ),
			'before' => Describe::text( $before ),
			'after'  => Describe::text( $after ),
			'object' => 'post',
		);
	}

	private static function option_label( string $key ): string {
		$named = array(
			'blogdescription' => __( 'Tagline', 'tetherpress' ),
			'blogname'        => __( 'Site title', 'tetherpress' ),
		);
		return $named[ $key ] ?? $key;
	}

	/**
	 * Edits people made after the change, so undo would wipe them.
	 *
	 * @param array<string, mixed> $set
	 * @return array<int, array<string, mixed>>
	 */
	private static function conflicts( string $id, array $set ): array {
		if ( method_exists( Journal::class, 'conflicts' ) ) {
			$out = array();
			foreach ( (array) Journal::conflicts( $id ) as $c ) {
				$c      = (array) $c;
				$by     = $c['user_name'] ?? $c['modified_by_name'] ?? '';
				$by_id  = (int) ( $c['user_id'] ?? $c['modified_by'] ?? 0 );
				if ( '' === $by && $by_id ) {
					$u  = get_userdata( $by_id );
					$by = $u ? $u->display_name : '';
				}
				$fields = array();
				foreach ( (array) ( $c['fields'] ?? array() ) as $k => $v ) {
					$fields[] = is_string( $k ) ? $k : (string) $v;
				}
				$at    = (string) ( $c['modified_at'] ?? $c['at'] ?? '' );
				$out[] = array(
					'object_type' => (string) ( $c['object_type'] ?? 'post' ),
					'object_id'   => (int) ( $c['object_id'] ?? 0 ),
					'key'         => (string) ( $c['key'] ?? '' ),
					'by'          => $by,
					'at'          => $at ? Time::time( $at ) : '',
					'fields'      => $fields,
					'field_labels' => array_map( array( Describe::class, 'field_label' ), $fields ),
				);
			}
			return $out;
		}

		// Current journal: a post edited after this change was recorded.
		$out     = array();
		$created = strtotime( (string) $set['created_at'] . ' UTC' );
		foreach ( $set['rows'] as $row ) {
			if ( 'post' !== $row['object_type'] || ! $row['existed'] ) {
				continue;
			}
			$post = get_post( $row['object_id'] );
			if ( ! $post ) {
				continue;
			}
			$modified = strtotime( $post->post_modified_gmt . ' UTC' );
			if ( $modified && $created && $modified > $created + 5 && ! self::later_ai_edit( (int) $post->ID, (string) $set['created_at'], $modified ) ) {
				$last = (int) get_post_meta( $post->ID, '_edit_last', true );
				$u    = $last ? get_userdata( $last ) : false;
				$out[] = array(
					'object_type'  => 'post',
					'object_id'    => (int) $post->ID,
					'key'          => '',
					'by'           => $u ? $u->display_name : '',
					'at'           => Time::time( $post->post_modified_gmt ),
					'fields'       => array(),
					'field_labels' => array(),
				);
			}
		}
		return $out;
	}

	/** True when a later journal entry explains the post's last modified time (an AI edit, not a person). */
	private static function later_ai_edit( int $post_id, string $after, int $modified ): bool {
		global $wpdb;
		$table  = Install::table( 'changes' );
		$latest = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM {$table} WHERE object_type = 'post' AND object_id = %d AND created_at > %s", $post_id, $after ) ); // phpcs:ignore WordPress.DB
		if ( ! $latest ) {
			return false;
		}
		$ts = strtotime( $latest . ' UTC' );
		return $ts && $modified <= $ts + 5;
	}

	/**
	 * Conflicts for one change, for the Home to-do list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function conflicts_of( string $id ): array {
		$set = self::load_set( $id );
		if ( ! $set || ! empty( $set['undone_at'] ) || ! empty( $set['undone'] ) ) {
			return array();
		}
		return self::conflicts( $id, $set );
	}

	/**
	 * Undo a change set.
	 *
	 * @param array{force?: bool, only?: string[]} $opts
	 * @return array<string, mixed>|WP_Error
	 */
	public static function undo( string $id, array $opts = array() ) {
		if ( ! preg_match( '/^[0-9a-f-]{36}$/', $id ) ) {
			return self::not_found();
		}
		$set = self::load_set( $id );
		if ( ! $set ) {
			return self::not_found();
		}
		if ( (int) $set['user_id'] !== get_current_user_id() && ! Access::is_admin() ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'Only an administrator can undo another person’s changes.', 'tetherpress' ), array( 'status' => 403 ) );
		}

		if ( self::has_undo_options() ) {
			$args = array(
				'dry_run' => false,
				'force'   => ! empty( $opts['force'] ),
			);
			if ( ! empty( $opts['only'] ) ) {
				$args['only'] = array_values( array_map( 'strval', (array) $opts['only'] ) );
			}
			$res = Journal::undo( $id, $args );
		} else {
			$res = Journal::undo( $id, false );
		}

		if ( is_wp_error( $res ) ) {
			$data   = (array) $res->get_error_data();
			$status = 'tetherpress_conflict' === $res->get_error_code() ? 409 : ( in_array( $res->get_error_code(), array( 'tetherpress_forbidden' ), true ) ? 403 : 400 );
			$res->add_data( array_merge( $data, array( 'status' => $status ) ) );
			return $res;
		}
		return array(
			'ok'      => true,
			'redo_id' => isset( $res['redo_id'] ) ? (string) $res['redo_id'] : null,
			'title'   => self::item_from_set( $set, $set['rows'] )['object']['title'] ?? '',
		);
	}

	/**
	 * Redo = undo the undo, which the filtered journal records as its own change set.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function redo( string $id, string $redo_id = '' ) {
		if ( '' === $redo_id ) {
			$set     = method_exists( Journal::class, 'get' ) ? Journal::get( $id ) : null;
			$redo_id = is_array( $set ) ? (string) ( $set['redo_id'] ?? '' ) : '';
		}
		if ( '' === $redo_id ) {
			return new WP_Error( 'not_implemented', __( 'Redo is not available for this change.', 'tetherpress' ), array( 'status' => 501 ) );
		}
		return self::undo( $redo_id, array( 'force' => true ) );
	}

	private static function not_found(): WP_Error {
		return new WP_Error( 'tetherpress_unknown_change', __( 'This change doesn’t exist anymore. It may be older than your history setting.', 'tetherpress' ), array( 'status' => 404 ) );
	}
}
