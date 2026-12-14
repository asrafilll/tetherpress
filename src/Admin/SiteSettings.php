<?php
/**
 * Settings screen values, stored as plain options so WP-CLI can manage them too.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Install;
use TetherPress\Packs\Packs;
use TetherPress\Settings;
use WP_Error;

final class SiteSettings {

	/** Screen field => option name. Values are cleaned by Settings::sanitize() on save. */
	private const FIELDS = array(
		'enabled'        => 'tetherpress_enabled',
		'connect_role'   => 'tetherpress_connect_role',
		'history_days'   => 'tetherpress_history_days',
		'show_reads'     => 'tetherpress_show_reads',
		'weekly_email'   => 'tetherpress_weekly_email',
		'dev_log'        => 'tetherpress_dev_log',
		'remove_data'    => 'tetherpress_remove_data',
		'packs_disabled' => 'tetherpress_packs_disabled',
	);

	/** History lengths offered on the History tab, in days. */
	public const HISTORY_DAYS = array( 30, 90, 180, 365, 3650 );

	/** @return array<string, mixed> */
	public static function get(): array {
		return array(
			'enabled'        => Settings::is_enabled(),
			'connect_role'   => Settings::connect_role(),
			'history_days'   => Settings::history_days(),
			'show_reads'     => Settings::show_reads(),
			'weekly_email'   => Settings::weekly_email(),
			'dev_log'        => Settings::dev_log(),
			'remove_data'    => Settings::remove_data(),
			'packs_disabled' => Settings::packs_disabled(),
		);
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
		if ( isset( $values['connect_role'] ) && ! in_array( $values['connect_role'], Settings::CONNECT_ROLES, true ) ) {
			return new WP_Error( 'tetherpress_bad_value', __( 'Pick Administrators, or Administrators and Editors.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		if ( isset( $values['history_days'] ) && ! in_array( (int) $values['history_days'], self::HISTORY_DAYS, true ) ) {
			return new WP_Error( 'tetherpress_bad_value', __( 'Pick one of the history lengths in the list.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		foreach ( $values as $field => $value ) {
			if ( ! isset( self::FIELDS[ $field ] ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}
			update_option( self::FIELDS[ $field ], Settings::sanitize( self::FIELDS[ $field ], $value ) );
		}
		return self::get();
	}

	/**
	 * Plugin packs for the "Plugin support" tab, from Packs::all(): plugin_active = the plugin
	 * was found, enabled = the pack is on (status active), status = active / not_installed / off.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function packs(): array {
		$out = array();
		foreach ( Packs::all() as $pack ) {
			$out[] = array(
				'id'            => $pack['id'],
				'name'          => $pack['label'],
				'description'   => $pack['description'],
				'plugin_active' => $pack['detected'],
				'enabled'       => Packs::STATUS_ACTIVE === $pack['status'],
				'status'        => $pack['status'],
				'abilities'     => $pack['abilities'],
			);
		}
		usort( $out, static fn( $a, $b ) => $a['plugin_active'] !== $b['plugin_active'] ? (int) $b['plugin_active'] <=> (int) $a['plugin_active'] : strcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/** Deletes every saved change and activity row. Nothing on the site changes, but those changes can no longer be undone. */
	public static function delete_history(): int {
		global $wpdb;
		$count = ChangeLog::total();
		foreach ( array( 'changes', 'audit' ) as $name ) {
			$table = Install::table( $name );
			$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table named from $wpdb->prefix.
		}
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
