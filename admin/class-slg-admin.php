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

			$dur_mode = sanitize_key( (string) ( $_POST['exception_duration_mode'] ?? '' ) );
			$hours    = 0;
			if ( 'permanent' === $dur_mode ) {
				$hours = 0;
			} elseif ( 'temporary' === $dur_mode ) {
				$preset = sanitize_key( (string) ( $_POST['exception_temp_preset'] ?? '168' ) );
				if ( 'custom' === $preset ) {
					$c_val  = max( 1, (int) ( $_POST['exception_custom_val'] ?? 7 ) );
					$c_unit = max( 1, (int) ( $_POST['exception_custom_unit'] ?? 24 ) );
					if ( ! in_array( $c_unit, array( 1, 24, 720 ), true ) ) {
						$c_unit = 24;
					}
					$hours = max( 1, min( 43800, $c_val * $c_unit ) );
				} else {
					$hours = max( 1, min( 43800, (int) $preset ) );
				}
			} else {
				$days  = max( 0, min( 1825, (int) ( $_POST['expires_days'] ?? 0 ) ) );
				$hours = $days * 24;
			}

			$expires_at = $hours > 0 ? gmdate( 'Y-m-d H:i:s', time() + ( $hours * HOUR_IN_SECONDS ) ) : null;
			$rule_id    = SLG_Exceptions::add_rule( $type, $value, $code, $reason, $expires_at );

			$state = slg_get_runtime_state();
			if ( false !== $rule_id ) {
				$state['last_notice'] = sprintf(
					SLG_I18n::t(
						'Eccezione %s creata correttamente (%s): %s.',
						'%s exception created successfully (%s): %s.'
					),
					$hours > 0 ? SLG_I18n::t( 'temporanea', 'temporary' ) : SLG_I18n::t( 'permanente', 'permanent' ),
					$hours > 0 ? SLG_I18n::format_confirmation_window( $hours ) : SLG_I18n::t( 'senza scadenza', 'no expiration' ),
					$value
				);
			} else {
				$state['last_notice'] = SLG_I18n::t(
					'Impossibile creare l’eccezione: controlla il tipo di regola e il valore inserito.',
					'Unable to create exception: check the rule type and entered value.'
				);
			}
			update_option( SLG_STATE_KEY, $state, false );
			wp_safe_redirect( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) );
			exit;
		}

		if ( 'toggle_exception' === $action && ! empty( $_POST['rule_id'] ) ) {
			SLG_Exceptions::toggle_rule( (int) $_POST['rule_id'] );
			$state                = slg_get_runtime_state();
			$state['last_notice'] = SLG_I18n::t( 'Stato dell’eccezione aggiornato.', 'Exception rule status updated.' );
			update_option( SLG_STATE_KEY, $state, false );
			wp_safe_redirect( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) );
			exit;
		}

		if ( 'delete_exception' === $action && ! empty( $_POST['rule_id'] ) ) {
			SLG_Exceptions::delete_rule( (int) $_POST['rule_id'] );
			$state                = slg_get_runtime_state();
			$state['last_notice'] = SLG_I18n::t( 'Eccezione eliminata. I link non più coperti da regole torneranno in «Da verificare».', 'Exception deleted. Links no longer covered by rules return to "Unverified".' );
			update_option( SLG_STATE_KEY, $state, false );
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
			: 'weekly';

		$preset_hours = array_keys( SLG_I18n::get_confirmation_window_presets() );
		$raw_preset   = sanitize_key( (string) ( $input['confirmation_window_preset'] ?? '' ) );
		$is_custom    = false;

		if ( 'custom' === $raw_preset ) {
			$custom_val  = max( 1, (int) ( $input['confirmation_window_custom_val'] ?? 24 ) );
			$custom_unit = ( 'days' === (string) ( $input['confirmation_window_custom_unit'] ?? 'hours' ) ) ? 24 : 1;
			$window_h    = max( 1, min( 2160, $custom_val * $custom_unit ) );
			$is_custom   = true;
		} elseif ( is_numeric( $raw_preset ) && in_array( (int) $raw_preset, $preset_hours, true ) ) {
			$window_h  = (int) $raw_preset;
			$is_custom = false;
		} else {
			$window_h  = max( 1, min( 2160, (int) ( $input['confirmation_window_hours'] ?? 168 ) ) );
			$is_custom = ! in_array( $window_h, $preset_hours, true ) || ! empty( $input['confirmation_window_is_custom'] );
		}

		$pending_schedules = array_keys( SLG_I18n::get_pending_recheck_schedules() );
		$pending_recheck_schedule = in_array( $input['pending_recheck_schedule'] ?? '', $pending_schedules, true )
			? sanitize_key( (string) $input['pending_recheck_schedule'] )
			: 'next_scan';

		$clean = array(
			'theme_preference'              => $theme,
			'dashboard_widget_enabled'      => ! empty( $input['dashboard_widget_enabled'] ),
			'scan_frequency'                => $freq,
			'confirmation_window_hours'     => $window_h,
			'confirmation_window_is_custom' => $is_custom,
			'pending_recheck_schedule'      => $pending_recheck_schedule,
			'min_consecutive_failures'      => max( 2, min( 10, (int) ( $input['min_consecutive_failures'] ?? 2 ) ) ),
			'head_to_get_fallback'          => ! empty( $input['head_to_get_fallback'] ),
			'waf_grace_mode'                => ! empty( $input['waf_grace_mode'] ),
			'request_timeout_sec'           => max( 5, min( 25, (int) ( $input['request_timeout_sec'] ?? 8 ) ) ),
			'host_throttle_ms'              => max( 100, min( 2000, (int) ( $input['host_throttle_ms'] ?? 150 ) ) ),
			'batch_size'                    => max( 10, min( 150, (int) ( $input['batch_size'] ?? 40 ) ) ),
			'email_enabled'                 => ! empty( $input['email_enabled'] ),
			'email_recipients'              => sanitize_text_field( (string) ( $input['email_recipients'] ?? '' ) ),
			'email_only_after_confirm'      => true,
			'email_cooldown_hours'          => max( 4320, min( 8760, (int) ( $input['email_cooldown_hours'] ?? 4320 ) ) ),
			'log_retention_days'            => max( 1, min( 90, (int) ( $input['log_retention_days'] ?? 14 ) ) ),
			'log_max_entries'               => max( 50, min( 5000, (int) ( $input['log_max_entries'] ?? 500 ) ) ),
			'auto_clean_logs'               => ! empty( $input['auto_clean_logs'] ),
			'delete_data_on_uninstall'      => ! empty( $input['delete_data_on_uninstall'] ),
		);

		$prev = slg_get_settings();
		if ( $prev['scan_frequency'] !== $clean['scan_frequency'] ) {
			SLG_Cron::reschedule_scan( $clean['scan_frequency'] );
		}
		$prev_pending_sched = sanitize_key( (string) ( $prev['pending_recheck_schedule'] ?? 'next_scan' ) );
		if ( $prev_pending_sched !== $clean['pending_recheck_schedule'] ) {
			SLG_Cron::reschedule_pending_recheck( $clean['pending_recheck_schedule'] );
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
				'customDaysUnit'      => SLG_I18n::t( 'giorni', 'days' ),
				'customDayUnit'       => SLG_I18n::t( 'giorno', 'day' ),
				'customHoursUnit'     => SLG_I18n::t( 'ore', 'hours' ),
				'customHourUnit'      => SLG_I18n::t( 'ora', 'hour' ),
				'customAndWord'       => SLG_I18n::t( 'e', 'and' ),
				'customPreviewFmt'    => SLG_I18n::t( 'Periodo personalizzato selezionato: %label% (%hours% ore). Ricordati di salvare.', 'Selected custom period: %label% (%hours% hours). Remember to save.' ),
				'customMaxNote'       => SLG_I18n::t( 'Massimo consentito: 90 giorni (2160 ore).', 'Maximum allowed: 90 days (2160 hours).' ),
				'scanFreqHours'       => array(
					'every_4_hours'  => 4,
					'every_6_hours'  => 6,
					'every_12_hours' => 12,
					'daily'          => 24,
					'weekly'         => 168,
				),
				'scanFreqLabels'      => array(
					'every_4_hours'  => SLG_I18n::format_scan_frequency( 'every_4_hours' ),
					'every_6_hours'  => SLG_I18n::format_scan_frequency( 'every_6_hours' ),
					'every_12_hours' => SLG_I18n::format_scan_frequency( 'every_12_hours' ),
					'daily'          => SLG_I18n::format_scan_frequency( 'daily' ),
					'weekly'         => SLG_I18n::format_scan_frequency( 'weekly' ),
				),
				'pendingScheduleHours' => array(
					'every_6_hours'  => 6,
					'every_12_hours' => 12,
					'daily'          => 24,
					'every_2_days'   => 48,
				),
				'pendingScheduleLabels' => array(
					'every_6_hours'  => SLG_I18n::format_pending_recheck_schedule( 'every_6_hours', 'weekly' ),
					'every_12_hours' => SLG_I18n::format_pending_recheck_schedule( 'every_12_hours', 'weekly' ),
					'daily'          => SLG_I18n::format_pending_recheck_schedule( 'daily', 'weekly' ),
					'every_2_days'   => SLG_I18n::format_pending_recheck_schedule( 'every_2_days', 'weekly' ),
				),
				'timingWarnNextFmt'   => SLG_I18n::t(
					'Nota importante: la finestra di riconferma (%window%) è più breve della scansione automatica (%scan%). Con l’opzione «Alla prossima scansione automatica», il link verrà ricontrollato e confermato solo quando partirà la prossima scansione completa (quindi fino a %scan_window% dopo il primo errore, non esattamente dopo %window_short%). Per rispettare tempi più rapidi, attiva un controllo dedicato.',
					'Important note: the re-confirmation window (%window%) is shorter than your automatic scan frequency (%scan%). With "At the next scheduled full scan", the link is rechecked and confirmed only when the next full scan runs (up to %scan_window% after the first failure, not strictly after %window_short%). Enable a dedicated recheck interval to enforce shorter windows.'
				),
				'timingOkNextFmt'     => SLG_I18n::t(
					'I link in riconferma vengono verificati alla prossima scansione automatica (%scan%): la finestra di %window% è la soglia minima e la conferma avviene alla prima scansione eseguita dopo tale scadenza.',
					'Pending links are checked on the next scheduled scan (%scan%): the %window% window is the minimum threshold and confirmation occurs on the first scan executed after it elapses.'
				),
				'timingWarnDedFmt'    => SLG_I18n::t(
					'Nota: il %ded% è più lento della finestra di riconferma (%window%). La conferma avverrà comunque al primo passaggio del controllo dedicato dopo lo scadere delle %window_again%.',
					'Note: the %ded% is slower than the re-confirmation window (%window%). Confirmation will occur on the first dedicated check that runs after %window_again% elapse.'
				),
				'timingOkDedFmt'      => SLG_I18n::t(
					'Controllo dedicato attivo (%ded%): anche se la scansione completa è %scan%, i soli link in riconferma vengono riverificati automaticamente con questa cadenza (zero richieste se non ci sono link in sospeso), rispettando la finestra di %window%.',
					'Dedicated recheck active (%ded%): even if your full scan runs %scan%, only pending links are automatically rechecked on this schedule (zero requests when none are pending), honoring the %window% window.'
				),
				'excRuleHints'        => array(
					'domain'      => array(
						'placeholder' => SLG_I18n::t( 'esempio.com', 'example.com' ),
						'hint'        => SLG_I18n::t( 'Inserisci solo il dominio senza https:// (include automaticamente i sottodomini, es. blog.esempio.com).', 'Enter the domain without https:// (automatically matches subdomains like blog.example.com).' ),
					),
					'exact_url'   => array(
						'placeholder' => SLG_I18n::t( 'https://esempio.com/pagina', 'https://example.com/page' ),
						'hint'        => SLG_I18n::t( 'Inserisci l’URL completo esatto da escludere dai controlli e dai report email.', 'Enter the full exact URL to exclude from checks and email reports.' ),
					),
					'pattern'     => array(
						'placeholder' => SLG_I18n::t( 'https://esempio.com/archivio/*', 'https://example.com/archive/*' ),
						'hint'        => SLG_I18n::t( 'Usa l’asterisco (*) come carattere jolly per escludere più URL simili in una sola regola.', 'Use asterisk (*) as wildcard to exclude multiple matching URLs with one rule.' ),
					),
					'status_code' => array(
						'placeholder' => '403',
						'hint'        => SLG_I18n::t( 'Inserisci un codice HTTP numerico (es. 403, 429, 999) da ignorare globalmente su tutto il sito.', 'Enter a numeric HTTP code (e.g. 403, 429, 999) to ignore globally across the site.' ),
					),
				),
				'unsavedBeforeUnload' => SLG_I18n::t(
					'Hai modifiche non salvate nelle impostazioni. Uscire senza salvare?',
					'You have unsaved changes in Settings. Leave without saving?'
				),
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
			'guide'      => SLG_I18n::t( 'Guida', 'Guide' ),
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
				self::render_overview_tab( $live, $settings, $date_fmt );
			} elseif ( 'links' === $tab ) {
				self::render_links_tab( $live, $settings );
			} elseif ( 'exceptions' === $tab ) {
				self::render_exceptions_tab();
			} elseif ( 'logs' === $tab ) {
				self::render_logs_tab();
			} elseif ( 'guide' === $tab ) {
				self::render_guide_tab( $settings, $live );
			} else {
				self::render_settings_tab( $settings, $live );
			}
			?>
		</div>
		<?php
	}

	private static function render_overview_tab( array $live, array $settings, string $date_fmt ): void {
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
		$window_h   = max( 1, (int) ( $settings['confirmation_window_hours'] ?? 168 ) );
		$window_lbl = SLG_I18n::format_confirmation_window( $window_h );
		$is_custom   = SLG_I18n::is_custom_confirmation_window( $settings );
		$scan_freq   = (string) ( $settings['scan_frequency'] ?? 'weekly' );
		$re_sched    = (string) ( $settings['pending_recheck_schedule'] ?? 'next_scan' );
		$re_lbl      = SLG_I18n::format_pending_recheck_schedule( $re_sched, $scan_freq );
		$timing_note = SLG_I18n::get_reconfirm_timing_note( $settings );
		$min_fails   = max( 2, (int) ( $settings['min_consecutive_failures'] ?? 2 ) );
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
		<?php if ( ( $pending + $confirmed ) > 0 ) : ?>
			<div class="slg-info-box slg-info-box-warn" style="margin-bottom: 12px;">
				<?php
				echo esc_html(
					sprintf(
						SLG_I18n::t(
							'Regola attiva: finestra riconferma %s%s · minimo %d fallimenti consecutivi · ricontrollo: %s.',
							'Active rule: re-confirmation window %s%s · minimum %d consecutive failures · recheck: %s.'
						),
						$window_lbl,
						$is_custom ? SLG_I18n::t( ' (personalizzato)', ' (custom)' ) : '',
						$min_fails,
						$re_lbl
					)
				);
				?>
				&nbsp;
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=guide#slg-guide-reconfirm' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Apri guida', 'Open guide' ) ); ?></a>
				·
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Modifica impostazioni', 'Edit settings' ) ); ?></a>
				<?php if ( ! empty( $timing_note['is_warning'] ) ) : ?>
					<div class="slg-timing-note is-warning" style="margin-top:8px;">
						<?php echo esc_html( $timing_note['text'] ); ?>
						&nbsp;
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-schedule-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Attiva controllo dedicato', 'Enable dedicated recheck' ) ); ?></a>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>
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
										<?php echo esc_html( SLG_I18n::t( 'Aggiungi alle eccezioni', 'Add to exceptions' ) ); ?>
									</button>
								<?php endif; ?>
							</div>
							<?php if ( 'ignored' !== (string) $row['status'] ) : ?>
								<?php self::render_inline_ignore_panel( (int) $row['id'] ); ?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( SLG_I18n::format_link_status( (string) $row['status'] ) ); ?></td>
						<td>
							<span><?php echo esc_html( null !== $row['http_code'] ? (string) $row['http_code'] : 'ERR' ); ?></span>
							<?php if ( ! empty( $row['last_error'] ) ) : ?>
								<div class="slg-error-note"><?php echo esc_html( (string) $row['last_error'] ); ?></div>
							<?php endif; ?>
						</td>
						<td>
							<?php echo esc_html( (string) $row['consecutive_failures'] ); ?>x
							<?php if ( 'pending_recheck' === (string) $row['status'] && ! empty( $row['first_failed_at'] ) ) : ?>
								<div class="slg-pending-meta"><?php echo esc_html( SLG_I18n::format_pending_elapsed( (string) $row['first_failed_at'], $window_h ) ); ?></div>
							<?php endif; ?>
						</td>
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

	private static function render_links_tab( array $live, array $settings ): void {
		global $wpdb;
		$table         = SLG_Database::links_table();
		$counts        = $live['counts'];
		$is_running    = ( 'running' === $live['scan_status'] );
		$pending       = (int) $counts['pending_recheck'] + (int) $counts['confirmed_broken'];
		$status_filter = sanitize_key( (string) ( $_GET['status'] ?? 'all' ) );
		$search_query  = trim( sanitize_text_field( wp_unslash( (string) ( $_GET['s'] ?? '' ) ) ) );
		$window_h      = max( 1, (int) ( $settings['confirmation_window_hours'] ?? 168 ) );
		$window_lbl    = SLG_I18n::format_confirmation_window( $window_h );
		$is_custom     = SLG_I18n::is_custom_confirmation_window( $settings );
		$scan_freq     = (string) ( $settings['scan_frequency'] ?? 'weekly' );
		$freq_lbl      = SLG_I18n::format_scan_frequency( $scan_freq );
		$re_sched      = (string) ( $settings['pending_recheck_schedule'] ?? 'next_scan' );
		$re_lbl        = SLG_I18n::format_pending_recheck_schedule( $re_sched, $scan_freq );
		$timing_note   = SLG_I18n::get_reconfirm_timing_note( $settings );
		$min_fails     = max( 2, (int) ( $settings['min_consecutive_failures'] ?? 2 ) );
		$cooldown_days = (int) round( max( 4320, (int) ( $settings['email_cooldown_hours'] ?? 4320 ) ) / 24 );
		$email_on      = ! empty( $settings['email_enabled'] );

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
				<div class="slg-info-box-links">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=guide#slg-guide-statuses' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Leggi la guida completa agli stati', 'Read the full status guide' ) ); ?></a>
				</div>
			</div>
		<?php elseif ( 'pending_recheck' === $status_filter ) : ?>
			<div class="slg-info-box slg-info-box-warn">
				<div class="slg-info-box-title">
					<strong><?php echo esc_html( SLG_I18n::t( 'Come funziona la riconferma', 'How re-confirmation works' ) ); ?></strong>
					<?php if ( $is_custom ) : ?>
						<span class="slg-inline-badge"><?php echo esc_html( SLG_I18n::t( 'Periodo personalizzato', 'Custom period' ) ); ?></span>
					<?php endif; ?>
				</div>
				<ul class="slg-info-box-list">
					<li>
						<strong><?php echo esc_html( SLG_I18n::t( 'Finestra attiva:', 'Active window:' ) ); ?></strong>
						<?php
						if ( $is_custom ) {
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'nelle Impostazioni è stato scelto un periodo personalizzato di %s con almeno %d fallimenti consecutivi prima di confermare un link come rotto.',
										'a custom period of %s with at least %d consecutive failures is configured in Settings before confirming a link as broken.'
									),
									$window_lbl,
									$min_fails
								)
							);
						} else {
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'%s con almeno %d fallimenti consecutivi prima di confermare un link come rotto.',
										'%s with at least %d consecutive failures before confirming a link as broken.'
									),
									$window_lbl,
									$min_fails
								)
							);
						}
						?>
					</li>
					<li>
						<strong><?php echo esc_html( SLG_I18n::t( 'Ogni quanto viene ricontrollato:', 'How often it is rechecked:' ) ); ?></strong>
						<?php
						if ( 'next_scan' !== $re_sched && '' !== (string) ( $live['next_pending_label'] ?? '' ) ) {
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'i soli link in riconferma vengono verificati con %s (prossimo previsto: %s), indipendentemente dalla scansione completa (%s), oppure subito cliccando «Ricontrolla i link in sospeso ora». Se non ci sono link in sospeso il controllo non esegue alcuna richiesta.',
										'only pending links are checked on a %s (next scheduled: %s), independently from the full scan (%s), or immediately by clicking "Recheck pending links now". When no links are pending, zero requests are made.'
									),
									$re_lbl,
									(string) $live['next_pending_label'],
									$freq_lbl
								)
							);
						} else {
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'i link in riconferma vengono verificati automaticamente %s (prossima prevista: %s), oppure subito cliccando «Ricontrolla i link in sospeso ora».',
										'pending links are automatically rechecked %s (next scheduled: %s), or immediately by clicking "Recheck pending links now".'
									),
									$re_lbl,
									$live['next_label']
								)
							);
						}
						?>
					</li>
					<li>
						<strong><?php echo esc_html( SLG_I18n::t( 'Se supera il controllo:', 'If the check passes:' ) ); ?></strong>
						<?php
						echo esc_html(
							SLG_I18n::t(
								'torna immediatamente in stato Sani (o Protetti WAF in caso di blocco anti-bot riconosciuto), azzerando il contatore dei fallimenti e la data del primo errore. Nessuna email inviata.',
								'it immediately returns to Healthy (or WAF protected if an anti-bot challenge is detected), resetting the failure counter and first-failure timestamp. No email is sent.'
							)
						);
						?>
					</li>
					<li>
						<strong><?php echo esc_html( SLG_I18n::t( 'Se non supera il controllo:', 'If the check fails:' ) ); ?></strong>
						<?php
						if ( $email_on ) {
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'resta «In riconferma» finché non trascorre l’intera finestra (%s) e raggiunge almeno %d fallimenti consecutivi. Superate entrambe le soglie passa a «Confermati rotti» e parte il report via email (nessun reinvio dello stesso link per almeno %d giorni).',
										'it stays "Pending recheck" until the full window (%s) has elapsed and at least %d consecutive failures are reached. Once both thresholds are met, it becomes "Confirmed broken" and triggers the email report (no repeat alert for the same link for at least %d days).'
									),
									$window_lbl,
									$min_fails,
									$cooldown_days
								)
							);
						} else {
							echo esc_html(
								sprintf(
									SLG_I18n::t(
										'resta «In riconferma» finché non trascorre l’intera finestra (%s) e raggiunge almeno %d fallimenti consecutivi. Superate entrambe le soglie passa a «Confermati rotti» (alert via email attualmente disattivati nelle Impostazioni).',
										'it stays "Pending recheck" until the full window (%s) has elapsed and at least %d consecutive failures are reached. Once both thresholds are met, it becomes "Confirmed broken" (email alerts are currently disabled in Settings).'
									),
									$window_lbl,
									$min_fails
								)
							);
						}
						?>
					</li>
				</ul>
				<div class="slg-timing-note <?php echo ! empty( $timing_note['is_warning'] ) ? 'is-warning' : ''; ?>" style="margin-top:10px;">
					<?php echo esc_html( $timing_note['text'] ); ?>
				</div>
				<div class="slg-info-box-links">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Personalizza tempo di riconferma', 'Customize re-confirmation window' ) ); ?></a>
					·
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-schedule-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Frequenza ricontrollo riconferme', 'Pending recheck schedule' ) ); ?></a>
					·
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=guide#slg-guide-reconfirm' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Apri la Guida completa', 'Open full Guide' ) ); ?></a>
				</div>
			</div>
		<?php elseif ( 'confirmed_broken' === $status_filter ) : ?>
			<div class="slg-info-box slg-info-box-danger">
				<div class="slg-info-box-title">
					<strong><?php echo esc_html( SLG_I18n::t( 'Link confermati rotti', 'Confirmed broken links' ) ); ?></strong>
					<?php if ( $is_custom ) : ?>
						<span class="slg-inline-badge"><?php echo esc_html( SLG_I18n::t( 'Periodo personalizzato', 'Custom period' ) ); ?></span>
					<?php endif; ?>
				</div>
				<?php
				echo esc_html(
					sprintf(
						SLG_I18n::t(
							'Questi link hanno fallito per almeno %d verifiche consecutive nell’arco di almeno %s%s. Correggili nell’editor oppure usa «Aggiungi alle eccezioni» per escluderli temporaneamente o in modo permanente. %s',
							'These links failed at least %d consecutive checks over at least %s%s. Fix them in the editor or use "Add to exceptions" to exclude them temporarily or permanently. %s'
						),
						$min_fails,
						$window_lbl,
						$is_custom ? SLG_I18n::t( ' (periodo personalizzato impostato nelle Impostazioni)', ' (custom period set in Settings)' ) : '',
						$email_on
							? sprintf( SLG_I18n::t( 'Ogni link viene notificato via email al massimo una volta ogni %d giorni.', 'Each link is emailed at most once every %d days.' ), $cooldown_days )
							: SLG_I18n::t( 'Gli alert via email sono attualmente disattivati nelle Impostazioni.', 'Email alerts are currently disabled in Settings.' )
					)
				);
				?>
				<div class="slg-info-box-links">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Modifica finestra di riconferma', 'Edit re-confirmation window' ) ); ?></a>
					·
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=guide#slg-guide-statuses' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Guida agli stati', 'Status guide' ) ); ?></a>
				</div>
			</div>
		<?php elseif ( 'unverified' === $status_filter ) : ?>
			<div class="slg-info-box">
				<strong><?php echo esc_html( SLG_I18n::t( 'Cos’è lo stato Da verificare?', 'What does Unverified mean?' ) ); ?></strong>
				<?php
				echo esc_html(
					sprintf(
						SLG_I18n::t(
							'Sono link appena indicizzati da articoli, pagine o menu (oppure reimpostati dopo un aggiornamento) che non sono ancora stati testati neppure una volta. A differenza di «In riconferma», non hanno ancora registrato alcun errore. Verranno controllati automaticamente alla prossima scansione (%s) o subito con il pulsante qui sotto.',
							'These are newly indexed links from posts, pages, or menus (or links reset after an upgrade) that have not been tested yet. Unlike "Pending recheck", they have not recorded any error. They will be checked on the next scheduled scan (%s) or immediately using the button below.'
						),
						$freq_lbl
					)
				);
				?>
				<div class="slg-info-box-links">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=guide#slg-guide-diff' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Differenza tra Da verificare e In riconferma', 'Difference between Unverified and Pending recheck' ) ); ?></a>
				</div>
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
									<?php echo esc_html( SLG_I18n::t( 'Aggiungi alle eccezioni', 'Add to exceptions' ) ); ?>
								</button>
							<?php endif; ?>
						</div>
						<?php if ( 'ignored' !== (string) $r['status'] ) : ?>
							<?php self::render_inline_ignore_panel( (int) $r['id'] ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( SLG_I18n::format_link_status( (string) $r['status'] ) ); ?></td>
					<td>
						<span><?php echo esc_html( null !== $r['http_code'] ? (string) $r['http_code'] : ( 'unverified' === $r['status'] ? '—' : 'ERR' ) ); ?></span>
						<?php if ( ! empty( $r['last_error'] ) ) : ?>
							<div class="slg-error-note"><?php echo esc_html( (string) $r['last_error'] ); ?></div>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) $r['verification_method'] ); ?></td>
					<td>
						<?php echo esc_html( (string) $r['consecutive_failures'] ); ?>x
						<?php if ( 'pending_recheck' === (string) $r['status'] && ! empty( $r['first_failed_at'] ) ) : ?>
							<div class="slg-pending-meta"><?php echo esc_html( SLG_I18n::format_pending_elapsed( (string) $r['first_failed_at'], $window_h ) ); ?></div>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_exceptions_tab(): void {
		$rules = SLG_Exceptions::get_all_rules();
		$now   = time();
		?>
		<div class="slg-info-box" style="margin-bottom: 16px;">
			<strong><?php echo esc_html( SLG_I18n::t( 'Come creare e gestire le eccezioni', 'How to create and manage exceptions' ) ); ?></strong>
			<ul class="slg-info-box-list">
				<li>
					<strong><?php echo esc_html( SLG_I18n::t( 'Dominio:', 'Domain:' ) ); ?></strong>
					<?php echo esc_html( SLG_I18n::t( 'esclude un intero sito e tutti i suoi sottodomini (esempio: esempio.com).', 'excludes an entire site and all its subdomains (example: example.com).' ) ); ?>
				</li>
				<li>
					<strong><?php echo esc_html( SLG_I18n::t( 'URL esatto:', 'Exact URL:' ) ); ?></strong>
					<?php echo esc_html( SLG_I18n::t( 'esclude un singolo indirizzo specifico (esempio: https://esempio.com/pagina).', 'excludes a single specific address (example: https://example.com/page).' ) ); ?>
				</li>
				<li>
					<strong><?php echo esc_html( SLG_I18n::t( 'Pattern wildcard (*):', 'Wildcard pattern (*):' ) ); ?></strong>
					<?php echo esc_html( SLG_I18n::t( 'usa * come jolly per escludere intere sezioni o URL simili (esempio: https://esempio.com/archivio/*).', 'use * as a wildcard to exclude sections or similar URLs (example: https://example.com/archive/*).' ) ); ?>
				</li>
				<li>
					<strong><?php echo esc_html( SLG_I18n::t( 'Codice HTTP:', 'HTTP status code:' ) ); ?></strong>
					<?php echo esc_html( SLG_I18n::t( 'ignora ovunque un codice specifico (esempio: 403 o 999).', 'ignores a specific status code globally (example: 403 or 999).' ) ); ?>
				</li>
				<li>
					<strong><?php echo esc_html( SLG_I18n::t( 'Permanente o Temporanea:', 'Permanent or Temporary:' ) ); ?></strong>
					<?php echo esc_html( SLG_I18n::t( 'scegli Permanente per escludere la regola finché non la disattivi/elimini, oppure Temporanea per farla scadere in automatico (alla scadenza i link tornano in «Da verificare»). Puoi anche aggiungere un singolo link cliccando «Aggiungi alle eccezioni» da Panoramica o Link rilevati.', 'choose Permanent to keep excluding until you disable/delete it, or Temporary to auto-expire (links return to "Unverified" on expiry). You can also add a single link via "Add to exceptions" in Overview or Detected Links.' ) ); ?>
				</li>
			</ul>
		</div>

		<div class="slg-card-box" style="margin-bottom: 20px;">
			<h3 style="margin: 0 0 8px;"><?php echo esc_html( SLG_I18n::t( 'Crea una nuova eccezione', 'Create a new exception' ) ); ?></h3>
			<form method="post" class="slg-exception-form">
				<?php wp_nonce_field( 'slg_admin_action_add_exception' ); ?>
				<input type="hidden" name="slg_action" value="add_exception" />
				<table class="form-table" role="presentation" style="margin-top: 0;">
					<tr>
						<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Tipo regola', 'Rule type' ) ); ?></th>
						<td>
							<select name="rule_type" class="slg-exc-type">
								<option value="domain"><?php echo esc_html( SLG_I18n::t( 'Dominio', 'Domain' ) ); ?></option>
								<option value="exact_url"><?php echo esc_html( SLG_I18n::t( 'URL esatto', 'Exact URL' ) ); ?></option>
								<option value="pattern"><?php echo esc_html( SLG_I18n::t( 'Pattern wildcard (*)', 'Wildcard pattern (*)' ) ); ?></option>
								<option value="status_code"><?php echo esc_html( SLG_I18n::t( 'Codice HTTP', 'HTTP status code' ) ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Valore', 'Value' ) ); ?></th>
						<td>
							<input type="text" class="regular-text slg-exc-value" name="rule_value" placeholder="<?php echo esc_attr( SLG_I18n::t( 'esempio.com', 'example.com' ) ); ?>" required />
							<p class="description slg-exc-hint"><?php echo esc_html( SLG_I18n::t( 'Inserisci solo il dominio senza https:// (include automaticamente i sottodomini, es. blog.esempio.com).', 'Enter the domain without https:// (automatically matches subdomains like blog.example.com).' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Filtro codice HTTP (opzionale)', 'HTTP code filter (optional)' ) ); ?></th>
						<td>
							<input type="number" min="100" max="599" name="status_code_filter" placeholder="403" style="width:110px;" />
							<p class="description"><?php echo esc_html( SLG_I18n::t( 'Se impostato, l’eccezione si applica solo quando il server restituisce quel codice HTTP (lascia vuoto per ignorare sempre).', 'When set, the exception only applies when the server returns that HTTP code (leave blank to always ignore).' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Motivazione (opzionale)', 'Reason (optional)' ) ); ?></th>
						<td><input type="text" class="regular-text" name="reason" placeholder="<?php echo esc_attr( SLG_I18n::t( 'Es. Sito in manutenzione fino a fine mese', 'E.g. Site under maintenance until end of month' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Durata eccezione', 'Exception duration' ) ); ?></th>
						<td>
							<div class="slg-reconfirm-controls">
								<select name="exception_duration_mode" class="slg-exc-duration-mode">
									<option value="permanent"><?php echo esc_html( SLG_I18n::t( 'Permanente (senza scadenza)', 'Permanent (no expiration)' ) ); ?></option>
									<option value="temporary"><?php echo esc_html( SLG_I18n::t( 'Temporanea (scade automaticamente)', 'Temporary (expires automatically)' ) ); ?></option>
								</select>
								<span class="slg-exc-temp-wrap" style="display:none;">
									<select name="exception_temp_preset" class="slg-exc-temp-preset">
										<option value="24"><?php echo esc_html( SLG_I18n::t( '24 ore', '24 hours' ) ); ?></option>
										<option value="168" selected><?php echo esc_html( SLG_I18n::t( '7 giorni', '7 days' ) ); ?></option>
										<option value="720"><?php echo esc_html( SLG_I18n::t( '30 giorni', '30 days' ) ); ?></option>
										<option value="2160"><?php echo esc_html( SLG_I18n::t( '90 giorni', '90 days' ) ); ?></option>
										<option value="4320"><?php echo esc_html( SLG_I18n::t( '6 mesi (180 giorni)', '6 months (180 days)' ) ); ?></option>
										<option value="custom"><?php echo esc_html( SLG_I18n::t( 'Personalizzata...', 'Custom...' ) ); ?></option>
									</select>
									<span class="slg-exc-custom-wrap" style="display:none;">
										<input type="number" min="1" max="1825" name="exception_custom_val" value="14" style="width:74px;" />
										<select name="exception_custom_unit">
											<option value="1"><?php echo esc_html( SLG_I18n::t( 'ore', 'hours' ) ); ?></option>
											<option value="24" selected><?php echo esc_html( SLG_I18n::t( 'giorni', 'days' ) ); ?></option>
											<option value="720"><?php echo esc_html( SLG_I18n::t( 'mesi', 'months' ) ); ?></option>
										</select>
									</span>
								</span>
							</div>
						</td>
					</tr>
				</table>
				<?php submit_button( SLG_I18n::t( 'Aggiungi alle eccezioni', 'Add to exceptions' ), 'primary', 'submit', false ); ?>
			</form>
		</div>

		<h3 style="margin: 18px 0 10px;"><?php echo esc_html( sprintf( SLG_I18n::t( 'Eccezioni configurate (%d)', 'Configured exceptions (%d)' ), count( $rules ) ) ); ?></h3>
		<?php if ( empty( $rules ) ) : ?>
			<p class="slg-guide-lead"><?php echo esc_html( SLG_I18n::t( 'Nessuna eccezione configurata al momento. Usa il modulo qui sopra oppure clicca «Aggiungi alle eccezioni» accanto a qualsiasi link in Panoramica o Link rilevati.', 'No exceptions configured yet. Use the form above or click "Add to exceptions" next to any link in Overview or Detected Links.' ) ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html( SLG_I18n::t( 'Tipo', 'Type' ) ); ?></th>
						<th><?php echo esc_html( SLG_I18n::t( 'Valore', 'Value' ) ); ?></th>
						<th>HTTP</th>
						<th><?php echo esc_html( SLG_I18n::t( 'Motivazione', 'Reason' ) ); ?></th>
						<th><?php echo esc_html( SLG_I18n::t( 'Durata / Scadenza', 'Duration / Expires' ) ); ?></th>
						<th><?php echo esc_html( SLG_I18n::t( 'Stato', 'Status' ) ); ?></th>
						<th><?php echo esc_html( SLG_I18n::t( 'Azioni', 'Actions' ) ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				$exp_fmt    = SLG_I18n::is_italian() ? 'd/m/Y H:i' : 'Y-m-d H:i';
				$type_names = array(
					'domain'      => SLG_I18n::t( 'Dominio', 'Domain' ),
					'exact_url'   => SLG_I18n::t( 'URL esatto', 'Exact URL' ),
					'pattern'     => SLG_I18n::t( 'Pattern (*)', 'Pattern (*)' ),
					'status_code' => SLG_I18n::t( 'Codice HTTP', 'HTTP code' ),
				);
				foreach ( $rules as $rule ) :
					$exp_raw    = (string) ( $rule['expires_at'] ?? '' );
					$exp_ts     = '' !== $exp_raw ? ( strtotime( $exp_raw . ' UTC' ) ?: 0 ) : 0;
					$is_expired = ( $exp_ts > 0 && $exp_ts <= $now );
					$r_type     = (string) $rule['rule_type'];
					?>
					<tr>
						<td><?php echo esc_html( $type_names[ $r_type ] ?? $r_type ); ?></td>
						<td style="word-break: break-all;"><code><?php echo esc_html( (string) $rule['rule_value'] ); ?></code></td>
						<td><?php echo esc_html( null !== $rule['status_code_filter'] ? (string) $rule['status_code_filter'] : '—' ); ?></td>
						<td><?php echo esc_html( '' !== trim( (string) ( $rule['reason'] ?? '' ) ) ? (string) $rule['reason'] : '—' ); ?></td>
						<td>
							<?php if ( '' === $exp_raw ) : ?>
								<span class="slg-guide-tag is-neutral"><?php echo esc_html( SLG_I18n::t( 'Permanente', 'Permanent' ) ); ?></span>
							<?php elseif ( $is_expired ) : ?>
								<span class="slg-guide-tag is-muted"><?php echo esc_html( SLG_I18n::t( 'Scaduta', 'Expired' ) ); ?></span>
								<div class="slg-error-note"><?php echo esc_html( wp_date( $exp_fmt, $exp_ts ) ); ?></div>
							<?php else : ?>
								<span class="slg-guide-tag is-warn"><?php echo esc_html( SLG_I18n::t( 'Temporanea', 'Temporary' ) ); ?></span>
								<div class="slg-error-note"><?php echo esc_html( sprintf( SLG_I18n::t( 'Fino al %s', 'Until %s' ), wp_date( $exp_fmt, $exp_ts ) ) ); ?></div>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( ! empty( $rule['enabled'] ) && ! $is_expired ? SLG_I18n::t( 'Attiva', 'Enabled' ) : SLG_I18n::t( 'Disattivata', 'Disabled' ) ); ?></td>
						<td style="display:flex; gap:8px;">
							<form method="post">
								<?php wp_nonce_field( 'slg_admin_action_toggle_exception' ); ?>
								<input type="hidden" name="slg_action" value="toggle_exception" />
								<input type="hidden" name="rule_id" value="<?php echo esc_attr( (string) $rule['id'] ); ?>" />
								<button type="submit" class="button button-small"><?php echo esc_html( ! empty( $rule['enabled'] ) ? SLG_I18n::t( 'Disattiva', 'Disable' ) : SLG_I18n::t( 'Attiva', 'Enable' ) ); ?></button>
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
		<?php endif; ?>
		<?php
	}

	private static function render_inline_ignore_panel( int $link_id ): void {
		?>
		<div class="slg-ignore-panel" data-ignore-panel="<?php echo esc_attr( (string) $link_id ); ?>" style="display:none;">
			<select class="slg-ignore-preset">
				<option value="0"><?php echo esc_html( SLG_I18n::t( 'Permanente', 'Permanent' ) ); ?></option>
				<option value="24"><?php echo esc_html( SLG_I18n::t( 'Temporanea: 24 ore', 'Temporary: 24 hours' ) ); ?></option>
				<option value="168" selected><?php echo esc_html( SLG_I18n::t( 'Temporanea: 7 giorni', 'Temporary: 7 days' ) ); ?></option>
				<option value="720"><?php echo esc_html( SLG_I18n::t( 'Temporanea: 30 giorni', 'Temporary: 30 days' ) ); ?></option>
				<option value="2160"><?php echo esc_html( SLG_I18n::t( 'Temporanea: 90 giorni', 'Temporary: 90 days' ) ); ?></option>
				<option value="4320"><?php echo esc_html( SLG_I18n::t( 'Temporanea: 6 mesi (180 giorni)', 'Temporary: 6 months (180 days)' ) ); ?></option>
				<option value="custom"><?php echo esc_html( SLG_I18n::t( 'Temporanea personalizzata...', 'Custom temporary...' ) ); ?></option>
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
				<?php echo esc_html( SLG_I18n::t( 'Aggiungi', 'Add' ) ); ?>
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
			<?php if ( '' !== (string) ( $live['next_pending_label'] ?? '' ) ) : ?>
				<div><strong><?php echo esc_html( SLG_I18n::t( 'Prossimo ricontrollo dedicato (link in riconferma):', 'Next dedicated recheck (pending links):' ) ); ?></strong> <span><?php echo esc_html( (string) $live['next_pending_label'] ); ?></span></div>
			<?php endif; ?>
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
				<tr id="slg-reconfirm-setting">
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Tempo di riconferma prima di segnalare un link rotto', 'Re-confirmation window before alerting' ) ); ?></th>
					<td>
						<?php
						$window_h      = max( 1, (int) ( $settings['confirmation_window_hours'] ?? 168 ) );
						$presets       = SLG_I18n::get_confirmation_window_presets();
						$is_custom     = SLG_I18n::is_custom_confirmation_window( $settings );
						$active_preset = $is_custom ? 'custom' : (string) $window_h;
						$custom_unit   = ( 0 === $window_h % 24 ) ? 'days' : 'hours';
						$custom_val    = ( 'days' === $custom_unit ) ? (int) ( $window_h / 24 ) : $window_h;
						$freq_lbl      = SLG_I18n::format_scan_frequency( (string) ( $settings['scan_frequency'] ?? 'weekly' ) );
						?>
						<div class="slg-reconfirm-controls">
							<select name="slg_settings[confirmation_window_preset]" class="slg-reconfirm-preset">
								<?php foreach ( $presets as $p_hours => $p_label ) : ?>
									<option value="<?php echo esc_attr( (string) $p_hours ); ?>" <?php selected( $active_preset, (string) $p_hours ); ?>>
										<?php echo esc_html( $p_label ); ?>
									</option>
								<?php endforeach; ?>
								<option value="custom" <?php selected( $active_preset, 'custom' ); ?>>
									<?php echo esc_html( SLG_I18n::t( 'Personalizzato...', 'Custom...' ) ); ?>
								</option>
							</select>
							<span class="slg-reconfirm-custom-wrap" style="<?php echo 'custom' === $active_preset ? 'display:inline-flex;' : 'display:none;'; ?>">
								<input type="number" min="1" max="2160" style="width:82px;" name="slg_settings[confirmation_window_custom_val]" class="slg-reconfirm-custom-val" value="<?php echo esc_attr( (string) $custom_val ); ?>" />
								<select name="slg_settings[confirmation_window_custom_unit]" class="slg-reconfirm-custom-unit">
									<option value="hours" <?php selected( $custom_unit, 'hours' ); ?>><?php echo esc_html( SLG_I18n::t( 'ore', 'hours' ) ); ?></option>
									<option value="days" <?php selected( $custom_unit, 'days' ); ?>><?php echo esc_html( SLG_I18n::t( 'giorni', 'days' ) ); ?></option>
								</select>
							</span>
							<input type="hidden" name="slg_settings[confirmation_window_hours]" class="slg-reconfirm-hours-hidden" value="<?php echo esc_attr( (string) $window_h ); ?>" />
						</div>
						<p class="description slg-reconfirm-preview" style="margin-top:6px; font-weight:500;" <?php echo $is_custom ? '' : 'hidden'; ?>>
							<?php
							if ( $is_custom ) {
								echo esc_html(
									sprintf(
										SLG_I18n::t(
											'Periodo personalizzato attivo: %s. Questo valore viene mostrato anche nel riquadro informativo dei link in riconferma.',
											'Active custom period: %s. This value is also shown in the Pending recheck info box.'
										),
										SLG_I18n::format_confirmation_window( $window_h )
									)
								);
							}
							?>
						</p>
						<p class="description">
							<?php
							echo esc_html(
								SLG_I18n::t(
									'Un link entra in «In riconferma» al primo errore e viene segnalato come «Confermato rotto» (con eventuale email) solo se rimane rotto per tutto questo intervallo (es. 24h, 48h, 7 giorni o un periodo personalizzato fino a 90 giorni / 2160 ore).',
									'A link enters "Pending recheck" on its first failure and is flagged "Confirmed broken" (triggering email alerts if enabled) only if it stays broken for this full period (e.g. 24h, 48h, 7 days, or a custom period up to 90 days / 2160 hours).'
								)
							);
							?>
							&nbsp;
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=guide#slg-guide-reconfirm' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Come funziona (Guida)', 'How it works (Guide)' ) ); ?></a>
						</p>
					</td>
				</tr>
				<tr id="slg-reconfirm-schedule-setting">
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Frequenza ricontrollo link in riconferma', 'Pending recheck schedule' ) ); ?></th>
					<td>
						<?php
						$pending_schedules = SLG_I18n::get_pending_recheck_schedules();
						$re_sched_active   = sanitize_key( (string) ( $settings['pending_recheck_schedule'] ?? 'next_scan' ) );
						if ( ! array_key_exists( $re_sched_active, $pending_schedules ) ) {
							$re_sched_active = 'next_scan';
						}
						$timing_note = SLG_I18n::get_reconfirm_timing_note( $settings );
						?>
						<select name="slg_settings[pending_recheck_schedule]" class="slg-reconfirm-schedule">
							<?php foreach ( $pending_schedules as $s_key => $s_label ) : ?>
								<option value="<?php echo esc_attr( $s_key ); ?>" <?php selected( $re_sched_active, $s_key ); ?>>
									<?php echo esc_html( $s_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php if ( 'next_scan' !== $re_sched_active && '' !== (string) ( $live['next_pending_label'] ?? '' ) ) : ?>
							<p class="description" style="margin-top:6px;">
								<?php
								echo esc_html(
									sprintf(
										SLG_I18n::t(
											'Prossimo passaggio dedicato previsto: %s.',
											'Next scheduled dedicated check: %s.'
										),
										(string) $live['next_pending_label']
									)
								);
								?>
							</p>
						<?php endif; ?>
						<p class="description">
							<?php
							echo esc_html(
								SLG_I18n::t(
									'Di default i link in riconferma vengono riverificati alla prossima scansione automatica completa. Se usi una scansione lenta (es. settimanale) ma vuoi rispettare una finestra più breve (es. 48 ore), scegli un intervallo dedicato: controlla solo i link «In riconferma» ed effettua 0 richieste HTTP quando non ce ne sono.',
									'By default, pending links are rechecked during the next scheduled full scan. If your full scan runs infrequently (e.g. weekly) but you want to honor a shorter window (e.g. 48 hours), pick a dedicated interval: it checks only "Pending recheck" links and makes 0 HTTP requests when none are pending.'
								)
							);
							?>
						</p>
						<div class="slg-timing-note <?php echo ! empty( $timing_note['is_warning'] ) ? 'is-warning' : ''; ?>" data-slg-timing-note>
							<?php echo esc_html( $timing_note['text'] ); ?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Fallimenti consecutivi minimi', 'Minimum consecutive failures' ) ); ?></th>
					<td>
						<input type="number" min="2" max="10" name="slg_settings[min_consecutive_failures]" value="<?php echo esc_attr( (string) $settings['min_consecutive_failures'] ); ?>" />
						<p class="description"><?php echo esc_html( SLG_I18n::t( 'Numero minimo di verifiche fallite di seguito richiesto insieme alla finestra di riconferma.', 'Minimum number of consecutive failed checks required together with the re-confirmation window.' ) ); ?></p>
					</td>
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
				<tr>
					<th scope="row"><?php echo esc_html( SLG_I18n::t( 'Disinstallazione', 'Uninstall' ) ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="slg_settings[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?> />
							<?php echo esc_html( SLG_I18n::t( 'Elimina impostazioni, link e statistiche quando il plugin viene eliminato', 'Delete settings, links and statistics when the plugin is deleted' ) ); ?>
						</label>
						<p class="description"><?php echo esc_html( SLG_I18n::t( 'Disattivato di default: eliminare e reinstallare il plugin conserva tutti i dati.', 'Off by default: deleting and reinstalling the plugin keeps all data.' ) ); ?></p>
					</td>
				</tr>
			</table>
			<div class="slg-unsaved-bar" data-slg-unsaved-bar hidden>
				<span><?php echo esc_html( SLG_I18n::t( 'Hai modifiche non salvate. Salva prima di cambiare tab o pagina.', 'You have unsaved changes. Save before switching tabs or leaving this page.' ) ); ?></span>
				<button type="submit" class="button button-primary"><?php echo esc_html( SLG_I18n::t( 'Salva impostazioni', 'Save settings' ) ); ?></button>
			</div>
			<?php submit_button( SLG_I18n::t( 'Salva impostazioni', 'Save settings' ) ); ?>
		</form>

		<div class="slg-modal-backdrop" data-slg-unsaved-modal hidden role="dialog" aria-modal="true" aria-labelledby="slg-unsaved-modal-title">
			<div class="slg-modal-card">
				<h2 id="slg-unsaved-modal-title"><?php echo esc_html( SLG_I18n::t( 'Modifiche non salvate', 'Unsaved changes' ) ); ?></h2>
				<p><?php echo esc_html( SLG_I18n::t( 'Hai modificato alcune impostazioni senza salvarle. Se cambi tab o lasci questa pagina ora, le modifiche andranno perse.', 'You changed some settings without saving. If you switch tabs or leave this page now, your changes will be lost.' ) ); ?></p>
				<div class="slg-modal-actions">
					<button type="button" class="button button-primary" data-slg-modal-stay><?php echo esc_html( SLG_I18n::t( 'Resta e salva', 'Stay and save' ) ); ?></button>
					<button type="button" class="button slg-btn-danger-outline" data-slg-modal-leave><?php echo esc_html( SLG_I18n::t( 'Esci senza salvare', 'Leave without saving' ) ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_guide_tab( array $settings, array $live ): void {
		$window_h      = max( 1, (int) ( $settings['confirmation_window_hours'] ?? 168 ) );
		$window_lbl    = SLG_I18n::format_confirmation_window( $window_h );
		$is_custom     = SLG_I18n::is_custom_confirmation_window( $settings );
		$scan_freq     = (string) ( $settings['scan_frequency'] ?? 'weekly' );
		$freq_lbl      = SLG_I18n::format_scan_frequency( $scan_freq );
		$re_sched      = (string) ( $settings['pending_recheck_schedule'] ?? 'next_scan' );
		$re_lbl        = SLG_I18n::format_pending_recheck_schedule( $re_sched, $scan_freq );
		$timing_note   = SLG_I18n::get_reconfirm_timing_note( $settings );
		$min_fails     = max( 2, (int) ( $settings['min_consecutive_failures'] ?? 2 ) );
		$cooldown_days = (int) round( max( 4320, (int) ( $settings['email_cooldown_hours'] ?? 4320 ) ) / 24 );
		$email_on      = ! empty( $settings['email_enabled'] );
		?>
		<div class="slg-guide-wrap">
			<div class="slg-info-box">
				<strong><?php echo esc_html( SLG_I18n::t( 'Configurazione attiva in questo momento', 'Current active configuration' ) ); ?></strong>
				<div class="slg-guide-summary">
					<div>
						<span class="slg-guide-summary-label"><?php echo esc_html( SLG_I18n::t( 'Scansione automatica', 'Automatic scan' ) ); ?></span>
						<strong><?php echo esc_html( $freq_lbl ); ?></strong>
						<span class="slg-error-note"><?php echo esc_html( sprintf( SLG_I18n::t( 'Prossima: %s', 'Next: %s' ), $live['next_label'] ) ); ?></span>
					</div>
					<div>
						<span class="slg-guide-summary-label"><?php echo esc_html( SLG_I18n::t( 'Finestra di riconferma', 'Re-confirmation window' ) ); ?></span>
						<strong>
							<?php echo esc_html( $window_lbl ); ?>
							<?php if ( $is_custom ) : ?>
								<span class="slg-inline-badge"><?php echo esc_html( SLG_I18n::t( 'Personalizzato', 'Custom' ) ); ?></span>
							<?php endif; ?>
						</strong>
						<span class="slg-error-note"><a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Modifica', 'Change' ) ); ?></a></span>
					</div>
					<div>
						<span class="slg-guide-summary-label"><?php echo esc_html( SLG_I18n::t( 'Ricontrollo riconferme', 'Pending recheck' ) ); ?></span>
						<strong><?php echo esc_html( $re_lbl ); ?></strong>
						<?php if ( 'next_scan' !== $re_sched && '' !== (string) ( $live['next_pending_label'] ?? '' ) ) : ?>
							<span class="slg-error-note"><?php echo esc_html( sprintf( SLG_I18n::t( 'Prossimo: %s', 'Next: %s' ), (string) $live['next_pending_label'] ) ); ?></span>
						<?php endif; ?>
						<span class="slg-error-note"><a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=settings#slg-reconfirm-schedule-setting' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Modifica', 'Change' ) ); ?></a></span>
					</div>
					<div>
						<span class="slg-guide-summary-label"><?php echo esc_html( SLG_I18n::t( 'Fallimenti minimi', 'Minimum failures' ) ); ?></span>
						<strong><?php echo esc_html( sprintf( SLG_I18n::t( '%d consecutivi', '%d consecutive' ), $min_fails ) ); ?></strong>
					</div>
					<div>
						<span class="slg-guide-summary-label"><?php echo esc_html( SLG_I18n::t( 'Alert via email', 'Email alerts' ) ); ?></span>
						<strong><?php echo esc_html( $email_on ? SLG_I18n::t( 'Attivi', 'Enabled' ) : SLG_I18n::t( 'Disattivati', 'Disabled' ) ); ?></strong>
						<span class="slg-error-note"><?php echo esc_html( sprintf( SLG_I18n::t( 'Anti-reinvio: %d giorni', 'Cooldown: %d days' ), $cooldown_days ) ); ?></span>
					</div>
				</div>
			</div>

			<section class="slg-guide-section" id="slg-guide-diff">
				<h2><?php echo esc_html( SLG_I18n::t( 'Differenza tra «Da verificare», «In riconferma» e «Confermati rotti»', 'Difference between "Unverified", "Pending recheck", and "Confirmed broken"' ) ); ?></h2>
				<p class="slg-guide-lead">
					<?php
					echo esc_html(
						SLG_I18n::t(
							'Sentinel Link Guard non segnala subito un link come rotto al primo errore: usa tre stati distinti per evitare falsi positivi causati da rallentamenti temporanei, riavvii del server o blocchi anti-bot.',
							'Sentinel Link Guard never flags a link as broken on the first failure: it uses three distinct states to prevent false positives caused by temporary slowdowns, server restarts, or anti-bot blocks.'
						)
					);
					?>
				</p>
				<table class="widefat striped slg-guide-compare">
					<thead>
						<tr>
							<th><?php echo esc_html( SLG_I18n::t( 'Stato', 'Status' ) ); ?></th>
							<th><?php echo esc_html( SLG_I18n::t( 'Significato', 'Meaning' ) ); ?></th>
							<th><?php echo esc_html( SLG_I18n::t( 'È un errore?', 'Is it an error?' ) ); ?></th>
							<th><?php echo esc_html( SLG_I18n::t( 'Invia email?', 'Sends email?' ) ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><span class="slg-guide-tag is-neutral"><?php echo esc_html( SLG_I18n::t( 'Da verificare', 'Unverified' ) ); ?></span></td>
							<td><?php echo esc_html( SLG_I18n::t( 'Link appena trovato in un articolo, pagina o menu (o reimpostato dopo un aggiornamento). Non è ancora stato controllato neppure una volta.', 'Link newly found in a post, page, or menu (or reset after an upgrade). It has not been tested even once yet.' ) ); ?></td>
							<td><?php echo esc_html( SLG_I18n::t( 'No, è solo in coda', 'No, just queued' ) ); ?></td>
							<td><?php echo esc_html( SLG_I18n::t( 'No', 'No' ) ); ?></td>
						</tr>
						<tr>
							<td><span class="slg-guide-tag is-warn"><?php echo esc_html( SLG_I18n::t( 'In riconferma', 'Pending recheck' ) ); ?></span></td>
							<td><?php echo esc_html( sprintf( SLG_I18n::t( 'Link già controllato che ha dato errore, ma non ha ancora raggiunto contemporaneamente i %d fallimenti consecutivi e la finestra di %s.', 'Already-checked link that failed, but has not yet reached both %d consecutive failures and the %s window.' ), $min_fails, $window_lbl ) ); ?></td>
							<td><?php echo esc_html( SLG_I18n::t( 'Sospetto / in osservazione', 'Suspicious / watching' ) ); ?></td>
							<td><?php echo esc_html( SLG_I18n::t( 'No (attende riconferma)', 'No (awaiting confirmation)' ) ); ?></td>
						</tr>
						<tr>
							<td><span class="slg-guide-tag is-danger"><?php echo esc_html( SLG_I18n::t( 'Confermati rotti', 'Confirmed broken' ) ); ?></span></td>
							<td><?php echo esc_html( sprintf( SLG_I18n::t( 'Link che ha continuato a fallire per almeno %d verifiche consecutive e almeno %s dal primo errore.', 'Link that kept failing for at least %d consecutive checks and at least %s since its first failure.' ), $min_fails, $window_lbl ) ); ?></td>
							<td><?php echo esc_html( SLG_I18n::t( 'Sì, confermato', 'Yes, confirmed' ) ); ?></td>
							<td><?php echo esc_html( $email_on ? sprintf( SLG_I18n::t( 'Sì (max 1 ogni %d gg)', 'Yes (max 1 per %d days)' ), $cooldown_days ) : SLG_I18n::t( 'No (email disattivate)', 'No (email disabled)' ) ); ?></td>
						</tr>
					</tbody>
				</table>
			</section>

			<section class="slg-guide-section" id="slg-guide-reconfirm">
				<h2><?php echo esc_html( SLG_I18n::t( 'Come funziona la riconferma', 'How re-confirmation works' ) ); ?></h2>
				<div class="slg-guide-flow">
					<div class="slg-guide-step">
						<span class="slg-guide-step-num">1</span>
						<strong><?php echo esc_html( SLG_I18n::t( 'Primo errore rilevato', 'First failure detected' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Quando un link non risponde correttamente (es. HTTP 404, 500 o DNS non trovato), viene messo in «In riconferma», il contatore sale a 1x e viene salvata la data/ora del primo fallimento.', 'When a link fails (e.g. HTTP 404, 500, or DNS not found), it moves to "Pending recheck", the counter becomes 1x, and the first failure timestamp is recorded.' ) ); ?></p>
					</div>
					<div class="slg-guide-step">
						<span class="slg-guide-step-num">2</span>
						<strong><?php echo esc_html( SLG_I18n::t( 'Quando viene ricontrollato', 'When it is rechecked' ) ); ?></strong>
						<p><?php echo esc_html( sprintf( SLG_I18n::t( 'Di default i link in riconferma vengono verificati alla prossima scansione automatica (%s). Se vuoi rispettare finestre più brevi (es. 48 ore con scansione settimanale), puoi attivare nelle Impostazioni un controllo dedicato solo ai link «In riconferma» (zero richieste se non ce ne sono). Attivo ora: %s. Puoi anche avviarlo subito con «Ricontrolla link in sospeso».', 'By default, pending links are rechecked at the next scheduled full scan (%s). To honor shorter windows (e.g. 48 hours on a weekly scan), enable a dedicated recheck interval in Settings that checks only "Pending recheck" links (zero requests when none are pending). Currently active: %s. You can also run it immediately via "Recheck pending links".' ), $freq_lbl, $re_lbl ) ); ?></p>
					</div>
					<div class="slg-guide-step">
						<span class="slg-guide-step-num">3a</span>
						<strong><?php echo esc_html( SLG_I18n::t( 'Se supera il controllo', 'If the check passes' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Torna subito in «Sani» (o in «Protetti WAF» se il server risponde con una challenge anti-bot), il contatore torna a 0x e la data del primo errore viene cancellata.', 'It immediately returns to "Healthy" (or "WAF protected" if the server returns an anti-bot challenge), the failure counter resets to 0x, and the first-failure timestamp is cleared.' ) ); ?></p>
					</div>
					<div class="slg-guide-step">
						<span class="slg-guide-step-num">3b</span>
						<strong><?php echo esc_html( SLG_I18n::t( 'Se continua a fallire', 'If it keeps failing' ) ); ?></strong>
						<p><?php echo esc_html( sprintf( SLG_I18n::t( 'Resta «In riconferma» finché non trascorrono almeno %s%s e i fallimenti consecutivi non raggiungono almeno %d. Solo allora diventa «Confermato rotto» ed entra nel report email.', 'It stays "Pending recheck" until at least %s%s have elapsed and consecutive failures reach at least %d. Only then does it become "Confirmed broken" and enter the email report.' ), $window_lbl, $is_custom ? SLG_I18n::t( ' (periodo personalizzato)', ' (custom period)' ) : '', $min_fails ) ); ?></p>
					</div>
				</div>
				<div class="slg-timing-note <?php echo ! empty( $timing_note['is_warning'] ) ? 'is-warning' : ''; ?>" style="margin-top:12px;">
					<?php echo esc_html( $timing_note['text'] ); ?>
				</div>
				<p class="slg-guide-note">
					<strong><?php echo esc_html( SLG_I18n::t( 'Esempio pratico:', 'Practical example:' ) ); ?></strong>
					<?php
					echo esc_html(
						SLG_I18n::t(
							'se imposti la finestra a 7 giorni (168 ore) nelle Impostazioni, un link che va offline per 1 o 2 giorni resta in «In riconferma» e non ricevi nessuna email. Se torna online entro il 6° giorno rientra automaticamente tra i Sani; se è ancora rotto dopo 7 giorni viene confermato e segnalato via email.',
							'if you set the window to 7 days (168 hours) in Settings, a link that goes down for 1 or 2 days stays in "Pending recheck" with zero emails sent. If it recovers by day 6 it returns to Healthy automatically; if it is still broken after 7 days it is confirmed and emailed.'
						)
					);
					?>
				</p>
			</section>

			<section class="slg-guide-section" id="slg-guide-statuses">
				<h2><?php echo esc_html( SLG_I18n::t( 'Tutti gli stati dei link spiegati', 'All link statuses explained' ) ); ?></h2>
				<div class="slg-guide-grid">
					<div class="slg-guide-card">
						<span class="slg-guide-tag is-ok"><?php echo esc_html( SLG_I18n::t( 'Sani', 'Healthy' ) ); ?></span>
						<p><?php echo esc_html( SLG_I18n::t( 'Il link risponde regolarmente (HTTP 2xx, 3xx o 206). Tutti i contatori di errore sono azzerati.', 'The link responds normally (HTTP 2xx, 3xx, or 206). All error counters are zero.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<span class="slg-guide-tag is-accent"><?php echo esc_html( SLG_I18n::t( 'Protetti WAF', 'WAF protected' ) ); ?></span>
						<p><?php echo esc_html( SLG_I18n::t( 'Il sito esiste ma blocca le richieste automatiche del server (Cloudflare, Vercel, Meta, Akamai o timeout IP confermato raggiungibile dal browser). Non genera falsi allarmi ma resta monitorato ad ogni scansione.', 'The site exists but blocks automated server probes (Cloudflare, Vercel, Meta, Akamai, or a server-IP timeout confirmed reachable from the browser). Causes no false alerts while staying monitored on every scan.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<span class="slg-guide-tag is-neutral"><?php echo esc_html( SLG_I18n::t( 'Da verificare', 'Unverified' ) ); ?></span>
						<p><?php echo esc_html( SLG_I18n::t( 'URL appena indicizzato o azzerato, mai testato. Puoi avviare subito la verifica dedicata dal filtro «Da verificare» oppure attendere la scansione automatica.', 'Newly indexed or reset URL, never tested yet. Run the dedicated check from the "Unverified" filter or wait for the next automatic scan.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<span class="slg-guide-tag is-warn"><?php echo esc_html( SLG_I18n::t( 'In riconferma', 'Pending recheck' ) ); ?></span>
						<p><?php echo esc_html( SLG_I18n::t( 'Ha fallito una o più verifiche ma è ancora dentro la finestra di tolleranza configurata. Sotto la colonna «Fallimenti» vedi il tempo già trascorso rispetto alla soglia.', 'Failed one or more checks but is still inside the configured grace window. Under the "Failures" column you can see elapsed time against the threshold.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<span class="slg-guide-tag is-danger"><?php echo esc_html( SLG_I18n::t( 'Confermati rotti', 'Confirmed broken' ) ); ?></span>
						<p><?php echo esc_html( SLG_I18n::t( 'Errore persistente oltre il tempo di riconferma e il numero minimo di tentativi. Clicca «Modifica nell’editor» per correggerlo o «Aggiungi alle eccezioni» per escluderlo temporaneamente o in modo permanente.', 'Persistent error past both the re-confirmation window and minimum failure count. Click "Edit in editor" to fix it or "Add to exceptions" to exclude it temporarily or permanently.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<span class="slg-guide-tag is-muted"><?php echo esc_html( SLG_I18n::t( 'Eccezioni', 'Exceptions' ) ); ?></span>
						<p>
							<?php echo esc_html( SLG_I18n::t( 'Link esclusi in modo permanente o temporaneo tramite dominio, URL esatto, pattern wildcard (*), codice HTTP o il pulsante «Aggiungi alle eccezioni». Le eccezioni temporanee si disattivano automaticamente alla scadenza.', 'Links excluded permanently or temporarily via domain, exact URL, wildcard pattern (*), HTTP code, or the "Add to exceptions" button. Temporary exceptions disable automatically on expiration.' ) ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Gestisci eccezioni', 'Manage exceptions' ) ); ?></a>
						</p>
					</div>
				</div>
			</section>

			<section class="slg-guide-section">
				<h2><?php echo esc_html( SLG_I18n::t( 'Altre funzioni utili da sapere', 'Other useful features to know' ) ); ?></h2>
				<div class="slg-guide-grid slg-guide-grid-2">
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Scansioni a blocchi senza timeout', 'Timeout-free chunked scans' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Il plugin indicizza il 100% di articoli, pagine, CPT, estratti e link dei menu, verificandoli a blocchi brevi (~16–18 secondi) con continuazione automatica via WP-Cron e polling live.', 'The plugin indexes 100% of posts, pages, CPTs, excerpts, and menu links, checking them in short chunks (~16–18 seconds) with automatic WP-Cron continuation and live polling.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Verifica dal browser (anti-blocco IP)', 'Browser verification (anti-IP-block)' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Se un sito va in timeout dall’IP condiviso del server (cURL error 28), il plugin può verificarlo dal tuo browser e spostarlo in «Protetti WAF» se risulta effettivamente online.', 'If a site times out from the server’s shared IP (cURL error 28), the plugin can verify it from your browser and move it to "WAF protected" when it is actually reachable online.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Sincronizzazione automatica dei post', 'Automatic post sync' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Quando modifichi, sostituisci, metti in bozza o elimini un articolo o voce di menu, i vecchi link vengono rimossi automaticamente dal database del plugin.', 'When you edit, replace, unpublish, or delete a post or menu item, obsolete links are immediately removed from the plugin database.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Email anti-spam & test sicuro', 'Anti-spam email & safe test' ) ); ?></strong>
						<p><?php echo esc_html( sprintf( SLG_I18n::t( 'Ogni link rotto confermato viene notificato al massimo una volta ogni %d giorni (minimo 6 mesi / 4320 ore). Se in futuro viene trovato un nuovo link rotto, la nuova email parte regolarmente e mostra i link già segnalati in un riquadro grigio di promemoria. Nelle Impostazioni puoi inviare una email di test simulata.', 'Each confirmed broken link is notified at most once every %d days (minimum 6 months / 4320 hours). If a new broken link is found later, the new email is still sent and lists previously reported links in a muted gray reminder box. You can send a safe simulation test email from Settings.' ), $cooldown_days ) ); ?></p>
					</div>
				</div>
			</section>

			<section class="slg-guide-section" id="slg-guide-faq">
				<h2><?php echo esc_html( SLG_I18n::t( 'Domande frequenti (Email, tempi e dubbi comuni)', 'Frequently Asked Questions (Email, timing & common questions)' ) ); ?></h2>
				<div class="slg-guide-grid slg-guide-grid-2">
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Un link già segnalato impedisce le email per nuovi link rotti?', 'Does an already-reported link block emails for new broken links?' ) ); ?></strong>
						<p><?php echo esc_html( sprintf( SLG_I18n::t( 'No. Il blocco anti-reinvio (%d giorni) vale singolarmente per ogni coppia URL + articolo. Quando viene confermato un nuovo link rotto, la nuova email parte regolarmente: il nuovo link è evidenziato in rosso in alto, mentre quelli già segnalati compaiono sotto in un riquadro grigio come promemoria (con la data del primo invio) senza azzerare la loro scadenza.', 'No. The cooldown (%d days) applies individually per URL + post pair. Whenever a new broken link is confirmed, a new email is sent immediately: new links appear in red at the top, while previously reported ones are listed below in a muted gray reminder box (with their original report date) without resetting their cooldown.' ), $cooldown_days ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'I link già segnalati possono far partire email da soli?', 'Can previously reported links trigger emails on their own?' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'No. Un’email viene inviata solo quando c’è almeno un nuovo link confermato rotto non ancora notificato negli ultimi 6 mesi (o oltre l’intervallo impostato). Il riquadro grigio appare quindi solo come contesto aggiuntivo dentro i report sui nuovi errori.', 'No. An email is dispatched only when there is at least one new confirmed broken link that has not been notified during the cooldown window. The gray reminder box appears strictly as extra context inside reports for new errors.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Con scansione ogni 7 giorni e riconferma a 2 giorni, cosa succede?', 'With a 7-day scan and 2-day re-confirmation, what happens?' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Dipende dall’opzione «Frequenza ricontrollo link in riconferma». Di default («Alla prossima scansione automatica») i 2 giorni sono una soglia minima e il ricontrollo avviene alla scansione settimanale successiva. Se attivi un controllo dedicato (6h, 12h, 24h o 48h), solo i link in riconferma vengono riverificati con quella cadenza rispettando tempi più brevi, con 0 richieste se non ci sono link in sospeso.', 'It depends on "Pending recheck schedule". By default ("At the next scheduled full scan"), 2 days is a minimum threshold and rechecking happens at the next weekly scan. If you enable a dedicated schedule (6h, 12h, 24h, or 48h), only pending links are rechecked on that cadence to honor shorter windows, making 0 requests when none are pending.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Il plugin funziona sia in italiano che in inglese?', 'Does the plugin support both Italian and English?' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Sì, automaticamente: quando la lingua di WordPress è impostata su italiano (it_*), tutta l’interfaccia, le email, i log e questa guida sono in italiano; per tutte le altre lingue passano automaticamente in inglese.', 'Yes, automatically: when WordPress uses an Italian locale (it_*), the entire interface, emails, logs, and this guide render in Italian; for all other locales they switch automatically to English.' ) ); ?></p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Come aggiungo eccezioni permanenti o temporanee?', 'How do I add permanent or temporary exceptions?' ) ); ?></strong>
						<p>
							<?php echo esc_html( SLG_I18n::t( 'Puoi crearle dalla scheda Eccezioni scegliendo tipo (dominio, URL esatto, wildcard * o codice HTTP) e durata (permanente o temporanea), oppure direttamente da una riga di Panoramica o Link rilevati cliccando «Aggiungi alle eccezioni».', 'Create them from the Exceptions tab by choosing a rule type (domain, exact URL, wildcard *, or HTTP code) and duration (permanent or temporary), or directly from any row in Overview or Detected Links via "Add to exceptions".' ) ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentinel-link-guard&tab=exceptions' ) ); ?>"><?php echo esc_html( SLG_I18n::t( 'Apri Eccezioni', 'Open Exceptions' ) ); ?></a>
						</p>
					</div>
					<div class="slg-guide-card">
						<strong><?php echo esc_html( SLG_I18n::t( 'Perché nei log non vedo più tutte le percentuali intermedie?', 'Why don’t logs show every intermediate percentage?' ) ); ?></strong>
						<p><?php echo esc_html( SLG_I18n::t( 'Per mantenere il Registro Log pulito e leggibile vengono registrati solo inizio e fine delle scansioni, interruzioni manuali, report email inviati, errori e modifiche alle eccezioni. L’avanzamento percentuale in tempo reale resta sempre visibile nella barra superiore durante la scansione.', 'To keep Scan Logs clean and readable, only scan start/completion, manual stops, email reports, errors, and exception changes are logged. Real-time percentage progress stays visible in the live progress bar while a scan runs.' ) ); ?></p>
					</div>
				</div>
			</section>
		</div>
		<?php
	}
}
