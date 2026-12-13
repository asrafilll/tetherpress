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
 * more than once per request. Counting and audit live in Audit, on the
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

	/** @var array<string, string> Tier per ability name, captured at registration. */
	private static array $tiers = array();

	/** Most recent denial message, so the agent sees why instead of a generic error. */
	private static string $last_denial = '';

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

		$tier = self::tier( $name );

		if ( in_array( $name, Settings::disabled_abilities(), true ) ) {
			/* translators: %s: ability name. */
			return self::deny( sprintf( __( 'An administrator turned off %s on this site.', 'tetherpress' ), $name ) );
		}

		$allowed = Settings::allowed_tiers();
		if ( ! in_array( $tier, $allowed, true ) ) {
			return self::deny(
				sprintf(
					/* translators: 1: ability name, 2: tier, 3: allowed tiers. */
					__( '%1$s is a "%2$s" ability and this site only allows: %3$s. An administrator can allow it in TetherPress settings.', 'tetherpress' ),
					$name,
					$tier,
					implode( ', ', $allowed )
				)
			);
		}

		if ( RateLimit::is_exceeded( get_current_user_id() ) ) {
			return self::deny(
				sprintf(
					/* translators: %d: calls per minute. */
					__( 'Rate limit reached (%d calls a minute). Wait a minute and try again.', 'tetherpress' ),
					Settings::rate_limit_per_minute()
				)
			);
		}

		return true;
	}

	/**
	 * True when the current request comes from an agent rather than a person in wp-admin.
	 * Human cookie sessions are left alone so other plugins' own UI keeps working.
	 */
	public static function is_agent_request(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// WP-CLI already runs with full server access; gating it adds nothing.
			return (bool) apply_filters( 'tetherpress_gate_cli', false );
		}

		$is_agent = false;

		if ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) {
			$is_agent = true;
		}

		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( str_contains( $uri, '/' . rest_get_url_prefix() . '/mcp/' ) || str_starts_with( $route, '/mcp/' ) ) {
			$is_agent = true;
		}

		return (bool) apply_filters( 'tetherpress_is_agent_request', $is_agent );
	}

	public static function tier( string $name ): string {
		return self::$tiers[ $name ] ?? 'write';
	}

	/** @param array<string, mixed> $args */
	private static function tier_from_args( string $name, array $args ): string {
		$annotations = $args['meta']['annotations'] ?? array();
		$tier        = 'write';
		if ( ! empty( $annotations['destructive'] ) ) {
			$tier = 'manage';
		} elseif ( ! empty( $annotations['readonly'] ) ) {
			$tier = 'read';
		}

		$overrides = get_option( 'tetherpress_tier_overrides', array() );
		if ( is_array( $overrides ) && isset( $overrides[ $name ] ) && in_array( $overrides[ $name ], Settings::TIERS, true ) ) {
			$tier = $overrides[ $name ];
		}

		$tier = (string) apply_filters( 'tetherpress_ability_tier', $tier, $name, $args );
		return in_array( $tier, Settings::TIERS, true ) ? $tier : 'write';
	}

	private static function deny( string $message ): WP_Error {
		self::$last_denial = $message;
		return new WP_Error( 'tetherpress_denied', $message, array( 'status' => 403 ) );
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
		if ( $result instanceof WP_Error && 'ability_invalid_permissions' === $result->get_error_code() ) {
			return new WP_Error( 'tetherpress_denied', self::$last_denial );
		}
		if ( is_array( $result ) && false === ( $result['success'] ?? null ) && is_string( $result['error'] ?? null )
			&& str_contains( $result['error'], 'does not have necessary permission' ) ) {
			$result['error'] = self::$last_denial;
		}
		return $result;
	}
}
