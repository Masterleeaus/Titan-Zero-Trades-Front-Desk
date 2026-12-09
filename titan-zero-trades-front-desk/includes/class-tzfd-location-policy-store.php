<?php
/**
 * Stored location policy rules for one company, and the atomic bulk enable and disable of them (issue #363, T2).
 *
 * The pure rules live in TZFD_Location_Policy. This class reads and writes them, one option per company with
 * autoload off, so nothing leaks across companies. A bulk change is one write: every rule is validated first and
 * any refusal leaves the stored rules untouched. The operation log keeps actor, action, time and rule ids only.
 *
 * @package titan-zero-trades-front-desk
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzfd-delegated-roles.php';
require_once __DIR__ . '/class-tzfd-location-policy.php';

final class TZFD_Location_Policy_Store {

	const RULES_PREFIX = 'tzfd_location_policy_';
	const LOG_PREFIX   = 'tzfd_location_policy_log_';
	const LOG_CAP      = 200;

	/** Stored rules for a company, as saved. Use TZFD_Location_Policy::validate_rule() before trusting one. */
	public static function rules( $company ) {
		$company = self::company( $company );
		$rules   = get_option( self::RULES_PREFIX . $company, array() );
		return is_array( $rules ) ? array_values( $rules ) : array();
	}

	/**
	 * Replaces the stored rules for a company. Every rule must validate and belong to that company, and ids must be
	 * unique. Any refusal throws and writes nothing.
	 *
	 * @throws InvalidArgumentException
	 */
	public static function save_rules( $company, $rules ) {
		$company = self::company( $company );
		if ( ! is_array( $rules ) ) { throw new InvalidArgumentException( 'invalid_policy_rules' ); }
		$clean = array();
		$seen  = array();
		foreach ( $rules as $raw ) {
			$rule = TZFD_Location_Policy::validate_rule( $raw );
			if ( $rule['company_id'] !== $company ) { throw new InvalidArgumentException( 'cross_company_rule' ); }
			if ( isset( $seen[ $rule['id'] ] ) ) { throw new InvalidArgumentException( 'duplicate_rule_id' ); }
			$seen[ $rule['id'] ] = true;
			$clean[]             = $rule;
		}
		update_option( self::RULES_PREFIX . $company, $clean, false );
	}

	/**
	 * Enables or disables the selected rules in one atomic write.
	 *
	 * @param string[] $ids Rule ids, 1 to 100 unique ids.
	 * @return array ok (bool), code (string), count (int).
	 */
	public static function bulk_set_enabled( $company, $actor_id, $ids, $enabled, $now ) {
		$company = self::company( $company );
		try {
			$updated = TZFD_Location_Policy::bulk_set_enabled( self::rules( $company ), $ids, $enabled, $company );
		} catch ( InvalidArgumentException $e ) {
			return self::result( false, $e->getMessage(), 0 );
		}
		update_option( self::RULES_PREFIX . $company, $updated, false );
		self::log_change( $company, $actor_id, $enabled ? 'enable' : 'disable', $ids, $now );
		return self::result( true, $enabled ? 'enabled' : 'disabled', count( $ids ) );
	}

	/** Operation log for a company, newest first. Read-only. */
	public static function log( $company ) {
		$company = self::company( $company );
		$rows    = get_option( self::LOG_PREFIX . $company, array() );
		return array_reverse( is_array( $rows ) ? array_values( $rows ) : array() );
	}

	private static function log_change( $company, $actor_id, $action, $ids, $now ) {
		$rows   = get_option( self::LOG_PREFIX . $company, array() );
		$rows   = is_array( $rows ) ? array_values( $rows ) : array();
		$rows[] = array(
			'at'       => (int) $now,
			'actor_id' => (int) $actor_id,
			'action'   => 'policy_bulk_' . $action,
			'rule_ids' => array_values( array_map( 'strval', (array) $ids ) ),
		);
		if ( count( $rows ) > self::LOG_CAP ) { $rows = array_slice( $rows, -self::LOG_CAP ); }
		update_option( self::LOG_PREFIX . $company, $rows, false );
	}

	private static function company( $company ) {
		$company = (string) $company;
		if ( ! preg_match( TZFD_Delegated_Roles::ID_PATTERN, $company ) ) { throw new InvalidArgumentException( 'invalid_company_id' ); }
		return $company;
	}

	private static function result( $ok, $code, $count ) {
		return array( 'ok' => (bool) $ok, 'code' => (string) $code, 'count' => (int) $count );
	}
}
