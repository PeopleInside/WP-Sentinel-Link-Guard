<?php
/**
 * Clean uninstall routine for Sentinel Link Guard.
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$slg_settings = get_option( 'slg_settings', array() );
$slg_purge    = is_array( $slg_settings ) && ! empty( $slg_settings['delete_data_on_uninstall'] );

wp_clear_scheduled_hook( 'slg_scheduled_scan_hook' );
wp_clear_scheduled_hook( 'slg_continue_scan_hook' );
wp_clear_scheduled_hook( 'slg_pending_recheck_hook' );
wp_clear_scheduled_hook( 'slg_pending_recheck_continue_hook' );
wp_clear_scheduled_hook( 'slg_daily_maintenance_hook' );

delete_transient( 'slg_scan_mutex' );
delete_transient( 'slg_stop_flag' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'slg\\_lock\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

if ( ! $slg_purge ) {
	return; // Preserve settings, links, logs and statistics.
}

delete_option( 'slg_settings' );
delete_option( 'slg_runtime_state' );
delete_option( 'slg_email_history' );
delete_option( 'slg_db_version' );
delete_transient( 'slg_scan_mutex' );
delete_transient( 'slg_stop_flag' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'slg\\_lock\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_site_transient( 'slg_github_release_cache' );

$tables = array(
	$wpdb->prefix . 'slg_links',
	$wpdb->prefix . 'slg_exceptions',
	$wpdb->prefix . 'slg_logs',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from trusted prefix.
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}
