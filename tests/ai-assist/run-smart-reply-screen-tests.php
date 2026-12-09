<?php
/**
 * Pure PHP tests for the smart reply owner screen (issue #402): send core, tenant isolation, nonce and capability,
 * draft-never-sends, and allowance metering against a fake gateway. No WordPress and no live hosted service.
 * Run: php tests/ai-assist/run-smart-reply-screen-tests.php   (from the repository root)
 */
define( 'ABSPATH', __DIR__ );
$dir = dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk/includes/ai-assist/';
foreach ( array( 'class-tzfd-ai-locale.php', 'class-tzfd-ai-hosted-client.php', 'class-tzfd-ai-smart-reply.php', 'class-tzfd-ai-smart-reply-meter.php', 'class-tzfd-ai-smart-reply-screen.php' ) as $file ) {
    require_once $dir . $file;
}

if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) { return abs( (int) $value ); }
}

$GLOBALS['t402s_pass'] = 0;
$GLOBALS['t402s_fail'] = 0;
function t402s( $name, $ok ) {
    if ( $ok ) { $GLOBALS['t402s_pass']++; } else { $GLOBALS['t402s_fail']++; echo 'FAIL ' . $name . "\n"; }
}

/** In-memory usage store with the same contract as the production option store. */
final class Mem402_Usage implements TZFD_AI_Smart_Reply_Usage_Store {
    public $counts = array();
    public function reserve( $company, $period, $limit ) {
        $k = $company . '|' . $period;
        $n = $this->counts[ $k ] ?? 0;
        if ( $n >= $limit ) { return false; }
        $this->counts[ $k ] = $n + 1;
        return true;
    }
    public function release( $company, $period ) {
        $k = $company . '|' . $period;
        $this->counts[ $k ] = max( 0, ( $this->counts[ $k ] ?? 0 ) - 1 );
    }
    public function used( $company, $period ) { return $this->counts[ $company . '|' . $period ] ?? 0; }
}

/** Fake hosted gateway. Counts every call; the outcome is set per test. */
final class Fx402_Gateway implements TZFD_AI_Hosted_Client {
    public $draft_calls = 0;
    public $translate_calls = 0;
    public $outcome;
    public $throws = false;
    public function __construct( $outcome = null ) { $this->outcome = $outcome ?? array( 'ok' => true, 'text' => 'Hello Sam, thank you for contacting Sparkle Cleaners. Our hours: Mon-Fri 8am-5pm.' ); }
    public function translate( $text, $from, $to ) { $this->translate_calls++; return array( 'ok' => true, 'text' => 'x' ); }
    public function draft( $purpose, array $facts, $quoted ) {
        $this->draft_calls++;
        if ( $this->throws ) { throw new RuntimeException( 'gateway down' ); }
        return $this->outcome;
    }
}

/** Fake enquiry source. Honours the company filter the way the production WHERE clause does. */
function fake_fetch( array $rows ) {
    return function ( $company, $id ) use ( $rows ) {
        foreach ( $rows as $row ) {
            if ( (int) $row['company_id'] === (int) $company && (int) $row['id'] === (int) $id ) { return $row; }
        }
        return null;
    };
}

$owner    = array( 'tz_fd_access' => true );
$stranger = array( 'tz_fd_access' => false );
$facts    = array( 'business' => 'Sparkle Cleaners', 'hours' => 'Mon-Fri 8am-5pm' );
$rows     = array(
    array( 'id' => 11, 'company_id' => 1, 'name' => 'Sam Jones', 'email' => 'sam@example.com', 'enquiry' => 'Is Deep Clean available on Tuesday?', 'received_utc' => '2026-12-01 09:00:00' ),
    array( 'id' => 21, 'company_id' => 2, 'name' => 'Pat Lee', 'email' => 'pat@example.net', 'enquiry' => 'Price for end of lease clean?', 'received_utc' => '2026-12-01 10:00:00' ),
    array( 'id' => 31, 'company_id' => 1, 'name' => 'No Mail', 'email' => '', 'enquiry' => 'Call me', 'received_utc' => '2026-12-01 11:00:00' ),
);
$fetch = fake_fetch( $rows );

/** Records queue calls. Returns a reference unless $refuse is set. */
function queue_recorder( &$calls, $refuse = false ) {
    return function ( $email, $body ) use ( &$calls, $refuse ) {
        $calls[] = array( $email, $body );
        return $refuse ? '' : 'ref-' . count( $calls );
    };
}

