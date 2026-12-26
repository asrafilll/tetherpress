<?php
/**
 * Built-in journal types: post, meta:<type>, option, term.
 *
 * Each type is an adapter like the ones other code registers with
 * Journal::register_type(). Snapshots read the database directly, so they hold
 * exactly the stored bytes, not filtered or cached values. Restores go through
 * the WordPress API first (so hooks run), then fall back to a direct write when
 * a filter changed the value, so undo always puts back the exact bytes.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP;

use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshots must read and write raw rows, bypassing caches and filters.

/**
 * Adapter factories for the built-in types.
 */
final class JournalTypes {

	/** Post fields that undo restores. */
	public const POST_FIELDS = array(
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_name',
		'post_parent',
		'menu_order',
		'post_date',
		'post_date_gmt',
		'post_author',
		'post_password',
		'comment_status',
		'ping_status',
	);

	/** Snapshot-only post fields: shown and used to tell who changed what, never restored. */
	public const POST_INFO_FIELDS = array( 'post_type', 'post_modified', 'post_modified_gmt' );

	/** Fields a filter may rewrite on save; restore writes them directly when that happens. */
	private const POST_RAW_FIX_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_date', 'post_date_gmt', 'post_password', 'menu_order', 'comment_status', 'ping_status' );

	/** Meta that wp_trash_post() adds. */
	public const TRASH_META = array( '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_wp_trash_meta_comments_status' );

	/**
	 * The built-in adapter for a type, or null.
	 *
	 * @return array<string, callable>|null
	 */
	public static function adapter( string $type ): ?array {
		if ( 'post' === $type ) {
			return self::post();
		}
		if ( 'option' === $type ) {
			return self::option();
		}
		if ( 'term' === $type ) {
			return self::term();
		}
		if ( str_starts_with( $type, 'meta:' ) ) {
			$meta_type = substr( $type, 5 );
			return _get_meta_table( $meta_type ) ? self::meta( $meta_type ) : null;
		}
		return null;
	}

	/* ------------------------------------------------------------------ posts */

	/** @return array<string, callable> */
	private static function post(): array {
		return array(
			'current'   => array( self::class, 'post_current' ),
			'restore'   => array( self::class, 'post_restore' ),
			'remove'    => array( self::class, 'post_remove' ),
			'removed'   => static function ( string $key ): bool {
				$row = self::post_current( $key );
				return null === $row || 'trash' === $row['post_status'];
			},
			'label'     => array( self::class, 'post_label' ),
			'normalize' => static function ( $value ) {
				return is_array( $value ) ? array_intersect_key( $value, array_flip( self::POST_FIELDS ) ) : $value;
			},
			'can'       => array( self::class, 'post_can' ),
			'flush'     => static function ( string $key ): void {
				clean_post_cache( (int) $key );
			},
			'related'   => static function ( string $key, string $action ): array {
				$keys = 'remove' === $action ? array_merge( self::TRASH_META, array( '_wp_old_slug' ) ) : array( '_wp_old_slug' );
				return array_map( static fn( string $k ): array => array( 'meta:post', $key . ':' . $k ), $keys );
			},
		);
	}

