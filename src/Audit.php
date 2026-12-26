<?php
/**
 * Activity log of agent calls: started, done, error or denied.
 *
 * Inputs are redacted and truncated before storage. Executions are tracked by
 * token, because WordPress does not fire wp_after_execute_ability when an ability
 * returns a WP_Error: such calls are closed as "error" by the execute wrapper, by
 * the MCP / REST result hooks, or at shutdown. Denials are noted in memory by the
 * Gate (permission callbacks stay side-effect free) and written here once per request.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP;

use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin log table.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Install::table(); values are prepared.

/**
 * Writes and reads the activity log.
 */
final class Audit {

	public const STATUSES = array( 'started', 'done', 'error', 'denied' );

	private const MAX_INPUT_BYTES = 4000;

	/** Key parts that mark a value as secret. "author" is not one of them. */
	private const SECRET_WORDS = array( 'pass', 'password', 'passwd', 'passphrase', 'pwd', 'secret', 'secrets', 'token', 'tokens', 'auth', 'authorization', 'cookie', 'cookies', 'salt', 'apikey', 'privatekey', 'accesskey', 'nonce', 'credential', 'credentials' );

	/** Two-part secret names, like api_key or private_key. */
	private const SECRET_PAIRS = array( 'api key', 'private key', 'access key', 'secret key', 'client secret', 'license key', 'app password', 'application password' );

	/**
	 * Executions in progress, innermost last.
	 *
	 * @var array<int, array{token: string, id: int, name: string, input: string}>
	 */
	private static array $open = array();

	/**
	 * Stack depth when each MCP tool call started.
	 *
	 * @var int[]
	 */
	private static array $tool_marks = array();

	/**
	 * Denials already written this request, by ability name.
	 *
	 * @var array<string, bool>
	 */
	private static array $denials_logged = array();

	private static ?string $detected_client = null;

	/** Hooks the log into the Abilities API, mcp-adapter and REST. */
	public static function register(): void {
		add_action( 'wp_before_execute_ability', array( self::class, 'before' ), 10, 2 );
		add_action( 'wp_after_execute_ability', array( self::class, 'after' ), 10, 3 );
		add_filter( 'wp_register_ability_args', array( self::class, 'wrap_execute' ), PHP_INT_MAX - 1, 2 );
		add_filter( 'mcp_adapter_pre_tool_call', array( self::class, 'tool_start' ), 1, 1 );
		add_filter( 'mcp_adapter_tool_call_result', array( self::class, 'tool_result' ), 20, 1 );
		add_filter( 'rest_post_dispatch', array( self::class, 'rest_result' ), 10, 3 );
		add_action( 'shutdown', array( self::class, 'shutdown' ), 0 );
	}

	/** Whether calls to this ability are logged in this request. */
	private static function tracked( string $name ): bool {
		return ! str_starts_with( $name, 'mcp-adapter/' ) && Gate::is_agent_request();
	}

	/**
	 * Logs the start of an execution.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 */
	public static function before( string $name, $input ): void {
		if ( ! self::tracked( $name ) ) {
			return;
		}
		$redacted     = self::redact( $input );
		self::$open[] = array(
			'token' => wp_generate_uuid4(),
			'id'    => self::insert( $name, 'started', '', $redacted ),
			'name'  => $name,
			'input' => $redacted,
		);
	}

	/**
	 * Marks the innermost open execution of this ability done. Anything opened
	 * after it and still open ended without a result.
	 *
	 * @param string $name   Ability name.
	 * @param mixed  $input  Input.
	 * @param mixed  $result Result.
	 */
	public static function after( string $name, $input, $result ): void {
		unset( $input, $result );
		$top = count( self::$open ) - 1;
		for ( $i = $top; $i >= 0; $i-- ) {
			if ( self::$open[ $i ]['name'] !== $name ) {
				continue;
			}
			self::close_from( $i + 1, __( 'Ended without a result.', 'cordwp' ) );
			self::finish( self::$open[ $i ]['token'], 'done', '' );
			return;
		}
	}

