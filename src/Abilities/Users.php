<?php
/**
 * Users, read only: list and get.
 *
 * People who can list users (administrators) see usernames, emails, roles and sign-up dates.
 * Everyone else sees only people who published something, with public fields, like the REST API.
 * Password hashes, activation keys, sessions and application passwords are never returned.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use WP_Error;
use WP_User;

/**
 * User abilities.
 */
final class Users {

	/** Registers the abilities. */
	public static function register(): void {
		$user = Shape::out(
			array(
				'id'          => array( 'type' => 'integer' ),
				'name'        => array( 'type' => 'string' ),
				'slug'        => array( 'type' => 'string' ),
				'url'         => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'posts'       => array( 'type' => 'integer' ),
				'link'        => array( 'type' => 'string' ),
				'avatar'      => array( 'type' => 'string' ),
				'username'    => array( 'type' => 'string' ),
				'email'       => array( 'type' => 'string' ),
				'roles'       => Shape::list_of( array( 'type' => 'string' ) ),
				'registered'  => Shape::maybe( 'string' ),
				'is_me'       => array( 'type' => 'boolean' ),
			),
			array( 'id', 'name' )
		);

		Registry::add(
			'tetherpress/list-users',
			__( 'List users', 'tetherpress' ),
			__( 'List people on the site (authors and, for administrators, everyone with roles and emails). Read only.', 'tetherpress' ),
			Registry::schema(
				array(
					'search'   => array( 'type' => 'string' ),
					'role'     => array(
						'type'        => 'string',
						'description' => 'Only this role, like editor (administrators only).',
					),
					'per_page' => Shape::per_page(),
					'page'     => Shape::page(),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::paged( $user )
		);

		Registry::add(
			'tetherpress/get-user',
			__( 'Get user', 'tetherpress' ),
			__( 'Get one person by id, or yourself when no id is given. Read only.', 'tetherpress' ),
			Registry::schema( array( 'id' => Shape::id( 'User id. Default: the connected user.' ) ) ),
			array( self::class, 'get' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			$user
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function list( array $input = array() ): array {
		$full     = current_user_can( 'list_users' );
		$per_page = (int) ( $input['per_page'] ?? 20 );
		$args     = array(
			'number'  => $per_page,
			'paged'   => (int) ( $input['page'] ?? 1 ),
			'orderby' => 'display_name',
			'fields'  => 'all',
		);
		$search   = trim( (string) ( $input['search'] ?? '' ) );
		if ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = $full ? array( 'user_login', 'user_email', 'user_nicename', 'display_name' ) : array( 'user_nicename', 'display_name' );
		}
		if ( $full && ! empty( $input['role'] ) ) {
			$args['role'] = (string) $input['role'];
		}
		if ( ! $full ) {
			$args['has_published_posts'] = array_keys( get_post_types( array( 'public' => true ) ) );
		}
		$query = new \WP_User_Query( $args );
		$items = array();
		foreach ( (array) $query->get_results() as $user ) {
			if ( $user instanceof WP_User ) {
				$items[] = self::item( $user, $full );
			}
		}
		$total = (int) $query->get_total();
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
	public static function get( array $input = array() ) {
		$id   = (int) ( $input['id'] ?? get_current_user_id() );
		$user = get_userdata( $id );
		$me   = get_current_user_id() === $id;
		$full = $me || current_user_can( 'list_users' );
		if ( ! $user instanceof WP_User || ( ! $full && ! count_user_posts( $id, array_keys( get_post_types( array( 'public' => true ) ) ), true ) ) ) {
			return Shape::not_found( __( 'No user with that id, or the user has no published posts you can see. Call tetherpress/list-users to find the right one.', 'tetherpress' ) );
		}
		return self::item( $user, $full );
	}

	/**
	 * Public shape of a user. Never includes password hashes, keys or sessions.
	 *
	 * @return array<string, mixed>
	 */
	private static function item( WP_User $user, bool $full ): array {
		$out = array(
			'id'          => $user->ID,
			'name'        => (string) $user->display_name,
			'slug'        => (string) $user->user_nicename,
			'url'         => (string) $user->user_url,
			'description' => (string) $user->description,
			'posts'       => (int) count_user_posts( $user->ID, 'post', true ),
			'link'        => (string) get_author_posts_url( $user->ID, $user->user_nicename ),
			'avatar'      => (string) get_avatar_url( $user->ID ),
			'is_me'       => get_current_user_id() === $user->ID,
		);
		if ( $full ) {
			$out['username']   = (string) $user->user_login;
			$out['email']      = (string) $user->user_email;
			$out['roles']      = array_values( array_map( 'strval', $user->roles ) );
			$out['registered'] = Shape::gmt_iso( (string) $user->user_registered );
		}
		return $out;
	}
}
