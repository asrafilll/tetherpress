<?php
/**
 * Runs when the plugin is deleted.
 *
 * Change history and settings are kept unless an administrator turned on
 * "Remove all data when deleting the plugin" (option tetherpress_remove_data = '1').
 *
 * @package TetherPress
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Cleans one site.
 */
function tetherpress_uninstall_site(): void {
	global $wpdb;

	foreach ( array( 'tetherpress_prune_history', 'tetherpress_weekly_email', 'tetherpress_oauth_cleanup' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Sign-in tokens are credentials: always remove them, even when history is kept.
	foreach ( array( 'oauth_clients', 'oauth_tokens' ) as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own tables.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tetherpress_{$table}" );
	}
	delete_option( 'tetherpress_oauth_db_version' );

	if ( '1' !== (string) get_option( 'tetherpress_remove_data', '0' ) ) {
		return;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'tetherpress_' ) . '%' ) );
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own tables, names read from SHOW TABLES.
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table ) . '`' );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
	$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'tetherpress_' ) . '%' ) );
	foreach ( $options as $option ) {
		delete_option( $option );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $tetherpress_site_id ) {
		switch_to_blog( (int) $tetherpress_site_id );
		tetherpress_uninstall_site();
		restore_current_blog();
	}
} else {
	tetherpress_uninstall_site();
}
