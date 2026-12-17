<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Dashboard_Widget {

	public static function init(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'register_widget' ) );
	}

	public static function register_widget(): void {
		$settings = slg_get_settings();
		if ( empty( $settings['dashboard_widget_enabled'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'slg_dashboard_status_widget',
			SLG_I18n::t( 'Sentinel Link Guard — Stato Link', 'Sentinel Link Guard — Link Status' ),
			array( self::class, 'render_widget' )
		);
	}

	public static function render_widget(): void {
		$settings   = slg_get_settings();
		$live       = SLG_Cron::get_live_status_payload();
		$counts     = $live['counts'];
		$confirmed  = (int) $counts['confirmed_broken'];
		$pending    = (int) $counts['pending_recheck'];
		$waf        = (int) $counts['waf_protected'];
		$healthy    = (int) $counts['healthy'];
		$unverified = (int) $counts['unverified'];
		$is_running = ( 'running' === $live['scan_status'] );
		$notice     = (string) ( $live['last_notice'] ?? '' );
		$theme      = esc_attr( (string) $settings['theme_preference'] );
		?>
		<div class="slg-surface slg-widget-root"
			 data-slg-theme="<?php echo $theme; ?>"
			 data-slg-scan-status="<?php echo esc_attr( $live['scan_status'] ); ?>"
			 data-slg-scan-mode="<?php echo esc_attr( $live['scan_mode'] ); ?>">
			<div class="slg-notice-banner" data-slg-notice style="<?php echo '' !== $notice ? '' : 'display:none;'; ?>">
				<span data-slg-notice-text><?php echo esc_html( $notice ); ?></span>
				<button type="button" class="slg-notice-close" aria-label="<?php echo esc_attr( SLG_I18n::t( 'Chiudi avviso', 'Dismiss notice' ) ); ?>">&times;</button>
			</div>

			<div class="slg-progress-box" data-slg-progress-box style="<?php echo $is_running ? '' : 'display:none;'; ?>">
				<div class="slg-progress-head">
					<strong data-slg-progress-title><?php echo esc_html( $live['progress_title'] ); ?></strong>
					<span data-slg-progress-text><?php echo esc_html( $live['progress_text'] ); ?></span>
				</div>
				<div class="slg-progress-track">
					<div class="slg-progress-fill" data-slg-progress-fill style="width: <?php echo esc_attr( (string) $live['scan_percent'] ); ?>%;"></div>
				</div>
			</div>

			<div class="slg-widget-metrics">
				<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=confirmed_broken' ) ); ?>">
					<span class="slg-metric-value <?php echo $confirmed > 0 ? 'is-danger' : 'is-ok'; ?>" data-slg-metric="confirmed_broken"><?php echo esc_html( (string) $confirmed ); ?></span>
					<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Confermati rotti', 'Confirmed broken' ) ); ?></span>
				</a>
				<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=pending_recheck' ) ); ?>">
					<span class="slg-metric-value" data-slg-metric="pending_recheck"><?php echo esc_html( (string) $pending ); ?></span>
					<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'In riconferma', 'Pending recheck' ) ); ?></span>
				</a>
				<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=waf_protected' ) ); ?>">
					<span class="slg-metric-value" data-slg-metric="waf_protected"><?php echo esc_html( (string) $waf ); ?></span>
					<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Protetti WAF', 'WAF protected' ) ); ?></span>
				</a>
				<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=healthy' ) ); ?>">
					<span class="slg-metric-value is-ok" data-slg-metric="healthy"><?php echo esc_html( (string) $healthy ); ?></span>
					<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Sani', 'Healthy' ) ); ?></span>
				</a>
			</div>

			<div class="slg-widget-schedule">
				<?php if ( $unverified > 0 ) : ?>
					<div><strong><?php echo esc_html( SLG_I18n::t( 'Da verificare:', 'Unverified:' ) ); ?></strong> <a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=unverified' ) ); ?>"><span data-slg-metric="unverified"><?php echo esc_html( (string) $unverified ); ?></span></a></div>
				<?php endif; ?>
				<div><strong><?php echo esc_html( SLG_I18n::t( 'Ultima scansione completata:', 'Last completed scan:' ) ); ?></strong> <span data-slg-last-label><?php echo esc_html( $live['last_label'] ); ?></span></div>
				<div><strong><?php echo esc_html( SLG_I18n::t( 'Prossima pianificata:', 'Next scheduled:' ) ); ?></strong> <span data-slg-next-label><?php echo esc_html( $live['next_label'] ); ?></span></div>
			</div>

			<div class="slg-widget-actions">
				<button type="button" class="button button-primary slg-trigger-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php disabled( $is_running ); ?>>
					<?php echo esc_html( $is_running && 'full' === $live['scan_mode'] ? SLG_I18n::t( 'Scansione in corso...', 'Scanning...' ) : SLG_I18n::t( 'Avvia scansione completa', 'Run full scan' ) ); ?>
				</button>
				<?php if ( ( $pending + $confirmed ) > 0 ) : ?>
					<button type="button" class="button slg-recheck-pending" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php disabled( $is_running ); ?>>
						<?php echo esc_html( SLG_I18n::t( 'Ricontrolla in sospeso', 'Recheck pending' ) ); ?>
					</button>
				<?php endif; ?>
				<button type="button" class="button slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" style="<?php echo $is_running ? '' : 'display:none;'; ?>">
					<?php echo esc_html( SLG_I18n::t( 'Ferma', 'Stop' ) ); ?>
				</button>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard' ) ); ?>">
					<?php echo esc_html( SLG_I18n::t( 'Panoramica', 'Overview' ) ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings' ) ); ?>">
					<?php echo esc_html( SLG_I18n::t( 'Impostazioni', 'Settings' ) ); ?>
				</a>
			</div>
		</div>
		<?php
	}
}
