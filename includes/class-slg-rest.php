<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class SLG_Rest {

	private const REST_NAMESPACE = 'sentinel-link-guard/v1';

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'trigger_scan' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_status' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/recheck-pending',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'recheck_pending' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/verify-unverified',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'verify_unverified' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/stop',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'stop_scan' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/dismiss-notice',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'dismiss_notice' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/browser-verify',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'browser_verify' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/ignore-link',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'ignore_link' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/test-email',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'test_email' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/exceptions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn(): WP_REST_Response => rest_ensure_response( SLG_Exceptions::get_all_rules() ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create_exception' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/logs/prune',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function (): WP_REST_Response {
					$removed = SLG_Logger::prune( true );
					return rest_ensure_response( array( 'removed' => $removed ) );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	public static function trigger_scan( WP_REST_Request $request ): WP_REST_Response {
		$start_new = (bool) $request->get_param( 'start_new' );
		$result    = SLG_Scanner::run_scan( 'manual', $start_new );
		return rest_ensure_response(
			array_merge( $result, SLG_Cron::get_live_status_payload() )
		);
	}

	public static function get_status(): WP_REST_Response {
		return rest_ensure_response( SLG_Cron::get_live_status_payload() );
	}

	public static function recheck_pending( WP_REST_Request $request ): WP_REST_Response {
		$after_id  = max( 0, (int) $request->get_param( 'after_id' ) );
		$start_new = (bool) $request->get_param( 'start_new' );
		$result    = SLG_Scanner::recheck_pending( $after_id, $start_new );
		return rest_ensure_response(
			array_merge( $result, SLG_Cron::get_live_status_payload() )
		);
	}

	public static function verify_unverified( WP_REST_Request $request ): WP_REST_Response {
		$after_id  = max( 0, (int) $request->get_param( 'after_id' ) );
		$start_new = (bool) $request->get_param( 'start_new' );
		$result    = SLG_Scanner::verify_unverified( $after_id, $start_new );
		return rest_ensure_response(
			array_merge( $result, SLG_Cron::get_live_status_payload() )
		);
	}

	public static function stop_scan(): WP_REST_Response {
		$result = SLG_Scanner::stop_scan();
		return rest_ensure_response(
			array_merge( $result, SLG_Cron::get_live_status_payload() )
		);
	}

	public static function dismiss_notice(): WP_REST_Response {
		$state                = slg_get_runtime_state();
		$state['last_notice'] = '';
		update_option( SLG_STATE_KEY, $state, false );
		return rest_ensure_response( array( 'dismissed' => true ) );
	}

	public static function browser_verify( WP_REST_Request $request ): WP_REST_Response {
		$results = $request->get_param( 'results' );
		if ( ! is_array( $results ) ) {
			$results = array();
		}
		$summary = SLG_Scanner::apply_browser_verification( $results );
		return rest_ensure_response(
			array_merge( $summary, SLG_Cron::get_live_status_payload() )
		);
	}

	public static function ignore_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$link_id        = max( 0, (int) $request->get_param( 'link_id' ) );
		$duration_hours = max( 0, min( 43800, (int) $request->get_param( 'duration_hours' ) ) );
		$reason         = sanitize_text_field( (string) $request->get_param( 'reason' ) );

		$res = SLG_Exceptions::add_temporary_url_ignore( $link_id, $duration_hours, $reason );
		if ( false === $res ) {
			return new WP_Error(
				'slg_ignore_failed',
				SLG_I18n::t( 'Impossibile ignorare il link selezionato.', 'Unable to ignore the selected link.' ),
				array( 'status' => 400 )
			);
		}

		return rest_ensure_response(
			array_merge( $res, SLG_Cron::get_live_status_payload() )
		);
	}

	public static function test_email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$recipients = sanitize_text_field( (string) $request->get_param( 'recipients' ) );
		$res        = SLG_Mailer::send_test_email( '' !== trim( $recipients ) ? $recipients : null );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( $res );
	}

	public static function create_exception( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$type   = sanitize_key( (string) $request->get_param( 'rule_type' ) );
		$value  = sanitize_text_field( (string) $request->get_param( 'rule_value' ) );
		$reason = sanitize_text_field( (string) $request->get_param( 'reason' ) );
		$code   = $request->get_param( 'status_code_filter' );
		$filter = is_numeric( $code ) ? (int) $code : null;

		$id = SLG_Exceptions::add_rule( $type, $value, $filter, $reason );
		if ( false === $id ) {
			return new WP_Error(
				'slg_invalid_rule',
				SLG_I18n::t( 'Regola eccezione non valida.', 'Invalid exception rule.' ),
				array( 'status' => 400 )
			);
		}

		return rest_ensure_response( array( 'id' => $id ) );
	}
}
