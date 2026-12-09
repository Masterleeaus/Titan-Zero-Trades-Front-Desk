<?php
/**
 * Real-database checks for the recurring booking series writer (issue #363, T3): TZFD_Booking_Create_Transaction::create_series()
 * writes every occurrence in one InnoDB transaction. A refused occurrence, a failed write or a bad input leaves no row behind,
 * and each occurrence is stored for the company that asked for it only. The series is planned only from an explicit recurrence.
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/booking-series-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzfd_bs'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzfd_bs_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzfd_bs'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

$tzfd_inc = WP_PLUGIN_DIR . '/titan-zero-trades-front-desk/includes/';
foreach ( array( 'class-tzfd-delegated-roles.php', 'class-tzfd-tables.php', 'class-tzfd-intake-mode.php', 'class-tzfd-scheduling-rules.php', 'class-tzfd-recurring-local-times.php', 'class-tzfd-recurring-series.php', 'class-tzfd-transaction-storage.php', 'class-tzfd-final-booking-write.php', 'class-tzfd-booking-create-transaction.php' ) as $tzfd_file ) {
	if ( ! is_readable( $tzfd_inc . $tzfd_file ) ) {
		tzfd_bs_ok( 'booking-series: class file readable', false, $tzfd_file . ' not found in the active plugin' );
		exit( 1 );
	}
	require_once $tzfd_inc . $tzfd_file;
}

global $wpdb;
$T     = 'TZFD_Booking_Create_Transaction';
$P     = 'TZFD_Recurring_Series';
$table = $wpdb->prefix . TZFD_Tables::BOOKINGS;
$co    = 9362; // A company id no other check uses; its rows are removed at the end.
$other = 9363;

$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id IN (%d, %d)', $table, $co, $other ) );

// A row shaped like the one booking creation writes (see tzfd-main-class.inc.php).
$row = function ( $tag ) {
	return array( 'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '', 'notifyto' => '', 'posted_data' => 'x', 'data' => 'series-' . $tag, 'whoadded' => '1' );
};
$params = function ( $tag ) {
	return array( 'name' => 'Series ' . $tag, 'start' => '2026-06-01 09:00' );
};
$jobs_for = function ( $count, $tag = 'x' ) use ( $row, $params ) {
	$jobs = array();
	for ( $i = 1; $i <= $count; $i++ ) {
		$jobs[] = array( 'initial_row' => $row( $tag . $i ), 'params' => $params( $tag . $i ) );
	}
	return $jobs;
};
$count_rows = function ( $company ) use ( $wpdb, $table ) {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND data LIKE %s', $table, $company, 'series-%' ) );
};

// 1. Planning is off by default and runs only from an explicit recurrence.
tzfd_bs_ok( 'booking-series: no recurrence in the request plans no series', null === $P::plan( array( 'start_date' => '2026-06-01', 'local_time' => '09:00', 'timezone' => 'UTC', 'duration_minutes' => 60 ) ) );
$plan = $P::plan( array( 'start_date' => '2026-06-01', 'local_time' => '09:00', 'timezone' => 'UTC', 'duration_minutes' => 60, 'recurrence' => array( 'cadence' => 'weekly', 'count' => 3 ) ) );
tzfd_bs_ok( 'booking-series: an explicit weekly recurrence plans three occurrences', 3 === count( $plan['occurrences'] ) );

// 2. Happy path: three occurrences in one transaction, each stored for the company with its own payload.
$res = $T::create_series( $wpdb, $co, $jobs_for( 3, 'ok' ), 'instant' );
tzfd_bs_ok( 'booking-series: a three-occurrence series is written in one transaction', 'success' === $res['status'] && 3 === count( $res['ids'] ), wp_json_encode( array( $res['status'], count( $res['ids'] ) ) ) );
tzfd_bs_ok( 'booking-series: all three occurrences are stored for the company', 3 === $count_rows( $co ) );
$stored = $wpdb->get_results( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE company_id = %d AND data LIKE %s ORDER BY id', $table, $co, 'series-ok%' ) );
$ok_payload = count( $stored ) === 3;
foreach ( $stored as $k => $r ) {
	$expected = serialize( array_merge( $params( 'ok' . ( $k + 1 ) ), array( 'itemnumber' => (int) $r->id ) ) );
	$ok_payload = $ok_payload && $expected === $r->posted_data;
}
tzfd_bs_ok( 'booking-series: each occurrence keeps its own payload with its own item number', $ok_payload );

// 3. A refused occurrence (a clash found inside the transaction) rolls back the whole series.
$calls = 0;
$res = $T::create_series( $wpdb, $co, $jobs_for( 3, 'clash' ), 'instant', function ( $job ) use ( &$calls ) {
	$calls++;
	return 2 !== $calls; // The second occurrence clashes with an existing booking.
} );
tzfd_bs_ok( 'booking-series: a clash on one occurrence refuses the series', 'failed' === $res['status'] && array() === $res['ids'], wp_json_encode( $res ) );
tzfd_bs_ok( 'booking-series: a refused series leaves no occurrence behind (first occurrence was rolled back)', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND data LIKE %s', $table, $co, 'series-clash%' ) ) );

// 4. A write that fails partway (a row the database rejects) also rolls back every earlier occurrence.
$bad = $jobs_for( 3, 'bad' );
$bad[2]['initial_row']['no_such_column_for_series'] = 'x';
$res = $T::create_series( $wpdb, $co, $bad, 'instant' );
tzfd_bs_ok( 'booking-series: a failed insert refuses the series', 'failed' === $res['status'], wp_json_encode( $res ) );
tzfd_bs_ok( 'booking-series: a failed insert leaves no earlier occurrence behind', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND data LIKE %s', $table, $co, 'series-bad%' ) ) );

// 5. Bad input is refused before any write: empty, too many, not a list, and a non-callable check.
tzfd_bs_ok( 'booking-series: an empty series is refused', 'failed' === $T::create_series( $wpdb, $co, array(), 'instant' )['status'] );
tzfd_bs_ok( 'booking-series: a series over the cap is refused', 'failed' === $T::create_series( $wpdb, $co, $jobs_for( 53, 'cap' ), 'instant' )['status'] );
tzfd_bs_ok( 'booking-series: a series over the cap writes nothing', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND data LIKE %s', $table, $co, 'series-cap%' ) ) );
tzfd_bs_ok( 'booking-series: a non-callable check is refused', 'failed' === $T::create_series( $wpdb, $co, $jobs_for( 1, 'call' ), 'instant', 'not_a_function' )['status'] );
tzfd_bs_ok( 'booking-series: an invalid company id is refused', 'failed' === $T::create_series( $wpdb, 0, $jobs_for( 1, 'zero' ), 'instant' )['status'] );

// 6. Tenant scope: the series rows belong to the company that asked for them and to no other.
tzfd_bs_ok( 'booking-series: the other company holds none of this series', 0 === $count_rows( $other ) );
tzfd_bs_ok( 'booking-series: the company-scoped count sees only its own three rows', 3 === $count_rows( $co ) && 0 === $count_rows( $other ) );

// Remove everything this check wrote.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id IN (%d, %d)', $table, $co, $other ) );

echo 'Summary (booking-series-runtime): ' . (int) $GLOBALS['tzfd_bs']['PASS'] . ' passed, ' . (int) $GLOBALS['tzfd_bs']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzfd_bs']['FAIL'] > 0 ? 1 : 0 );
