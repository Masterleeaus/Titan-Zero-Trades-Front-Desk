<?php
/**
 * Offline tests for the hosted model fallback path (issue #437, part 2): the answer box's
 * tzfd_ai_generative_fallback hook (TZFD_AI_Answer_Box::hosted_fallback) routed through the connector's
 * faq.answer feature and its shared model_fallback monthly budget.
 *
 * Run: php -d error_reporting=-1 tests/ai-connector/answer-box-hosted-fallback-tests.php
 * No WordPress, no network: option storage, filters and the wpdb rate-limit table are in-memory shims,
 * and every provider call goes through the fake transport below. Central is not contacted.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_opts']    = array();
$GLOBALS['tz_filters'] = array();
$GLOBALS['tz_calls']   = array();
$GLOBALS['tz_reply']   = null;

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['tz_opts'] ) ? $GLOBALS['tz_opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_opts'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $dep = '', $autoload = 'yes' ) {
    if ( array_key_exists( $k, $GLOBALS['tz_opts'] ) ) { return false; }
    $GLOBALS['tz_opts'][ $k ] = $v;
    return true;
}
function delete_option( $k ) { unset( $GLOBALS['tz_opts'][ $k ] ); return true; }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tz_filters'][ $tag ][] = $cb; return true; }
function apply_filters( $tag, $value, ...$args ) {
    foreach ( isset( $GLOBALS['tz_filters'][ $tag ] ) ? $GLOBALS['tz_filters'][ $tag ] : array() as $cb ) {
        $value = $cb( $value, ...$args );
    }
    return $value;
}
function wp_json_encode( $v ) { return json_encode( $v ); }
function __( $text, $domain = '' ) { return $text; }
function get_transient( $k ) { return $GLOBALS['tz_opts'][ 'transient_' . $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['tz_opts'][ 'transient_' . $k ] = $v; return true; }
function wp_hash( $data ) { return hash_hmac( 'sha256', (string) $data, 'test-salt' ); }
function wp_strip_all_tags( $s ) { return trim( preg_replace( '/<[^>]*>?/', '', (string) $s ) ); }
function absint( $n ) { return abs( (int) $n ); }
function get_current_blog_id() { return 1; }

// The rate limiter counts in wp_options through $wpdb. The fixture is the same one the widget unit test uses.
require_once __DIR__ . '/../unit/fixtures/fake-rate-limit-wpdb.php';
$GLOBALS['wpdb'] = new TZ_Fake_Rate_Limit_Wpdb();

require __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-central-tenant.php';
require __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-ai-connector.php';
require __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-rate-limit.php';
require __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-ai-answer-box.php';

define( 'SECRET', bin2hex( random_bytes( 32 ) ) ); // generated at run time, never a literal
const SITE = 'site-a';

$GLOBALS['tz_fail'] = 0;
$GLOBALS['tz_pass'] = 0;
function check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

/** Builds a signed fake service reply. */
function fake_reply( array $req, array $o = array() ) {
    $ts     = (string) time();
    $nonce  = $req['headers']['X-TZFD-Nonce'];
    $json   = isset( $o['json'] ) ? $o['json'] : array(
        'contract' => 'tzfd-ai/1', 'site' => SITE,
        'status'   => 'ok', 'data' => array( 'answer' => 'We open at 8am.' ),
        'usage'    => array( 'tokens_in' => 10, 'tokens_out' => 20, 'cache_hit' => false ),
    );
    $body   = json_encode( $json );
    $sig    = TZFD_AI_Connector::sign( SECRET, $ts, $nonce, $body );
    return array(
        'status_code' => 200,
        'headers'     => array( 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce, 'X-TZFD-Signature' => $sig ),
        'body'        => $body,
    );
}

add_filter( 'tzfd_ai_connector_transport', function ( $value, $req ) {
    $GLOBALS['tz_calls'][] = $req;
    $reply = $GLOBALS['tz_reply'];
    if ( null === $reply ) { return array( 'error' => 'offline' ); }
    return is_callable( $reply ) ? $reply( $req ) : $reply;
}, 10, 2 );

/** Same registration as TZFD_AI_Widget::boot() (class-tzfd-ai-widget.php line 30). */
add_filter( 'tzfd_ai_generative_fallback', array( 'TZFD_AI_Answer_Box', 'hosted_fallback' ), 10, 3 );
add_filter( 'tzfd_ai_fallback_enabled', function () { return true; } );
add_filter( 'tzfd_ai_approved_answers', function () { return array(); } );

function reset_state() {
    $GLOBALS['tz_opts']    = array();
    $GLOBALS['tz_calls']   = array();
    $GLOBALS['tz_reply']   = null;
    $GLOBALS['tz_filters']['tzfd_ai_connector_budget_limits'] = array();
    $GLOBALS['tz_filters']['tzfd_ai_connector_transport'] = $GLOBALS['tz_filters']['tzfd_ai_connector_transport'] ?? array();
    $GLOBALS['wpdb']->rows = array();
}
/** Pairs the site with a Central company (issue #376), then configures the connector with consent. */
function connect_all() {
    $now   = time();
    $nonce = bin2hex( random_bytes( 16 ) );
    $body  = json_encode( array(
        'contract' => 'central-pairing/1', 'site' => SITE, 'company_uuid' => '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f',
        'operations' => array( 'hosted.request' ), 'nonce' => $nonce,
        'issued_at' => $now, 'expires_at' => $now + 600,
        'feature_endpoint' => 'https://central.titanzero.io/api/tzfd/ai',
    ) );
    $headers = array(
        'X-TZFD-Timestamp' => (string) $now,
        'X-TZFD-Nonce'     => $nonce,
        'X-TZFD-Signature' => TZFD_Central_Tenant::sign( SECRET, (string) $now, $nonce, $body ),
    );
    TZFD_Central_Tenant::connect( $body, $headers, SITE, SECRET, $now );
    TZFD_AI_Connector::configure( 'https://ai.example.test/v1/request', SITE, SECRET );
    TZFD_AI_Connector::grant_consent( array( 'faq.read' ) );
}
function calls() { return count( $GLOBALS['tz_calls'] ); }
function with_limits( array $limits ) {
    $GLOBALS['tz_filters']['tzfd_ai_connector_budget_limits'] = array(
        function ( $l ) use ( $limits ) { return $limits + $l; },
    );
}
function model_used() {
    $u = TZFD_AI_Connector::usage();
    return (int) ( $u['budget']['model_fallback'] ?? 0 );
}
/** Clears the per-visitor rate-limit row between asks, so only the budget decides the outcome. */
function ask( $visitor, $question = 'can you help with a loose gutter' ) {
    $r = TZFD_AI_Answer_Box::answer( $question, $visitor, 'en', str_repeat( 'a', 32 ) );
    TZFD_Rate_Limit::release( TZFD_AI_Answer_Box::RATE_PREFIX . md5( $visitor ) );
    return $r;
}

