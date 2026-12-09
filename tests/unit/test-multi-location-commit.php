<?php
/**
 * Standalone checks for TZFD_Multi_Location_Commit (issue #369, T2): commit-time revalidation.
 * Covers: no location is unchanged; a located booking with no snapshot is refused; a valid snapshot passes;
 * a foreign company, a closed site, a busy staff list and a malformed snapshot are refused. Pure PHP, no WordPress.
 */
function tzfd_test_multi_location_commit() {
	require_once dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk/includes/class-tzfd-multi-location-commit.php';
	$C = 'TZFD_Multi_Location_Commit';

	$local = function ( $hour, $minute = 0 ) {
		return gmmktime( $hour - 11, $minute, 0, 11, 23, 2026 ); // Melbourne AEDT on Monday 2026-11-23.
	};
	$site  = array(
		'id' => 'loc-a', 'company_id' => 'co-1', 'timezone' => 'Australia/Melbourne',
		'weekly_hours' => array( 1 => array( array( 540, 1020 ) ) ), 'closed_dates' => array(),
	);
	$snapshot = function ( $over = array() ) use ( $local, $site ) {
		$request = array(
			'company_id' => 'co-1', 'verified_company_id' => 'co-1', 'snapshot_company_id' => 'co-1',
			'start_utc' => $local( 10 ), 'end_utc' => $local( 11 ), 'snapshot_complete' => true,
			'sites_verified' => true, 'staff_schedule_verified' => true, 'candidates_verified' => true,
			'candidate_staff_ids' => array( 'st-1' ),
		);
		$base = array( 'request' => $request, 'sites' => array( $site ), 'assignments' => array(), 'travel' => array() );
		return array_merge( $base, $over );
	};

	// No location named: a normal booking, unchanged, with or without a snapshot.
	$r = $C::revalidate( 'co-1', array( 'formid' => 1 ), null );
	tzfd_assert_same( true, $r['ok'], 'a booking with no location is allowed unchanged' );
	$r = $C::revalidate( 'co-1', array( 'location_id' => '' ), null );
	tzfd_assert_same( true, $r['ok'], 'an empty location id counts as no location' );

	// Negative: a located booking with no verified snapshot source is refused (fail closed).
	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-a' ), null );
	tzfd_assert_same( false, $r['ok'], 'a located booking without a snapshot is refused' );
	tzfd_assert_same( 'snapshot_unavailable', $r['reason'], 'refusal reason names the missing snapshot' );
	$r = $C::revalidate( 'co-1', array( 'location_id' => array( 'loc-a' ) ), $snapshot() );
	tzfd_assert_same( false, $r['ok'], 'a non-scalar location id is refused' );
	tzfd_assert_same( 'invalid_location', $r['reason'], 'non-scalar location refusal reason' );

	// Happy path: a verified, open, free slot passes at commit.
	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-a' ), $snapshot() );
	tzfd_assert_same( true, $r['ok'], 'a located booking on a verified open slot is allowed' );
	tzfd_assert_same( null, $r['reason'], 'an allowed booking carries no reason' );

	// Negative: tenant isolation. The booking's company must match the snapshot company.
	$r = $C::revalidate( 'co-2', array( 'location_id' => 'loc-a' ), $snapshot() );
	tzfd_assert_same( false, $r['ok'], 'a snapshot from another company is refused for this booking' );
	tzfd_assert_same( 'company_mismatch', $r['reason'], 'company mismatch reason' );

	// Negative: site closed, outside hours, no eligible staff, and malformed snapshot data.
	$closed = $site; $closed['closed_dates'] = array( '2026-11-23' );
	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-a' ), $snapshot( array( 'sites' => array( $closed ) ) ) );
	tzfd_assert_same( false, $r['ok'], 'a closed date refuses the booking' );
	tzfd_assert_same( 'site_closed', $r['reason'], 'closed date reason' );

	$late = $snapshot(); $late['request']['start_utc'] = $local( 20 ); $late['request']['end_utc'] = $local( 21 );
	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-a' ), $late );
	tzfd_assert_same( false, $r['ok'], 'a slot outside site hours refuses the booking' );
	tzfd_assert_same( 'outside_site_hours', $r['reason'], 'outside hours reason' );

	$busy = $snapshot( array( 'assignments' => array( array(
		'staff_id' => 'st-1', 'location_id' => 'loc-a', 'company_id' => 'co-1',
		'start_utc' => $local( 10 ), 'end_utc' => $local( 10, 30 ),
	) ) ) );
	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-a' ), $busy );
	tzfd_assert_same( false, $r['ok'], 'when the only candidate is busy the booking is refused' );
	tzfd_assert_same( 'no_eligible_staff', $r['reason'], 'no eligible staff reason' );

	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-a' ), $snapshot( array( 'sites' => array( array( 'id' => 'loc-a', 'company_id' => 'co-2', 'timezone' => 'UTC', 'weekly_hours' => array() ) ) ) ) );
	tzfd_assert_same( false, $r['ok'], 'a foreign-company site in the snapshot fails closed' );
	tzfd_assert_same( 'invalid_snapshot', $r['reason'], 'malformed snapshot reason' );

	$r = $C::revalidate( 'co-1', array( 'location_id' => 'loc-z' ), $snapshot() );
	tzfd_assert_same( false, $r['ok'], 'a location not in the snapshot is refused' );
	tzfd_assert_same( 'invalid_snapshot', $r['reason'], 'unknown location in snapshot fails closed' );
}

// Run on its own (php tests/unit/test-multi-location-commit.php): one PASS or FAIL line per assertion, exit 1 on failure.
if ( ! defined( 'TZFD_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzfd-standalone-runner.php';
	exit( tzfd_standalone_run( __FILE__ ) );
}
