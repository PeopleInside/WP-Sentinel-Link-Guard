<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Mailer {

	/**
	 * Sends an HTML report email for confirmed broken links that passed cooldown.
	 */
	public static function maybe_send_confirmed_report(): bool {
		global $wpdb;

		$settings = slg_get_settings();
		if ( empty( $settings['email_enabled'] ) ) {
			return false;
		}

		$table    = SLG_Database::links_table();
		$cooldown = max( 1, (int) $settings['email_cooldown_hours'] ) * HOUR_IN_SECONDS;
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - $cooldown );

		$confirmed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE status = 'confirmed_broken'
				  AND confirmed_at IS NOT NULL
				  AND (email_reported_at IS NULL OR email_reported_at < %s)
				ORDER BY confirmed_at ASC",
				$cutoff
			),
			ARRAY_A
		);

		if ( empty( $confirmed ) ) {
			return false;
		}

		$recipients = self::parse_recipients( (string) $settings['email_recipients'] );
		if ( empty( $recipients ) ) {
			SLG_Logger::log(
				'WARN',
				SLG_I18n::t( 'Report email non inviato', 'Email report skipped' ),
				SLG_I18n::t( 'Nessun indirizzo email valido configurato.', 'No valid recipient email address configured.' )
			);
			return false;
		}

		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = str_replace(
			array( "\r", "\n" ),
			'',
			sprintf(
				SLG_I18n::t(
					'[%s] Report Sentinel Link Guard: %d link rotti confermati',
					'[%s] Sentinel Link Guard Report: %d confirmed broken links'
				),
				$site_name,
				count( $confirmed )
			)
		);

		$html_body = self::build_html_report( $site_name, $confirmed, $settings );
		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );

		$sent = wp_mail( $recipients, $subject, $html_body, $headers );

		if ( $sent ) {
			$now = current_time( 'mysql', true );
			$ids = array_map( static fn( array $r ): int => (int) $r['id'], $confirmed );
			if ( ! empty( $ids ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table} SET email_reported_at = %s WHERE id IN ({$placeholders})",
						array_merge( array( $now ), $ids )
					)
				);
			}
			SLG_Logger::log(
				'ALERT',
				SLG_I18n::t( 'Report email inviato', 'Email report sent' ),
				sprintf(
					SLG_I18n::t(
						'Notificati %d link confermati rotti a %d destinatari.',
						'Notified %d confirmed broken links to %d recipients.'
					),
					count( $confirmed ),
					count( $recipients )
				)
			);
		} else {
			SLG_Logger::log(
				'ERROR',
				SLG_I18n::t( 'Errore invio email', 'Email delivery error' ),
				SLG_I18n::t( 'wp_mail() ha restituito false durante l’invio del report.', 'wp_mail() returned false while sending the report.' )
			);
		}

		return (bool) $sent;
	}

	private static function parse_recipients( string $raw ): array {
		$items = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
		$valid = array();
		foreach ( $items as $email ) {
			$sanitized = sanitize_email( $email );
			if ( is_email( $sanitized ) ) {
				$valid[] = $sanitized;
			}
		}
		return array_values( array_unique( $valid ) );
	}

	private static function build_html_report( string $site_name, array $rows, array $settings ): string {
		$admin_url = admin_url( 'admin.php?page=sentinel-link-guard' );
		$window_h  = (int) $settings['confirmation_window_hours'];
		$lang_attr = SLG_I18n::is_italian() ? 'it' : 'en';

		ob_start();
		?>
		<!doctype html>
		<html lang="<?php echo esc_attr( $lang_attr ); ?>">
		<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #0f172a; background: #f8fafc; padding: 24px;">
			<div style="max-width: 680px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 24px;">
				<h2 style="margin: 0 0 8px; font-size: 18px;">
					<?php echo esc_html( SLG_I18n::t( 'Report Link Rotti Confermati', 'Confirmed Broken Links Report' ) . ' — ' . $site_name ); ?>
				</h2>
				<p style="margin: 0 0 16px; color: #475569; font-size: 14px;">
					<?php
					echo esc_html(
						sprintf(
							SLG_I18n::t(
								'Tutti i link elencati hanno fallito più verifiche consecutive nell’arco di almeno %d ore (falsi positivi esclusi).',
								'All listed links failed multiple consecutive checks over at least %d hours (false positives excluded).'
							),
							$window_h
						)
					);
					?>
				</p>
				<table style="width: 100%; border-collapse: collapse; font-size: 13px;">
					<thead>
						<tr style="border-bottom: 1px solid #cbd5e1; text-align: left;">
							<th style="padding: 8px 6px; width: 32px;">#</th>
							<th style="padding: 8px 6px;"><?php echo esc_html( SLG_I18n::t( 'Link rotto', 'Broken link' ) ); ?></th>
							<th style="padding: 8px 6px;"><?php echo esc_html( SLG_I18n::t( 'Fonte (articolo e link pubblico)', 'Source (article & public link)' ) ); ?></th>
							<th style="padding: 8px 6px;"><?php echo esc_html( SLG_I18n::t( 'Esito', 'Result' ) ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $rows as $idx => $row ) : ?>
						<?php $ctx = SLG_Database::get_link_source_context( $row ); ?>
						<tr style="border-bottom: 1px solid #f1f5f9; vertical-align: top;">
							<td style="padding: 10px 6px; color: #64748b;"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
							<td style="padding: 10px 6px; word-break: break-all;">
								<div>
									<strong><?php echo esc_html( SLG_I18n::t( 'Link rotto:', 'Broken link:' ) ); ?></strong>
									<a href="<?php echo esc_url( (string) $row['url'] ); ?>" style="color: #dc2626;"><?php echo esc_html( (string) $row['url'] ); ?></a>
								</div>
								<?php if ( '' !== $ctx['anchor'] ) : ?>
									<div style="margin-top: 4px; color: #64748b; font-size: 12px;">
										<?php echo esc_html( SLG_I18n::t( 'Testo link:', 'Anchor:' ) . ' «' . $ctx['anchor'] . '»' ); ?>
									</div>
								<?php endif; ?>
							</td>
							<td style="padding: 10px 6px; word-break: break-word;">
								<div>
									<strong><?php echo esc_html( SLG_I18n::t( 'Fonte:', 'Source:' ) ); ?></strong>
									<?php if ( '' !== $ctx['public_url'] ) : ?>
										<a href="<?php echo esc_url( $ctx['public_url'] ); ?>" style="color: #0f172a; font-weight: 600;"><?php echo esc_html( $ctx['title'] ); ?></a>
									<?php else : ?>
										<span><?php echo esc_html( $ctx['title'] ); ?></span>
									<?php endif; ?>
								</div>
								<?php if ( '' !== $ctx['public_url'] ) : ?>
									<div style="margin-top: 3px; font-size: 12px; word-break: break-all;">
										<a href="<?php echo esc_url( $ctx['public_url'] ); ?>" style="color: #2563eb;"><?php echo esc_html( $ctx['public_url'] ); ?></a>
									</div>
								<?php endif; ?>
								<?php if ( '' !== $ctx['edit_url'] ) : ?>
									<div style="margin-top: 4px; font-size: 12px;">
										<a href="<?php echo esc_url( $ctx['edit_url'] ); ?>" style="color: #475569; text-decoration: underline;">
											<?php echo esc_html( SLG_I18n::t( 'Modifica nell’editor', 'Edit in WordPress editor' ) ); ?>
										</a>
									</div>
								<?php endif; ?>
							</td>
							<td style="padding: 10px 6px; font-family: monospace; white-space: nowrap;">
								<?php echo esc_html( (string) ( $row['last_error'] ?: 'HTTP ' . (string) $row['http_code'] ) ); ?>
								<div style="color: #64748b; font-size: 12px; margin-top: 2px;">
									<?php echo esc_html( (string) $row['consecutive_failures'] ); ?>x
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p style="margin: 20px 0 0;">
					<a href="<?php echo esc_url( $admin_url ); ?>" style="display: inline-block; background: #0f172a; color: #ffffff; text-decoration: none; padding: 10px 16px; border-radius: 6px; font-size: 13px;">
						<?php echo esc_html( SLG_I18n::t( 'Apri Panoramica Plugin', 'Open Plugin Overview' ) ); ?>
					</a>
				</p>
			</div>
		</body>
		</html>
		<?php
		return (string) ob_get_clean();
	}
}
