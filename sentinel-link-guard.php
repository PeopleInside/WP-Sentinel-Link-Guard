<?php
/**
 * Plugin Name:       Sentinel Link Guard
 * Plugin URI:        https://github.com/PeopleInside/WP-Sentinel-Link-Guard
 * Description:       Production-ready anti-false-positive broken link monitor for WordPress 7.2 with chunked timeout-free scanning, multi-hour/day re-confirmation, selective email reports, default dashboard widget, exceptions manager, OS light/dark theme, GitHub auto-updates, and self-cleaning logs.
 * Version:           1.1.8
 * Requires at least: 7.2
 * Tested up to:      7.2
 * Requires PHP:      8.3
 * Author:            peopleinside
 * Author URI:        https://github.com/PeopleInside
 * Update URI:        https://github.com/PeopleInside/WP-Sentinel-Link-Guard
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sentinel-link-guard
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'SLG_VERSION', '1.1.8' );
define( 'SLG_PLUGIN_FILE', __FILE__ );
define( 'SLG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SLG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SLG_OPTION_KEY', 'slg_settings' );
define( 'SLG_STATE_KEY', 'slg_runtime_state' );
define( 'SLG_GITHUB_REPO', 'PeopleInside/WP-Sentinel-Link-Guard' );

require_once SLG_PLUGIN_DIR . 'includes/class-slg-i18n.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-database.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-logger.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-exceptions.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-scanner.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-mailer.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-cron.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-updater.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-dashboard-widget.php';
require_once SLG_PLUGIN_DIR . 'includes/class-slg-rest.php';
require_once SLG_PLUGIN_DIR . 'admin/class-slg-admin.php';

/**
 * Returns production-safe default settings.
 */
function slg_get_default_settings(): array {
	return array(
		'theme_preference'           => 'system', // 'system' | 'light' | 'dark'
		'dashboard_widget_enabled'   => true,     // Enabled by default on WP Dashboard
		'scan_frequency'             => 'weekly',    // 7 days
		'confirmation_window_hours'     => 168,         // 7 days re-confirmation before a link is reported broken
		'confirmation_window_is_custom' => false,       // Tracks explicit custom duration selection
		'pending_recheck_schedule'      => 'next_scan', // 'next_scan' | 'every_6_hours' | 'every_12_hours' | 'daily' | 'every_2_days'
		'min_consecutive_failures'      => 2,
		'head_to_get_fallback'       => true,
		'waf_grace_mode'             => true,
		'request_timeout_sec'        => 8,
		'host_throttle_ms'           => 150,
		'batch_size'                 => 40,       // Chunk size per <=18s pass (timeout-free)
		'email_enabled'              => true,
		'email_recipients'           => (string) get_option( 'admin_email', '' ),
		'email_only_after_confirm'   => true,
		'email_cooldown_hours'       => 4320,     // 180 days (6 months) minimum deduplication window
		'log_retention_days'         => 14,
		'log_max_entries'            => 500,
		'auto_clean_logs'            => true,
		'delete_data_on_uninstall'   => false,    // Keep links, settings and stats when the plugin is deleted
	);
}

/**
 * Loads saved settings merged with defaults.
 */
function slg_get_settings(): array {
	$saved = get_option( SLG_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, slg_get_default_settings() );
}

/**
 * Returns runtime scan progress and scheduling state.
 */
function slg_get_runtime_state(): array {
	$defaults = array(
		'scan_status'           => 'idle', // 'idle' | 'running'
		'scan_mode'             => 'idle', // 'idle' | 'full' | 'pending'
		'stop_requested'        => false,
		'current_cycle_id'      => 0,
		'scan_started_at'       => 0,
		'scan_total_links'      => 0,
		'scan_processed_links'  => 0,
		'recheck_total'         => 0,
		'recheck_processed'     => 0,
		'recheck_healthy'       => 0,
		'recheck_waf'           => 0,
		'recheck_still_pending' => 0,
		'last_notice'           => '',
		'last_scan_at'          => 0,
		'last_scan_duration_ms' => 0,
		'last_scan_trigger'     => '',
		'last_scan_checked'     => 0,
	);
	$state = get_option( SLG_STATE_KEY, array() );
	if ( ! is_array( $state ) ) {
		$state = array();
	}
	return wp_parse_args( $state, $defaults );
}

/**
 * Atomically-ish merges changes into the runtime state using a fresh read, so concurrent writers
 * (e.g. a Stop click) are never overwritten by a stale in-memory copy.
 */
function slg_update_runtime_state( array $changes ): array {
	wp_cache_delete( SLG_STATE_KEY, 'options' );
	$state = array_merge( slg_get_runtime_state(), $changes );
	update_option( SLG_STATE_KEY, $state, false );
	return $state;
}

register_activation_hook(
	__FILE__,
	static function (): void {
		SLG_Database::install();
		if ( false === get_option( SLG_OPTION_KEY, false ) ) {
			add_option( SLG_OPTION_KEY, slg_get_default_settings(), '', false );
		}
		if ( false === get_option( SLG_STATE_KEY, false ) ) {
			add_option( SLG_STATE_KEY, slg_get_runtime_state(), '', false );
		}
		add_filter( 'cron_schedules', array( SLG_Cron::class, 'register_schedules' ) );
		SLG_Cron::schedule_events();
		SLG_Logger::log(
			'INFO',
			SLG_I18n::t( 'Plugin attivato', 'Plugin activated' ),
			SLG_I18n::t(
				'Tabelle create e pianificazione WP-Cron inizializzata.',
				'Database tables created and WP-Cron schedule initialized.'
			)
		);
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		SLG_Cron::clear_events();
		SLG_Scanner::lock_clear( 'scan' );
		SLG_Logger::log(
			'INFO',
			SLG_I18n::t( 'Plugin disattivato', 'Plugin deactivated' ),
			SLG_I18n::t(
				'Hook pianificati rimossi in sicurezza.',
				'Scheduled cron hooks safely cleared.'
			)
		);
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		SLG_Cron::init();
		SLG_Database::maybe_upgrade();
		SLG_Scanner::init_hooks();
		SLG_Updater::init();
		SLG_Dashboard_Widget::init();
		SLG_Rest::init();
		if ( is_admin() ) {
			SLG_Admin::init();
		}
	}
);
