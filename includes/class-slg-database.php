<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Database {

	public const DB_VERSION = '1.1.8';

	public static function links_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'slg_links';
	}

	public static function exceptions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'slg_exceptions';
	}

	public static function logs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'slg_logs';
	}

	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( 'slg_db_version', '' ) ) {
			self::install();
			SLG_Cron::schedule_events();
		}
	}

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$links   = self::links_table();
		$exc     = self::exceptions_table();
		$logs    = self::logs_table();

		$sql_links = "CREATE TABLE {$links} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(64) NOT NULL,
			url text NOT NULL,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			anchor_text varchar(255) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT 'unverified',
			http_code smallint(5) unsigned DEFAULT NULL,
			verification_method varchar(32) NOT NULL DEFAULT 'HEAD',
			latency_ms int(10) unsigned NOT NULL DEFAULT 0,
			waf_detected tinyint(1) NOT NULL DEFAULT 0,
			consecutive_failures smallint(5) unsigned NOT NULL DEFAULT 0,
			last_cycle_id bigint(20) unsigned NOT NULL DEFAULT 0,
			first_failed_at datetime DEFAULT NULL,
			last_checked_at datetime DEFAULT NULL,
			confirmed_at datetime DEFAULT NULL,
			email_reported_at datetime DEFAULT NULL,
			last_error varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY url_post_unique (url_hash, post_id),
			KEY status_idx (status),
			KEY cycle_idx (last_cycle_id),
			KEY confirmed_idx (confirmed_at),
			KEY last_checked_idx (last_checked_at)
		) {$charset};";

		$sql_exceptions = "CREATE TABLE {$exc} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			rule_type varchar(24) NOT NULL DEFAULT 'domain',
			rule_value varchar(500) NOT NULL,
			status_code_filter smallint(5) unsigned DEFAULT NULL,
			reason varchar(255) NOT NULL DEFAULT '',
			enabled tinyint(1) NOT NULL DEFAULT 1,
			expires_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY enabled_type_idx (enabled, rule_type),
			KEY expires_idx (expires_at)
		) {$charset};";

		$sql_logs = "CREATE TABLE {$logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			level varchar(16) NOT NULL DEFAULT 'INFO',
			event varchar(120) NOT NULL,
			details text NOT NULL,
			duration_ms int(10) unsigned DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY created_idx (created_at),
			KEY level_idx (level)
		) {$charset};";

		dbDelta( $sql_links );
		dbDelta( $sql_exceptions );
		dbDelta( $sql_logs );

		$prev_db_version = (string) get_option( 'slg_db_version', '' );
		$run_legacy_heal = ( '' === $prev_db_version || version_compare( $prev_db_version, '1.1.7', '<' ) );

		// Mark never-checked rows as 'unverified' instead of 'healthy' so dashboard metrics stay truthful.
		$wpdb->query( "UPDATE {$links} SET status = 'unverified' WHERE last_checked_at IS NULL AND status = 'healthy'" );

		// Self-heal links falsely flagged by prior versions (header callback regression, HTTP/2 resets, Chrome-TLS WAF EOF/502, 6s/10s timeouts, or Vercel 429).
		if ( $run_legacy_heal ) {
		$wpdb->query(
			"UPDATE {$links}
			 SET status = 'unverified',
			     consecutive_failures = 0,
			     last_cycle_id = 0,
			     first_failed_at = NULL,
			     confirmed_at = NULL,
			     last_error = ''
			 WHERE last_error LIKE '%Missing header/body separator%'
			    OR last_error LIKE '%cURL error 92%'
			    OR last_error LIKE '%unexpected eof%'
			    OR last_error LIKE '%6002 milliseconds%'
			    OR last_error LIKE '%10002 milliseconds%'
			    OR last_error = 'HTTP 429'
			    OR last_error = 'HTTP 502'"
		);
		}

		// Enforce minimum 6-month (4320 hours) email deduplication window on existing installs.
		$saved_settings = get_option( SLG_OPTION_KEY, array() );
		if ( is_array( $saved_settings ) && (int) ( $saved_settings['email_cooldown_hours'] ?? 0 ) < 4320 ) {
			$saved_settings['email_cooldown_hours'] = 4320;
			update_option( SLG_OPTION_KEY, $saved_settings, false );
		}

		// Reset any stuck running state on upgrade so the admin UI starts cleanly.
		$state = get_option( SLG_STATE_KEY, array() );
		if ( is_array( $state ) && ( $state['scan_status'] ?? '' ) === 'running' ) {
			$state['scan_status']           = 'idle';
			$state['scan_mode']             = 'idle';
			$state['stop_requested']        = false;
			$state['recheck_total']         = 0;
			$state['recheck_processed']     = 0;
			$state['recheck_healthy']       = 0;
			$state['recheck_waf']           = 0;
			$state['recheck_still_pending'] = 0;
			$state['last_notice']           = '';
			update_option( SLG_STATE_KEY, $state, false );
		}
		wp_clear_scheduled_hook( 'slg_continue_scan_hook' );
		wp_clear_scheduled_hook( 'slg_pending_recheck_continue_hook' );
		delete_transient( 'slg_scan_mutex' );
		delete_transient( 'slg_stop_flag' );
		SLG_Scanner::lock_clear( 'scan' );
		SLG_Scanner::lock_clear( 'mail' );

		// Remove noisy historical per-chunk progress log rows introduced by earlier versions.
		$wpdb->query(
			"DELETE FROM {$logs}
			 WHERE event IN ('Scansione in corso', 'Scan in progress')"
		);

		update_option( 'slg_db_version', self::DB_VERSION, false );
	}

	/**
	 * Resolves article/page title, post type label, public URL, and direct editor URL for any indexed link row.
	 */
	public static function get_link_source_context( array $row ): array {
		$post_id = (int) ( $row['post_id'] ?? 0 );
		$anchor  = trim( (string) ( $row['anchor_text'] ?? '' ) );

		if ( $post_id <= 0 ) {
			return array(
				'title'      => SLG_I18n::t( 'Sito principale', 'Main site' ),
				'type_label' => '',
				'public_url' => home_url( '/' ),
				'edit_url'   => admin_url(),
				'anchor'     => $anchor,
			);
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return array(
				'title'      => sprintf( '#%d', $post_id ),
				'type_label' => '',
				'public_url' => '',
				'edit_url'   => '',
				'anchor'     => $anchor,
			);
		}

		if ( 'nav_menu_item' === $post->post_type ) {
			return array(
				'title'      => SLG_I18n::t( 'Menu di navigazione', 'Navigation menu' ),
				'type_label' => SLG_I18n::t( 'Menu', 'Menu' ),
				'public_url' => home_url( '/' ),
				'edit_url'   => admin_url( 'nav-menus.php' ),
				'anchor'     => $anchor,
			);
		}

		$title    = trim( wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ) );
		$type_obj = get_post_type_object( $post->post_type );
		$type_lbl = ( $type_obj && isset( $type_obj->labels->singular_name ) ) ? (string) $type_obj->labels->singular_name : $post->post_type;
		$pub_url  = (string) get_permalink( $post );
		$edit_url = (string) get_edit_post_link( $post_id, 'raw' );
		if ( '' === $edit_url ) {
			$edit_url = admin_url( 'post.php?post=' . $post_id . '&action=edit' );
		}

		return array(
			'title'      => '' !== $title ? $title : sprintf( '#%d', $post_id ),
			'type_label' => $type_lbl,
			'public_url' => $pub_url,
			'edit_url'   => $edit_url,
			'anchor'     => $anchor,
		);
	}
}
