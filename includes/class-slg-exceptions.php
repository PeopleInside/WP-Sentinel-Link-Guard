<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Exceptions {

	public const ALLOWED_TYPES = array( 'exact_url', 'domain', 'pattern', 'status_code' );

	public static function get_active_rules(): array {
		global $wpdb;
		$table = SLG_Database::exceptions_table();
		$now   = current_time( 'mysql', true );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, rule_type, rule_value, status_code_filter, reason, enabled, expires_at, created_at
				 FROM {$table}
				 WHERE enabled = 1 AND (expires_at IS NULL OR expires_at > %s)
				 ORDER BY id DESC",
				$now
			),
			ARRAY_A
		) ?: array();
	}

	public static function get_all_rules(): array {
		global $wpdb;
		$table = SLG_Database::exceptions_table();
		return $wpdb->get_results(
			"SELECT id, rule_type, rule_value, status_code_filter, reason, enabled, expires_at, created_at FROM {$table} ORDER BY id DESC",
			ARRAY_A
		) ?: array();
	}

	public static function matches( string $url, ?int $http_code = null, ?array $rules = null ): bool {
		$rules = $rules ?? self::get_active_rules();
		if ( empty( $rules ) ) {
			return false;
		}

		$parsed_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$normalized  = untrailingslashit( strtolower( $url ) );

		foreach ( $rules as $rule ) {
			$type   = (string) ( $rule['rule_type'] ?? '' );
			$value  = strtolower( trim( (string) ( $rule['rule_value'] ?? '' ) ) );
			$filter = isset( $rule['status_code_filter'] ) && null !== $rule['status_code_filter']
				? (int) $rule['status_code_filter']
				: null;

			if ( null !== $filter && null !== $http_code && $filter !== $http_code ) {
				continue;
			}

			switch ( $type ) {
				case 'exact_url':
					if ( untrailingslashit( $value ) === $normalized ) {
						return true;
					}
					break;

				case 'domain':
					if ( '' !== $parsed_host && ( $parsed_host === $value || str_ends_with( $parsed_host, '.' . $value ) ) ) {
						return true;
					}
					break;

				case 'pattern':
					$quoted = preg_quote( $value, '#' );
					$regex  = '#^' . str_replace( '\*', '[^\s]*', $quoted ) . '$#i';
					if ( 1 === preg_match( $regex, $url ) ) {
						return true;
					}
					break;

				case 'status_code':
					if ( null !== $http_code && (int) $value === $http_code ) {
						return true;
					}
					break;
			}
		}

		return false;
	}

	public static function add_rule( string $type, string $value, ?int $status_code_filter, string $reason, ?string $expires_at = null ): int|false {
		global $wpdb;

		$type = sanitize_key( $type );
		if ( ! in_array( $type, self::ALLOWED_TYPES, true ) ) {
			return false;
		}

		$raw_value    = sanitize_text_field( trim( $value ) );
		$raw_reason   = sanitize_text_field( trim( $reason ) );
		$clean_value  = function_exists( 'mb_substr' ) ? mb_substr( $raw_value, 0, 500, 'UTF-8' ) : substr( $raw_value, 0, 500 );
		$clean_reason = function_exists( 'mb_substr' ) ? mb_substr( $raw_reason, 0, 255, 'UTF-8' ) : substr( $raw_reason, 0, 255 );
		if ( '' === $clean_value ) {
			return false;
		}

		$table  = SLG_Database::exceptions_table();
		$data   = array(
			'rule_type'  => $type,
			'rule_value' => $clean_value,
			'reason'     => $clean_reason,
			'enabled'    => 1,
			'created_at' => current_time( 'mysql', true ),
		);
		$formats = array( '%s', '%s', '%s', '%d', '%s' );

		if ( null !== $expires_at && '' !== $expires_at ) {
			$data['expires_at'] = $expires_at;
			$formats[]          = '%s';
		}

		if ( null !== $status_code_filter && $status_code_filter >= 100 && $status_code_filter <= 599 ) {
			$data['status_code_filter'] = $status_code_filter;
			$formats[]                  = '%d';
		}

		$result = $wpdb->insert( $table, $data, $formats );
		if ( false === $result ) {
			return false;
		}

		SLG_Logger::log(
			'INFO',
			SLG_I18n::t( 'Eccezione aggiunta', 'Exception rule added' ),
			sprintf( '%s: %s', $type, $clean_value )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Ignores a specific link row for a customizable number of hours (0 = permanent), creating/updating an exact_url exception rule.
	 */
	public static function add_temporary_url_ignore( int $link_id, int $duration_hours, string $reason = '' ): array|false {
		global $wpdb;
		if ( $link_id <= 0 ) {
			return false;
		}

		$links_table = SLG_Database::links_table();
		$row         = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$links_table} WHERE id = %d", $link_id ), ARRAY_A );
		if ( ! is_array( $row ) || empty( $row['url'] ) ) {
			return false;
		}

		$url         = (string) $row['url'];
		$hours       = max( 0, min( 43800, $duration_hours ) );
		$expires_at  = $hours > 0 ? gmdate( 'Y-m-d H:i:s', time() + ( $hours * HOUR_IN_SECONDS ) ) : null;
		$exc_table   = SLG_Database::exceptions_table();
		$clean_label = $hours > 0
			? sprintf( SLG_I18n::t( 'Ignorato temporaneamente (%d ore)', 'Temporarily ignored (%d hours)' ), $hours )
			: SLG_I18n::t( 'Ignorato permanentemente', 'Permanently ignored' );
		$final_reason = '' !== trim( $reason ) ? trim( $reason ) : $clean_label;

		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$exc_table} WHERE rule_type = 'exact_url' AND rule_value = %s ORDER BY id DESC LIMIT 1",
				$url
			)
		);

		if ( null !== $existing_id ) {
			$wpdb->update(
				$exc_table,
				array(
					'enabled'    => 1,
					'expires_at' => $expires_at,
					'reason'     => $final_reason,
				),
				array( 'id' => (int) $existing_id ),
				array( '%d', '%s', '%s' ),
				array( '%d' )
			);
			$rule_id = (int) $existing_id;
		} else {
			$rule_id = self::add_rule( 'exact_url', $url, null, $final_reason, $expires_at );
			if ( false === $rule_id ) {
				return false;
			}
		}

		$now_mysql = current_time( 'mysql', true );
		$wpdb->update(
			$links_table,
			array(
				'status'               => 'ignored',
				'consecutive_failures' => 0,
				'first_failed_at'      => null,
				'confirmed_at'         => null,
				'last_checked_at'      => $now_mysql,
				'last_error'           => $clean_label,
			),
			array( 'url_hash' => (string) $row['url_hash'] ),
			array( '%s', '%d', '%s', '%s', '%s', '%s' ),
			array( '%s' )
		);

		$notice = sprintf(
			SLG_I18n::t( 'Link ignorato (%s): %s', 'Link ignored (%s): %s' ),
			$hours > 0
				? ( $hours >= 24 && 0 === $hours % 24
					? sprintf( SLG_I18n::t( '%d giorni', '%d days' ), (int) ( $hours / 24 ) )
					: sprintf( SLG_I18n::t( '%d ore', '%d hours' ), $hours ) )
				: SLG_I18n::t( 'permanente', 'permanent' ),
			$url
		);
		$state                = slg_get_runtime_state();
		$state['last_notice'] = $notice;
		update_option( SLG_STATE_KEY, $state, false );

		SLG_Logger::log(
			'INFO',
			SLG_I18n::t( 'Link ignorato temporaneamente', 'Link ignored' ),
			$notice
		);

		return array(
			'rule_id'    => $rule_id,
			'url'        => $url,
			'expires_at' => $expires_at,
			'notice'     => $notice,
		);
	}

	/**
	 * Disables expired temporary exceptions and restores previously ignored links back to unverified if no active rule matches them.
	 */
	public static function reactivate_expired_rules(): int {
		global $wpdb;
		$exc_table   = SLG_Database::exceptions_table();
		$links_table = SLG_Database::links_table();
		$now         = current_time( 'mysql', true );

		$expired = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id FROM {$exc_table} WHERE enabled = 1 AND expires_at IS NOT NULL AND expires_at <= %s",
				$now
			),
			ARRAY_A
		);
		if ( empty( $expired ) ) {
			return 0;
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$exc_table} SET enabled = 0 WHERE enabled = 1 AND expires_at IS NOT NULL AND expires_at <= %s",
				$now
			)
		);

		$active_rules = self::get_active_rules();
		$ignored_rows = $wpdb->get_results(
			"SELECT id, url, http_code FROM {$links_table} WHERE status = 'ignored'",
			ARRAY_A
		) ?: array();

		$restored = 0;
		foreach ( $ignored_rows as $r ) {
			$code = isset( $r['http_code'] ) ? (int) $r['http_code'] : null;
			if ( ! self::matches( (string) $r['url'], $code, $active_rules ) ) {
				$wpdb->update(
					$links_table,
					array(
						'status'               => 'unverified',
						'consecutive_failures' => 0,
						'first_failed_at'      => null,
						'confirmed_at'         => null,
						'last_error'           => '',
					),
					array( 'id' => (int) $r['id'] ),
					array( '%s', '%d', '%s', '%s', '%s' ),
					array( '%d' )
				);
				++$restored;
			}
		}

		if ( $restored > 0 ) {
			SLG_Logger::log(
				'INFO',
				SLG_I18n::t( 'Eccezioni temporanee scadute', 'Temporary exceptions expired' ),
				sprintf( SLG_I18n::t( 'Ripristinati %d link in attesa di nuova verifica.', 'Restored %d links for re-verification.' ), $restored )
			);
		}

		return $restored;
	}

	public static function toggle_rule( int $id ): bool {
		global $wpdb;
		$table   = SLG_Database::exceptions_table();
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT enabled FROM {$table} WHERE id = %d", $id ) );
		if ( null === $current ) {
			return false;
		}
		$next = ( (int) $current === 1 ) ? 0 : 1;
		return false !== $wpdb->update( $table, array( 'enabled' => $next ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
	}

	public static function delete_rule( int $id ): bool {
		global $wpdb;
		$table = SLG_Database::exceptions_table();
		return false !== $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
	}
}
