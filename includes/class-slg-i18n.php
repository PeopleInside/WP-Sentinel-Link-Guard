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

	/**
	 * Standard re-confirmation window presets (in hours).
	 *
	 * @return array<int, string>
	 */
	public static function get_confirmation_window_presets(): array {
		return array(
			24  => self::t( '24 ore (1 giorno)', '24 hours (1 day)' ),
			48  => self::t( '48 ore (2 giorni)', '48 hours (2 days)' ),
			72  => self::t( '72 ore (3 giorni)', '72 hours (3 days)' ),
			168 => self::t( '7 giorni (168 ore)', '7 days (168 hours)' ),
			336 => self::t( '14 giorni (336 ore)', '14 days (336 hours)' ),
			720 => self::t( '30 giorni (720 ore)', '30 days (720 hours)' ),
		);
	}

	/**
	 * Returns true when the active re-confirmation window is a custom period (explicitly chosen or non-preset value).
	 */
	public static function is_custom_confirmation_window( array $settings ): bool {
		$hours   = max( 1, (int) ( $settings['confirmation_window_hours'] ?? 24 ) );
		$presets = array_keys( self::get_confirmation_window_presets() );
		if ( ! in_array( $hours, $presets, true ) ) {
			return true;
		}
		return ! empty( $settings['confirmation_window_is_custom'] );
	}

	/**
	 * Formats an hour count into a clear human-readable duration (IT / EN).
	 */
	public static function format_confirmation_window( int $hours ): string {
		$hours = max( 1, $hours );
		if ( 24 === $hours ) {
			return self::t( '24 ore (1 giorno)', '24 hours (1 day)' );
		}
		if ( 48 === $hours ) {
			return self::t( '48 ore (2 giorni)', '48 hours (2 days)' );
		}
		if ( 72 === $hours ) {
			return self::t( '72 ore (3 giorni)', '72 hours (3 days)' );
		}
		if ( 0 === $hours % 24 ) {
			$days = (int) ( $hours / 24 );
			return sprintf(
				self::t( '%d giorni (%d ore)', '%d days (%d hours)' ),
				$days,
				$hours
			);
		}
		if ( 1 === $hours ) {
			return self::t( '1 ora', '1 hour' );
		}
		if ( $hours > 24 ) {
			$days     = (int) floor( $hours / 24 );
			$rem_h    = $hours % 24;
			$day_lbl  = 1 === $days ? self::t( 'giorno', 'day' ) : self::t( 'giorni', 'days' );
			$hour_lbl = 1 === $rem_h ? self::t( 'ora', 'hour' ) : self::t( 'ore', 'hours' );
			return sprintf(
				self::t( '%d ore (%d %s e %d %s)', '%d hours (%d %s and %d %s)' ),
				$hours,
				$days,
				$day_lbl,
				$rem_h,
				$hour_lbl
			);
		}
		return sprintf( self::t( '%d ore', '%d hours' ), $hours );
	}

	/**
	 * Formats the configured automatic scan frequency into a readable label.
	 */
	public static function format_scan_frequency( string $frequency ): string {
		return match ( sanitize_key( $frequency ) ) {
			'every_4_hours'  => self::t( 'ogni 4 ore', 'every 4 hours' ),
			'every_6_hours'  => self::t( 'ogni 6 ore', 'every 6 hours' ),
			'every_12_hours' => self::t( 'ogni 12 ore', 'every 12 hours' ),
			'daily'          => self::t( 'una volta al giorno', 'once daily' ),
			'weekly'         => self::t( 'una volta a settimana', 'once weekly' ),
			default          => self::t( 'ogni 6 ore', 'every 6 hours' ),
		};
	}

	/**
	 * Formats elapsed waiting time for a pending_recheck link against the configured window.
	 */
	public static function format_pending_elapsed( string $first_failed_at, int $window_hours ): string {
		if ( '' === trim( $first_failed_at ) ) {
			return '';
		}
		$first_ts = strtotime( $first_failed_at . ' UTC' );
		if ( false === $first_ts || $first_ts <= 0 ) {
			return '';
		}
		$elapsed_h = max( 0, (int) floor( ( time() - $first_ts ) / HOUR_IN_SECONDS ) );
		$window_h  = max( 1, $window_hours );
		$rem_h     = max( 0, $window_h - $elapsed_h );

		$fmt_short = static function ( int $h ): string {
			if ( $h >= 48 && 0 === $h % 24 ) {
				return ( (int) ( $h / 24 ) ) . 'g';
			}
			return $h . 'h';
		};
		$fmt_short_en = static function ( int $h ): string {
			if ( $h >= 48 && 0 === $h % 24 ) {
				return ( (int) ( $h / 24 ) ) . 'd';
			}
			return $h . 'h';
		};

		$elapsed_str = self::is_italian() ? $fmt_short( $elapsed_h ) : $fmt_short_en( $elapsed_h );
		$window_str  = self::is_italian() ? $fmt_short( $window_h ) : $fmt_short_en( $window_h );

		if ( $rem_h > 0 ) {
			$rem_str = self::is_italian() ? $fmt_short( $rem_h ) : $fmt_short_en( $rem_h );
			return sprintf(
				self::t( 'attesa: %s / %s (mancano %s)', 'waiting: %s / %s (%s left)' ),
				$elapsed_str,
				$window_str,
				$rem_str
			);
		}
		return sprintf(
			self::t( 'attesa: %s / %s (soglia raggiunta)', 'waiting: %s / %s (threshold reached)' ),
			$elapsed_str,
			$window_str
		);
	}

	/**
	 * Converts a WP-Cron schedule slug into hours.
	 */
	public static function get_frequency_hours( string $frequency ): int {
		return match ( sanitize_key( $frequency ) ) {
			'every_4_hours'  => 4,
			'every_6_hours'  => 6,
			'every_12_hours' => 12,
			'daily'          => 24,
			'every_2_days'   => 48,
			'weekly'         => 168,
			default          => 6,
		};
	}

	/**
	 * Available scheduling modes for re-checking links in pending_recheck status.
	 *
	 * @return array<string, string>
	 */
	public static function get_pending_recheck_schedules(): array {
		return array(
			'next_scan'      => self::t( 'Alla prossima scansione automatica (default)', 'At the next scheduled full scan (default)' ),
			'every_6_hours'  => self::t( 'Dedicato: ogni 6 ore', 'Dedicated: every 6 hours' ),
			'every_12_hours' => self::t( 'Dedicato: ogni 12 ore', 'Dedicated: every 12 hours' ),
			'daily'          => self::t( 'Dedicato: ogni 24 ore (1 giorno)', 'Dedicated: every 24 hours (1 day)' ),
			'every_2_days'   => self::t( 'Dedicato: ogni 48 ore (2 giorni)', 'Dedicated: every 48 hours (2 days)' ),
		);
	}

	/**
	 * Formats the active pending recheck schedule into a clear human-readable phrase.
	 */
	public static function format_pending_recheck_schedule( string $schedule, string $scan_frequency ): string {
		$schedule = sanitize_key( $schedule );
		return match ( $schedule ) {
			'every_6_hours'  => self::t( 'controllo dedicato ogni 6 ore', 'dedicated recheck every 6 hours' ),
			'every_12_hours' => self::t( 'controllo dedicato ogni 12 ore', 'dedicated recheck every 12 hours' ),
			'daily'          => self::t( 'controllo dedicato ogni 24 ore (1 giorno)', 'dedicated recheck every 24 hours (1 day)' ),
			'every_2_days'   => self::t( 'controllo dedicato ogni 48 ore (2 giorni)', 'dedicated recheck every 48 hours (2 days)' ),
			default          => sprintf(
				self::t( 'alla prossima scansione automatica (%s)', 'at the next scheduled scan (%s)' ),
				self::format_scan_frequency( $scan_frequency )
			),
		};
	}

	/**
	 * Returns an unambiguous explanation of how the active confirmation window interacts with scan/recheck frequency.
	 *
	 * @return array{is_warning: bool, text: string}
	 */
	public static function get_reconfirm_timing_note( array $settings ): array {
		$window_h  = max( 1, (int) ( $settings['confirmation_window_hours'] ?? 24 ) );
		$scan_freq = sanitize_key( (string) ( $settings['scan_frequency'] ?? 'every_6_hours' ) );
		$re_sched  = sanitize_key( (string) ( $settings['pending_recheck_schedule'] ?? 'next_scan' ) );
		$win_lbl   = self::format_confirmation_window( $window_h );
		$scan_lbl  = self::format_scan_frequency( $scan_freq );
		$scan_h    = self::get_frequency_hours( $scan_freq );

		if ( 'next_scan' === $re_sched || ! array_key_exists( $re_sched, self::get_pending_recheck_schedules() ) ) {
			if ( $window_h < $scan_h ) {
				return array(
					'is_warning' => true,
					'text'       => sprintf(
						self::t(
							'Nota importante: la finestra di riconferma (%s) è più breve della scansione automatica (%s). Con l’opzione «Alla prossima scansione automatica», il link verrà ricontrollato e confermato solo quando partirà la prossima scansione completa (quindi fino a %s dopo il primo errore, non esattamente dopo %s). Per rispettare tempi più rapidi, attiva un controllo dedicato.',
							'Important note: the re-confirmation window (%s) is shorter than your automatic scan frequency (%s). With "At the next scheduled full scan", the link is rechecked and confirmed only when the next full scan runs (up to %s after the first failure, not strictly after %s). Enable a dedicated recheck interval to enforce shorter windows.'
						),
						$win_lbl,
						$scan_lbl,
						self::format_confirmation_window( $scan_h ),
						$win_lbl
					),
				);
			}
			return array(
				'is_warning' => false,
				'text'       => sprintf(
					self::t(
						'I link in riconferma vengono verificati alla prossima scansione automatica (%s): la finestra di %s è la soglia minima e la conferma avviene alla prima scansione eseguita dopo tale scadenza.',
						'Pending links are checked on the next scheduled scan (%s): the %s window is the minimum threshold and confirmation occurs on the first scan executed after it elapses.'
					),
					$scan_lbl,
					$win_lbl
				),
			);
		}

		$ded_h   = self::get_frequency_hours( $re_sched );
		$ded_lbl = self::format_pending_recheck_schedule( $re_sched, $scan_freq );
		if ( $ded_h > $window_h ) {
			return array(
				'is_warning' => true,
				'text'       => sprintf(
					self::t(
						'Nota: il %s è più lento della finestra di riconferma (%s). La conferma avverrà comunque al primo passaggio del controllo dedicato dopo lo scadere delle %s.',
						'Note: the %s is slower than the re-confirmation window (%s). Confirmation will occur on the first dedicated check that runs after %s elapse.'
					),
					$ded_lbl,
					$win_lbl,
					$win_lbl
				),
			);
		}

		return array(
			'is_warning' => false,
			'text'       => sprintf(
				self::t(
					'Controllo dedicato attivo (%s): anche se la scansione completa è %s, i soli link in riconferma vengono riverificati automaticamente con questa cadenza (zero richieste se non ci sono link in sospeso), rispettando la finestra di %s.',
					'Dedicated recheck active (%s): even if your full scan runs %s, only pending links are automatically rechecked on this schedule (zero requests when none are pending), honoring the %s window.'
				),
				$ded_lbl,
				$scan_lbl,
				$win_lbl
			),
		);
	}

	/**
	 * Formats a database link status slug into a localized human-readable label (IT / EN).
	 */
	public static function format_link_status( string $status ): string {
		return match ( sanitize_key( $status ) ) {
			'healthy'          => self::t( 'Sano', 'Healthy' ),
			'waf_protected'    => self::t( 'Protetto WAF', 'WAF protected' ),
			'pending_recheck'  => self::t( 'In riconferma', 'Pending recheck' ),
			'confirmed_broken' => self::t( 'Confermato rotto', 'Confirmed broken' ),
			'unverified'       => self::t( 'Da verificare', 'Unverified' ),
			'ignored'          => self::t( 'Eccezione', 'Exception' ),
			default            => $status,
		};
	}
}
