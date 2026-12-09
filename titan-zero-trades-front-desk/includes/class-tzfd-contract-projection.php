<?php
/**
 * Payload checks and field projections for the hosted-service contract handlers (issue #458).
 *
 * Pure PHP with no WordPress calls, so tests/contract can run it from the CLI. The handlers in
 * class-tzfd-service-contract-rest.php read local records and pass them through here. Every projection keeps a fixed
 * list of fields. Customer names, emails, phone numbers and free-text answers are never copied into a result.
 *
 * @package titan-zero-trades-front-desk
 */
defined( 'ABSPATH' ) || exit;

final class TZFD_Contract_Projection {

	const DEFAULT_LIMIT = 50;
	const MAX_LIMIT     = 200;

	/**
	 * Validate payload.from and payload.to: Y-m-d dates that exist, from <= to, and at most $max_days days.
	 *
	 * @return array ok (bool), reason (string), from (string), to (string).
	 */
	public static function date_range( $payload, $max_days ) {
		if ( ! is_array( $payload ) || ! isset( $payload['from'], $payload['to'] ) || ! is_string( $payload['from'] ) || ! is_string( $payload['to'] ) ) {
			return self::result( false, 'payload_invalid' );
		}
		if ( ! self::is_date( $payload['from'] ) || ! self::is_date( $payload['to'] ) || $payload['from'] > $payload['to'] ) {
			return self::result( false, 'invalid_date_range' );
		}
		$days = (int) ( ( self::day_number( $payload['to'] ) - self::day_number( $payload['from'] ) ) / 86400 ) + 1;
		if ( $days > (int) $max_days ) {
			return self::result( false, 'range_too_long' );
		}
		return array( 'ok' => true, 'reason' => 'ok', 'from' => $payload['from'], 'to' => $payload['to'] );
	}

	/**
	 * Optional payload.calendar_id. Absent or 0 means every calendar of the company.
	 *
	 * @return array ok (bool), reason (string), value (int).
	 */
	public static function calendar_id( $payload ) {
		if ( ! is_array( $payload ) || ! array_key_exists( 'calendar_id', $payload ) ) {
			return array( 'ok' => true, 'reason' => 'ok', 'value' => 0 );
		}
		$value = self::natural( $payload['calendar_id'], true );
		return null === $value ? self::result( false, 'payload_invalid' ) + array( 'value' => 0 ) : array( 'ok' => true, 'reason' => 'ok', 'value' => $value );
	}

	/**
	 * Optional payload.limit, an integer from 1 to MAX_LIMIT. Absent means DEFAULT_LIMIT.
	 *
	 * @return array ok (bool), reason (string), value (int).
	 */
	public static function limit( $payload ) {
		if ( ! is_array( $payload ) || ! array_key_exists( 'limit', $payload ) ) {
			return array( 'ok' => true, 'reason' => 'ok', 'value' => self::DEFAULT_LIMIT );
		}
		$value = self::natural( $payload['limit'], false );
		if ( null === $value || $value > self::MAX_LIMIT ) {
			return self::result( false, 'payload_invalid' ) + array( 'value' => self::DEFAULT_LIMIT );
		}
		return array( 'ok' => true, 'reason' => 'ok', 'value' => $value );
	}

	/**
	 * Required payload.booking_id, a positive integer.
	 *
	 * @return array ok (bool), reason (string), value (int).
	 */
	public static function booking_id( $payload ) {
		$value = is_array( $payload ) && array_key_exists( 'booking_id', $payload ) ? self::natural( $payload['booking_id'], false ) : null;
		return null === $value ? self::result( false, 'payload_invalid' ) + array( 'value' => 0 ) : array( 'ok' => true, 'reason' => 'ok', 'value' => $value );
	}

	/**
	 * Sort raw appointment items (as TZFD_Booking_View::fetch() returns them) by date, start minute and booking id.
	 *
	 * @return array
	 */
	public static function sort_raw( array $items ) {
		usort( $items, function ( $a, $b ) {
			return array( (string) $a['date'], (int) $a['minutes'], (int) $a['booking_id'] )
				<=> array( (string) $b['date'], (int) $b['minutes'], (int) $b['booking_id'] );
		} );
		return $items;
	}

	/**
	 * First $limit items, and whether there were more.
	 *
	 * @return array items (array), truncated (bool).
	 */
	public static function page( array $items, $limit ) {
		return array(
			'items'     => array_slice( array_values( $items ), 0, (int) $limit ),
			'truncated' => count( $items ) > (int) $limit,
		);
	}

	/**
	 * One appointment, reduced to the fields a hosted agent needs to check availability. Customer, email and
	 * calendar name are dropped on purpose.
	 *
	 * @return array
	 */
	public static function booking_item( array $item ) {
		return array(
			'booking_id'   => (int) ( $item['booking_id'] ?? 0 ),
			'form_id'      => (int) ( $item['form_id'] ?? 0 ),
			'date'         => (string) ( $item['date'] ?? '' ),
			'start'        => (string) ( $item['start'] ?? '' ),
			'end'          => (string) ( $item['end'] ?? '' ),
			'service'      => (string) ( $item['service'] ?? '' ),
			'status'       => (string) ( $item['status'] ?? '' ),
			'status_class' => (string) ( $item['status_class'] ?? '' ),
		);
	}

	private static function is_date( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m ) ) {
			return false;
		}
		return (int) $m[1] >= 1 && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	private static function day_number( $date ) {
		return gmmktime( 0, 0, 0, (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) );
	}

	/**
	 * A positive integer from an int or a decimal string. $allow_zero permits 0. Returns null otherwise.
	 */
	private static function natural( $value, $allow_zero ) {
		if ( is_int( $value ) ) {
			$int = $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/\A(0|[1-9][0-9]{0,18})\z/', $value ) ) {
			$int = (int) $value;
		} else {
			return null;
		}
		if ( $int < 0 || ( 0 === $int && ! $allow_zero ) ) {
			return null;
		}
		return $int;
	}

	private static function result( $ok, $reason ) {
		return array( 'ok' => (bool) $ok, 'reason' => (string) $reason );
	}
}
