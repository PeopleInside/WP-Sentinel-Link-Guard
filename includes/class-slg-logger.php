<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Logger {

	private const ALLOWED_LEVELS = array( 'INFO', 'WARN', 'ERROR', 'ALERT' );

	private static function substr_safe( string $text, int $length ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $length, 'UTF-8' );
		}
		return substr( $text, 0, $length );
	}

	public static function log( string $level, string $event, string $details, ?int $duration_ms = null ): void {
		global $wpdb;

		$level = strtoupper( sanitize_key( $level ) );
		if ( ! in_array( $level, self::ALLOWED_LEVELS, true ) ) {
			$level = 'INFO';
		}

		$clean_event   = self::substr_safe( sanitize_text_field( $event ), 120 );
		$clean_details = self::redact_sensitive_tokens( self::substr_safe( sanitize_textarea_field( $details ), 1000 ) );
		$table         = SLG_Database::logs_table();

		$data = array(
			'level'      => $level,
			'event'      => $clean_event,
			'details'    => $clean_details,
			'created_at' => current_time( 'mysql', true ),
		);
		$formats = array( '%s', '%s', '%s', '%s' );

		if ( null !== $duration_ms ) {
			$data['duration_ms'] = max( 0, $duration_ms );
			$formats[]           = '%d';
		}

		$wpdb->insert( $table, $data, $formats );

		if ( 1 === wp_rand( 1, 20 ) ) {
			self::prune();
		}
	}

	public static function prune( bool $force = false ): int {
		global $wpdb;

		$settings = slg_get_settings();
		if ( ! $force && empty( $settings['auto_clean_logs'] ) ) {
			return 0;
		}

		$table          = SLG_Database::logs_table();
		$retention_days = max( 1, min( 90, (int) $settings['log_retention_days'] ) );
		$max_rows       = max( 50, min( 5000, (int) $settings['log_max_entries'] ) );
		$deleted        = 0;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );
		$res    = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff )
		);
		if ( is_int( $res ) ) {
			$deleted += $res;
		}

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( $total > $max_rows ) {
			$excess = $total - $max_rows;
			$res2   = $wpdb->query(
				$wpdb->prepare( "DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $excess )
			);
			if ( is_int( $res2 ) ) {
				$deleted += $res2;
			}
		}

		return $deleted;
	}

	private static function redact_sensitive_tokens( string $text ): string {
		$text = (string) preg_replace( '#(https?://)([^/@\s]+@)#i', '$1[redacted]@', $text );
		return (string) preg_replace(
			'/([?&](?:token|key|auth|secret|password|sig|nonce)=)([^&\s]+)/i',
			'$1[redacted]',
			$text
		);
	}

	public static function get_recent( int $limit = 100, string $level = '' ): array {
		global $wpdb;
		$table = SLG_Database::logs_table();
		$limit = max( 1, min( 500, $limit ) );

		if ( '' !== $level && in_array( strtoupper( $level ), self::ALLOWED_LEVELS, true ) ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, level, event, details, duration_ms, created_at FROM {$table} WHERE level = %s ORDER BY id DESC LIMIT %d",
					strtoupper( $level ),
					$limit
				),
				ARRAY_A
			) ?: array();
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, level, event, details, duration_ms, created_at FROM {$table} ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		) ?: array();
	}
}
