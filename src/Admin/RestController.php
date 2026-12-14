<?php
/**
 * REST API for the admin app: /wp-json/tetherpress/v1/admin/*
 *
 * Only people in wp-admin may use it (cookie auth with the REST nonce). Requests
 * from AI apps are refused, so an app can never switch its own limits off.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Gate;
use TetherPress\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

final class RestController {

	public const NS = 'tetherpress/v1';

	public static function register_routes(): void {
		$read  = WP_REST_Server::READABLE;
		$write = WP_REST_Server::CREATABLE;

		self::route( '/admin/home', $read, 'home', 'activity' );
		self::route(
			'/admin/changes',
			$read,
			'changes',
			'activity',
			array(
				'app'      => array(
					'type'    => 'string',
					'default' => '',
				),
				'type'     => array(
					'type'    => 'string',
					'enum'    => ChangeLog::TYPES,
					'default' => 'all',
				),
				'range'    => array(
					'type'    => 'string',
					'enum'    => array_keys( ChangeLog::RANGES ),
					'default' => '7d',
				),
				'search'   => array(
					'type'    => 'string',
					'default' => '',
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => ChangeLog::PER_PAGE,
				),
				'format'   => array(
					'type'    => 'string',
					'enum'    => array( 'json', 'csv' ),
					'default' => 'json',
				),
			)
		);
		self::route( '/admin/changes/(?P<id>[a-z0-9-]{1,40})', $read, 'change', 'activity' );
		self::route(
			'/admin/changes/(?P<id>[a-z0-9-]{1,40})/undo',
			$write,
			'undo',
			'activity',
			array(
				'force' => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'only'  => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'string' ),
					'default' => array(),
				),
			)
		);
		self::route(
			'/admin/changes/(?P<id>[a-z0-9-]{1,40})/redo',
			$write,
			'redo',
			'activity',
			array(
				'redo_id' => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
		self::route( '/admin/todos/(?P<id>[a-z0-9-]{1,80})/dismiss', $write, 'dismiss', 'activity' );

		self::route( '/admin/abilities', $read, 'abilities', 'admin' );
		self::route(
			'/admin/abilities',
			$write,
			'abilities_update',
			'admin',
			array(
				'name'    => array( 'type' => 'string' ),
				'group'   => array( 'type' => 'string' ),
				'all'     => array( 'type' => 'boolean' ),
				'enabled' => array( 'type' => 'boolean' ),
				'seen'    => array( 'type' => 'boolean' ),
			)
		);

		self::route( '/admin/settings', $read, 'settings', 'admin' );
		self::route( '/admin/settings', $write, 'settings_update', 'admin' );
		self::route( '/admin/settings/history/delete', $write, 'history_delete', 'admin' );
		self::route( '/admin/settings/export', $read, 'settings_export', 'admin' );
		self::route( '/admin/settings/import', $write, 'settings_import', 'admin' );

		self::route( '/admin/connections', $read, 'connections', 'connect' );
		self::route( '/admin/connections/(?P<id>[A-Za-z0-9:_.-]{1,120})', WP_REST_Server::DELETABLE, 'disconnect', 'admin' );
		self::route(
			'/admin/connections/key',
			$write,
			'create_key',
			'connect',
			array(
				'label' => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
					'maxLength' => 100,
				),
			)
		);
		self::route( '/admin/connect/links', $read, 'links', 'connect' );

		self::route(
			'/admin/health',
			$read,
			'health',
			'admin',
			array(
				'fresh' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route( '/admin/health/fix/(?P<id>[a-z0-9_-]{1,60})', $write, 'health_fix', 'admin' );
		self::route( '/admin/health/unfix/(?P<id>[a-z0-9_-]{1,60})', $write, 'health_unfix', 'admin' );
	}

	/**
	 * Registers one admin route.
	 *
	 * @param string               $path     Route.
	 * @param string               $methods  HTTP methods.
	 * @param string               $callback Method on this class.
	 * @param string               $who      admin | connect | activity.
	 * @param array<string, mixed> $args     Route args.
	 */
	private static function route( string $path, string $methods, string $callback, string $who, array $args = array() ): void {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( self::class, $callback ),
				'permission_callback' => static fn() => self::allowed( $who ),
				'args'                => $args,
			)
		);
	}

	/** @return true|WP_Error */
	public static function allowed( string $who ) {
		if ( Gate::is_agent_request() ) {
			return new WP_Error( 'tetherpress_people_only', __( 'These settings can only be changed by a person in wp-admin.', 'tetherpress' ), array( 'status' => 403 ) );
		}
		$ok = match ( $who ) {
			'admin'    => Access::is_admin(),
			'connect'  => Access::can_connect(),
			default    => Access::can_view_activity(),
		};
		return $ok ? true : new WP_Error( 'rest_forbidden', __( 'You don’t have permission to do this.', 'tetherpress' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/** @return array<string, mixed> */
	public static function home(): array {
		$scope = Access::activity_scope();
		return array(
			'todos'         => Todos::all(),
			'latest'        => ChangeLog::list(
				array(
					'range'    => 'all',
					'per_page' => 10,
					'user_id'  => $scope,
				)
			)['items'],
			'total'         => ChangeLog::total( $scope ),
			'enabled'       => Settings::is_enabled(),
			'supports_redo' => true,
		);
	}

	/** @return array<string, mixed> */
	public static function changes( WP_REST_Request $req ): array {
		$filters = array(
			'app'      => (string) $req['app'],
			'type'     => (string) $req['type'],
			'range'    => (string) $req['range'],
			'search'   => (string) $req['search'],
			'page'     => (int) $req['page'],
			'per_page' => (int) $req['per_page'],
			'user_id'  => Access::activity_scope(),
		);

		if ( 'csv' === $req['format'] ) {
			$filters['page']     = 1;
			$filters['per_page'] = 100;
			$rows                = array( array( 'Time (UTC)', 'What', 'Detail', 'App', 'Person', 'Status', 'Change ID' ) );
			for ( $page = 1; $page <= 50; $page++ ) {
				$filters['page'] = $page;
				$batch           = ChangeLog::list( $filters );
				foreach ( $batch['items'] as $item ) {
					$rows[] = array( $item['created_at'], $item['title'], $item['detail'], $item['app']['name'], $item['user']['name'], self::status_word( $item ), $item['id'] );
				}
				if ( count( $batch['items'] ) < 100 ) {
					break;
				}
			}
			$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			foreach ( $rows as $row ) {
				fputcsv( $fh, array_map( array( self::class, 'csv_safe' ), $row ) );
			}
			rewind( $fh );
			$csv = (string) stream_get_contents( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return array(
				'filename' => 'tetherpress-activity-' . wp_date( 'Y-m-d' ) . '.csv',
				'csv'      => $csv,
			);
		}//end if

		$list = ChangeLog::list( $filters );
		$apps = array();
		foreach ( Apps::connections() as $c ) {
			if ( $filters['user_id'] && $c['user_id'] !== $filters['user_id'] ) {
				continue;
			}
			$apps[] = array(
				'value' => $c['id'],
				'label' => $c['app']['name'] . ( $c['user_name'] ? ' · ' . $c['user_name'] : '' ),
			);
		}
		return array(
			'items'         => $list['items'],
			'total'         => $list['total'],
			'page'          => $filters['page'],
			'per_page'      => $filters['per_page'],
			'all_time'      => ChangeLog::total( $filters['user_id'] ),
			'apps'          => $apps,
			'show_reads'    => Settings::show_reads(),
			'supports_redo' => true,
		);
	}

	/**
	 * Stops spreadsheet apps from running a cell as a formula.
	 *
	 * @param mixed $value Cell value.
	 */
	public static function csv_safe( $value ): string {
		$value = (string) $value;
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ? "'" . $value : $value;
	}

	/** @param array<string, mixed> $item */
	private static function status_word( array $item ): string {
		if ( 'failed' === $item['kind'] ) {
			return 'failed';
		}
		if ( 'no_undo' === $item['kind'] ) {
			return 'no undo';
		}
		if ( 'read' === $item['kind'] ) {
			return 'read';
		}
		return $item['undone'] ? 'undone' : 'saved';
	}

	/** @return array<string, mixed>|WP_Error */
	public static function change( WP_REST_Request $req ) {
		$detail = ChangeLog::detail( (string) $req['id'] );
		return is_wp_error( $detail ) ? $detail : $detail + array( 'supports_redo' => true );
	}

	/** @return array<string, mixed>|WP_Error */
	public static function undo( WP_REST_Request $req ) {
		$res = ChangeLog::undo(
			(string) $req['id'],
			array(
				'force' => (bool) $req['force'],
				'only'  => (array) $req['only'],
			)
		);
		if ( is_wp_error( $res ) && 'tetherpress_conflict' === $res->get_error_code() ) {
			$res->add_data(
				array(
					'status'    => 409,
					'conflicts' => ChangeLog::conflicts( (string) $req['id'] ),
				)
			);
		}
		return $res;
	}

	/** @return array<string, mixed>|WP_Error */
	public static function redo( WP_REST_Request $req ) {
		return ChangeLog::redo( (string) $req['id'], (string) $req['redo_id'] );
	}

	/** @return array<string, bool> */
	public static function dismiss( WP_REST_Request $req ): array {
		Todos::dismiss( (string) $req['id'] );
		return array( 'ok' => true );
	}

	/** @return array<string, mixed> */
	public static function abilities(): array {
		return AbilityList::all();
	}

	/** @return array<string, mixed> */
	public static function abilities_update( WP_REST_Request $req ): array {
		if ( $req['seen'] ) {
			AbilityList::mark_seen();
		} else {
			AbilityList::toggle(
				array(
					'name'    => (string) $req['name'],
					'group'   => (string) $req['group'],
					'all'     => (bool) $req['all'],
					'enabled' => (bool) $req['enabled'],
				)
			);
		}
		return AbilityList::all();
	}

	/** @return array<string, mixed> */
	public static function settings(): array {
		return SiteSettings::screen();
	}

	/** @return array<string, mixed>|WP_Error */
	public static function settings_update( WP_REST_Request $req ) {
		$params = (array) $req->get_json_params();
		$res    = SiteSettings::update( $params );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return SiteSettings::screen();
	}

	/** @return array<string, mixed> */
	public static function history_delete(): array {
		$count = SiteSettings::delete_history();
		return array(
			'deleted' => $count,
		) + SiteSettings::screen();
	}

	/** @return array<string, mixed> */
	public static function settings_export(): array {
		return SiteSettings::export();
	}

	/** @return array<string, mixed>|WP_Error */
	public static function settings_import( WP_REST_Request $req ) {
		$res = SiteSettings::import( (array) $req->get_json_params() );
		return is_wp_error( $res ) ? $res : SiteSettings::screen();
	}

	/** @return array<string, mixed> */
	public static function connections(): array {
		$items = Apps::connections();
		if ( ! Access::is_admin() ) {
			$me    = get_current_user_id();
			$items = array_values( array_filter( $items, static fn( $c ) => $c['user_id'] === $me ) );
		}
		foreach ( $items as &$c ) {
			$c['status'] = self::conn_status( $c['last_used'] );
			$c['ago']    = Time::ago( $c['last_used'] );
		}
		unset( $c );
		return array(
			'items' => $items,
		);
	}

	private static function conn_status( ?int $last ): string {
		if ( ! $last ) {
			return 'never';
		}
		$diff = time() - $last;
		if ( $diff < 10 * MINUTE_IN_SECONDS ) {
			return 'active';
		}
		return $diff > 30 * DAY_IN_SECONDS ? 'stale' : 'recent';
	}

	/** @return array<string, mixed>|WP_Error */
	public static function disconnect( WP_REST_Request $req ) {
		$conn = Apps::find( (string) $req['id'] );
		$res  = Apps::revoke( (string) $req['id'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'ok'   => true,
			'name' => $conn ? $conn['app']['name'] : '',
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public static function create_key( WP_REST_Request $req ) {
		$label = sanitize_text_field( (string) $req['label'] );
		if ( '' === $label ) {
			return new WP_Error( 'tetherpress_bad_value', __( 'Give the key a name, like “Zed on my laptop”.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$res = Apps::create_key( get_current_user_id(), $label );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'id'       => (string) ( $res['id'] ?? '' ),
			'password' => (string) ( $res['password'] ?? '' ),
			'username' => wp_get_current_user()->user_login,
		);
	}

	/** @return array<string, mixed> */
	public static function links(): array {
		return ConnectLinks::all();
	}

	/** @return array<string, mixed> */
	public static function health( WP_REST_Request $req ): array {
		return Health::checks( (bool) $req['fresh'] );
	}

	/** @return array<string, mixed>|WP_Error */
	public static function health_fix( WP_REST_Request $req ) {
		$res = Health::fix( (string) $req['id'] );
		return is_wp_error( $res ) ? $res : Health::checks( true );
	}

	/** @return array<string, mixed>|WP_Error */
	public static function health_unfix( WP_REST_Request $req ) {
		$res = Health::unfix( (string) $req['id'] );
		return is_wp_error( $res ) ? $res : Health::checks( true );
	}
}
