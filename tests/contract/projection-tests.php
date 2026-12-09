<?php
/**
 * Contract handler rules for booking.list, booking.get and report.summary (issue #458).
 * Run: php -d error_reporting=-1 tests/contract/projection-tests.php
 * Standalone, no WordPress, no network. Exit status 1 on any failure.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-contract-projection.php';
require_once __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-booking-report-summary.php';

$P = 'TZFD_Contract_Projection';
$pass = 0;
$fail = 0;

function pj_check( $name, $cond ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "PASS {$name}\n";
		return;
	}
	$fail++;
	echo "FAIL {$name}\n";
}

// Date range: shape, real dates, order, and the day cap.
pj_check( 'range: valid week accepted', $P::date_range( array( 'from' => '2026-12-01', 'to' => '2026-12-07' ), 31 )['ok'] === true );
pj_check( 'range: single day accepted', $P::date_range( array( 'from' => '2026-12-01', 'to' => '2026-12-01' ), 31 )['ok'] === true );
pj_check( 'range: missing to refused', 'payload_invalid' === $P::date_range( array( 'from' => '2026-12-01' ), 31 )['reason'] );
pj_check( 'range: non-array payload refused', 'payload_invalid' === $P::date_range( 'x', 31 )['reason'] );
pj_check( 'range: numeric date refused', 'payload_invalid' === $P::date_range( array( 'from' => 20261201, 'to' => 20261207 ), 31 )['reason'] );
pj_check( 'range: impossible date 2026-02-30 refused', 'invalid_date_range' === $P::date_range( array( 'from' => '2026-02-30', 'to' => '2026-03-01' ), 31 )['reason'] );
pj_check( 'range: free text refused', 'invalid_date_range' === $P::date_range( array( 'from' => 'tomorrow', 'to' => '2026-12-07' ), 31 )['reason'] );
pj_check( 'range: date with trailing text refused', 'invalid_date_range' === $P::date_range( array( 'from' => '2026-12-01 ', 'to' => '2026-12-07' ), 31 )['reason'] );
pj_check( 'range: from after to refused', 'invalid_date_range' === $P::date_range( array( 'from' => '2026-12-08', 'to' => '2026-12-07' ), 31 )['reason'] );
pj_check( 'range: 31 days accepted at cap 31', $P::date_range( array( 'from' => '2026-12-01', 'to' => '2026-12-31' ), 31 )['ok'] === true );
pj_check( 'range: 32 days refused at cap 31', 'range_too_long' === $P::date_range( array( 'from' => '2026-12-01', 'to' => '2027-01-01' ), 31 )['reason'] );
pj_check( 'range: leap day accepted', $P::date_range( array( 'from' => '2028-02-29', 'to' => '2028-02-29' ), 31 )['ok'] === true );
pj_check( 'range: 2027-02-29 (not a leap year) refused', 'invalid_date_range' === $P::date_range( array( 'from' => '2027-02-29', 'to' => '2027-03-01' ), 31 )['reason'] );

// Calendar id: absent means all; 0 is all; digits only.
pj_check( 'calendar: absent means all calendars (0)', 0 === $P::calendar_id( array() )['value'] && true === $P::calendar_id( array() )['ok'] );
pj_check( 'calendar: 0 accepted', true === $P::calendar_id( array( 'calendar_id' => 0 ) )['ok'] );
pj_check( 'calendar: digit string accepted', 12 === $P::calendar_id( array( 'calendar_id' => '12' ) )['value'] );
pj_check( 'calendar: negative refused', false === $P::calendar_id( array( 'calendar_id' => -1 ) )['ok'] );
pj_check( 'calendar: text refused', false === $P::calendar_id( array( 'calendar_id' => 'all' ) )['ok'] );
pj_check( 'calendar: leading zero string refused', false === $P::calendar_id( array( 'calendar_id' => '012' ) )['ok'] );
pj_check( 'calendar: float refused', false === $P::calendar_id( array( 'calendar_id' => 1.5 ) )['ok'] );

// Limit: default 50, 1 to 200.
pj_check( 'limit: default 50', 50 === $P::limit( array() )['value'] );
pj_check( 'limit: 200 accepted', true === $P::limit( array( 'limit' => 200 ) )['ok'] );
pj_check( 'limit: 0 refused', false === $P::limit( array( 'limit' => 0 ) )['ok'] );
pj_check( 'limit: 201 refused', false === $P::limit( array( 'limit' => 201 ) )['ok'] );
pj_check( 'limit: digit string accepted', 10 === $P::limit( array( 'limit' => '10' ) )['value'] );
pj_check( 'limit: text refused', false === $P::limit( array( 'limit' => 'ten' ) )['ok'] );

// Booking id: positive integer only.
pj_check( 'booking id: 7 accepted', true === $P::booking_id( array( 'booking_id' => 7 ) )['ok'] && 7 === $P::booking_id( array( 'booking_id' => 7 ) )['value'] );
pj_check( 'booking id: missing refused', false === $P::booking_id( array() )['ok'] );
pj_check( 'booking id: zero refused', false === $P::booking_id( array( 'booking_id' => 0 ) )['ok'] );
pj_check( 'booking id: negative refused', false === $P::booking_id( array( 'booking_id' => -3 ) )['ok'] );
pj_check( 'booking id: SQL text refused', false === $P::booking_id( array( 'booking_id' => '1 OR 1=1' ) )['ok'] );
pj_check( 'booking id: array refused', false === $P::booking_id( array( 'booking_id' => array( 1 ) ) )['ok'] );

// Raw items as TZFD_Booking_View::fetch() returns them, with customer data that must not leave the site.
$raw = array(
	array( 'booking_id' => 9, 'form_id' => 2, 'calendar' => 'Main', 'date' => '2026-12-03', 'start' => '14:00', 'end' => '15:00', 'minutes' => 840, 'service' => 'Boiler service', 'customer' => 'Jane Doe', 'email' => 'jane@example.com', 'status' => 'Confirmed', 'status_class' => 'confirmed' ),
	array( 'booking_id' => 4, 'form_id' => 2, 'calendar' => 'Main', 'date' => '2026-12-03', 'start' => '09:00', 'end' => '10:00', 'minutes' => 540, 'service' => 'Inspection', 'customer' => 'Sam Lee', 'email' => 'sam@example.com', 'status' => 'Cancelled', 'status_class' => 'cancelled' ),
	array( 'booking_id' => 5, 'form_id' => 3, 'calendar' => 'Van', 'date' => '2026-12-01', 'start' => '08:00', 'end' => '', 'minutes' => 480, 'service' => '', 'customer' => '', 'email' => '', 'status' => 'Pending', 'status_class' => 'pending' ),
);
$sorted = $P::sort_raw( $raw );
pj_check( 'sort: by date then start minute', array( 5, 4, 9 ) === array_map( function ( $i ) { return $i['booking_id']; }, $sorted ) );

$item = $P::booking_item( $raw[0] );
pj_check( 'projection: keeps the appointment fields', array_keys( $item ) === array( 'booking_id', 'form_id', 'date', 'start', 'end', 'service', 'status', 'status_class' ) );
pj_check( 'projection: drops customer name, email and calendar name', ! array_key_exists( 'customer', $item ) && ! array_key_exists( 'email', $item ) && ! array_key_exists( 'calendar', $item ) );
pj_check( 'projection: no customer name or email text in the output', false === strpos( json_encode( array_map( function ( $r ) use ( $P ) { return $P::booking_item( $r ); }, $raw ) ), 'example.com' ) && false === strpos( json_encode( array_map( function ( $r ) use ( $P ) { return $P::booking_item( $r ); }, $raw ) ), 'Jane' ) );
pj_check( 'projection: missing fields become empty values, not errors', '' === $P::booking_item( $raw[2] )['service'] && 5 === $P::booking_item( $raw[2] )['booking_id'] );

// Page: the limit cuts the list and says so.
$page = $P::page( $sorted, 2 );
pj_check( 'page: first two items returned', 2 === count( $page['items'] ) );
pj_check( 'page: truncated flag set when more exist', true === $page['truncated'] );
pj_check( 'page: truncated flag clear when all fit', false === $P::page( $sorted, 3 )['truncated'] );

// report.summary rule: counts only, from the summary class the calendar uses.
$items = array(
	array( 'date' => '2026-12-01', 'status_class' => 'pending' ),
	array( 'date' => '2026-12-03', 'status_class' => 'confirmed' ),
	array( 'date' => '2026-12-03', 'status_class' => 'cancelled' ),
	array( 'date' => '2026-12-03', 'status_class' => 'weird' ),
);
$sum = TZFD_Booking_Report_Summary::summarise( $items, '2026-12-01', '2026-12-07' );
pj_check( 'report: totals count every appointment once', 4 === $sum['totals']['appointments'] && 1 === $sum['totals']['cancelled'] && 3 === $sum['totals']['active'] );
pj_check( 'report: unknown status lands in other', 1 === $sum['totals']['other'] );
pj_check( 'report: output holds only dates and counts', false === strpos( json_encode( $sum ), 'example' ) && 7 === count( $sum['days'] ) );
$bad = false;
try { TZFD_Booking_Report_Summary::summarise( $items, '2025-01-01', '2026-12-31' ); } catch ( InvalidArgumentException $e ) { $bad = 'range_too_long' === $e->getMessage(); }
pj_check( 'report: range over 366 days refused by the summary class', $bad );

echo "\nPASS {$pass}  FAIL {$fail}\n";
exit( $fail > 0 ? 1 : 0 );
