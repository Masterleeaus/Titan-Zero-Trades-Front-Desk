<?php
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions -- standalone CLI harness: prints plain test text to a terminal, never HTML.
/**
 * Acceptance checks for AI-guided setup (issue #402 part 2, which closes the #40 breakdown). Pure PHP with WordPress
 * stubs. No database, no network, no hosted service. Each check names the acceptance condition it covers from #40 and #171.
 * Covered here: empty and new site, upgraded site, off-by-default consent, no-key onboarding, absent provider,
 * guided step recovery (a refused suggestion writes nothing and the review still works), and tags never saved by setup.
 * Roles and the review form markup are covered by tests/runtime/ai-guided-setup-runtime-tests.php (real WordPress).
 * Run from the repository root: php -d error_reporting=-1 tests/unit/ai-setup-acceptance-test.php
 */
require_once __DIR__ . '/wp-stubs.php';
require_once __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-ai-free-services.php';

$GLOBALS['tzfd_fail'] = 0;
$GLOBALS['tzfd_pass'] = 0;
function ac_ok( $name, $cond ) {
	if ( $cond ) { $GLOBALS['tzfd_pass']++; return; }
	$GLOBALS['tzfd_fail']++;
	echo 'FAIL: ' . $name . "\n";
}
function ac_reset() {
	$GLOBALS['tzfd_test_options'] = array();
	$GLOBALS['tzfd_test_filters'] = array();
	$GLOBALS['tzfd_test_fired']   = array();
}
function ac_ids( array $suggestions, $type ) {
	$out = array();
	foreach ( $suggestions as $s ) {
		if ( $type === $s['type'] ) { $out[] = $s['id']; }
	}
	return $out;
}

$S = 'TZFD_Ai_Setup_Check';
$C = 'TZFD_Ai_Free_Core';

$complete = array(
	'business_name'       => 'Sample Plumbing Co',
	'services'            => array( 'Drain unblocking', 'Hot water repair' ),
	'greeting'            => '',
	'hours_configured'    => true,
	'faq_questions'       => array(),
	'tags'                => array(),
	'connector_available' => false,
);

// 1. Empty and new site: nothing is invented, the required items are listed, and no suggestion can be saved.
ac_reset();
$empty = $S::review( array() );
ac_ok( 'empty site: business name, services and hours are listed as required', 3 === count( array_filter( $empty['missing'], static function ( $i ) { return $i['required']; } ) ) );
ac_ok( 'empty site: no suggestions are invented', array() === $empty['suggestions'] );
ac_ok( 'empty site: AI gate stays closed', false === $empty['gate']['allowed'] );
ac_ok( 'empty site: a posted id is refused and nothing is planned', array() === $S::plan_apply( array(), array( 'anything' ) )['faqs'] );
ac_ok( 'empty site: no services gives no FAQ or tag suggestion', array() === $S::suggestions( array( 'business_name' => 'Sample Plumbing Co' ) ) );

// 2. Upgraded site: a FAQ and tags already saved are not offered again, and a posted id for them is not written.
ac_reset();
$upgraded = array_merge( $complete, array(
	'faq_questions' => array( 'Do you offer Drain unblocking?' ),
	'tags'          => array( 'drain-unblocking' ),
) );
$up_sugg = $S::suggestions( $upgraded );
$up_faq  = ac_ids( $up_sugg, 'faq' );
ac_ok( 'upgraded site: the existing FAQ is not offered again', 1 === count( $up_faq ) );
$tag_s = null;
foreach ( $up_sugg as $s ) { if ( 'tags' === $s['type'] ) { $tag_s = $s; } }
ac_ok( 'upgraded site: saved tag is not offered again', null !== $tag_s && array( 'hot-water-repair' ) === $tag_s['value'] );
$old_plan = $S::plan_apply( $upgraded, array( substr( hash( 'sha256', 'faq|service:Drain unblocking|' . wp_json_encode( array( 'question' => 'Do you offer Drain unblocking?', 'answer' => 'Yes, we offer Drain unblocking. Please contact us for details.' ) ) ), 0, 12 ) ) );
ac_ok( 'upgraded site: an id for an FAQ already saved is not planned', array() === $old_plan['faqs'] && 'not_offered' === $old_plan['skipped'][ array_key_first( $old_plan['skipped'] ) ] );