// ---- Metering: allowance, gateway call counts, fake gateway only ----
t402s( 'default monthly allowance is zero (hosted drafts off)', 0 === TZFD_AI_Smart_Reply_Meter::monthly_allowance() );
t402s( 'period is YYYY-MM', 1 === preg_match( '/^\d{4}-\d{2}$/', TZFD_AI_Smart_Reply_Meter::period() ) );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway();
$meter = new TZFD_AI_Metered_Draft_Client( $gw, $store, 1, 2, '2026-12' );
$r1 = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $meter );
$r2 = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $meter );
$r3 = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $meter );
t402s( 'meter: first two hosted drafts reach the gateway', 2 === $gw->draft_calls && 'hosted' === $r1['source'] && 'hosted' === $r2['source'] );
t402s( 'meter: third draft over allowance never calls gateway', 2 === $gw->draft_calls );
t402s( 'meter: third draft falls back to local template', 'local' === $r3['source'] && 'draft' === $r3['status'] && 'local_fallback_allowance_exhausted' === $r3['reason'] );
t402s( 'meter: usage counted to the limit', 2 === $store->used( 1, '2026-12' ) );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway( array( 'ok' => false, 'reason' => 'service_unavailable' ) );
$meter = new TZFD_AI_Metered_Draft_Client( $gw, $store, 1, 1, '2026-12' );
TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $meter );
t402s( 'meter: failed hosted call gives its unit back', 0 === $store->used( 1, '2026-12' ) );
TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $meter );
t402s( 'meter: unit given back, so the next call still reaches the gateway', 2 === $gw->draft_calls );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway();
$zero  = new TZFD_AI_Metered_Draft_Client( $gw, $store, 1, 0, '2026-12' );
$r0    = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $zero );
t402s( 'meter: zero allowance makes no hosted call', 0 === $gw->draft_calls && 'local' === $r0['source'] );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway();
$nocmp = new TZFD_AI_Metered_Draft_Client( $gw, $store, 0, 5, '2026-12' );
$rn    = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $nocmp );
t402s( 'meter: no company means no hosted call', 0 === $gw->draft_calls && 'local' === $rn['source'] && array() === $store->counts );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway();
$ca    = new TZFD_AI_Metered_Draft_Client( $gw, $store, 1, 1, '2026-12' );
$cb    = new TZFD_AI_Metered_Draft_Client( $gw, $store, 2, 1, '2026-12' );
TZFD_AI_Smart_Reply::build( array( 'name' => 'A', 'enquiry' => 'x' ), $facts, 'acknowledge', $ca );
TZFD_AI_Smart_Reply::build( array( 'name' => 'A', 'enquiry' => 'x' ), $facts, 'acknowledge', $ca );
$rb = TZFD_AI_Smart_Reply::build( array( 'name' => 'B', 'enquiry' => 'y' ), $facts, 'acknowledge', $cb );
t402s( 'meter: company A using its allowance does not use company B allowance', 'hosted' === $rb['source'] && 1 === $store->used( 1, '2026-12' ) && 1 === $store->used( 2, '2026-12' ) );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway();
$tm    = new TZFD_AI_Metered_Draft_Client( $gw, $store, 1, 5, '2026-12' );
$rl    = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge' );
t402s( 'meter: local templates are never counted', array() === $store->counts && 0 === $gw->draft_calls && 'local' === $rl['source'] );
t402s( 'meter: translate is passed through, not metered', 'x' === $tm->translate( 'a', 'en', 'es' )['text'] && 1 === $gw->translate_calls && array() === $store->counts );

$store = new Mem402_Usage();
$gw    = new Fx402_Gateway();
$gw->throws = true;
$tt    = new TZFD_AI_Metered_Draft_Client( $gw, $store, 1, 1, '2026-12' );
$rt    = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $facts, 'acknowledge', $tt );
t402s( 'meter: gateway exception returns to local and gives the unit back', 'local' === $rt['source'] && 0 === $store->used( 1, '2026-12' ) );

$GLOBALS['__t402s_filter'] = 7;
// Filter only exists in a WordPress context; the monthly allowance is read through apply_filters when present.
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value ) { return 'tzfd_smart_reply_monthly_allowance' === $hook ? $GLOBALS['__t402s_filter'] : $value; }
}
t402s( 'meter: allowance figure comes from the filter when set', 7 === TZFD_AI_Smart_Reply_Meter::monthly_allowance() );
$GLOBALS['__t402s_filter'] = -3;
t402s( 'meter: a negative filter value is treated as zero', 0 === TZFD_AI_Smart_Reply_Meter::monthly_allowance() );