	/**
	 * Wraps every ability's execute callback so a WP_Error or exception is logged as an error.
	 *
	 * @param array<string, mixed> $args Ability args.
	 * @param string               $name Ability name.
	 * @return array<string, mixed>
	 */
	public static function wrap_execute( array $args, string $name ): array {
		$original = $args['execute_callback'] ?? null;
		if ( ! is_callable( $original ) ) {
			return $args;
		}
		$args['execute_callback'] = static function ( ...$params ) use ( $original, $name ) {
			$entry = end( self::$open );
			$token = ( $entry && $entry['name'] === $name ) ? $entry['token'] : null;
			try {
				$result = $original( ...$params );
			} catch ( \Throwable $e ) {
				if ( $token ) {
					self::finish( $token, 'error', $e->getMessage() );
				}
				throw $e;
			}
			if ( $token && is_wp_error( $result ) ) {
				self::finish( $token, 'error', $result->get_error_message() );
			}
			return $result;
		};
		return $args;
	}

	/**
	 * Remembers where an MCP tool call starts.
	 *
	 * @param mixed $args Tool args (returned unchanged).
	 * @return mixed
	 */
	public static function tool_start( $args ) {
		self::$tool_marks[] = count( self::$open );
		return $args;
	}

	/**
	 * Closes executions left open by an MCP tool call, using its result as the reason.
	 *
	 * @param mixed $result Tool result (returned unchanged).
	 * @return mixed
	 */
	public static function tool_result( $result ) {
		$mark = (int) array_pop( self::$tool_marks );
		self::close_from( $mark, self::error_text( $result ) );
		self::flush_denials();
		return $result;
	}

