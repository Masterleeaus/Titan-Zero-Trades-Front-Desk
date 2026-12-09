<?php
/**
 * Negative and concurrency-contract tests for the signed-webhook replay guard (issue #188).
 *
 * Covers:
 *  - the replay claim is taken once: of N identical signed requests only one claim wins (atomic INSERT IGNORE model);
 *  - messaging replies: a replay is answered 200 with replayed:true and nothing is written again;
 *  - messaging replies: a claim is released when the write behind it fails, so the provider's retry is processed
 *    (a retry refused as a replay would lose a STOP opt-out for good).
 *
 * WordPress is stubbed. The options table is an in-memory model of the statements claim_signature() issues.
 * Run: php -d error_reporting=-1 tests/security/replay-claim-tests.php   (from the repository root)
 * Not shipped in the plugin package.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_filters'] = array();
function apply_filters( $hook, $value, ...$args ) {
    return isset( $GLOBALS['tz_filters'][ $hook ] ) ? call_user_func( $GLOBALS['tz_filters'][ $hook ], $value, ...$args ) : $value;
}
function add_action( ...$args ) { return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function __( $text ) { return $text; }
function home_url( $path = '' ) { return 'https://example.test/' . ltrim( $path, '/' ); }
class WP_Error { public $code; public $message; public $data; public function __construct( $c = '', $m = '', $d = null ) { $this->code = $c; $this->message = $m; $this->data = $d; } }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
class WP_REST_Response { public $data; public $status; public function __construct( $d = null, $s = 200 ) { $this->data = $d; $this->status = $s; } public function get_data() { return $this->data; } public function get_status() { return $this->status; } }

/** Tenant the active site is running as. Changed per scenario. */
final class TZFD_Scoped_Store { public static $company = 7; public static function company_id() { return self::$company; } }

/** In-memory wp_options model: option_name is unique, as in the real table. */
final class TZ_Test_Options_Wpdb {
    public $prefix  = 'wp_';
    public $options = 'wp_options';
    public $rows    = array();
    public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
    public function prepare( $sql, ...$args ) { return array( 'sql' => $sql, 'args' => $args ); }
    public function query( $p ) {
        $sql = $p['sql']; $a = $p['args'];
        if ( 0 === strpos( $sql, 'INSERT IGNORE' ) ) {
            if ( isset( $this->rows[ $a[0] ] ) ) { return 0; }
            $this->rows[ $a[0] ] = $a[1];
            return 1;
        }
        if ( 0 === strpos( $sql, 'UPDATE' ) ) {
            if ( ! isset( $this->rows[ $a[1] ] ) || (int) $this->rows[ $a[1] ] > (int) $a[2] ) { return 0; }
            $this->rows[ $a[1] ] = $a[0];
            return 1;
        }
        if ( 0 === strpos( $sql, 'DELETE FROM' ) && isset( $a[0] ) && ! isset( $a[1] ) ) { // release: one named claim
            if ( isset( $this->rows[ $a[0] ] ) ) { unset( $this->rows[ $a[0] ] ); return 1; }
            return 0;
        }
        if ( 0 === strpos( $sql, 'DELETE' ) ) { return 0; } // purge: nothing expired in these scenarios
        return false;
    }
}
$GLOBALS['wpdb'] = new TZ_Test_Options_Wpdb();

$base = __DIR__ . '/../../titan-zero-trades-front-desk/includes/';
require_once $base . 'class-tzfd-rest-request-guard.php';
require_once $base . 'class-tzfd-signed-request.php';
require_once $base . 'class-tzfd-telephony-adapter.php';
require_once $base . 'class-tzfd-messaging-replies.php';

final class TZ_Test_Request {
    private $body; private $headers; private $params;
    public function __construct( $body, array $headers ) {
        $this->body = $body; $this->headers = array();
        foreach ( $headers as $k => $v ) { $this->headers[ strtolower( $k ) ] = $v; }
        $decoded = json_decode( $body, true );
        $this->params = is_array( $decoded ) ? $decoded : array();
    }
    public function get_method() { return 'POST'; }
    public function get_body() { return $this->body; }
    public function get_header( $name ) { $k = strtolower( $name ); return $this->headers[ $k ] ?? null; }
    public function get_params() { return $this->params; }
}

$GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function check( $name, $ok ) {
    if ( $ok ) { $GLOBALS['pass']++; } else { $GLOBALS['fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
}

$secret = str_repeat( 'k', 40 );
$GLOBALS['tz_filters']['tzfd_telephony_provider_credentials_v1'] = function ( $creds, $key_id ) use ( $secret ) {
    return 'site-key-1' === $key_id ? array( 'enabled' => true, 'company_id' => 7, 'provider' => 'twilio', 'secret' => $secret ) : null;
};
$now = time();

/** A correctly signed inbound reply. An empty "from" number is answered without any write (no database needed). */
function signed_reply( $event_id, $from, $secret, $now ) {
    $body = json_encode( array( 'event' => 'inbound_sms', 'event_id' => $event_id, 'from' => $from, 'body' => 'hello', 'consent' => 'customer_initiated' ) );
    $ts   = (string) $now;
    return new TZ_Test_Request( $body, array( 'X-TZFD-Key-Id' => 'site-key-1', 'X-TZFD-Timestamp' => $ts,
        'X-TZFD-Signature' => hash_hmac( 'sha256', $ts . '.' . $body, $secret ) ) );
}

// ---- 1. The claim is taken exactly once across N identical requests -------------------------------------------
$sig = 'sha256=' . str_repeat( 'a', 64 );
$wins = 0;
for ( $i = 0; $i < 8; $i++ ) { if ( TZFD_Signed_Request::claim_signature( $sig, $now ) ) { $wins++; } }
check( 'claim: of 8 identical signatures exactly one claim wins', 1 === $wins );

// ---- 2. Messaging: a replay is acknowledged, not refused, and nothing is written twice ------------------------
TZFD_Scoped_Store::$company = 7;
$GLOBALS['wpdb'] = new TZ_Test_Options_Wpdb();
$first_req  = signed_reply( 'msg-replay-1', '', $secret, $now );
$first_auth = TZFD_Messaging_Replies::authorise( $first_req );
$first      = TZFD_Messaging_Replies::receive( $first_req );
check( 'messaging: first signed reply is authorised', true === $first_auth );
check( 'messaging: first signed reply is processed (200, not replayed)', $first instanceof WP_REST_Response && 200 === $first->get_status() && empty( $first->get_data()['replayed'] ) );

$second_req  = signed_reply( 'msg-replay-1', '', $secret, $now );
$second_auth = TZFD_Messaging_Replies::authorise( $second_req );
$second      = TZFD_Messaging_Replies::receive( $second_req );
check( 'messaging: replay is authorised, then answered with replayed:true (not a 401 refusal)', true === $second_auth &&
    $second instanceof WP_REST_Response && 200 === $second->get_status() && true === ( $second->get_data()['replayed'] ?? false ) );

// Negative control: an unsigned or tampered replay must still fail at authorisation.
$tampered = new TZ_Test_Request( json_encode( array( 'event' => 'inbound_sms', 'event_id' => 'msg-replay-1', 'from' => '', 'body' => 'STOP', 'consent' => 'customer_initiated' ) ),
    array( 'X-TZFD-Key-Id' => 'site-key-1', 'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Signature' => str_repeat( '0', 64 ) ) );
check( 'messaging: forged replay is refused at authorisation', is_wp_error( TZFD_Messaging_Replies::authorise( $tampered ) ) );

// ---- 3. Messaging: a failed write releases the claim, so the provider's retry is processed --------------------
TZFD_Scoped_Store::$company = 3; // the credentials are for company 7: the write is refused before any row is touched
$GLOBALS['wpdb'] = new TZ_Test_Options_Wpdb();
$fail_req  = signed_reply( 'msg-retry-1', '+61400000000', $secret, $now );
$fail_auth = TZFD_Messaging_Replies::authorise( $fail_req );
$fail_1    = TZFD_Messaging_Replies::receive( $fail_req );
check( 'messaging: a refused write returns its error (403)', is_wp_error( $fail_1 ) && 403 === ( $fail_1->data['status'] ?? 0 ) );

$retry_req  = signed_reply( 'msg-retry-1', '+61400000000', $secret, $now );
$retry_auth = TZFD_Messaging_Replies::authorise( $retry_req );
$retry      = TZFD_Messaging_Replies::receive( $retry_req );
check( 'messaging: the provider retry after a failed write is processed, not answered as a replay', true === $fail_auth && true === $retry_auth &&
    is_wp_error( $retry ) && 403 === ( $retry->data['status'] ?? 0 ) );

echo "\n" . $GLOBALS['pass'] . ' passed, ' . $GLOBALS['fail'] . " failed\n";
exit( $GLOBALS['fail'] > 0 ? 1 : 0 );
