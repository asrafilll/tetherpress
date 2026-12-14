<?php
/**
 * Settings screen values, stored as plain options so WP-CLI can manage them too.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Install;
use TetherPress\Settings;
use WP_Error;

final class SiteSettings {

	/** Field => [option name, default, type]. */
	private const FIELDS = array(
		'enabled'        => array( 'tetherpress_enabled', '1', 'bool' ),
		'connect_role'   => array( 'tetherpress_connect_role', 'editor', 'role' ),
		'history_days'   => array( 'tetherpress_history_days', 90, 'days' ),
		'show_reads'     => array( 'tetherpress_show_reads', '0', 'bool' ),
		'weekly_email'   => array( 'tetherpress_weekly_email', '0', 'bool' ),
		'dev_log'        => array( 'tetherpress_dev_log', '0', 'bool' ),
		'remove_data'    => array( 'tetherpress_remove_data', '0', 'bool' ),
		'packs_disabled' => array( 'tetherpress_packs_disabled', array(), 'list' ),
	);

	public const HISTORY_DAYS = array( 30, 90, 180, 365, 0 );

	/** @return array<string, mixed> */
	public static function get(): array {
		$out = array();
		foreach ( self::FIELDS as $field => [ $option, $default, $type ] ) {
			$value = get_option( $option, $default );
			switch ( $type ) {
				case 'bool':
					$out[ $field ] = '1' === (string) $value;
					break;
				case 'days':
					$out[ $field ] = (int) $value;
					break;
				case 'list':
					$out[ $field ] = is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : array();
					break;
				default:
					$out[ $field ] = 'administrator' === $value ? 'administrator' : 'editor';
			}
		}
		$out['enabled'] = Settings::is_enabled();
		return $out;
	}

	/** @return array<string, mixed> Settings plus what the screen shows next to them. */
	public static function screen(): array {
		$storage = ChangeLog::storage();
		return array(
			'settings' => self::get(),
			'history'  => array(
				'count' => $storage['count'],
				'size'  => size_format( max( 0, $storage['bytes'] ), 0 ),
			),
			'packs'    => self::packs(),
			'mcp_url'  => rest_url( 'mcp/tetherpress' ),
		);
	}

	/**
	 * Save some fields. Unknown fields are ignored; bad values are refused.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $values ) {
		foreach ( $values as $field => $value ) {
			if ( ! isset( self::FIELDS[ $field ] ) ) {
				continue;
			}
			[ $option, , $type ] = self::FIELDS[ $field ];
			switch ( $type ) {
				case 'bool':
					update_option( $option, rest_sanitize_boolean( $value ) ? '1' : '0' );
					break;
				case 'role':
					if ( ! in_array( $value, array( 'editor', 'administrator' ), true ) ) {
						return new WP_Error( 'tetherpress_bad_value', __( 'Pick Administrators, or Administrators and Editors.', 'tetherpress' ), array( 'status' => 400 ) );
					}
					update_option( $option, $value );
					break;
				case 'days':
					if ( ! in_array( (int) $value, self::HISTORY_DAYS, true ) ) {
						return new WP_Error( 'tetherpress_bad_value', __( 'Pick one of the history lengths in the list.', 'tetherpress' ), array( 'status' => 400 ) );
					}
					update_option( $option, (int) $value );
					break;
				case 'list':
					update_option( $option, array_values( array_unique( array_map( 'sanitize_key', (array) $value ) ) ) );
					break;
			}
		}
		return self::get();
	}

	/** @return array<int, array<string, mixed>> */
	public static function packs(): array {
		$disabled = self::get()['packs_disabled'];
		$out      = array();
		foreach ( (array) apply_filters( 'tetherpress_packs', array() ) as $pack ) {
			$pack = (array) $pack;
			if ( empty( $pack['id'] ) ) {
				continue;
			}
			$id     = (string) $pack['id'];
			$active = ! empty( $pack['plugin_active'] );
			$out[]  = array(
				'id'            => $id,
				'name'          => (string) ( $pack['name'] ?? $id ),
				'description'   => (string) ( $pack['description'] ?? '' ),
				'plugin_active' => $active,
				'enabled'       => $active && ! in_array( $id, $disabled, true ),
			);
		}
		usort( $out, static fn( $a, $b ) => ( (int) $b['plugin_active'] <=> (int) $a['plugin_active'] ) ?: strcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/** Deletes every saved change. Nothing on the site changes, but those changes can no longer be undone. */
	public static function delete_history(): int {
		global $wpdb;
		$count = ChangeLog::total();
		if ( method_exists( \TetherPress\Journal::class, 'purge' ) ) {
			\TetherPress\Journal::purge();
			return $count;
		}
		$wpdb->query( 'TRUNCATE TABLE ' . Install::table( 'changes' ) ); // phpcs:ignore WordPress.DB
		return $count;
	}

	/** @return array<string, mixed> */
	public static function export(): array {
		$settings = self::get();
		unset( $settings['remove_data'] );
		return array(
			'plugin'      => 'tetherpress',
			'version'     => defined( 'TETHERPRESS_VERSION' ) ? TETHERPRESS_VERSION : '',
			'exported_at' => gmdate( 'c' ),
			'settings'    => $settings + array( 'disabled_abilities' => Settings::disabled_abilities() ),
		);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|WP_Error
	 */
	public static function import( array $data ) {
		if ( 'tetherpress' !== ( $data['plugin'] ?? '' ) || ! is_array( $data['settings'] ?? null ) ) {
			return new WP_Error( 'tetherpress_bad_file', __( 'This isn’t a TetherPress settings file.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$settings = $data['settings'];
		unset( $settings['remove_data'] );
		$result = self::update( $settings );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $settings['disabled_abilities'] ) && is_array( $settings['disabled_abilities'] ) ) {
			update_option( 'tetherpress_disabled_abilities', array_values( array_map( 'strval', $settings['disabled_abilities'] ) ) );
		}
		return self::get();
	}
}
