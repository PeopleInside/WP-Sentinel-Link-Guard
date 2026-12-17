<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_I18n {

	/**
	 * Checks whether the active WordPress/user locale is Italian.
	 */
	public static function is_italian(): bool {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$locale = strtolower( (string) $locale );
		return str_starts_with( $locale, 'it' );
	}

	/**
	 * Returns Italian when WordPress locale is Italian, otherwise English.
	 */
	public static function t( string $it, string $en ): string {
		$text = self::is_italian() ? $it : $en;
		return (string) apply_filters( 'slg_translate', $text, $it, $en );
	}
}
