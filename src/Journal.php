<?php
/**
 * Change journal: every write an agent makes goes through Journal::write(), which
 * records the before-state of each object, so any change set can be undone (and redone).
 *
 *     $result = Journal::write( 'my/ability', function ( ChangeSet $cs ) {
 *         $cs->post_before( $id );          // before changing an existing object
 *         wp_update_post( ... );
 *         return array( 'id' => $id );      // or a WP_Error to roll everything back
 *     } );
 *     // $result['change_id'] points to the stored set.
 *
 * Writes run inside a database transaction. If the callback returns a WP_Error,
 * throws, or the journal cannot be stored, the transaction is rolled back and a
 * WP_Error is returned: a change_id is only ever returned for a stored set.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP;

use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The journal is a plugin table; results must never come from a stale cache.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Install::table() ($wpdb->prefix); values are always prepared.

/**
 * Stores, lists, inspects and undoes change sets.
 */
final class Journal {

	/** Post fields that undo restores. */
	public const POST_FIELDS = JournalTypes::POST_FIELDS;

	/**
	 * Adapters registered by other code.
	 *
	 * @var array<string, array<string, callable>>
	 */
	private static array $types = array();

	/**
	 * Open change sets, innermost last (an ability may call another ability that writes).
	 *
	 * @var ChangeSet[]
	 */
	private static array $stack = array();

	/**
	 * Change sets committed inside an outer write, by outer change id. Removed if the outer write fails.
	 *
	 * @var array<string, ChangeSet[]>
	 */
	private static array $children = array();

	/* ============================================================== types */

	/**
	 * Registers a journal type so ChangeSet::object_before() / object_created() can record it.
	 *
	 * Required adapter keys:
	 * - current: callable( string $key ): mixed  State now, null when the object does not exist.
	 * - restore: callable( string $key, mixed $before ): true|WP_Error
	 * - remove:  callable( string $key ): true|WP_Error  Undo of a created object.
	 * - label:   callable( string $key ): string
	 * Optional: normalize( $value ): mixed (for comparisons), can( $key, 'restore'|'remove', $state ): true|WP_Error,
	 * flush( $key ) (clear caches), removed( $key ): bool, related( $key, $action ): array of [type, key].
	 * Values must be scalars or arrays (they are stored with serialize(), read back without classes).
	 *
	 * @param string                  $type    Type name, like "menu_item". Built-in names cannot be replaced.
	 * @param array<string, callable> $adapter Adapter callables.
	 */
	public static function register_type( string $type, array $adapter ): void {
		if ( ! preg_match( '/^[a-z0-9_\-:]{1,64}$/', $type ) || null !== JournalTypes::adapter( $type ) || in_array( $type, array( 'post', 'option', 'term' ), true ) || str_starts_with( $type, 'meta:' ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Journal type "%s" is reserved or invalid.', $type ) ), '1.1.0' );
			return;
		}
		foreach ( array( 'current', 'restore', 'remove', 'label' ) as $required ) {
			if ( ! isset( $adapter[ $required ] ) || ! is_callable( $adapter[ $required ] ) ) {
				_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Journal type "%1$s" needs a callable "%2$s".', $type, $required ) ), '1.1.0' );
				return;
			}
		}
		self::$types[ $type ] = $adapter;
	}

	/**
	 * Adapter for a type.
	 *
	 * @return array<string, callable>
	 * @throws \InvalidArgumentException When the type is unknown.
	 */
	public static function adapter( string $type ): array {
		$adapter = JournalTypes::adapter( $type ) ?? ( self::$types[ $type ] ?? null );
		if ( null === $adapter ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal message, turned into a WP_Error.
			throw new \InvalidArgumentException( sprintf( 'Unknown journal type "%s".', $type ) );
		}
		return $adapter;
	}

	/** Whether a type can be journaled. */
	public static function has_type( string $type ): bool {
		try {
			self::adapter( $type );
			return true;
		} catch ( \InvalidArgumentException $e ) {
			return false;
		}
	}

	/* ============================================================== write */

	/**
	 * Runs one journaled write.
	 *
	 * @param string   $ability Ability name, stored with the change set.
	 * @param callable $mutate  Receives a ChangeSet; returns an array result or a WP_Error.
	 * @return array<string, mixed>|WP_Error The result plus 'change_id', or a WP_Error after rolling back.
	 */
	public static function write( string $ability, callable $mutate ) {
		global $wpdb;
		$cs        = new ChangeSet( wp_generate_uuid4(), $ability );
		$depth     = count( self::$stack );
		$savepoint = 'cordwp_sp_' . $depth;

		/**
		 * Filters whether writes already run inside someone else's transaction (a test suite,
		 * a migration script). Then CordWP uses savepoints and never commits that transaction.
		 *
		 * @param bool $in_transaction Default false.
		 */
		$own = 0 === $depth && ! apply_filters( 'cordwp_journal_in_transaction', false );

		$begun = $own ? $wpdb->query( 'START TRANSACTION' ) : $wpdb->query( "SAVEPOINT {$savepoint}" );
		if ( false === $begun ) {
			return new WP_Error( 'cordwp_journal_failed', __( 'Could not start a database transaction, so nothing was changed.', 'cordwp' ) );
		}
		self::$stack[] = $cs;

		try {
			$result = $mutate( $cs );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'cordwp_write_failed', $e->getMessage() );
		}

		if ( ! is_wp_error( $result ) && ! is_array( $result ) ) {
			$result = new WP_Error( 'cordwp_write_failed', __( 'The write returned no result, so it was rolled back.', 'cordwp' ) );
		}
		if ( ! is_wp_error( $result ) && ! $cs->rows() ) {
			$result = new WP_Error( 'cordwp_not_journaled', __( 'The write did not record anything in the change history, so it was rolled back.', 'cordwp' ) );
		}
		if ( ! is_wp_error( $result ) ) {
			$stored = self::store( $cs );
			if ( is_wp_error( $stored ) ) {
				$result = $stored;
			}
		}
		if ( ! is_wp_error( $result ) ) {
			$done = $own ? $wpdb->query( 'COMMIT' ) : $wpdb->query( "RELEASE SAVEPOINT {$savepoint}" );
			if ( false === $done ) {
				$result = new WP_Error( 'cordwp_journal_failed', __( 'The database did not confirm the change, so it was rolled back.', 'cordwp' ) );
			}
		}

		array_pop( self::$stack );
		$children = self::$children[ $cs->id() ] ?? array();
		unset( self::$children[ $cs->id() ] );

		if ( is_wp_error( $result ) ) {
			if ( $own ) {
				$wpdb->query( 'ROLLBACK' );
			} else {
				$wpdb->query( "ROLLBACK TO SAVEPOINT {$savepoint}" );
			}
			// Tables without transactions keep their rows; remove them so no change_id points to a half write.
			foreach ( array_merge( array( $cs ), $children ) as $set ) {
				$wpdb->delete( Install::table( 'changes' ), array( 'change_set' => $set->id() ) );
				self::flush( $set );
			}
			return $result;
		}

		if ( $depth > 0 ) {
			$parent                          = self::$stack[ $depth - 1 ];
			self::$children[ $parent->id() ] = array_merge( self::$children[ $parent->id() ] ?? array(), array( $cs ), $children );
		}
		foreach ( array_merge( array( $cs ), $children ) as $set ) {
			self::flush( $set );
		}

		$result['change_id'] = $cs->id();
		return $result;
	}