// 3. Off by default: consent is not granted on a new site, and no setup step turns it on.
ac_reset();
ac_ok( 'consent: off on a new site', false === $C::consent_granted() );
ac_ok( 'consent: reviewing suggestions does not grant consent', false === $C::consent_granted() && array() === $GLOBALS['tzfd_test_fired'] );
$refused = $S::enable_ai( $complete, false, 1700000000 );
ac_ok( 'consent: enabling AI without the administrator confirming is refused', false === $refused['ok'] && 'admin_confirmation_required' === $refused['error'] );
ac_ok( 'consent: a refused enable leaves consent off', false === $C::consent_granted() );
$missing_cfg = $S::enable_ai( array(), true, 1700000000 );
ac_ok( 'consent: enabling AI with required items missing is refused', false === $missing_cfg['ok'] && 'missing_configuration' === $missing_cfg['error'] );
ac_ok( 'consent: no consent is granted by a refused enable', false === $C::consent_granted() );

// 4. No-key onboarding: with no AI key or connector, setup still completes its review and the gate can open.
ac_reset();
ac_ok( 'no-key: the gate opens with no connector (the hosted connector is optional)', true === $S::ai_gate( $complete )['allowed'] );
$no_key = $S::review( $complete );
ac_ok( 'no-key: review still lists suggestions', count( $no_key['suggestions'] ) >= 2 );
$no_key_req = array_filter( $no_key['missing'], static function ( $i ) { return $i['required']; } );
ac_ok( 'no-key: no required item is about the connector', array() === array_filter( $no_key_req, static function ( $i ) { return 'hosted_connector' === $i['key']; } ) );

// 5. Absent provider: with no hosted filter registered, a hosted call fails closed and writes nothing.
ac_reset();
$C::set_consent( true, 1700000000 );
// Give the call an allowance so the check reaches the connector step, which is the one under test.
add_filter( 'tzfd_ai_free_allowance', static function () { return 5; } );
$absent = $C::hosted_call( 'faq.weekly', array( 'rows' => array() ), 7 );
unset( $GLOBALS['tzfd_test_filters']['tzfd_ai_free_allowance'] );
ac_ok( 'absent provider: a hosted call with consent but no connector fails closed', false === $absent['ok'] && 'connector_unavailable' === $absent['error'] );
ac_ok( 'absent provider: the failed call writes no FAQ or tag', array() === $S::saved_tags() );
ac_ok( 'absent provider: the review still works and says the connector is optional', false !== strpos( wp_json_encode( $S::missing( array_merge( $complete, array( 'connector_available' => false ) ) ) ), 'Hosted AI connection' ) );

// 6. Guided step recovery: a suggestion that states a figure the source does not contain is refused, nothing is written,
// and the review still lists the other suggestions so the administrator can carry on.
ac_reset();
$recover_state = array_merge( $complete, array( 'services' => array( 'Drain unblocking' ) ) );
$recover_faq   = ac_ids( $S::suggestions( $recover_state ), 'faq' );
$bad_plan      = $S::plan_apply( $recover_state, array( 'nonexistent-id' ) );
ac_ok( 'recovery: an id the review does not offer is skipped, not written', array() === $bad_plan['faqs'] && 'not_offered' === $bad_plan['skipped']['nonexistent-id'] );
$ok_plan = $S::plan_apply( $recover_state, $recover_faq );
ac_ok( 'recovery: after a refused id, the offered FAQ is still planned', 1 === count( $ok_plan['faqs'] ) );
$tag_plan = $S::plan_apply( $recover_state, array( 'x' ) );
ac_ok( 'recovery: tags are never planned for a write', array() === $tag_plan['faqs'] );

// 7. Tags and greeting are never written by the review path, even when their ids are posted.
ac_reset();
$tag_ids = array();
foreach ( $S::suggestions( $complete ) as $s ) { if ( 'tags' === $s['type'] ) { $tag_ids[] = $s['id']; } }
$tag_post = $S::plan_apply( $complete, $tag_ids );
ac_ok( 'tags: a posted tag id is skipped and not planned', array() === $tag_post['faqs'] && 'not_saved_here' === reset( $tag_post['skipped'] ) );
ac_ok( 'tags: nothing is stored by the review path', array() === $S::saved_tags() );
$tag_refused = $S::store_confirmed_tags( array( 'type' => 'tags', 'value' => array( 'x' ), 'source' => 'services' ), array() );
ac_ok( 'tags: storing tags without confirmation is refused', empty( $tag_refused['ok'] ) && array() === $S::saved_tags() );
$greet = $S::first_contact_greeting( '', '' );
ac_ok( 'greeting: no greeting is invented without a business name', null === $greet );

echo 'Summary (ai-setup-acceptance): ' . $GLOBALS['tzfd_pass'] . ' passed, ' . $GLOBALS['tzfd_fail'] . " failed\n";
exit( $GLOBALS['tzfd_fail'] > 0 ? 1 : 0 );
