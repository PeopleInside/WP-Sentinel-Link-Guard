<?php
/**
 * Clean uninstall routine for Sentinel Link Guard.
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

wp_clear_scheduled_hook( 'slg_scheduled_scan_hook' );
wp_clear_scheduled_hook( 'slg_continue_scan_hook' );
wp_clear_scheduled_hook( 'slg_pending_recheck_hook' );
wp_clear_scheduled_hook( 'slg_pending_recheck_continue_hook' );
wp_clear_scheduled_hook( 'slg_daily_maintenance_hook' );

delete_option( 'slg_settings' );
delete_option( 'slg_runtime_state' );
delete_option( 'slg_email_history' );
delete_option( 'slg_db_version' );
delete_transient( 'slg_scan_mutex' );
delete_transient( 'slg_stop_flag' );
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
