<?php
/**
 * REST binding for the hosted-service contract (issue #285, contract v1).
 *
 * One route receives a signed envelope from the hosted Assistant or Agent Team:
 *   POST /wp-json/titan-zero-front-desk/v1/service-contract
 *
 * Fail-safe rules:
 * - Nothing is accepted until the site has a contract key (option tzfd_hosted_contract_key, at least 32 bytes).
 *   No key means every call is refused and no local feature changes.
 * - The envelope is checked in TZFD_Service_Contract::verify() (structure, version, clock window, nonce, signature).
 *   A signed request is claimed once, so a replay is refused.
 * - The calling actor is an agent whose scopes come from option tzfd_hosted_contract_scopes. Deny by default: no scopes
 *   means every operation is refused. Writes need approval, which a hosted call never has here.
 * - Only operations with a handler in executors() run. Any other allowed operation returns 501.
 *
 * Pairing (the site-side key issue) is still open: see #347 and #349. The key is set by an administrator only.
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tzfd-service-contract.php';
require_once __DIR__ . '/class-tzfd-signed-request.php';
require_once __DIR__ . '/class-tzfd-contract-projection.php';
require_once __DIR__ . '/class-tzfd-booking-view.php';
require_once __DIR__ . '/class-tzfd-booking-report-summary.php';
require_once __DIR__ . '/class-tzfd-stored-data.php';

final class TZFD_Service_Contract_REST {

	const NAMESPACE_V1  = 'titan-zero-front-desk/v1';
	const ROUTE         = '/service-contract';
	const KEY_OPTION    = 'tzfd_hosted_contract_key';
	const SCOPES_OPTION = 'tzfd_hosted_contract_scopes';

	public static function register() {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		// The permission callback is the signed-envelope check (permit). The route is not a WordPress user route.
		register_rest_route( self::NAMESPACE_V1, self::ROUTE, array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handle' ),
			'permission_callback' => array( __CLASS__, 'permit' ),
		) );
	}

	/**
	 * Permission callback: parse the body, require a contract key, verify the signed envelope and claim its signature.
	 * On success the verified envelope is kept on the request for handle().
	 *
	 * @param WP_REST_Request $req
	 * @return true|WP_Error
	 */
	public static function permit( $req ) {
		$raw    = is_object( $req ) && method_exists( $req, 'get_body' ) ? $req->get_body() : '';
		$parsed = TZFD_Service_Contract::parse( $raw );
		if ( ! $parsed['ok'] ) {
			return self::refuse( 400, $parsed['reason'] );
		}
		$env = $parsed['envelope'];

		$key = self::key();
		if ( '' === $key ) {
			return self::refuse( 403, 'contract_not_paired' );
		}

		$verified = TZFD_Service_Contract::verify( $env, $key, time(), array() );
		if ( ! $verified['ok'] ) {
			$status = 'signature_invalid' === $verified['reason'] ? 401 : 400;
			return self::refuse( $status, $verified['reason'] );
		}

		// Claim the signature once, so the same signed request cannot be run twice.
		if ( ! TZFD_Signed_Request::claim_signature( $env['sig'], time() ) ) {
			return self::refuse( 409, 'replay' );
		}

		$req->set_param( 'tzfd_contract_envelope', $env );
		return true;
	}

	/**
	 * Operations that have a handler. Each receives the verified envelope and returns the result payload,
	 * or a WP_Error refusal. Handlers read only the local tenant (handle() has already matched it) and
	 * return a minimal projection of each record.
	 */
	public static function executors() {
		return array(
			'capability.check'       => static function ( $env ) {
				return array( 'op' => $env['op'], 'allowed' => true );
			},
			'service.catalogue.list' => array( __CLASS__, 'service_catalogue' ),
			'locations.list'         => array( __CLASS__, 'locations' ),
			'booking.list'           => array( __CLASS__, 'booking_list' ),
			'booking.get'            => array( __CLASS__, 'booking_get' ),
			'report.summary'         => array( __CLASS__, 'report_summary' ),
		);
	}

	const BOOKING_LIST_MAX_DAYS = 31;

	/**
	 * booking.list (scope read_bookings). Appointments of the local company between payload.from and payload.to
	 * (Y-m-d, at most 31 days). Optional payload.calendar_id and payload.limit (1-200, default 50).
	 * Each item holds the appointment only: no customer name, email or answers.
	 *
	 * @param array $env Verified envelope.
	 * @return array|WP_Error
	 */
	public static function booking_list( $env ) {
		$payload = self::payload( $env );
		$range   = TZFD_Contract_Projection::date_range( $payload, self::BOOKING_LIST_MAX_DAYS );
		if ( ! $range['ok'] ) {
			return self::refuse( 400, $range['reason'] );
		}
		$calendar = TZFD_Contract_Projection::calendar_id( $payload );
		$limit    = TZFD_Contract_Projection::limit( $payload );
		if ( ! $calendar['ok'] || ! $limit['ok'] ) {
			return self::refuse( 400, 'payload_invalid' );
		}
		if ( ! class_exists( 'TZFD_Booking_View' ) ) {
			return self::refuse( 503, 'bookings_unavailable' );
		}
		$found = TZFD_Booking_View::fetch( $range['from'], $range['to'], $calendar['value'] );
		if ( empty( $found['available'] ) ) {
			return self::refuse( 503, 'bookings_unavailable' );
		}
		$page = TZFD_Contract_Projection::page( TZFD_Contract_Projection::sort_raw( $found['items'] ), $limit['value'] );
		$out  = array();
		foreach ( $page['items'] as $item ) {
			$out[] = TZFD_Contract_Projection::booking_item( $item );
		}
		return array( 'bookings' => $out, 'truncated' => $page['truncated'] || ! empty( $found['truncated'] ) );
	}

	/**
	 * booking.get (scope read_bookings). One booking of the local company by payload.booking_id. A booking of another
	 * company, or an unknown id, answers 404 the same way.
	 *
	 * @param array $env Verified envelope.
	 * @return array|WP_Error
	 */
	public static function booking_get( $env ) {
		$id = TZFD_Contract_Projection::booking_id( self::payload( $env ) );
		if ( ! $id['ok'] ) {
			return self::refuse( 400, $id['reason'] );
		}
		$company = self::local_tenant();
		if ( $company < 1 || ! class_exists( 'TZFD_Booking_View' ) || ! class_exists( 'TZFD_Stored_Data' ) ) {
			return self::refuse( 503, 'booking_unavailable' );
		}
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single prepared, company-scoped row lookup on plugin tables; not cached so an edited booking is never served stale.
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT m.id, m.formid, m.posted_data FROM %i m INNER JOIN %i f ON f.id = m.formid AND f.company_id = %d WHERE m.company_id = %d AND m.id = %d LIMIT 1',
			$wpdb->prefix . TZFD_Tables::BOOKINGS,
			$wpdb->prefix . TZFD_Tables::FORMS,
			$company,
			$company,
			$id['value']
		) );
		if ( ! empty( $wpdb->last_error ) ) {
			return self::refuse( 503, 'booking_unavailable' );
		}
		if ( ! is_object( $row ) ) {
			return self::refuse( 404, 'booking_not_found' );
		}
		$data = TZFD_Stored_Data::decode_booking( (string) $row->posted_data );
		if ( null === $data ) {
			return self::refuse( 503, 'booking_unreadable' );
		}
		$items = TZFD_Booking_View::items_from_booking( (int) $row->id, (int) $row->formid, '', '', $data, '0001-01-01', '9999-12-31' );
		$page  = TZFD_Contract_Projection::page( TZFD_Contract_Projection::sort_raw( $items ), TZFD_Contract_Projection::MAX_LIMIT );
		$out   = array();
		foreach ( $page['items'] as $item ) {
			$out[] = TZFD_Contract_Projection::booking_item( $item );
		}
		return array(
			'booking_id'   => (int) $row->id,
			'form_id'      => (int) $row->formid,
			'appointments' => $out,
			'truncated'    => $page['truncated'],
		);
	}

	/**
	 * report.summary (scope read_reports). Day-by-day appointment counts between payload.from and payload.to (Y-m-d,
	 * at most 366 days), from the same reader the calendar uses. Counts only. If the scan reaches its row cap the
	 * counts would be short, so the call is refused (409 range_truncated) rather than answered.
	 *
	 * @param array $env Verified envelope.
	 * @return array|WP_Error
	 */
	public static function report_summary( $env ) {
		$range = TZFD_Contract_Projection::date_range( self::payload( $env ), TZFD_Booking_Report_Summary::MAX_DAYS );
		if ( ! $range['ok'] ) {
			return self::refuse( 400, $range['reason'] );
		}
		if ( ! class_exists( 'TZFD_Booking_View' ) || ! class_exists( 'TZFD_Booking_Report_Summary' ) ) {
			return self::refuse( 503, 'report_unavailable' );
		}
		$found = TZFD_Booking_View::fetch( $range['from'], $range['to'], 0 );
		if ( empty( $found['available'] ) ) {
			return self::refuse( 503, 'report_unavailable' );
		}
		if ( ! empty( $found['truncated'] ) ) {
			return self::refuse( 409, 'range_truncated' );
		}
		try {
			return TZFD_Booking_Report_Summary::summarise( $found['items'], $range['from'], $range['to'] );
		} catch ( InvalidArgumentException $e ) {
			return self::refuse( 400, $e->getMessage() );
		}
	}

	/** The verified envelope's payload as an array, or an empty array. */
	private static function payload( $env ) {
		return isset( $env['payload'] ) && is_array( $env['payload'] ) ? $env['payload'] : array();
	}

	/**
	 * service.catalogue.list (scope read_services). Active standalone services of the local company.
	 * Optional payload.limit (1-200, default 50).
	 *
	 * @param array $env Verified envelope.
	 * @return array|WP_Error
	 */
	public static function service_catalogue( $env ) {
		if ( ! class_exists( 'TZFD_Local_Services' ) ) {
			return self::refuse( 503, 'service_catalogue_unavailable' );
		}
		$rows = TZFD_Local_Services::list( array( 'limit' => self::payload_limit( $env ) ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'               => (int) $row['id'],
				'name'             => (string) $row['name'],
				'description'      => (string) $row['description'],
				'price'            => (string) $row['price'],
				'duration_minutes' => (int) $row['duration_minutes'],
				'gst_applies'      => (bool) (int) $row['gst_applies'],
			);
		}
		return array( 'services' => $out );
	}

	/**
	 * locations.list (scope read_locations). Locations of the local company with their id, name, timezone and status.
	 * The stored-entry count skipped as malformed is returned so a caller can see that data was left out.
	 *
	 * @param array $env Verified envelope (unused: the tenant comes from the site).
	 * @return array|WP_Error
	 */
	public static function locations( $env ) {
		if ( ! class_exists( 'TZFD_Location_Store' ) ) {
			return self::refuse( 503, 'locations_unavailable' );
		}
		try {
			$stored = TZFD_Location_Store::locations( (string) self::local_tenant() );
		} catch ( InvalidArgumentException $e ) {
			return self::refuse( 503, 'locations_unavailable' );
		}
		$out = array();
		foreach ( $stored['locations'] as $loc ) {
			$out[] = array(
				'id'       => $loc['id'],
				'name'     => $loc['name'],
				'timezone' => $loc['timezone'],
				'status'   => $loc['status'],
			);
		}
		return array( 'locations' => $out, 'skipped' => (int) $stored['skipped'] );
	}

	/** payload.limit when it is an integer from 1 to 200, otherwise 50. */
	private static function payload_limit( $env ) {
		$payload = isset( $env['payload'] ) && is_array( $env['payload'] ) ? $env['payload'] : array();
		$limit   = isset( $payload['limit'] ) ? $payload['limit'] : 50;
		return is_int( $limit ) && $limit >= 1 && $limit <= 200 ? $limit : 50;
	}

	/**
	 * Runs after permit(). Authorises the agent for the operation and tenant, then runs the handler if one exists.
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( $req ) {
		$env = is_object( $req ) && method_exists( $req, 'get_param' ) ? $req->get_param( 'tzfd_contract_envelope' ) : null;
		if ( ! is_array( $env ) ) {
			return self::refuse( 403, 'not_verified' );
		}

		$actor = array(
			'type'      => 'agent',
			'tenant_id' => self::local_tenant(),
			'scopes'    => self::scopes(),
			'approved'  => false,
		);
		$auth = TZFD_Service_Contract::authorize( $env['op'], $actor, $env['tenant_id'] );
		if ( ! $auth['allowed'] ) {
			return self::refuse( 403, $auth['reason'] );
		}

		$executors = self::executors();
		if ( ! isset( $executors[ $env['op'] ] ) ) {
			return self::refuse( 501, 'operation_not_implemented' );
		}
		$result = call_user_func( $executors[ $env['op'] ], $env );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'ok' => true, 'op' => $env['op'], 'result' => $result ), 200 );
	}

	/** Stored contract key, or '' when the site is not paired or the key is too short. */
	public static function key() {
		$key = get_option( self::KEY_OPTION, '' );
		return is_string( $key ) && strlen( $key ) >= TZFD_Service_Contract::MIN_KEY_BYTES ? $key : '';
	}

	/** Scopes granted to the hosted agent, limited to the scopes the contract registry knows. */
	public static function scopes() {
		$known  = array();
		foreach ( TZFD_Service_Contract::operations() as $def ) {
			$known[ $def[2] ] = true;
		}
		$stored = get_option( self::SCOPES_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( $stored as $scope ) {
			if ( is_string( $scope ) && isset( $known[ $scope ] ) ) {
				$out[] = $scope;
			}
		}
		return $out;
	}

	private static function local_tenant() {
		return class_exists( 'TZFD_Scoped_Store' ) ? (int) TZFD_Scoped_Store::company_id() : 0;
	}

	/** Refusals are WP_Error objects: the code carries the reason, the status carries the HTTP status. */
	private static function refuse( $status, $reason ) {
		return new WP_Error( (string) $reason, 'Contract call refused: ' . (string) $reason, array( 'status' => (int) $status ) );
	}
}

TZFD_Service_Contract_REST::register();
