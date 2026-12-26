<?php
/**
 * Comments: list, moderate (approve, unapprove, spam, trash), reply, edit.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Abilities;

use CordWP\ChangeSet;
use CordWP\CoreTypes;
use CordWP\Journal;
use WP_Comment;
use WP_Error;

/**
 * Comment abilities. Undo uses the `comment` journal type from CoreTypes.
 */
final class Comments {

	/** Public status => comment_approved values. */
	private const STATUS = array(
		'approved' => '1',
		'pending'  => '0',
		'spam'     => 'spam',
		'trash'    => 'trash',
	);

	/** Registers the abilities. */
	public static function register(): void {
		$item = self::item_schema();

		Registry::add(
			'cordwp/list-comments',
			__( 'List comments', 'cordwp' ),
			__( 'List comments, newest first. Filter by status (pending comments wait for approval) or by post.', 'cordwp' ),
			Registry::schema(
				array(
					'status'   => array(
						'type'        => 'string',
						'enum'        => array( 'all', 'pending', 'approved', 'spam', 'trash' ),
						'default'     => 'all',
						'description' => 'all = approved and pending.',
					),
					'post_id'  => Shape::id( 'Only comments on this post.' ),
					'search'   => array( 'type' => 'string' ),
					'per_page' => Shape::per_page(),
					'page'     => Shape::page(),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'moderate_comments' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::paged( $item )
		);

		Registry::add(
			'cordwp/moderate-comments',
			__( 'Moderate comments', 'cordwp' ),
			__( 'Approve, unapprove, mark as spam or move to trash one or more comments. Returns a change_id for cordwp/undo.', 'cordwp' ),
			Registry::schema(
				array(
					'ids'     => array(
						'type'     => 'array',
						'items'    => Shape::id(),
						'minItems' => 1,
						'maxItems' => 100,
					),
					'action'  => array(
						'type' => 'string',
						'enum' => array( 'approve', 'unapprove', 'spam', 'trash' ),
					),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'ids', 'action' )
			),
			array( self::class, 'moderate' ),
			static function ( $input = array() ): bool {
				if ( ! current_user_can( 'moderate_comments' ) ) {
					return false;
				}
				foreach ( (array) ( $input['ids'] ?? array() ) as $id ) {
					if ( get_comment( (int) $id ) && ! current_user_can( 'edit_comment', (int) $id ) ) {
						return false;
					}
				}
				return true;
			},
			array( 'idempotent' => true ),
			Shape::write_out(
				array(
					'action'   => array( 'type' => 'string' ),
					'comments' => Shape::list_of(
						Shape::out(
							array(
								'id'     => array( 'type' => 'integer' ),
								'before' => array( 'type' => 'string' ),
								'status' => array( 'type' => 'string' ),
							)
						)
					),
				),
				array( 'comments' )
			)
		);

		Registry::add(
			'cordwp/reply-to-comment',
			__( 'Reply to comment', 'cordwp' ),
			__( 'Post a reply to a comment as the connected user. Returns the reply and a change_id for cordwp/undo (undo moves the reply to the trash).', 'cordwp' ),
			Registry::schema(
				array(
					'id'      => Shape::id( 'Comment to reply to.' ),
					'content' => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'id', 'content' )
			),
			array( self::class, 'reply' ),
			static function ( $input = array() ): bool {
				$comment = get_comment( (int) ( $input['id'] ?? 0 ) );
				if ( ! $comment instanceof WP_Comment ) {
					return current_user_can( 'moderate_comments' );
				}
				return current_user_can( 'moderate_comments' ) || current_user_can( 'edit_post', (int) $comment->comment_post_ID );
			},
			array(),
			Shape::write_out( $item['properties'] + array( 'will_reply' => array( 'type' => 'object' ) ) )
		);

		Registry::add(
			'cordwp/update-comment',
			__( 'Edit comment', 'cordwp' ),
			__( 'Change the text, author name or author website of a comment. Only fields you pass change. Returns a change_id for cordwp/undo.', 'cordwp' ),
			Registry::schema(
				array(
					'id'         => Shape::id( 'Comment id.' ),
					'content'    => array( 'type' => 'string' ),
					'author'     => array( 'type' => 'string' ),
					'author_url' => array( 'type' => 'string' ),
					'dry_run'    => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'update' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_comment', (int) ( $input['id'] ?? 0 ) ),
			array( 'idempotent' => true ),
			Shape::write_out( $item['properties'] + array( 'changed' => array( 'type' => 'object' ) ), array( 'id' ) )
		);
	}

	/** @return array<string, mixed> */
	private static function item_schema(): array {
		return Shape::out(
			array(
				'id'           => array( 'type' => 'integer' ),
				'post_id'      => array( 'type' => 'integer' ),
				'post_title'   => array( 'type' => 'string' ),
				'parent'       => array( 'type' => 'integer' ),
				'author'       => array( 'type' => 'string' ),
				'author_email' => array( 'type' => 'string' ),
				'author_url'   => array( 'type' => 'string' ),
				'content'      => array( 'type' => 'string' ),
				'status'       => array( 'type' => 'string' ),
				'type'         => array( 'type' => 'string' ),
				'date'         => Shape::maybe( 'string' ),
				'link'         => array( 'type' => 'string' ),
			),
			array( 'id', 'post_id', 'status' )
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function list( array $input = array() ): array {
		$status   = (string) ( $input['status'] ?? 'all' );
		$per_page = (int) ( $input['per_page'] ?? 20 );
		$page     = (int) ( $input['page'] ?? 1 );
		$map      = array(
			'all'      => 'all',
			'pending'  => 'hold',
			'approved' => 'approve',
			'spam'     => 'spam',
			'trash'    => 'trash',
		);
		$args     = array(
			'status'  => $map[ $status ] ?? 'all',
			'search'  => (string) ( $input['search'] ?? '' ),
			'type'    => '',
			'orderby' => 'comment_date_gmt',
			'order'   => 'DESC',
		);
		if ( ! empty( $input['post_id'] ) ) {
			$args['post_id'] = (int) $input['post_id'];
		}
		$total    = (int) get_comments( $args + array( 'count' => true ) );
		$comments = get_comments(
			$args + array(
				'number' => $per_page,
				'offset' => ( $page - 1 ) * $per_page,
			)
		);
		$items    = array();
		foreach ( (array) $comments as $comment ) {
			// Like the REST API: comments the user cannot edit (on another person's draft or
			// private post, for a role without those rights) are left out.
			if ( $comment instanceof WP_Comment && current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
				$items[] = self::item( $comment );
			}
		}
		return array(
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
			'items' => $items,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function moderate( array $input ) {
		$action = (string) $input['action'];
		$target = array(
			'approve'   => 'approved',
			'unapprove' => 'pending',
			'spam'      => 'spam',
			'trash'     => 'trash',
		)[ $action ];

		$plan = array();
		foreach ( array_unique( array_map( 'intval', (array) $input['ids'] ) ) as $id ) {
			$comment = get_comment( $id );
			if ( ! $comment instanceof WP_Comment ) {
				/* translators: %d: comment id. */
				return Shape::not_found( sprintf( __( 'No comment with id %d. Call cordwp/list-comments to find the right one.', 'cordwp' ), $id ) );
			}
			$plan[] = array(
				'id'     => $id,
				'before' => self::status( $comment->comment_approved ),
				'status' => $target,
			);
		}
		$todo = array_values( array_filter( $plan, static fn( array $p ): bool => $p['before'] !== $p['status'] ) );

		if ( ! $todo || ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => ! empty( $input['dry_run'] ),
				'action'   => $action,
				'comments' => $plan,
			) + ( $todo ? array() : array( 'message' => 'Nothing to change: the comments already have that status.' ) );
		}

		return Journal::write(
			'cordwp/moderate-comments',
			static function ( ChangeSet $cs ) use ( $todo, $plan, $action ) {
				foreach ( $todo as $step ) {
					$id = (int) $step['id'];
					foreach ( CoreTypes::COMMENT_TRASH_META as $key ) {
						$cs->meta_before( 'comment', $id, $key );
					}
					$cs->capture( 'comment', (string) $id );
					$done = self::set_status( $id, (string) $step['status'] );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
				}
				$out = array();
				foreach ( $plan as $step ) {
					clean_comment_cache( (int) $step['id'] );
					$comment = get_comment( (int) $step['id'] );
					$out[]   = array(
						'id'     => (int) $step['id'],
						'before' => $step['before'],
						'status' => $comment instanceof WP_Comment ? self::status( $comment->comment_approved ) : 'deleted',
					);
				}
				return array(
					'dry_run'  => false,
					'action'   => $action,
					'comments' => $out,
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reply( array $input ) {
		$parent = get_comment( (int) $input['id'] );
		if ( ! $parent instanceof WP_Comment ) {
			return Shape::not_found( __( 'No comment with that id. Call cordwp/list-comments to find the right one.', 'cordwp' ) );
		}
		$content = trim( (string) $input['content'] );
		if ( '' === $content ) {
			return Shape::bad( 'cordwp_empty', __( 'Write something to reply.', 'cordwp' ) );
		}
		if ( in_array( $parent->comment_approved, array( 'spam', 'trash' ), true ) ) {
			return Shape::bad( 'cordwp_bad_parent', __( 'You cannot reply to a comment in spam or trash. Approve it first with cordwp/moderate-comments, or reply to another comment.', 'cordwp' ) );
		}
		$user = wp_get_current_user();
		$data = array(
			'comment_post_ID'      => (int) $parent->comment_post_ID,
			'comment_parent'       => (int) $parent->comment_ID,
			'comment_content'      => $content,
			'comment_type'         => 'comment',
			'user_id'              => $user->ID,
			'comment_author'       => $user->display_name,
			'comment_author_email' => $user->user_email,
			'comment_author_url'   => $user->user_url,
		);

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'    => true,
				'will_reply' => array(
					'parent'  => (int) $parent->comment_ID,
					'post_id' => (int) $parent->comment_post_ID,
					'author'  => $user->display_name,
					'content' => $content,
				),
			);
		}

		return Journal::write(
			'cordwp/reply-to-comment',
			static function ( ChangeSet $cs ) use ( $data ) {
				$id = wp_new_comment( wp_slash( $data ), true );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				if ( ! $id ) {
					return new WP_Error( 'cordwp_write_failed', __( 'WordPress did not save the reply. Nothing was changed. Try once more; if it fails again, tell the user.', 'cordwp' ) );
				}
				$cs->object_created( 'comment', (string) $id );
				$comment = get_comment( (int) $id );
				return array( 'dry_run' => false ) + ( $comment instanceof WP_Comment ? self::item( $comment ) : array(
					'id'      => (int) $id,
					'post_id' => (int) $data['comment_post_ID'],
					'status'  => 'pending',
				) );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$comment = get_comment( (int) $input['id'] );
		if ( ! $comment instanceof WP_Comment ) {
			return Shape::not_found( __( 'No comment with that id. Call cordwp/list-comments to find the right one.', 'cordwp' ) );
		}
		$fields = array(
			'content'    => 'comment_content',
			'author'     => 'comment_author',
			'author_url' => 'comment_author_url',
		);
		$data   = array();
		$diff   = array();
		foreach ( $fields as $in => $field ) {
			if ( ! array_key_exists( $in, $input ) ) {
				continue;
			}
			$new = (string) $input[ $in ];
			if ( 'author_url' === $in && '' !== $new ) {
				$new = esc_url_raw( $new );
				if ( '' === $new ) {
					return Shape::bad( 'cordwp_bad_url', __( 'That website address is not valid.', 'cordwp' ) );
				}
			}
			if ( $new !== (string) $comment->{$field} ) {
				$data[ $field ] = $new;
				$diff[ $in ]    = array(
					'before' => Shape::clip( (string) $comment->{$field} ),
					'after'  => Shape::clip( $new ),
				);
			}
		}
		if ( isset( $data['comment_content'] ) && '' === trim( $data['comment_content'] ) ) {
			return Shape::bad( 'cordwp_empty', __( 'A comment needs some text. To remove it, use cordwp/moderate-comments with action trash.', 'cordwp' ) );
		}
		if ( ! $data ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => (object) array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			) + self::item( $comment );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => (int) $comment->comment_ID,
				'changed' => $diff,
			);
		}
		$id = (int) $comment->comment_ID;
		return Journal::write(
			'cordwp/update-comment',
			static function ( ChangeSet $cs ) use ( $id, $data, $diff ) {
				$cs->capture( 'comment', (string) $id );
				$result = wp_update_comment( wp_slash( $data + array( 'comment_ID' => $id ) ), true );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				clean_comment_cache( $id );
				$saved = get_comment( $id );
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + ( $saved instanceof WP_Comment ? self::item( $saved ) : array(
					'id'      => $id,
					'post_id' => 0,
					'status'  => 'deleted',
				) );
			}
		);
	}

	/**
	 * Sets a comment status with the WordPress API. Trash never deletes for good.
	 *
	 * @return true|WP_Error
	 */
	private static function set_status( int $id, string $status ) {
		if ( 'trash' === $status ) {
			return CoreTypes::comment_trash( (string) $id );
		}
		if ( 'spam' === $status ) {
			return wp_spam_comment( $id ) ? true : new WP_Error( 'cordwp_write_failed', __( 'Could not mark the comment as spam.', 'cordwp' ) );
		}
		$current = get_comment( $id );
		if ( $current instanceof WP_Comment && in_array( $current->comment_approved, array( 'trash', 'spam' ), true ) ) {
			// Coming out of trash or spam: clear the trash meta like wp_untrash_comment() does.
			delete_comment_meta( $id, '_wp_trash_meta_status' );
			delete_comment_meta( $id, '_wp_trash_meta_time' );
		}
		$done = wp_set_comment_status( $id, 'approved' === $status ? 'approve' : 'hold', true );
		return is_wp_error( $done ) ? $done : true;
	}

	/** Public status name for a comment_approved value. */
	private static function status( string $approved ): string {
		$found = array_search( $approved, self::STATUS, true );
		return false === $found ? $approved : (string) $found;
	}

	/**
	 * Public shape of a comment.
	 *
	 * @return array<string, mixed>
	 */
	private static function item( WP_Comment $comment ): array {
		$link = get_comment_link( $comment );
		return array(
			'id'           => (int) $comment->comment_ID,
			'post_id'      => (int) $comment->comment_post_ID,
			'post_title'   => (string) get_the_title( (int) $comment->comment_post_ID ),
			'parent'       => (int) $comment->comment_parent,
			'author'       => (string) $comment->comment_author,
			'author_email' => current_user_can( 'moderate_comments' ) ? (string) $comment->comment_author_email : '',
			'author_url'   => (string) $comment->comment_author_url,
			'content'      => (string) $comment->comment_content,
			'status'       => self::status( (string) $comment->comment_approved ),
			'type'         => (string) $comment->comment_type,
			'date'         => Shape::gmt_iso( (string) $comment->comment_date_gmt ),
			'link'         => is_string( $link ) ? $link : '',
		);
	}
}