// ---- Tenant isolation: read ----
t402s( 'read: company 1 can read its own enquiry', null !== TZFD_AI_Smart_Reply_Screen::find_enquiry( 1, 11, $fetch ) );
t402s( 'read: company 2 cannot read company 1 enquiry', null === TZFD_AI_Smart_Reply_Screen::find_enquiry( 2, 11, $fetch ) );
t402s( 'read: company 1 cannot read company 2 enquiry', null === TZFD_AI_Smart_Reply_Screen::find_enquiry( 1, 21, $fetch ) );
t402s( 'read: no company means no enquiry', null === TZFD_AI_Smart_Reply_Screen::find_enquiry( 0, 11, $fetch ) );
t402s( 'read: a row returned for the wrong company is still refused', null === TZFD_AI_Smart_Reply_Screen::find_enquiry( 2, 11, function () use ( $rows ) { return $rows[0]; } ) );
t402s( 'read: another site has no rows here (empty source)', null === TZFD_AI_Smart_Reply_Screen::find_enquiry( 1, 11, fake_fetch( array() ) ) );

// ---- Tenant isolation: send ----
$calls = array();
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 2, 11, 'Hello there.', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: company 2 cannot send company 1 enquiry', 'not_found' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 0, 11, 'Hello there.', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: no company cannot send', 'no_company' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 999, 'Hello there.', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: unknown enquiry id is not found', 'not_found' === $res['status'] && array() === $calls );

// ---- Nonce and capability ----
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, false, 1, 11, 'Hello Sam, thank you for contacting Sparkle Cleaners.', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: bad nonce refused before anything is read', 'bad_nonce' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $stranger, true, 1, 11, 'Hello Sam, thank you for contacting Sparkle Cleaners.', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: no capability refused even with a valid nonce', 'forbidden' === $res['status'] && array() === $calls );

// ---- Send happy path and screen ----
$calls = array();
$good  = "Hello Sam,\n\nThank you for contacting Sparkle Cleaners. We have your enquiry and will reply shortly.\n\nOur hours: Mon-Fri 8am-5pm.";
$res   = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 11, $good, $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: owner sends to the stored enquiry address', 'queued' === $res['status'] && 1 === count( $calls ) && 'sam@example.com' === $calls[0][0] );
t402s( 'send: outgoing body is the owner text only', 1 === count( $calls ) && $calls[0][1] === $good );
t402s( 'send: customer text is not copied into the outgoing body', 1 === count( $calls ) && false === strpos( $calls[0][1], 'end of lease' ) && false === strpos( $calls[0][1], 'Deep Clean' ) );

$calls = array();
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 11, 'Hello Sam, we guarantee a slot. Email sam@example.com', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: body with a promise or address is rejected, nothing queued', 'rejected' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 11, "Hello <b>Sam</b>", $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: markup in body is rejected', 'rejected' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 11, '   ', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: empty body is rejected', 'rejected' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 31, 'Hello', $facts, $fetch, queue_recorder( $calls ) );
t402s( 'send: enquiry with no email is refused', 'no_email' === $res['status'] && array() === $calls );
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 11, 'Hello', array( 'business' => 'Sparkle', 'hours' => '' ), $fetch, queue_recorder( $calls ) );
t402s( 'send: missing approved facts blocks the send', 'blocked' === $res['status'] && array() === $calls );
$calls = array();
$res = TZFD_AI_Smart_Reply_Screen::send_for( $owner, true, 1, 11, $good, $facts, $fetch, queue_recorder( $calls, true ) );
t402s( 'send: outbox refusal (for example opt-out) reports failed, not queued', 'failed' === $res['status'] && 1 === count( $calls ) );

// ---- Draft never sends; edits re-screen ----
$calls = array();
$draft = TZFD_AI_Smart_Reply::build( array( 'name' => 'Sam Jones', 'enquiry' => 'Is Deep Clean free?' ), $facts, 'request_details' );
t402s( 'draft: build never sends and never sets auto_send', false === $draft['auto_send'] && array() === $calls );
$edited = TZFD_AI_Smart_Reply::edit( $draft, 'Hello Sam, we offer a 50% discount.', $facts );
t402s( 'draft: owner edit with a forbidden phrase is rejected, original kept', 'rejected' === $edited['edit_error'] && $edited['body'] === $draft['body'] );
t402s( 'draft: draft has no delivery field', ! array_key_exists( 'sent', $draft ) && ! array_key_exists( 'queued', $draft ) );

// ---- Recipient is never a field the form controls ----
$src = file_get_contents( $dir . 'class-tzfd-ai-smart-reply-screen.php' );
t402s( 'send: recipient taken from stored enquiry (no email field in send form)', false === strpos( $src, "name=\"email\"" ) );
t402s( 'send: company is read from request context, not from the form', false === strpos( $src, "\$_POST['company" ) && false !== strpos( $src, 'TZFD_Scoped_Store::company_id()' ) );

$pass = $GLOBALS['t402s_pass'];
$fail = $GLOBALS['t402s_fail'];
echo "Passed: $pass  Failed: $fail\n";
exit( $fail > 0 ? 1 : 0 );
