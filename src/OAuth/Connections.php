<?php
/**
 * Every AI app connected to the site, for the Connected apps screen: OAuth sign-ins
 * and application passwords created by TetherPress (named "TetherPress: ...").
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables named from $wpdb->prefix; values are always prepared.

use WP_Application_Passwords;

final class Connections {

	public const KEY_PREFIX = 'TetherPress: ';

	/**
	 * @return array<int, array{id:string, type:string, client_name:string, user_id:int, user_name:string, created:string, last_used:?string, label:string}>
	 *         Newest first. Dates are UTC 'Y-m-d H:i:s'; last_used is null when never used.
	 */
	public static function all(): array {
		$all = array_merge( self::grants(), self::keys() );
		usort( $all, static fn( $a, $b ) => strcmp( $b['created'], $a['created'] ) );
		return $all;
	}

	/**
	 * Creates an application password named "TetherPress: <label>" for a user.
	 *
	 * @return array{password:string, id:string, error?:string} The password is shown once.
	 *         On failure both password and id are empty and error says why.
	 */
	public static function create_key( int $user_id, string $label ): array {
		$label = trim( wp_strip_all_tags( $label ) );
		if ( '' === $label ) {
			$label = __( 'AI app', 'tetherpress' );
		}
		if ( ! get_userdata( $user_id ) ) {
			return array(
				'password' => '',
				'id'       => '',
				'error'    => __( 'That user does not exist.', 'tetherpress' ),
			);
		}
		if ( ! wp_is_application_passwords_available_for_user( $user_id ) ) {
			return array(
				'password' => '',
				'id'       => '',
				'error'    => __( 'App keys are turned off on this site. Use the sign-in link instead.', 'tetherpress' ),
			);
		}
		$created = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => self::KEY_PREFIX . $label ) );
		if ( is_wp_error( $created ) ) {
			return array(
				'password' => '',
				'id'       => '',
				'error'    => $created->get_error_message(),
			);
		}
		return array(
			'password' => WP_Application_Passwords::chunk_password( $created[0] ),
			'id'       => 'key:' . $user_id . ':' . $created[1]['uuid'],
		);
	}

	/** Ends a connection by id from all(). Returns false when it does not exist. */
	public static function revoke( string $id ): bool {
		if ( preg_match( '/^oauth:([a-z0-9]{32})$/', $id, $m ) ) {
			return Tokens::revoke_grant( $m[1] );
		}
		if ( preg_match( '/^key:(\d+):([0-9a-f\-]{36})$/i', $id, $m ) ) {
			$item = WP_Application_Passwords::get_user_application_password( (int) $m[1], $m[2] );
			if ( ! $item || ! str_starts_with( (string) $item['name'], self::KEY_PREFIX ) ) {
				return false;
			}
			return true === WP_Application_Passwords::delete_application_password( (int) $m[1], $m[2] );
		}
		return false;
	}

	/** @return array<int, array{id:string, type:string, client_name:string, user_id:int, user_name:string, created:string, last_used:?string, label:string}> */
	private static function grants(): array {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT grant_id, client_id, user_id, MIN(created) AS created, MAX(last_used) AS last_used,
					SUM(CASE WHEN revoked = 0 AND refresh_expires > %s THEN 1 ELSE 0 END) AS live,
					SUM(CASE WHEN revoked = 2 THEN 1 ELSE 0 END) AS ended
				FROM ' . Schema::tokens() . ' GROUP BY grant_id, client_id, user_id ORDER BY created DESC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$now
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			if ( (int) $row['live'] < 1 || (int) $row['ended'] > 0 ) {
				continue;
			}
			$name  = Clients::name( (string) $row['client_id'] );
			$out[] = array(
				'id'          => 'oauth:' . $row['grant_id'],
				'type'        => 'oauth',
				'client_name' => $name,
				'user_id'     => (int) $row['user_id'],
				'user_name'   => self::user_name( (int) $row['user_id'] ),
				'created'     => (string) $row['created'],
				'last_used'   => $row['last_used'] ? (string) $row['last_used'] : null,
				'label'       => $name,
			);
		}
		return $out;
	}

	/** @return array<int, array{id:string, type:string, client_name:string, user_id:int, user_name:string, created:string, last_used:?string, label:string}> */
	private static function keys(): array {
		$user_ids = get_users(
			array(
				'meta_key'     => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => 500,
			)
		);
		$out      = array();
		foreach ( $user_ids as $user_id ) {
			foreach ( WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $item ) {
				$name = (string) $item['name'];
				if ( ! str_starts_with( $name, self::KEY_PREFIX ) ) {
					continue;
				}
				$label = substr( $name, strlen( self::KEY_PREFIX ) );
				$out[] = array(
					'id'          => 'key:' . (int) $user_id . ':' . $item['uuid'],
					'type'        => 'key',
					'client_name' => $label,
					'user_id'     => (int) $user_id,
					'user_name'   => self::user_name( (int) $user_id ),
					'created'     => gmdate( 'Y-m-d H:i:s', (int) $item['created'] ),
					'last_used'   => $item['last_used'] ? gmdate( 'Y-m-d H:i:s', (int) $item['last_used'] ) : null,
					'label'       => $label,
				);
			}
		}
		return $out;
	}

	private static function user_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		return $user ? $user->display_name : __( 'Deleted user', 'tetherpress' );
	}
}