	/**
	 * Closes executions left open by a REST request (Abilities API run endpoint or the MCP route).
	 *
	 * @param mixed            $response Response (returned unchanged).
	 * @param \WP_REST_Server  $server   Server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function rest_result( $response, $server, $request ) {
		unset( $server );
		$route = $request instanceof \WP_REST_Request ? $request->get_route() : '';
		if ( str_starts_with( $route, '/wp-abilities/' ) || str_starts_with( $route, '/mcp/' ) ) {
			$reason = '';
			if ( $response instanceof \WP_REST_Response && $response->is_error() ) {
				$data   = $response->get_data();
				$reason = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : '';
			}
			self::close_from( 0, $reason );
			self::flush_denials();
		}
		return $response;
	}

	/** Closes anything still open when PHP stops (fatal error, timeout, exit). */
	public static function shutdown(): void {
		if ( self::$open ) {
			$error  = error_get_last();
			$reason = is_array( $error ) && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true )
				? $error['message']
				: __( 'The request ended before the call finished.', 'cordwp' );
			self::close_from( 0, $reason );
		}
		self::flush_denials();
	}

	/**
	 * Marks every open execution from stack index $mark upward as an error.
	 *
	 * @param int    $mark   Stack index.
	 * @param string $reason Error text.
	 */
	private static function close_from( int $mark, string $reason ): void {
		$reason = '' !== $reason ? $reason : __( 'Ended without a result.', 'cordwp' );
		foreach ( array_reverse( array_slice( self::$open, $mark ) ) as $entry ) {
			self::finish( $entry['token'], 'error', $reason );
		}
	}

	/**
	 * Error message from a tool or ability result, or ''.
	 *
	 * @param mixed $result Result.
	 */
	private static function error_text( $result ): string {
		if ( $result instanceof WP_Error ) {
			return $result->get_error_message();
		}
		if ( is_array( $result ) && false === ( $result['success'] ?? null ) && is_string( $result['error'] ?? null ) ) {
			return $result['error'];
		}
		return '';
	}

	/**
	 * Updates one open execution and drops it from the stack.
	 *
	 * @param string $token  Execution token.
	 * @param string $status done or error.
	 * @param string $detail Reason.
	 */
	private static function finish( string $token, string $status, string $detail ): void {
		foreach ( self::$open as $i => $entry ) {
			if ( $entry['token'] !== $token ) {
				continue;
			}
			array_splice( self::$open, $i, 1 );
			global $wpdb;
			$wpdb->update(
				Install::table( 'audit' ),
				array(
					'status' => $status,
					'detail' => self::cut( self::scrub( $detail ), 255 ),
				),
				array( 'id' => $entry['id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			if ( 'error' === $status ) {
				self::dev_log( 'failed', $entry['name'], $detail, $entry['input'] );
			}
			return;
		}//end foreach
	}

	/** Writes the Gate's denials for this request, once per ability. */
	public static function flush_denials(): void {
		foreach ( Gate::denials() as $name => $message ) {
			if ( isset( self::$denials_logged[ $name ] ) ) {
				continue;
			}
			self::$denials_logged[ $name ] = true;
			self::insert( $name, 'denied', $message, '' );
			self::dev_log( 'refused', $name, $message, '' );
		}
	}

	/**
	 * Writes one line per failed or refused call to the PHP error log when the
	 * "Developer log" setting is on. With WP_DEBUG_LOG the line lands in
	 * wp-content/debug.log; otherwise wherever PHP's error_log setting points.
	 *
	 * Example: [CordWP] failed cordwp/update-post | user 3 (dewi) | app Claude | No post with that id. … | input {"id":999}
	 *
	 * @param string $what   "failed" or "refused".
	 * @param string $name   Ability name.
	 * @param string $detail Reason.
	 * @param string $input  Redacted input JSON, or ''.
	 */
	private static function dev_log( string $what, string $name, string $detail, string $input ): void {
		if ( ! Settings::dev_log() ) {
			return;
		}
		$user  = wp_get_current_user();
		$parts = array(
			'[CordWP] ' . $what . ' ' . $name,
			$user->ID ? sprintf( 'user %d (%s)', $user->ID, $user->user_login ) : 'no user',
			'app ' . ( '' !== self::client() ? self::client() : 'unknown' ),
			'' !== $detail ? self::scrub( $detail ) : 'no reason given',
		);
		if ( '' !== $input && '[]' !== $input && 'null' !== $input ) {
			$parts[] = 'input ' . self::cut( $input, 1000 );
		}
		$line = (string) preg_replace( '/[\r\n]+/', ' ', implode( ' | ', $parts ) );
		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in developer log (Settings › Advanced).
	}

	/**
	 * Masks secrets that appear in free text: bearer tokens, CordWP tokens and
	 * application passwords. For error messages and summaries; inputs go through redact().
	 */
	public static function scrub( string $text ): string {
		$text = (string) preg_replace( '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 [redacted]', $text );
		$text = (string) preg_replace( '/\bcordwp_[acr]_[a-f0-9]{16,}\b/', '[redacted]', $text );
		return (string) preg_replace( '/\b[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}\b/', '[redacted]', $text );
	}

	/**
	 * Inserts one log row.
	 *
	 * @param string $name   Ability name.
	 * @param string $status Status.
	 * @param string $detail Reason.
	 * @param string $input  Redacted input JSON, or ''.
	 */
	private static function insert( string $name, string $status, string $detail, string $input ): int {
		global $wpdb;
		$wpdb->insert(
			Install::table( 'audit' ),
			array(
				'ability'    => $name,
				'tier'       => Gate::tier( $name ),
				'user_id'    => get_current_user_id(),
				'client'     => self::cut( self::client(), 191 ),
				'status'     => $status,
				'detail'     => self::cut( self::scrub( $detail ), 255 ),
				'input'      => $input,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Name of the AI app making this request, or ''.
	 *
	 * Reads the MCP client name that mcp-adapter stored for the session. The OAuth
	 * sign-in can supply a better name through the `cordwp_audit_client` filter.
	 */
	public static function client(): string {
		if ( null === self::$detected_client ) {
			self::$detected_client = self::detect_client();
		}
		/**
		 * Filters the AI app name recorded in the activity log and change history.
		 *
		 * @param string $client Detected MCP client name, or ''.
		 */
		return (string) apply_filters( 'cordwp_audit_client', self::$detected_client );
	}

	/** MCP clientInfo.name from the mcp-adapter session, or ''. */
	private static function detect_client(): string {
		$session = isset( $_SERVER['HTTP_MCP_SESSION_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_MCP_SESSION_ID'] ) ) : '';
		$user    = get_current_user_id();
		$class   = '\WP\MCP\Transport\Infrastructure\SessionManager';
		// @phpstan-ignore function.alreadyNarrowedType (The MCP Adapter plugin may load an older version.)
		if ( '' === $session || ! $user || ! is_callable( $class . '::get_all_user_sessions' ) ) {
			return '';
		}
		try {
			$sessions = $class::get_all_user_sessions( $user );
		} catch ( \Throwable $e ) {
			return '';
		}
		$name = $sessions[ $session ]['client_params']['clientInfo']['name'] ?? '';
		return is_string( $name ) ? self::cut( sanitize_text_field( $name ), 100 ) : '';
	}

	/**
	 * Clears per-request state. For tests and long-running processes.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$open            = array();
		self::$tool_marks      = array();
		self::$denials_logged  = array();
		self::$detected_client = null;
	}

	/**
	 * Redacted, truncated JSON of an input.
	 *
	 * @param mixed $input Input.
	 */
	public static function redact( $input ): string {
		$json = (string) wp_json_encode( self::mask( $input ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( strlen( $json ) > self::MAX_INPUT_BYTES ) {
			$json = mb_strcut( $json, 0, self::MAX_INPUT_BYTES, 'UTF-8' ) . '…[truncated]';
		}
		return $json;
	}

	/** Whether a key name looks like it holds a secret. */
	public static function is_secret_key( string $key ): bool {
		$snake = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key ) );
		$parts = array_values( array_filter( (array) preg_split( '/[^a-z0-9]+/', $snake ) ) );
		foreach ( $parts as $i => $part ) {
			if ( in_array( $part, self::SECRET_WORDS, true ) ) {
				return true;
			}
			if ( isset( $parts[ $i + 1 ] ) && in_array( $part . ' ' . $parts[ $i + 1 ], self::SECRET_PAIRS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function mask( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::is_secret_key( $key ) ) {
				$value[ $key ] = '[redacted]';
				continue;
			}
			$value[ $key ] = self::mask( $item );
		}
		return $value;
	}

	/** UTF-8 safe byte cut. */
	private static function cut( string $text, int $bytes ): string {
		return strlen( $text ) > $bytes ? mb_strcut( $text, 0, $bytes, 'UTF-8' ) : $text;
	}

	/* =============================================================== read */

	/**
	 * Activity rows, newest first.
	 *
	 * @param array<string, mixed> $filters user_id, ability, status, client, tier, hide_reads (bool),
	 *                                      date_from, date_to (site time), search, page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function recent( array $filters = array() ): array {
		global $wpdb;
		$table = Install::table( 'audit' );
		$where = array( '1=1' );
		$args  = array();

		if ( ! empty( $filters['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$args[]  = (int) $filters['user_id'];
		}
		foreach ( array( 'ability', 'status', 'client', 'tier' ) as $column ) {
			if ( isset( $filters[ $column ] ) && '' !== (string) $filters[ $column ] ) {
				$where[] = "{$column} = %s";
				$args[]  = (string) $filters[ $column ];
			}
		}
		if ( ! empty( $filters['hide_reads'] ) ) {
			$where[] = "tier <> 'read'";
		}
		foreach ( array(
			'date_from' => '>=',
			'date_to'   => '<=',
		) as $key => $op ) {
			if ( ! empty( $filters[ $key ] ) ) {
				$date = trim( (string) $filters[ $key ] );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
					$date .= 'date_to' === $key ? ' 23:59:59' : ' 00:00:00';
				}
				$where[] = "created_at {$op} %s";
				$args[]  = get_gmt_from_date( $date );
			}
		}
		if ( isset( $filters['search'] ) && '' !== trim( (string) $filters['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( trim( (string) $filters['search'] ) ) . '%';
			$where[] = '(ability LIKE %s OR detail LIKE %s OR input LIKE %s)';
			array_push( $args, $like, $like, $like );
		}

		$per_page  = max( 1, min( 100, (int) ( $filters['per_page'] ?? 20 ) ) );
		$page      = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$sql_where = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, array_merge( array( $table ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed fragments with placeholders; values go through prepare().
		$list_sql  = "SELECT * FROM %i WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( array( $table ), $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed fragments with placeholders; values go through prepare().

		return array(
			'items' => array_map( array( self::class, 'format' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Errors and denials since a time, newest first (at most 200).
	 *
	 * @param int $since_ts Unix timestamp.
	 * @return array<int, array<string, mixed>>
	 */
	public static function failures( int $since_ts ): array {
		global $wpdb;
		$table = Install::table( 'audit' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status IN (%s, %s) AND created_at >= %s ORDER BY id DESC LIMIT 200', $table, 'error', 'denied', gmdate( 'Y-m-d H:i:s', $since_ts ) ), ARRAY_A );
		return array_map( array( self::class, 'format' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private static function format( array $row ): array {
		$user = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : false;
		return array(
			'id'         => (int) $row['id'],
			'ability'    => (string) $row['ability'],
			'tier'       => (string) $row['tier'],
			'user_id'    => (int) $row['user_id'],
			'user_name'  => $user ? (string) $user->display_name : '',
			'client'     => (string) $row['client'],
			'status'     => (string) $row['status'],
			'detail'     => (string) $row['detail'],
			'input'      => (string) $row['input'],
			'created_at' => str_replace( ' ', 'T', (string) $row['created_at'] ) . 'Z',
		);
	}
}
