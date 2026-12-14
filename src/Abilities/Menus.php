<?php
/**
 * Classic navigation menus: list menus and items, add, update, remove and reorder items.
 *
 * Block themes keep their navigation in a wp_navigation post instead; edit it with
 * tetherpress/get-blocks and tetherpress/update-block.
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
use WP_Term;

/**
 * Menu abilities. Menu items are posts with meta, so undo uses the built-in post and meta types.
 */
final class Menus {

	/** Meta keys wp_update_nav_menu_item() writes. */
	private const ITEM_META = array( '_menu_item_type', '_menu_item_menu_item_parent', '_menu_item_object_id', '_menu_item_object', '_menu_item_target', '_menu_item_classes', '_menu_item_xfn', '_menu_item_url', '_menu_item_orphaned' );

	/** Registers the abilities. */
	public static function register(): void {
		$can  = static fn(): bool => current_user_can( 'edit_theme_options' );
		$menu = array(
			'type'        => array( 'integer', 'string' ),
			'description' => 'Menu id, slug or name.',
		);
		$item = self::item_schema();

		Registry::add(
			'tetherpress/list-menus',
			__( 'List menus', 'tetherpress' ),
			__( 'List navigation menus and the theme locations they are shown in. Block themes use navigation posts instead (listed here too; edit them with tetherpress/get-blocks).', 'tetherpress' ),
			Registry::schema( array() ),
			array( self::class, 'list_menus' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'menus'       => Shape::list_of(
						Shape::out(
							array(
								'id'        => array( 'type' => 'integer' ),
								'name'      => array( 'type' => 'string' ),
								'slug'      => array( 'type' => 'string' ),
								'items'     => array( 'type' => 'integer' ),
								'locations' => Shape::list_of( array( 'type' => 'string' ) ),
							)
						)
					),
					'locations'   => Shape::list_of(
						Shape::out(
							array(
								'location'    => array( 'type' => 'string' ),
								'description' => array( 'type' => 'string' ),
								'menu_id'     => array( 'type' => 'integer' ),
							)
						)
					),
					'block_theme' => array( 'type' => 'boolean' ),
					'navigations' => Shape::list_of(
						Shape::out(
							array(
								'id'     => array( 'type' => 'integer' ),
								'title'  => array( 'type' => 'string' ),
								'status' => array( 'type' => 'string' ),
							)
						)
					),
					'note'        => array( 'type' => 'string' ),
				),
				array( 'menus', 'locations', 'block_theme' )
			)
		);

