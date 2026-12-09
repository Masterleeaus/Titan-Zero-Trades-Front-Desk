<?php
/**
 * Executor for allowed hosted agent calls (issue #411). Registered on TZFD_Agent_Gateway::EXECUTE_FILTER.
 *
 * The gateway calls this only after a call is allowed (or a person approved it). The executor then:
 *   1. Requires Agent Team on the company's cached entitlement. A downgraded plan refuses every call (plan_downgraded).
 *   2. For booking and follow-up tools, asks the local checks whether the slot is still free or the customer has
 *      not opted out. Each check is a filter seam with no default provider in this build, so an unanswered
 *      check refuses the call (availability_unverified, opt_out_unverified). A changed slot or an opt-out refuses it too.
 *   3. Runs the tool only if it is in LOCAL_TOOLS. Nothing is in LOCAL_TOOLS today, so every tool that gets this far
 *      returns not_implemented. That refusal is recorded as a failed call with that reason, never as executed.
 *
 * Returns array( 'ok' => bool, 'reason' => string ). Reasons are short fixed words (see TZFD_Agent_Gateway::execute()).
 *
 * @package titan-zero-trades-front-desk
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzfd-agent-gateway.php';
require_once __DIR__ . '/class-tzfd-ai-services.php';

final class TZFD_Agent_Executor {

	const NOT_IMPLEMENTED = 'not_implemented';
	/** Filter: fn( null $none, array $payload ): ?bool. true = slot still free. false = changed. null = no answer. */
	const SLOT_FILTER    = 'tzfd_agent_slot_state';
	/** Filter: fn( null $none, array $payload ): ?bool. true = opted out. false = not opted out. null = no answer. */
	const OPT_OUT_FILTER = 'tzfd_agent_opt_out_state';
	/** Tools this build can run locally and deterministically. Empty on purpose: see docs/AGENT-GATEWAY-SECURITY-REVIEW.md. */
	const LOCAL_TOOLS = array();
	/** Tools that change a slot and need a slot check first. */
	const SLOT_TOOLS  = array( 'book', 'hold_slot', 'reschedule' );

	public static function register() {
		add_filter( TZFD_Agent_Gateway::EXECUTE_FILTER, array( __CLASS__, 'run' ), 10, 2 );
	}

	/**
	 * @param mixed $none    Always null from the gateway. Ignored.
	 * @param mixed $payload Company, agent, tool, typed args, time, approval flag.
	 * @return array{ok:bool,reason:string}
	 */
	public static function run( $none, $payload ) {
		unset( $none );
		if ( ! is_array( $payload ) || ! isset( $payload['tool'], $payload['company_id'] ) || ! is_string( $payload['tool'] ) ) {
			return self::fail( 'invalid_payload' );
		}
		if ( ! self::agent_team_entitled( (string) $payload['company_id'] ) ) {
			return self::fail( 'plan_downgraded' );
		}

		$tool = $payload['tool'];
		if ( in_array( $tool, self::SLOT_TOOLS, true ) ) {
			$slot = apply_filters( 'tzfd_agent_slot_state', null, $payload );
			if ( null === $slot ) { return self::fail( 'availability_unverified' ); }
			if ( true !== $slot ) { return self::fail( 'slot_changed' ); }
		}
		if ( 'follow_up' === $tool ) {
			$opted = apply_filters( 'tzfd_agent_opt_out_state', null, $payload );
			if ( true === $opted ) { return self::fail( 'opted_out' ); }
			if ( false !== $opted ) { return self::fail( 'opt_out_unverified' ); }
		}

		if ( in_array( $tool, self::LOCAL_TOOLS, true ) ) {
			return array( 'ok' => true, 'reason' => 'granted' );
		}
		return self::fail( self::NOT_IMPLEMENTED );
	}

	/**
	 * True only when the cached entitlement for this company resolves to Agent Team. Any other company id, a
	 * missing or expired cache, or a paused or downgraded state refuses.
	 */
	private static function agent_team_entitled( $company ) {
		if ( ! ctype_digit( $company ) || (int) $company < 1 ) { return false; }
		$level = TZFD_AI_Services::resolve( get_option( TZFD_AI_Services::OPTION, null ), (int) $company );
		return TZFD_AI_Services::LEVEL_AGENT_TEAM === $level['level'];
	}

	private static function fail( $reason ) {
		return array( 'ok' => false, 'reason' => $reason );
	}
}