	/**
	 * Whether the current user may undo a change to a post. Undo never lets anyone do what
	 * they could not do directly: putting back a published, scheduled or private status
	 * needs the type's publish right, and handing the post back to another author needs
	 * the right to edit other people's posts.
	 *
	 * @param string        $key    Post id.
	 * @param string        $action restore or remove.
	 * @param mixed         $state  State the undo would restore.
	 * @param string[]|null $fields Only these fields are restored (partial undo), or null for all.
	 * @return true|WP_Error
	 */
	public static function post_can( string $key, string $action, $state = null, ?array $fields = null ) {
		$id   = (int) $key;
		$post = get_post( $id );
		if ( ! $post ) {
			if ( 'remove' === $action ) {
				return true;
			}
			/* translators: %d: post id. */
			return new WP_Error( 'cordwp_missing_post', sprintf( __( 'Post %d no longer exists, so this change cannot be undone.', 'cordwp' ), $id ) );
		}
		$cap = 'remove' === $action ? 'delete_post' : 'edit_post';
		if ( ! current_user_can( $cap, $id ) ) {
			/* translators: %d: post id. */
			return new WP_Error( 'cordwp_forbidden', sprintf( __( 'You cannot change post %d. Ask an administrator to do it.', 'cordwp' ), $id ), array( 'status' => 403 ) );
		}
		if ( 'restore' !== $action || ! is_array( $state ) ) {
			return true;
		}
		$type     = get_post_type_object( $post->post_type );
		$restores = static fn( string $field ): bool => array_key_exists( $field, $state ) && ( null === $fields || in_array( $field, $fields, true ) );

		$status = (string) ( $state['post_status'] ?? '' );
		if ( $restores( 'post_status' ) && $status !== $post->post_status && in_array( $status, array( 'publish', 'future', 'private' ), true ) ) {
			if ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) {
				return new WP_Error(
					'cordwp_forbidden',
					sprintf(
						/* translators: 1: post title, 2: status like publish or private. */
						__( 'Undo would set “%1$s” back to %2$s, and you cannot publish this content type. Ask an editor to undo it, or pass only=[...] with the fields to undo except status.', 'cordwp' ),
						wp_strip_all_tags( (string) $post->post_title ),
						$status
					),
					array( 'status' => 403 )
				);
			}
		}

