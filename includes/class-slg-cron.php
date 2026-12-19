<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Cron {

	public const SCAN_HOOK             = 'slg_scheduled_scan_hook';
	public const CONTINUE_HOOK         = 'slg_continue_scan_hook';
	public const PENDING_HOOK          = 'slg_pending_recheck_hook';
	public const PENDING_CONTINUE_HOOK = 'slg_pending_recheck_continue_hook';
	public const MAINT_HOOK            = 'slg_daily_maintenance_hook';

	public static function init(): void {
		add_filter( 'cron_schedules', array( self::class, 'register_schedules' ) );
		add_action( self::SCAN_HOOK, array( self::class, 'handle_scheduled_scan' ) );
		add_action( self::CONTINUE_HOOK, array( self::class, 'handle_continuation_scan' ) );
		add_action( self::PENDING_HOOK, array( self::class, 'handle_pending_recheck' ) );
		add_action( self::PENDING_CONTINUE_HOOK, array( self::class, 'handle_pending_continuation' ) );
		add_action( self::MAINT_HOOK, array( self::class, 'handle_daily_maintenance' ) );
	}

	public static function register_schedules( array $schedules ): array {
		$schedules['every_4_hours'] = array(
			'interval' => 4 * HOUR_IN_SECONDS,
			'display'  => SLG_I18n::t( 'Ogni 4 ore', 'Every 4 hours' ),
		);
		$schedules['every_6_hours'] = array(
			'interval' => 6 * HOUR_IN_SECONDS,
			'display'  => SLG_I18n::t( 'Ogni 6 ore', 'Every 6 hours' ),
		);
		$schedules['every_12_hours'] = array(
			'interval' => 12 * HOUR_IN_SECONDS,
			'display'  => SLG_I18n::t( 'Ogni 12 ore', 'Every 12 hours' ),
		);
		$schedules['every_2_days'] = array(
			'interval' => 48 * HOUR_IN_SECONDS,
			'display'  => SLG_I18n::t( 'Ogni 48 ore (2 giorni)', 'Every 48 hours (2 days)' ),
		);
		return $schedules;
	}

	public static function schedule_events(): void {
		$settings  = slg_get_settings();
		$frequency = sanitize_key( (string) $settings['scan_frequency'] );
		$re_sched  = sanitize_key( (string) ( $settings['pending_recheck_schedule'] ?? 'next_scan' ) );

		if ( ! wp_next_scheduled( self::SCAN_HOOK ) ) {
			wp_schedule_event( time() + 300, $frequency, self::SCAN_HOOK );
		}
		if ( 'next_scan' !== $re_sched && ! wp_next_scheduled( self::PENDING_HOOK ) ) {
			wp_schedule_event( time() + 900, $re_sched, self::PENDING_HOOK );
		} elseif ( 'next_scan' === $re_sched ) {
			wp_clear_scheduled_hook( self::PENDING_HOOK );
			wp_clear_scheduled_hook( self::PENDING_CONTINUE_HOOK );
		}
		if ( ! wp_next_scheduled( self::MAINT_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::MAINT_HOOK );
		}
	}

	public static function schedule_continuation(): void {
		if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CONTINUE_HOOK );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	public static function schedule_pending_continuation( int $after_id ): void {
		$args = array( max( 0, $after_id ) );
		if ( ! wp_next_scheduled( self::PENDING_CONTINUE_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 5, self::PENDING_CONTINUE_HOOK, $args );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	public static function reschedule_scan( string $frequency ): void {
		wp_clear_scheduled_hook( self::SCAN_HOOK );
		wp_schedule_event( time() + 300, sanitize_key( $frequency ), self::SCAN_HOOK );
	}

	public static function reschedule_pending_recheck( string $schedule ): void {
		wp_clear_scheduled_hook( self::PENDING_HOOK );
		wp_clear_scheduled_hook( self::PENDING_CONTINUE_HOOK );
		$clean = sanitize_key( $schedule );
		if ( in_array( $clean, array( 'every_6_hours', 'every_12_hours', 'daily', 'every_2_days' ), true ) ) {
			wp_schedule_event( time() + 900, $clean, self::PENDING_HOOK );
		}
	}

	public static function clear_events(): void {
		wp_clear_scheduled_hook( self::SCAN_HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		wp_clear_scheduled_hook( self::PENDING_HOOK );
		wp_clear_scheduled_hook( self::PENDING_CONTINUE_HOOK );
		wp_clear_scheduled_hook( self::MAINT_HOOK );
	}

	public static function handle_scheduled_scan(): void {
		$state = slg_get_runtime_state();
		if (
			'running' === (string) $state['scan_status']
			&& 'full' === (string) $state['scan_mode']
			&& ( time() - (int) $state['scan_started_at'] ) < ( 6 * HOUR_IN_SECONDS )
		) {
			// A scan is already in progress: resume it instead of restarting from zero.
			self::schedule_continuation();
			return;
		}
		SLG_Scanner::run_scan( 'cron', true );
	}

	public static function handle_continuation_scan(): void {
		SLG_Scanner::run_scan( 'cron_continue', false );
	}

	public static function handle_pending_recheck(): void {
		SLG_Scanner::recheck_pending_scheduled( 0, true );
	}

	public static function handle_pending_continuation( int $after_id = 0 ): void {
		SLG_Scanner::recheck_pending_scheduled( max( 0, $after_id ), false );
	}

	public static function handle_daily_maintenance(): void {
		$pruned = SLG_Logger::prune();
		if ( $pruned > 0 ) {
			SLG_Logger::log(
				'INFO',
				SLG_I18n::t( 'Manutenzione log', 'Log maintenance' ),
				sprintf( SLG_I18n::t( 'Rimosse %d voci di log scadute.', 'Removed %d expired log entries.' ), $pruned )
			);
		}
	}

	public static function get_schedule_summary(): array {
		$state        = slg_get_runtime_state();
		$next         = wp_next_scheduled( self::SCAN_HOOK );
		$next_pending = wp_next_scheduled( self::PENDING_HOOK );
		$mode         = (string) ( $state['scan_mode'] ?? 'idle' );

		if ( 'pending' === $mode || 'unverified' === $mode ) {
			$total = (int) $state['recheck_total'];
			$done  = (int) $state['recheck_processed'];
		} else {
			$total = (int) $state['scan_total_links'];
			$done  = (int) $state['scan_processed_links'];
		}
		$pct = $total > 0 ? (int) min( 100, round( ( $done / $total ) * 100 ) ) : 0;

		return array(
			'scan_status'             => (string) $state['scan_status'],
			'scan_mode'               => $mode,
			'scan_started_at'         => (int) $state['scan_started_at'],
			'scan_total_links'        => $total,
			'scan_processed_links'    => $done,
			'scan_percent'            => $pct,
			'recheck_total'           => (int) $state['recheck_total'],
			'recheck_processed'       => (int) $state['recheck_processed'],
			'recheck_healthy'         => (int) $state['recheck_healthy'],
			'recheck_waf'             => (int) $state['recheck_waf'],
			'recheck_still_pending'   => (int) $state['recheck_still_pending'],
			'last_notice'             => (string) $state['last_notice'],
			'last_scan_at'            => (int) $state['last_scan_at'],
			'last_scan_duration_ms'   => (int) $state['last_scan_duration_ms'],
			'next_scan_at'            => is_int( $next ) ? $next : 0,
			'next_pending_recheck_at' => is_int( $next_pending ) ? $next_pending : 0,
		);
	}

	/**
	 * Returns real-time grouped link status counts from the database.
	 */
	public static function get_link_counts(): array {
		global $wpdb;

		$table  = SLG_Database::links_table();
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) AS qty FROM {$table} GROUP BY status", OBJECT_K );
		if ( ! is_array( $counts ) ) {
			$counts = array();
		}

		$confirmed  = (int) ( $counts['confirmed_broken']->qty ?? 0 );
		$pending    = (int) ( $counts['pending_recheck']->qty ?? 0 );
		$waf        = (int) ( $counts['waf_protected']->qty ?? 0 );
		$healthy    = (int) ( $counts['healthy']->qty ?? 0 );
		$ignored    = (int) ( $counts['ignored']->qty ?? 0 );
		$unverified = (int) ( $counts['unverified']->qty ?? 0 );

		return array(
			'total'            => $confirmed + $pending + $waf + $healthy + $ignored + $unverified,
			'unverified'       => $unverified,
			'confirmed_broken' => $confirmed,
			'pending_recheck'  => $pending,
			'waf_protected'    => $waf,
			'healthy'          => $healthy,
			'ignored'          => $ignored,
		);
	}

	/**
	 * Returns full real-time status payload consumed by REST polling and JS live updates.
	 */
	public static function get_live_status_payload(): array {
		$summary  = self::get_schedule_summary();
		$counts   = self::get_link_counts();
		$date_fmt = SLG_I18n::is_italian() ? 'd/m/Y H:i' : 'Y-m-d H:i';

		$last_label = $summary['last_scan_at'] > 0
			? wp_date( $date_fmt, $summary['last_scan_at'] )
			: SLG_I18n::t( 'Nessuna scansione completata', 'No completed scan yet' );
		$next_label = $summary['next_scan_at'] > 0
			? wp_date( $date_fmt, $summary['next_scan_at'] )
			: SLG_I18n::t( 'Non pianificata', 'Not scheduled' );
		$next_pending_label = $summary['next_pending_recheck_at'] > 0
			? wp_date( $date_fmt, $summary['next_pending_recheck_at'] )
			: '';

		$is_running    = ( 'running' === $summary['scan_status'] );
		$is_pending    = ( 'pending' === $summary['scan_mode'] );
		$is_unverified = ( 'unverified' === $summary['scan_mode'] );

		if ( $is_running && $is_pending ) {
			$progress_title = SLG_I18n::t( 'Ricontrollo link in sospeso in corso', 'Pending link recheck in progress' );
			$subtitle       = sprintf(
				SLG_I18n::t(
					'Ricontrollo in sospeso: %d / %d link (%d%%) · Ultima completata: %s · Prossima pianificata: %s',
					'Pending recheck: %d / %d links (%d%%) · Last completed: %s · Next scheduled: %s'
				),
				$summary['scan_processed_links'],
				$summary['scan_total_links'],
				$summary['scan_percent'],
				$last_label,
				$next_label
			);
		} elseif ( $is_running && $is_unverified ) {
			$progress_title = SLG_I18n::t( 'Verifica link da verificare in corso', 'Unverified link check in progress' );
			$subtitle       = sprintf(
				SLG_I18n::t(
					'Verifica in corso: %d / %d link (%d%%) · Ultima completata: %s · Prossima pianificata: %s',
					'Checking unverified: %d / %d links (%d%%) · Last completed: %s · Next scheduled: %s'
				),
				$summary['scan_processed_links'],
				$summary['scan_total_links'],
				$summary['scan_percent'],
				$last_label,
				$next_label
			);
		} elseif ( $is_running ) {
			$progress_title = SLG_I18n::t( 'Scansione multi-blocco in corso', 'Multi-chunk scan in progress' );
			$subtitle       = sprintf(
				SLG_I18n::t(
					'Scansione in corso: %d / %d link (%d%%) · Ultima completata: %s · Prossima pianificata: %s',
					'Scan in progress: %d / %d links (%d%%) · Last completed: %s · Next scheduled: %s'
				),
				$summary['scan_processed_links'],
				$summary['scan_total_links'],
				$summary['scan_percent'],
				$last_label,
				$next_label
			);
		} else {
			$progress_title = SLG_I18n::t( 'Operazione completata', 'Operation completed' );
			$subtitle       = sprintf(
				SLG_I18n::t(
					'Ultima scansione completata: %s · Prossima pianificata: %s',
					'Last completed scan: %s · Next scheduled: %s'
				),
				$last_label,
				$next_label
			);
		}

		return array_merge(
			$summary,
			array(
				'counts'                    => $counts,
				'last_label'                => $last_label,
				'next_label'                => $next_label,
				'next_pending_label'        => $next_pending_label,
				'progress_title'            => $progress_title,
				'subtitle'                  => $subtitle,
				'browser_verify_candidates' => $is_running ? array() : SLG_Scanner::get_browser_verify_candidates(),
				'progress_text'             => sprintf(
					'%d / %d (%d%%)',
					$summary['scan_processed_links'],
					$summary['scan_total_links'],
					$summary['scan_percent']
				),
			)
		);
	}
}
