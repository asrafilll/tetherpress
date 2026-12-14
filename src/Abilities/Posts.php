<?php
/**
 * Posts of any content type: list, get, create, update. Writes go through Journal::write().
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use TetherPress\JournalTypes;
use WP_Error;
use WP_Post;
use WP_Post_Type;

/**
 * Post abilities.
 */
final class Posts {

	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/** Types with an admin screen that are not ordinary content. */
	private const INTERNAL_TYPES = array( 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face' );

	/** Input field => post field. */
	private const FIELDS = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'status'  => 'post_status',
		'slug'    => 'post_name',
		'parent'  => 'post_parent',
	);

	/** Registers the abilities. */
	public static function register(): void {
		$date = array(
			'type'        => 'string',
			'description' => 'Publish date in site time, ISO 8601 (e.g. 2026-12-20T09:00). Required for status future.',
		);

		Registry::add(
			'tetherpress/list-posts',
			__( 'List posts', 'tetherpress' ),
			__( 'List posts, pages or other content, newest first. Returns ids for tetherpress/get-post.', 'tetherpress' ),
			Registry::schema(
				array(
					'post_type' => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'status'    => array(
						'type'    => 'string',
						'enum'    => array_merge( self::STATUSES, array( 'any' ) ),
						'default' => 'any',
					),
					'search'    => array( 'type' => 'string' ),
					'per_page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 50,
						'default' => 20,
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		Registry::add(
			'tetherpress/get-post',
			__( 'Get post', 'tetherpress' ),
			__( 'Get one post with its raw content (block markup) and public custom fields.', 'tetherpress' ),
			Registry::schema(
				array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array( 'id' )
			),
			array( self::class, 'get' ),
			static fn( $input = array() ): bool => Shape::can_post( 'edit_post', $input ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		Registry::add(
			'tetherpress/create-post',
			__( 'Create post', 'tetherpress' ),
			__( 'Create a post, page or other content. Saved as a draft unless status says otherwise. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'post_type'      => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'title'          => array( 'type' => 'string' ),
					'content'        => array(
						'type'        => 'string',
						'description' => 'Block markup or plain HTML.',
					),
					'excerpt'        => array( 'type' => 'string' ),
					'status'         => array(
						'type'    => 'string',
						'enum'    => self::STATUSES,
						'default' => 'draft',
					),
					'slug'           => array( 'type' => 'string' ),
					'parent'         => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'date'           => $date,
					'featured_image' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Media id of the featured image; 0 removes it.',
					),
					'meta'           => array(
						'type'        => 'object',
						'description' => 'Registered custom fields (shown in the REST API) to set: key => value; null deletes.',
					),
					'dry_run'        => Registry::dry_run_property(),
				),
				array( 'title' )
			),
			array( self::class, 'create' ),
			static function ( $input = array() ): bool {
				$type = get_post_type_object( (string) ( $input['post_type'] ?? 'post' ) );
				return $type && current_user_can( $type->cap->create_posts );
			},
			array()
		);

		Registry::add(
			'tetherpress/update-post',
			__( 'Update post', 'tetherpress' ),
			__( 'Change fields of a post. Only fields you pass change. Returns a before/after diff and a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'             => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'title'          => array( 'type' => 'string' ),
					'content'        => array( 'type' => 'string' ),
					'excerpt'        => array( 'type' => 'string' ),
					'status'         => array(
						'type' => 'string',
						'enum' => self::STATUSES,
					),
					'slug'           => array( 'type' => 'string' ),
					'parent'         => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'date'           => $date,
					'featured_image' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Media id of the featured image; 0 removes it.',
					),
					'meta'           => array(
						'type'        => 'object',
						'description' => 'Registered custom fields (shown in the REST API) to set: key => value; null deletes.',
					),
					'dry_run'        => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'update' ),
			static fn( $input = array() ): bool => Shape::can_post( 'edit_post', $input ),
			array( 'idempotent' => true )
		);

		Registry::add(
			'tetherpress/delete-post',
			__( 'Delete post', 'tetherpress' ),
			__( 'Move a post, page or other content to the trash (never deleted for good). Returns a change_id; tetherpress/undo restores it with its comments.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'      => Shape::id( 'Post id.' ),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'delete' ),
			static fn( $input = array() ): bool => Shape::can_post( 'delete_post', $input ),
			array( 'destructive' => true ),
			Shape::write_out(
				array(
					'id'       => array( 'type' => 'integer' ),
					'title'    => array( 'type' => 'string' ),
					'status'   => array( 'type' => 'string' ),
					'comments' => array( 'type' => 'integer' ),
				),
				array( 'id' )
			)
		);
	}

	/**
	 * Content types agents may work with: types with an admin screen, minus internal ones.
	 * Filter with `tetherpress_post_types` (array of type names).
	 *
	 * @param bool $only_editable Only types the current user can edit.
	 * @return array<string, WP_Post_Type>
	 */
	public static function post_types( bool $only_editable = true ): array {
		$names = array_values( array_diff( get_post_types( array( 'show_ui' => true ) ), self::INTERNAL_TYPES ) );
		$names = (array) apply_filters( 'tetherpress_post_types', $names );
		$out   = array();
		foreach ( $names as $name ) {
			$type = get_post_type_object( (string) $name );
			if ( ! $type || ! $type->show_ui ) {
				continue;
			}
			if ( $only_editable && ! current_user_can( $type->cap->edit_posts ) ) {
				continue;
			}
			$out[ $type->name ] = $type;
		}
		return $out;
	}

	/** The type object when agents may use it, else null. */
	private static function allowed_type( string $name ): ?WP_Post_Type {
		$types = self::post_types( false );
		return $types[ $name ] ?? null;
	}

	private static function bad_type(): WP_Error {
		return new WP_Error( 'tetherpress_bad_type', __( 'Unknown or internal content type. tetherpress/site-info lists the types you can use.', 'tetherpress' ), array( 'status' => 400 ) );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list( array $input = array() ) {
		$type = self::allowed_type( (string) ( $input['post_type'] ?? 'post' ) );
		if ( ! $type ) {
			return self::bad_type();
		}
		if ( ! current_user_can( $type->cap->edit_posts ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'You cannot edit this content type. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ), array( 'status' => 403 ) );
		}

		// 'any' would skip the readable check for private posts, so list the statuses.
		$status = (string) ( $input['status'] ?? 'any' );
		$query  = new \WP_Query(
			array(
				'post_type'      => $type->name,
				'post_status'    => 'any' === $status ? self::STATUSES : $status,
				'perm'           => 'readable',
				's'              => (string) ( $input['search'] ?? '' ),
				'posts_per_page' => (int) ( $input['per_page'] ?? 20 ),
				'paged'          => (int) ( $input['page'] ?? 1 ),
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => false,
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = self::summary( $post ) + array( 'can_edit' => current_user_can( 'edit_post', $post->ID ) );
			}
		}
		return array(
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'items' => $items,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( array $input ) {
		$post = get_post( (int) $input['id'] );
		if ( ! $post ) {
			return Shape::no_post();
		}
		if ( ! self::allowed_type( $post->post_type ) ) {
			return self::bad_type();
		}

		$meta = array();
		foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
			if ( is_protected_meta( (string) $key, 'post' ) ) {
				continue;
			}
			$values       = (array) $values;
			$meta[ $key ] = count( $values ) === 1 ? maybe_unserialize( $values[0] ) : array_map( 'maybe_unserialize', $values );
		}

		return self::summary( $post ) + array(
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'parent'  => (int) $post->post_parent,
			'meta'    => $meta,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( array $input ) {
		$prepared = self::prepare_create( $input );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		list( $data, $asked ) = $prepared;
		$extras               = self::prepare_extras( (string) $data['post_type'], $input, 0 );
		if ( is_wp_error( $extras ) ) {
			return $extras;
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'will_create' => self::clip_all( $asked ) + self::extras_preview( $extras ),
			);
		}

		return Journal::write(
			'tetherpress/create-post',
			static function ( ChangeSet $cs ) use ( $data, $asked, $extras ) {
				$id = wp_insert_post( wp_slash( $data ), true );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				if ( ! $id ) {
					return new WP_Error( 'tetherpress_write_failed', __( 'WordPress did not create the post. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ) );
				}
				$cs->post_created( (int) $id );
				$done = self::write_extras( $cs, (int) $id, $extras );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				return array( 'dry_run' => false ) + self::saved( (int) $id, $asked ) + self::saved_extras( (int) $id, $extras );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$post = get_post( (int) $input['id'] );
		if ( ! $post ) {
			return Shape::no_post();
		}
		$prepared = self::prepare_update( $post, $input );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		list( $data, $diff, $asked ) = $prepared;
		$extras                      = self::prepare_extras( $post->post_type, $input, $post->ID );
		if ( is_wp_error( $extras ) ) {
			return $extras;
		}
		$diff += $extras['diff'];

		if ( ! $data && ! $extras['diff'] ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $post->ID,
				'changed' => array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			);
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $post->ID,
				'changed' => $diff,
			);
		}

		$id = $post->ID;
		return Journal::write(
			'tetherpress/update-post',
			static function ( ChangeSet $cs ) use ( $id, $data, $diff, $asked, $extras ) {
				$done = self::write_extras( $cs, $id, $extras );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				if ( $data ) {
					// Related object first: a slug change on a published post adds _wp_old_slug.
					$cs->meta_before( 'post', $id, '_wp_old_slug' );
					$cs->post_before( $id );

					$result = wp_update_post( wp_slash( $data + array( 'ID' => $id ) ), true );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					if ( ! $result ) {
						return new WP_Error( 'tetherpress_write_failed', __( 'WordPress did not save the post. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ) );
					}
				}
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + self::saved( $id, $asked ) + self::saved_extras( $id, $extras );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete( array $input ) {
		global $wpdb;
		$post = get_post( (int) $input['id'] );
		if ( ! $post ) {
			return Shape::no_post();
		}
		if ( ! self::allowed_type( $post->post_type ) ) {
			return self::bad_type();
		}
		if ( 'trash' === $post->post_status ) {
			return new WP_Error( 'tetherpress_already_trashed', __( 'This post is already in the trash.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$id       = $post->ID;
		$comments = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d", $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Every comment of the post, whatever its status, like wp_trash_post_comments().
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'id'       => $id,
				'title'    => $post->post_title,
				'status'   => 'trash',
				'comments' => count( $comments ),
				'message'  => 'Will move this post to the trash.',
			);
		}
		return Journal::write(
			'tetherpress/delete-post',
			static function ( ChangeSet $cs ) use ( $id, $comments ) {
				// Trashing a post also hides its comments; record them so undo shows them again.
				foreach ( $comments as $comment_id ) {
					$cs->capture( 'comment', (string) $comment_id );
				}
				foreach ( array_merge( JournalTypes::TRASH_META, array( '_wp_old_slug' ) ) as $key ) {
					$cs->meta_before( 'post', $id, $key );
				}
				$cs->post_before( $id );
				$done = JournalTypes::post_remove( (string) $id );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				clean_post_cache( $id );
				$post = get_post( $id );
				return array(
					'dry_run'  => false,
					'id'       => $id,
					'title'    => $post ? $post->post_title : '',
					'status'   => $post ? $post->post_status : 'trash',
					'comments' => count( $comments ),
					'message'  => 'Moved to the trash.',
				);
			}
		);
	}

	/**
	 * Validates featured_image and meta. The dry run and the real write both use this.
	 *
	 * @param string               $post_type Post type.
	 * @param array<string, mixed> $input     Input.
	 * @param int                  $post_id   Existing post, or 0 for a new one.
	 * @return array{thumb: int|null, meta: array<string, mixed>, diff: array<string, mixed>}|WP_Error
	 */
	private static function prepare_extras( string $post_type, array $input, int $post_id ) {
		$out = array(
			'thumb' => null,
			'meta'  => array(),
			'diff'  => array(),
		);
		if ( array_key_exists( 'featured_image', $input ) ) {
			$new = (int) $input['featured_image'];
			if ( ! post_type_supports( $post_type, 'thumbnail' ) ) {
				return new WP_Error( 'tetherpress_no_thumbnail', __( 'This content type has no featured image (the theme or post type does not support it).', 'tetherpress' ), array( 'status' => 400 ) );
			}
			if ( $new && ! wp_attachment_is_image( $new ) ) {
				return new WP_Error( 'tetherpress_bad_image', __( 'featured_image must be the id of an image in the media library (tetherpress/list-media), or 0.', 'tetherpress' ), array( 'status' => 400 ) );
			}
			$old = $post_id ? (int) get_post_thumbnail_id( $post_id ) : 0;
			if ( $new !== $old ) {
				$out['thumb']                  = $new;
				$out['diff']['featured_image'] = array(
					'before' => $old,
					'after'  => $new,
				);
			}
		}
		if ( isset( $input['meta'] ) ) {
			$registered = get_registered_meta_keys( 'post', $post_type ) + get_registered_meta_keys( 'post', '' );
			$allowed    = array_keys( array_filter( $registered, static fn( $args ) => ! empty( $args['show_in_rest'] ) ) );
			foreach ( (array) $input['meta'] as $key => $value ) {
				$key = (string) $key;
				if ( ! in_array( $key, $allowed, true ) ) {
					/* translators: 1: field name, 2: list of fields. */
					return new WP_Error( 'tetherpress_bad_meta', sprintf( __( '%1$s is not a registered custom field for this content type. You can set: %2$s.', 'tetherpress' ), $key, $allowed ? implode( ', ', $allowed ) : __( 'none', 'tetherpress' ) ), array( 'status' => 400 ) );
				}
				if ( $post_id && ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
					/* translators: %s: field name. */
					return new WP_Error( 'tetherpress_forbidden', sprintf( __( 'You cannot change the field %s. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ), $key ), array( 'status' => 403 ) );
				}
				$args   = $registered[ $key ];
				$single = ! empty( $args['single'] );
				if ( null !== $value ) {
					$item   = array( 'type' => (string) ( $args['type'] ?? 'string' ) );
					$schema = $single ? $item : array(
						'type'  => 'array',
						'items' => $item,
					);
					if ( is_array( $args['show_in_rest'] ) && isset( $args['show_in_rest']['schema'] ) && is_array( $args['show_in_rest']['schema'] ) ) {
						$schema = array_merge( $schema, $args['show_in_rest']['schema'] );
					}
					$valid = rest_validate_value_from_schema( $value, $schema, $key );
					if ( is_wp_error( $valid ) ) {
						return new WP_Error( 'tetherpress_bad_meta', $valid->get_error_message(), array( 'status' => 400 ) );
					}
					$value = $single ? sanitize_meta( $key, $value, 'post', $post_type ) : array_map( static fn( $v ) => sanitize_meta( $key, $v, 'post', $post_type ), (array) $value );
				}
				$old = $post_id ? ( $single ? get_post_meta( $post_id, $key, true ) : get_post_meta( $post_id, $key, false ) ) : ( $single ? '' : array() );
				if ( null === $value ? ( $post_id && metadata_exists( 'post', $post_id, $key ) ) : $old !== $value ) {
					$out['meta'][ $key ]           = $value;
					$out['diff'][ 'meta.' . $key ] = array(
						'before' => $old,
						'after'  => $value,
					);
				}
			}//end foreach
		}//end if
		return $out;
	}

	/**
	 * Writes the featured image and meta inside a journaled write.
	 *
	 * @param ChangeSet                                                                      $cs     Change set.
	 * @param int                                                                            $id     Post id.
	 * @param array{thumb: int|null, meta: array<string, mixed>, diff: array<string, mixed>} $extras Prepared extras.
	 * @return true|WP_Error
	 */
	private static function write_extras( ChangeSet $cs, int $id, array $extras ) {
		if ( null !== $extras['thumb'] ) {
			$cs->meta_before( 'post', $id, '_thumbnail_id' );
			if ( $extras['thumb'] ) {
				set_post_thumbnail( $id, $extras['thumb'] );
			} else {
				delete_post_thumbnail( $id );
			}
		}
		foreach ( $extras['meta'] as $key => $value ) {
			if ( ! current_user_can( 'edit_post_meta', $id, $key ) ) {
				/* translators: %s: field name. */
				return new WP_Error( 'tetherpress_forbidden', sprintf( __( 'You cannot change the field %s. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ), $key ), array( 'status' => 403 ) );
			}
			$cs->meta_before( 'post', $id, $key );
			delete_post_meta( $id, $key );
			if ( null === $value ) {
				continue;
			}
			$registered = get_registered_meta_keys( 'post', (string) get_post_type( $id ) ) + get_registered_meta_keys( 'post', '' );
			$values     = empty( $registered[ $key ]['single'] ) ? (array) $value : array( $value );
			foreach ( $values as $one ) {
				add_post_meta( $id, $key, wp_slash( $one ) );
			}
		}
		return true;
	}

	/**
	 * Extras for a dry-run preview.
	 *
	 * @param array{thumb: int|null, meta: array<string, mixed>, diff: array<string, mixed>} $extras Prepared extras.
	 * @return array<string, mixed>
	 */
	private static function extras_preview( array $extras ): array {
		$out = array();
		if ( null !== $extras['thumb'] ) {
			$out['featured_image'] = $extras['thumb'];
		}
		if ( $extras['meta'] ) {
			$out['meta'] = $extras['meta'];
		}
		return $out;
	}

	/**
	 * Saved featured image and meta, read back.
	 *
	 * @param int                                                                            $id     Post id.
	 * @param array{thumb: int|null, meta: array<string, mixed>, diff: array<string, mixed>} $extras Prepared extras.
	 * @return array<string, mixed>
	 */
	private static function saved_extras( int $id, array $extras ): array {
		$out = array();
		if ( null !== $extras['thumb'] ) {
			$out['featured_image'] = (int) get_post_thumbnail_id( $id );
		}
		if ( $extras['meta'] ) {
			$registered  = get_registered_meta_keys( 'post', (string) get_post_type( $id ) ) + get_registered_meta_keys( 'post', '' );
			$out['meta'] = array();
			foreach ( array_keys( $extras['meta'] ) as $key ) {
				$out['meta'][ $key ] = empty( $registered[ $key ]['single'] ) ? get_post_meta( $id, $key, false ) : get_post_meta( $id, $key, true );
			}
		}
		return $out;
	}

	/**
	 * Validates a create call. The dry run and the real write both use this.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|WP_Error [post array, asked values].
	 */
	private static function prepare_create( array $input ) {
		$type = self::allowed_type( (string) ( $input['post_type'] ?? 'post' ) );
		if ( ! $type ) {
			return self::bad_type();
		}
		if ( ! current_user_can( $type->cap->create_posts ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'You cannot create this content type. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ), array( 'status' => 403 ) );
		}
		$status = (string) ( $input['status'] ?? 'draft' );
		$check  = self::check_status_cap( $type, $status );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$data  = array(
			'post_type'   => $type->name,
			'post_status' => $status,
		);
		$asked = array(
			'post_type' => $type->name,
			'status'    => $status,
		);
		foreach ( array( 'title', 'content', 'excerpt' ) as $in ) {
			if ( array_key_exists( $in, $input ) ) {
				$data[ self::FIELDS[ $in ] ] = (string) $input[ $in ];
				$asked[ $in ]                = (string) $input[ $in ];
			}
		}
		if ( '' === trim( ( $asked['title'] ?? '' ) . ( $asked['content'] ?? '' ) . ( $asked['excerpt'] ?? '' ) ) ) {
			return new WP_Error( 'tetherpress_empty', __( 'Give the post a title or some content.', 'tetherpress' ), array( 'status' => 400 ) );
		}

		if ( isset( $input['slug'] ) && '' !== (string) $input['slug'] ) {
			$slug = sanitize_title( (string) $input['slug'] );
			if ( '' === $slug ) {
				return new WP_Error( 'tetherpress_bad_slug', __( 'That slug has no usable characters.', 'tetherpress' ), array( 'status' => 400 ) );
			}
			$data['post_name'] = $slug;
			$asked['slug']     = $slug;
		}

		if ( ! empty( $input['parent'] ) ) {
			$parent = self::check_parent( (int) $input['parent'], 0 );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$data['post_parent'] = (int) $input['parent'];
			$asked['parent']     = (int) $input['parent'];
		}

		$date = null;
		if ( isset( $input['date'] ) && '' !== (string) $input['date'] ) {
			$date = self::parse_date( (string) $input['date'] );
			if ( is_wp_error( $date ) ) {
				return $date;
			}
			$data['post_date']     = $date['local'];
			$data['post_date_gmt'] = $date['gmt'];
			$asked['date']         = $date['local'];
		}
		if ( 'future' === $status && ( null === $date || $date['ts'] <= time() ) ) {
			return new WP_Error( 'tetherpress_bad_date', __( 'To schedule a post (status future), pass a date in the future.', 'tetherpress' ), array( 'status' => 400 ) );
		}

		return array( $data, $asked );
	}

	/**
	 * Validates an update call and builds the diff. The dry run and the real write both use this.
	 *
	 * @param WP_Post              $post  Post.
	 * @param array<string, mixed> $input Input.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}|WP_Error [changes, diff, asked].
	 */
	private static function prepare_update( WP_Post $post, array $input ) {
		$type = self::allowed_type( $post->post_type );
		if ( ! $type ) {
			return self::bad_type();
		}

		$data  = array();
		$diff  = array();
		$asked = array();
		foreach ( self::FIELDS as $in => $field ) {
			if ( ! array_key_exists( $in, $input ) ) {
				continue;
			}
			if ( 'parent' === $in ) {
				$new = (int) $input[ $in ];
				$old = (int) $post->post_parent;
				if ( $new && $new !== $old ) {
					$parent = self::check_parent( $new, $post->ID );
					if ( is_wp_error( $parent ) ) {
						return $parent;
					}
				}
			} elseif ( 'slug' === $in ) {
				$new = sanitize_title( (string) $input[ $in ] );
				$old = (string) $post->post_name;
				if ( '' === $new && '' !== trim( (string) $input[ $in ] ) ) {
					return new WP_Error( 'tetherpress_bad_slug', __( 'That slug has no usable characters.', 'tetherpress' ), array( 'status' => 400 ) );
				}
			} else {
				$new = (string) $input[ $in ];
				$old = (string) $post->{$field};
			}
			if ( $new === $old ) {
				continue;
			}
			$data[ $field ] = $new;
			$asked[ $in ]   = $new;
			$diff[ $in ]    = array(
				'before' => self::clip( $old ),
				'after'  => self::clip( $new ),
			);
		}//end foreach

		$date_ts = null;
		if ( isset( $input['date'] ) && '' !== (string) $input['date'] ) {
			$date = self::parse_date( (string) $input['date'] );
			if ( is_wp_error( $date ) ) {
				return $date;
			}
			$date_ts = $date['ts'];
			if ( $date['local'] !== $post->post_date ) {
				$data['post_date']     = $date['local'];
				$data['post_date_gmt'] = $date['gmt'];
				$data['edit_date']     = true;
				$asked['date']         = $date['local'];
				$diff['date']          = array(
					'before' => $post->post_date,
					'after'  => $date['local'],
				);
			}
		}

		if ( ! $data ) {
			return array( $data, $diff, $asked );
		}

		if ( isset( $data['post_status'] ) ) {
			$check = self::check_status_cap( $type, (string) $data['post_status'] );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}

		$title   = (string) ( $data['post_title'] ?? $post->post_title );
		$content = (string) ( $data['post_content'] ?? $post->post_content );
		$excerpt = (string) ( $data['post_excerpt'] ?? $post->post_excerpt );
		if ( '' === trim( $title . $content . $excerpt ) ) {
			return new WP_Error( 'tetherpress_empty', __( 'A post needs a title or some content.', 'tetherpress' ), array( 'status' => 400 ) );
		}

		$status = (string) ( $data['post_status'] ?? $post->post_status );
		if ( 'future' === $status ) {
			if ( null === $date_ts ) {
				$gmt     = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;
				$date_ts = (int) strtotime( $gmt . ' UTC' );
			}
			if ( $date_ts <= time() ) {
				return new WP_Error( 'tetherpress_bad_date', __( 'To schedule a post (status future), pass a date in the future.', 'tetherpress' ), array( 'status' => 400 ) );
			}
		}

		return array( $data, $diff, $asked );
	}

	/**
	 * Saved values read back after the write, plus what WordPress changed.
	 *
	 * @param int                  $id    Post id.
	 * @param array<string, mixed> $asked Values the caller asked for.
	 * @return array<string, mixed>
	 */
	private static function saved( int $id, array $asked ): array {
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post ) {
			return array( 'id' => $id );
		}

		$saved = array(
			'status'  => $post->post_status,
			'slug'    => $post->post_name,
			'date'    => $post->post_date,
			'parent'  => (int) $post->post_parent,
			'title'   => $post->post_title,
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
		);
		$why   = array(
			'status'  => 'future' === $post->post_status ? 'The date is in the future, so WordPress scheduled the post.' : 'WordPress chose a different status.',
			'slug'    => 'That slug was taken or not allowed, so WordPress changed it.',
			'date'    => 'WordPress set a different date.',
			'parent'  => 'WordPress refused that parent (it would create a loop).',
			'title'   => 'WordPress filtered the title when saving.',
			'content' => 'WordPress filtered the content when saving (for example, removed code your role may not add).',
			'excerpt' => 'WordPress filtered the excerpt when saving.',
		);

		$adjusted = array();
		foreach ( $saved as $field => $value ) {
			if ( array_key_exists( $field, $asked ) && (string) $asked[ $field ] !== (string) $value ) {
				$adjusted[] = array(
					'field' => $field,
					'asked' => self::clip( (string) $asked[ $field ] ),
					'saved' => self::clip( (string) $value ),
					'why'   => $why[ $field ],
				);
			}
		}

		$out = array(
			'id'       => $id,
			'status'   => $post->post_status,
			'slug'     => $post->post_name,
			'date'     => self::iso_date( $post ),
			'link'     => get_permalink( $post ),
			'edit_url' => get_edit_post_link( $id, 'raw' ),
		);
		if ( $adjusted ) {
			$out['adjusted'] = $adjusted;
		}
		return $out;
	}

	/**
	 * Parses an ISO 8601 date in site time (an explicit offset or Z wins).
	 *
	 * @return array{local: string, gmt: string, ts: int}|WP_Error
	 */
	private static function parse_date( string $value ) {
		$value = trim( $value );
		$error = new WP_Error( 'tetherpress_bad_date', __( 'Use an ISO 8601 date like 2026-12-20T09:00 (site time).', 'tetherpress' ), array( 'status' => 400 ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}(?:[Tt ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?)?(?:[Zz]|[+-]\d{2}:?\d{2})?$/', $value ) ) {
			return $error;
		}
		$tz = wp_timezone();
		$dt = date_create_immutable( $value, $tz );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== substr( $value, 0, 10 ) ) {
			return $error;
		}
		return array(
			'local' => $dt->setTimezone( $tz )->format( 'Y-m-d H:i:s' ),
			'gmt'   => $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			'ts'    => $dt->getTimestamp(),
		);
	}

	/**
	 * @return true|WP_Error
	 */
	private static function check_parent( int $parent_id, int $self_id ) {
		if ( $parent_id === $self_id ) {
			return new WP_Error( 'tetherpress_bad_parent', __( 'A post cannot be its own parent.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		if ( ! get_post( $parent_id ) ) {
			return new WP_Error( 'tetherpress_bad_parent', __( 'The parent post does not exist.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/** @return true|WP_Error */
	private static function check_status_cap( WP_Post_Type $type, string $status ) {
		if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'You cannot publish this content type. Save it as a draft or pending instead.', 'tetherpress' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/** @return array<string, mixed> */
	private static function summary( WP_Post $post ): array {
		return array(
			'id'       => $post->ID,
			'type'     => $post->post_type,
			'title'    => $post->post_title,
			'status'   => $post->post_status,
			'slug'     => $post->post_name,
			'date'     => self::iso_date( $post ),
			'modified' => $post->post_modified_gmt . 'Z',
			'link'     => get_permalink( $post ),
		);
	}

	/** Post date in site time with offset, ISO 8601. */
	private static function iso_date( WP_Post $post ): ?string {
		$date = get_post_datetime( $post );
		return $date ? $date->format( DATE_ATOM ) : null;
	}

	/**
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed>
	 */
	private static function clip_all( array $values ): array {
		return array_map( static fn( $v ) => is_string( $v ) ? self::clip( $v ) : $v, $values );
	}

	/** @param int|string $value Value. */
	private static function clip( $value ): string {
		$value = (string) $value;
		return mb_strlen( $value ) > 600 ? mb_substr( $value, 0, 600 ) . '…[' . mb_strlen( $value ) . ' chars]' : $value;
	}
}
