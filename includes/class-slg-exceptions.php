<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Exceptions {

	public const ALLOWED_TYPES = array( 'exact_url', 'domain', 'pattern', 'status_code' );

	public static function get_active_rules(): array {
		global $wpdb;
		$table = SLG_Database::exceptions_table();
		return $wpdb->get_results(
			"SELECT id, rule_type, rule_value, status_code_filter, reason, enabled, created_at FROM {$table} WHERE enabled = 1 ORDER BY id DESC",
			ARRAY_A
		) ?: array();
	}

	public static function get_all_rules(): array {
		global $wpdb;
		$table = SLG_Database::exceptions_table();
		return $wpdb->get_results(
			"SELECT id, rule_type, rule_value, status_code_filter, reason, enabled, created_at FROM {$table} ORDER BY id DESC",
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

	public static function add_rule( string $type, string $value, ?int $status_code_filter, string $reason ): int|false {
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