	/**
	 * Takes after-snapshots and inserts the rows of a change set.
	 *
	 * @return true|WP_Error
	 */
	private static function store( ChangeSet $cs ) {
		global $wpdb;
		$table = Install::table( 'changes' );
		$now   = current_time( 'mysql', true );
		$rows  = array();

		foreach ( $cs->rows() as $row ) {
			try {
				$adapter      = self::adapter( $row['type'] );
				$row['after'] = ( $adapter['current'] )( $row['key'] );
				$row['label'] = (string) ( $adapter['label'] )( $row['key'] );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'cordwp_journal_failed', $e->getMessage() );
			}
			$rows[] = $row;
		}

		// Objects recorded "just in case" that did not change are left out; one row always stays.
		$changed = array_values( array_filter( $rows, static fn( array $r ): bool => serialize( $r['before'] ) !== serialize( $r['after'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Byte-exact comparison.
		$rows    = $changed ? $changed : array( $rows[0] );

		$user   = get_current_user_id();
		$client = mb_strcut( Audit::client(), 0, 191, 'UTF-8' );
		foreach ( $rows as $row ) {
			$before = self::encode( $row['before'] );
			$after  = self::encode( $row['after'], true );
			if ( false === $before || false === $after ) {
				return new WP_Error( 'cordwp_journal_failed', __( 'Could not store the earlier state, so nothing was changed.', 'cordwp' ) );
			}
			list( $object_id, $object_key ) = self::storage_key( $row['type'], $row['key'] );

			$ok = $wpdb->insert(
				$table,
				array(
					'change_set'   => $cs->id(),
					'ability'      => $cs->ability(),
					'user_id'      => $user,
					'client'       => $client,
					'object_type'  => $row['type'],
					'object_id'    => $object_id,
					'object_key'   => $object_key,
					'label'        => mb_strcut( $row['label'], 0, 250, 'UTF-8' ),
					'existed'      => $row['existed'] ? 1 : 0,
					'before_value' => $before,
					'after_value'  => $after,
					'created_at'   => $now,
					'undo_of'      => $cs->undo_of(),
				),
				array( '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== $ok ) {
				return new WP_Error( 'cordwp_journal_failed', __( 'Could not save the change history, so nothing was changed.', 'cordwp' ) );
			}
		}//end foreach

		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE change_set = %s', $table, $cs->id() ) );
		if ( count( $rows ) !== $count ) {
			return new WP_Error( 'cordwp_journal_failed', __( 'The change history is incomplete, so nothing was changed.', 'cordwp' ) );
		}
		return true;
	}

	/** Clears object caches for every object a change set touched. */
	private static function flush( ChangeSet $cs ): void {
		foreach ( $cs->rows() as $row ) {
			try {
				$adapter = self::adapter( $row['type'] );
				if ( isset( $adapter['flush'] ) ) {
					( $adapter['flush'] )( $row['key'] );
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/**
	 * Serialized + base64 so bytes survive any table charset. Null stays SQL NULL unless $always.
	 *
	 * @param mixed $value  Value.
	 * @param bool  $always Encode null too (after-values: NULL column means "unknown").
	 * @return string|null|false False when the value cannot be stored.
	 */
	private static function encode( $value, bool $always = false ) {
		if ( null === $value && ! $always ) {
			return null;
		}
		try {
			return 'b64:' . base64_encode( serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Byte-exact storage.
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Reads a stored value. Also reads 0.1.x rows, which were JSON.
	 *
	 * @param string|null $stored Column value.
	 * @return mixed
	 */
	private static function decode( $stored ) {
		if ( null === $stored ) {
			return null;
		}
		$stored = (string) $stored;
		if ( str_starts_with( $stored, 'b64:' ) ) {
			$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See encode().
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Classes are not allowed.
			return false === $raw ? null : unserialize( $raw, array( 'allowed_classes' => false ) );
		}
		return json_decode( $stored, true );
	}

	/**
	 * Decoded before-value of a row, with 0.1.x option rows mapped to the current shape.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return mixed
	 */
	private static function row_before( array $row ) {
		$before = self::decode( $row['before_value'] );
		if ( 'option' === $row['object_type'] && is_array( $before ) && array_key_exists( 'option_value', $before ) ) {
			$before = array(
				'value'    => (string) $before['option_value'],
				'autoload' => (string) ( $before['autoload'] ?? 'auto' ),
			);
		}
		return $before;
	}

	/**
	 * Decoded after-value, and whether one was stored.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array{0: bool, 1: mixed}
	 */
	private static function row_after( array $row ): array {
		if ( null === $row['after_value'] ) {
			return array( false, null );
		}
		return array( true, self::decode( $row['after_value'] ) );
	}

	/**
	 * Column values for a type + adapter key.
	 *
	 * @return array{0: int, 1: string}
	 */
	private static function storage_key( string $type, string $key ): array {
		if ( 'post' === $type || 'term' === $type ) {
			return array( (int) $key, '' );
		}
		if ( str_starts_with( $type, 'meta:' ) ) {
			return JournalTypes::split_meta_key( $key );
		}
		if ( 'option' === $type ) {
			return array( 0, $key );
		}
		return array( ctype_digit( $key ) ? (int) $key : 0, $key );
	}

	/**
	 * Adapter key for a stored row.
	 *
	 * @param array<string, mixed> $row DB row.
	 */
	private static function adapter_key( array $row ): string {
		$type = (string) $row['object_type'];
		if ( 'post' === $type || 'term' === $type ) {
			return (string) (int) $row['object_id'];
		}
		if ( str_starts_with( $type, 'meta:' ) ) {
			return (int) $row['object_id'] . ':' . $row['object_key'];
		}
		return (string) $row['object_key'];
	}

	/**
	 * "type:key", the id of one row in a set; accepted in undo's `only` option.
	 *
	 * @param array<string, mixed> $row DB row.
	 */
	private static function row_key( array $row ): string {
		return $row['object_type'] . ':' . self::adapter_key( $row );
	}

	/**
	 * Whether two states of an object are the same, after the adapter's normalize.
	 *
	 * @param string        $type   Journal type.
	 * @param mixed         $a      State.
	 * @param mixed         $b      State.
	 * @param string[]|null $fields Compare only these array keys.
	 */
	private static function same( string $type, $a, $b, ?array $fields = null ): bool {
		if ( null !== $fields ) {
			foreach ( $fields as $field ) {
				if ( ( is_array( $a ) ? ( $a[ $field ] ?? null ) : null ) !== ( is_array( $b ) ? ( $b[ $field ] ?? null ) : null ) ) {
					return false;
				}
			}
			return true;
		}
		$adapter = self::adapter( $type );
		if ( isset( $adapter['normalize'] ) ) {
			$a = ( $adapter['normalize'] )( $a );
			$b = ( $adapter['normalize'] )( $b );
		}
		return serialize( $a ) === serialize( $b ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Byte-exact comparison.
	}

	/* =============================================================== read */

	/**
	 * Rows of one change set, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( string $change_id ): array {
		global $wpdb;
		$table = Install::table( 'changes' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE change_set = %s ORDER BY id ASC', $table, $change_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Change sets, newest first.
	 *
	 * @param array<string, mixed> $filters user_id, ability, client, object_type, object_id, date_from, date_to
	 *                                      (site time, Y-m-d or Y-m-d H:i:s), search, status (undone|active), page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function recent( array $filters = array() ): array {
		global $wpdb;
		$table = Install::table( 'changes' );
		$where = array( '1=1' );
		$args  = array();

		if ( ! empty( $filters['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$args[]  = (int) $filters['user_id'];
		}
		foreach ( array( 'ability', 'client', 'object_type' ) as $column ) {
			if ( isset( $filters[ $column ] ) && '' !== (string) $filters[ $column ] ) {
				$where[] = "{$column} = %s";
				$args[]  = (string) $filters[ $column ];
			}
		}
		if ( ! empty( $filters['object_id'] ) ) {
			$where[] = 'object_id = %d';
			$args[]  = (int) $filters['object_id'];
		}
		if ( ! empty( $filters['date_from'] ) ) {
			$where[] = 'created_at >= %s';
			$args[]  = self::gmt_bound( (string) $filters['date_from'], false );
		}
		if ( ! empty( $filters['date_to'] ) ) {
			$where[] = 'created_at <= %s';
			$args[]  = self::gmt_bound( (string) $filters['date_to'], true );
		}
		if ( isset( $filters['status'] ) && in_array( $filters['status'], array( 'undone', 'active' ), true ) ) {
			$where[] = 'undone' === $filters['status'] ? 'undone_at IS NOT NULL' : 'undone_at IS NULL';
		}
		if ( isset( $filters['search'] ) && '' !== trim( (string) $filters['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( trim( (string) $filters['search'] ) ) . '%';
			$where[] = 'change_set IN (SELECT change_set FROM %i WHERE label LIKE %s OR object_key LIKE %s OR ability LIKE %s OR change_set = %s)';
			array_push( $args, $table, $like, $like, $like, trim( (string) $filters['search'] ) );
		}

		$per_page  = max( 1, min( 100, (int) ( $filters['per_page'] ?? 20 ) ) );
		$page      = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$sql_where = implode( ' AND ', $where );

		$total_sql = "SELECT COUNT(DISTINCT change_set) FROM %i WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $total_sql, array_merge( array( $table ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from fixed fragments with placeholders; values go through prepare().

		$list_sql = "SELECT change_set, MAX(id) AS last_id, MAX(ability) AS ability, MAX(user_id) AS user_id, MAX(client) AS client,
			MIN(created_at) AS created_at, MAX(undone_at) AS undone_at, MAX(undone_by) AS undone_by, MAX(redo_id) AS redo_id,
			MAX(undo_of) AS undo_of, COUNT(*) AS objects, GROUP_CONCAT(label ORDER BY id SEPARATOR '\n') AS labels
			FROM %i WHERE {$sql_where} GROUP BY change_set ORDER BY last_id DESC LIMIT %d OFFSET %d";
		$rows     = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( array( $table ), $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from fixed fragments with placeholders; values go through prepare().

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$labels  = array_values( array_filter( explode( "\n", (string) $r['labels'] ) ) );
			$objects = (int) $r['objects'];
			$items[] = array(
				'change_id'  => $r['change_set'],
				'ability'    => $r['ability'],
				'user_id'    => (int) $r['user_id'],
				'user_name'  => self::user_name( (int) $r['user_id'] ),
				'client'     => (string) $r['client'],
				'created_at' => self::iso( $r['created_at'] ),
				'status'     => null === $r['undone_at'] ? 'active' : 'undone',
				'undone'     => null !== $r['undone_at'],
				'undone_at'  => self::iso( $r['undone_at'] ),
				'undone_by'  => (int) $r['undone_by'],
				'redo_id'    => '' === (string) $r['redo_id'] ? null : $r['redo_id'],
				'undo_of'    => '' === (string) $r['undo_of'] ? null : $r['undo_of'],
				'objects'    => $objects,
				'labels'     => array_slice( $labels, 0, 5 ),
				'summary'    => self::summary( $labels, $objects ),
			);
		}//end foreach
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * One change set with every row, for the change detail screen.
	 *
	 * Row: row (id for undo's `only`), object_type, object_id, key, label, existed, before, after,
	 * fields (posts only: field => [before, after] for each field that changed).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get( string $change_id ): ?array {
		$rows = self::rows( $change_id );
		if ( ! $rows ) {
			return null;
		}
		$first = $rows[0];
		$out   = array(
			'change_id'      => $change_id,
			'ability'        => $first['ability'],
			'user_id'        => (int) $first['user_id'],
			'user_name'      => self::user_name( (int) $first['user_id'] ),
			'client'         => (string) $first['client'],
			'created_at'     => self::iso( $first['created_at'] ),
			'status'         => null === $first['undone_at'] ? 'active' : 'undone',
			'undone'         => null !== $first['undone_at'],
			'undone_at'      => self::iso( $first['undone_at'] ),
			'undone_by'      => (int) $first['undone_by'],
			'undone_by_name' => self::user_name( (int) $first['undone_by'] ),
			'redo_id'        => '' === (string) $first['redo_id'] ? null : $first['redo_id'],
			'undo_of'        => '' === (string) $first['undo_of'] ? null : $first['undo_of'],
			'rows'           => array(),
		);
		foreach ( $rows as $row ) {
			$before          = self::row_before( $row );
			list( , $after ) = self::row_after( $row );
			$item            = array(
				'row'         => self::row_key( $row ),
				'object_type' => $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'key'         => (string) $row['object_key'],
				'label'       => (string) $row['label'],
				'existed'     => (bool) $row['existed'],
				'before'      => $before,
				'after'       => $after,
			);
			if ( 'post' === $row['object_type'] ) {
				$item['fields'] = self::field_diff( is_array( $before ) ? $before : null, is_array( $after ) ? $after : null );
			}
			$out['rows'][] = $item;
		}
		return $out;
	}

	/**
	 * Whether the current user may see a change set (from get()). Administrators see every
	 * set. Everyone else sees only their own sets, and only while they can still edit every
	 * post the set touched, so history never shows titles or content of posts they cannot edit.
	 *
	 * @param array<string, mixed> $set Change set from get().
	 */
	public static function can_view( array $set ): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( get_current_user_id() !== (int) ( $set['user_id'] ?? 0 ) ) {
			return false;
		}
		foreach ( (array) ( $set['rows'] ?? array() ) as $row ) {
			$post_id = self::row_post_id( (array) $row );
			if ( $post_id > 0 && get_post( $post_id ) && ! current_user_can( 'edit_post', $post_id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The post a journal row belongs to, or 0.
	 *
	 * @param array<string, mixed> $row Row from get().
	 */
	private static function row_post_id( array $row ): int {
		$type = (string) ( $row['object_type'] ?? '' );
		if ( 'post' === $type || 'meta:post' === $type ) {
			return (int) ( $row['object_id'] ?? 0 );
		}
		if ( 'post_terms' === $type ) {
			return (int) strtok( (string) ( $row['key'] ?? '' ), ':' );
		}
		if ( 'comment' === $type ) {
			$comment = get_comment( (int) ( $row['object_id'] ?? 0 ) );
			return $comment ? (int) $comment->comment_post_ID : 0;
		}
		return 0;
	}

	/**
	 * Objects in a change set that changed after it was written (current state differs from its after-state).
	 *
	 * Each entry: row, object_type, object_id, key, label, fields (posts: field => [after, current]) or
	 * after/current, changed_by ({source, user_id, name, change_id?} or null), changed_at (ISO or null).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function conflicts( string $change_id ): array {
		$out = array();
		foreach ( self::rows( $change_id ) as $row ) {
			$conflict = self::row_conflict( $row, null );
			if ( null !== $conflict ) {
				$out[] = $conflict;
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $row    DB row.
	 * @param string[]|null        $fields Only these post fields.
	 * @return array<string, mixed>|null
	 */
	private static function row_conflict( array $row, ?array $fields ): ?array {
		list( $known, $after ) = self::row_after( $row );
		if ( ! $known ) {
			return null;
			// Rows from 0.1.x have no after-state to compare with.
		}
		$type = (string) $row['object_type'];
		$key  = self::adapter_key( $row );
		try {
			$adapter = self::adapter( $type );
			$current = ( $adapter['current'] )( $key );
			if ( self::same( $type, $current, $after, $fields ) ) {
				return null;
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		$entry = array(
			'row'         => self::row_key( $row ),
			'object_type' => $type,
			'object_id'   => (int) $row['object_id'],
			'key'         => (string) $row['object_key'],
			'label'       => (string) $row['label'],
		);
		if ( 'post' === $type && is_array( $current ) && is_array( $after ) ) {
			$entry['fields'] = array();
			foreach ( $fields ?? JournalTypes::POST_FIELDS as $field ) {
				if ( ( $after[ $field ] ?? null ) !== ( $current[ $field ] ?? null ) ) {
					$entry['fields'][ $field ] = array(
						'after'   => $after[ $field ] ?? null,
						'current' => $current[ $field ] ?? null,
					);
				}
			}
		} else {
			$entry['after']   = $after;
			$entry['current'] = $current;
		}
		$entry += self::changed_by( $row, is_array( $current ) ? $current : null );
		return $entry;
	}

	/**
	 * Who changed an object after a row was written, when we can tell.
	 *
	 * @param array<string, mixed>      $row     DB row.
	 * @param array<string, mixed>|null $current Current post snapshot (posts only).
	 * @return array{changed_by: array<string, mixed>|null, changed_at: string|null}
	 */
	private static function changed_by( array $row, ?array $current ): array {
		global $wpdb;
		$table = Install::table( 'changes' );
		$later = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT change_set, user_id, created_at FROM %i WHERE object_type = %s AND object_id = %d AND object_key = %s AND id > %d ORDER BY id DESC LIMIT 1',
				$table,
				$row['object_type'],
				(int) $row['object_id'],
				$row['object_key'],
				(int) $row['id']
			),
			ARRAY_A
		);
		if ( is_array( $later ) ) {
			return array(
				'changed_by' => array(
					'source'    => 'cordwp',
					'change_id' => $later['change_set'],
					'user_id'   => (int) $later['user_id'],
					'name'      => self::user_name( (int) $later['user_id'] ),
				),
				'changed_at' => self::iso( $later['created_at'] ),
			);
		}

		$post_id = 'post' === $row['object_type'] || 'meta:post' === $row['object_type'] ? (int) $row['object_id'] : 0;
		if ( $post_id ) {
			list( , $after ) = self::row_after( $row );
			$revisions       = wp_get_post_revisions(
				$post_id,
				array(
					'posts_per_page' => 1,
					'orderby'        => 'ID',
					'order'          => 'DESC',
				)
			);
			$revision        = $revisions ? reset( $revisions ) : null;
			// The newest revision mirrors the post after its last save. If it matches what this
			// change wrote, the revision is ours; otherwise someone saved after us.
			$ours = false;
			if ( is_array( $after ) && $revision ) {
				$wrote = array_intersect_key( $after, array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) );
				$saved = array(
					'post_title'   => $revision->post_title,
					'post_content' => $revision->post_content,
					'post_excerpt' => $revision->post_excerpt,
				);
				$ours  = array_intersect_key( $saved, $wrote ) === $wrote;
			}
			if ( $revision && ! $ours && $revision->post_modified_gmt >= $row['created_at'] ) {
				return array(
					'changed_by' => array(
						'source'  => 'revision',
						'user_id' => (int) $revision->post_author,
						'name'    => self::user_name( (int) $revision->post_author ),
					),
					'changed_at' => self::iso( $revision->post_modified_gmt ),
				);
			}
			$modified = $current['post_modified_gmt'] ?? get_post_field( 'post_modified_gmt', $post_id );
			if ( is_string( $modified ) && $modified >= $row['created_at'] ) {
				$editor = (int) get_post_meta( $post_id, '_edit_last', true );
				return array(
					'changed_by' => $editor ? array(
						'source'  => 'post',
						'user_id' => $editor,
						'name'    => self::user_name( $editor ),
					) : null,
					'changed_at' => self::iso( $modified ),
				);
			}
		}//end if
		return array(
			'changed_by' => null,
			'changed_at' => null,
		);
	}

	/* =============================================================== undo */

	/**
	 * Undoes one change set. Undoing the set it returns as redo_id redoes the change.
	 *
	 * @param string               $change_id Change id.
	 * @param array<string, mixed> $opts      dry_run (bool), force (bool: undo even when objects changed since),
	 *                                        only (string[]: post field names like post_title or title, and/or
	 *                                        row ids like "post:12" or "meta:post:12:_thumbnail_id").
	 * @return array<string, mixed>|WP_Error
	 */
	public static function undo( string $change_id, array $opts = array() ) {
		global $wpdb;
		$table   = Install::table( 'changes' );
		$dry_run = ! empty( $opts['dry_run'] );
		$force   = ! empty( $opts['force'] );
		$only    = array_values( array_filter( array_map( 'strval', (array) ( $opts['only'] ?? array() ) ), static fn( string $item ): bool => '' !== $item ) );

		$rows = self::rows( $change_id );
		if ( ! $rows ) {
			return new WP_Error( 'cordwp_unknown_change', __( 'No change with that id. Call cordwp/list-changes to see recent changes and their ids.', 'cordwp' ), array( 'status' => 404 ) );
		}
		if ( null !== $rows[0]['undone_at'] ) {
			return new WP_Error( 'cordwp_already_undone', __( 'That change was already undone. cordwp/list-changes shows it with its redo id, if you want it back.', 'cordwp' ), array( 'status' => 409 ) );
		}
		if ( get_current_user_id() !== (int) $rows[0]['user_id'] && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'cordwp_forbidden', __( 'Only an administrator can undo another user\'s changes.', 'cordwp' ), array( 'status' => 403 ) );
		}

		$plan = self::plan( $rows, $only );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$conflicts = array();
		foreach ( $plan as $step ) {
			try {
				$adapter = self::adapter( $step['type'] );
			} catch ( \InvalidArgumentException $e ) {
				return new WP_Error( 'cordwp_unknown_type', $e->getMessage() );
			}
			if ( isset( $adapter['can'] ) ) {
				// Undo must never let a user do what they could not do directly, so the adapter
				// also sees the state it would restore and, for a partial undo, which fields.
				$can = ( $adapter['can'] )( $step['key'], $step['remove'] ? 'remove' : 'restore', $step['before'], $step['fields'] );
				if ( true !== $can ) {
					return is_wp_error( $can ) ? $can : new WP_Error( 'cordwp_forbidden', __( 'You cannot undo this change. Ask an administrator to do it.', 'cordwp' ), array( 'status' => 403 ) );
				}
			} elseif ( ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'cordwp_forbidden', __( 'Only an administrator can undo this kind of change. Ask one to undo it.', 'cordwp' ), array( 'status' => 403 ) );
			}
			$conflict = self::row_conflict( $step['row'], $step['fields'] );
			if ( null !== $conflict ) {
				$conflicts[] = $conflict;
			}
		}//end foreach

		$described = array_map( array( self::class, 'describe' ), $plan );

		if ( $conflicts && ! $force ) {
			$labels = implode( ', ', array_unique( array_column( $conflicts, 'label' ) ) );
			return new WP_Error(
				'cordwp_conflict',
				/* translators: %s: list of changed objects. */
				sprintf( __( 'Changed since: %s. Undo would overwrite those later edits. Pass force=true to undo anyway, or only=[...] to undo just the parts that did not change.', 'cordwp' ), $labels ),
				array(
					'status'    => 409,
					'conflicts' => $conflicts,
				)
			);
		}

		if ( $dry_run ) {
			return array(
				'dry_run'   => true,
				'change_id' => $change_id,
				'will_undo' => $described,
				'conflicts' => $conflicts,
			);
		}

		/**
		 * Fires right before an undo claims its change set. Tests use it to simulate a concurrent undo.
		 *
		 * @param string $change_id Change id.
		 */
		do_action( 'cordwp_before_undo_claim', $change_id );

		// Atomic claim: only one request can flip undone_at from NULL.
		$claimed_at = current_time( 'mysql', true );
		$user       = get_current_user_id();
		$claimed    = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = %s, undone_by = %d WHERE change_set = %s AND undone_at IS NULL', $table, $claimed_at, $user, $change_id ) );
		if ( ! $claimed ) {
			return new WP_Error( 'cordwp_already_undone', __( 'That change was already undone, or is being undone right now. Call cordwp/list-changes to check.', 'cordwp' ), array( 'status' => 409 ) );
		}

		$result = self::write(
			'cordwp/undo',
			static function ( ChangeSet $cs ) use ( $plan, $change_id, $described ) {
				$cs->set_undo_of( $change_id );
				$targets = array();

				foreach ( $plan as $i => $step ) {
					$adapter = self::adapter( $step['type'] );
					$action  = $step['remove'] ? 'remove' : 'restore';

					// Record related objects first, so redo restores the main object before them.
					if ( isset( $adapter['related'] ) ) {
						foreach ( ( $adapter['related'] )( $step['key'], $action ) as $ref ) {
							$cs->capture( (string) $ref[0], (string) $ref[1] );
						}
					}
					$cs->capture( $step['type'], $step['key'] );

					if ( $step['remove'] ) {
						$done = ( $adapter['remove'] )( $step['key'] );
					} else {
						$target = $step['before'];
						if ( null !== $step['fields'] ) {
							$current = ( $adapter['current'] )( $step['key'] );
							if ( ! is_array( $current ) ) {
								/* translators: %s: object label. */
								return new WP_Error( 'cordwp_restore_failed', sprintf( __( '%s no longer exists.', 'cordwp' ), $step['row']['label'] ) );
							}
							$target = array_merge( $current, array_intersect_key( (array) $step['before'], array_flip( $step['fields'] ) ) );
						}
						$targets[ $i ] = $target;
						$done          = ( $adapter['restore'] )( $step['key'], $target );
					}
					if ( true !== $done ) {
						/* translators: %s: object label. */
						return is_wp_error( $done ) ? $done : new WP_Error( 'cordwp_restore_failed', sprintf( __( 'Could not restore %s.', 'cordwp' ), $step['row']['label'] ) );
					}
					if ( isset( $adapter['flush'] ) ) {
						( $adapter['flush'] )( $step['key'] );
					}
				}//end foreach

				// Postcondition: every object is back to its earlier state, or nothing is.
				foreach ( $plan as $i => $step ) {
					$adapter = self::adapter( $step['type'] );
					if ( $step['remove'] ) {
						$ok = isset( $adapter['removed'] ) ? (bool) ( $adapter['removed'] )( $step['key'] ) : null === ( $adapter['current'] )( $step['key'] );
					} else {
						$ok = self::same( $step['type'], ( $adapter['current'] )( $step['key'] ), $targets[ $i ], $step['fields'] );
					}
					if ( ! $ok ) {
						return new WP_Error(
							'cordwp_restore_mismatch',
							/* translators: %s: object label. */
							sprintf( __( '%s did not go back to its earlier state (WordPress or another plugin changed it on save), so nothing was undone.', 'cordwp' ), $step['row']['label'] )
						);
					}
				}

				return array( 'undone' => $described );
			}
		);

		if ( is_wp_error( $result ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = NULL, undone_by = 0 WHERE change_set = %s AND undone_at = %s AND undone_by = %d', $table, $change_id, $claimed_at, $user ) );
			return $result;
		}

		$redo_id = (string) $result['change_id'];
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET redo_id = %s WHERE change_set = %s', $table, $redo_id, $change_id ) );

		// Undoing an undo is a redo: the original change is active again and can be undone again.
		$partial = (bool) $only;
		$redone  = null;
		if ( '' !== (string) $rows[0]['undo_of'] && ! $partial ) {
			$redone = (string) $rows[0]['undo_of'];
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = NULL, undone_by = 0 WHERE change_set = %s', $table, $redone ) );
		}

		$out = array(
			'dry_run'   => false,
			'change_id' => $change_id,
			'redo_id'   => $redo_id,
			'undone'    => $described,
			'partial'   => $partial,
		);
		if ( $redone ) {
			$out['redone'] = $redone;
		}
		if ( $conflicts ) {
			$out['forced']    = true;
			$out['conflicts'] = $conflicts;
		}
		return $out;
	}

	/**
	 * Which rows to undo, newest first, honoring `only`.
	 *
	 * @param array<int, array<string, mixed>> $rows DB rows.
	 * @param string[]                         $only Field names and/or row ids.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private static function plan( array $rows, array $only ) {
		$fields_only = array();
		$keys_only   = array();
		foreach ( $only as $item ) {
			if ( in_array( $item, JournalTypes::POST_FIELDS, true ) ) {
				$fields_only[] = $item;
			} elseif ( in_array( 'post_' . $item, JournalTypes::POST_FIELDS, true ) ) {
				$fields_only[] = 'post_' . $item;
			} else {
				$keys_only[] = $item;
			}
		}
		$fields_only = array_values( array_unique( $fields_only ) );

		$plan    = array();
		$matched = array();
		foreach ( array_reverse( $rows ) as $row ) {
			$row_key = self::row_key( $row );
			$fields  = null;
			if ( $only ) {
				if ( in_array( $row_key, $keys_only, true ) ) {
					$matched[] = $row_key;
				} elseif ( 'post' === $row['object_type'] && $row['existed'] && $fields_only ) {
					$fields = $fields_only;
				} else {
					continue;
				}
			}
			$plan[] = array(
				'row'     => $row,
				'type'    => (string) $row['object_type'],
				'key'     => self::adapter_key( $row ),
				'row_key' => $row_key,
				'remove'  => ! $row['existed'],
				'before'  => self::row_before( $row ),
				'fields'  => $fields,
			);
		}//end foreach

		$unknown = array_diff( $keys_only, $matched );
		if ( $unknown ) {
			/* translators: %s: list of names. */
			return new WP_Error( 'cordwp_bad_only', sprintf( __( 'Not part of this change: %s. Use post field names (like title) or row ids from the change details.', 'cordwp' ), implode( ', ', $unknown ) ), array( 'status' => 400 ) );
		}
		if ( ! $plan ) {
			return new WP_Error( 'cordwp_nothing_selected', __( 'Nothing in this change matches what you asked to undo.', 'cordwp' ), array( 'status' => 400 ) );
		}
		return $plan;
	}

	/**
	 * What undo will do with one row, for people and agents.
	 *
	 * @param array<string, mixed> $step Plan step.
	 * @return array<string, mixed>
	 */
	private static function describe( array $step ): array {
		if ( $step['remove'] ) {
			$action = 'post' === $step['type'] ? 'move created post to trash' : 'remove added value';
		} elseif ( null !== $step['fields'] ) {
			$action = 'restore ' . implode( ', ', $step['fields'] );
		} else {
			$action = 'restore previous value';
		}
		return array(
			'row'    => $step['row_key'],
			'object' => $step['type'],
			'id'     => (int) $step['row']['object_id'],
			'key'    => (string) $step['row']['object_key'],
			'label'  => (string) $step['row']['label'],
			'action' => $action,
		);
	}

	/* ============================================================ helpers */

	/**
	 * Per-field before/after for post snapshots (only fields that differ).
	 *
	 * @param array<string, mixed>|null $before Snapshot or null (created).
	 * @param array<string, mixed>|null $after  Snapshot or null.
	 * @return array<string, array{before: mixed, after: mixed}>
	 */
	private static function field_diff( ?array $before, ?array $after ): array {
		$out = array();
		foreach ( JournalTypes::POST_FIELDS as $field ) {
			$b = null === $before ? null : ( $before[ $field ] ?? null );
			$a = null === $after ? null : ( $after[ $field ] ?? null );
			if ( $a !== $b ) {
				$out[ $field ] = array(
					'before' => $b,
					'after'  => $a,
				);
			}
		}
		return $out;
	}

	/**
	 * @param string[] $labels Labels.
	 * @param int      $count  Object count.
	 */
	private static function summary( array $labels, int $count ): string {
		$shown = array_slice( $labels, 0, 2 );
		$text  = implode( ', ', $shown );
		if ( $count > count( $shown ) ) {
			/* translators: %d: number of other objects. */
			$text .= ' ' . sprintf( _n( 'and %d more', 'and %d more', $count - count( $shown ), 'cordwp' ), $count - count( $shown ) );
		}
		return $text;
	}

	/** Site-time date (Y-m-d or Y-m-d H:i:s) to a GMT bound for created_at. */
	private static function gmt_bound( string $date, bool $end ): string {
		$date = trim( $date );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$date .= $end ? ' 23:59:59' : ' 00:00:00';
		}
		return get_gmt_from_date( $date );
	}

	/** MySQL GMT datetime to ISO 8601 with Z, or null. */
	private static function iso( ?string $mysql ): ?string {
		if ( null === $mysql || '' === $mysql || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}
		return str_replace( ' ', 'T', $mysql ) . 'Z';
	}

	/** Display name, or '' for unknown users. */
	private static function user_name( int $user_id ): string {
		if ( ! $user_id ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user ? (string) $user->display_name : '';
	}
}
