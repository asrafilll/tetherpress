<?php
/**
 * Journal types for core objects beyond posts, meta, options and terms:
 *
 * - post_terms  "post_id:taxonomy" => sorted term ids linked to a post in one taxonomy.
 * - comment     comment id         => raw comment row (content, author, status, parent…).
 * - plugin      plugin file        => 'active' | 'inactive' (null when not installed).
 * - theme       'active'           => stylesheet of the active theme.
 *
 * They are registered through Journal::register_type(), the same way any other
 * plugin adds a type, so undo, redo and conflict detection work unchanged.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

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
			'plugin'     => self::plugin(),
			'theme'      => self::theme(),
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
					return new WP_Error( 'tetherpress_restore_failed', sprintf( __( 'Post %d or its taxonomy no longer exists.', 'tetherpress' ), $post_id ) );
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
				return sprintf( __( '%1$s of %2$s', 'tetherpress' ), $tax ? (string) $tax->labels->name : $taxonomy, JournalTypes::post_label( (string) $post_id ) );
			},
			'can'     => static function ( string $key ) {
				list( $post_id, $taxonomy ) = self::split( $key );
				$tax                        = get_taxonomy( $taxonomy );
				$ok                         = $tax && current_user_can( 'edit_post', $post_id ) && current_user_can( $tax->cap->assign_terms );
				return $ok ? true : new WP_Error( 'tetherpress_forbidden', __( 'You cannot change the terms of this post. Ask an administrator to do it.', 'tetherpress' ) );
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
					return sprintf( __( 'Comment #%d', 'tetherpress' ), (int) $key );
				}
				$author = '' !== $row['comment_author'] ? $row['comment_author'] : __( 'Anonymous', 'tetherpress' );
				/* translators: 1: comment author. 2: post label. */
				return sprintf( __( 'Comment by %1$s on %2$s', 'tetherpress' ), wp_html_excerpt( $author, 60, '…' ), JournalTypes::post_label( $row['comment_post_ID'] ) );
			},
			'can'     => static function ( string $key, string $action ) {
				if ( null === self::comment_current( $key ) ) {
					if ( 'remove' === $action ) {
						return true;
					}
					/* translators: %d: comment id. */
					return new WP_Error( 'tetherpress_missing_comment', sprintf( __( 'Comment %d no longer exists, so this change cannot be undone.', 'tetherpress' ), (int) $key ) );
				}
				return current_user_can( 'edit_comment', (int) $key ) ? true : new WP_Error( 'tetherpress_forbidden', __( 'You cannot change this comment. Ask an administrator to do it.', 'tetherpress' ) );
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
			return new WP_Error( 'tetherpress_restore_failed', __( 'The saved comment is unreadable.', 'tetherpress' ) );
		}
		$current = self::comment_current( $key );
		if ( null === $current ) {
			/* translators: %d: comment id. */
			return new WP_Error( 'tetherpress_missing_comment', sprintf( __( 'Comment %d no longer exists, so this change cannot be undone.', 'tetherpress' ), $id ) );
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
				return new WP_Error( 'tetherpress_restore_failed', __( 'Could not write the comment back.', 'tetherpress' ) );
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
			return wp_trash_comment( $id ) ? true : new WP_Error( 'tetherpress_write_failed', __( 'Could not move the comment to the trash.', 'tetherpress' ) );
		}
		// wp_trash_comment() would delete for good here. Mark it trashed instead.
		add_comment_meta( $id, '_wp_trash_meta_status', $row['comment_approved'] );
		add_comment_meta( $id, '_wp_trash_meta_time', time() );
		$done = wp_set_comment_status( $id, 'trash', true );
		return is_wp_error( $done ) ? $done : true;
	}

	/* ----------------------------------------------------------------- plugin */

	/** @return array<string, callable> */
	private static function plugin(): array {
		return array(
			'current' => array( self::class, 'plugin_current' ),
			'restore' => static function ( string $file, $before ) {
				return self::set_plugin_state( $file, 'active' === $before );
			},
			'remove'  => static fn( string $file ) => self::set_plugin_state( $file, false ),
			'label'   => static function ( string $file ): string {
				$plugins = self::plugins();
				$name    = isset( $plugins[ $file ] ) ? (string) $plugins[ $file ]['Name'] : $file;
				/* translators: %s: plugin name. */
				return sprintf( __( 'Plugin “%s”', 'tetherpress' ), $name );
			},
			'can'     => static function ( string $file ) {
				return current_user_can( 'activate_plugin', $file ) ? true : new WP_Error( 'tetherpress_forbidden', __( 'You cannot turn plugins on or off. Ask an administrator to do it.', 'tetherpress' ) );
			},
			'flush'   => static function (): void {
				JournalTypes::option_flush( 'active_plugins' );
			},
		);
	}

	/** 'active', 'inactive', or null when the plugin is not installed. */
	public static function plugin_current( string $file ): ?string {
		if ( ! isset( self::plugins()[ $file ] ) ) {
			return null;
		}
		return in_array( $file, (array) get_option( 'active_plugins', array() ), true ) ? 'active' : 'inactive';
	}

	/**
	 * Turns a plugin on or off with the WordPress API (hooks run).
	 *
	 * @return true|WP_Error
	 */
	public static function set_plugin_state( string $file, bool $active ) {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( self::is_self( $file ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'TetherPress cannot turn itself off.', 'tetherpress' ) );
		}
		if ( null === self::plugin_current( $file ) ) {
			/* translators: %s: plugin file. */
			return new WP_Error( 'tetherpress_missing_plugin', sprintf( __( 'Plugin %s is not installed.', 'tetherpress' ), $file ) );
		}
		if ( $active ) {
			$result = activate_plugin( $file, '', false, false );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} else {
			deactivate_plugins( $file, false, false );
		}
		JournalTypes::option_flush( 'active_plugins' );
		$now = self::plugin_current( $file );
		return ( $active ? 'active' : 'inactive' ) === $now ? true : new WP_Error( 'tetherpress_write_failed', __( 'WordPress did not change the plugin state. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ) );
	}

	/** Whether a plugin file is TetherPress itself. */
	public static function is_self( string $file ): bool {
		return defined( 'TETHERPRESS_FILE' ) && plugin_basename( TETHERPRESS_FILE ) === $file;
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

	/* ------------------------------------------------------------------ theme */

	/** @return array<string, callable> */
	private static function theme(): array {
		return array(
			'current' => static function (): ?string {
				$row = JournalTypes::option_current( 'stylesheet' );
				return null === $row ? null : $row['value'];
			},
			'restore' => static function ( string $key, $before ) {
				unset( $key );
				return self::switch_theme( (string) $before );
			},
			'remove'  => static fn() => new WP_Error( 'tetherpress_restore_failed', __( 'The active theme cannot be removed.', 'tetherpress' ) ),
			'label'   => static fn(): string => __( 'Active theme', 'tetherpress' ),
			'can'     => static fn() => current_user_can( 'switch_themes' ) ? true : new WP_Error( 'tetherpress_forbidden', __( 'You cannot switch themes. Ask an administrator to do it.', 'tetherpress' ) ),
			'flush'   => static function (): void {
				foreach ( array( 'stylesheet', 'template', 'current_theme' ) as $name ) {
					JournalTypes::option_flush( $name );
				}
			},
		);
	}

	/**
	 * Switches to an installed theme with the WordPress API.
	 *
	 * @return true|WP_Error
	 */
	public static function switch_theme( string $stylesheet ) {
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() || $theme->errors() ) {
			/* translators: %s: theme folder. */
			return new WP_Error( 'tetherpress_missing_theme', sprintf( __( 'Theme %s is not installed or is broken.', 'tetherpress' ), $stylesheet ) );
		}
		switch_theme( $theme->get_stylesheet() );
		foreach ( array( 'stylesheet', 'template', 'current_theme' ) as $name ) {
			JournalTypes::option_flush( $name );
		}
		return get_option( 'stylesheet' ) === $theme->get_stylesheet() ? true : new WP_Error( 'tetherpress_write_failed', __( 'WordPress did not switch the theme. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ) );
	}
}
