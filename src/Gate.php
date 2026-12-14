<?php
/**
 * The one place every agent call passes through.
 *
 * It wraps the permission_callback of every registered ability (ours and other
 * plugins') via the core `wp_register_ability_args` filter. WordPress runs that
 * callback on every path: MCP tools, execute-ability, the Abilities REST API and
 * nested $ability->execute() calls. So policy cannot be skipped by switching
 * entry point or batching.
 *
 * The permission callback must stay free of side effects: mcp-adapter calls it
 * more than once per request. The activity log lives in Audit, on the
 * before/after execute actions, which fire exactly once per execution.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

use WP_Error;

final class Gate {

	/** mcp-adapter's dispatcher abilities. The ability they dispatch to is gated on its own. */
	private const DISPATCHERS = array(
		'mcp-adapter/discover-abilities',
		'mcp-adapter/get-ability-info',
		'mcp-adapter/execute-ability',
	);

	/** Labels for the activity log and the admin screen. They inform; they never block. */
	public const TIERS = array( 'read', 'write', 'manage' );

	/** @var array<string, string> Tier per ability name, captured at registration. */
	private static array $tiers = array();

	/** Most recent denial message, so the agent sees why instead of a generic error. */
	private static string $last_denial = '';

	/**
	 * Denials in this request, by ability name. Kept in memory only: permission
	 * callbacks must not write anything. Audit stores them once per request.
	 *
	 * @var array<string, string>
	 */
	private static array $denials = array();

	public static function register(): void {
		add_filter( 'wp_register_ability_args', array( self::class, 'wrap' ), PHP_INT_MAX, 2 );
		add_filter( 'mcp_adapter_tool_call_result', array( self::class, 'explain_denial' ), 10, 1 );
	}

	/**
	 * @param array<string, mixed> $args Ability args.
	 * @return array<string, mixed>
	 */
	public static function wrap( array $args, string $name ): array {
		self::$tiers[ $name ] = self::tier_from_args( $name, $args );

		$original = $args['permission_callback'] ?? null;

		$args['permission_callback'] = static function ( ...$params ) use ( $original, $name ) {
			$result = is_callable( $original ) ? $original( ...$params ) : false;
			if ( true !== $result ) {
				if ( ! is_wp_error( $result ) && self::is_agent_request() && ! in_array( $name, self::DISPATCHERS, true ) ) {
					// A bare "false" reaches the AI app as "Permission denied". Say why and what to do instead.
					self::note_denial( $name, __( 'The account this app uses doesn’t have the rights for this, or the item doesn’t exist.', 'tetherpress' ) );
					return self::not_allowed( $name );
				}
				self::note_denial( $name, is_wp_error( $result ) ? $result->get_error_message() : __( 'You do not have permission to do this.', 'tetherpress' ) );
				return $result;
			}
			return self::authorize( $name );
		};

		return $args;
	}

	/** @return true|WP_Error */
	public static function authorize( string $name ) {
		if ( ! self::is_agent_request() || in_array( $name, self::DISPATCHERS, true ) ) {
			return true;
		}

		if ( ! Settings::is_enabled() ) {
			self::note_denial( $name, self::reason_paused() );
			return self::deny( __( 'AI access is paused on this site, so nothing can be read or changed right now. Tell the user: an administrator can turn it back on in WordPress under TetherPress › Settings › AI access. Do not retry until then.', 'tetherpress' ) );
		}

		if ( in_array( $name, Settings::disabled_abilities(), true ) ) {
			self::note_denial( $name, self::reason_turned_off() );
			/* translators: %s: ability name. */
			return self::deny( sprintf( __( 'An administrator turned off %s on this site. Tell the user: it can be turned back on in WordPress under TetherPress › Abilities. Other tools still work.', 'tetherpress' ), $name ) );
		}

		return true;
	}

	/**
	 * True when the current request comes from an agent rather than a person in wp-admin.
	 * Human cookie sessions are left alone so other plugins' own UI keeps working.
	 */
	public static function is_agent_request(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// Plain WP-CLI commands are a person at a shell. `wp mcp-adapter serve`
			// is an agent talking MCP over STDIO, so the switches apply to it.
			return (bool) apply_filters( 'tetherpress_gate_cli', self::is_stdio_mcp() );
		}

		$is_agent = false;

		if ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) {
			$is_agent = true;
		}

		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only routing check.
		if ( str_contains( $uri, '/' . rest_get_url_prefix() . '/mcp/' ) || str_starts_with( $route, '/mcp/' ) ) {
			$is_agent = true;
		}

		return (bool) apply_filters( 'tetherpress_is_agent_request', $is_agent );
	}

	private static function is_stdio_mcp(): bool {
		// @phpstan-ignore function.impossibleType (WP-CLI is not in the stubs.)
		if ( ! class_exists( '\WP_CLI' ) || ! method_exists( '\WP_CLI', 'get_runner' ) ) {
			return false;
		}
		$args = \WP_CLI::get_runner()->arguments ?? array();
		return 'mcp-adapter' === ( $args[0] ?? '' );
	}

	public static function tier( string $name ): string {
		return self::$tiers[ $name ] ?? 'write';
	}

	/**
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $args Ability args.
	 */
	private static function tier_from_args( string $name, array $args ): string {
		$annotations = $args['meta']['annotations'] ?? array();
		$tier        = 'write';
		if ( ! empty( $annotations['destructive'] ) ) {
			$tier = 'manage';
		} elseif ( ! empty( $annotations['readonly'] ) ) {
			$tier = 'read';
		}

		$tier = (string) apply_filters( 'tetherpress_ability_tier', $tier, $name, $args );
		return in_array( $tier, self::TIERS, true ) ? $tier : 'write';
	}

	/** Activity-log reason for a call refused because AI access is paused. */
	public static function reason_paused(): string {
		return __( 'AI access is paused.', 'tetherpress' );
	}

	/** Activity-log reason for a call refused because an administrator turned it off. */
	public static function reason_turned_off(): string {
		return __( 'This is turned off in TetherPress.', 'tetherpress' );
	}

	/** The original permission check said no: explain it in words the AI app can pass on. */
	private static function not_allowed( string $name ): WP_Error {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			$message = __( 'The app is not signed in to this site. Connect it again from TetherPress › Connect an AI.', 'tetherpress' );
		} else {
			$message = sprintf(
				/* translators: 1: ability name, 2: person's display name. */
				__( 'Not allowed: %2$s, the WordPress user this app acts as, cannot run %1$s with this input. If the request names an id, check that it exists with a list tool first. Otherwise tell the user that someone with more rights in WordPress (for example an administrator) has to do it, or connect the app with their account.', 'tetherpress' ),
				$name,
				$user->display_name
			);
		}
		self::$last_denial = $message;
		return new WP_Error( 'tetherpress_not_allowed', $message, array( 'status' => 403 ) );
	}

	private static function deny( string $message ): WP_Error {
		self::$last_denial = $message;
		return new WP_Error( 'tetherpress_denied', $message, array( 'status' => 403 ) );
	}

	/** Remembers a refused agent call for the activity log (memory only). */
	private static function note_denial( string $name, string $message ): void {
		if ( in_array( $name, self::DISPATCHERS, true ) || ! self::is_agent_request() ) {
			return;
		}
		self::$denials[ $name ] = $message;
	}

	/**
	 * Agent calls refused in this request: ability name => reason.
	 *
	 * @return array<string, string>
	 */
	public static function denials(): array {
		return self::$denials;
	}

	/**
	 * Clears per-request state. For tests and long-running processes.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$denials     = array();
		self::$last_denial = '';
	}

	/**
	 * WP_Ability::execute() replaces permission errors with a generic message.
	 * Put the real reason back so the agent can tell the user what to change.
	 *
	 * @param mixed $result Tool result.
	 * @return mixed
	 */
	public static function explain_denial( $result ) {
		if ( '' === self::$last_denial ) {
			return $result;
		}
		$reason            = self::$last_denial;
		self::$last_denial = '';
		if ( $result instanceof WP_Error && 'ability_invalid_permissions' === $result->get_error_code() ) {
			return new WP_Error( 'tetherpress_denied', $reason );
		}
		if ( is_array( $result ) && false === ( $result['success'] ?? null ) && is_string( $result['error'] ?? null )
			&& str_contains( $result['error'], 'does not have necessary permission' ) ) {
			$result['error'] = $reason;
		}
		return $result;
	}
}
