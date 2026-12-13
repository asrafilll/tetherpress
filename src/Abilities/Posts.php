<?php
/**
 * Posts of any type: list, get, create, update. Writes go through the journal.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\Journal;
use WP_Error;
use WP_Post;

final class Posts {

	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/** Input field => post field. */
	private const FIELDS = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'status'  => 'post_status',
		'slug'    => 'post_name',
		'parent'  => 'post_parent',
	);

	public static function register(): void {
		Registry::add(
			'tetherpress/list-posts',
			__( 'List posts', 'tetherpress' ),
			__( 'List posts, pages or any other content type, newest first. Returns ids to use with tetherpress/get-post.', 'tetherpress' ),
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
			static fn( $input = array() ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		Registry::add(
			'tetherpress/create-post',
			__( 'Create post', 'tetherpress' ),
			__( 'Create a post, page or other content item. Saved as a draft unless status says otherwise. Can be undone with tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'post_type' => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'title'     => array( 'type' => 'string' ),
					'content'   => array(
						'type'        => 'string',
						'description' => 'Block markup or plain HTML.',
					),
					'excerpt'   => array( 'type' => 'string' ),
					'status'    => array(
						'type'    => 'string',
						'enum'    => self::STATUSES,
						'default' => 'draft',
					),
					'slug'      => array( 'type' => 'string' ),
					'parent'    => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'dry_run'   => Registry::dry_run_property(),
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
			__( 'Change fields of an existing post. Only the fields you pass are changed. Returns a before/after diff and a change_id for tetherpress/undo. Use dry_run to preview.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'title'   => array( 'type' => 'string' ),
					'content' => array( 'type' => 'string' ),
					'excerpt' => array( 'type' => 'string' ),
					'status'  => array(
						'type' => 'string',
						'enum' => self::STATUSES,
					),
					'slug'    => array( 'type' => 'string' ),
					'parent'  => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'update' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
			array( 'idempotent' => true )
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list( array $input = array() ) {
		$type = get_post_type_object( (string) ( $input['post_type'] ?? 'post' ) );
		if ( ! $type ) {
			return new WP_Error( 'tetherpress_bad_type', __( 'Unknown post type. tetherpress/site-info lists the types you can use.', 'tetherpress' ) );
		}
		if ( ! current_user_can( $type->cap->edit_posts ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'You cannot edit this post type.', 'tetherpress' ) );
		}

		$query = new \WP_Query(
			array(
				'post_type'      => $type->name,
				'post_status'    => (string) ( $input['status'] ?? 'any' ),
				's'              => (string) ( $input['search'] ?? '' ),
				'posts_per_page' => (int) ( $input['per_page'] ?? 20 ),
				'paged'          => (int) ( $input['page'] ?? 1 ),
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => false,
			)
		);

		return array(
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'items' => array_map( array( self::class, 'summary' ), $query->posts ),
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( array $input ) {
		$post = get_post( (int) $input['id'] );
		if ( ! $post ) {
			return new WP_Error( 'tetherpress_not_found', __( 'Post not found.', 'tetherpress' ) );
		}

		$meta = array();
		foreach ( get_post_meta( $post->ID ) as $key => $values ) {
			if ( is_protected_meta( $key, 'post' ) ) {
				continue;
			}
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
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( array $input ) {
		$type   = get_post_type_object( (string) ( $input['post_type'] ?? 'post' ) );
		$status = (string) ( $input['status'] ?? 'draft' );
		if ( ! $type ) {
			return new WP_Error( 'tetherpress_bad_type', __( 'Unknown post type.', 'tetherpress' ) );
		}
		$check = self::check_status_cap( $type, $status );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$data = array(
			'post_type'   => $type->name,
			'post_status' => $status,
		);
		foreach ( self::FIELDS as $in => $field ) {
			if ( 'status' !== $in && array_key_exists( $in, $input ) ) {
				$data[ $field ] = $input[ $in ];
			}
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'will_create' => $data,
			);
		}

		$id = wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$set = Journal::start();
		Journal::record_post( $set, 'tetherpress/create-post', (int) $id, true );

		return array(
			'dry_run'   => false,
			'id'        => (int) $id,
			'change_id' => $set,
			'edit_url'  => get_edit_post_link( (int) $id, 'raw' ),
			'link'      => get_permalink( (int) $id ),
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$post = get_post( (int) $input['id'] );
		if ( ! $post ) {
			return new WP_Error( 'tetherpress_not_found', __( 'Post not found.', 'tetherpress' ) );
		}

		$data = array();
		$diff = array();
		foreach ( self::FIELDS as $in => $field ) {
			if ( ! array_key_exists( $in, $input ) ) {
				continue;
			}
			$new = 'parent' === $in ? (int) $input[ $in ] : (string) $input[ $in ];
			$old = 'parent' === $in ? (int) $post->{$field} : (string) $post->{$field};
			if ( $new === $old ) {
				continue;
			}
			$data[ $field ] = $new;
			$diff[ $in ]    = array(
				'before' => self::clip( $old ),
				'after'  => self::clip( $new ),
			);
		}

		if ( ! $data ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			);
		}

		if ( isset( $data['post_status'] ) ) {
			$check = self::check_status_cap( get_post_type_object( $post->post_type ), (string) $data['post_status'] );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $post->ID,
				'changed' => $diff,
			);
		}

		$set = Journal::start();
		Journal::record_post( $set, 'tetherpress/update-post', $post->ID );

		$data['ID'] = $post->ID;
		$result     = wp_update_post( wp_slash( $data ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'dry_run'   => false,
			'id'        => $post->ID,
			'changed'   => $diff,
			'change_id' => $set,
		);
	}

	/** @return true|WP_Error */
	private static function check_status_cap( ?\WP_Post_Type $type, string $status ) {
		if ( $type && in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'You cannot publish this post type. Save it as a draft or pending instead.', 'tetherpress' ) );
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
			'modified' => $post->post_modified_gmt . 'Z',
			'link'     => get_permalink( $post ),
		);
	}

	/** @param int|string $value */
	private static function clip( $value ): string {
		$value = (string) $value;
		return strlen( $value ) > 600 ? substr( $value, 0, 600 ) . '…[' . strlen( $value ) . ' chars]' : $value;
	}
}
