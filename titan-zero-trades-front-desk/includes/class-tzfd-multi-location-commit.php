<?php
/**
 * Commit-time check for multi-location bookings (issue #369, T2; owner decision D1: enforced at commit).
 * A booking that names a location is allowed only when TZFD_Multi_Location passes on a complete, verified snapshot
 * that the server built. The submitted form never supplies the snapshot. Any error refuses the booking (fail closed).
 * A booking that names no location is not a multi-location booking and is allowed unchanged. GPL-2.0-only.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzfd-multi-location.php';

final class TZFD_Multi_Location_Commit {

	/**
	 * @param int|string $company_id  Company of the booking, from the server (never from the form).
	 * @param array      $params      Submitted booking params. Only location_id is read here.
	 * @param array|null $snapshot    Server-built: request (booking interval, verified flags, candidate_staff_ids),
	 *                                sites, assignments, travel. Null when no snapshot source exists.
	 * @return array ok (bool), reason (string|null).
	 */
	public static function revalidate( $company_id, $params, $snapshot ) {
		$location = is_array( $params ) && isset( $params['location_id'] ) ? $params['location_id'] : null;
		if ( null === $location || '' === $location ) {
			return array( 'ok' => true, 'reason' => null );
		}
		if ( ! is_string( $location ) && ! is_int( $location ) ) {
			return self::refuse( 'invalid_location' );
		}
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['request'], $snapshot['sites'], $snapshot['assignments'], $snapshot['travel'] ) ) {
			return self::refuse( 'snapshot_unavailable' );
		}
		$request = $snapshot['request'];
		if ( ! is_array( $request ) || (string) $company_id !== (string) ( $request['company_id'] ?? '' ) ) {
			return self::refuse( 'company_mismatch' );
		}
		$request['location_id'] = (string) $location;
		try {
			$result = TZFD_Multi_Location::evaluate( $request, $snapshot['sites'], $snapshot['assignments'], $snapshot['travel'] );
		} catch ( Throwable $e ) {
			return self::refuse( 'invalid_snapshot' );
		}
		if ( empty( $result['site_open'] ) ) {
			return self::refuse( is_string( $result['reason'] ?? null ) ? $result['reason'] : 'site_closed' );
		}
		if ( empty( $result['eligible_staff_ids'] ) ) {
			return self::refuse( 'no_eligible_staff' );
		}
		return array( 'ok' => true, 'reason' => null );
	}

	private static function refuse( $reason ) {
		return array( 'ok' => false, 'reason' => $reason );
	}
}
