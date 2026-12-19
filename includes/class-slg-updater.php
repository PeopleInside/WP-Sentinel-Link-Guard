<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Updater {

	private const CACHE_KEY   = 'slg_github_release_cache';
	private const CACHE_TTL   = 21600; // 6 hours
	private const PLUGIN_SLUG = 'sentinel-link-guard';

	public static function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'check_for_update' ) );
		add_filter( 'plugins_api', array( self::class, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( self::class, 'fix_source_directory' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( self::class, 'clear_cache' ), 10, 2 );
		add_action( 'load-update-core.php', array( self::class, 'maybe_force_refresh_on_wp_check' ) );
	}

	/**
	 * Clears the release cache when an admin clicks WordPress's native "Check again" on Dashboard -> Updates.
	 */
	public static function maybe_force_refresh_on_wp_check(): void {
		if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) {
			delete_site_transient( self::CACHE_KEY );
		}
	}

	/**
	 * Queries the official GitHub Releases API and caches the result in a site transient.
	 */
	public static function get_latest_release( bool $force = false ): ?array {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return ! empty( $cached['version'] ) ? $cached : null;
			}
		}

		$api_url  = 'https://api.github.com/repos/' . SLG_GITHUB_REPO . '/releases/latest';
		$response = wp_safe_remote_get(
			$api_url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::CACHE_KEY, array( 'version' => '' ), 1800 );
			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			set_site_transient( self::CACHE_KEY, array( 'version' => '' ), 1800 );
			return null;
		}

		$version      = ltrim( (string) $body['tag_name'], 'vV' );
		if ( 1 !== preg_match( '/^\d+(?:\.\d+){1,3}(?:[-+][0-9A-Za-z.\-]+)?$/', $version ) ) {
			set_site_transient( self::CACHE_KEY, array( 'version' => '' ), 1800 );
			return null;
		}
		$download_url = (string) ( $body['zipball_url'] ?? '' );

		// Prefer the release ZIP asset packaged by GitHub Actions (sentinel-link-guard.zip).
		if ( ! empty( $body['assets'] ) && is_array( $body['assets'] ) ) {
			foreach ( $body['assets'] as $asset ) {
				$name = strtolower( (string) ( $asset['name'] ?? '' ) );
				$url  = (string) ( $asset['browser_download_url'] ?? '' );
				if ( '' !== $url && str_ends_with( $name, '.zip' ) ) {
					$download_url = $url;
					break;
				}
			}
		}

		$download_url = self::validate_download_url( $download_url );
		if ( '' === $download_url ) {
			set_site_transient( self::CACHE_KEY, array( 'version' => '' ), 1800 );
			return null;
		}

		$data = array(
			'version'      => sanitize_text_field( $version ),
			'download_url' => esc_url_raw( $download_url ),
			'html_url'     => esc_url_raw( (string) ( $body['html_url'] ?? '' ) ),
			'published_at' => sanitize_text_field( (string) ( $body['published_at'] ?? '' ) ),
			'changelog'    => wp_kses_post( nl2br( esc_html( (string) ( $body['body'] ?? '' ) ) ) ),
		);

		set_site_transient( self::CACHE_KEY, $data, self::CACHE_TTL );
		return $data;
	}

	/**
	 * Only HTTPS packages hosted by GitHub are ever offered to the WordPress upgrader.
	 */
	private static function validate_download_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! empty( $parts['user'] ) || ! empty( $parts['port'] ) ) {
			return '';
		}
		$host    = strtolower( (string) ( $parts['host'] ?? '' ) );
		$allowed = array( 'github.com', 'api.github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' );
		return in_array( $host, $allowed, true ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * Injects available GitHub update information into WordPress's native plugin update transient.
	 */
	public static function check_for_update( mixed $transient ): mixed {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$plugin_basename = plugin_basename( SLG_PLUGIN_FILE );
		$release         = self::get_latest_release();

		if ( null === $release || empty( $release['version'] ) || empty( $release['download_url'] ) ) {
			return $transient;
		}

		$item               = new stdClass();
		$item->id           = 'github.com/' . SLG_GITHUB_REPO;
		$item->slug         = self::PLUGIN_SLUG;
		$item->plugin       = $plugin_basename;
		$item->new_version  = $release['version'];
		$item->url          = 'https://github.com/' . SLG_GITHUB_REPO;
		$item->package      = $release['download_url'];
		$item->tested       = '7.2';
		$item->requires     = '7.2';
		$item->requires_php = '8.3';

		if ( version_compare( $release['version'], SLG_VERSION, '>' ) ) {
			$transient->response[ $plugin_basename ] = $item;
		} else {
			$transient->no_update[ $plugin_basename ] = $item;
		}

		return $transient;
	}

	/**
	 * Populates the native "View version details" modal in WordPress Plugins screen.
	 */
	public static function plugin_info( mixed $res, string $action, object $args ): mixed {
		if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== self::PLUGIN_SLUG ) {
			return $res;
		}

		$release = self::get_latest_release();
		if ( null === $release ) {
			return $res;
		}

		$info                = new stdClass();
		$info->name          = 'Sentinel Link Guard';
		$info->slug          = self::PLUGIN_SLUG;
		$info->version       = $release['version'];
		$info->author        = '<a href="https://github.com/PeopleInside">peopleinside</a>';
		$info->homepage      = 'https://github.com/' . SLG_GITHUB_REPO;
		$info->requires      = '7.2';
		$info->tested        = '7.2';
		$info->requires_php  = '8.3';
		$info->last_updated  = $release['published_at'];
		$info->download_link = $release['download_url'];
		$info->sections      = array(
			'description' => SLG_I18n::t(
				'Monitoraggio avanzato dei link rotti per WordPress 7.2 con scansione multi-chunk senza timeout e riconferma temporale.',
				'Production-grade broken link monitor for WordPress 7.2 with timeout-free chunked scanning and multi-hour re-confirmation.'
			),
			'changelog'   => '' !== $release['changelog'] ? $release['changelog'] : 'GitHub Release ' . esc_html( $release['version'] ),
		);

		return $info;
	}

	/**
	 * Normalizes extracted directory name when installing a GitHub source zipball.
	 */
	public static function fix_source_directory( string $source, string $remote_source, WP_Upgrader $upgrader, array $hook_extra ): string {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || plugin_basename( SLG_PLUGIN_FILE ) !== $hook_extra['plugin'] ) {
			return $source;
		}

		$desired = trailingslashit( $remote_source ) . self::PLUGIN_SLUG . '/';
		if ( trailingslashit( $source ) === $desired ) {
			return $source;
		}

		if ( $wp_filesystem && $wp_filesystem->move( $source, $desired ) ) {
			return $desired;
		}

		return $source;
	}

	public static function clear_cache( WP_Upgrader $upgrader, array $options ): void {
		if ( 'plugin' === ( $options['type'] ?? '' ) ) {
			delete_site_transient( self::CACHE_KEY );
		}
	}
}
