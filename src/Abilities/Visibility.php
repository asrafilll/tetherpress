<?php
/**
 * Which posts a user may see in lists.
 *
 * WP_Query's `perm => readable` only limits private posts. Drafts, pending and
 * scheduled posts of other people would still show up for a Contributor or an
 * Author. Lists here add one more condition: posts in a non-public status are
 * only listed when they are the user's own, or when the user can edit other
 * people's posts of that type (drafts, pending, scheduled) or read their
 * private posts (private). Every item is checked with `read_post` as well.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Abilities;

use WP_Post_Type;
use WP_Query;

/**
 * Status and author limits for list queries.
 */
final class Visibility {

	/**
	 * Extra WHERE for a posts query of one type, or '' when the user may see every status.
	 */
	public static function where( WP_Post_Type $type ): string {
		global $wpdb;
		$others_drafts  = current_user_can( $type->cap->edit_others_posts );
		$others_private = current_user_can( $type->cap->read_private_posts );
		if ( $others_drafts && $others_private ) {
			return '';
		}
		$visible = array_values( get_post_stati( array( 'public' => true ) ) );
		if ( $others_drafts ) {
			$visible = array_merge( $visible, array_values( get_post_stati( array( 'protected' => true ) ) ) );
		}
		if ( $others_private ) {
			$visible = array_merge( $visible, array_values( get_post_stati( array( 'private' => true ) ) ) );
		}
		$visible      = array_values( array_unique( array_map( 'strval', $visible ) ) );
		$placeholders = implode( ', ', array_fill( 0, count( $visible ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per status; the table name comes from $wpdb.
		return (string) $wpdb->prepare( " AND ( {$wpdb->posts}.post_status IN ( {$placeholders} ) OR {$wpdb->posts}.post_author = %d )", array_merge( $visible, array( get_current_user_id() ) ) );
	}

	/**
	 * Runs a callback while every posts query for this type is limited to what the user may see.
	 *
	 * @param WP_Post_Type $type Post type of the query.
	 * @param callable     $run  Runs the query and returns its result.
	 * @return mixed What $run returns.
	 */
	public static function scoped( WP_Post_Type $type, callable $run ) {
		$where = self::where( $type );
		if ( '' === $where ) {
			return $run();
		}
		$filter = static function ( $sql, $query ) use ( $where, $type ) {
			if ( ! is_string( $sql ) || ! $query instanceof WP_Query ) {
				return $sql;
			}
			$post_type = $query->get( 'post_type' );
			$types     = is_array( $post_type ) ? $post_type : array( $post_type );
			return in_array( $type->name, $types, true ) ? $sql . $where : $sql;
		};
		add_filter( 'posts_where', $filter, 10, 2 );
		try {
			return $run();
		} finally {
			remove_filter( 'posts_where', $filter, 10 );
		}
	}

	/** Whether the current user may read a post (published, their own, or allowed by their role). */
	public static function can_read( int $post_id ): bool {
		return $post_id > 0 && current_user_can( 'read_post', $post_id );
	}
}
