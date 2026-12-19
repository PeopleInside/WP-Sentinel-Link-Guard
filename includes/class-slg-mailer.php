<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Mailer {

	/**
	 * Sends an HTML report email for confirmed broken links that passed the 6-month cooldown.
	 *
	 * @param bool $defer_server_ip_timeouts When true (interactive admin runs), top browser-verify cURL error 28 rows wait until browser verification completes.
	 */
	public static function maybe_send_confirmed_report( bool $defer_server_ip_timeouts = false ): bool {
		$token = wp_generate_uuid4();
		if ( ! SLG_Scanner::lock_acquire( 'mail', $token, 120 ) ) {
			return false;
		}
		try {
			return self::send_confirmed_report_locked( $defer_server_ip_timeouts );
		} finally {
			SLG_Scanner::lock_release( 'mail', $token );
		}
	}

	private static function send_confirmed_report_locked( bool $defer_server_ip_timeouts ): bool {
		global $wpdb;

		$settings = slg_get_settings();
		if ( empty( $settings['email_enabled'] ) ) {
			return false;
		}

		// Sync source posts first so deleted, trashed, or already-edited links are never emailed.
		SLG_Scanner::sync_posts_for_statuses( array( 'confirmed_broken' ) );

		$table          = SLG_Database::links_table();
		$cooldown_hours = max( 4320, (int) $settings['email_cooldown_hours'] ); // Minimum 6 months (180 days).
		$cooldown       = $cooldown_hours * HOUR_IN_SECONDS;
		$now_ts         = time();

		$confirmed = $wpdb->get_results(
			"SELECT * FROM {$table}
			WHERE status = 'confirmed_broken'
			ORDER BY COALESCE(confirmed_at, last_checked_at) ASC, id ASC",
			ARRAY_A
		);

		if ( empty( $confirmed ) ) {
			return false;
		}

		// Persistent 6-month history prevents resending even if a row is recreated or briefly recovered.
		$history = get_option( 'slg_email_history', array() );
		if ( ! is_array( $history ) ) {
			$history = array();
		}
		foreach ( $history as $sig => $ts ) {
			if ( (int) $ts < ( $now_ts - $cooldown ) ) {
				unset( $history[ $sig ] );
			}
		}

		$deferred_ids = array();
		{ // Always compute: automatic runs have no browser, so timeouts get a grace period for an admin browser check.
			foreach ( SLG_Scanner::get_browser_verify_candidates() as $cand ) {
				if ( ! empty( $cand['id'] ) ) {
					$deferred_ids[ (int) $cand['id'] ] = true;
				}
			}
		}

		$filtered            = array();
		$previously_reported = array();
		foreach ( $confirmed as $row ) {
			$post_id = (int) ( $row['post_id'] ?? 0 );
			if ( $post_id > 0 && 'publish' !== (string) get_post_status( $post_id ) ) {
				continue;
			}

			$sig         = hash( 'sha256', (string) $row['url_hash'] . '|' . (string) $row['post_id'] );
			$hist_ts     = (int) ( $history[ $sig ] ?? 0 );
			$db_rep_raw  = (string) ( $row['email_reported_at'] ?? '' );
			$db_rep_ts   = '' !== $db_rep_raw ? (int) ( strtotime( $db_rep_raw . ' UTC' ) ?: 0 ) : 0;
			$last_rep_ts = max( $hist_ts, $db_rep_ts );

			if ( $last_rep_ts >= ( $now_ts - $cooldown ) ) {
				$row['_reported_ts'] = $last_rep_ts;
				$previously_reported[] = $row;
				continue;
			}

			$row_id = (int) ( $row['id'] ?? 0 );
			if ( isset( $deferred_ids[ $row_id ] ) && null === $row['http_code'] ) {
				$err_l   = strtolower( (string) ( $row['last_error'] ?? '' ) );
				$conf_ts = ! empty( $row['confirmed_at'] ) ? (int) ( strtotime( (string) $row['confirmed_at'] . ' UTC' ) ?: 0 ) : 0;
				$in_grace = $defer_server_ip_timeouts || ( $now_ts - $conf_ts ) < ( 7 * DAY_IN_SECONDS );
				if ( $in_grace && ( str_contains( $err_l, 'timed out' ) || str_contains( $err_l, 'curl error 28' ) ) ) {
					continue;
				}
			}

			$filtered[] = $row;
		}

		// Previously reported links alone NEVER trigger a new email.
		if ( empty( $filtered ) ) {
			return false;
		}

		// Keep reminder list bounded so large backlogs never bloat email size.
		if ( count( $previously_reported ) > 50 ) {
			$previously_reported = array_slice( $previously_reported, 0, 50 );
		}

		$recipients = self::parse_recipients( (string) $settings['email_recipients'] );
		if ( empty( $recipients ) && '' === trim( (string) $settings['email_recipients'] ) ) {
			$recipients = self::parse_recipients( (string) get_option( 'admin_email', '' ) );
		}
		if ( empty( $recipients ) ) {
			SLG_Logger::log(
				'WARN',
				SLG_I18n::t( 'Report email non inviato', 'Email report skipped' ),
				SLG_I18n::t( 'Nessun indirizzo email valido configurato.', 'No valid recipient email address configured.' )
			);
			return false;
		}

		$site_name = self::get_site_display_name();
		$raw_subj  = sprintf(
			SLG_I18n::t(
				'[%s] Report Sentinel Link Guard: %d nuovi link rotti confermati',
				'[%s] Sentinel Link Guard Report: %d new confirmed broken links'
			),
			$site_name,
			count( $filtered )
		);
		$subject   = trim( (string) preg_replace( '/[\r\n]+/', ' ', $raw_subj ) );

		$html_body = self::build_html_report( $site_name, $filtered, $settings, false, $previously_reported );
		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );
		$delivery  = self::send_wp_mail_with_diagnostics( $recipients, $subject, $html_body, $headers );

		if ( $delivery['sent'] ) {
			$now = current_time( 'mysql', true );
			$ids = array_values(
				array_filter(
					array_map( static fn( array $r ): int => (int) ( $r['id'] ?? 0 ), $filtered ),
					static fn( int $id ): bool => $id > 0
				)
			);
			if ( ! empty( $ids ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table} SET email_reported_at = %s WHERE id IN ({$placeholders})",
						array_merge( array( $now ), $ids )
					)
				);
			}
			foreach ( $filtered as $row ) {
				$sig             = hash( 'sha256', (string) $row['url_hash'] . '|' . (string) $row['post_id'] );
				$history[ $sig ] = $now_ts;
			}
			update_option( 'slg_email_history', $history, false );
			SLG_Logger::log(
				'ALERT',
				SLG_I18n::t( 'Report email inviato', 'Email report sent' ),
				sprintf(
					! empty( $previously_reported )
						? SLG_I18n::t(
							'Notificati %d nuovi link confermati rotti (%d già segnalati elencati come promemoria) a %d destinatari.',
							'Notified %d new confirmed broken links (%d previously reported listed as reminder) to %d recipients.'
						)
						: SLG_I18n::t(
							'Notificati %d link confermati rotti a %d destinatari.',
							'Notified %d confirmed broken links to %d recipients.'
						),
					count( $filtered ),
					...( ! empty( $previously_reported ) ? array( count( $previously_reported ), count( $recipients ) ) : array( count( $recipients ) ) )
				)
			);
		} else {
			$err_detail = '' !== $delivery['error']
				? $delivery['error']
				: SLG_I18n::t( 'wp_mail() ha restituito false durante l’invio del report.', 'wp_mail() returned false while sending the report.' );
			SLG_Logger::log(
				'ERROR',
				SLG_I18n::t( 'Errore invio email', 'Email delivery error' ),
				$err_detail
			);
		}

		return $delivery['sent'];
	}

	/**
	 * Sends a safe simulation test email with working example links so admins can preview layout and dark-mode styling.
	 */
	public static function send_test_email( ?string $override_recipients = null ): array|WP_Error {
		$settings   = slg_get_settings();
		$raw_list   = ( null !== $override_recipients && '' !== trim( $override_recipients ) )
			? $override_recipients
			: (string) $settings['email_recipients'];
		if ( '' === trim( $raw_list ) ) {
			$raw_list = (string) get_option( 'admin_email', '' );
		}
		$recipients = self::parse_recipients( $raw_list );

		if ( empty( $recipients ) ) {
			return new WP_Error(
				'slg_no_recipients',
				SLG_I18n::t(
					'Inserisci almeno un indirizzo email valido nel campo destinatari prima di inviare il test.',
					'Enter at least one valid recipient email address before sending a test email.'
				),
				array( 'status' => 400 )
			);
		}

		$site_name = self::get_site_display_name();
		$raw_subj  = sprintf(
			SLG_I18n::t(
				'[TEST · Simulazione] %s — Anteprima Email Sentinel Link Guard',
				'[TEST · Simulation] %s — Sentinel Link Guard Email Preview'
			),
			$site_name
		);
		$subject = trim( (string) preg_replace( '/[\r\n]+/', ' ', $raw_subj ) );

		$home_url     = home_url( '/' );
		$admin_url    = admin_url( 'admin.php?page=sentinel-link-guard' );
		$example_rows = array(
			array(
				'url'                  => 'https://wordpress.org/',
				'anchor_text'          => SLG_I18n::t( 'Sito ufficiale WordPress (esempio)', 'Official WordPress site (example)' ),
				'http_code'            => 200,
				'last_error'           => 'HTTP 200 OK',
				'consecutive_failures' => 0,
				'sim_source_title'     => SLG_I18n::t( 'Articolo di esempio — Simulazione Test', 'Sample article — Test Simulation' ),
				'sim_source_url'       => $home_url,
				'sim_edit_url'         => $admin_url,
			),
			array(
				'url'                  => 'https://developer.wordpress.org/',
				'anchor_text'          => SLG_I18n::t( 'Documentazione sviluppatori (esempio)', 'Developer documentation (example)' ),
				'http_code'            => 200,
				'last_error'           => 'HTTP 200 OK',
				'consecutive_failures' => 0,
				'sim_source_title'     => SLG_I18n::t( 'Pagina risorse utili — Simulazione Test', 'Useful resources page — Test Simulation' ),
				'sim_source_url'       => $home_url,
				'sim_edit_url'         => $admin_url,
			),
			array(
				'url'                  => 'https://www.php.net/',
				'anchor_text'          => SLG_I18n::t( 'Documentazione PHP (esempio)', 'PHP documentation (example)' ),
				'http_code'            => 200,
				'last_error'           => 'HTTP 200 OK',
				'consecutive_failures' => 0,
				'sim_source_title'     => SLG_I18n::t( 'Guida tecnica — Simulazione Test', 'Technical guide — Test Simulation' ),
				'sim_source_url'       => $home_url,
				'sim_edit_url'         => $admin_url,
			),
		);

		$example_prev = array(
			array(
				'url'              => 'https://developer.mozilla.org/',
				'http_code'        => 200,
				'last_error'       => 'HTTP 200 OK',
				'_reported_ts'     => time() - ( 30 * DAY_IN_SECONDS ),
				'sim_source_title' => SLG_I18n::t( 'Vecchio articolo di esempio — Simulazione Test', 'Older sample article — Test Simulation' ),
				'sim_edit_url'     => $admin_url,
			),
			array(
				'url'              => 'https://www.w3.org/',
				'http_code'        => 200,
				'last_error'       => 'HTTP 200 OK',
				'_reported_ts'     => time() - ( 75 * DAY_IN_SECONDS ),
				'sim_source_title' => SLG_I18n::t( 'Pagina di esempio già segnalata — Simulazione Test', 'Previously reported sample page — Test Simulation' ),
				'sim_edit_url'     => $admin_url,
			),
		);

		$html_body = self::build_html_report( $site_name, $example_rows, $settings, true, $example_prev );
		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );
		$delivery  = self::send_wp_mail_with_diagnostics( $recipients, $subject, $html_body, $headers );

		if ( ! $delivery['sent'] ) {
			$diag = '' !== $delivery['error']
				? $delivery['error']
				: SLG_I18n::t(
					'WordPress (wp_mail) non è riuscito a consegnare l’email di test. Verifica la configurazione SMTP del server.',
					'WordPress (wp_mail) could not deliver the test email. Check your server SMTP configuration.'
				);
			SLG_Logger::log(
				'ERROR',
				SLG_I18n::t( 'Test email fallito', 'Test email failed' ),
				$diag
			);
			return new WP_Error(
				'slg_wp_mail_failed',
				$diag,
				array( 'status' => 500 )
			);
		}

		$msg = sprintf(
			SLG_I18n::t(
				'Email di test (simulazione) inviata con successo a %d destinatari (%s).',
				'Test email (simulation) sent successfully to %d recipients (%s).'
			),
			count( $recipients ),
			implode( ', ', $recipients )
		);

		SLG_Logger::log(
			'INFO',
			SLG_I18n::t( 'Email di test inviata', 'Test email sent' ),
			$msg
		);

		return array(
			'sent'             => true,
			'recipients_count' => count( $recipients ),
			'message'          => $msg,
		);
	}

	private static function get_site_display_name(): string {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		if ( '' !== $name ) {
			return $name;
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return '' !== $host ? $host : 'WordPress';
	}

	private static function send_wp_mail_with_diagnostics( array|string $to, string $subject, string $body, array $headers ): array {
		$captured_error = '';
		$fail_hook      = static function ( mixed $wp_error ) use ( &$captured_error ): void {
			if ( $wp_error instanceof WP_Error ) {
				$captured_error = trim( (string) $wp_error->get_error_message() );
			}
		};

		add_action( 'wp_mail_failed', $fail_hook, 10, 1 );
		try {
			$sent = (bool) wp_mail( $to, $subject, $body, $headers );
		} finally {
			remove_action( 'wp_mail_failed', $fail_hook, 10 );
		}

		return array(
			'sent'  => $sent,
			'error' => $captured_error,
		);
	}

	private static function parse_recipients( string $raw ): array {
		$items = preg_split( '/[\s,;]+/', substr( $raw, 0, 500 ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $items ) ) {
			return array();
		}
		$valid = array();
		foreach ( $items as $email ) {
			$sanitized = sanitize_email( trim( $email ) );
			if ( is_email( $sanitized ) ) {
				$valid[] = $sanitized;
			}
			if ( count( $valid ) >= 10 ) {
				break;
			}
		}
		return array_values( array_unique( $valid ) );
	}

	private static function build_html_report( string $site_name, array $rows, array $settings, bool $is_test = false, array $previously_reported = array() ): string {
		$admin_url      = admin_url( 'admin.php?page=sentinel-link-guard' );
		$window_h       = max( 1, (int) $settings['confirmation_window_hours'] );
		$window_label   = SLG_I18n::format_confirmation_window( $window_h );
		$cooldown_days  = (int) round( max( 4320, (int) $settings['email_cooldown_hours'] ) / 24 );
		$lang_attr      = SLG_I18n::is_italian() ? 'it' : 'en';
		$date_fmt       = SLG_I18n::is_italian() ? 'd/m/Y' : 'Y-m-d';
		$badge_label    = $is_test
			? SLG_I18n::t( 'TEST · SIMULAZIONE', 'TEST · SIMULATION' )
			: SLG_I18n::t( 'REPORT LINK ROTTI', 'BROKEN LINKS REPORT' );
		$heading_title  = $is_test
			? SLG_I18n::t( 'Simulazione Email di Avviso', 'Test Alert Email Simulation' ) . ' — ' . $site_name
			: SLG_I18n::t( 'Report Link Rotti Confermati', 'Confirmed Broken Links Report' ) . ' — ' . $site_name;

		ob_start();
		?>
		<!doctype html>
		<html lang="<?php echo esc_attr( $lang_attr ); ?>">
		<head>
			<meta charset="UTF-8" />
			<meta name="viewport" content="width=device-width, initial-scale=1.0" />
			<meta name="color-scheme" content="light dark" />
			<meta name="supported-color-schemes" content="light dark" />
			<style>
				:root { color-scheme: light dark; supported-color-schemes: light dark; }
				.slg-mail-wrap { background-color: #f4f4f5; color: #18181b; }
				.slg-mail-card { background-color: #ffffff; border: 1px solid #e4e4e7; color: #18181b; }
				.slg-mail-muted { color: #52525b; }
				.slg-mail-banner { background-color: #f4f4f5; border: 1px solid #d4d4d8; color: #27272a; }
				.slg-mail-th { border-bottom: 1px solid #d4d4d8; color: #52525b; }
				.slg-mail-td { border-bottom: 1px solid #e4e4e7; }
				.slg-mail-link { color: #2563eb; }
				.slg-mail-bad { color: #dc2626; }
				.slg-mail-ok { color: #15803d; }
				.slg-mail-btn { background-color: #27272a; color: #fafafa !important; }
				.slg-mail-prev-box { background-color: #f4f4f5; border: 1px solid #e4e4e7; }
				.slg-mail-prev-link { color: #52525b; }
				.slg-mail-prev-badge { background-color: #e4e4e7; color: #3f3f46; }
				@media (prefers-color-scheme: dark) {
					.slg-mail-wrap { background-color: #121215 !important; color: #f4f4f5 !important; }
					.slg-mail-card { background-color: #1c1c21 !important; border-color: #2e2e36 !important; color: #f4f4f5 !important; }
					.slg-mail-muted { color: #a1a1aa !important; }
					.slg-mail-banner { background-color: #25252c !important; border-color: #3a3a44 !important; color: #e4e4e7 !important; }
					.slg-mail-th { border-bottom-color: #3a3a44 !important; color: #a1a1aa !important; }
					.slg-mail-td { border-bottom-color: #2a2a32 !important; }
					.slg-mail-link { color: #60a5fa !important; }
					.slg-mail-bad { color: #f87171 !important; }
					.slg-mail-ok { color: #4ade80 !important; }
					.slg-mail-btn { background-color: #3f3f46 !important; color: #ffffff !important; }
					.slg-mail-prev-box { background-color: #232329 !important; border-color: #32323b !important; }
					.slg-mail-prev-link { color: #a1a1aa !important; }
					.slg-mail-prev-badge { background-color: #32323b !important; color: #d4d4d8 !important; }
				}
			</style>
		</head>
		<body class="slg-mail-wrap" style="margin: 0; padding: 24px 14px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f4f4f5; color: #18181b; -webkit-font-smoothing: antialiased;">
			<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width: 680px; margin: 0 auto;">
				<tr>
					<td class="slg-mail-card" style="background-color: #ffffff; border: 1px solid #e4e4e7; border-radius: 10px; padding: 24px;">
						<div style="margin-bottom: 14px;">
							<span class="slg-mail-banner" style="display: inline-block; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; letter-spacing: 0.04em; border: 1px solid #d4d4d8; background-color: #f4f4f5; color: #27272a;">
								<?php echo esc_html( $badge_label ); ?>
							</span>
						</div>

						<h1 style="margin: 0 0 8px; font-size: 19px; line-height: 1.35; font-weight: 700;">
							<?php echo esc_html( $heading_title ); ?>
						</h1>

						<?php if ( $is_test ) : ?>
							<div class="slg-mail-banner" style="margin: 14px 0 18px; padding: 12px 14px; border-radius: 8px; border: 1px solid #d4d4d8; background-color: #f4f4f5; font-size: 13px; line-height: 1.5;">
								<strong><?php echo esc_html( SLG_I18n::t( 'Simulazione di invio:', 'Delivery simulation:' ) ); ?></strong>
								<?php
								echo esc_html(
									SLG_I18n::t(
										'questa è una email generica di test generata manualmente dalle impostazioni di Sentinel Link Guard. I link sottostanti sono esempi funzionanti mostrati al solo scopo di verificare la consegna via wp_mail() e la resa grafica (incluso dark mode). Nessun errore reale è stato registrato.',
										'this is a generic test email manually triggered from Sentinel Link Guard settings. The links below are working examples shown strictly to verify wp_mail() delivery and layout rendering (including dark mode). No real broken links were modified.'
									)
								);
								?>
							</div>
						<?php else : ?>
							<p class="slg-mail-muted" style="margin: 0 0 18px; font-size: 14px; line-height: 1.55; color: #52525b;">
								<?php
								echo esc_html(
									sprintf(
										SLG_I18n::t(
											'Tutti i link elencati hanno fallito più verifiche consecutive nell’arco di almeno %s (falsi positivi esclusi). Per evitare notifiche ripetute, ciascun link confermato non verrà rinviato prima di %d giorni.',
											'All listed links failed multiple consecutive checks over at least %s (false positives excluded). To prevent repeated alerts, each confirmed link will not be emailed again for at least %d days.'
										),
										$window_label,
										$cooldown_days
									)
								);
								?>
							</p>
						<?php endif; ?>

						<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse: collapse; font-size: 13px;">
							<thead>
								<tr>
									<th class="slg-mail-th" style="padding: 9px 6px; width: 28px; text-align: left; border-bottom: 1px solid #d4d4d8; color: #52525b;">#</th>
									<th class="slg-mail-th" style="padding: 9px 6px; text-align: left; border-bottom: 1px solid #d4d4d8; color: #52525b;"><?php echo esc_html( $is_test ? SLG_I18n::t( 'Link di esempio', 'Example link' ) : SLG_I18n::t( 'Link rotto', 'Broken link' ) ); ?></th>
									<th class="slg-mail-th" style="padding: 9px 6px; text-align: left; border-bottom: 1px solid #d4d4d8; color: #52525b;"><?php echo esc_html( SLG_I18n::t( 'Fonte (articolo e link pubblico)', 'Source (article & public link)' ) ); ?></th>
									<th class="slg-mail-th" style="padding: 9px 6px; text-align: right; border-bottom: 1px solid #d4d4d8; color: #52525b;"><?php echo esc_html( SLG_I18n::t( 'Esito', 'Result' ) ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $rows as $idx => $row ) : ?>
								<?php
								if ( $is_test ) {
									$ctx = array(
										'title'      => (string) ( $row['sim_source_title'] ?? '' ),
										'anchor'     => (string) ( $row['anchor_text'] ?? '' ),
										'public_url' => (string) ( $row['sim_source_url'] ?? '' ),
										'edit_url'   => (string) ( $row['sim_edit_url'] ?? '' ),
									);
								} else {
									$ctx = SLG_Database::get_link_source_context( $row );
								}
								?>
								<tr style="vertical-align: top;">
									<td class="slg-mail-td slg-mail-muted" style="padding: 12px 6px; border-bottom: 1px solid #e4e4e7; color: #52525b; font-variant-numeric: tabular-nums;"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
									<td class="slg-mail-td" style="padding: 12px 6px; border-bottom: 1px solid #e4e4e7; word-break: break-all;">
										<div>
											<a href="<?php echo esc_url( (string) $row['url'] ); ?>" class="<?php echo $is_test ? 'slg-mail-link' : 'slg-mail-bad'; ?>" style="color: <?php echo $is_test ? '#2563eb' : '#dc2626'; ?>; font-weight: 600; text-decoration: underline;">
												<?php echo esc_html( (string) $row['url'] ); ?>
											</a>
										</div>
										<?php if ( '' !== $ctx['anchor'] ) : ?>
											<div class="slg-mail-muted" style="margin-top: 4px; color: #52525b; font-size: 12px;">
												«<?php echo esc_html( $ctx['anchor'] ); ?>»
											</div>
										<?php endif; ?>
									</td>
									<td class="slg-mail-td" style="padding: 12px 6px; border-bottom: 1px solid #e4e4e7; word-break: break-word;">
										<div>
											<strong><?php echo esc_html( SLG_I18n::t( 'Fonte:', 'Source:' ) ); ?></strong>
											<?php if ( '' !== $ctx['public_url'] ) : ?>
												<a href="<?php echo esc_url( $ctx['public_url'] ); ?>" class="slg-mail-link" style="color: #2563eb; font-weight: 600; text-decoration: underline;"><?php echo esc_html( $ctx['title'] ); ?></a>
											<?php else : ?>
												<span><?php echo esc_html( $ctx['title'] ); ?></span>
											<?php endif; ?>
										</div>
										<?php if ( '' !== $ctx['public_url'] ) : ?>
											<div class="slg-mail-muted" style="margin-top: 3px; font-size: 12px; word-break: break-all; color: #52525b;">
												<a href="<?php echo esc_url( $ctx['public_url'] ); ?>" class="slg-mail-link" style="color: #2563eb; text-decoration: none;"><?php echo esc_html( $ctx['public_url'] ); ?></a>
											</div>
										<?php endif; ?>
										<?php if ( '' !== $ctx['edit_url'] ) : ?>
											<div style="margin-top: 4px; font-size: 12px;">
												<a href="<?php echo esc_url( $ctx['edit_url'] ); ?>" class="slg-mail-muted" style="color: #52525b; text-decoration: underline;">
													<?php echo esc_html( $is_test ? SLG_I18n::t( 'Apri bacheca plugin', 'Open plugin dashboard' ) : SLG_I18n::t( 'Modifica nell’editor', 'Edit in WordPress editor' ) ); ?>
												</a>
											</div>
										<?php endif; ?>
									</td>
									<td class="slg-mail-td" style="padding: 12px 6px; border-bottom: 1px solid #e4e4e7; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; white-space: nowrap; text-align: right;">
										<span class="<?php echo $is_test ? 'slg-mail-ok' : 'slg-mail-bad'; ?>" style="color: <?php echo $is_test ? '#15803d' : '#dc2626'; ?>; font-weight: 600;">
											<?php
											$status_lbl = ! empty( $row['last_error'] )
												? (string) $row['last_error']
												: ( null !== ( $row['http_code'] ?? null ) ? 'HTTP ' . (string) $row['http_code'] : 'ERR' );
											echo esc_html( $status_lbl );
											?>
										</span>
										<?php if ( ! $is_test ) : ?>
											<div class="slg-mail-muted" style="color: #52525b; font-size: 12px; margin-top: 2px;">
												<?php echo esc_html( (string) ( (int) ( $row['consecutive_failures'] ?? 0 ) ) ); ?>x
											</div>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>

						<?php if ( ! empty( $previously_reported ) ) : ?>
							<div class="slg-mail-prev-box" style="margin-top: 22px; padding: 14px 16px; border-radius: 8px; background-color: #f4f4f5; border: 1px solid #e4e4e7;">
								<div style="margin-bottom: 6px;">
									<span class="slg-mail-prev-badge" style="display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 700; letter-spacing: 0.03em; background-color: #e4e4e7; color: #3f3f46;">
										<?php echo esc_html( SLG_I18n::t( 'GIÀ SEGNALATI IN PRECEDENZA', 'PREVIOUSLY REPORTED' ) ); ?>
									</span>
								</div>
								<p class="slg-mail-muted" style="margin: 0 0 10px; font-size: 12px; line-height: 1.5; color: #52525b;">
									<?php
									echo esc_html(
										sprintf(
											SLG_I18n::t(
												'Questi %d link erano già stati notificati in una email precedente e vengono mostrati in grigio solo come promemoria: non generano nuove email da soli e non bloccano mai gli avvisi per i nuovi link rotti.',
												'These %d links were already notified in an earlier email and are shown in gray strictly as a reminder: they never trigger new emails on their own and never block alerts for new broken links.'
											),
											count( $previously_reported )
										)
									);
									?>
								</p>
								<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse: collapse; font-size: 12px;">
									<tbody>
									<?php foreach ( $previously_reported as $p_row ) : ?>
										<?php
										$p_ctx    = $is_test
											? array( 'title' => (string) ( $p_row['sim_source_title'] ?? '' ), 'edit_url' => (string) ( $p_row['sim_edit_url'] ?? '' ) )
											: SLG_Database::get_link_source_context( $p_row );
										$p_rep_ts = (int) ( $p_row['_reported_ts'] ?? 0 );
										$p_status = ! empty( $p_row['last_error'] )
											? (string) $p_row['last_error']
											: ( null !== ( $p_row['http_code'] ?? null ) ? 'HTTP ' . (string) $p_row['http_code'] : 'ERR' );
										?>
										<tr style="vertical-align: top;">
											<td class="slg-mail-td" style="padding: 8px 4px; border-bottom: 1px solid #e4e4e7; word-break: break-all;">
												<a href="<?php echo esc_url( (string) $p_row['url'] ); ?>" class="slg-mail-prev-link" style="color: #52525b; text-decoration: underline;">
													<?php echo esc_html( (string) $p_row['url'] ); ?>
												</a>
												<div class="slg-mail-muted" style="margin-top: 2px; font-size: 11px; color: #71717a;">
													<?php echo esc_html( $p_ctx['title'] ); ?>
													<?php if ( '' !== $p_ctx['edit_url'] ) : ?>
														· <a href="<?php echo esc_url( $p_ctx['edit_url'] ); ?>" class="slg-mail-prev-link" style="color: #52525b; text-decoration: underline;"><?php echo esc_html( SLG_I18n::t( 'Modifica', 'Edit' ) ); ?></a>
													<?php endif; ?>
												</div>
											</td>
											<td class="slg-mail-td slg-mail-muted" style="padding: 8px 4px; border-bottom: 1px solid #e4e4e7; text-align: right; white-space: nowrap; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; color: #52525b;">
												<div><?php echo esc_html( $p_status ); ?></div>
												<?php if ( $p_rep_ts > 0 ) : ?>
													<div style="margin-top: 2px;"><?php echo esc_html( sprintf( SLG_I18n::t( 'Segnalato il %s', 'Reported %s' ), wp_date( $date_fmt, $p_rep_ts ) ) ); ?></div>
												<?php endif; ?>
											</td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php endif; ?>

						<div style="margin-top: 22px;">
							<a href="<?php echo esc_url( $admin_url ); ?>" class="slg-mail-btn" style="display: inline-block; background-color: #27272a; color: #fafafa; text-decoration: none; padding: 10px 16px; border-radius: 7px; font-size: 13px; font-weight: 600;">
								<?php echo esc_html( SLG_I18n::t( 'Apri Panoramica Plugin', 'Open Plugin Overview' ) ); ?>
							</a>
						</div>

						<p class="slg-mail-muted" style="margin: 18px 0 0; font-size: 11px; line-height: 1.5; color: #52525b;">
							<?php
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'Sentinel Link Guard v%s · Nessun reinvio dello stesso link per %d giorni · WordPress 7.2 / PHP 8.3+',
										'Sentinel Link Guard v%s · %d-day per-link email deduplication · WordPress 7.2 / PHP 8.3+'
									),
									SLG_VERSION,
									$cooldown_days
								)
							);
							?>
						</p>
					</td>
				</tr>
			</table>
		</body>
		</html>
		<?php
		return trim( (string) ob_get_clean() );
	}
}