		Registry::add(
			'tetherpress/list-menu-items',
			__( 'List menu items', 'tetherpress' ),
			__( 'List the items of one menu in display order, with parent ids for sub-items.', 'tetherpress' ),
			Registry::schema( array( 'menu' => $menu ), array( 'menu' ) ),
			array( self::class, 'list_items' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'menu'  => array( 'type' => 'object' ),
					'items' => Shape::list_of( $item ),
				),
				array( 'menu', 'items' )
			)
		);

		$fields = array(
			'title'        => array( 'type' => 'string' ),
			'parent'       => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Item id to nest under (0 = top level).',
			),
			'open_new_tab' => array( 'type' => 'boolean' ),
			'description'  => array( 'type' => 'string' ),
			'classes'      => array(
				'type'        => 'string',
				'description' => 'CSS classes, separated by spaces.',
			),
		);

		Registry::add(
			'tetherpress/add-menu-item',
			__( 'Add menu item', 'tetherpress' ),
			__( 'Add a link to a menu: a page or post (post_id), a category or tag (term_id), or any address (url, needs a title). Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'menu'     => $menu,
					'post_id'  => Shape::id( 'Link to this post or page.' ),
					'term_id'  => Shape::id( 'Link to this category, tag or other term.' ),
					'url'      => array(
						'type'        => 'string',
						'description' => 'Link to this address (a custom link).',
					),
					'position' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Place in the menu, 1 = first. Default: last.',
					),
				) + $fields + array( 'dry_run' => Registry::dry_run_property() ),
				array( 'menu' )
			),
			array( self::class, 'add_item' ),
			$can,
			array(),
			Shape::write_out( $item['properties'] + array( 'will_add' => array( 'type' => 'object' ) ) )
		);

		Registry::add(
			'tetherpress/update-menu-item',
			__( 'Update menu item', 'tetherpress' ),
			__( 'Change the label, address, parent, new-tab setting, description or classes of a menu item. Only fields you pass change. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'  => Shape::id( 'Menu item id.' ),
					'url' => array(
						'type'        => 'string',
						'description' => 'New address (custom links only).',
					),
				) + $fields + array( 'dry_run' => Registry::dry_run_property() ),
				array( 'id' )
			),
			array( self::class, 'update_item' ),
			$can,
			array( 'idempotent' => true ),
			Shape::write_out( $item['properties'] + array( 'changed' => array( 'type' => 'object' ) ), array( 'id' ) )
		);

		Registry::add(
			'tetherpress/delete-menu-item',
			__( 'Delete menu item', 'tetherpress' ),
			__( 'Remove an item from its menu (moved to the trash; sub-items move up a level). tetherpress/undo puts it back.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'      => Shape::id( 'Menu item id.' ),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'delete_item' ),
			$can,
			array( 'destructive' => true ),
			Shape::write_out(
				array(
					'id'          => array( 'type' => 'integer' ),
					'title'       => array( 'type' => 'string' ),
					'moved_up'    => Shape::list_of( array( 'type' => 'integer' ) ),
					'menu_status' => array( 'type' => 'string' ),
				),
				array( 'id' )
			)
		);

		Registry::add(
			'tetherpress/reorder-menu-items',
			__( 'Reorder menu items', 'tetherpress' ),
			__( 'Set the order (and optionally the nesting) of all items in a menu. List every item once, parents before their sub-items. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'menu'    => $menu,
					'items'   => array(
						'type'     => 'array',
						'minItems' => 1,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'id'     => Shape::id(),
								'parent' => array(
									'type'        => 'integer',
									'minimum'     => 0,
									'description' => 'Default: keep the current parent.',
								),
							),
							'required'             => array( 'id' ),
							'additionalProperties' => false,
						),
					),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'menu', 'items' )
			),
			array( self::class, 'reorder' ),
			$can,
			array( 'idempotent' => true ),
			Shape::write_out(
				array(
					'menu'  => array( 'type' => 'object' ),
					'items' => Shape::list_of( $item ),
					'moved' => array( 'type' => 'integer' ),
				),
				array( 'items' )
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function item_schema(): array {
		return Shape::out(
			array(
				'id'           => array( 'type' => 'integer' ),
				'title'        => array( 'type' => 'string' ),
				'type'         => array( 'type' => 'string' ),
				'object'       => array( 'type' => 'string' ),
				'object_id'    => array( 'type' => 'integer' ),
				'url'          => array( 'type' => 'string' ),
				'parent'       => array( 'type' => 'integer' ),
				'position'     => array( 'type' => 'integer' ),
				'open_new_tab' => array( 'type' => 'boolean' ),
				'description'  => array( 'type' => 'string' ),
				'classes'      => array( 'type' => 'string' ),
			),
			array( 'id', 'title', 'type', 'parent', 'position' )
		);
	}

	/** @return array<string, mixed> */
	public static function list_menus(): array {
		$locations = get_nav_menu_locations();
		$menus     = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( ! $menu instanceof WP_Term ) {
				continue;
			}
			$menus[] = array(
				'id'        => $menu->term_id,
				'name'      => $menu->name,
				'slug'      => $menu->slug,
				'items'     => (int) $menu->count,
				'locations' => array_keys( array_filter( $locations, static fn( $id ) => (int) $id === $menu->term_id ) ),
			);
		}
		$registered = array();
		foreach ( get_registered_nav_menus() as $location => $description ) {
			$registered[] = array(
				'location'    => (string) $location,
				'description' => (string) $description,
				'menu_id'     => (int) ( $locations[ $location ] ?? 0 ),
			);
		}
		$out = array(
			'menus'       => $menus,
			'locations'   => $registered,
			'block_theme' => wp_is_block_theme(),
		);
		if ( $out['block_theme'] ) {
			$out['navigations'] = array();
			$posts              = get_posts(
				array(
					'post_type'      => 'wp_navigation',
					'post_status'    => array( 'publish', 'draft' ),
					'posts_per_page' => 50,
				)
			);
			foreach ( $posts as $post ) {
				$out['navigations'][] = array(
					'id'     => $post->ID,
					'title'  => $post->post_title,
					'status' => $post->post_status,
				);
			}
			$out['note'] = 'This is a block theme: its menus are navigation posts. Edit them with tetherpress/get-blocks and tetherpress/update-block (pass the navigation id).';
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_items( array $input ) {
		$menu = self::menu( $input['menu'] ?? '' );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		return array(
			'menu'  => self::menu_shape( $menu ),
			'items' => array_map( array( self::class, 'item' ), self::items( $menu->term_id ) ),
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_item( array $input ) {
		$menu = self::menu( $input['menu'] ?? '' );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$targets = array_filter( array( isset( $input['post_id'] ), isset( $input['term_id'] ), isset( $input['url'] ) ) );
		if ( 1 !== count( $targets ) ) {
			return Shape::bad( 'tetherpress_bad_target', __( 'Pass exactly one of post_id, term_id or url.', 'tetherpress' ) );
		}

		$args = array( 'menu-item-status' => 'publish' );
		if ( isset( $input['post_id'] ) ) {
			$post = get_post( (int) $input['post_id'] );
			if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'private', 'future' ), true ) ) {
				return Shape::bad( 'tetherpress_bad_target', __( 'That post does not exist or is not published.', 'tetherpress' ) );
			}
			$args += array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => $post->post_type,
				'menu-item-object-id' => $post->ID,
			);
		} elseif ( isset( $input['term_id'] ) ) {
			$term = get_term( (int) $input['term_id'] );
			if ( ! $term instanceof WP_Term ) {
				return Shape::bad( 'tetherpress_bad_target', __( 'That term does not exist.', 'tetherpress' ) );
			}
			$args += array(
				'menu-item-type'      => 'taxonomy',
				'menu-item-object'    => $term->taxonomy,
				'menu-item-object-id' => $term->term_id,
			);
		} else {
			$url = self::clean_url( (string) $input['url'] );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			if ( '' === trim( (string) ( $input['title'] ?? '' ) ) ) {
				return Shape::bad( 'tetherpress_empty', __( 'A custom link needs a title.', 'tetherpress' ) );
			}
			$args += array(
				'menu-item-type' => 'custom',
				'menu-item-url'  => $url,
			);
		}//end if

		$items = self::items( $menu->term_id );
		$extra = self::field_args( $input, $items, 0 );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}
		$args += $extra;

		$count    = count( $items );
		$position = min( (int) ( $input['position'] ?? $count + 1 ), $count + 1 );

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'will_add' => array(
					'menu'     => $menu->term_id,
					'position' => $position,
				) + $args,
			);
		}

		$menu_id = $menu->term_id;
		return Journal::write(
			'tetherpress/add-menu-item',
			static function ( ChangeSet $cs ) use ( $menu_id, $args, $items, $position ) {
				// Make room: items at or after the new position move down one place.
				$shifted = self::renumber( $cs, array_merge( array_slice( $items, 0, $position - 1 ), array( null ), array_slice( $items, $position - 1 ) ) );
				if ( is_wp_error( $shifted ) ) {
					return $shifted;
				}
				$id = wp_update_nav_menu_item( $menu_id, 0, wp_slash( $args + array( 'menu-item-position' => $position ) ) );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				if ( ! $id ) {
					return new WP_Error( 'tetherpress_write_failed', __( 'WordPress did not add the menu item. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ) );
				}
				$cs->post_created( (int) $id );
				clean_post_cache( (int) $id );
				return array( 'dry_run' => false ) + self::item( wp_setup_nav_menu_item( get_post( (int) $id ) ) );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_item( array $input ) {
		$item = self::menu_item( (int) $input['id'] );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$menu_id = self::menu_of( $item->ID );
		$items   = self::items( $menu_id );
		$args    = self::args_of( $item );
		$extra   = self::field_args( $input, $items, $item->ID );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}
		if ( isset( $input['url'] ) ) {
			if ( 'custom' !== self::prop( $item, 'type' ) ) {
				return Shape::bad( 'tetherpress_bad_target', __( 'Only custom links have their own address. To link elsewhere, add a new item and delete this one.', 'tetherpress' ) );
			}
			$url = self::clean_url( (string) $input['url'] );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$extra['menu-item-url'] = $url;
		}

		$diff = array();
		foreach ( $extra as $key => $value ) {
			if ( (string) $args[ $key ] !== (string) $value ) {
				$diff[ str_replace( 'menu-item-', '', $key ) ] = array(
					'before' => $args[ $key ],
					'after'  => $value,
				);
			}
		}
		if ( ! $diff ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => (object) array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			) + self::item( $item );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $item->ID,
				'changed' => $diff,
			);
		}

		$id = $item->ID;
		return Journal::write(
			'tetherpress/update-menu-item',
			static function ( ChangeSet $cs ) use ( $id, $menu_id, $args, $extra, $diff ) {
				foreach ( self::ITEM_META as $key ) {
					$cs->meta_before( 'post', $id, $key );
				}
				$cs->post_before( $id );
				$result = wp_update_nav_menu_item( $menu_id, $id, wp_slash( array_merge( $args, $extra ) ) );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				clean_post_cache( $id );
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + self::item( wp_setup_nav_menu_item( get_post( $id ) ) );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete_item( array $input ) {
		$item = self::menu_item( (int) $input['id'] );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$id       = $item->ID;
		$parent   = (int) self::prop( $item, 'menu_item_parent' );
		$children = array();
		foreach ( self::items( self::menu_of( $id ) ) as $other ) {
			if ( (int) self::prop( $other, 'menu_item_parent' ) === $id ) {
				$children[] = (int) $other->ID;
			}
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'id'       => $id,
				'title'    => (string) self::prop( $item, 'title' ),
				'moved_up' => $children,
			);
		}
		return Journal::write(
			'tetherpress/delete-menu-item',
			static function ( ChangeSet $cs ) use ( $id, $parent, $children, $item ) {
				foreach ( $children as $child ) {
					$cs->meta_before( 'post', $child, '_menu_item_menu_item_parent' );
					update_post_meta( $child, '_menu_item_menu_item_parent', (string) $parent );
				}
				foreach ( array_merge( JournalTypes::TRASH_META, array( '_wp_old_slug' ) ) as $key ) {
					$cs->meta_before( 'post', $id, $key );
				}
				$cs->post_before( $id );
				$done = JournalTypes::post_remove( (string) $id );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				return array(
					'dry_run'     => false,
					'id'          => $id,
					'title'       => (string) self::prop( $item, 'title' ),
					'moved_up'    => $children,
					'menu_status' => (string) get_post_status( $id ),
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reorder( array $input ) {
		$menu = self::menu( $input['menu'] ?? '' );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$items = array();
		foreach ( self::items( $menu->term_id ) as $item ) {
			$items[ (int) $item->ID ] = $item;
		}
		$order   = array();
		$parents = array();
		$seen    = array();
		foreach ( (array) $input['items'] as $entry ) {
			$id = (int) $entry['id'];
			if ( ! isset( $items[ $id ] ) ) {
				/* translators: %d: item id. */
				return Shape::bad( 'tetherpress_bad_item', sprintf( __( 'Item %d is not in this menu.', 'tetherpress' ), $id ) );
			}
			if ( isset( $seen[ $id ] ) ) {
				/* translators: %d: item id. */
				return Shape::bad( 'tetherpress_bad_item', sprintf( __( 'Item %d is listed twice.', 'tetherpress' ), $id ) );
			}
			$parent = array_key_exists( 'parent', $entry ) ? (int) $entry['parent'] : (int) self::prop( $items[ $id ], 'menu_item_parent' );
			if ( $parent && ! isset( $seen[ $parent ] ) ) {
				/* translators: 1: item id, 2: parent id. */
				return Shape::bad( 'tetherpress_bad_parent', sprintf( __( 'Item %1$d: its parent %2$d must be in the menu and listed before it.', 'tetherpress' ), $id, $parent ) );
			}
			$seen[ $id ]    = true;
			$order[]        = $items[ $id ];
			$parents[ $id ] = $parent;
		}//end foreach
		$missing = array_diff( array_keys( $items ), array_keys( $seen ) );
		if ( $missing ) {
			/* translators: %s: item ids. */
			return Shape::bad( 'tetherpress_bad_item', sprintf( __( 'List every item of the menu. Missing: %s.', 'tetherpress' ), implode( ', ', $missing ) ) );
		}

		$moved = 0;
		foreach ( $order as $i => $item ) {
			if ( (int) $item->menu_order !== $i + 1 || (int) self::prop( $item, 'menu_item_parent' ) !== $parents[ (int) $item->ID ] ) {
				++$moved;
			}
		}
		if ( ! $moved || ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'menu'    => self::menu_shape( $menu ),
				'items'   => array_map(
					static function ( WP_Post $item, int $i ) use ( $parents ): array {
						return array(
							'position' => $i + 1,
							'parent'   => $parents[ (int) $item->ID ],
						) + self::item( $item );
					},
					$order,
					array_keys( $order )
				),
				'moved'   => $moved,
			) + ( $moved ? array() : array( 'message' => 'Nothing to change: the menu is already in this order.' ) );
		}

		$menu_id = $menu->term_id;
		return Journal::write(
			'tetherpress/reorder-menu-items',
			static function ( ChangeSet $cs ) use ( $order, $parents, $menu_id, $menu, $moved ) {
				foreach ( $order as $item ) {
					$id = (int) $item->ID;
					if ( (int) self::prop( $item, 'menu_item_parent' ) !== $parents[ $id ] ) {
						$cs->meta_before( 'post', $id, '_menu_item_menu_item_parent' );
						update_post_meta( $id, '_menu_item_menu_item_parent', (string) $parents[ $id ] );
					}
				}
				$done = self::renumber( $cs, $order );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				return array(
					'dry_run' => false,
					'menu'    => self::menu_shape( $menu ),
					'items'   => array_map( array( self::class, 'item' ), self::items( $menu_id ) ),
					'moved'   => $moved,
				);
			}
		);
	}

	/**
	 * Gives items positions 1..n in the given order (null = a slot kept free). Records each moved item.
	 *
	 * @param ChangeSet           $cs    Change set.
	 * @param array<WP_Post|null> $order Items in order.
	 * @return true|WP_Error
	 */
	private static function renumber( ChangeSet $cs, array $order ) {
		foreach ( array_values( $order ) as $i => $item ) {
			if ( null === $item || (int) $item->menu_order === $i + 1 ) {
				continue;
			}
			$cs->post_before( (int) $item->ID );
			$result = wp_update_post(
				array(
					'ID'         => (int) $item->ID,
					'menu_order' => $i + 1,
				),
				true
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	/**
	 * wp_update_nav_menu_item() args for the shared fields, validated.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param WP_Post[]            $items Items of the menu.
	 * @param int                  $item_id Item being changed (0 for a new one).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function field_args( array $input, array $items, int $item_id ) {
		$args = array();
		if ( isset( $input['title'] ) ) {
			$args['menu-item-title'] = (string) $input['title'];
		}
		if ( isset( $input['description'] ) ) {
			$args['menu-item-description'] = (string) $input['description'];
		}
		if ( isset( $input['classes'] ) ) {
			$args['menu-item-classes'] = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $input['classes'] ) ?: array() ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- preg_split can return false.
		}
		if ( isset( $input['open_new_tab'] ) ) {
			$args['menu-item-target'] = $input['open_new_tab'] ? '_blank' : '';
		}
		if ( isset( $input['parent'] ) ) {
			$parent = (int) $input['parent'];
			if ( $parent ) {
				$ids = array_map( static fn( WP_Post $p ): int => (int) $p->ID, $items );
				if ( $parent === $item_id || ! in_array( $parent, $ids, true ) ) {
					return Shape::bad( 'tetherpress_bad_parent', __( 'The parent must be another item in the same menu.', 'tetherpress' ) );
				}
				if ( $item_id && in_array( $parent, self::descendants( $items, $item_id ), true ) ) {
					return Shape::bad( 'tetherpress_bad_parent', __( 'An item cannot move under its own sub-item.', 'tetherpress' ) );
				}
			}
			$args['menu-item-parent-id'] = $parent;
		}
		return $args;
	}

	/**
	 * Ids of all sub-items of an item.
	 *
	 * @param WP_Post[] $items Items.
	 * @return int[]
	 */
	private static function descendants( array $items, int $id ): array {
		$out   = array();
		$queue = array( $id );
		while ( $queue ) {
			$current = array_shift( $queue );
			foreach ( $items as $item ) {
				if ( (int) self::prop( $item, 'menu_item_parent' ) === $current && ! in_array( (int) $item->ID, $out, true ) ) {
					$out[]   = (int) $item->ID;
					$queue[] = (int) $item->ID;
				}
			}
		}
		return $out;
	}

	/**
	 * Full wp_update_nav_menu_item() args for an existing item, from raw stored values.
	 *
	 * @param WP_Post $item Set-up menu item.
	 * @return array<string, mixed>
	 */
	private static function args_of( WP_Post $item ): array {
		$id = (int) $item->ID;
		return array(
			'menu-item-db-id'       => $id,
			'menu-item-object-id'   => (int) get_post_meta( $id, '_menu_item_object_id', true ),
			'menu-item-object'      => (string) get_post_meta( $id, '_menu_item_object', true ),
			'menu-item-parent-id'   => (int) get_post_meta( $id, '_menu_item_menu_item_parent', true ),
			'menu-item-position'    => (int) $item->menu_order,
			'menu-item-type'        => (string) get_post_meta( $id, '_menu_item_type', true ),
			'menu-item-title'       => (string) get_post_field( 'post_title', $id, 'raw' ),
			'menu-item-url'         => (string) get_post_meta( $id, '_menu_item_url', true ),
			'menu-item-description' => (string) get_post_field( 'post_content', $id, 'raw' ),
			'menu-item-attr-title'  => (string) get_post_field( 'post_excerpt', $id, 'raw' ),
			'menu-item-target'      => (string) get_post_meta( $id, '_menu_item_target', true ),
			'menu-item-classes'     => implode( ' ', array_filter( (array) get_post_meta( $id, '_menu_item_classes', true ) ) ),
			'menu-item-xfn'         => (string) get_post_meta( $id, '_menu_item_xfn', true ),
			'menu-item-status'      => (string) get_post_status( $id ),
		);
	}

	/** @return string|WP_Error */
	private static function clean_url( string $url ) {
		$clean = esc_url_raw( trim( $url ) );
		if ( '' === $clean ) {
			return Shape::bad( 'tetherpress_bad_url', __( 'That address is not a valid link.', 'tetherpress' ) );
		}
		return $clean;
	}

	/**
	 * The menu, or an error.
	 *
	 * @param mixed $ref Id, slug or name.
	 * @return WP_Term|WP_Error
	 */
	private static function menu( $ref ) {
		$menu = wp_get_nav_menu_object( is_numeric( $ref ) ? (int) $ref : (string) $ref );
		if ( ! $menu instanceof WP_Term ) {
			return Shape::not_found( __( 'Menu not found. tetherpress/list-menus lists the menus.', 'tetherpress' ) );
		}
		return $menu;
	}

	/** Menu term id of an item. */
	private static function menu_of( int $item_id ): int {
		$menus = wp_get_object_terms( $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
		return is_array( $menus ) && $menus ? (int) $menus[0] : 0;
	}

	/**
	 * A set-up menu item, or an error.
	 *
	 * @return WP_Post|WP_Error
	 */
	private static function menu_item( int $id ) {
		$post = get_post( $id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type || 'trash' === $post->post_status ) {
			return Shape::not_found( __( 'Menu item not found. tetherpress/list-menu-items lists the ids.', 'tetherpress' ) );
		}
		$item = wp_setup_nav_menu_item( $post );
		return $item instanceof WP_Post ? $item : Shape::not_found( __( 'Menu item not found. tetherpress/list-menu-items lists the ids.', 'tetherpress' ) );
	}

	/**
	 * Items of a menu in display order (drafts included, trash left out).
	 *
	 * @return WP_Post[]
	 */
	private static function items( int $menu_id ): array {
		$items = wp_get_nav_menu_items(
			$menu_id,
			array(
				'post_status'            => 'publish,draft',
				'update_menu_item_cache' => false,
			)
		);
		return is_array( $items ) ? array_values( array_filter( $items, static fn( $i ) => $i instanceof WP_Post ) ) : array();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function menu_shape( WP_Term $menu ): array {
		return array(
			'id'   => $menu->term_id,
			'name' => $menu->name,
			'slug' => $menu->slug,
		);
	}

	/**
	 * A property that wp_setup_nav_menu_item() adds to the post object.
	 *
	 * @return mixed
	 */
	private static function prop( WP_Post $item, string $name ) {
		return $item->{$name} ?? null;
	}

	/**
	 * Public shape of a set-up menu item.
	 *
	 * @param WP_Post|mixed $item Item from wp_setup_nav_menu_item().
	 * @return array<string, mixed>
	 */
	public static function item( $item ): array {
		if ( ! $item instanceof WP_Post ) {
			return array(
				'id'       => 0,
				'title'    => '',
				'type'     => '',
				'parent'   => 0,
				'position' => 0,
			);
		}
		return array(
			'id'           => (int) $item->ID,
			'title'        => (string) self::prop( $item, 'title' ),
			'type'         => (string) self::prop( $item, 'type' ),
			'object'       => (string) self::prop( $item, 'object' ),
			'object_id'    => (int) self::prop( $item, 'object_id' ),
			'url'          => (string) self::prop( $item, 'url' ),
			'parent'       => (int) self::prop( $item, 'menu_item_parent' ),
			'position'     => (int) $item->menu_order,
			'open_new_tab' => '_blank' === self::prop( $item, 'target' ),
			'description'  => (string) get_post_field( 'post_content', (int) $item->ID, 'raw' ),
			'classes'      => implode( ' ', array_filter( (array) self::prop( $item, 'classes' ) ) ),
		);
	}
}
