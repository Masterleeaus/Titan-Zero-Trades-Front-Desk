<?php
function tzfd_test_recurring_series() {
	$S = 'TZFD_Recurring_Series';
	$base = array(
		'start_date'       => '2026-06-01',
		'local_time'       => '09:00',
		'timezone'         => 'Australia/Melbourne',
		'duration_minutes' => 60,
	);
	$with = function ( $recurrence ) use ( $base ) {
		return array_merge( $base, array( 'recurrence' => $recurrence ) );
	};
	$utc = function ( $ts ) { return gmdate( 'Y-m-d H:i', $ts ); };

	// Off by default: no recurrence key, or recurrence null or false, plans nothing.
	tzfd_assert_same( null, $S::plan( $base ), 'no recurrence key plans no series (off by default)' );
	tzfd_assert_same( null, $S::plan( $with( null ) ), 'recurrence null plans no series' );
	tzfd_assert_same( null, $S::plan( $with( false ) ), 'recurrence false plans no series' );
	tzfd_assert_same( null, $S::plan( null ), 'a missing request plans no series' );

	// Explicit weekly series of three, Melbourne 09:00 in June (AEST, +10).
	$plan = $S::plan( $with( array( 'cadence' => 'weekly', 'interval' => 1, 'count' => 3 ) ) );
	tzfd_assert_same( 3, $plan['count'], 'explicit weekly series plans three occurrences' );
	tzfd_assert_same( array( '2026-05-31 23:00', '2026-06-07 23:00', '2026-06-14 23:00' ), array_map( function ( $o ) use ( $utc ) { return $utc( $o['start_utc'] ); }, $plan['occurrences'] ), 'weekly occurrences are at the same local time in UTC' );
	tzfd_assert_same( 60 * 60, $plan['occurrences'][0]['end_utc'] - $plan['occurrences'][0]['start_utc'], 'each occurrence keeps the requested duration' );

	// Monthly clamps to the last valid day; the series keeps its count.
	$monthly = $S::plan( array_merge( $base, array( 'start_date' => '2026-01-31', 'recurrence' => array( 'cadence' => 'monthly', 'count' => 2 ) ) ) );
	tzfd_assert_same( '2026-02-28', substr( $monthly['occurrences'][1]['local'], 0, 10 ), 'monthly series clamps to the last day of February' );

	// DST gap default: 02:30 on 2026-10-04 (Melbourne) does not exist; the occurrence shifts forward and is flagged.
	$gap = $S::plan( array_merge( $base, array( 'start_date' => '2026-10-04', 'local_time' => '02:30', 'recurrence' => array( 'cadence' => 'daily', 'count' => 1 ) ) ) );
	tzfd_assert_same( 'gap_shifted_forward', $gap['occurrences'][0]['adjustment'], 'a gap occurrence uses the shift_forward default and is flagged' );

	// Refusals: every one throws, so nothing is planned.
	$bad = array(
		'unknown key'            => $with( array( 'cadence' => 'weekly', 'count' => 2, 'until' => '2026-12-31' ) ),
		'count zero'             => $with( array( 'cadence' => 'weekly', 'count' => 0 ) ),
		'count above the cap'    => $with( array( 'cadence' => 'weekly', 'count' => 53 ) ),
		'count as string'        => $with( array( 'cadence' => 'weekly', 'count' => '3' ) ),
		'interval zero'          => $with( array( 'cadence' => 'weekly', 'interval' => 0, 'count' => 2 ) ),
		'unknown cadence'        => $with( array( 'cadence' => 'yearly', 'count' => 2 ) ),
		'recurrence not an array' => $with( 'weekly' ),
		'bad start date'         => array_merge( $with( array( 'cadence' => 'weekly', 'count' => 2 ) ), array( 'start_date' => '2026-02-30' ) ),
		'bad local time'         => array_merge( $with( array( 'cadence' => 'weekly', 'count' => 2 ) ), array( 'local_time' => '9am' ) ),
		'bad timezone'           => array_merge( $with( array( 'cadence' => 'weekly', 'count' => 2 ) ), array( 'timezone' => 'Mars/Olympus' ) ),
		'zero duration'          => array_merge( $with( array( 'cadence' => 'weekly', 'count' => 2 ) ), array( 'duration_minutes' => 0 ) ),
		'overlapping occurrences' => array_merge( $base, array( 'start_date' => '2026-10-03', 'duration_minutes' => 1440, 'recurrence' => array( 'cadence' => 'daily', 'count' => 2 ) ) ),
	);
	foreach ( $bad as $label => $params ) {
		tzfd_throws( function () use ( $S, $params ) { $S::plan( $params ); }, 'refused: ' . $label );
	}
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZFD_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzfd-standalone-runner.php';
	exit( tzfd_standalone_run( __FILE__ ) );
}
