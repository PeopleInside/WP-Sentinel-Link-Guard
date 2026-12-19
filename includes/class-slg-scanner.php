<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Scanner {

	private const MUTEX_KEY       = 'slg_scan_mutex';
	private const STOP_FLAG_KEY   = 'slg_stop_flag';
	private const MUTEX_TTL       = 180; // 3 minutes per chunk
	private const TIME_BUDGET_SEC = 12;  // Budget + worst-case single URL (PER_URL_CAP_SEC) stays under 30s
	private const PER_URL_CAP_SEC = 17.0; // Total per-URL budget allowing HEAD + IPv4 Browser GET + Direct cURL fallback

	/**
	 * Registers post & menu lifecycle hooks so removed/replaced links are purged immediately.
	 */
	public static function init_hooks(): void {
		add_action( 'save_post', array( self::class, 'on_save_post' ), 20, 3 );
		add_action( 'before_delete_post', array( self::class, 'on_delete_post' ), 10, 1 );
		add_action( 'wp_trash_post', array( self::class, 'on_delete_post' ), 10, 1 );
		add_action( 'transition_post_status', array( self::class, 'on_transition_post_status' ), 10, 3 );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'on_save_nav_menu_item' ), 20, 3 );
	}

	public static function on_save_post( int $post_id, WP_Post $post, bool $update ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		self::sync_post_links( $post_id );
	}

	public static function on_delete_post( int $post_id ): void {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return;
		}
		$table = SLG_Database::links_table();
		$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
	}

	public static function on_transition_post_status( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			self::on_delete_post( (int) $post->ID );
		}
	}

	public static function on_save_nav_menu_item( int $menu_id, int $menu_item_db_id, array $args ): void {
		if ( $menu_item_db_id > 0 ) {
			self::sync_post_links( $menu_item_db_id );
		}
	}

	/**
	 * Synchronizes wp_slg_links for a single post or nav_menu_item, pruning any removed or replaced URLs.
	 */
	public static function sync_post_links( int $post_id ): void {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return;
		}
		$table = SLG_Database::links_table();
		$post  = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
			return;
		}

		if ( 'nav_menu_item' === $post->post_type ) {
			$raw_url    = (string) get_post_meta( $post_id, '_menu_item_url', true );
			$normalized = self::normalize_extracted_url( $raw_url );
			if ( '' === $normalized ) {
				$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
				return;
			}
			$hash = hash( 'sha256', $normalized );
			self::upsert_indexed_link( $table, $normalized, $post_id, (string) $post->post_title );
			$wpdb->query(
				$wpdb->prepare( "DELETE FROM {$table} WHERE post_id = %d AND url_hash != %s", $post_id, $hash )
			);
			return;
		}

		$post_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $post_types['attachment'] );
		if ( ! in_array( $post->post_type, $post_types, true ) ) {
			return;
		}

		self::sync_post_object( $post, $table );
	}

	private static function sync_post_object( WP_Post $post, string $table ): void {
		global $wpdb;
		$post_id = (int) $post->ID;
		$content = (string) $post->post_content . "\n" . (string) $post->post_excerpt;
		$found   = self::extract_urls_from_html( $content );

		foreach ( $found as $item ) {
			self::upsert_indexed_link( $table, $item['url'], $post_id, $item['anchor'] );
		}

		if ( empty( $found ) ) {
			$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
			return;
		}

		$hashes       = array_keys( $found );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed %s placeholders matching extracted hash array.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE post_id = %d AND url_hash NOT IN ({$placeholders})",
				array_merge( array( $post_id ), $hashes )
			)
		);
	}

	public static function sync_posts_for_statuses( array $statuses ): void {
		global $wpdb;
		if ( empty( $statuses ) ) {
			return;
		}
		$table        = SLG_Database::links_table();
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed %s placeholders for status array.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$table} WHERE post_id > 0 AND status IN ({$placeholders})",
				$statuses
			)
		);
		if ( ! is_array( $post_ids ) ) {
			return;
		}
		foreach ( $post_ids as $pid ) {
			self::sync_post_links( (int) $pid );
		}
	}

	/**
	 * Requests immediate interruption of any active full scan or pending recheck.
	 */
	public static function stop_scan(): array {
		set_transient( self::STOP_FLAG_KEY, 1, 90 );
		wp_clear_scheduled_hook( SLG_Cron::CONTINUE_HOOK );
		self::lock_clear( 'scan' );

		$state                          = slg_get_runtime_state();
		$notice                         = SLG_I18n::t( 'Scansione o ricontrollo interrotto manualmente.', 'Scan or recheck stopped manually.' );
		$state['scan_status']           = 'idle';
		$state['scan_mode']             = 'idle';
		$state['stop_requested']        = true;
		$state['last_notice']           = $notice;
		update_option( SLG_STATE_KEY, $state, false );

		SLG_Logger::log(
			'INFO',
			SLG_I18n::t( 'Scansione interrotta manualmente', 'Scan stopped manually' ),
			$notice
		);

		return array(
			'status'  => 'stopped',
			'stopped' => true,
			'notice'  => $notice,
		);
	}

	/**
	 * Checks both transient flag and database option (bypassing per-process option cache) so concurrent stop clicks take effect immediately.
	 */
	public static function is_stop_requested(): bool {
		wp_cache_delete( '_transient_' . self::STOP_FLAG_KEY, 'options' );
		wp_cache_delete( SLG_STATE_KEY, 'options' );
		if ( false !== get_transient( self::STOP_FLAG_KEY ) ) {
			return true;
		}
		$state = slg_get_runtime_state();
		return ! empty( $state['stop_requested'] );
	}

	/**
	 * Atomic lock built on INSERT IGNORE against the unique wp_options.option_name key
	 * (get_transient()+set_transient() is racy and may be served by a non-shared object cache).
	 */
	public static function lock_acquire( string $name, string $token, int $ttl ): bool {
		global $wpdb;
		$key   = 'slg_lock_' . sanitize_key( $name );
		$value = $token . '|' . ( time() + $ttl );
		$ins   = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $value )
		);
		if ( 1 === (int) $ins ) {
			return true;
		}
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		$parts   = explode( '|', $current );
		$expires = (int) ( $parts[1] ?? 0 );
		if ( '' === $current || $expires < time() ) {
			// Expired/stale lock: take over atomically (only one caller can match the old value).
			$took = $wpdb->query(
				$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $key, $current )
			);
			return 1 === (int) $took;
		}
		return false;
	}

	public static function lock_held( string $name, string $token ): bool {
		global $wpdb;
		$key     = 'slg_lock_' . sanitize_key( $name );
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		return str_starts_with( $current, $token . '|' );
	}

	public static function lock_release( string $name, string $token ): void {
		global $wpdb;
		$key = 'slg_lock_' . sanitize_key( $name );
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", $key, $wpdb->esc_like( $token . '|' ) . '%' )
		);
	}

	public static function lock_clear( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'slg_lock_' . sanitize_key( $name ) ) );
	}

	private static function clear_stop_flag(): void {
		delete_transient( self::STOP_FLAG_KEY );
		wp_cache_delete( '_transient_' . self::STOP_FLAG_KEY, 'options' );
	}

	/**
	 * Executes a mutex-protected, time-budgeted scan chunk.
	 * Schedules automatic continuation via WP-Cron whenever links remain, even for manual scans.
	 */
	public static function run_scan( string $trigger = 'manual', bool $start_new_cycle = false ): array {
		global $wpdb;

		if ( $start_new_cycle ) {
			self::clear_stop_flag();
		} elseif ( self::is_stop_requested() ) {
			$state = slg_get_runtime_state();
			return array(
				'status'    => 'stopped',
				'stopped'   => true,
				'checked'   => 0,
				'processed' => (int) $state['scan_processed_links'],
				'total'     => (int) $state['scan_total_links'],
				'percent'   => 0,
			);
		}

		$token = wp_generate_uuid4();
		if ( ! self::lock_acquire( 'scan', $token, self::MUTEX_TTL ) ) {
			$state = slg_get_runtime_state();
			$total = (int) $state['scan_total_links'];
			$done  = (int) $state['scan_processed_links'];
			return array(
				'status'    => 'running' === $state['scan_status'] ? 'in_progress' : 'locked',
				'checked'   => 0,
				'processed' => $done,
				'total'     => $total,
				'percent'   => $total > 0 ? (int) min( 100, round( ( $done / $total ) * 100 ) ) : 0,
			);
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
		}
		$started_at = microtime( true );

		try {
			$state    = slg_get_runtime_state();
			$settings = slg_get_settings();
			$table    = SLG_Database::links_table();

			if ( 'running' !== $state['scan_status'] || 'full' !== (string) $state['scan_mode'] || $start_new_cycle ) {
				self::clear_stop_flag();
				SLG_Exceptions::reactivate_expired_rules();
				self::index_all_site_links();

				$cycle_id    = (int) $state['current_cycle_id'] + 1;
				$total_links = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status != 'ignored'" );

				$state['scan_status']           = 'running';
				$state['scan_mode']             = 'full';
				$state['stop_requested']        = false;
				$state['current_cycle_id']      = $cycle_id;
				$state['scan_started_at']       = time();
				$state['scan_total_links']      = $total_links;
				$state['scan_processed_links']  = 0;
				$state['recheck_total']         = 0;
				$state['recheck_processed']     = 0;
				$state['recheck_healthy']       = 0;
				$state['recheck_waf']           = 0;
				$state['recheck_still_pending'] = 0;
				$state['last_notice']           = '';
				update_option( SLG_STATE_KEY, $state, false );

				SLG_Logger::log(
					'INFO',
					sprintf(
						'%s (%s)',
						SLG_I18n::t( 'Scansione avviata', 'Scan started' ),
						sanitize_key( $trigger )
					),
					sprintf(
						SLG_I18n::t( 'Indicizzati %d link attivi da verificare in tutto il sito.', 'Indexed %d active links to verify across the entire site.' ),
						$total_links
					)
				);
			}

			$cycle_id      = (int) $state['current_cycle_id'];
			$batch_size    = max( 10, min( 150, (int) $settings['batch_size'] ) );
			$links         = self::get_links_due_in_cycle( $cycle_id, $batch_size );
			$rules         = SLG_Exceptions::get_active_rules();
			$checked       = 0;
			$stopped       = false;
			$last_host_hit = array();

			foreach ( $links as $row ) {
				if ( self::is_stop_requested() ) {
					$stopped = true;
					break;
				}
				if ( ! self::lock_held( 'scan', $token ) ) {
					break;
				}
				if ( $checked > 0 && ( microtime( true ) - $started_at ) >= self::TIME_BUDGET_SEC ) {
					break;
				}

				$url  = (string) $row['url'];
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

				if ( '' !== $host && isset( $last_host_hit[ $host ] ) ) {
					$elapsed_ms = ( microtime( true ) - $last_host_hit[ $host ] ) * 1000;
					$wait_ms    = (int) $settings['host_throttle_ms'] - (int) $elapsed_ms;
					if ( $wait_ms > 0 && $wait_ms <= 1500 ) {
						usleep( $wait_ms * 1000 );
					}
				}

				$probe = self::probe_url_anti_false_positive( $url, $settings );
				if ( '' !== $host ) {
					$last_host_hit[ $host ] = microtime( true );
				}

				self::persist_probe_result( $row, $probe, $settings, $rules, $cycle_id );
				++$checked;

				// Flush real-time progress every 3 links so page reloads and polling stay live even during slow chunks.
				if ( 0 === $checked % 3 ) {
					$live_done                    = (int) $wpdb->get_var(
						$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status != 'ignored' AND last_cycle_id >= %d", $cycle_id )
					);
					$state['scan_processed_links'] = $live_done;
					slg_update_runtime_state( array( 'scan_processed_links' => $live_done ) );
				}
			}

			$processed = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status != 'ignored' AND last_cycle_id >= %d", $cycle_id )
			);
			$remaining = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status != 'ignored' AND last_cycle_id < %d", $cycle_id )
			);
			$total     = max( $processed + $remaining, (int) $state['scan_total_links'] );
			$percent   = $total > 0 ? (int) min( 100, round( ( $processed / $total ) * 100 ) ) : 100;

			if ( $stopped || self::is_stop_requested() ) {
				$stop_notice                   = sprintf(
					SLG_I18n::t( 'Scansione interrotta manualmente a %d / %d link (%d%%).', 'Scan stopped manually at %d / %d links (%d%%).' ),
					$processed,
					$total,
					$percent
				);
				$state['scan_status']          = 'idle';
				$state['scan_mode']            = 'idle';
				$state['stop_requested']       = true;
				$state['scan_total_links']     = $total;
				$state['scan_processed_links'] = $processed;
				$state['last_notice']          = $stop_notice;
				update_option( SLG_STATE_KEY, $state, false );
				wp_clear_scheduled_hook( SLG_Cron::CONTINUE_HOOK );

				return array(
					'status'    => 'stopped',
					'stopped'   => true,
					'checked'   => $checked,
					'processed' => $processed,
					'total'     => $total,
					'percent'   => $percent,
					'notice'    => $stop_notice,
				);
			}

			if ( $remaining > 0 ) {
				$state['scan_status']          = 'running';
				$state['scan_mode']            = 'full';
				$state['scan_total_links']     = $total;
				$state['scan_processed_links'] = $processed;
				slg_update_runtime_state(
					array(
						'scan_status'          => 'running',
						'scan_mode'            => 'full',
						'scan_total_links'     => $total,
						'scan_processed_links' => $processed,
					)
				);

				// Always schedule WP-Cron continuation so scans finish even if the browser tab is closed or refreshed.
				SLG_Cron::schedule_continuation();

				return array(
					'status'    => 'in_progress',
					'checked'   => $checked,
					'processed' => $processed,
					'total'     => $total,
					'percent'   => $percent,
				);
			}

			$total_duration_ms = max(
				(int) round( ( microtime( true ) - $started_at ) * 1000 ),
				( time() - (int) $state['scan_started_at'] ) * 1000
			);
			$done_notice = sprintf(
				SLG_I18n::t( 'Scansione completata: verificati tutti i %d link del sito.', 'Scan completed: verified all %d site links.' ),
				$total
			);

			$state['scan_status']           = 'idle';
			$state['scan_mode']             = 'idle';
			$state['stop_requested']        = false;
			$state['scan_total_links']      = $total;
			$state['scan_processed_links']  = $total;
			$state['last_scan_at']          = time();
			$state['last_scan_duration_ms'] = $total_duration_ms;
			$state['last_scan_trigger']     = sanitize_key( $trigger );
			$state['last_scan_checked']     = $total;
			$state['last_notice']           = $done_notice;
			update_option( SLG_STATE_KEY, $state, false );

			wp_clear_scheduled_hook( SLG_Cron::CONTINUE_HOOK );

			SLG_Logger::log(
				'INFO',
				sprintf(
					'%s (%s)',
					SLG_I18n::t( 'Scansione completata', 'Scan completed' ),
					sanitize_key( $trigger )
				),
				$done_notice,
				$total_duration_ms
			);

			$is_interactive = in_array( sanitize_key( $trigger ), array( 'manual', 'ajax' ), true );
			SLG_Mailer::maybe_send_confirmed_report( $is_interactive );

			return array(
				'status'      => 'completed',
				'checked'     => $checked,
				'processed'   => $total,
				'total'       => $total,
				'percent'     => 100,
				'duration_ms' => $total_duration_ms,
				'notice'      => $done_notice,
			);
		} finally {
			self::lock_release( 'scan', $token );
		}
	}

	private static function index_all_site_links(): void {
		global $wpdb;
		$table      = SLG_Database::links_table();
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $post_types['attachment'] );
		if ( empty( $post_types ) ) {
			$post_types = array( 'post', 'page' );
		}

		$seen_post_ids = array();
		$paged         = 1;
		do {
			$query = new WP_Query(
				array(
					'post_type'              => array_values( $post_types ),
					'post_status'            => 'publish',
					'posts_per_page'         => 100,
					'paged'                  => $paged,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			if ( empty( $query->posts ) ) {
				break;
			}

			foreach ( $query->posts as $post ) {
				$seen_post_ids[ (int) $post->ID ] = true;
				self::sync_post_object( $post, $table );
			}

			$count = count( $query->posts );
			++$paged;
			wp_reset_postdata();
		} while ( 100 === $count );

		$menu_urls = $wpdb->get_results(
			"SELECT p.ID, pm.meta_value, p.post_title
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			 WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND pm.meta_key = '_menu_item_url'",
			ARRAY_A
		);
		if ( is_array( $menu_urls ) ) {
			foreach ( $menu_urls as $item ) {
				$menu_id    = (int) $item['ID'];
				$seen_post_ids[ $menu_id ] = true;
				$normalized = self::normalize_extracted_url( (string) $item['meta_value'] );
				if ( '' !== $normalized ) {
					$hash = hash( 'sha256', $normalized );
					self::upsert_indexed_link( $table, $normalized, $menu_id, (string) $item['post_title'] );
					$wpdb->query(
						$wpdb->prepare( "DELETE FROM {$table} WHERE post_id = %d AND url_hash != %s", $menu_id, $hash )
					);
				} else {
					$wpdb->delete( $table, array( 'post_id' => $menu_id ), array( '%d' ) );
				}
			}
		}

		// Remove orphaned rows belonging to deleted, trashed, or unpublished posts.
		$db_post_ids = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$table} WHERE post_id > 0" );
		if ( is_array( $db_post_ids ) && ! empty( $db_post_ids ) ) {
			$orphans = array();
			foreach ( $db_post_ids as $pid ) {
				$int_pid = (int) $pid;
				if ( ! isset( $seen_post_ids[ $int_pid ] ) ) {
					$orphans[] = $int_pid;
				}
			}
			foreach ( array_chunk( $orphans, 100 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed %d placeholders for orphan cleanup.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id IN ({$placeholders})", $chunk ) );
			}
		}
	}

	private static function extract_urls_from_html( string $html ): array {
		$found = array();
		if ( '' === trim( $html ) ) {
			return $found;
		}
		if ( preg_match_all( '/<a\b[^>]*?\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))[^>]*>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$href       = '' !== ( $match[1] ?? '' ) ? $match[1] : ( '' !== ( $match[2] ?? '' ) ? $match[2] : (string) ( $match[3] ?? '' ) );
				$match[2]   = (string) ( $match[4] ?? '' );
				$normalized = self::normalize_extracted_url( $href );
				if ( '' === $normalized ) {
					continue;
				}
				$hash   = hash( 'sha256', $normalized );
				$anchor = wp_strip_all_tags( $match[2] );
				$clean  = function_exists( 'mb_substr' ) ? mb_substr( $anchor, 0, 255, 'UTF-8' ) : substr( $anchor, 0, 255 );
				$found[ $hash ] = array(
					'url'    => $normalized,
					'anchor' => $clean,
				);
			}
		}
		return $found;
	}

	private static function normalize_extracted_url( string $raw ): string {
		$url = trim( html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url || str_starts_with( $url, '#' ) || str_starts_with( $url, 'mailto:' ) || str_starts_with( $url, 'tel:' ) || str_starts_with( $url, 'javascript:' ) ) {
			return '';
		}
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( str_starts_with( $url, '/' ) ) {
			$url = home_url( $url );
		}
		if ( ! str_starts_with( $url, 'http://' ) && ! str_starts_with( $url, 'https://' ) ) {
			return '';
		}
		// Fragments never reach the server: strip them so #a/#b variants are not probed as separate links.
		$hash_pos = strpos( $url, '#' );
		if ( false !== $hash_pos ) {
			$url = substr( $url, 0, $hash_pos );
		}
		if ( '' === $url || strlen( $url ) > 2000 || preg_match( '/[\x00-\x1F\x7F\s]/', $url ) ) {
			return '';
		}
		return $url;
	}

	private static function upsert_indexed_link( string $table, string $url, int $post_id, string $anchor ): void {
		global $wpdb;
		$url_hash     = hash( 'sha256', $url );
		$clean_anchor = function_exists( 'mb_substr' ) ? mb_substr( $anchor, 0, 255, 'UTF-8' ) : substr( $anchor, 0, 255 );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (url_hash, url, post_id, anchor_text, status, last_cycle_id)
				 VALUES (%s, %s, %d, %s, 'unverified', 0)
				 ON DUPLICATE KEY UPDATE anchor_text = IF(VALUES(anchor_text) != '', VALUES(anchor_text), anchor_text)",
				$url_hash,
				$url,
				$post_id,
				$clean_anchor
			)
		);
	}

	/**
	 * Anti-false-positive HTTP/1.1 verification pipeline:
	 * 1. Sends authentic WordPress UA first (avoids SiteGround/CDN TLS-fingerprint mismatches against spoofed Chrome+Sec-Fetch headers).
	 * 2. On HEAD timeout, jumps immediately to GET over IPv4 with remaining budget instead of re-stalling on IPv6.
	 * 3. Falls back cleanly to GET, HTTP/1.1 close retry, isolated OpenSSL 3.5 EOF handler, HTTPS upgrade, and Browser/Preview UA retries.
	 */
	public static function probe_url_anti_false_positive( string $url, array $settings ): array {
		$safety = self::validate_external_url_ssrf( $url );
		if ( is_wp_error( $safety ) ) {
			return array(
				'ok'         => false,
				'http_code'  => null,
				'method'     => 'BLOCKED',
				'latency_ms' => 0,
				'waf'        => false,
				'error'      => $safety->get_error_message(),
			);
		}

		$get_timeout  = max( 6, min( 12, (int) $settings['request_timeout_sec'] ) );
		$head_timeout = min( 3, $get_timeout );
		$accept_lang  = SLG_I18n::is_italian() ? 'it-IT,it;q=0.9,en-US;q=0.8,en;q=0.7' : 'en-US,en;q=0.9';
		$wp_version   = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '7.2';
		$headers      = array(
			'User-Agent'      => 'WordPress/' . $wp_version . '; ' . home_url( '/' ),
			'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
			'Accept-Language' => $accept_lang,
			'Accept-Encoding' => 'gzip, deflate',
		);
		$browser_headers = array(
			'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
			'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
			'Accept-Language' => $accept_lang,
			'Accept-Encoding' => 'gzip, deflate',
		);

		$start    = microtime( true );
		$deadline = $start + self::PER_URL_CAP_SEC;
		$method   = 'HEAD';
		$probe    = self::execute_http_probe( $url, 'HEAD', $head_timeout, $headers, false );
		$code     = $probe['code'];

		$rem        = $deadline - microtime( true );
		$err_l      = strtolower( $probe['error'] );
		$is_timeout = $probe['is_error'] && ( str_contains( $err_l, 'timed out' ) || str_contains( $err_l, 'curl error 28' ) );

		// If HEAD hits a timeout, switch straight to Browser UA + IPv4 GET (escapes IPv6 stalls & WordPress-UA tarpits).
		if ( $rem >= 2.0 && $is_timeout ) {
			$method = 'GET (IPv4 Browser)';
			$probe  = self::execute_http_probe(
				$url,
				'GET',
				min( 7, max( 5, (int) ceil( $rem ) ) ),
				$browser_headers,
				true,
				array( 'ipresolve_v4' => true )
			);
			$code   = $probe['code'];

			$rem_curl = $deadline - microtime( true );
			$err_curl = strtolower( $probe['error'] );
			if ( $rem_curl >= 2.5 && $probe['is_error'] && ( str_contains( $err_curl, 'timed out' ) || str_contains( $err_curl, 'curl error 28' ) ) && function_exists( 'curl_init' ) ) {
				$direct = self::probe_direct_browser_curl( $url, min( 5, (int) floor( $rem_curl ) ), $browser_headers );
				if ( ! $direct['is_error'] ) {
					$probe  = $direct;
					$code   = $direct['code'];
					$method = 'GET (Direct cURL)';
				}
			}
		} elseif ( $rem >= 2.0 && ! empty( $settings['head_to_get_fallback'] ) && ! $probe['tls_eof_ok'] && ( $probe['is_error'] || null === $code || $code >= 400 ) ) {
			// Fall back to clean HTTP/1.1 GET (no Range header) on ANY error or non-2xx/3xx status (including 400, 403, 404, 502, 503).
			$method = 'HEAD -> GET';
			$probe  = self::execute_http_probe(
				$url,
				'GET',
				min( 8, max( $get_timeout, 7 ), (int) ceil( $rem ) ),
				$headers,
				true
			);
			$code   = $probe['code'];

			$rem2   = $deadline - microtime( true );
			$err_l2 = strtolower( $probe['error'] );
			if ( $rem2 >= 2.0 && $probe['is_error'] && ( str_contains( $err_l2, 'timed out' ) || str_contains( $err_l2, 'curl error 28' ) ) ) {
				$method = 'GET (IPv4 Browser)';
				$probe  = self::execute_http_probe(
					$url,
					'GET',
					min( 6, (int) ceil( $rem2 ) ),
					$browser_headers,
					true,
					array( 'ipresolve_v4' => true )
				);
				$code   = $probe['code'];
			}
		}

		// Handle OpenSSL 3.5 unexpected-EOF or HTTP/2 protocol resets cleanly without response truncation.
		$rem   = $deadline - microtime( true );
		$err_l = strtolower( $probe['error'] );
		if ( $rem >= 2.0 && $probe['is_error'] && ( str_contains( $err_l, 'unexpected eof' ) || str_contains( $err_l, 'curl error 92' ) || str_contains( $err_l, 'protocol_error' ) ) ) {
			$method        = 'GET (HTTP/1.1 clean retry)';
			$retry_headers = array_merge( $headers, array( 'Connection' => 'close' ) );
			$probe         = self::execute_http_probe( $url, 'GET', min( 6, (int) ceil( $rem ) ), $retry_headers, false, array( 'ipresolve_v4' => true ) );
			$code          = $probe['code'];
			$err_l         = strtolower( $probe['error'] );

			// Isolated standalone cURL fallback ONLY if OpenSSL 3.5 EOF persists after WordPress HTTP request failed.
			$rem2 = $deadline - microtime( true );
			if ( $rem2 >= 1.5 && $probe['is_error'] && str_contains( $err_l, 'unexpected eof' ) && function_exists( 'curl_init' ) ) {
				$eof_probe = self::probe_tls_eof_fallback( $url, min( 5, (int) ceil( $rem2 ) ), $retry_headers );
				if ( ! $eof_probe['is_error'] ) {
					$probe  = $eof_probe;
					$code   = $eof_probe['code'];
					$method = 'GET (TLS EOF ok)';
				}
			}
		}

		// Plain http:// fallback to https:// if port 80 is dropped/broken by firewall or strict TLS.
		$rem = $deadline - microtime( true );
		if ( $rem >= 2.0 && $probe['is_error'] && str_starts_with( strtolower( $url ), 'http://' ) ) {
			$https_url = 'https://' . substr( $url, 7 );
			$method    = 'GET (HTTPS upgrade)';
			$probe     = self::execute_http_probe( $https_url, 'GET', min( 6, (int) ceil( $rem ) ), $headers, false );
			$code      = $probe['code'];
		}

		// Clean desktop Browser UA fallback (without Sec-Fetch-* mismatch headers) if origin blocks WordPress UA with 400/403/406/502.
		$rem = $deadline - microtime( true );
		if ( $rem >= 2.0 && ! $probe['is_error'] && in_array( $code, array( 400, 403, 406, 502 ), true ) ) {
			$browser_headers = array(
				'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				'Accept-Language' => $accept_lang,
			);
			$retry_browser = self::execute_http_probe( $url, 'GET', min( 5, (int) ceil( $rem ) ), $browser_headers, true );
			if ( ! $retry_browser['is_error'] && null !== $retry_browser['code'] ) {
				if ( $retry_browser['code'] < 400 || in_array( $retry_browser['code'], array( 404, 410 ), true ) ) {
					$probe  = $retry_browser;
					$code   = $retry_browser['code'];
					$method = 'GET (Browser UA)';
				}
			}
		}

		// Social/link-preview User-Agent retry when edge servers still return HTTP 400/403 without JS cookies.
		$rem = $deadline - microtime( true );
		if ( $rem >= 2.0 && ! $probe['is_error'] && in_array( $code, array( 400, 403 ), true ) ) {
			$preview_headers = array(
				'User-Agent'      => 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.9',
			);
			$retry_preview = self::execute_http_probe( $url, 'GET', min( 5, (int) ceil( $rem ) ), $preview_headers, true );
			if ( ! $retry_preview['is_error'] && null !== $retry_preview['code'] ) {
				if ( $retry_preview['code'] < 400 || in_array( $retry_preview['code'], array( 404, 410 ), true ) ) {
					$probe  = $retry_preview;
					$code   = $retry_preview['code'];
					$method = 'GET (Preview UA)';
				}
			}
		}

		$latency_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( ! empty( $probe['tls_eof_ok'] ) && null !== $code && $code >= 200 && $code < 400 ) {
			return array(
				'ok'         => true,
				'http_code'  => $code,
				'method'     => $method,
				'latency_ms' => $latency_ms,
				'waf'        => false,
				'error'      => '',
			);
		}

		if ( $probe['is_error'] ) {
			return array(
				'ok'         => false,
				'http_code'  => null,
				'method'     => $method,
				'latency_ms' => $latency_ms,
				'waf'        => false,
				'error'      => function_exists( 'mb_substr' ) ? mb_substr( $probe['error'], 0, 200, 'UTF-8' ) : substr( $probe['error'], 0, 200 ),
			);
		}

		$raw_headers  = is_array( $probe['headers'] ?? null ) ? $probe['headers'] : array();
		$waf_detected = self::is_waf_or_antibot_response( $url, (int) $code, $probe['response'], $raw_headers );
		$is_ok        = ( $code >= 200 && $code < 400 ) || 206 === $code;

		return array(
			'ok'         => $is_ok,
			'http_code'  => $code,
			'method'     => $method,
			'latency_ms' => $latency_ms,
			'waf'        => $waf_detected,
			'error'      => $is_ok ? '' : sprintf( 'HTTP %d', (int) $code ),
		);
	}

	/**
	 * Executes a single SSRF-safe HTTP/1.1 request via WordPress HTTP API.
	 * IMPORTANT: Never attaches CURLOPT_HEADERFUNCTION on WordPress's cURL handle so core header parsing always succeeds.
	 */
	private static function execute_http_probe(
		string $url,
		string $method,
		int $timeout,
		array $headers,
		bool $limit_size,
		array $curl_opts = array()
	): array {
		$need_hook = ! empty( $curl_opts['ipresolve_v4'] );
		$curl_hook = static function ( mixed $handle ) use ( $curl_opts ): void {
			if ( ! function_exists( 'curl_setopt' ) || ( ! is_resource( $handle ) && ! ( $handle instanceof CurlHandle ) ) ) {
				return;
			}
			if ( ! empty( $curl_opts['ipresolve_v4'] ) && defined( 'CURL_IPRESOLVE_V4' ) ) {
				curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
			}
			curl_setopt( $handle, CURLOPT_FORBID_REUSE, true );
			curl_setopt( $handle, CURLOPT_FRESH_CONNECT, true );
		};

		$args = array(
			'method'             => $method,
			'httpversion'        => '1.1',
			'timeout'            => max( 2, $timeout ),
			'redirection'        => 5,
			'reject_unsafe_urls' => true,
			'headers'            => $headers,
		);
		if ( $limit_size && 'HEAD' !== strtoupper( $method ) ) {
			$args['limit_response_size'] = 131072;
		}

		if ( $need_hook ) {
			add_action( 'http_api_curl', $curl_hook, 99, 1 );
		}
		try {
			$response = wp_safe_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				$msg = $response->get_error_message();
				if ( stripos( $msg, 'valid url' ) !== false || stripos( $msg, 'url valido' ) !== false ) {
					$response = self::request_with_validated_redirects( $url, $args );
				}
			}
		} finally {
			if ( $need_hook ) {
				remove_action( 'http_api_curl', $curl_hook, 99 );
			}
		}

		if ( is_wp_error( $response ) ) {
			return array(
				'is_error'   => true,
				'tls_eof_ok' => false,
				'code'       => null,
				'response'   => null,
				'headers'    => array(),
				'error'      => $response->get_error_message(),
			);
		}

		return array(
			'is_error'   => false,
			'tls_eof_ok' => false,
			'code'       => (int) wp_remote_retrieve_response_code( $response ),
			'response'   => $response,
			'headers'    => array(),
			'error'      => '',
		);
	}

	/**
	 * Isolated standalone cURL helper used ONLY when OpenSSL 3.5 raises "unexpected eof while reading"
	 * after wp_safe_remote_request() fails. Enforces SSRF DNS/IP validation on every redirect hop.
	 */
	private static function probe_tls_eof_fallback( string $url, int $timeout, array $headers ): array {
		$current = str_replace( ' ', '%20', $url );
		$hdr_list = array();
		foreach ( $headers as $k => $v ) {
			$hdr_list[] = $k . ': ' . $v;
		}

		for ( $hop = 0; $hop < 5; $hop++ ) {
			$ips    = array();
			$safety = self::validate_external_url_ssrf( $current, $ips );
			if ( is_wp_error( $safety ) ) {
				return array(
					'is_error'   => true,
					'tls_eof_ok' => false,
					'code'       => null,
					'response'   => null,
					'headers'    => array(),
					'error'      => $safety->get_error_message(),
				);
			}

			$ch = curl_init( $current );
			if ( false === $ch ) {
				break;
			}

			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			$pin = self::curl_resolve_entries( $current, $ips, false );
			if ( ! empty( $pin ) && defined( 'CURLOPT_RESOLVE' ) ) {
				curl_setopt( $ch, CURLOPT_RESOLVE, $pin );
			}
			curl_setopt( $ch, CURLOPT_HEADER, true );
			curl_setopt( $ch, CURLOPT_NOBODY, true );
			curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );
			curl_setopt( $ch, CURLOPT_TIMEOUT, max( 2, $timeout ) );
			curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, max( 2, $timeout ) );
			curl_setopt( $ch, CURLOPT_HTTPHEADER, $hdr_list );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, true );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 2 );
			curl_setopt( $ch, CURLOPT_FORBID_REUSE, true );
			curl_setopt( $ch, CURLOPT_FRESH_CONNECT, true );
			if ( defined( 'CURL_HTTP_VERSION_1_1' ) ) {
				curl_setopt( $ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1 );
			}
			if ( defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
				curl_setopt( $ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
			}

			$raw      = curl_exec( $ch );
			$http     = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			$hdr_size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
			$errmsg   = curl_error( $ch );
			unset( $ch );

			$parsed_headers = array();
			if ( is_string( $raw ) && $hdr_size > 0 ) {
				$raw_hdr_block = substr( $raw, 0, $hdr_size );
				foreach ( explode( "\n", str_replace( "\r\n", "\n", $raw_hdr_block ) ) as $line ) {
					$pos = strpos( $line, ':' );
					if ( false !== $pos ) {
						$hname                    = strtolower( trim( substr( $line, 0, $pos ) ) );
						$hval                     = trim( substr( $line, $pos + 1 ) );
						$parsed_headers[ $hname ] = $hval;
					}
				}
			}

			if ( in_array( $http, array( 301, 302, 303, 307, 308 ), true ) && ! empty( $parsed_headers['location'] ) ) {
				$loc = $parsed_headers['location'];
				if ( class_exists( 'WP_Http' ) && method_exists( 'WP_Http', 'make_absolute_url' ) ) {
					$current = WP_Http::make_absolute_url( $loc, $current );
				} else {
					$current = $loc;
				}
				$current = str_replace( ' ', '%20', $current );
				continue;
			}

			if ( $http >= 200 && $http < 400 ) {
				return array(
					'is_error'   => false,
					'tls_eof_ok' => true,
					'code'       => $http,
					'response'   => null,
					'headers'    => $parsed_headers,
					'error'      => '',
				);
			}

			if ( $http >= 400 ) {
				return array(
					'is_error'   => false,
					'tls_eof_ok' => false,
					'code'       => $http,
					'response'   => null,
					'headers'    => $parsed_headers,
					'error'      => '',
				);
			}

			return array(
				'is_error'   => true,
				'tls_eof_ok' => false,
				'code'       => null,
				'response'   => null,
				'headers'    => array(),
				'error'      => '' !== $errmsg ? $errmsg : 'Unexpected TLS EOF',
			);
		}

		return array(
			'is_error'   => true,
			'tls_eof_ok' => false,
			'code'       => null,
			'response'   => null,
			'headers'    => array(),
			'error'      => 'TLS EOF fallback failed',
		);
	}

	/**
	 * Direct standalone cURL GET over IPv4 allowing automatic protocol negotiation (HTTP/1.1 or HTTP/2)
	 * when WpOrg\Requests\Transport\Curl stalls on timeouts. Validates every redirect hop for SSRF safety.
	 */
	private static function probe_direct_browser_curl( string $url, int $timeout, array $headers ): array {
		$current  = str_replace( ' ', '%20', $url );
		$hdr_list = array();
		foreach ( $headers as $k => $v ) {
			$hdr_list[] = $k . ': ' . $v;
		}

		for ( $hop = 0; $hop < 5; $hop++ ) {
			$ips    = array();
			$safety = self::validate_external_url_ssrf( $current, $ips );
			if ( is_wp_error( $safety ) ) {
				return array(
					'is_error'   => true,
					'tls_eof_ok' => false,
					'code'       => null,
					'response'   => null,
					'headers'    => array(),
					'error'      => $safety->get_error_message(),
				);
			}

			$ch = curl_init( $current );
			if ( false === $ch ) {
				break;
			}

			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			$pin = self::curl_resolve_entries( $current, $ips, true );
			if ( ! empty( $pin ) && defined( 'CURLOPT_RESOLVE' ) ) {
				curl_setopt( $ch, CURLOPT_RESOLVE, $pin );
			}
			curl_setopt( $ch, CURLOPT_HEADER, true );
			curl_setopt( $ch, CURLOPT_NOBODY, false );
			curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );
			curl_setopt( $ch, CURLOPT_TIMEOUT, max( 2, $timeout ) );
			curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, max( 2, min( 4, $timeout ) ) );
			curl_setopt( $ch, CURLOPT_HTTPHEADER, $hdr_list );
			curl_setopt( $ch, CURLOPT_ENCODING, '' );
			curl_setopt( $ch, CURLOPT_RANGE, '0-32767' );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, true );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 2 );
			curl_setopt( $ch, CURLOPT_FORBID_REUSE, true );
			curl_setopt( $ch, CURLOPT_FRESH_CONNECT, true );
			if ( defined( 'CURL_IPRESOLVE_V4' ) ) {
				curl_setopt( $ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
			}
			if ( defined( 'CURL_HTTP_VERSION_NONE' ) ) {
				curl_setopt( $ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_NONE );
			}
			if ( defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
				curl_setopt( $ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
			}

			$raw      = curl_exec( $ch );
			$http     = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			$hdr_size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
			$errmsg   = curl_error( $ch );
			unset( $ch );

			$parsed_headers = array();
			if ( is_string( $raw ) && $hdr_size > 0 ) {
				$raw_hdr_block = substr( $raw, 0, $hdr_size );
				foreach ( explode( "\n", str_replace( "\r\n", "\n", $raw_hdr_block ) ) as $line ) {
					$pos = strpos( $line, ':' );
					if ( false !== $pos ) {
						$hname                    = strtolower( trim( substr( $line, 0, $pos ) ) );
						$hval                     = trim( substr( $line, $pos + 1 ) );
						$parsed_headers[ $hname ] = $hval;
					}
				}
			}

			if ( in_array( $http, array( 301, 302, 303, 307, 308 ), true ) && ! empty( $parsed_headers['location'] ) ) {
				$loc = $parsed_headers['location'];
				if ( class_exists( 'WP_Http' ) && method_exists( 'WP_Http', 'make_absolute_url' ) ) {
					$current = WP_Http::make_absolute_url( $loc, $current );
				} else {
					$current = $loc;
				}
				$current = str_replace( ' ', '%20', $current );
				continue;
			}

			if ( $http >= 200 ) {
				return array(
					'is_error'   => false,
					'tls_eof_ok' => ( $http < 400 ),
					'code'       => $http,
					'response'   => null,
					'headers'    => $parsed_headers,
					'error'      => '',
				);
			}

			return array(
				'is_error'   => true,
				'tls_eof_ok' => false,
				'code'       => null,
				'response'   => null,
				'headers'    => array(),
				'error'      => '' !== $errmsg ? $errmsg : 'Direct cURL timeout',
			);
		}

		return array(
			'is_error'   => true,
			'tls_eof_ok' => false,
			'code'       => null,
			'response'   => null,
			'headers'    => array(),
			'error'      => 'Direct cURL redirect limit',
		);
	}

	/**
	 * Follows up to 5 HTTP redirects manually while enforcing SSRF private-IP/DNS validation on every hop.
	 */
	private static function request_with_validated_redirects( string $url, array $base_args ): mixed {
		$current = str_replace( ' ', '%20', $url );
		for ( $hop = 0; $hop < 5; $hop++ ) {
			$ips    = array();
			$safety = self::validate_external_url_ssrf( $current, $ips );
			if ( is_wp_error( $safety ) ) {
				return $safety;
			}
			$hop_args                       = $base_args;
			$hop_args['redirection']        = 0;
			$hop_args['reject_unsafe_urls'] = false;

			$pin_cb = null;
			$pin    = self::curl_resolve_entries( $current, $ips, false );
			if ( ! empty( $pin ) && defined( 'CURLOPT_RESOLVE' ) ) {
				$pin_cb = static function ( mixed $handle ) use ( $pin ): void {
					if ( $handle instanceof CurlHandle ) {
						curl_setopt( $handle, CURLOPT_RESOLVE, $pin );
					}
				};
				add_action( 'http_api_curl', $pin_cb, 98, 1 );
			}
			try {
				$resp = wp_remote_request( $current, $hop_args );
			} finally {
				if ( null !== $pin_cb ) {
					remove_action( 'http_api_curl', $pin_cb, 98 );
				}
			}
			if ( is_wp_error( $resp ) ) {
				return $resp;
			}
			$code = (int) wp_remote_retrieve_response_code( $resp );
			if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $resp;
			}
			$location = trim( (string) wp_remote_retrieve_header( $resp, 'location' ) );
			if ( '' === $location ) {
				return $resp;
			}
			if ( class_exists( 'WP_Http' ) && method_exists( 'WP_Http', 'make_absolute_url' ) ) {
				$current = WP_Http::make_absolute_url( $location, $current );
			} elseif ( str_starts_with( $location, '/' ) ) {
				$parts   = wp_parse_url( $current );
				$current = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . $location;
			} else {
				$current = $location;
			}
			$current = str_replace( ' ', '%20', $current );
		}
		return new WP_Error( 'slg_too_many_redirects', SLG_I18n::t( 'Troppi reindirizzamenti HTTP.', 'Too many HTTP redirects.' ) );
	}

	/**
	 * Detects CDN/WAF/social anti-bot gates so working URLs blocked solely at automated edges are not flagged broken.
	 * True 404/410/5xx outages are never treated as WAF protection.
	 */
	private static function is_waf_or_antibot_response( string $url, int $code, mixed $response, array $raw_headers = array() ): bool {
		if ( ! in_array( $code, array( 400, 403, 429, 503, 999 ), true ) ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ( null === $response || is_wp_error( $response ) ) && empty( $raw_headers ) ) {
			return false;
		}

		$get_hdr = static function ( string $name ) use ( $response, $raw_headers ): string {
			$lname = strtolower( $name );
			if ( isset( $raw_headers[ $lname ] ) ) {
				return (string) $raw_headers[ $lname ];
			}
			if ( null !== $response && ! is_wp_error( $response ) ) {
				return (string) wp_remote_retrieve_header( $response, $name );
			}
			return '';
		};

		$server_hdr     = strtolower( $get_hdr( 'server' ) );
		$cf_ray         = $get_hdr( 'cf-ray' );
		$retry_after    = $get_hdr( 'retry-after' );
		$fb_debug       = $get_hdr( 'x-fb-debug' );
		$fb_r           = $get_hdr( 'x-fb-r' );
		$amz_rid        = $get_hdr( 'x-amz-rid' );
		$amz_cf         = $get_hdr( 'x-amz-cf-id' );
		$sucuri_id      = $get_hdr( 'x-sucuri-id' );
		$vercel_mit     = $get_hdr( 'x-vercel-mitigated' );
		$vercel_chal    = $get_hdr( 'x-vercel-challenge-token' );
		$vercel_id      = $get_hdr( 'x-vercel-id' );

		if ( '' !== $cf_ray || '' !== $retry_after || '' !== $fb_debug || '' !== $fb_r || '' !== $amz_rid || '' !== $amz_cf || '' !== $sucuri_id || '' !== $vercel_mit || '' !== $vercel_chal ) {
			return true;
		}

		if ( '' !== $vercel_id && in_array( $code, array( 403, 429 ), true ) ) {
			return true;
		}

		if (
			str_contains( $server_hdr, 'cloudflare' ) ||
			str_contains( $server_hdr, 'akamai' ) ||
			str_contains( $server_hdr, 'imunify' ) ||
			str_contains( $server_hdr, 'ddos-guard' ) ||
			str_contains( $server_hdr, 'proxygen' ) ||
			str_contains( $server_hdr, 'vercel' )
		) {
			return true;
		}

		$walled_hosts = array( 'facebook.com', 'fb.com', 'instagram.com', 'threads.net', 'linkedin.com' );
		foreach ( $walled_hosts as $wh ) {
			if ( $host === $wh || str_ends_with( $host, '.' . $wh ) ) {
				return in_array( $code, array( 400, 403, 429, 999 ), true );
			}
		}

		return false;
	}

	/**
	 * Returns true when an IP literal is a public, routable address (IPv4 and IPv6, incl. IPv4-mapped IPv6 and CGNAT).
	 */
	private static function is_public_ip( string $ip ): bool {
		$ip = strtolower( trim( $ip, '[] ' ) );
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( str_contains( $ip, ':' ) ) {
			if ( '::' === $ip || '::1' === $ip || str_starts_with( $ip, 'fe8' ) || str_starts_with( $ip, 'fe9' ) || str_starts_with( $ip, 'fea' ) || str_starts_with( $ip, 'feb' ) || str_starts_with( $ip, 'fc' ) || str_starts_with( $ip, 'fd' ) || str_starts_with( $ip, 'ff' ) ) {
				return false;
			}
			if ( preg_match( '/^(?:0{0,4}:){2,5}(?:ffff:)?(\d{1,3}(?:\.\d{1,3}){3})$/', $ip, $m ) ) {
				return self::is_public_ip( $m[1] );
			}
			if ( str_starts_with( $ip, '64:ff9b:' ) ) {
				$bin = inet_pton( $ip );
				return false !== $bin && 16 === strlen( $bin ) && self::is_public_ip( (string) inet_ntop( substr( $bin, 12, 4 ) ) );
			}
			if ( str_starts_with( $ip, '::ffff:' ) || str_starts_with( $ip, '2001:db8' ) ) {
				return false;
			}
			return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		$long = ip2long( $ip );
		if ( false === $long ) {
			return false;
		}
		// 100.64.0.0/10 (carrier-grade NAT) is not covered by PHP's private/reserved flags.
		if ( $long >= ip2long( '100.64.0.0' ) && $long <= ip2long( '100.127.255.255' ) ) {
			return false;
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Validates a URL against SSRF (IPv4 + IPv6 DNS, bracketed IPv6 literals, reserved names) and
	 * returns the vetted IPs in $ips so callers can pin them (anti DNS-rebinding).
	 */
	private static function validate_external_url_ssrf( string $url, ?array &$ips = null ): bool|WP_Error {
		$ips   = array();
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'slg_invalid_url', SLG_I18n::t( 'URL non valido.', 'Invalid URL.' ) );
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'slg_bad_scheme', SLG_I18n::t( 'Schema URL non consentito.', 'URL scheme not allowed.' ) );
		}

		$host      = rtrim( strtolower( trim( (string) $parts['host'], '[]' ) ), '.' );
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $host ) {
			return new WP_Error( 'slg_invalid_url', SLG_I18n::t( 'URL non valido.', 'Invalid URL.' ) );
		}
		if ( '' !== $site_host && $host === $site_host ) {
			return true;
		}

		$blocked = new WP_Error( 'slg_ssrf_dns', SLG_I18n::t( 'Risoluzione DNS verso rete interna bloccata.', 'Internal network DNS resolution blocked.' ) );
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) || str_ends_with( $host, '.lan' ) ) {
			return $blocked;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( ! self::is_public_ip( $host ) ) {
				return new WP_Error( 'slg_private_ip', SLG_I18n::t( 'Indirizzo IP privato o riservato bloccato.', 'Private or reserved IP blocked.' ) );
			}
			$ips = array( $host );
			return true;
		}

		$resolved = array();
		$v4       = gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$resolved = $v4;
		}
		if ( function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
			$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failures are handled as unresolved.
			if ( is_array( $v6 ) ) {
				foreach ( $v6 as $rec ) {
					if ( ! empty( $rec['ipv6'] ) ) {
						$resolved[] = (string) $rec['ipv6'];
					}
				}
			}
		}

		foreach ( $resolved as $ip ) {
			if ( ! self::is_public_ip( (string) $ip ) ) {
				return $blocked;
			}
		}

		$ips = array_values( array_unique( $resolved ) );
		return true;
	}

	/**
	 * Builds CURLOPT_RESOLVE entries pinning the already-vetted IPs (prevents DNS rebinding between check and connect).
	 *
	 * @return string[]
	 */
	private static function curl_resolve_entries( string $url, array $ips, bool $v4_only ): array {
		if ( empty( $ips ) ) {
			return array();
		}
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? trim( strtolower( (string) $parts['host'] ), '[]' ) : '';
		if ( '' === $host || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array();
		}
		$port  = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === strtolower( (string) ( $parts['scheme'] ?? 'http' ) ) ? 443 : 80 );
		$addrs = array();
		foreach ( $ips as $ip ) {
			$is_v6 = str_contains( (string) $ip, ':' );
			if ( $v4_only && $is_v6 ) {
				continue;
			}
			$addrs[] = $is_v6 ? '[' . $ip . ']' : (string) $ip;
		}
		return empty( $addrs ) ? array() : array( $host . ':' . $port . ':' . implode( ',', $addrs ) );
	}

	private static function persist_probe_result( array $row, array $probe, array $settings, array $rules, int $cycle_id ): string {
		global $wpdb;

		$table     = SLG_Database::links_table();
		$now_mysql = current_time( 'mysql', true );
		$now_ts    = time();
		$http_code = $probe['http_code'];
		$probe['error'] = function_exists( 'mb_substr' ) ? mb_substr( (string) $probe['error'], 0, 250, 'UTF-8' ) : substr( (string) $probe['error'], 0, 250 );

		if ( SLG_Exceptions::matches( (string) $row['url'], $http_code, $rules ) ) {
			$wpdb->update(
				$table,
				array(
					'status'              => 'ignored',
					'http_code'           => $http_code,
					'verification_method' => $probe['method'],
					'latency_ms'          => $probe['latency_ms'],
					'last_cycle_id'       => $cycle_id,
					'last_checked_at'     => $now_mysql,
					'last_error'          => '',
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%d', '%s', '%d', '%d', '%s', '%s' ),
				array( '%d' )
			);
			return 'ignored';
		}

		if ( ! empty( $probe['ok'] ) ) {
			$wpdb->update(
				$table,
				array(
					'status'               => 'healthy',
					'http_code'            => $http_code,
					'verification_method'  => $probe['method'],
					'latency_ms'           => $probe['latency_ms'],
					'waf_detected'         => 0,
					'consecutive_failures' => 0,
					'last_cycle_id'        => $cycle_id,
					'first_failed_at'      => null,
					'confirmed_at'         => null,
					'last_checked_at'      => $now_mysql,
					'last_error'           => '',
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			return 'healthy';
		}

		if ( ! empty( $settings['waf_grace_mode'] ) && ! empty( $probe['waf'] ) ) {
			$wpdb->update(
				$table,
				array(
					'status'               => 'waf_protected',
					'http_code'            => $http_code,
					'verification_method'  => $probe['method'],
					'latency_ms'           => $probe['latency_ms'],
					'waf_detected'         => 1,
					'consecutive_failures' => 0,
					'last_cycle_id'        => $cycle_id,
					'first_failed_at'      => null,
					'confirmed_at'         => null,
					'last_checked_at'      => $now_mysql,
					'last_error'           => $probe['error'],
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			return 'waf_protected';
		}

		$err_lower  = strtolower( (string) $probe['error'] );
		$is_timeout = empty( $probe['ok'] ) && null === $http_code && ( str_contains( $err_lower, 'timed out' ) || str_contains( $err_lower, 'curl error 28' ) );
		if (
			$is_timeout
			&& 'waf_protected' === (string) ( $row['status'] ?? '' )
			&& 'Browser (IP block)' === (string) ( $row['verification_method'] ?? '' )
		) {
			$wpdb->update(
				$table,
				array(
					'status'               => 'waf_protected',
					'http_code'            => null,
					'verification_method'  => 'Browser (IP block)',
					'latency_ms'           => $probe['latency_ms'],
					'waf_detected'         => 1,
					'consecutive_failures' => 0,
					'last_cycle_id'        => $cycle_id,
					'last_checked_at'      => $now_mysql,
					'last_error'           => SLG_I18n::t( 'Firewall/Timeout su IP server — verificato raggiungibile dal browser', 'Server-IP timeout/firewall — browser-verified reachable' ),
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s' ),
				array( '%d' )
			);
			return 'waf_protected';
		}

		$failures        = (int) $row['consecutive_failures'] + 1;
		$first_failed_at = ! empty( $row['first_failed_at'] ) ? (string) $row['first_failed_at'] : $now_mysql;
		$first_ts        = strtotime( $first_failed_at . ' UTC' ) ?: $now_ts;
		$window_seconds  = max( 1, (int) $settings['confirmation_window_hours'] ) * HOUR_IN_SECONDS;
		$min_failures    = max( 2, (int) $settings['min_consecutive_failures'] );

		$is_confirmed = ( $failures >= $min_failures ) && ( ( $now_ts - $first_ts ) >= $window_seconds );
		$new_status   = $is_confirmed ? 'confirmed_broken' : 'pending_recheck';
		$confirmed_at = $is_confirmed ? ( ! empty( $row['confirmed_at'] ) ? $row['confirmed_at'] : $now_mysql ) : null;

		$wpdb->update(
			$table,
			array(
				'status'               => $new_status,
				'http_code'            => $http_code,
				'verification_method'  => $probe['method'],
				'latency_ms'           => $probe['latency_ms'],
				'waf_detected'         => 0,
				'consecutive_failures' => $failures,
				'last_cycle_id'        => $cycle_id,
				'first_failed_at'      => $first_failed_at,
				'confirmed_at'         => $confirmed_at,
				'last_checked_at'      => $now_mysql,
				'last_error'           => $probe['error'],
			),
			array( 'id' => (int) $row['id'] ),
			array( '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		return $new_status;
	}

	/**
	 * Returns pending_recheck / confirmed_broken links whose server failure was a network/IP timeout (cURL error 28)
	 * so the admin's browser can verify if the remote firewall is simply dropping the hosting server's shared IP.
	 */
	public static function get_browser_verify_candidates(): array {
		global $wpdb;
		$table = SLG_Database::links_table();
		$rows  = $wpdb->get_results(
			"SELECT id, url FROM {$table}
			 WHERE status IN ('pending_recheck', 'confirmed_broken')
			   AND http_code IS NULL
			   AND (last_error LIKE '%timed out%' OR last_error LIKE '%cURL error 28%')
			 ORDER BY id ASC
			 LIMIT 50",
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_map(
			static fn( array $r ): array => array(
				'id'  => (int) $r['id'],
				'url' => (string) $r['url'],
			),
			$rows
		);
	}

	/**
	 * Applies browser-side reachability disambiguation ONLY to rows currently stuck on server-IP timeouts (cURL error 28).
	 */
	public static function apply_browser_verification( array $results ): array {
		global $wpdb;
		$table     = SLG_Database::links_table();
		$now_mysql = current_time( 'mysql', true );
		$resolved  = 0;

		foreach ( $results as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) || empty( $item['reachable'] ) ) {
				continue;
			}
			$id  = (int) $item['id'];
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				continue;
			}
			$err_l = strtolower( (string) ( $row['last_error'] ?? '' ) );
			if ( null !== $row['http_code'] || ( ! str_contains( $err_l, 'timed out' ) && ! str_contains( $err_l, 'curl error 28' ) ) ) {
				continue;
			}
			$updated = $wpdb->update(
				$table,
				array(
					'status'               => 'waf_protected',
					'http_code'            => null,
					'verification_method'  => 'Browser (IP block)',
					'waf_detected'         => 1,
					'consecutive_failures' => 0,
					'first_failed_at'      => null,
					'confirmed_at'         => null,
					'last_checked_at'      => $now_mysql,
					'last_error'           => SLG_I18n::t( 'Firewall/Timeout su IP server — verificato raggiungibile dal browser', 'Server-IP timeout/firewall — browser-verified reachable' ),
				),
				array( 'id' => $id ),
				array( '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( false !== $updated ) {
				++$resolved;
			}
		}

		if ( $resolved > 0 ) {
			$notice = sprintf(
				SLG_I18n::t(
					'Verifica dal browser completata: %d link con timeout sull’IP del server risultano online e sono stati spostati in Protetti WAF.',
					'Browser check completed: %d server-IP timeout links are reachable online and moved to WAF protected.'
				),
				$resolved
			);
			$state                = slg_get_runtime_state();
			$state['last_notice'] = $notice;
			update_option( SLG_STATE_KEY, $state, false );
			SLG_Logger::log(
				'INFO',
				SLG_I18n::t( 'Verifica dal browser completata', 'Browser reachability verification' ),
				$notice
			);
		}

		// After browser disambiguation finishes, report any remaining genuinely broken confirmed links.
		SLG_Mailer::maybe_send_confirmed_report( false );

		return array(
			'resolved' => $resolved,
		);
	}

	/**
	 * Re-verifies pending_recheck and confirmed_broken links in timeout-safe chunks.
	 */
	public static function recheck_pending( int $after_id = 0, bool $start_new = false ): array {
		return self::process_targeted_queue( 'pending', array( 'pending_recheck', 'confirmed_broken' ), $after_id, $start_new, true );
	}

	/**
	 * Lightweight scheduled WP-Cron recheck restricted strictly to pending_recheck links.
	 * Exits silently when no pending links exist so it never wastes server requests or floods logs.
	 */
	public static function recheck_pending_scheduled( int $after_id = 0, bool $start_new = false ): array {
		global $wpdb;
		if ( $start_new || 0 === $after_id ) {
			$table = SLG_Database::links_table();
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending_recheck'" );
			if ( 0 === $count ) {
				return array(
					'status'        => 'skipped',
					'checked'       => 0,
					'healthy'       => 0,
					'waf'           => 0,
					'still_pending' => 0,
					'last_id'       => 0,
					'has_more'      => false,
				);
			}
		}

		$result = self::process_targeted_queue( 'pending', array( 'pending_recheck' ), $after_id, $start_new, false );
		if ( ! empty( $result['has_more'] ) && empty( $result['stopped'] ) ) {
			SLG_Cron::schedule_pending_continuation( (int) ( $result['last_id'] ?? 0 ) );
		}
		return $result;
	}

	/**
	 * Verifies only unverified links in timeout-safe chunks with live progress and stop support.
	 */
	public static function verify_unverified( int $after_id = 0, bool $start_new = false ): array {
		return self::process_targeted_queue( 'unverified', array( 'unverified' ), $after_id, $start_new, true );
	}

	/**
	 * Shared chunked cursor queue processor for targeted pending rechecks and unverified link checks.
	 */
	private static function process_targeted_queue( string $mode, array $statuses, int $after_id, bool $start_new, bool $interactive = true ): array {
		global $wpdb;

		if ( $start_new || 0 === $after_id ) {
			self::clear_stop_flag();
		} elseif ( self::is_stop_requested() ) {
			$state = slg_get_runtime_state();
			return array(
				'status'        => 'stopped',
				'stopped'       => true,
				'checked'       => 0,
				'healthy'       => (int) $state['recheck_healthy'],
				'waf'           => (int) $state['recheck_waf'],
				'still_pending' => (int) $state['recheck_still_pending'],
				'last_id'       => $after_id,
				'has_more'      => false,
			);
		}

		$token = wp_generate_uuid4();
		if ( ! self::lock_acquire( 'scan', $token, self::MUTEX_TTL ) ) {
			$state = slg_get_runtime_state();
			return array(
				'status'        => 'in_progress',
				'checked'       => 0,
				'healthy'       => (int) $state['recheck_healthy'],
				'waf'           => (int) $state['recheck_waf'],
				'still_pending' => (int) $state['recheck_still_pending'],
				'last_id'       => $after_id,
				'has_more'      => false,
			);
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
		}
		$started_at = microtime( true );

		try {
			$table        = SLG_Database::links_table();
			$state        = slg_get_runtime_state();
			$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

			if ( $start_new || 0 === $after_id || $mode !== (string) $state['scan_mode'] ) {
				// Re-sync source posts first so already deleted or replaced links are pruned immediately before probing.
				self::sync_posts_for_statuses( $statuses );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed %s placeholders for status array.
				$total_queue = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status IN ({$placeholders})", $statuses ) );
				$state['scan_status']           = $total_queue > 0 ? 'running' : 'idle';
				$state['scan_mode']             = $total_queue > 0 ? $mode : 'idle';
				$state['stop_requested']        = false;
				$state['scan_started_at']       = time();
				$state['recheck_total']         = $total_queue;
				$state['recheck_processed']     = 0;
				$state['recheck_healthy']       = 0;
				$state['recheck_waf']           = 0;
				$state['recheck_still_pending'] = 0;
				$state['last_notice']           = '';
				update_option( SLG_STATE_KEY, $state, false );

				if ( 0 === $total_queue ) {
					$empty_notice = 'unverified' === $mode
						? SLG_I18n::t( 'Nessun link da verificare in attesa.', 'No unverified links waiting.' )
						: SLG_I18n::t( 'Nessun link in sospeso o rotto da ricontrollare.', 'No pending or broken links to recheck.' );
					$state['last_notice'] = $empty_notice;
					update_option( SLG_STATE_KEY, $state, false );
					return array(
						'status'        => 'completed',
						'checked'       => 0,
						'healthy'       => 0,
						'waf'           => 0,
						'still_pending' => 0,
						'last_id'       => 0,
						'has_more'      => false,
						'notice'        => $empty_notice,
					);
				}
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed %s placeholders for status array.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE status IN ({$placeholders}) AND id > %d ORDER BY id ASC LIMIT 20",
					array_merge( $statuses, array( max( 0, $after_id ) ) )
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				$rows = array();
			}

			$settings = slg_get_settings();
			$rules    = SLG_Exceptions::get_active_rules();
			$cycle_id = max( 1, (int) $state['current_cycle_id'] );
			$checked  = 0;
			$stopped  = false;
			$last_id  = $after_id;

			foreach ( $rows as $row ) {
				if ( self::is_stop_requested() ) {
					$stopped = true;
					break;
				}
				if ( $checked > 0 && ( microtime( true ) - $started_at ) >= self::TIME_BUDGET_SEC ) {
					break;
				}

				$last_id = (int) $row['id'];
				$probe   = self::probe_url_anti_false_positive( (string) $row['url'], $settings );
				$outcome = self::persist_probe_result( $row, $probe, $settings, $rules, $cycle_id );

				++$checked;
				$state['recheck_processed'] = (int) $state['recheck_processed'] + 1;
				if ( 'healthy' === $outcome || 'ignored' === $outcome ) {
					$state['recheck_healthy'] = (int) $state['recheck_healthy'] + 1;
				} elseif ( 'waf_protected' === $outcome ) {
					$state['recheck_waf'] = (int) $state['recheck_waf'] + 1;
				} else {
					$state['recheck_still_pending'] = (int) $state['recheck_still_pending'] + 1;
				}

				if ( 0 === $checked % 3 ) {
					slg_update_runtime_state(
						array(
							'recheck_processed'     => $state['recheck_processed'],
							'recheck_healthy'       => $state['recheck_healthy'],
							'recheck_waf'           => $state['recheck_waf'],
							'recheck_still_pending' => $state['recheck_still_pending'],
						)
					);
				}
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed %s placeholders for status array.
			$remaining = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE status IN ({$placeholders}) AND id > %d",
					array_merge( $statuses, array( $last_id ) )
				)
			);
			$has_more  = ! $stopped && $remaining > 0 && ! empty( $rows );
			$total_rec = max( (int) $state['recheck_total'], (int) $state['recheck_processed'] + $remaining );
			$proc_rec  = (int) $state['recheck_processed'];
			$h_cnt     = (int) $state['recheck_healthy'];
			$w_cnt     = (int) $state['recheck_waf'];
			$p_cnt     = (int) $state['recheck_still_pending'];

			if ( $stopped ) {
				$notice = 'unverified' === $mode
					? sprintf(
						SLG_I18n::t(
							'Verifica interrotta manualmente: verificati %d / %d link (%d sani, %d protetti WAF, %d in sospeso/rotti).',
							'Check stopped manually: verified %d / %d links (%d healthy, %d WAF protected, %d pending/broken).'
						),
						$proc_rec,
						$total_rec,
						$h_cnt,
						$w_cnt,
						$p_cnt
					)
					: sprintf(
						SLG_I18n::t(
							'Ricontrollo interrotto manualmente: verificati %d / %d link (%d sani, %d protetti WAF, %d ancora in sospeso/rotti).',
							'Recheck stopped manually: verified %d / %d links (%d healthy, %d WAF protected, %d still pending/broken).'
						),
						$proc_rec,
						$total_rec,
						$h_cnt,
						$w_cnt,
						$p_cnt
					);
				$state['scan_status']    = 'idle';
				$state['scan_mode']      = 'idle';
				$state['stop_requested'] = true;
				$state['last_notice']    = $notice;
				update_option( SLG_STATE_KEY, $state, false );

				return array(
					'status'        => 'stopped',
					'stopped'       => true,
					'checked'       => $checked,
					'healthy'       => $h_cnt,
					'waf'           => $w_cnt,
					'still_pending' => $p_cnt,
					'last_id'       => $last_id,
					'has_more'      => false,
					'notice'        => $notice,
				);
			}

			if ( $has_more ) {
				$state['scan_status']   = 'running';
				$state['scan_mode']     = $mode;
				$state['recheck_total'] = $total_rec;
				slg_update_runtime_state(
					array(
						'scan_status'           => 'running',
						'scan_mode'             => $mode,
						'recheck_total'         => $total_rec,
						'recheck_processed'     => $proc_rec,
						'recheck_healthy'       => $h_cnt,
						'recheck_waf'           => $w_cnt,
						'recheck_still_pending' => $p_cnt,
					)
				);

				return array(
					'status'        => 'in_progress',
					'checked'       => $checked,
					'healthy'       => $h_cnt,
					'waf'           => $w_cnt,
					'still_pending' => $p_cnt,
					'last_id'       => $last_id,
					'has_more'      => true,
				);
			}

			$notice = 'unverified' === $mode
				? sprintf(
					SLG_I18n::t(
						'Verifica completata: verificati %d / %d link (%d sani, %d protetti WAF, %d in sospeso/rotti).',
						'Verification completed: checked %d / %d links (%d healthy, %d WAF protected, %d pending/broken).'
					),
					$proc_rec,
					$total_rec,
					$h_cnt,
					$w_cnt,
					$p_cnt
				)
				: sprintf(
					SLG_I18n::t(
						'Ricontrollo completato: verificati %d / %d link (%d sani, %d protetti WAF, %d ancora in sospeso/rotti).',
						'Recheck completed: verified %d / %d links (%d healthy, %d WAF protected, %d still pending/broken).'
					),
					$proc_rec,
					$total_rec,
					$h_cnt,
					$w_cnt,
					$p_cnt
				);
			$state['scan_status']    = 'idle';
			$state['scan_mode']      = 'idle';
			$state['stop_requested'] = false;
			$state['recheck_total']  = $total_rec;
			$state['last_notice']    = $notice;
			update_option( SLG_STATE_KEY, $state, false );

			SLG_Logger::log(
				'INFO',
				'unverified' === $mode
					? SLG_I18n::t( 'Verifica link da verificare completata', 'Unverified link check completed' )
					: ( $interactive
						? SLG_I18n::t( 'Ricontrollo link in sospeso completato', 'Pending link recheck completed' )
						: SLG_I18n::t( 'Ricontrollo dedicato link in riconferma completato', 'Dedicated pending recheck completed' ) ),
				$notice
			);
			SLG_Mailer::maybe_send_confirmed_report( $interactive );

			return array(
				'status'        => 'completed',
				'checked'       => $checked,
				'healthy'       => $h_cnt,
				'waf'           => $w_cnt,
				'still_pending' => $p_cnt,
				'last_id'       => $last_id,
				'has_more'      => false,
				'notice'        => $notice,
			);
		} finally {
			self::lock_release( 'scan', $token );
		}
	}

	private static function get_links_due_in_cycle( int $cycle_id, int $limit ): array {
		global $wpdb;
		$table = SLG_Database::links_table();
		$limit = max( 10, min( 150, $limit ) );
		// Prioritize unverified & healthy first so one slow timeout does not starve fast links, while still rechecking pending_recheck.
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status != 'ignored' AND last_cycle_id < %d ORDER BY FIELD(status, 'unverified', 'healthy', 'waf_protected', 'pending_recheck', 'confirmed_broken'), id ASC LIMIT %d",
				$cycle_id,
				$limit
			),
			ARRAY_A
		) ?: array();
	}
}
