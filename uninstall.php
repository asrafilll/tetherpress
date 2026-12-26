<?php
/**
 * Runs when the plugin is deleted.
 *
 * Change history and settings are kept unless an administrator turned on
 * "Remove all data when deleting the plugin" (option cordwp_remove_data = '1').
 *
 * @package CordWP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Cleans one site.
 */
function cordwp_uninstall_site(): void {
	global $wpdb;

	foreach ( array( 'cordwp_prune_history', 'cordwp_weekly_email', 'cordwp_oauth_cleanup' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Sign-in tokens are credentials: always remove them, even when history is kept.
	foreach ( array( 'oauth_clients', 'oauth_tokens', 'oauth_codes' ) as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own tables.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'cordwp_' . $table ) );
	}
	delete_option( 'cordwp_oauth_db_version' );

	// Cached data (transients such as the OAuth client cache and the health check) goes too.
	foreach ( array( '_transient_cordwp_', '_transient_timeout_cordwp_' ) as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
		$cached = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( $cached as $option ) {
			delete_option( $option );
		}
	}

	if ( '1' !== (string) get_option( 'cordwp_remove_data', '0' ) ) {
		return;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'cordwp_' ) . '%' ) );
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own tables, names read from SHOW TABLES.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup.
	$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'cordwp_' ) . '%' ) );
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_metadata( 'user', 0, 'cordwp_dismissed_todos', '', true );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $cordwp_site_id ) {
		switch_to_blog( (int) $cordwp_site_id );
		cordwp_uninstall_site();
		restore_current_blog();
	}
} else {
	cordwp_uninstall_site();
}
