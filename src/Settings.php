<?php
/**
 * Site settings, stored as plain options so WP-CLI and the admin screens share them.
 *
 * Policy is allow-all: every ability is on until an administrator switches it off.
 * Read options through the getters here so every part of the plugin sees the same defaults.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP;

/**
 * Option names, defaults and typed getters.
 */
final class Settings {

	/** Option name => default value. Other parts of the plugin read these names. */
	public const DEFAULTS = array(
		'cordwp_enabled'            => '1',
		'cordwp_disabled_abilities' => array(),
		'cordwp_history_days'       => 90,
		'cordwp_show_reads'         => '0',
		'cordwp_connect_role'       => 'editor',
		'cordwp_remove_data'        => '0',
		'cordwp_dev_log'            => '0',
		'cordwp_weekly_email'       => '0',
		'cordwp_packs_disabled'     => array(),
	);

	/** Roles that may connect an AI app. */
	public const CONNECT_ROLES = array( 'editor', 'administrator' );

	/** Registers the options with sanitizers and defaults. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_settings' ) );
	}

	/** Calls register_setting() for every option. */
	public static function register_settings(): void {
		foreach ( self::DEFAULTS as $name => $default ) {
			register_setting(
				'cordwp',
				$name,
				array(
					'type'              => is_array( $default ) ? 'array' : ( is_int( $default ) ? 'integer' : 'string' ),
					'default'           => $default,
					'sanitize_callback' => static fn( $value ) => self::sanitize( $name, $value ),
					'show_in_rest'      => false,
				)
			);
		}
	}

	/** Adds the options that must exist from the start. */
	public static function activate(): void {
		add_option( 'cordwp_enabled', '1', '', false );
	}

	/**
	 * Cleans a value for one option.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	public static function sanitize( string $name, $value ) {
		switch ( $name ) {
			case 'cordwp_disabled_abilities':
			case 'cordwp_packs_disabled':
				$list = is_array( $value ) ? $value : array();
				return array_values( array_unique( array_filter( array_map( static fn( $v ): string => sanitize_text_field( (string) $v ), $list ) ) ) );
			case 'cordwp_history_days':
				return max( 1, min( 3650, (int) $value ) );
			case 'cordwp_connect_role':
				return in_array( $value, self::CONNECT_ROLES, true ) ? $value : 'editor';
			default:
				return ( '1' === (string) $value || true === $value ) ? '1' : '0';
		}
	}

	/**
	 * Value of one CordWP option, or its default.
	 *
	 * @param string $name Option name from DEFAULTS.
	 * @return mixed
	 */
	public static function get( string $name ) {
		$default = self::DEFAULTS[ $name ] ?? null;
		$value   = get_option( $name, $default );
		return false === $value && null !== $default ? $default : $value;
	}

	/** The master switch. When off, every agent call is refused. */
	public static function is_enabled(): bool {
		return '1' === (string) self::get( 'cordwp_enabled' );
	}

	/** @return string[] Ability names an admin switched off. */
	public static function disabled_abilities(): array {
		$list = self::get( 'cordwp_disabled_abilities' );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}

	/** Days of change history and activity to keep. */
	public static function history_days(): int {
		return max( 1, (int) self::get( 'cordwp_history_days' ) );
	}

	/** Whether the activity screen shows read-only calls. */
	public static function show_reads(): bool {
		return '1' === (string) self::get( 'cordwp_show_reads' );
	}

	/** Lowest role allowed to connect an AI app: editor or administrator. */
	public static function connect_role(): string {
		$role = (string) self::get( 'cordwp_connect_role' );
		return in_array( $role, self::CONNECT_ROLES, true ) ? $role : 'editor';
	}

	/** Whether deleting the plugin also deletes its tables and options. */
	public static function remove_data(): bool {
		return '1' === (string) self::get( 'cordwp_remove_data' );
	}

	/** Whether developer logging is on. */
	public static function dev_log(): bool {
		return '1' === (string) self::get( 'cordwp_dev_log' );
	}

	/** Whether the weekly summary email is on. */
	public static function weekly_email(): bool {
		return '1' === (string) self::get( 'cordwp_weekly_email' );
	}

	/** @return string[] Pack ids an admin switched off. */
	public static function packs_disabled(): array {
		$list = self::get( 'cordwp_packs_disabled' );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}
}