// 1. Happy path: a paired, consented site with budget left answers through the hosted service.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 3 ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = ask( 'v-ok' );
check( 'hosted answer is returned as a model answer with handoff set', 'answered' === $r['status'] && 'model' === $r['source'] && true === $r['handoff'], json_encode( $r ) );
check( 'hosted answer text comes from the service', 'We open at 8am.' === $r['answer'], $r['answer'] );
check( 'one hosted call charges one model_fallback unit', 1 === calls() && 1 === model_used(), 'calls=' . calls() . ' used=' . model_used() );

// 2. Budget exhausted: the connector refuses before any transport call, and the visitor gets a handoff.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 1 ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
ask( 'v-first' );
$calls_before = calls();
$r = ask( 'v-second' );
check( 'exhausted budget gives a refusal with handoff', 'refused' === $r['status'] && true === $r['handoff'], json_encode( $r ) );
check( 'exhausted budget makes no transport call', $calls_before === calls(), 'before=' . $calls_before . ' after=' . calls() );
check( 'exhausted budget does not count a second unit', 1 === model_used(), 'used=' . model_used() );

// 3. Proxy offline: the reserved unit is given back, and the visitor gets a handoff.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 5 ) );
$GLOBALS['tz_reply'] = null; // transport answers "offline"
$r = ask( 'v-off' );
check( 'proxy offline gives a refusal with handoff', 'refused' === $r['status'] && true === $r['handoff'], json_encode( $r ) );
check( 'proxy offline gives the reserved unit back', 0 === model_used() && 1 === calls(), 'used=' . model_used() . ' calls=' . calls() );

// 4. Proxy returns a service error: handoff, no answer invented.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 5 ) );
$GLOBALS['tz_reply'] = function ( $req ) { $f = fake_reply( $req ); $f['status_code'] = 503; return $f; };
$r = ask( 'v-503' );
check( 'service error gives a refusal with handoff', 'refused' === $r['status'] && '' === $r['answer'], json_encode( $r ) );

// 5. A failure inside the connector itself (the budget read throws; the transport already catches its own errors)
// is contained by the answer box and becomes a handoff (fail closed).
reset_state();
connect_all();
$GLOBALS['tz_filters']['tzfd_ai_connector_budget_limits'] = array(
    function () { throw new RuntimeException( 'budget store unavailable' ); },
);
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$threw = false;
try { $r = ask( 'v-throw' ); } catch ( Throwable $e ) { $threw = true; $r = array( 'status' => 'threw' ); }
check( 'a failure inside the connector does not escape the answer box', ! $threw && 'refused' === $r['status'], json_encode( $r ) );

// 6. Not paired or not consented: refused with no transport call and no budget used.
reset_state();
TZFD_AI_Connector::configure( 'https://ai.example.test/v1/request', SITE, SECRET );
TZFD_AI_Connector::grant_consent( array( 'faq.read' ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = ask( 'v-unpaired' );
check( 'unpaired site is refused with no transport call', 'refused' === $r['status'] && 0 === calls() && 0 === model_used(), json_encode( $r ) );

reset_state();
connect_all();
TZFD_AI_Connector::revoke_consent();
$r = ask( 'v-revoked' );
check( 'revoked consent is refused with no transport call', 'refused' === $r['status'] && 0 === calls(), json_encode( $r ) );

// 7. Hosted AI switched off in settings: refused with no transport call.
reset_state();
connect_all();
TZFD_AI_Connector::set_enabled( false );
$r = ask( 'v-disabled' );
check( 'AI switched off is refused with no transport call', 'refused' === $r['status'] && 0 === calls(), json_encode( $r ) );

// 8. Fallback off (the default): the hook is never reached, so no hosted call is made.
reset_state();
connect_all();
$GLOBALS['tz_filters']['tzfd_ai_fallback_enabled'] = array( function () { return false; } );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = ask( 'v-default-off' );
check( 'fallback off by default: refused, no hosted call', 'refused' === $r['status'] && 0 === calls(), json_encode( $r ) );
$GLOBALS['tz_filters']['tzfd_ai_fallback_enabled'] = array( function () { return true; } );

// 9. Text already supplied by another provider passes through without touching the connector.
check( 'a text from an earlier provider is passed through', 'other' === TZFD_AI_Answer_Box::hosted_fallback( 'other', 'q', 'en' ) );

echo "\nPassed: {$GLOBALS['tz_pass']}  Failed: {$GLOBALS['tz_fail']}\n";
exit( $GLOBALS['tz_fail'] > 0 ? 1 : 0 );
