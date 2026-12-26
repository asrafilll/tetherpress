<?php
/**
 * Journal types for core objects beyond posts, meta, options and terms:
 *
 * - post_terms  "post_id:taxonomy" => sorted term ids linked to a post in one taxonomy.
 * - comment     comment id         => raw comment row (content, author, status, parent…).
 *
 * They are registered through Journal::register_type(), the same way any other
 * plugin adds a type, so undo, redo and conflict detection work unchanged.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP;

use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshots read raw rows, bypassing caches and filters.

/**
 * Registers the adapters.
 */
final class CoreTypes {

	/** Comment fields that undo restores. */
	public const COMMENT_FIELDS = array(
		'comment_post_ID',
		'comment_author',
		'comment_author_email',
		'comment_author_url',
		'comment_content',
		'comment_approved',
		'comment_parent',
		'comment_type',
		'comment_date',
		'comment_date_gmt',
		'user_id',
	);

	/** Meta that wp_trash_comment() and wp_spam_comment() add. */
	public const COMMENT_TRASH_META = array( '_wp_trash_meta_status', '_wp_trash_meta_time' );

	/** Registers every type once. */
	public static function register(): void {
		$types = array(
			'post_terms' => self::post_terms(),
			'comment'    => self::comment(),
		);
		foreach ( $types as $type => $adapter ) {
			if ( ! Journal::has_type( $type ) ) {
				Journal::register_type( $type, $adapter );
			}
		}
	}

	/* ------------------------------------------------------------- post_terms */

	/** @return array<string, callable> */
	private static function post_terms(): array {
		return array(
			'current' => array( self::class, 'post_terms_current' ),
			'restore' => static function ( string $key, $before ) {
				list( $post_id, $taxonomy ) = self::split( $key );
				if ( ! get_post( $post_id ) || ! taxonomy_exists( $taxonomy ) ) {
					/* translators: %d: post id. */
					return new WP_Error( 'cordwp_restore_failed', sprintf( __( 'Post %d or its taxonomy no longer exists.', 'cordwp' ), $post_id ) );
				}
				$ids    = array_map( 'intval', is_array( $before ) ? $before : array() );
				$result = wp_set_object_terms( $post_id, $ids, $taxonomy, false );
				return is_wp_error( $result ) ? $result : true;
			},
			'remove'  => static function ( string $key ) {
				list( $post_id, $taxonomy ) = self::split( $key );
				$result                     = wp_set_object_terms( $post_id, array(), $taxonomy, false );
				return is_wp_error( $result ) ? $result : true;
			},
			'label'   => static function ( string $key ): string {
				list( $post_id, $taxonomy ) = self::split( $key );
				$tax                        = get_taxonomy( $taxonomy );
				/* translators: 1: taxonomy name, like Categories. 2: post label. */
				return sprintf( __( '%1$s of %2$s', 'cordwp' ), $tax ? (string) $tax->labels->name : $taxonomy, JournalTypes::post_label( (string) $post_id ) );
			},
			'can'     => static function ( string $key ) {
				list( $post_id, $taxonomy ) = self::split( $key );
				$tax                        = get_taxonomy( $taxonomy );
				$ok                         = $tax && current_user_can( 'edit_post', $post_id ) && current_user_can( $tax->cap->assign_terms );
				return $ok ? true : new WP_Error( 'cordwp_forbidden', __( 'You cannot change the terms of this post. Ask an administrator to do it.', 'cordwp' ) );
			},
			'flush'   => static function ( string $key ): void {
				list( $post_id, $taxonomy ) = self::split( $key );
				wp_cache_delete( $post_id, $taxonomy . '_relationships' );
				clean_post_cache( $post_id );
			},
		);
	}

