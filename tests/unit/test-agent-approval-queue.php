<?php
/**
 * Approval queue and executor tests for issue #411: a person approves or rejects a waiting call, the approved call
 * is re-checked against the grant as it is now, and the executor refuses what it cannot run safely.
 *
 * Negative cases: unauthorised booking, changed availability, replay, duplicate webhook, opt-out, downgraded plan,
 * plus stop, expiry, a full queue and an edited queue row. The hosted service is not called. The slot and opt-out
 * answers come from filter doubles, which is how the executor's seams are tested.
 * Runs through tests/unit/run.php, or on its own: php tests/unit/test-agent-approval-queue.php
 */

require_once __DIR__ . '/wp-stubs.php';

function tzfd_test_agent_approval_queue() {
	require_once dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk/includes/class-tzfd-agent-executor.php';
	require_once __DIR__ . '/test-agent-gateway.php'; // In-memory store double, shared with the gateway tests.

	$G      = 'TZFD_Agent_Gateway';
	$E      = 'TZFD_Agent_Executor';
	$S      = 'TZFD_AI_Services';
	$secret = str_repeat( 'k', 40 );
	$now    = 1800000000;
	$n      = 0;
	$book   = array( 'service_id' => 'svc-1', 'location_id' => 'loc-a', 'date' => '2026-06-01', 'time' => '09:00', 'customer_id' => 'cust-1' );
	$grant  = array(
		'company_id' => '12', 'agent_id' => 'agent-1', 'state' => 'active', 'dry_run' => false, 'version' => 1,
		'expires_at' => null, 'tools' => array( 'answer', 'book', 'follow_up' ), 'auto_approve' => array(), 'max_per_hour' => array(),
	);

	// Builds and signs an envelope for company 12. Each call gets a fresh nonce.
	$envelope = function ( $over = array() ) use ( $G, $secret, $now, $book, &$n ) {
		$n++;
		$env = array_merge( array(
			'company_id' => '12', 'agent_id' => 'agent-1', 'tool' => 'book', 'args' => $book,
			'issued_at' => $now, 'nonce' => sprintf( '%032x', 0x610000 + $n ),
		), $over );
		unset( $env['signature'] );
		$env['signature'] = $G::sign( $secret, $env );
		return $env;
	};
	// Calls the real executor and records every payload that reaches it.
	$runs = array();
	$exec = function ( $payload ) use ( $E, &$runs ) {
		$runs[] = $payload;
		return $E::run( null, $payload );
	};
	$ok_exec = function ( $payload ) use ( &$runs ) {
		$runs[] = $payload;
		return array( 'ok' => true, 'reason' => 'granted' );
	};
	// A fresh store with the grant saved, and the company's cached entitlement set to Agent Team by default.
	// No argument: Agent Team, active. An array overrides fields. false removes the entitlement altogether.
	$set_entitlement = function ( $over = array() ) use ( $S ) {
		if ( false === $over ) {
			unset( $GLOBALS['tzfd_test_options'][ $S::OPTION ] );
			return;
		}
		$GLOBALS['tzfd_test_options'][ $S::OPTION ] = array_merge( array(
			'schema_version' => 1, 'company_id' => 12, 'state' => 'active', 'entitlements' => array( 'agent_team' ), 'expires_at' => 4102444800,
		), $over );
	};
	// Sets an answer for an executor seam (true, false or null for no answer). Null removes the double.
	$seam = function ( $hook, $answer ) {
		if ( null === $answer ) {
			unset( $GLOBALS['tzfd_test_filters'][ $hook ] );
			return;
		}
		add_filter( $hook, function () use ( $answer ) { return $answer; } );
	};
	$fresh = function ( $g = null ) use ( $grant ) {
		$store = new TZFD_Test_Agent_Store();
		$store->put_grant( '12', $g ?? $grant );
		return $store;
	};
	// Queues one book call and returns the store and the approval id.
	$queue_book = function ( $store, $over = array() ) use ( $G, $envelope, $secret, $now, $exec ) {
		$r = $G::handle( $store, $secret, $envelope( $over ), $now, $exec );
		return array( $store, $r );
	};

	$set_entitlement();
	$seam( $E::SLOT_FILTER, true );
	$seam( $E::OPT_OUT_FILTER, null );

	// 1. A booking that needs approval is queued, not run, and the queue row points at its receipt.
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	tzfd_assert_same( 'needs_approval', $r['outcome'], 'booking waits for approval' );
	tzfd_assert( is_string( $r['approval_id'] ) && $r['approval_id'] === $r['receipt_id'], 'waiting call has an approval id that is its receipt id' );
	$pending = $G::pending_approvals( $store, '12', $now );
	tzfd_assert( 1 === count( $pending ) && 'book' === $pending[0]['tool'] && 'pending' === $pending[0]['status'], 'waiting call is listed as pending' );
	tzfd_assert( array() === $runs, 'waiting call runs nothing' );

	// 2. Approve: the executor runs once with approved_by_human set, and the receipt is written.
	$r2 = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 60, 7, $exec );
	tzfd_assert_same( 'not_implemented', $r2['reason'], 'approved booking reaches the executor, which has no local writer' );
	tzfd_assert( 1 === count( $runs ) && true === $runs[0]['approved_by_human'] && $r['approval_id'] === $runs[0]['approval_id'], 'executor gets approved_by_human and the approval id' );
	tzfd_assert_same( 'failed', $r2['outcome'], 'not-implemented approval is recorded as failed, not executed' );
	$chain = $store->receipts_for_company( '12' );
	tzfd_assert( 2 === count( $chain ) && TZFD_Action_Receipt::verify_chain( $secret, $chain )['valid'], 'approval adds one receipt and the chain still verifies' );
	tzfd_assert( array() === $G::pending_approvals( $store, '12', $now + 60 ), 'decided call leaves the pending list' );

	// 3. Replay and duplicate submit: the same approval again runs nothing and writes nothing.
	$r3 = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 61, 7, $exec );
	tzfd_assert_same( 'not_pending', $r3['reason'], 'second approval of the same call is refused' );
	tzfd_assert( 1 === count( $runs ) && 2 === count( $store->receipts_for_company( '12' ) ), 'repeat approval runs nothing and writes no receipt' );

	// 4. Duplicate webhook: the hosted service sends the same signed envelope again. Refused as a replay, queue unchanged.
	$store = $fresh();
	$once  = $envelope( array( 'nonce' => str_repeat( 'd', 32 ) ) );
	$G::handle( $store, $secret, $once, $now, $exec );
	$dup = $G::handle( $store, $secret, $once, $now, $exec );
	tzfd_assert_same( 'replay', $dup['reason'], 'duplicate delivery of the same envelope is a replay' );
	tzfd_assert( 1 === count( $G::pending_approvals( $store, '12', $now ) ), 'duplicate delivery does not queue a second call' );

	// 5. Reject: recorded as denied, runs nothing, and cannot be approved afterwards.
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$before = count( $runs );
	$rej    = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'reject', $now + 5, 7, $exec );
	tzfd_assert( 'denied' === $rej['outcome'] && 'rejected_by_human' === $rej['reason'] && false === $rej['executed'], 'rejected call is recorded as denied' );
	tzfd_assert( $before === count( $runs ), 'rejected call never reaches the executor' );
	$after = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 6, 7, $exec );
	tzfd_assert( 'not_pending' === $after['reason'] && $before === count( $runs ), 'rejected call cannot be approved later' );
	tzfd_assert_same( 'invalid_verdict', $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'maybe', $now, 7, $exec )['reason'], 'unknown verdict is refused' );
	tzfd_assert_same( 'not_found', $G::resolve_approval( $store, $secret, '12', str_repeat( 'e', 32 ), 'approve', $now, 7, $exec )['reason'], 'unknown approval id is refused' );

	// 6. Unauthorised booking.
	$store = $fresh( array_merge( $grant, array( 'tools' => array( 'answer' ) ) ) );
	list( $store, $r ) = $queue_book( $store );
	tzfd_assert_same( 'tool_not_granted', $r['reason'], 'booking the grant does not list is refused' );
	tzfd_assert( array() === $G::pending_approvals( $store, '12', $now ), 'refused booking is not queued' );

	$store = $fresh();
	$forged = $envelope();
	$forged['args']['customer_id'] = 'cust-2';
	$r = $G::handle( $store, $secret, $forged, $now, $exec );
	tzfd_assert_same( 'bad_signature', $r['reason'], 'edited booking envelope is refused' );
	tzfd_assert( array() === $G::pending_approvals( $store, '12', $now ), 'edited envelope is not queued' );

	$claim = $envelope();
	$claim['approved_by_human'] = true;
	tzfd_assert_same( 'malformed_envelope', $G::handle( $store, $secret, $claim, $now, $exec )['reason'], 'agent cannot claim human approval in the envelope' );

	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$G::set_state( $store, '12', 'stopped' );
	$before = count( $runs );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'agent_stopped' === $r['reason'] && 'denied' === $r['outcome'] && $before === count( $runs ), 'stop after queueing wins over approval' );

	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$store->put_grant( '12', array_merge( $grant, array( 'version' => 2, 'tools' => array( 'answer' ) ) ) );
	$before = count( $runs );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'tool_not_granted' === $r['reason'] && $before === count( $runs ), 'tool removed after queueing cannot be approved' );

	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$queue = $store->approvals_for_company( '12' );
	$queue[0]['args']['customer_id'] = 'cust-9';
	$store->put_approvals( '12', $queue );
	$before = count( $runs );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'args_changed' === $r['reason'] && $before === count( $runs ), 'queue row whose args changed after queueing is refused' );

	// 7. Changed availability: the slot is checked again at approval time.
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$seam( $E::SLOT_FILTER, false );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'slot_changed' === $r['reason'] && 'failed' === $r['outcome'], 'slot taken since queueing is refused at approval' );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$seam( $E::SLOT_FILTER, null );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'availability_unverified' === $r['reason'], 'no availability answer means the booking is refused' );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$seam( $E::SLOT_FILTER, true );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'not_implemented' === $r['reason'], 'slot still free: the booking reaches the not-implemented result' );

	// 8. Opt-out: a follow-up to a customer who opted out is refused at approval.
	$follow = array( 'customer_id' => 'cust-1', 'channel' => 'sms' );
	$store  = $fresh();
	list( $store, $r ) = $queue_book( $store, array( 'tool' => 'follow_up', 'args' => $follow ) );
	tzfd_assert_same( 'needs_approval', $r['outcome'], 'follow-up waits for approval' );
	$seam( $E::OPT_OUT_FILTER, true );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'opted_out' === $r['reason'] && 'failed' === $r['outcome'], 'customer who opted out is not followed up' );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store, array( 'tool' => 'follow_up', 'args' => $follow ) );
	$seam( $E::OPT_OUT_FILTER, null );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'opt_out_unverified' === $r['reason'], 'unknown opt-out state is refused' );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store, array( 'tool' => 'follow_up', 'args' => $follow ) );
	$seam( $E::OPT_OUT_FILTER, false );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'not_implemented' === $r['reason'], 'customer who has not opted out reaches the not-implemented result' );
	$seam( $E::OPT_OUT_FILTER, null );

	// 9. Downgraded plan: nothing runs unless the company is on Agent Team right now.
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$set_entitlement( false );
	$before = count( $runs );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'plan_downgraded' === $r['reason'] && 'failed' === $r['outcome'], 'no entitlement on file refuses an approved booking' );
	$set_entitlement( array( 'entitlements' => array( 'assistant' ) ) );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'plan_downgraded' === $r['reason'], 'Assistant-only plan refuses Agent Team actions' );
	$set_entitlement( array( 'state' => 'paused_agents' ) );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'plan_downgraded' === $r['reason'], 'paused agents refuse an approved booking' );
	$set_entitlement( array( 'expires_at' => 1000 ) );
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'plan_downgraded' === $r['reason'], 'expired entitlement refuses an approved booking' );
	tzfd_assert( $before + 4 === count( $runs ) && 'failed' === $r['outcome'], 'four downgraded approvals reach the executor and are refused, none executed' ); // no entitlement, Assistant only, paused, expired
	$store = $fresh( array_merge( $grant, array( 'tools' => array( 'answer' ) ) ) );
	$set_entitlement( false );
	$r = $G::handle( $store, $secret, $envelope( array( 'tool' => 'answer', 'args' => array( 'question' => 'Open Sundays?' ) ) ), $now, $exec );
	tzfd_assert( 'failed' === $r['outcome'] && 'plan_downgraded' === $r['reason'], 'downgraded plan refuses an allowed read call too' );
	$set_entitlement();
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec );
	tzfd_assert( 'not_implemented' === $r['reason'], 'Agent Team on file: the approved booking reaches the not-implemented result' );

	// 10. Expiry: an answer after the two-hour window is refused and never runs.
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$before = count( $runs );
	$late   = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + $G::APPROVAL_TTL, 7, $exec );
	tzfd_assert( 'approval_expired' === $late['reason'] && $before === count( $runs ), 'approval after the time limit is refused and runs nothing' );
	tzfd_assert( array() === $G::pending_approvals( $store, '12', $now + $G::APPROVAL_TTL ), 'expired call is no longer pending' );
	tzfd_assert_same( 'not_pending', $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $exec )['reason'], 'expired call cannot be approved later' );

	// 11. Full queue: a new call is denied, not held.
	$store = $fresh();
	$full  = array();
	for ( $i = 0; $i < $G::APPROVAL_QUEUE_CAP; $i++ ) {
		$full[] = array(
			'approval_id' => sprintf( '%032x', 0x700000 + $i ), 'company_id' => '12', 'agent_id' => 'agent-1', 'tool' => 'follow_up',
			'args' => $follow, 'args_digest' => TZFD_Action_Receipt::args_digest( $follow ), 'grant_version' => 1,
			'requested_at' => $now, 'expires_at' => $now + 7200, 'status' => 'pending', 'reason' => 'owner_approval_required',
			'decided_at' => null, 'decided_by' => null,
		);
	}
	$store->put_approvals( '12', $full );
	list( $store, $r ) = $queue_book( $store );
	tzfd_assert( 'denied' === $r['outcome'] && 'approval_queue_full' === $r['reason'], 'call over the queue limit is denied' );
	tzfd_assert( $G::APPROVAL_QUEUE_CAP === count( $G::pending_approvals( $store, '12', $now ) ), 'full queue does not grow' );

	// 12. Positive control: an approved call that the executor allows is recorded as executed, with the chain intact.
	$store = $fresh();
	list( $store, $r ) = $queue_book( $store );
	$r = $G::resolve_approval( $store, $secret, '12', $r['approval_id'], 'approve', $now + 1, 7, $ok_exec );
	tzfd_assert( 'executed' === $r['outcome'] && true === $r['executed'], 'approved call the executor completes is recorded as executed' );
	tzfd_assert( TZFD_Action_Receipt::verify_chain( $secret, $store->receipts_for_company( '12' ) )['valid'], 'executed approval keeps the chain valid' );

	// 13. The executor on its own: an unknown tool and a missing payload are refused with fixed words.
	tzfd_assert_same( 'invalid_payload', $E::run( null, 'not-an-array' )['reason'], 'executor refuses a non-array payload' );
	$set_entitlement();
	tzfd_assert_same( 'not_implemented', $E::run( null, array( 'company_id' => '12', 'tool' => 'cancel', 'args' => array() ) )['reason'], 'tool with no local writer returns not_implemented' );
	tzfd_assert_same( 'plan_downgraded', $E::run( null, array( 'company_id' => 'co-x', 'tool' => 'answer', 'args' => array() ) )['reason'], 'non-numeric company is refused' );

	$set_entitlement();
	$seam( $E::SLOT_FILTER, null );
	$seam( $E::OPT_OUT_FILTER, null );
	unset( $GLOBALS['tzfd_test_options'][ $S::OPTION ] );
}


// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure.
if ( ! defined( 'TZFD_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzfd-standalone-runner.php';
	exit( tzfd_standalone_run( __FILE__ ) );
}
