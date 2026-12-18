<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Admin {

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_init', array( self::class, 'handle_post_actions' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'wp_ajax_slg_send_test_email', array( self::class, 'ajax_send_test_email' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SLG_PLUGIN_FILE ), array( self::class, 'add_plugin_action_links' ) );
	}

	public static function ajax_send_test_email(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => SLG_I18n::t( 'Permessi insufficienti.', 'Insufficient permissions.' ) ),
				403
			);
		}
		check_ajax_referer( 'slg_test_email', 'nonce' );

		$recipients = sanitize_text_field( wp_unslash( (string) ( $_POST['recipients'] ?? '' ) ) );
		$res        = SLG_Mailer::send_test_email( '' !== trim( $recipients ) ? $recipients : null );
		if ( is_wp_error( $res ) ) {
			$err_data = $res->get_error_data();
			$status   = is_array( $err_data ) && ! empty( $err_data['status'] ) ? (int) $err_data['status'] : 500;
			wp_send_json_error( array( 'message' => $res->get_error_message() ), $status );
		}
		wp_send_json_success( $res );
	}

	public static function add_plugin_action_links( array $links ): array {
		$settings_url  = admin_url( 'admin.php?page=sentinel-link-guard&tab=settings' );
		$settings_link = '<a href="' . esc_url( $settings_url ) . '">' . esc_html( SLG_I18n::t( 'Impostazioni', 'Settings' ) ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public static function register_menu(): void {
		add_menu_page(
			'Sentinel Link Guard',
			'Link Guard',
			'manage_options',
			'sentinel-link-guard',
			array( self::class, 'render_page' ),
			'dashicons-shield',
			75
		);
	}

	public static function register_settings(): void {
		register_setting(
			'slg_settings_group',
			SLG_OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize_settings' ),
				'default'           => slg_get_default_settings(),
			)
		);
	}

	public static function handle_post_actions(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( empty( $_POST['slg_action'] ) ) {
			return;
		}

		$action = sanitize_key( (string) $_POST['slg_action'] );
		check_admin_referer( 'slg_admin_action_' . $action );

		if ( 'add_exception' === $action ) {
			$type       = sanitize_key( (string) ( $_POST['rule_type'] ?? 'domain' ) );
			$value      = sanitize_text_field( wp_unslash( (string) ( $_POST['rule_value'] ?? '' ) ) );
			$reason     = sanitize_text_field( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) );
			$code       = isset( $_POST['status_code_filter'] ) && '' !== $_POST['status_code_filter']
				? (int) $_POST['status_code_filter']
				: null;
			$days       = max( 0, min( 1825, (int) ( $_POST['expires_days'] ?? 0 ) ) );
			$expires_at = $days > 0 ? gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) ) : null;
			SLG_Exceptions::add_rule( $type, $value, $code, $reason, $expires_at );
			wp_safe_redirect( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) );
			exit;
		}

		if ( 'toggle_exception' === $action && ! empty( $_POST['rule_id'] ) ) {
			SLG_Exceptions::toggle_rule( (int) $_POST['rule_id'] );
			wp_safe_redirect( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) );
			exit;
		}

		if ( 'delete_exception' === $action && ! empty( $_POST['rule_id'] ) ) {
			SLG_Exceptions::delete_rule( (int) $_POST['rule_id'] );
			wp_safe_redirect( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) );
			exit;
		}

		if ( 'prune_logs' === $action ) {
			SLG_Logger::prune( true );
			wp_safe_redirect( admin_url( 'admin.php?page=sentinel-link-guard&tab=logs' ) );
			exit;
		}
	}

	public static function sanitize_settings( mixed $input ): array {
		$defaults = slg_get_default_settings();
		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		$theme = in_array( $input['theme_preference'] ?? '', array( 'system', 'light', 'dark' ), true )
			? $input['theme_preference']
			: 'system';

		$freq = in_array( $input['scan_frequency'] ?? '', array( 'every_4_hours', 'every_6_hours', 'every_12_hours', 'daily', 'weekly' ), true )
			? $input['scan_frequency']
			: 'every_6_hours';

		$clean = array(
			'theme_preference'          => $theme,
			'dashboard_widget_enabled'  => ! empty( $input['dashboard_widget_enabled'] ),
			'scan_frequency'            => $freq,
			'confirmation_window_hours' => max( 1, min( 336, (int) ( $input['confirmation_window_hours'] ?? 24 ) ) ),
			'min_consecutive_failures'  => max( 2, min( 10, (int) ( $input['min_consecutive_failures'] ?? 2 ) ) ),
			'head_to_get_fallback'      => ! empty( $input['head_to_get_fallback'] ),
			'waf_grace_mode'            => ! empty( $input['waf_grace_mode'] ),
			'request_timeout_sec'       => max( 5, min( 25, (int) ( $input['request_timeout_sec'] ?? 8 ) ) ),
			'host_throttle_ms'          => max( 100, min( 2000, (int) ( $input['host_throttle_ms'] ?? 150 ) ) ),
			'batch_size'                => max( 10, min( 150, (int) ( $input['batch_size'] ?? 40 ) ) ),
			'email_enabled'             => ! empty( $input['email_enabled'] ),
			'email_recipients'          => sanitize_text_field( (string) ( $input['email_recipients'] ?? '' ) ),
			'email_only_after_confirm'  => true,
			'email_cooldown_hours'      => max( 4320, min( 8760, (int) ( $input['email_cooldown_hours'] ?? 4320 ) ) ),
			'log_retention_days'        => max( 1, min( 90, (int) ( $input['log_retention_days'] ?? 14 ) ) ),
			'log_max_entries'           => max( 50, min( 5000, (int) ( $input['log_max_entries'] ?? 500 ) ) ),
			'auto_clean_logs'           => ! empty( $input['auto_clean_logs'] ),
		);

		$prev = slg_get_settings();
		if ( $prev['scan_frequency'] !== $clean['scan_frequency'] ) {
			SLG_Cron::reschedule_scan( $clean['scan_frequency'] );
		}

		return $clean;
	}

	public static function enqueue_assets( string $hook ): void {
		if ( 'index.php' !== $hook && 'toplevel_page_sentinel-link-guard' !== $hook ) {
			return;
		}
		$css_mtime = @filemtime( SLG_PLUGIN_DIR . 'assets/css/admin-style.css' );
		$js_mtime  = @filemtime( SLG_PLUGIN_DIR . 'assets/js/admin-app.js' );
		$css_ver   = SLG_VERSION . '.' . ( false !== $css_mtime ? (string) $css_mtime : '0' );
		$js_ver    = SLG_VERSION . '.' . ( false !== $js_mtime ? (string) $js_mtime : '0' );

		wp_enqueue_style( 'slg-admin-style', SLG_PLUGIN_URL . 'assets/css/admin-style.css', array(), $css_ver );
		wp_enqueue_script( 'slg-admin-app', SLG_PLUGIN_URL . 'assets/js/admin-app.js', array( 'wp-api-fetch' ), $js_ver, true );
		wp_localize_script(
			'slg-admin-app',
			'slgAdminL10n',
			array(
				'scanningText'        => SLG_I18n::t( 'Scansione in corso...', 'Scanning...' ),
				'recheckingText'      => SLG_I18n::t( 'Ricontrollo in corso...', 'Rechecking...' ),
				'verifyingText'       => SLG_I18n::t( 'Verifica in corso...', 'Checking...' ),
				'stoppingText'        => SLG_I18n::t( 'Arresto in corso...', 'Stopping...' ),
				'stopText'            => SLG_I18n::t( 'Ferma scansione', 'Stop scan' ),
				'stopShortText'       => SLG_I18n::t( 'Ferma', 'Stop' ),
				'idleButtonText'      => SLG_I18n::t( 'Avvia scansione completa', 'Run full scan' ),
				'recheckIdleText'     => SLG_I18n::t( 'Ricontrolla link in sospeso', 'Recheck pending links' ),
				'verifyIdleText'      => SLG_I18n::t( 'Verifica link da verificare', 'Verify unverified links' ),
				'browserCheckingText' => SLG_I18n::t( 'Verifica dal browser...', 'Checking from browser...' ),
				'ignoringText'        => SLG_I18n::t( 'Salvataggio...', 'Saving...' ),
				'sendingTestText'     => SLG_I18n::t( 'Invio email di test...', 'Sending test email...' ),
				'testEmailIdleText'   => SLG_I18n::t( 'Invia email di test', 'Send test email' ),
				'testEmailErrorText'  => SLG_I18n::t( 'Errore durante l’invio dell’email di test.', 'Error while sending test email.' ),
				'restTestUrl'         => esc_url_raw( rest_url( 'sentinel-link-guard/v1/test-email' ) ),
				'restBrowserUrl'      => esc_url_raw( rest_url( 'sentinel-link-guard/v1/browser-verify' ) ),
				'restNonce'           => wp_create_nonce( 'wp_rest' ),
				'ajaxUrl'             => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
				'ajaxNonce'           => wp_create_nonce( 'slg_test_email' ),
				'progressFmt'         => SLG_I18n::t( 'Scansione: %processed% / %total% (%percent%%)', 'Scanning: %processed% / %total% (%percent%%)' ),
				'recheckBtnFmt'       => SLG_I18n::t( 'Ricontrollo: %processed% / %total% (%percent%%)', 'Rechecking: %processed% / %total% (%percent%%)' ),
				'verifyBtnFmt'        => SLG_I18n::t( 'Verifica: %processed% / %total% (%percent%%)', 'Checking: %processed% / %total% (%percent%%)' ),
			)
		);
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( SLG_I18n::t( 'Permessi insufficienti.', 'Insufficient permissions.' ) ) );
		}

		$tab        = sanitize_key( (string) ( $_GET['tab'] ?? 'overview' ) );
		$settings   = slg_get_settings();
		$live       = SLG_Cron::get_live_status_payload();
		$date_fmt   = SLG_I18n::is_italian() ? 'd/m/Y H:i' : 'Y-m-d H:i';
		$is_running = ( 'running' === $live['scan_status'] );
		$notice     = (string) ( $live['last_notice'] ?? '' );

		$tabs = array(
			'overview'   => SLG_I18n::t( 'Panoramica', 'Overview' ),
			'links'      => SLG_I18n::t( 'Link rilevati', 'Detected Links' ),
			'exceptions' => SLG_I18n::t( 'Eccezioni', 'Exceptions' ),
			'settings'   => SLG_I18n::t( 'Impostazioni', 'Settings' ),
			'logs'       => SLG_I18n::t( 'Registro Log', 'Scan Logs' ),
		);
		if ( ! array_key_exists( $tab, $tabs ) ) {
			$tab = 'overview';
		}
		?>
		<div class="wrap slg-surface"
			 data-slg-theme="<?php echo esc_attr( (string) $settings['theme_preference'] ); ?>"
			 data-slg-scan-status="<?php echo esc_attr( $live['scan_status'] ); ?>"
			 data-slg-scan-mode="<?php echo esc_attr( $live['scan_mode'] ); ?>">
			<div class="slg-header">
				<div>
					<h1>Sentinel Link Guard <small style="font-size:12px; font-weight:500; opacity:0.7;">v<?php echo esc_html( SLG_VERSION ); ?> · by peopleinside</small></h1>
					<p class="slg-subtitle" data-slg-subtitle><?php echo esc_html( $live['subtitle'] ); ?></p>
				</div>
				<div class="slg-header-actions">
					<button type="button" class="button slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" style="<?php echo $is_running ? '' : 'display:none;'; ?>">
						<?php echo esc_html( SLG_I18n::t( 'Ferma scansione', 'Stop scan' ) ); ?>
					</button>
					<button type="button" class="button button-primary slg-trigger-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php disabled( $is_running ); ?>>
						<?php echo esc_html( $is_running && 'full' === $live['scan_mode'] ? SLG_I18n::t( 'Scansione in corso...', 'Scanning...' ) : SLG_I18n::t( 'Avvia scansione completa', 'Run full scan' ) ); ?>
					</button>
				</div>
			</div>

			<nav class="nav-tab-wrapper" style="margin-bottom: 18px;">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=' . $key ) ); ?>"
					   class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="slg-notice-banner" data-slg-notice style="<?php echo '' !== $notice ? '' : 'display:none;'; ?>">
				<span data-slg-notice-text><?php echo esc_html( $notice ); ?></span>
				<button type="button" class="slg-notice-close" aria-label="<?php echo esc_attr( SLG_I18n::t( 'Chiudi avviso', 'Dismiss notice' ) ); ?>">&times;</button>
			</div>

			<?php
			if ( 'overview' === $tab ) {
				self::render_overview_tab( $live, $date_fmt );
			} elseif ( 'links' === $tab ) {
				self::render_links_tab( $live );
			} elseif ( 'exceptions' === $tab ) {
				self::render_exceptions_tab();
			} elseif ( 'logs' === $tab ) {
				self::render_logs_tab();
			} else {
				self::render_settings_tab( $settings, $live );
			}
			?>
		</div>
		<?php
	}

	private static function render_overview_tab( array $live, string $date_fmt ): void {
		global $wpdb;
		$table      = SLG_Database::links_table();
		$counts     = $live['counts'];
		$total      = (int) $counts['total'];
		$unverified = (int) $counts['unverified'];
		$confirmed  = (int) $counts['confirmed_broken'];
		$pending    = (int) $counts['pending_recheck'];
		$waf        = (int) $counts['waf_protected'];
		$healthy    = (int) $counts['healthy'];
		$is_running = ( 'running' === $live['scan_status'] );
		?>
		<div class="slg-progress-box" data-slg-progress-box style="margin-bottom: 18px;<?php echo $is_running ? '' : ' display:none;'; ?>">
			<div class="slg-progress-head">
				<strong data-slg-progress-title>
					<?php
					echo esc_html(
						$live['progress_title'] . ( $live['scan_started_at'] > 0 ? ' (' . wp_date( $date_fmt, (int) $live['scan_started_at'] ) . ')' : '' )
					);
					?>
				</strong>
				<div style="display:flex; align-items:center; gap:10px;">
					<span data-slg-progress-text><?php echo esc_html( $live['progress_text'] ); ?></span>
					<button type="button" class="button button-small slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
						<?php echo esc_html( SLG_I18n::t( 'Ferma', 'Stop' ) ); ?>
					</button>
				</div>
			</div>
			<div class="slg-progress-track">
				<div class="slg-progress-fill" data-slg-progress-fill style="width: <?php echo esc_attr( (string) $live['scan_percent'] ); ?>%;"></div>
			</div>
		</div>

		<div class="slg-widget-metrics">
			<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=all' ) ); ?>" title="<?php echo esc_attr( SLG_I18n::t( 'Mostra tutti i link indicizzati', 'View all indexed links' ) ); ?>">
				<span class="slg-metric-value" data-slg-metric="total"><?php echo esc_html( (string) $total ); ?></span>
				<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Link totali indicizzati', 'Total indexed links' ) ); ?></span>
			</a>
			<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=unverified' ) ); ?>" title="<?php echo esc_attr( SLG_I18n::t( 'Filtra link da verificare', 'Filter unverified links' ) ); ?>">
				<span class="slg-metric-value" data-slg-metric="unverified"><?php echo esc_html( (string) $unverified ); ?></span>
				<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Da verificare', 'Unverified' ) ); ?></span>
			</a>
			<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=confirmed_broken' ) ); ?>" title="<?php echo esc_attr( SLG_I18n::t( 'Filtra link confermati rotti', 'Filter confirmed broken links' ) ); ?>">
				<span class="slg-metric-value <?php echo $confirmed > 0 ? 'is-danger' : 'is-ok'; ?>" data-slg-metric="confirmed_broken"><?php echo esc_html( (string) $confirmed ); ?></span>
				<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Confermati rotti', 'Confirmed broken' ) ); ?></span>
			</a>
			<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=pending_recheck' ) ); ?>" title="<?php echo esc_attr( SLG_I18n::t( 'Filtra link in riconferma', 'Filter pending recheck links' ) ); ?>">
				<span class="slg-metric-value" data-slg-metric="pending_recheck"><?php echo esc_html( (string) $pending ); ?></span>
				<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'In riconferma', 'Pending recheck' ) ); ?></span>
			</a>
			<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=waf_protected' ) ); ?>" title="<?php echo esc_attr( SLG_I18n::t( 'Filtra link protetti WAF', 'Filter WAF protected links' ) ); ?>">
				<span class="slg-metric-value" data-slg-metric="waf_protected"><?php echo esc_html( (string) $waf ); ?></span>
				<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Protetti WAF', 'WAF protected' ) ); ?></span>
			</a>
			<a class="slg-metric slg-metric-link" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=healthy' ) ); ?>" title="<?php echo esc_attr( SLG_I18n::t( 'Filtra link sani', 'Filter healthy links' ) ); ?>">
				<span class="slg-metric-value is-ok" data-slg-metric="healthy"><?php echo esc_html( (string) $healthy ); ?></span>
				<span class="slg-metric-label"><?php echo esc_html( SLG_I18n::t( 'Sani', 'Healthy' ) ); ?></span>
			</a>
		</div>

		<div class="slg-section-head">
			<h3 style="margin: 0;"><?php echo esc_html( SLG_I18n::t( 'Link critici o in riconferma', 'Critical or pending links' ) ); ?></h3>
			<?php if ( ( $pending + $confirmed ) > 0 ) : ?>
				<div style="display:flex; gap:8px; flex-wrap:wrap;">
					<button type="button" class="button slg-recheck-pending" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php disabled( $is_running ); ?>>
						<?php echo esc_html( SLG_I18n::t( 'Ricontrolla link in sospeso', 'Recheck pending links' ) ); ?>
					</button>
					<button type="button" class="button slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" style="<?php echo $is_running ? '' : 'display:none;'; ?>">
						<?php echo esc_html( SLG_I18n::t( 'Ferma', 'Stop' ) ); ?>
					</button>
				</div>
			<?php endif; ?>
		</div>
		<?php
		$issues = $wpdb->get_results(
			"SELECT * FROM {$table} WHERE status IN ('confirmed_broken', 'pending_recheck') ORDER BY FIELD(status, 'confirmed_broken', 'pending_recheck'), last_checked_at DESC LIMIT 50",
			ARRAY_A
		) ?: array();
		if ( empty( $issues ) ) {
			echo '<p>' . esc_html( SLG_I18n::t( 'Nessun link rotto o sospetto rilevato finora.', 'No broken or suspicious links detected so far.' ) ) . '</p>';
		} else {
			?>
			<table class="widefat striped" style="margin-bottom: 22px;">
				<thead>
					<tr>
						<th style="width: 44px;">#</th>
						<th>URL</th>
						<th><?php echo esc_html( SLG_I18n::t( 'Dove si trova / Azioni', 'Location / Actions' ) ); ?></th>
						<th><?php echo esc_html( SLG_I18n::t( 'Stato', 'Status' ) ); ?></th>
						<th>HTTP / <?php echo esc_html( SLG_I18n::t( 'Dettaglio', 'Detail' ) ); ?></th>
						<th><?php echo esc_html( SLG_I18n::t( 'Fallimenti', 'Failures' ) ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $issues as $idx => $row ) : ?>
					<?php $ctx = SLG_Database::get_link_source_context( $row ); ?>
					<tr>
						<td style="font-variant-numeric: tabular-nums; color: var(--slg-muted);"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
						<td style="word-break: break-all;">
							<a href="<?php echo esc_url( (string) $row['url'] ); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html( (string) $row['url'] ); ?></code></a>
							<?php if ( '' !== $ctx['anchor'] ) : ?>
								<div class="slg-error-note"><?php echo esc_html( '«' . $ctx['anchor'] . '»' ); ?></div>
							<?php endif; ?>
						</td>
						<td>
							<div>
								<?php if ( '' !== $ctx['type_label'] ) : ?>
									<span style="color: var(--slg-muted); font-size: 11px;"><?php echo esc_html( $ctx['type_label'] ); ?> · </span>
								<?php endif; ?>
								<strong><?php echo esc_html( $ctx['title'] ); ?></strong>
							</div>
							<div class="slg-source-actions">
								<?php if ( '' !== $ctx['public_url'] ) : ?>
									<a href="<?php echo esc_url( $ctx['public_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( SLG_I18n::t( 'Vedi pubblico', 'View public' ) ); ?></a>
								<?php endif; ?>
								<?php if ( '' !== $ctx['edit_url'] ) : ?>
									<a href="<?php echo esc_url( $ctx['edit_url'] ); ?>"><?php echo esc_html( SLG_I18n::t( 'Modifica nell’editor', 'Edit in editor' ) ); ?></a>
								<?php endif; ?>
								<?php if ( 'ignored' !== (string) $row['status'] ) : ?>
									<button type="button" class="button-link slg-open-ignore" data-link-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
										<?php echo esc_html( SLG_I18n::t( 'Ignora a tempo', 'Timed ignore' ) ); ?>
									</button>
								<?php endif; ?>
							</div>
							<?php if ( 'ignored' !== (string) $row['status'] ) : ?>
								<?php self::render_inline_ignore_panel( (int) $row['id'] ); ?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $row['status'] ); ?></td>
						<td>
							<span><?php echo esc_html( null !== $row['http_code'] ? (string) $row['http_code'] : 'ERR' ); ?></span>
							<?php if ( ! empty( $row['last_error'] ) ) : ?>
								<div class="slg-error-note"><?php echo esc_html( (string) $row['last_error'] ); ?></div>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $row['consecutive_failures'] ); ?>x</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}

		echo '<h3>' . esc_html( SLG_I18n::t( 'Ultime attività di scansione', 'Recent scan activity' ) ) . '</h3>';
		$recent_logs = SLG_Logger::get_recent( 10 );
		if ( empty( $recent_logs ) ) {
			echo '<p>' . esc_html( SLG_I18n::t( 'Nessun evento registrato.', 'No logged events yet.' ) ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th style="width: 44px;">#</th>
					<th><?php echo esc_html( SLG_I18n::t( 'Data/Ora (UTC)', 'Timestamp (UTC)' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Livello', 'Level' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Evento', 'Event' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Dettagli', 'Details' ) ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $recent_logs as $idx => $entry ) : ?>
				<tr>
					<td style="font-variant-numeric: tabular-nums; color: var(--slg-muted);"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
					<td><code><?php echo esc_html( (string) $entry['created_at'] ); ?></code></td>
					<td><strong><?php echo esc_html( (string) $entry['level'] ); ?></strong></td>
					<td><?php echo esc_html( (string) $entry['event'] ); ?></td>
					<td><?php echo esc_html( (string) $entry['details'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_links_tab( array $live ): void {
		global $wpdb;
		$table         = SLG_Database::links_table();
		$counts        = $live['counts'];
		$is_running    = ( 'running' === $live['scan_status'] );
		$pending       = (int) $counts['pending_recheck'] + (int) $counts['confirmed_broken'];
		$status_filter = sanitize_key( (string) ( $_GET['status'] ?? 'all' ) );
		$search_query  = trim( sanitize_text_field( wp_unslash( (string) ( $_GET['s'] ?? '' ) ) ) );

		$allowed_filters = array(
			'all'              => array(
				'label' => SLG_I18n::t( 'Tutti', 'All' ),
				'count' => (int) $counts['total'],
			),
			'healthy'          => array(
				'label' => SLG_I18n::t( 'Sani', 'Healthy' ),
				'count' => (int) $counts['healthy'],
			),
			'waf_protected'    => array(
				'label' => SLG_I18n::t( 'Protetti WAF', 'WAF protected' ),
				'count' => (int) $counts['waf_protected'],
			),
			'pending_recheck'  => array(
				'label' => SLG_I18n::t( 'In riconferma', 'Pending recheck' ),
				'count' => (int) $counts['pending_recheck'],
			),
			'confirmed_broken' => array(
				'label' => SLG_I18n::t( 'Confermati rotti', 'Confirmed broken' ),
				'count' => (int) $counts['confirmed_broken'],
			),
			'unverified'       => array(
				'label' => SLG_I18n::t( 'Da verificare', 'Unverified' ),
				'count' => (int) $counts['unverified'],
			),
			'ignored'          => array(
				'label' => SLG_I18n::t( 'Eccezioni', 'Exceptions' ),
				'count' => (int) $counts['ignored'],
			),
		);
		if ( ! array_key_exists( $status_filter, $allowed_filters ) ) {
			$status_filter = 'all';
		}

		$where_parts = array();
		$where_args  = array();
		if ( 'all' !== $status_filter ) {
			$where_parts[] = 'l.status = %s';
			$where_args[]  = $status_filter;
		}
		if ( '' !== $search_query ) {
			$like          = '%' . $wpdb->esc_like( $search_query ) . '%';
			$where_parts[] = '(l.url LIKE %s OR l.anchor_text LIKE %s OR l.last_error LIKE %s OR p.post_title LIKE %s)';
			$where_args[]  = $like;
			$where_args[]  = $like;
			$where_args[]  = $like;
			$where_args[]  = $like;
		}

		$where_sql = empty( $where_parts ) ? '' : 'WHERE ' . implode( ' AND ', $where_parts );
		$sql       = "SELECT l.* FROM {$table} l LEFT JOIN {$wpdb->posts} p ON p.ID = l.post_id {$where_sql} ORDER BY FIELD(l.status, 'confirmed_broken', 'pending_recheck', 'waf_protected', 'unverified', 'ignored', 'healthy'), l.last_checked_at DESC, l.id ASC LIMIT 5000";
		if ( ! empty( $where_args ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic WHERE clause strictly built from fixed placeholders.
			$sql = $wpdb->prepare( $sql, $where_args );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above when dynamic arguments exist.
		$rows = $wpdb->get_results( $sql, ARRAY_A ) ?: array();
		?>
		<div class="slg-progress-box" data-slg-progress-box style="margin-bottom: 14px;<?php echo $is_running ? '' : ' display:none;'; ?>">
			<div class="slg-progress-head">
				<strong data-slg-progress-title><?php echo esc_html( $live['progress_title'] ); ?></strong>
				<div style="display:flex; align-items:center; gap:10px;">
					<span data-slg-progress-text><?php echo esc_html( $live['progress_text'] ); ?></span>
					<button type="button" class="button button-small slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
						<?php echo esc_html( SLG_I18n::t( 'Ferma', 'Stop' ) ); ?>
					</button>
				</div>
			</div>
			<div class="slg-progress-track">
				<div class="slg-progress-fill" data-slg-progress-fill style="width: <?php echo esc_attr( (string) $live['scan_percent'] ); ?>%;"></div>
			</div>
		</div>

		<div class="slg-filter-bar">
			<div class="slg-filter-pills">
				<?php foreach ( $allowed_filters as $f_key => $f_meta ) : ?>
					<?php
					$pill_url = admin_url( 'admin.php?page=sentinel-link-guard&tab=links&status=' . $f_key );
					if ( '' !== $search_query ) {
						$pill_url = add_query_arg( 's', $search_query, $pill_url );
					}
					?>
					<a href="<?php echo esc_url( $pill_url ); ?>"
					   class="slg-filter-pill <?php echo $status_filter === $f_key ? 'is-active' : ''; ?>">
						<span><?php echo esc_html( $f_meta['label'] ); ?></span>
						<span>(<?php echo esc_html( (string) $f_meta['count'] ); ?>)</span>
					</a>
				<?php endforeach; ?>
			</div>

			<form method="get" style="display:flex; gap:6px; align-items:center;">
				<input type="hidden" name="page" value="sentinel-link-guard" />
				<input type="hidden" name="tab" value="links" />
				<input type="hidden" name="status" value="<?php echo esc_attr( $status_filter ); ?>" />
				<input type="search" name="s" value="<?php echo esc_attr( $search_query ); ?>" placeholder="<?php echo esc_attr( SLG_I18n::t( 'Cerca URL o errore...', 'Search URL or error...' ) ); ?>" />
				<button type="submit" class="button"><?php echo esc_html( SLG_I18n::t( 'Filtra', 'Filter' ) ); ?></button>
				<?php if ( '' !== $search_query || 'all' !== $status_filter ) : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=links' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Reset', 'Reset' ) ); ?></a>
				<?php endif; ?>
			</form>
		</div>

		<?php if ( 'waf_protected' === $status_filter ) : ?>
			<div class="slg-info-box">
				<strong><?php echo esc_html( SLG_I18n::t( 'Cos’è lo stato Protetto WAF?', 'What does WAF protected mean?' ) ); ?></strong>
				<?php
				echo esc_html(
					SLG_I18n::t(
						'Questi link rispondono dal server remoto ma bloccano i controlli automatici con sfide anti-bot o rate-limit (400/403/429/503/999 su Cloudflare, Vercel, Meta, Akamai, ecc.). Sono considerati validi per i visitatori (nessun allarme rotto inviato) e vengono comunque riverificati automaticamente ad ogni scansione completa: se in futuro diventassero 404/410 o il dominio scadesse, verrebbero segnalati come rotti.',
						'These links respond from the remote host but present anti-bot or rate-limit challenges to automated probes (400/403/429/503/999 on Cloudflare, Vercel, Meta, Akamai, etc.). They are treated as valid for visitors (zero broken alerts sent) and are automatically re-checked on every full scan: if they ever return 404/410 or fail DNS in the future, they will be flagged as broken.'
					)
				);
				?>
			</div>
		<?php endif; ?>

		<?php
		$show_verify_unverified = ( 'unverified' === $status_filter && (int) $counts['unverified'] > 0 );
		$show_recheck_pending   = ( in_array( $status_filter, array( 'all', 'pending_recheck', 'confirmed_broken' ), true ) && $pending > 0 );
		$browser_candidates     = $live['browser_verify_candidates'] ?? array();
		?>
		<div style="margin-bottom: 12px; display:flex; gap:8px; flex-wrap:wrap; align-items:center; justify-content:space-between;">
			<div style="display:flex; gap:8px; flex-wrap:wrap;">
				<?php if ( $show_verify_unverified ) : ?>
					<button type="button" class="button button-primary slg-verify-unverified" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php disabled( $is_running ); ?>>
						<?php echo esc_html( sprintf( SLG_I18n::t( 'Verifica i %d link da verificare ora', 'Verify %d unverified links now' ), (int) $counts['unverified'] ) ); ?>
					</button>
					<button type="button" class="button slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" style="<?php echo $is_running ? '' : 'display:none;'; ?>">
						<?php echo esc_html( SLG_I18n::t( 'Ferma verifica', 'Stop check' ) ); ?>
					</button>
				<?php elseif ( $show_recheck_pending ) : ?>
					<button type="button" class="button slg-recheck-pending" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php disabled( $is_running ); ?>>
						<?php echo esc_html( sprintf( SLG_I18n::t( 'Ricontrolla i %d link in sospeso ora', 'Recheck %d pending links now' ), $pending ) ); ?>
					</button>
					<?php if ( ! empty( $browser_candidates ) ) : ?>
						<button type="button" class="button slg-browser-verify-now" <?php disabled( $is_running ); ?>>
							<?php echo esc_html( sprintf( SLG_I18n::t( 'Verifica %d timeout dal browser', 'Verify %d timeouts from browser' ), count( $browser_candidates ) ) ); ?>
						</button>
					<?php endif; ?>
					<button type="button" class="button slg-stop-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" style="<?php echo $is_running ? '' : 'display:none;'; ?>">
						<?php echo esc_html( SLG_I18n::t( 'Ferma scansione', 'Stop scan' ) ); ?>
					</button>
				<?php endif; ?>
			</div>
			<span style="font-size:12px; color: var(--slg-muted); font-variant-numeric: tabular-nums;">
				<?php echo esc_html( sprintf( SLG_I18n::t( 'Visualizzati %d link', 'Showing %d links' ), count( $rows ) ) ); ?>
			</span>
		</div>

		<?php if ( empty( $rows ) ) : ?>
			<p><?php echo esc_html( SLG_I18n::t( 'Nessun link trovato per il filtro selezionato.', 'No links match the selected filter.' ) ); ?></p>
			<?php return; ?>
		<?php endif; ?>

		<table class="widefat striped">
			<thead>
				<tr>
					<th style="width: 48px;">#</th>
					<th>URL</th>
					<th><?php echo esc_html( SLG_I18n::t( 'Dove si trova / Correggi', 'Location / Edit' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Stato', 'Status' ) ); ?></th>
					<th>HTTP / <?php echo esc_html( SLG_I18n::t( 'Dettaglio', 'Detail' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Metodo', 'Method' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Fallimenti', 'Failures' ) ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $idx => $r ) : ?>
				<?php $ctx = SLG_Database::get_link_source_context( $r ); ?>
				<tr>
					<td style="font-variant-numeric: tabular-nums; color: var(--slg-muted);"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
					<td style="word-break: break-all;">
						<a href="<?php echo esc_url( (string) $r['url'] ); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html( (string) $r['url'] ); ?></code></a>
						<?php if ( '' !== $ctx['anchor'] ) : ?>
							<div class="slg-error-note"><?php echo esc_html( '«' . $ctx['anchor'] . '»' ); ?></div>
						<?php endif; ?>
					</td>
					<td>
						<div>
							<?php if ( '' !== $ctx['type_label'] ) : ?>
								<span style="color: var(--slg-muted); font-size: 11px;"><?php echo esc_html( $ctx['type_label'] ); ?> · </span>
							<?php endif; ?>
							<strong><?php echo esc_html( $ctx['title'] ); ?></strong>
						</div>
						<div class="slg-source-actions">
							<?php if ( '' !== $ctx['public_url'] ) : ?>
								<a href="<?php echo esc_url( $ctx['public_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( SLG_I18n::t( 'Vedi pubblico', 'View public' ) ); ?></a>
							<?php endif; ?>
							<?php if ( '' !== $ctx['edit_url'] ) : ?>
								<a href="<?php echo esc_url( $ctx['edit_url'] ); ?>"><?php echo esc_html( SLG_I18n::t( 'Modifica nell’editor', 'Edit in editor' ) ); ?></a>
							<?php endif; ?>
							<?php if ( 'ignored' !== (string) $r['status'] ) : ?>
								<button type="button" class="button-link slg-open-ignore" data-link-id="<?php echo esc_attr( (string) $r['id'] ); ?>">
									<?php echo esc_html( SLG_I18n::t( 'Ignora a tempo', 'Timed ignore' ) ); ?>
								</button>
							<?php endif; ?>
						</div>
						<?php if ( 'ignored' !== (string) $r['status'] ) : ?>
							<?php self::render_inline_ignore_panel( (int) $r['id'] ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) $r['status'] ); ?></td>
					<td>
						<span><?php echo esc_html( null !== $r['http_code'] ? (string) $r['http_code'] : ( 'unverified' === $r['status'] ? '—' : 'ERR' ) ); ?></span>
						<?php if ( ! empty( $r['last_error'] ) ) : ?>
							<div class="slg-error-note"><?php echo esc_html( (string) $r['last_error'] ); ?></div>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) $r['verification_method'] ); ?></td>
					<td><?php echo esc_html( (string) $r['consecutive_failures'] ); ?>x</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_exceptions_tab(): void {
		$rules = SLG_Exceptions::get_all_rules();
		?>
		<form method="post" style="margin-bottom: 20px;">
			<?php wp_nonce_field( 'slg_admin_action_add_exception' ); ?>
			<input type="hidden" name="slg_action" value="add_exception" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Tipo regola', 'Rule type' ) ); ?></th>
					<td>
						<select name="rule_type">
							<option value="domain"><?php echo esc_html( SLG_I18n::t( 'Dominio', 'Domain' ) ); ?></option>
							<option value="exact_url"><?php echo esc_html( SLG_I18n::t( 'URL esatto', 'Exact URL' ) ); ?></option>
							<option value="pattern"><?php echo esc_html( SLG_I18n::t( 'Pattern wildcard (*)', 'Wildcard pattern (*)' ) ); ?></option>
							<option value="status_code"><?php echo esc_html( SLG_I18n::t( 'Codice HTTP', 'HTTP status code' ) ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Valore', 'Value' ) ); ?></th>
					<td><input type="text" class="regular-text" name="rule_value" required /></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Filtro codice HTTP (opzionale)', 'HTTP code filter (optional)' ) ); ?></th>
					<td><input type="number" min="100" max="599" name="status_code_filter" placeholder="403" /></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Motivazione', 'Reason' ) ); ?></th>
					<td><input type="text" class="regular-text" name="reason" /></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Durata (giorni, 0 = permanente)', 'Duration (days, 0 = permanent)' ) ); ?></th>
					<td><input type="number" min="0" max="1825" name="expires_days" value="0" style="width:110px;" /></td>
				</tr>
			</table>
			<?php submit_button( SLG_I18n::t( 'Aggiungi eccezione', 'Add exception' ) ); ?>
		</form>

		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php echo esc_html( SLG_I18n::t( 'Tipo', 'Type' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Valore', 'Value' ) ); ?></th>
					<th>HTTP</th>
					<th><?php echo esc_html( SLG_I18n::t( 'Scadenza', 'Expires' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Stato', 'Status' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Azioni', 'Actions' ) ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			$exp_fmt = SLG_I18n::is_italian() ? 'd/m/Y H:i' : 'Y-m-d H:i';
			foreach ( $rules as $rule ) :
				$exp_raw = (string) ( $rule['expires_at'] ?? '' );
				$exp_lbl = '' === $exp_raw
					? SLG_I18n::t( 'Permanente', 'Permanent' )
					: wp_date( $exp_fmt, strtotime( $exp_raw . ' UTC' ) ?: time() );
				?>
				<tr>
					<td><?php echo esc_html( (string) $rule['rule_type'] ); ?></td>
					<td><code><?php echo esc_html( (string) $rule['rule_value'] ); ?></code></td>
					<td><?php echo esc_html( null !== $rule['status_code_filter'] ? (string) $rule['status_code_filter'] : '—' ); ?></td>
					<td><?php echo esc_html( $exp_lbl ); ?></td>
					<td><?php echo esc_html( ! empty( $rule['enabled'] ) ? SLG_I18n::t( 'Attiva', 'Enabled' ) : SLG_I18n::t( 'Disattivata', 'Disabled' ) ); ?></td>
					<td style="display:flex; gap:8px;">
						<form method="post">
							<?php wp_nonce_field( 'slg_admin_action_toggle_exception' ); ?>
							<input type="hidden" name="slg_action" value="toggle_exception" />
							<input type="hidden" name="rule_id" value="<?php echo esc_attr( (string) $rule['id'] ); ?>" />
							<button type="submit" class="button button-small"><?php echo esc_html( SLG_I18n::t( 'Attiva/Disattiva', 'Toggle' ) ); ?></button>
						</form>
						<form method="post">
							<?php wp_nonce_field( 'slg_admin_action_delete_exception' ); ?>
							<input type="hidden" name="slg_action" value="delete_exception" />
							<input type="hidden" name="rule_id" value="<?php echo esc_attr( (string) $rule['id'] ); ?>" />
							<button type="submit" class="button button-small"><?php echo esc_html( SLG_I18n::t( 'Elimina', 'Delete' ) ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_inline_ignore_panel( int $link_id ): void {
		?>
		<div class="slg-ignore-panel" data-ignore-panel="<?php echo esc_attr( (string) $link_id ); ?>" style="display:none;">
			<select class="slg-ignore-preset">
				<option value="24"><?php echo esc_html( SLG_I18n::t( '24 ore', '24 hours' ) ); ?></option>
				<option value="168" selected><?php echo esc_html( SLG_I18n::t( '7 giorni', '7 days' ) ); ?></option>
				<option value="720"><?php echo esc_html( SLG_I18n::t( '30 giorni', '30 days' ) ); ?></option>
				<option value="2160"><?php echo esc_html( SLG_I18n::t( '90 giorni', '90 days' ) ); ?></option>
				<option value="4320"><?php echo esc_html( SLG_I18n::t( '6 mesi (180 giorni)', '6 months (180 days)' ) ); ?></option>
				<option value="0"><?php echo esc_html( SLG_I18n::t( 'Per sempre', 'Forever' ) ); ?></option>
				<option value="custom"><?php echo esc_html( SLG_I18n::t( 'Personalizzato...', 'Custom...' ) ); ?></option>
			</select>
			<span class="slg-ignore-custom-wrap" style="display:none;">
				<input type="number" class="slg-ignore-custom-val" min="1" max="1825" value="14" style="width:64px;" />
				<select class="slg-ignore-custom-unit">
					<option value="1"><?php echo esc_html( SLG_I18n::t( 'ore', 'hours' ) ); ?></option>
					<option value="24" selected><?php echo esc_html( SLG_I18n::t( 'giorni', 'days' ) ); ?></option>
					<option value="720"><?php echo esc_html( SLG_I18n::t( 'mesi', 'months' ) ); ?></option>
				</select>
			</span>
			<button type="button" class="button button-small button-primary slg-ignore-confirm" data-link-id="<?php echo esc_attr( (string) $link_id ); ?>">
				<?php echo esc_html( SLG_I18n::t( 'Ignora', 'Ignore' ) ); ?>
			</button>
			<button type="button" class="button button-small slg-ignore-cancel">
				<?php echo esc_html( SLG_I18n::t( 'Annulla', 'Cancel' ) ); ?>
			</button>
		</div>
		<?php
	}

	private static function render_logs_tab(): void {
		$level_filter = strtoupper( sanitize_key( (string) ( $_GET['level'] ?? 'ALL' ) ) );
		if ( ! in_array( $level_filter, array( 'ALL', 'INFO', 'WARN', 'ALERT', 'ERROR' ), true ) ) {
			$level_filter = 'ALL';
		}

		$all_logs = SLG_Logger::get_recent( 500 );
		$logs     = 'ALL' === $level_filter
			? $all_logs
			: array_values( array_filter( $all_logs, static fn( array $e ): bool => strtoupper( (string) $e['level'] ) === $level_filter ) );
		?>
		<div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; margin-bottom: 14px;">
			<div class="slg-filter-pills">
				<?php foreach ( array( 'ALL', 'INFO', 'WARN', 'ALERT', 'ERROR' ) as $lvl ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=logs&level=' . $lvl ) ); ?>"
					   class="slg-filter-pill <?php echo $level_filter === $lvl ? 'is-active' : ''; ?>">
						<?php echo esc_html( 'ALL' === $lvl ? SLG_I18n::t( 'Tutti', 'All' ) . ' (' . count( $all_logs ) . ')' : $lvl ); ?>
					</a>
				<?php endforeach; ?>
			</div>

			<div style="display:flex; align-items:center; gap:10px;">
				<span style="font-size:12px; color: var(--slg-muted); font-variant-numeric: tabular-nums;">
					<?php echo esc_html( sprintf( SLG_I18n::t( 'Voci: %d', 'Entries: %d' ), count( $logs ) ) ); ?>
				</span>
				<form method="post">
					<?php wp_nonce_field( 'slg_admin_action_prune_logs' ); ?>
					<input type="hidden" name="slg_action" value="prune_logs" />
					<button type="submit" class="button"><?php echo esc_html( SLG_I18n::t( 'Applica pulizia log ora', 'Prune logs now' ) ); ?></button>
				</form>
			</div>
		</div>
		<table class="widefat striped">
			<thead>
				<tr>
					<th style="width: 48px;">#</th>
					<th><?php echo esc_html( SLG_I18n::t( 'Data/Ora (UTC)', 'Timestamp (UTC)' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Livello', 'Level' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Evento', 'Event' ) ); ?></th>
					<th><?php echo esc_html( SLG_I18n::t( 'Dettagli', 'Details' ) ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $logs as $idx => $entry ) : ?>
				<tr>
					<td style="font-variant-numeric: tabular-nums; color: var(--slg-muted);"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></td>
					<td><code><?php echo esc_html( (string) $entry['created_at'] ); ?></code></td>
					<td><strong><?php echo esc_html( (string) $entry['level'] ); ?></strong></td>
					<td><?php echo esc_html( (string) $entry['event'] ); ?></td>
					<td><?php echo esc_html( (string) $entry['details'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_settings_tab( array $settings, array $live ): void {
		$is_running = ( 'running' === $live['scan_status'] );
		?>
		<div style="margin-bottom: 16px; padding: 12px 14px; border: 1px solid var(--slg-border); border-radius: 8px; background: var(--slg-surface);">
			<div style="<?php echo $is_running ? '' : 'display:none;'; ?>" data-slg-progress-box>
				<strong><span data-slg-progress-title><?php echo esc_html( $live['progress_title'] ); ?></span>:</strong>
				<span data-slg-progress-text><?php echo esc_html( $live['progress_text'] ); ?></span>
			</div>
			<div><strong><?php echo esc_html( SLG_I18n::t( 'Ultima scansione completata:', 'Last completed scan:' ) ); ?></strong> <span data-slg-last-label><?php echo esc_html( $live['last_label'] ); ?></span></div>
			<div><strong><?php echo esc_html( SLG_I18n::t( 'Prossima pianificata:', 'Next scheduled:' ) ); ?></strong> <span data-slg-next-label><?php echo esc_html( $live['next_label'] ); ?></span></div>
		</div>

		<form method="post" action="options.php" class="slg-settings-card">
			<?php settings_fields( 'slg_settings_group' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Tema interfaccia', 'Interface theme' ) ); ?></th>
					<td>
						<select name="slg_settings[theme_preference]">
							<option value="system" <?php selected( $settings['theme_preference'], 'system' ); ?>><?php echo esc_html( SLG_I18n::t( 'Sistema (Auto OS)', 'System (Auto OS)' ) ); ?></option>
							<option value="light" <?php selected( $settings['theme_preference'], 'light' ); ?>><?php echo esc_html( SLG_I18n::t( 'Chiaro', 'Light' ) ); ?></option>
							<option value="dark" <?php selected( $settings['theme_preference'], 'dark' ); ?>><?php echo esc_html( SLG_I18n::t( 'Scuro', 'Dark' ) ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Widget Dashboard WordPress', 'WordPress Dashboard Widget' ) ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="slg_settings[dashboard_widget_enabled]" value="1" <?php checked( $settings['dashboard_widget_enabled'] ); ?> />
							<?php echo esc_html( SLG_I18n::t( 'Mostra il widget nella dashboard principale (attivo di default)', 'Show widget in main dashboard (enabled by default)' ) ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Frequenza scansioni', 'Scan frequency' ) ); ?></th>
					<td>
						<select name="slg_settings[scan_frequency]">
							<option value="every_4_hours" <?php selected( $settings['scan_frequency'], 'every_4_hours' ); ?>><?php echo esc_html( SLG_I18n::t( 'Ogni 4 ore', 'Every 4 hours' ) ); ?></option>
							<option value="every_6_hours" <?php selected( $settings['scan_frequency'], 'every_6_hours' ); ?>><?php echo esc_html( SLG_I18n::t( 'Ogni 6 ore', 'Every 6 hours' ) ); ?></option>
							<option value="every_12_hours" <?php selected( $settings['scan_frequency'], 'every_12_hours' ); ?>><?php echo esc_html( SLG_I18n::t( 'Ogni 12 ore', 'Every 12 hours' ) ); ?></option>
							<option value="daily" <?php selected( $settings['scan_frequency'], 'daily' ); ?>><?php echo esc_html( SLG_I18n::t( 'Giornaliera', 'Daily' ) ); ?></option>
							<option value="weekly" <?php selected( $settings['scan_frequency'], 'weekly' ); ?>><?php echo esc_html( SLG_I18n::t( 'Settimanale', 'Weekly' ) ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Dimensione blocco (link per chunk)', 'Chunk size (links per pass)' ) ); ?></th>
					<td>
						<input type="number" min="10" max="150" name="slg_settings[batch_size]" value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>" />
						<p class="description"><?php echo esc_html( SLG_I18n::t( 'Numero massimo di URL verificati in ogni blocco da max 18s (evita timeout su siti con migliaia di link).', 'Maximum URLs verified per 18s chunk (prevents timeouts on large sites).' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Finestra riconferma (ore)', 'Re-confirmation window (hours)' ) ); ?></th>
					<td>
						<input type="number" min="1" max="336" name="slg_settings[confirmation_window_hours]" value="<?php echo esc_attr( (string) $settings['confirmation_window_hours'] ); ?>" />
						<p class="description"><?php echo esc_html( SLG_I18n::t( 'Invia report email solo se il link continua a fallire oltre questo intervallo (es. 24h = 1 giorno, 48h = 2 giorni).', 'Send email report only if the link keeps failing beyond this duration (e.g. 24h = 1 day, 48h = 2 days).' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Fallimenti consecutivi minimi', 'Minimum consecutive failures' ) ); ?></th>
					<td><input type="number" min="2" max="10" name="slg_settings[min_consecutive_failures]" value="<?php echo esc_attr( (string) $settings['min_consecutive_failures'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Protezione anti-falsi positivi', 'Anti-false-positive engine' ) ); ?></th>
					<td>
						<label style="display:block; margin-bottom:6px;">
							<input type="checkbox" name="slg_settings[head_to_get_fallback]" value="1" <?php checked( $settings['head_to_get_fallback'] ); ?> />
							<?php echo esc_html( SLG_I18n::t( 'Fallback automatico HEAD -> GET Range', 'Automatic HEAD -> GET Range fallback' ) ); ?>
						</label>
						<label>
							<input type="checkbox" name="slg_settings[waf_grace_mode]" value="1" <?php checked( $settings['waf_grace_mode'] ); ?> />
							<?php echo esc_html( SLG_I18n::t( 'Tolleranza challenge WAF (Cloudflare/Akamai 403/429)', 'WAF challenge grace mode (Cloudflare/Akamai 403/429)' ) ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Report email', 'Email reporting' ) ); ?></th>
					<td>
						<label style="display:block; margin-bottom:8px;">
							<input type="checkbox" name="slg_settings[email_enabled]" value="1" <?php checked( $settings['email_enabled'] ); ?> />
							<?php echo esc_html( SLG_I18n::t( 'Invia report via email per link confermati rotti', 'Send email report for confirmed broken links' ) ); ?>
						</label>
						<input type="text" class="regular-text" name="slg_settings[email_recipients]" value="<?php echo esc_attr( '' !== trim( (string) $settings['email_recipients'] ) ? (string) $settings['email_recipients'] : (string) get_option( 'admin_email', '' ) ); ?>" />
						<div style="margin-top: 10px; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
							<button type="button" class="button slg-send-test-email" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" data-ajax-nonce="<?php echo esc_attr( wp_create_nonce( 'slg_test_email' ) ); ?>">
								<?php echo esc_html( SLG_I18n::t( 'Invia email di test', 'Send test email' ) ); ?>
							</button>
							<span class="slg-test-email-status" style="font-size:12px; color: var(--slg-muted);"></span>
						</div>
						<p class="description"><?php echo esc_html( SLG_I18n::t( 'Invia una simulazione HTML con sfondo neutro (compatibile dark mode) e link di esempio funzionanti agli indirizzi indicati sopra.', 'Sends a neutral-background (dark-mode compatible) HTML simulation with working example links to the addresses above.' ) ); ?></p>
						<div style="margin-top: 10px;">
							<label style="display:block; margin-bottom:4px; font-weight:500;">
								<?php echo esc_html( SLG_I18n::t( 'Intervallo minimo prima di reinviare lo stesso link rotto (ore)', 'Minimum cooldown before re-emailing the same broken link (hours)' ) ); ?>
							</label>
							<input type="number" min="4320" max="8760" style="width:110px;" name="slg_settings[email_cooldown_hours]" value="<?php echo esc_attr( (string) max( 4320, (int) $settings['email_cooldown_hours'] ) ); ?>" />
							<p class="description"><?php echo esc_html( SLG_I18n::t( 'Minimo obbligatorio: 4320 ore (6 mesi / 180 giorni). Lo stesso link rotto non verrà mai inviato due volte entro questo periodo.', 'Enforced minimum: 4320 hours (6 months / 180 days). The same broken link will never be emailed twice within this window.' ) ); ?></p>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Pulizia automatica log', 'Auto-clean scan logs' ) ); ?></th>
					<td>
						<label style="display:block; margin-bottom:8px;">
							<input type="checkbox" name="slg_settings[auto_clean_logs]" value="1" <?php checked( $settings['auto_clean_logs'] ); ?> />
							<?php echo esc_html( SLG_I18n::t( 'Elimina automaticamente i vecchi log', 'Automatically purge old scan logs' ) ); ?>
						</label>
						<?php echo esc_html( SLG_I18n::t( 'Giorni:', 'Days:' ) ); ?>
						<input type="number" min="1" max="90" style="width:70px;" name="slg_settings[log_retention_days]" value="<?php echo esc_attr( (string) $settings['log_retention_days'] ); ?>" />
						&nbsp;
						<?php echo esc_html( SLG_I18n::t( 'Max righe:', 'Max rows:' ) ); ?>
						<input type="number" min="50" max="5000" style="width:90px;" name="slg_settings[log_max_entries]" value="<?php echo esc_attr( (string) $settings['log_max_entries'] ); ?>" />
					</td>
				</tr>
			</table>
			<?php submit_button( SLG_I18n::t( 'Salva impostazioni', 'Save settings' ) ); ?>
		</form>
		<?php
	}
}
