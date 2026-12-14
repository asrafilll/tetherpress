<?php
/**
 * Taxonomy terms (categories, tags, any public taxonomy): list, create, update, delete, assign to posts.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Error;
use WP_Taxonomy;
use WP_Term;

/**
 * Term abilities.
 */
final class Terms {

	/** Registers the abilities. */
	public static function register(): void {
		$term = Shape::out(
			array(
				'id'          => array( 'type' => 'integer' ),
				'taxonomy'    => array( 'type' => 'string' ),
				'name'        => array( 'type' => 'string' ),
				'slug'        => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'parent'      => array( 'type' => 'integer' ),
				'count'       => array( 'type' => 'integer' ),
				'link'        => array( 'type' => 'string' ),
			),
			array( 'id', 'taxonomy', 'name', 'slug' )
		);

		$taxonomy = array(
			'type'        => 'string',
			'default'     => 'category',
			'description' => 'Taxonomy name: category, post_tag, or any public taxonomy listed by tetherpress/list-terms errors.',
		);

		Registry::add(
			'tetherpress/list-terms',
			__( 'List terms', 'tetherpress' ),
			__( 'List categories, tags or terms of another public taxonomy, by name. Returns ids for tetherpress/assign-terms.', 'tetherpress' ),
			Registry::schema(
				array(
					'taxonomy' => $taxonomy,
					'search'   => array( 'type' => 'string' ),
					'parent'   => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Only direct children of this term (0 = top level).',
					),
					'per_page' => Shape::per_page( 100, 50 ),
					'page'     => Shape::page(),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'taxonomy'   => array( 'type' => 'string' ),
					'taxonomies' => Shape::list_of( array( 'type' => 'string' ) ),
					'total'      => array( 'type' => 'integer' ),
					'pages'      => array( 'type' => 'integer' ),
					'items'      => Shape::list_of( $term ),
				),
				array( 'taxonomy', 'total', 'pages', 'items' )
			)
		);