	/**
	 * Term ids linked to a post in one taxonomy, sorted, as strings. Null when the post is gone.
	 *
	 * @return string[]|null
	 */
	public static function post_terms_current( string $key ): ?array {
		global $wpdb;
		list( $post_id, $taxonomy ) = self::split( $key );
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ) ) {
			return null;
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tt.term_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id",
				$post_id,
				$taxonomy
			)
		);
		return array_map( 'strval', $ids );
	}

	/**
	 * Splits "123:taxonomy".
	 *
	 * @return array{0: int, 1: string}
	 */
	private static function split( string $key ): array {
		$parts = explode( ':', $key, 2 );
		return array( (int) $parts[0], $parts[1] ?? '' );
	}

	/* ---------------------------------------------------------------- comment */

	/** @return array<string, callable> */
	private static function comment(): array {
		return array(
			'current' => array( self::class, 'comment_current' ),
			'restore' => array( self::class, 'comment_restore' ),
			'remove'  => array( self::class, 'comment_trash' ),
			'removed' => static function ( string $key ): bool {
				$row = self::comment_current( $key );
				return null === $row || 'trash' === $row['comment_approved'];
			},
			'label'   => static function ( string $key ): string {
				$row = self::comment_current( $key );
				if ( null === $row ) {
					/* translators: %d: comment id. */
					return sprintf( __( 'Comment #%d', 'cordwp' ), (int) $key );
				}
				$author = '' !== $row['comment_author'] ? $row['comment_author'] : __( 'Anonymous', 'cordwp' );
				/* translators: 1: comment author. 2: post label. */
				return sprintf( __( 'Comment by %1$s on %2$s', 'cordwp' ), wp_html_excerpt( $author, 60, '…' ), JournalTypes::post_label( $row['comment_post_ID'] ) );
			},
			'can'     => static function ( string $key, string $action, $state = null ) {
				$current = self::comment_current( $key );
				if ( null === $current ) {
					if ( 'remove' === $action ) {
						return true;
					}
					/* translators: %d: comment id. */
					return new WP_Error( 'cordwp_missing_comment', sprintf( __( 'Comment %d no longer exists, so this change cannot be undone.', 'cordwp' ), (int) $key ) );
				}
				if ( ! current_user_can( 'edit_comment', (int) $key ) ) {
					return new WP_Error( 'cordwp_forbidden', __( 'You cannot change this comment. Ask an administrator to do it.', 'cordwp' ) );
				}
				// Undo never moves a comment to a post the user cannot edit.
				$post_id = is_array( $state ) ? (int) ( $state['comment_post_ID'] ?? 0 ) : 0;
				if ( 'restore' === $action && $post_id && (int) $current['comment_post_ID'] !== $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
					return new WP_Error( 'cordwp_forbidden', __( 'Undo would move this comment back to a post you cannot edit. Ask an administrator to do it.', 'cordwp' ) );
				}
				return true;
			},
			'flush'   => static function ( string $key ): void {
				clean_comment_cache( (int) $key );
			},
			'related' => static function ( string $key, string $action ): array {
				unset( $action );
				return array_map( static fn( string $k ): array => array( 'meta:comment', $key . ':' . $k ), self::COMMENT_TRASH_META );
			},
		);
	}

	/**
	 * Raw comment row, or null.
	 *
	 * @return array<string, string>|null
	 */
	public static function comment_current( string $key ): ?array {
		global $wpdb;
		$fields = implode( ', ', array_fill( 0, count( self::COMMENT_FIELDS ), '%i' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %i placeholder per column of a class constant.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$fields} FROM {$wpdb->comments} WHERE comment_ID = %d", array_merge( self::COMMENT_FIELDS, array( (int) $key ) ) ), ARRAY_A );
		return is_array( $row ) ? array_map( 'strval', $row ) : null;
	}

	/**
	 * Puts back a comment's stored fields.
	 *
	 * @param string $key    Comment id.
	 * @param mixed  $before Snapshot from comment_current().
	 * @return true|WP_Error
	 */
	public static function comment_restore( string $key, $before ) {
		global $wpdb;
		$id = (int) $key;
		if ( ! is_array( $before ) ) {
			return new WP_Error( 'cordwp_restore_failed', __( 'The saved comment is unreadable.', 'cordwp' ) );
		}
		$current = self::comment_current( $key );
		if ( null === $current ) {
			/* translators: %d: comment id. */
			return new WP_Error( 'cordwp_missing_comment', sprintf( __( 'Comment %d no longer exists, so this change cannot be undone.', 'cordwp' ), $id ) );
		}
		$target = array_intersect_key( $before, array_flip( self::COMMENT_FIELDS ) );
		if ( array_intersect_key( $current, $target ) === $target ) {
			return true;
		}

		// API first so other plugins hear about it; then write back what filters changed.
		$data               = $target;
		$data['comment_ID'] = $id;
		$result             = wp_update_comment( wp_slash( $data ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$after = (array) self::comment_current( $key );
		$fix   = array();
		foreach ( $target as $field => $value ) {
			if ( ( $after[ $field ] ?? null ) !== $value ) {
				$fix[ $field ] = $value;
			}
		}
		if ( $fix ) {
			if ( false === $wpdb->update( $wpdb->comments, $fix, array( 'comment_ID' => $id ) ) ) {
				return new WP_Error( 'cordwp_restore_failed', __( 'Could not write the comment back.', 'cordwp' ) );
			}
			clean_comment_cache( $id );
		}
		wp_update_comment_count_now( (int) $target['comment_post_ID'] );
		if ( (int) $current['comment_post_ID'] !== (int) $target['comment_post_ID'] ) {
			wp_update_comment_count_now( (int) $current['comment_post_ID'] );
		}
		return true;
	}

	/**
	 * Moves a comment to the trash. Never deletes, also when the site turned trash off.
	 *
	 * @return true|WP_Error
	 */
	public static function comment_trash( string $key ) {
		$id  = (int) $key;
		$row = self::comment_current( $key );
		if ( null === $row || 'trash' === $row['comment_approved'] ) {
			return true;
		}
		if ( EMPTY_TRASH_DAYS ) {
			return wp_trash_comment( $id ) ? true : new WP_Error( 'cordwp_write_failed', __( 'Could not move the comment to the trash.', 'cordwp' ) );
		}
		// wp_trash_comment() would delete for good here. Mark it trashed instead.
		add_comment_meta( $id, '_wp_trash_meta_status', $row['comment_approved'] );
		add_comment_meta( $id, '_wp_trash_meta_time', time() );
		$done = wp_set_comment_status( $id, 'trash', true );
		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Installed plugins.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}
}
