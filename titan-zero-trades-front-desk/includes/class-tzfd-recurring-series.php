<?php
/**
 * Plans a recurring booking series from an explicit recurrence request (issue #363, T3). Pure PHP, no WordPress calls.
 *
 * Off by default: a request with no recurrence (or recurrence set to null or false) plans nothing, and booking
 * creation stays a single booking. A series is planned only when the admin sends an explicit recurrence array.
 *
 * Defaults, kept from TZFD_Recurring_Local_Times: a DST gap moves the occurrence forward (shift_forward) and a
 * repeated time takes the earlier instant (earlier). Series creation is all or nothing: if any occurrence would be
 * skipped or would collide with another occurrence, the whole series is refused and nothing is planned.
 *
 * @package titan-zero-trades-front-desk
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzfd-scheduling-rules.php';
require_once __DIR__ . '/class-tzfd-recurring-local-times.php';

final class TZFD_Recurring_Series {

	const MAX_OCCURRENCES = 52;
	const MAX_INTERVAL    = 365;

	/**
	 * @param array|null $params Booking request. Recurrence keys: recurrence (array of cadence, interval, count),
	 *                           start_date (Y-m-d), local_time (HH:MM), timezone (IANA), duration_minutes (1 to 1440).
	 * @return array|null Null when no recurrence was requested. Otherwise count and occurrences (local, start_utc, end_utc, adjustment).
	 * @throws InvalidArgumentException On a malformed or refused request. Nothing is partially planned.
	 */
	public static function plan( $params ) {
		if ( ! is_array( $params ) || ! array_key_exists( 'recurrence', $params ) || null === $params['recurrence'] || false === $params['recurrence'] ) {
			return null;
		}
		$rule = $params['recurrence'];
		if ( ! is_array( $rule ) ) { throw new InvalidArgumentException( 'invalid_recurrence' ); }
		foreach ( array_keys( $rule ) as $key ) {
			if ( ! in_array( $key, array( 'cadence', 'interval', 'count' ), true ) ) { throw new InvalidArgumentException( 'unknown_recurrence_key' ); }
		}
		$cadence  = $rule['cadence'] ?? null;
		$interval = $rule['interval'] ?? 1;
		$count    = $rule['count'] ?? null;
		if ( ! is_string( $cadence ) || ! is_int( $interval ) || $interval < 1 || $interval > self::MAX_INTERVAL ) {
			throw new InvalidArgumentException( 'invalid_recurrence' );
		}
		if ( ! is_int( $count ) || $count < 1 || $count > self::MAX_OCCURRENCES ) { throw new InvalidArgumentException( 'recurrence_count_out_of_range' ); }

		$start_date = $params['start_date'] ?? null;
		if ( ! is_string( $start_date ) ) { throw new InvalidArgumentException( 'invalid_local_date' ); }
		$dates = TZFD_Scheduling_Rules::recurrence_dates( $start_date, $cadence, $interval, $count );
		if ( false === $dates ) { throw new InvalidArgumentException( 'invalid_recurrence' ); }

		$expanded = TZFD_Recurring_Local_Times::expand(
			$dates,
			$params['local_time'] ?? null,
			$params['timezone'] ?? null,
			$params['duration_minutes'] ?? null,
			TZFD_Recurring_Local_Times::GAP_SHIFT,
			TZFD_Recurring_Local_Times::OVERLAP_EARLIER
		);
		if ( ! empty( $expanded['skipped'] ) || count( $expanded['occurrences'] ) !== $count ) {
			throw new InvalidArgumentException( 'series_occurrence_refused' );
		}
		self::assert_no_collisions( $expanded['occurrences'] );

		return array( 'count' => $count, 'occurrences' => $expanded['occurrences'] );
	}

	/** Two occurrences may not overlap in absolute time. Refuses the whole series if they do. */
	private static function assert_no_collisions( $occurrences ) {
		$spans = array();
		foreach ( $occurrences as $occurrence ) {
			$spans[] = array( (int) $occurrence['start_utc'], (int) $occurrence['end_utc'] );
		}
		usort( $spans, function ( $a, $b ) { return $a[0] <=> $b[0]; } );
		for ( $i = 1; $i < count( $spans ); $i++ ) {
			if ( $spans[ $i ][0] < $spans[ $i - 1 ][1] ) { throw new InvalidArgumentException( 'series_occurrences_overlap' ); }
		}
	}
}