		$author = (int) ( $state['post_author'] ?? 0 );
		if ( $restores( 'post_author' ) && $author !== (int) $post->post_author && get_current_user_id() !== $author ) {
			if ( ! $type || ! current_user_can( $type->cap->edit_others_posts ) ) {
				return new WP_Error(
					'cordwp_forbidden',
					/* translators: %s: post title. */
					sprintf( __( 'Undo would give “%s” back to another author, and you cannot edit other people\'s posts. Ask an editor to undo it.', 'cordwp' ), wp_strip_all_tags( (string) $post->post_title ) ),
					array( 'status' => 403 )
				);
			}
		}
		return true;
	}

	/**
	 * Raw post row: restorable fields plus info fields, or null.
	 *
	 * @return array<string, string>|null
	 */
	public static function post_current( string $key ): ?array {
		global $wpdb;
		$columns = array_merge( self::POST_FIELDS, self::POST_INFO_FIELDS );
		$fields  = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %i placeholder per column of a class constant.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$fields} FROM {$wpdb->posts} WHERE ID = %d", array_merge( $columns, array( (int) $key ) ) ), ARRAY_A );
		return is_array( $row ) ? array_map( 'strval', $row ) : null;
	}

	/**
	 * Puts back the stored post fields.
	 *
	 * @param string $key    Post id.
	 * @param mixed  $before Snapshot from post_current().
	 * @return true|WP_Error
	 */
	public static function post_restore( string $key, $before ) {
		global $wpdb;
		$id = (int) $key;
		if ( ! is_array( $before ) ) {
			return new WP_Error( 'cordwp_restore_failed', __( 'The saved post state is unreadable.', 'cordwp' ) );
		}
		$current = self::post_current( $key );
		if ( null === $current ) {
			/* translators: %d: post id. */
			return new WP_Error( 'cordwp_missing_post', sprintf( __( 'Post %d no longer exists, so this change cannot be undone.', 'cordwp' ), $id ) );
		}

		$target = array_intersect_key( $before, array_flip( self::POST_FIELDS ) );
		if ( array_intersect_key( $current, $target ) === $target ) {
			return true;
		}

		// Restore exactly what was there, even when the person undoing lacks unfiltered_html.
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			$data              = $target;
			$data['ID']        = $id;
			$data['edit_date'] = true;
			$result            = wp_update_post( wp_slash( $data ), true );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Filters on save (content_save_pre, title_save_pre, date handling) may have rewritten
		// text or dates. Write those back directly. Status, slug, parent and author are not
		// forced: if WordPress refused them (slug taken, parent loop), the verify step reports it.
		$after = self::post_current( $key );
		$fix   = array();
		foreach ( self::POST_RAW_FIX_FIELDS as $field ) {
			if ( isset( $target[ $field ], $after[ $field ] ) && $after[ $field ] !== $target[ $field ] ) {
				$fix[ $field ] = $target[ $field ];
			}
		}
		if ( $fix ) {
			if ( false === $wpdb->update( $wpdb->posts, $fix, array( 'ID' => $id ) ) ) {
				return new WP_Error( 'cordwp_restore_failed', __( 'Could not write the post back.', 'cordwp' ) );
			}
			clean_post_cache( $id );
		}
		return true;
	}

	/**
	 * Moves a post to the trash. Never deletes. Already trashed or gone counts as done.
	 *
	 * @return true|WP_Error
	 */
	public static function post_remove( string $key ) {
		$id = (int) $key;
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post || 'trash' === $post->post_status ) {
			return true;
		}
		if ( EMPTY_TRASH_DAYS ) {
			return wp_trash_post( $id ) ? true : new WP_Error( 'cordwp_restore_failed', __( 'Could not move the post to the trash.', 'cordwp' ) );
		}
		// Trash is turned off on this site, and wp_trash_post() would delete for good. Mark it trashed instead.
		add_post_meta( $id, '_wp_trash_meta_status', $post->post_status );
		add_post_meta( $id, '_wp_trash_meta_time', time() );
		$result = wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'trash',
			),
			true
		);
		return is_wp_error( $result ) ? $result : true;
	}

	/** Human label like: Page “About us”. */
	public static function post_label( string $key ): string {
		$post = get_post( (int) $key );
		if ( ! $post ) {
			/* translators: %d: post id. */
			return sprintf( __( 'Post #%d', 'cordwp' ), (int) $key );
		}
		$type  = get_post_type_object( $post->post_type );
		$name  = $type ? (string) $type->labels->singular_name : $post->post_type;
		$title = '' !== $post->post_title ? wp_html_excerpt( $post->post_title, 80, '…' ) : __( '(no title)', 'cordwp' );
		/* translators: 1: content type, like Page. 2: title. */
		return sprintf( __( '%1$s “%2$s”', 'cordwp' ), $name, $title );
	}

	/* ------------------------------------------------------------------- meta */

	/** @return array<string, callable> */
	private static function meta( string $meta_type ): array {
		return array(
			'current' => static fn( string $key ) => self::meta_current( $meta_type, $key ),
			'restore' => static fn( string $key, $before ) => self::meta_restore( $meta_type, $key, is_array( $before ) ? $before : array() ),
			'remove'  => static fn( string $key ) => self::meta_restore( $meta_type, $key, array() ),
			'label'   => static function ( string $key ) use ( $meta_type ): string {
				list( $id, $meta_key ) = self::split_meta_key( $key );
				$owner                 = 'post' === $meta_type ? self::post_label( (string) $id ) : ucfirst( $meta_type ) . ' #' . $id;
				/* translators: 1: custom field name. 2: object it belongs to. */
				return sprintf( __( 'Field “%1$s” on %2$s', 'cordwp' ), $meta_key, $owner );
			},
			'can'     => static function ( string $key ) use ( $meta_type ) {
				list( $id ) = self::split_meta_key( $key );
				$caps       = array(
					'post'    => 'edit_post',
					'user'    => 'edit_user',
					'term'    => 'edit_term',
					'comment' => 'edit_comment',
				);
				if ( 'post' === $meta_type && ! get_post( $id ) ) {
					/* translators: %d: post id. */
					return new WP_Error( 'cordwp_missing_post', sprintf( __( 'Post %d no longer exists, so this change cannot be undone.', 'cordwp' ), $id ) );
				}
				$ok = isset( $caps[ $meta_type ] ) ? current_user_can( $caps[ $meta_type ], $id ) : current_user_can( 'manage_options' );
				// Registered custom fields are written with an edit_post_meta check (update-post), so
				// their undo honours the field's own rule too (register_meta auth callbacks): undo
				// cannot write a field the user could not write directly.
				list( , $meta_key ) = self::split_meta_key( $key );
				if ( $ok && 'post' === $meta_type && '' !== $meta_key && ( registered_meta_key_exists( 'post', $meta_key, (string) get_post_type( $id ) ) || registered_meta_key_exists( 'post', $meta_key ) ) ) {
					$ok = current_user_can( 'edit_post_meta', $id, $meta_key );
				}
				return $ok ? true : new WP_Error( 'cordwp_forbidden', __( 'You cannot change this field. Ask an administrator to do it.', 'cordwp' ) );
			},
			'flush'   => static function ( string $key ) use ( $meta_type ): void {
				list( $id ) = self::split_meta_key( $key );
				wp_cache_delete( $id, $meta_type . '_meta' );
			},
		);
	}

	/**
	 * Splits "123:meta_key".
	 *
	 * @return array{0: int, 1: string}
	 */
	public static function split_meta_key( string $key ): array {
		$parts = explode( ':', $key, 2 );
		return array( (int) $parts[0], $parts[1] ?? '' );
	}

	/**
	 * Raw stored values for one key, oldest first, or null when there are none.
	 *
	 * @return string[]|null
	 */
	public static function meta_current( string $meta_type, string $key ): ?array {
		global $wpdb;
		list( $id, $meta_key ) = self::split_meta_key( $key );
		$table                 = _get_meta_table( $meta_type );
		if ( ! $table ) {
			return null;
		}
		$column = sanitize_key( $meta_type . '_id' );
		$id_col = 'user' === $meta_type ? 'umeta_id' : 'meta_id';
		$values = $wpdb->get_col(
			$wpdb->prepare( 'SELECT meta_value FROM %i WHERE %i = %d AND meta_key = %s ORDER BY %i', $table, $column, $id, $meta_key, $id_col )
		);
		return $values ? array_map( 'strval', $values ) : null;
	}

	/**
	 * Makes the stored values for one key exactly $raw_values (empty array = none).
	 *
	 * @param string   $meta_type  Meta type.
	 * @param string   $key        "id:meta_key".
	 * @param string[] $raw_values Raw stored strings.
	 * @return true|WP_Error
	 */
	public static function meta_restore( string $meta_type, string $key, array $raw_values ) {
		$raw_values            = array_values( array_map( 'strval', $raw_values ) );
		list( $id, $meta_key ) = self::split_meta_key( $key );

		if ( ( self::meta_current( $meta_type, $key ) ?? array() ) === $raw_values ) {
			return true;
		}

		// API first so other plugins hear about the change.
		delete_metadata( $meta_type, $id, $meta_key );
		foreach ( $raw_values as $raw ) {
			$value = maybe_unserialize( $raw );
			if ( maybe_serialize( $value ) === $raw ) {
				add_metadata( $meta_type, $id, $meta_key, wp_slash( $value ) );
			}
		}

		if ( ( self::meta_current( $meta_type, $key ) ?? array() ) !== $raw_values ) {
			return self::meta_write_raw( $meta_type, $id, $meta_key, $raw_values );
		}
		return true;
	}

	/**
	 * Replaces the rows for one key with exact raw strings.
	 *
	 * @param string   $meta_type  Meta type.
	 * @param int      $id         Object id.
	 * @param string   $meta_key   Meta key.
	 * @param string[] $raw_values Raw strings.
	 * @return true|WP_Error
	 */
	private static function meta_write_raw( string $meta_type, int $id, string $meta_key, array $raw_values ) {
		global $wpdb;
		$table  = (string) _get_meta_table( $meta_type );
		$column = sanitize_key( $meta_type . '_id' );
		$failed = false === $wpdb->delete(
			$table,
			array(
				$column    => $id,
				'meta_key' => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One object's rows.
			)
		);
		foreach ( $raw_values as $raw ) {
			$failed = $failed || false === $wpdb->insert(
				$table,
				array(
					$column      => $id,
					'meta_key'   => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Insert.
					'meta_value' => $raw, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Insert.
				)
			);
		}
		wp_cache_delete( $id, $meta_type . '_meta' );
		return $failed ? new WP_Error( 'cordwp_restore_failed', __( 'Could not write a custom field back.', 'cordwp' ) ) : true;
	}

	/* ---------------------------------------------------------------- options */

	/** @return array<string, callable> */
	private static function option(): array {
		return array(
			'current' => array( self::class, 'option_current' ),
			'restore' => array( self::class, 'option_restore' ),
			'remove'  => static function ( string $name ) {
				delete_option( $name );
				if ( null !== self::option_current( $name ) ) {
					global $wpdb;
					$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
					self::option_flush( $name );
				}
				return null === self::option_current( $name ) ? true : new WP_Error( 'cordwp_restore_failed', __( 'Could not remove the setting.', 'cordwp' ) );
			},
			/* translators: %s: option name. */
			'label'   => static fn( string $name ): string => sprintf( __( 'Setting “%s”', 'cordwp' ), $name ),
			'can'     => static fn() => current_user_can( 'manage_options' ) ? true : new WP_Error( 'cordwp_forbidden', __( 'Only an administrator can undo setting changes. Ask one to undo it.', 'cordwp' ) ),
			'flush'   => array( self::class, 'option_flush' ),
		);
	}

	/**
	 * Raw option row, or null.
	 *
	 * @return array{value: string, autoload: string}|null
	 */
	public static function option_current( string $name ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'value'    => (string) $row['option_value'],
			'autoload' => (string) $row['autoload'],
		);
	}

	/**
	 * Puts back an option's raw value and autoload flag.
	 *
	 * @param string $name   Option name.
	 * @param mixed  $before Snapshot from option_current().
	 * @return true|WP_Error
	 */
	public static function option_restore( string $name, $before ) {
		global $wpdb;
		if ( ! is_array( $before ) || ! isset( $before['value'] ) ) {
			return new WP_Error( 'cordwp_restore_failed', __( 'The saved setting is unreadable.', 'cordwp' ) );
		}
		$raw      = (string) $before['value'];
		$autoload = (string) ( $before['autoload'] ?? 'auto' );
		$current  = self::option_current( $name );
		$wanted   = array(
			'value'    => $raw,
			'autoload' => $autoload,
		);
		if ( $wanted === $current ) {
			return true;
		}

		$flag  = in_array( $autoload, array( 'yes', 'on', 'auto-on' ), true ) ? true : ( in_array( $autoload, array( 'no', 'off', 'auto-off' ), true ) ? false : null );
		$value = maybe_unserialize( $raw );
		if ( null === $current ) {
			add_option( $name, $value, '', $flag );
		} else {
			update_option( $name, $value, $flag );
		}

		$now = self::option_current( $name );
		if ( null === $now || $now['value'] !== $raw || $now['autoload'] !== $autoload ) {
			$data = array(
				'option_value' => $raw,
				'autoload'     => $autoload,
			);
			$ok   = null === $now
				? $wpdb->insert( $wpdb->options, $data + array( 'option_name' => $name ) )
				: $wpdb->update( $wpdb->options, $data, array( 'option_name' => $name ) );
			self::option_flush( $name );
			if ( false === $ok ) {
				return new WP_Error( 'cordwp_restore_failed', __( 'Could not write the setting back.', 'cordwp' ) );
			}
		}
		return true;
	}

	/** Clears every cache that can hold an option. */
	public static function option_flush( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/* ------------------------------------------------------------------ terms */

	/** @return array<string, callable> */
	private static function term(): array {
		return array(
			'current'   => array( self::class, 'term_current' ),
			'restore'   => array( self::class, 'term_restore' ),
			'remove'    => static function ( string $key ) {
				$term = self::term_current( $key );
				if ( null === $term ) {
					return true;
				}
				$result = wp_delete_term( (int) $key, $term['taxonomy'] );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return true === $result ? true : new WP_Error( 'cordwp_restore_failed', __( 'Could not delete the term (it may be the default category).', 'cordwp' ) );
			},
			'label'     => static function ( string $key ): string {
				$term = self::term_current( $key );
				if ( null === $term ) {
					/* translators: %d: term id. */
					return sprintf( __( 'Term #%d', 'cordwp' ), (int) $key );
				}
				$tax = get_taxonomy( $term['taxonomy'] );
				/* translators: 1: taxonomy, like Category. 2: term name. */
				return sprintf( __( '%1$s “%2$s”', 'cordwp' ), $tax ? (string) $tax->labels->singular_name : $term['taxonomy'], $term['name'] );
			},
			'normalize' => static function ( $value ) {
				if ( is_array( $value ) ) {
					unset( $value['object_ids'], $value['term_taxonomy_id'] );
				}
				return $value;
			},
			'can'       => static function ( string $key, string $action, $state = null ) {
				$term = self::term_current( $key );
				if ( null === $term ) {
					if ( 'remove' === $action ) {
						return true;
					}
					$tax = is_array( $state ) ? get_taxonomy( (string) ( $state['taxonomy'] ?? '' ) ) : false;
					$ok  = $tax && current_user_can( $tax->cap->manage_terms );
				} else {
					$ok = current_user_can( 'remove' === $action ? 'delete_term' : 'edit_term', (int) $key );
				}
				return $ok ? true : new WP_Error( 'cordwp_forbidden', __( 'You cannot change this term. Ask an administrator to do it.', 'cordwp' ) );
			},
			'flush'     => static function ( string $key ): void {
				clean_term_cache( (int) $key );
			},
		);
	}

	/**
	 * Raw term row with its taxonomy row and linked object ids, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function term_current( string $key ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent
				FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_id = %d",
				(int) $key
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row               = array_map( 'strval', $row );
		$row['object_ids'] = array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d ORDER BY object_id", (int) $row['term_taxonomy_id'] ) ) );
		return $row;
	}

	/**
	 * Puts back a term's name, slug, group, description and parent. Re-creates it with the same id if it was deleted.
	 *
	 * @param string $key    Term id.
	 * @param mixed  $before Snapshot from term_current().
	 * @return true|WP_Error
	 */
	public static function term_restore( string $key, $before ) {
		global $wpdb;
		$id = (int) $key;
		if ( ! is_array( $before ) || ! isset( $before['taxonomy'], $before['name'] ) ) {
			return new WP_Error( 'cordwp_restore_failed', __( 'The saved term is unreadable.', 'cordwp' ) );
		}
		$current = self::term_current( $key );

		if ( null === $current ) {
			return self::term_recreate( $id, $before );
		}

		$result = wp_update_term(
			$id,
			$current['taxonomy'],
			wp_slash(
				array(
					'name'        => $before['name'],
					'slug'        => $before['slug'],
					'description' => $before['description'],
					'parent'      => (int) $before['parent'],
				)
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$now = (array) self::term_current( $key );
		if ( ( $now['name'] ?? null ) !== $before['name'] || ( $now['term_group'] ?? null ) !== $before['term_group'] ) {
			$wpdb->update(
				$wpdb->terms,
				array(
					'name'       => $before['name'],
					'term_group' => $before['term_group'],
				),
				array( 'term_id' => $id )
			);
		}
		if ( ( $now['description'] ?? null ) !== $before['description'] ) {
			$wpdb->update( $wpdb->term_taxonomy, array( 'description' => $before['description'] ), array( 'term_id' => $id ) );
		}
		clean_term_cache( $id, $current['taxonomy'] );
		return true;
	}

	/**
	 * Re-inserts a deleted term with its old id and links.
	 *
	 * @param int                  $id     Term id.
	 * @param array<string, mixed> $before Snapshot.
	 * @return true|WP_Error
	 */
	private static function term_recreate( int $id, array $before ) {
		global $wpdb;
		$ok       = $wpdb->insert(
			$wpdb->terms,
			array(
				'term_id'    => $id,
				'name'       => $before['name'],
				'slug'       => $before['slug'],
				'term_group' => (int) $before['term_group'],
			)
		);
		$tt       = array(
			'term_id'     => $id,
			'taxonomy'    => $before['taxonomy'],
			'description' => $before['description'],
			'parent'      => (int) $before['parent'],
			'count'       => 0,
		);
		$tt_taken = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", (int) ( $before['term_taxonomy_id'] ?? 0 ) ) );
		if ( ! $tt_taken && ! empty( $before['term_taxonomy_id'] ) ) {
			$tt['term_taxonomy_id'] = (int) $before['term_taxonomy_id'];
		}
		$ok = $ok && $wpdb->insert( $wpdb->term_taxonomy, $tt );
		if ( ! $ok ) {
			return new WP_Error( 'cordwp_restore_failed', __( 'Could not re-create the term.', 'cordwp' ) );
		}
		$tt_id = (int) ( $tt['term_taxonomy_id'] ?? $wpdb->insert_id );
		foreach ( (array) ( $before['object_ids'] ?? array() ) as $object_id ) {
			$wpdb->insert(
				$wpdb->term_relationships,
				array(
					'object_id'        => (int) $object_id,
					'term_taxonomy_id' => $tt_id,
				)
			);
		}
		wp_update_term_count_now( array( $tt_id ), (string) $before['taxonomy'] );
		clean_term_cache( $id, (string) $before['taxonomy'] );
		return true;
	}
}
