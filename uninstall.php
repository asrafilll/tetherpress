<?php
/**
 * Removes TetherPress tables and options when the plugin is deleted.
 *
 * @package TetherPress
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'changes', 'audit', 'rate' ) as $tetherpress_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tetherpress_{$tetherpress_table}" ); // phpcs:ignore WordPress.DB
}
foreach ( array( 'tetherpress_enabled', 'tetherpress_disabled_abilities', 'tetherpress_db_version', 'tetherpress_site_host', 'tetherpress_allowed_tiers', 'tetherpress_rate_limit', 'tetherpress_tier_overrides' ) as $tetherpress_option ) {
	delete_option( $tetherpress_option );
}
