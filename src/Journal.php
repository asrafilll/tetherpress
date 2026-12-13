<?php
/**
 * Change journal: stores the state of every object before an agent changes it,
 * so any change set can be undone with one call.
 *
 * Abilities call Journal::start() once, then record the "before" state of each
 * object right before writing it. Undo restores objects in reverse order.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

use WP_Error;

final class Journal {

	/** Post fields we snapshot and restore. */
	public const POST_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent', 'menu_order' );

	public static function start(): string {
		return wp_generate_uuid4();
	}

	public static function record_post( string $set, string $ability, int $post_id, bool $created = false ): void {
		$before = null;
		if ( ! $created ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return;
			}
			$before = array();
			foreach ( self::POST_FIELDS as $field ) {
				$before[ $field ] = $post->{$field};
			}
		}
		self::insert( $set, $ability, 'post', $post_id, '', ! $created, $before );
	}

	public static function record_meta( string $set, string $ability, string $meta_type, int $object_id, string $key ): void {
		global $wpdb;
		$table  = _get_meta_table( $meta_type );
		$column = sanitize_key( $meta_type . '_id' );
		if ( ! $table ) {
			return;
		}
		// Raw stored strings, so restore writes back exactly what was there.
		$raw = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s ORDER BY meta_id", $object_id, $key ) ); // phpcs:ignore WordPress.DB
		self::insert( $set, $ability, 'meta:' . $meta_type, $object_id, $key, ! empty( $raw ), $raw );
	}

	public static function record_option( string $set, string $ability, string $name ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A ); // phpcs:ignore WordPress.DB
		self::insert( $set, $ability, 'option', 0, $name, null !== $row, $row );
	}

	/**
	 * @param mixed $before
	 */
	private static function insert( string $set, string $ability, string $type, int $id, string $key, bool $existed, $before ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Install::table( 'changes' ),
			array(
				'change_set'   => $set,
				'ability'      => $ability,
				'user_id'      => get_current_user_id(),
				'object_type'  => $type,
				'object_id'    => $id,
				'object_key'   => $key,
				'existed'      => $existed ? 1 : 0,
				'before_value' => null === $before ? null : wp_json_encode( $before ),
				'created_at'   => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Recent change sets, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $limit = 20, int $user_id = 0 ): array {
		global $wpdb;
		$table = Install::table( 'changes' );
		$where = $user_id ? $wpdb->prepare( 'WHERE user_id = %d', $user_id ) : '';
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT change_set, ability, user_id, MIN(created_at) AS created_at, MAX(undone_at) AS undone_at, COUNT(*) AS objects,
				GROUP_CONCAT(DISTINCT CONCAT(object_type, ':', object_id, IF(object_key = '', '', CONCAT(':', object_key))) SEPARATOR ', ') AS touched
				FROM {$table} {$where} GROUP BY change_set, ability, user_id ORDER BY MAX(id) DESC LIMIT %d", // phpcs:ignore WordPress.DB
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $r ): array => array(
				'change_id'  => $r['change_set'],
				'ability'    => $r['ability'],
				'user_id'    => (int) $r['user_id'],
				'created_at' => $r['created_at'] . 'Z',
				'undone'     => null !== $r['undone_at'],
				'objects'    => (int) $r['objects'],
				'touched'    => $r['touched'],
			),
			$rows ? $rows : array()
		);
	}

	/**
	 * Undo one change set.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function undo( string $set, bool $dry_run ) {
		global $wpdb;
		$table = Install::table( 'changes' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE change_set = %s ORDER BY id DESC", $set ), ARRAY_A ); // phpcs:ignore WordPress.DB

		if ( ! $rows ) {
			return new WP_Error( 'tetherpress_unknown_change', __( 'No change with that id.', 'tetherpress' ) );
		}
		if ( null !== $rows[0]['undone_at'] ) {
			return new WP_Error( 'tetherpress_already_undone', __( 'That change was already undone.', 'tetherpress' ) );
		}
		if ( (int) $rows[0]['user_id'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'Only an administrator can undo another user\'s changes.', 'tetherpress' ) );
		}

		$plan = array();
		foreach ( $rows as $row ) {
			$check = self::can_restore( $row );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$plan[] = self::describe( $row );
		}

		if ( $dry_run ) {
			return array(
				'dry_run'   => true,
				'change_id' => $set,
				'will_undo' => $plan,
			);
		}

		foreach ( $rows as $row ) {
			$restored = self::restore( $row );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
		}

		$wpdb->update( $table, array( 'undone_at' => current_time( 'mysql', true ) ), array( 'change_set' => $set ) ); // phpcs:ignore WordPress.DB

		return array(
			'dry_run'   => false,
			'change_id' => $set,
			'undone'    => $plan,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return true|WP_Error
	 */
	private static function can_restore( array $row ) {
		$type = (string) $row['object_type'];
		$id   = (int) $row['object_id'];
		if ( 'post' === $type || 'meta:post' === $type ) {
			if ( ! get_post( $id ) ) {
				/* translators: %d: post id. */
				return new WP_Error( 'tetherpress_missing_post', sprintf( __( 'Post %d no longer exists, so this change cannot be undone.', 'tetherpress' ), $id ) );
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				/* translators: %d: post id. */
				return new WP_Error( 'tetherpress_forbidden', sprintf( __( 'You cannot edit post %d.', 'tetherpress' ), $id ) );
			}
		} elseif ( 'option' === $type && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'Only an administrator can undo option changes.', 'tetherpress' ) );
		}
		return true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function describe( array $row ): array {
		$type   = (string) $row['object_type'];
		$action = $row['existed'] ? 'restore previous value' : ( 'post' === $type ? 'move created post to trash' : 'remove added value' );
		return array(
			'object' => $type,
			'id'     => (int) $row['object_id'],
			'key'    => (string) $row['object_key'],
			'action' => $action,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return true|WP_Error
	 */
	private static function restore( array $row ) {
		$type   = (string) $row['object_type'];
		$id     = (int) $row['object_id'];
		$key    = (string) $row['object_key'];
		$before = null === $row['before_value'] ? null : json_decode( (string) $row['before_value'], true );

		if ( 'post' === $type ) {
			if ( ! $row['existed'] ) {
				return wp_trash_post( $id ) ? true : new WP_Error( 'tetherpress_restore_failed', __( 'Could not trash the created post.', 'tetherpress' ) );
			}
			$data       = array_intersect_key( (array) $before, array_flip( self::POST_FIELDS ) );
			$data['ID'] = $id;
			$result     = wp_update_post( wp_slash( $data ), true );
			return is_wp_error( $result ) ? $result : true;
		}

		if ( str_starts_with( $type, 'meta:' ) ) {
			$meta_type = substr( $type, 5 );
			delete_metadata( $meta_type, $id, $key );
			foreach ( (array) $before as $raw ) {
				add_metadata( $meta_type, $id, $key, wp_slash( maybe_unserialize( (string) $raw ) ) );
			}
			return true;
		}

		if ( 'option' === $type ) {
			if ( ! $row['existed'] ) {
				delete_option( $key );
				return true;
			}
			$autoload = in_array( $before['autoload'] ?? 'yes', array( 'yes', 'on', 'auto-on', 'auto' ), true );
			update_option( $key, maybe_unserialize( (string) ( $before['option_value'] ?? '' ) ), $autoload );
			return true;
		}

		/* translators: %s: object type. */
		return new WP_Error( 'tetherpress_unknown_type', sprintf( __( 'Cannot undo objects of type %s.', 'tetherpress' ), $type ) );
	}
}