		Registry::add(
			'tetherpress/create-term',
			__( 'Create term', 'tetherpress' ),
			__( 'Create a category, tag or other term. Returns the new id and a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'taxonomy'    => $taxonomy,
					'name'        => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'slug'        => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
					'parent'      => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Parent term id (hierarchical taxonomies like category only).',
					),
					'dry_run'     => Registry::dry_run_property(),
				),
				array( 'name' )
			),
			array( self::class, 'create' ),
			static function ( $input = array() ): bool {
				$tax = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
				return $tax instanceof WP_Taxonomy && self::can_create( $tax );
			},
			array(),
			Shape::write_out( $term['properties'] + array( 'will_create' => array( 'type' => 'object' ) ) )
		);

		Registry::add(
			'tetherpress/update-term',
			__( 'Update term', 'tetherpress' ),
			__( 'Rename a term or change its slug, description or parent. Only fields you pass change. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'          => Shape::id( 'Term id.' ),
					'name'        => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'slug'        => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
					'parent'      => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'dry_run'     => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'update' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_term', (int) ( $input['id'] ?? 0 ) ),
			array( 'idempotent' => true ),
			Shape::write_out( $term['properties'] + array( 'changed' => array( 'type' => 'object' ) ), array( 'id' ) )
		);

		Registry::add(
			'tetherpress/delete-term',
			__( 'Delete term', 'tetherpress' ),
			__( 'Delete a term. Posts lose it (posts left without a category get the default one). tetherpress/undo re-creates it with the same id and links.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'      => Shape::id( 'Term id.' ),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'delete' ),
			static fn( $input = array() ): bool => current_user_can( 'delete_term', (int) ( $input['id'] ?? 0 ) ),
			array( 'destructive' => true ),
			Shape::write_out(
				array(
					'id'       => array( 'type' => 'integer' ),
					'taxonomy' => array( 'type' => 'string' ),
					'name'     => array( 'type' => 'string' ),
					'posts'    => array( 'type' => 'integer' ),
				),
				array( 'id' )
			)
		);

		Registry::add(
			'tetherpress/assign-terms',
			__( 'Assign terms', 'tetherpress' ),
			__( 'Add, replace or remove the categories, tags or other terms of a post. Terms are ids or names; missing names are created. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'post_id'  => Shape::id( 'Post id.' ),
					'taxonomy' => array(
						'type'    => 'string',
						'default' => 'category',
					),
					'terms'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => array( 'integer', 'string' ) ),
						'maxItems' => 100,
					),
					'mode'     => array(
						'type'        => 'string',
						'enum'        => array( 'add', 'replace', 'remove' ),
						'default'     => 'add',
						'description' => 'add keeps existing terms, replace sets exactly these, remove takes these off.',
					),
					'dry_run'  => Registry::dry_run_property(),
				),
				array( 'post_id', 'terms' )
			),
			array( self::class, 'assign' ),
			static function ( $input = array() ): bool {
				$tax = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
				return $tax instanceof WP_Taxonomy && current_user_can( 'edit_post', (int) ( $input['post_id'] ?? 0 ) ) && current_user_can( $tax->cap->assign_terms );
			},
			array( 'idempotent' => true ),
			Shape::write_out(
				array(
					'post_id'  => array( 'type' => 'integer' ),
					'taxonomy' => array( 'type' => 'string' ),
					'terms'    => Shape::list_of( $term ),
					'before'   => Shape::list_of( array( 'type' => 'integer' ) ),
					'created'  => Shape::list_of( array( 'type' => 'string' ) ),
				),
				array( 'post_id', 'taxonomy', 'terms' )
			)
		);
	}

	/**
	 * Taxonomies agents may use: public ones (minus post formats). Filter: `tetherpress_taxonomies`.
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		$names = array_values( array_diff( get_taxonomies( array( 'public' => true ) ), array( 'post_format' ) ) );
		return array_values( array_map( 'strval', (array) apply_filters( 'tetherpress_taxonomies', $names ) ) );
	}

	/** The taxonomy object when agents may use it. */
	private static function taxonomy( string $name ): ?WP_Taxonomy {
		if ( ! in_array( $name, self::taxonomies(), true ) ) {
			return null;
		}
		$tax = get_taxonomy( $name );
		return $tax instanceof WP_Taxonomy ? $tax : null;
	}

	private static function bad_taxonomy(): WP_Error {
		/* translators: %s: list of taxonomy names. */
		return Shape::bad( 'tetherpress_bad_taxonomy', sprintf( __( 'Unknown or private taxonomy. Use one of: %s.', 'tetherpress' ), implode( ', ', self::taxonomies() ) ) );
	}

	/** Same rule as the REST API: hierarchical taxonomies need edit_terms, others assign_terms. */
	private static function can_create( WP_Taxonomy $tax ): bool {
		return $tax->hierarchical ? current_user_can( $tax->cap->edit_terms ) : ( current_user_can( $tax->cap->edit_terms ) || current_user_can( $tax->cap->assign_terms ) );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list( array $input = array() ) {
		$tax = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
		if ( ! $tax ) {
			return self::bad_taxonomy();
		}
		$per_page = (int) ( $input['per_page'] ?? 50 );
		$page     = (int) ( $input['page'] ?? 1 );
		$args     = array(
			'taxonomy'   => $tax->name,
			'hide_empty' => false,
			'search'     => (string) ( $input['search'] ?? '' ),
			'orderby'    => 'name',
		);
		if ( isset( $input['parent'] ) ) {
			$args['parent'] = (int) $input['parent'];
		}
		$total = (int) wp_count_terms( $args );
		$terms = get_terms(
			$args + array(
				'number' => $per_page,
				'offset' => ( $page - 1 ) * $per_page,
			)
		);
		$items = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$items[] = self::item( $term );
			}
		}
		return array(
			'taxonomy'   => $tax->name,
			'taxonomies' => self::taxonomies(),
			'total'      => $total,
			'pages'      => (int) ceil( $total / $per_page ),
			'items'      => $items,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( array $input ) {
		$tax = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
		if ( ! $tax ) {
			return self::bad_taxonomy();
		}
		$name = trim( (string) $input['name'] );
		if ( '' === $name ) {
			return Shape::bad( 'tetherpress_empty', __( 'Give the term a name.', 'tetherpress' ) );
		}
		$args = array();
		if ( isset( $input['slug'] ) && '' !== trim( (string) $input['slug'] ) ) {
			$args['slug'] = sanitize_title( (string) $input['slug'] );
		}
		if ( isset( $input['description'] ) ) {
			$args['description'] = (string) $input['description'];
		}
		if ( ! empty( $input['parent'] ) ) {
			$check = self::check_parent( $tax, (int) $input['parent'], 0 );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$args['parent'] = (int) $input['parent'];
		}
		$exists = term_exists( $name, $tax->name, (int) ( $args['parent'] ?? 0 ) );
		if ( $exists ) {
			/* translators: %d: term id. */
			return new WP_Error( 'tetherpress_term_exists', sprintf( __( 'A term with this name already exists (id %d).', 'tetherpress' ), (int) ( is_array( $exists ) ? $exists['term_id'] : $exists ) ), array( 'status' => 409 ) );
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'will_create' => array(
					'taxonomy' => $tax->name,
					'name'     => $name,
				) + $args,
			);
		}

		return Journal::write(
			'tetherpress/create-term',
			static function ( ChangeSet $cs ) use ( $tax, $name, $args ) {
				$result = wp_insert_term( wp_slash( $name ), $tax->name, wp_slash( $args ) );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$id = (int) $result['term_id'];
				$cs->term_created( $id, $tax->name );
				$term = get_term( $id, $tax->name );
				return array( 'dry_run' => false ) + ( $term instanceof WP_Term ? self::item( $term ) : array( 'id' => $id ) );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$term = get_term( (int) $input['id'] );
		if ( ! $term instanceof WP_Term ) {
			return Shape::not_found( __( 'No term with that id. Call tetherpress/list-terms (with the taxonomy, like category) to find the right one.', 'tetherpress' ) );
		}
		$tax = self::taxonomy( $term->taxonomy );
		if ( ! $tax ) {
			return self::bad_taxonomy();
		}
		$args = array();
		$diff = array();
		foreach ( array( 'name', 'slug', 'description', 'parent' ) as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$old = $term->{$field};
			if ( 'parent' === $field ) {
				$new = (int) $input[ $field ];
				if ( $new && $new !== (int) $old ) {
					$check = self::check_parent( $tax, $new, $term->term_id );
					if ( is_wp_error( $check ) ) {
						return $check;
					}
				}
				$old = (int) $old;
			} elseif ( 'slug' === $field ) {
				$new = sanitize_title( (string) $input[ $field ] );
				if ( '' === $new ) {
					return Shape::bad( 'tetherpress_bad_slug', __( 'That slug has no usable characters.', 'tetherpress' ) );
				}
			} else {
				$new = (string) $input[ $field ];
				if ( 'name' === $field && '' === trim( $new ) ) {
					return Shape::bad( 'tetherpress_empty', __( 'A term needs a name.', 'tetherpress' ) );
				}
			}
			if ( $new === $old ) {
				continue;
			}
			$args[ $field ] = $new;
			$diff[ $field ] = array(
				'before' => $old,
				'after'  => $new,
			);
		}//end foreach

		if ( ! $args ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => (object) array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			) + self::item( $term );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $term->term_id,
				'changed' => $diff,
			);
		}

		$id = $term->term_id;
		return Journal::write(
			'tetherpress/update-term',
			static function ( ChangeSet $cs ) use ( $id, $tax, $args, $diff ) {
				$cs->term_before( $id );
				$result = wp_update_term( $id, $tax->name, wp_slash( $args ) );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				clean_term_cache( $id, $tax->name );
				$saved = get_term( $id, $tax->name );
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + ( $saved instanceof WP_Term ? self::item( $saved ) : array( 'id' => $id ) );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete( array $input ) {
		$term = get_term( (int) $input['id'] );
		if ( ! $term instanceof WP_Term ) {
			return Shape::not_found( __( 'No term with that id. Call tetherpress/list-terms (with the taxonomy, like category) to find the right one.', 'tetherpress' ) );
		}
		$tax = self::taxonomy( $term->taxonomy );
		if ( ! $tax ) {
			return self::bad_taxonomy();
		}
		if ( (int) get_option( 'default_' . $tax->name ) === $term->term_id ) {
			return Shape::bad( 'tetherpress_default_term', __( 'This is the default term and cannot be deleted. Make another term the default first.', 'tetherpress' ) );
		}
		$objects = array_map( 'intval', (array) get_objects_in_term( $term->term_id, $tax->name ) );
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'id'       => $term->term_id,
				'taxonomy' => $tax->name,
				'name'     => $term->name,
				'posts'    => count( $objects ),
				'message'  => 'Will delete this term and take it off its posts.',
			);
		}

		$id       = $term->term_id;
		$children = get_terms(
			array(
				'taxonomy'   => $tax->name,
				'parent'     => $id,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		return Journal::write(
			'tetherpress/delete-term',
			static function ( ChangeSet $cs ) use ( $id, $tax, $term, $objects, $children ) {
				// Related objects first: posts may get the default category, children move up a level.
				foreach ( $objects as $object_id ) {
					$cs->capture( 'post_terms', $object_id . ':' . $tax->name );
				}
				foreach ( is_array( $children ) ? $children : array() as $child ) {
					$cs->term_before( (int) $child );
				}
				$cs->term_before( $id );
				$result = wp_delete_term( $id, $tax->name );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( true !== $result ) {
					return new WP_Error( 'tetherpress_write_failed', __( 'WordPress did not delete the term. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ) );
				}
				return array(
					'dry_run'  => false,
					'id'       => $id,
					'taxonomy' => $tax->name,
					'name'     => $term->name,
					'posts'    => count( $objects ),
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function assign( array $input ) {
		$post = get_post( (int) $input['post_id'] );
		if ( ! $post ) {
			return Shape::no_post();
		}
		$tax = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
		if ( ! $tax ) {
			return self::bad_taxonomy();
		}
		if ( ! is_object_in_taxonomy( $post->post_type, $tax->name ) ) {
			/* translators: 1: taxonomy, 2: content type. */
			return Shape::bad( 'tetherpress_bad_taxonomy', sprintf( __( '%1$s is not used by %2$s content.', 'tetherpress' ), $tax->name, $post->post_type ) );
		}
		$mode = (string) ( $input['mode'] ?? 'add' );

		$ids     = array();
		$missing = array();
		foreach ( (array) $input['terms'] as $ref ) {
			if ( is_int( $ref ) || ( is_string( $ref ) && ctype_digit( $ref ) ) ) {
				$term = get_term( (int) $ref, $tax->name );
				if ( ! $term instanceof WP_Term ) {
					/* translators: %d: term id. */
					return Shape::bad( 'tetherpress_bad_term', sprintf( __( 'Term %d does not exist in this taxonomy.', 'tetherpress' ), (int) $ref ) );
				}
				$ids[] = $term->term_id;
				continue;
			}
			$name = trim( (string) $ref );
			if ( '' === $name ) {
				continue;
			}
			$term = get_term_by( 'name', $name, $tax->name );
			if ( ! $term instanceof WP_Term ) {
				$term = get_term_by( 'slug', sanitize_title( $name ), $tax->name );
			}
			if ( $term instanceof WP_Term ) {
				$ids[] = $term->term_id;
			} elseif ( 'remove' !== $mode ) {
				$missing[] = $name;
			}
		}//end foreach
		$missing = array_values( array_unique( $missing ) );
		if ( $missing && ! self::can_create( $tax ) ) {
			/* translators: %s: term names. */
			return Shape::forbidden( sprintf( __( 'These terms do not exist and you cannot create them: %s.', 'tetherpress' ), implode( ', ', $missing ) ) );
		}

		$before = array_map( 'intval', (array) wp_get_object_terms( $post->ID, $tax->name, array( 'fields' => 'ids' ) ) );
		sort( $before );

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'post_id'  => $post->ID,
				'taxonomy' => $tax->name,
				'terms'    => self::items( self::target( $before, $ids, $mode ), $tax->name ),
				'before'   => $before,
				'created'  => $missing,
			);
		}

		$post_id = $post->ID;
		return Journal::write(
			'tetherpress/assign-terms',
			static function ( ChangeSet $cs ) use ( $post_id, $tax, $ids, $missing, $mode, $before ) {
				foreach ( $missing as $name ) {
					$made = wp_insert_term( wp_slash( $name ), $tax->name );
					if ( is_wp_error( $made ) ) {
						return $made;
					}
					$cs->term_created( (int) $made['term_id'], $tax->name );
					$ids[] = (int) $made['term_id'];
				}
				$cs->capture( 'post_terms', $post_id . ':' . $tax->name );
				$result = wp_set_object_terms( $post_id, self::target( $before, $ids, $mode ), $tax->name, false );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				clean_object_term_cache( $post_id, get_post_type( $post_id ) ? (string) get_post_type( $post_id ) : 'post' );
				$terms = wp_get_object_terms( $post_id, $tax->name );
				return array(
					'dry_run'  => false,
					'post_id'  => $post_id,
					'taxonomy' => $tax->name,
					'terms'    => array_values( array_map( array( self::class, 'item' ), is_array( $terms ) ? $terms : array() ) ),
					'before'   => $before,
					'created'  => $missing,
				);
			}
		);
	}

	/**
	 * Term ids after applying a mode.
	 *
	 * @param int[]  $before Current ids.
	 * @param int[]  $ids    Requested ids.
	 * @param string $mode   add | replace | remove.
	 * @return int[]
	 */
	private static function target( array $before, array $ids, string $mode ): array {
		if ( 'replace' === $mode ) {
			$out = $ids;
		} elseif ( 'remove' === $mode ) {
			$out = array_diff( $before, $ids );
		} else {
			$out = array_merge( $before, $ids );
		}
		$out = array_values( array_unique( array_map( 'intval', $out ) ) );
		sort( $out );
		return $out;
	}

	/**
	 * Public shapes of existing terms by id.
	 *
	 * @param int[] $ids Term ids.
	 * @return array<int, array<string, mixed>>
	 */
	private static function items( array $ids, string $taxonomy ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$term = get_term( $id, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$out[] = self::item( $term );
			}
		}
		return $out;
	}

	/** @return true|WP_Error */
	private static function check_parent( WP_Taxonomy $tax, int $parent_id, int $term_id ) {
		if ( ! $tax->hierarchical ) {
			return Shape::bad( 'tetherpress_bad_parent', __( 'This taxonomy has no parent terms.', 'tetherpress' ) );
		}
		if ( $parent_id === $term_id ) {
			return Shape::bad( 'tetherpress_bad_parent', __( 'A term cannot be its own parent.', 'tetherpress' ) );
		}
		if ( ! get_term( $parent_id, $tax->name ) instanceof WP_Term ) {
			return Shape::bad( 'tetherpress_bad_parent', __( 'The parent term does not exist in this taxonomy.', 'tetherpress' ) );
		}
		$children = $term_id ? get_term_children( $term_id, $tax->name ) : array();
		if ( is_array( $children ) && in_array( $parent_id, array_map( 'intval', $children ), true ) ) {
			return Shape::bad( 'tetherpress_bad_parent', __( 'A term cannot move under its own child.', 'tetherpress' ) );
		}
		return true;
	}

	/**
	 * Public shape of a term.
	 *
	 * @return array<string, mixed>
	 */
	public static function item( WP_Term $term ): array {
		$link = get_term_link( $term );
		return array(
			'id'          => $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => (int) $term->parent,
			'count'       => (int) $term->count,
			'link'        => is_wp_error( $link ) ? '' : $link,
		);
	}
}
