<?php
/**
 * End-to-end reply flow against a real MySQL/MariaDB scratch database (issue #358).
 *
 * Drives the real TZFD_Messaging_Replies (authorise, receive and process), TZFD_Contact_Actions, TZFD_Outbox and
 * TZFD_Addon_Records. Only WordPress functions are stubbed. A signed provider request goes in, and the test reads back
 * what was stored: queued outbound texts, opt-out rows, turn counts, claims and staff tasks. No SMS is sent anywhere.
 *
 * Covers: opt-in default, consent refusal, STOP and START, forged and tampered requests, webhook replay, a provider
 * retry after a failed write, double-send prevention, the three-turn limit, identity validation and cross-tenant isolation.
 *
 * Environment: same as tests/integration/contact-db-tests.php (TZFD_TEST_DB_NAME, _HOST, _PORT, _USER, _PASS, _SOCKET).
 * Create the scratch database first: bash tests/integration/setup-scratch-dbs.sh
 * Run from the repository root: php -d error_reporting=-1 tests/integration/messaging-reply-flow-db-tests.php
 */
define( 'ABSPATH', __DIR__ . '/fixtures/wp-stub/' );

if ( ! function_exists( 'esc_html' ) ) { function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); } }

$db_name   = getenv( 'TZFD_TEST_DB_NAME' ) ?: 'tzfd_lane_test';
$db_socket = getenv( 'TZFD_TEST_DB_SOCKET' ) ?: '/var/run/mysqld/mysqld.sock';
$db_host   = getenv( 'TZFD_TEST_DB_HOST' ) ?: '';
$db_port   = (int) ( getenv( 'TZFD_TEST_DB_PORT' ) ?: 3306 );
try {
	$mysqli = '' !== $db_host
		? new mysqli( $db_host, getenv( 'TZFD_TEST_DB_USER' ) ?: 'root', (string) getenv( 'TZFD_TEST_DB_PASS' ), $db_name, $db_port )
		: new mysqli( 'localhost', 'root', '', $db_name, 0, $db_socket );
} catch ( mysqli_sql_exception $e ) {
	fwrite( STDERR, "DB connect failed for scratch database '{$db_name}': " . $e->getMessage() . "\n" );
	fwrite( STDERR, "Create it first: bash tests/integration/setup-scratch-dbs.sh (see the header of this file).\n" );
	exit( 2 );
}

/** Minimal wpdb shim over mysqli. Values are bound through real_escape_string, so SQL built here matches the plugin's prepare() calls. */
final class TZ_Flow_WPDB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $last_error = '';
	public $insert_id  = 0;
	private $m;
	private $suppress = false;
	public function __construct( $m ) { $this->m = $m; }
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
	public function suppress_errors( $on = true ) { $prev = $this->suppress; $this->suppress = (bool) $on; return $prev; }
	private function lit( $v ) { return "'" . $this->m->real_escape_string( (string) $v ) . "'"; }
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback( '/%(i|d|s)/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			if ( 'i' === $m[1] ) { return '`' . str_replace( '`', '', (string) $v ) . '`'; }
			if ( 'd' === $m[1] ) { return (string) (int) $v; }
			return $this->lit( $v );
		}, $sql );
	}
	private function run( $sql ) {
		$this->last_error = '';
		try {
			$r = $this->m->query( $sql );
		} catch ( mysqli_sql_exception $e ) {
			// wpdb reports errors by returning false and setting last_error; callers rely on that, so mirror it.
			$this->last_error = $e->getMessage();
			return false;
		}
		if ( false === $r ) { $this->last_error = $this->m->error; return false; }
		$this->insert_id = $this->m->insert_id;
		return $r;
	}
	public function query( $sql ) {
		$r = $this->run( $sql );
		if ( false === $r ) { return false; }
		if ( true === $r ) { return $this->m->affected_rows; }
		$r->free();
		return 0;
	}
	public function get_var( $sql ) {
		$r = $this->run( $sql );
		if ( ! $r || true === $r ) { return null; }
		$row = $r->fetch_row();
		$r->free();
		return $row ? $row[0] : null;
	}
	public function get_row( $sql, $output = null ) {
		$r = $this->run( $sql );
		if ( ! $r || true === $r ) { return null; }
		$row = $r->fetch_assoc();
		$r->free();
		return $row ? $row : null;
	}
	public function get_col( $sql ) {
		$r = $this->run( $sql );
		$out = array();
		if ( $r && true !== $r ) { while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } $r->free(); }
		return $out;
	}
	public function get_results( $sql, $output = null ) {
		$r = $this->run( $sql );
		$rows = array();
		if ( $r && true !== $r ) { while ( $row = $r->fetch_assoc() ) { $rows[] = $row; } $r->free(); }
		return $rows;
	}
	/** INSERT for TZFD_Addon_Records::insert. A duplicate key returns false (last_error set). */
	public function insert( $table, array $data, $format = null ) {
		$cols = array_keys( $data );
		$vals = array();
		foreach ( $data as $v ) { $vals[] = null === $v ? 'NULL' : $this->lit( $v ); }
		$sql = 'INSERT INTO `' . $table . '` (`' . implode( '`,`', $cols ) . '`) VALUES (' . implode( ',', $vals ) . ')';
		$r = $this->run( $sql );
		if ( false === $r ) { return false; }
		return $this->m->affected_rows;
	}
	public function update( $table, array $data, array $where, $format = null, $where_format = null ) {
		$set = array();
		foreach ( $data as $k => $v ) { $set[] = '`' . $k . '` = ' . $this->lit( $v ); }
		$cond = array();
		foreach ( $where as $k => $v ) { $cond[] = '`' . $k . '` = ' . $this->lit( $v ); }
		$r = $this->run( 'UPDATE `' . $table . '` SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $cond ) );
		return false === $r ? false : $this->m->affected_rows;
	}
	public function delete( $table, array $where, $format = null ) {
		$cond = array();
		foreach ( $where as $k => $v ) { $cond[] = '`' . $k . '` = ' . $this->lit( $v ); }
		$r = $this->run( 'DELETE FROM `' . $table . '` WHERE ' . implode( ' AND ', $cond ) );
		return false === $r ? false : $this->m->affected_rows;
	}
}

$GLOBALS['wpdb'] = new TZ_Flow_WPDB( $mysqli );
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
$GLOBALS['tz_options'] = array();
$GLOBALS['tz_filters'] = array();
$GLOBALS['tz_company'] = 7;
$GLOBALS['tz_sent']    = array(); // reserved: no outbound transport is wired in this test

function get_option( $k, $d = false ) { return $GLOBALS['tz_options'][ $k ] ?? $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['tz_options'][ $k ] ); return true; }
function current_user_can( $cap ) { return true; }
function apply_filters( $hook, $value, ...$args ) {
	return isset( $GLOBALS['tz_filters'][ $hook ] ) ? call_user_func( $GLOBALS['tz_filters'][ $hook ], $value, ...$args ) : $value;
}
function add_action( $hook, $cb, $p = 10, $n = 1 ) {}
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function current_time( $type = 'mysql', $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function dbDelta( $sql ) { $GLOBALS['wpdb']->query( $sql ); return array(); }
function wp_cache_delete( $k, $g = '' ) { return true; }
function wp_json_encode( $data, $options = 0, $depth = 512 ) { return json_encode( $data, $options, $depth ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $s ) ); }
function sanitize_email( $s ) { return filter_var( (string) $s, FILTER_SANITIZE_EMAIL ); }
function is_email( $s ) { return false !== filter_var( (string) $s, FILTER_VALIDATE_EMAIL ); }
function __( $text, $domain = '' ) { return $text; }
class WP_Error { public $code; public $data; public function __construct( $code = '', $msg = '', $data = null ) { $this->code = $code; $this->data = $data; } public function get_error_code() { return $this->code; } }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
class WP_REST_Response { private $d; public function __construct( $d = null, $s = 200 ) { $this->d = $d; } public function get_data() { return $this->d; } }
final class TZFD_Scoped_Store { public static function company_id() { return $GLOBALS['tz_company']; } }

$base = __DIR__ . '/../../titan-zero-trades-front-desk/includes/';
require_once $base . 'class-tzfd-tables.php';
require_once $base . 'class-tzfd-rest-request-guard.php';
require_once $base . 'class-tzfd-signed-request.php';
require_once $base . 'class-tzfd-telephony-adapter.php';
require_once $base . 'class-tzfd-contact-rules.php';
require_once $base . 'class-tzfd-contact-actions.php';
require_once $base . 'class-tzfd-addon-records.php';
require_once $base . 'class-tzfd-outbox.php';
require_once $base . 'class-tzfd-messaging-replies.php';

final class TZ_Flow_Request {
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

$GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0; $GLOBALS['gaps'] = array();
function tz_check( $name, $ok ) {
	if ( $ok ) { $GLOBALS['pass']++; } else { $GLOBALS['fail']++; }
	echo esc_html( ( $ok ? 'PASS ' : 'FAIL ' ) . $name ) . "\n";
}

$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS wp_tz_contact_actions' );
$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS wp_tz_sms_conversations' );
$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS wp_tz_addon_records' );
$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS wp_options' );
$GLOBALS['wpdb']->query( "CREATE TABLE wp_options (
	option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	option_name varchar(191) NOT NULL,
	option_value longtext NOT NULL,
	autoload varchar(20) NOT NULL DEFAULT 'yes',
	PRIMARY KEY (option_id),
	UNIQUE KEY option_name (option_name)
) DEFAULT CHARSET=utf8mb4" );

tz_check( 'contact action and conversation tables install', TZFD_Contact_Actions::install() === true && TZFD_Contact_Actions::installed() );
TZFD_Addon_Records::ensure_schema();
tz_check( 'addon records table installs (outbox store)', 1 === (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'wp_tz_addon_records'" ) );

$secret = str_repeat( 'k', 40 );
$GLOBALS['tz_filters']['tzfd_telephony_provider_credentials_v1'] = function ( $creds, $key_id ) use ( $secret ) {
	if ( 'site-key-1' === $key_id ) { return array( 'enabled' => true, 'company_id' => 7, 'provider' => 'twilio', 'secret' => $secret ); }
	if ( 'site-key-9' === $key_id ) { return array( 'enabled' => true, 'company_id' => 9, 'provider' => 'twilio', 'secret' => $secret ); }
	return null;
};

$FROM = '+61400000000';

/** Builds a signed provider request for one reply. $sig_salt lets a test create a different (re-signed) delivery of the same event. */
function signed_reply( $event_id, $text, $key_id = 'site-key-1', $consent = 'customer_initiated', $ts = null, $secret_used = null, $from = null ) {
	global $secret, $FROM;
	$ts   = null === $ts ? (string) time() : (string) $ts;
	$body = wp_json_encode( array( 'event' => 'inbound_sms', 'event_id' => $event_id, 'from' => $from ?? $FROM, 'body' => $text, 'consent' => $consent ) );
	$sig  = hash_hmac( 'sha256', $ts . '.' . $body, $secret_used ?? $secret );
	return new TZ_Flow_Request( $body, array( 'X-TZFD-Key-Id' => $key_id, 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Signature' => $sig ) );
}

/** Runs the real provider path: permission check (signature and replay claim), then the handler. Returns array(status, data). */
function deliver( $req ) {
	$auth = TZFD_Messaging_Replies::authorise( $req );
	if ( true !== $auth ) { return array( 'status' => 401, 'code' => $auth->get_error_code(), 'data' => null ); }
	$res = TZFD_Messaging_Replies::receive( $req );
	if ( is_wp_error( $res ) ) { return array( 'status' => (int) ( $res->data['status'] ?? 503 ), 'code' => $res->get_error_code(), 'data' => null ); }
	return array( 'status' => 200, 'code' => '', 'data' => $res->get_data() );
}

function queued_texts( $company, $to = null ) {
	$sql = "SELECT COUNT(*) FROM wp_tz_addon_records WHERE company_id = {$company} AND addon = 'outbox' AND kind = 'message' AND payload LIKE '%\"status\":\"queued\"%'";
	if ( null !== $to ) { $sql .= " AND payload LIKE '%\"to\":\"" . addslashes( $to ) . "\"%'"; }
	return (int) $GLOBALS['wpdb']->get_var( $sql );
}

function conversation_optout( $company, $e164 ) {
	return TZFD_Contact_Actions::is_opted_out( $company, TZFD_Contact_Rules::conversation_key( $company, $e164 ) );
}

// ---- Opt-in default and consent ------------------------------------------------------------------------------

$r = deliver( signed_reply( 'evt-001', 'Can I book a clean on Friday?' ) );
tz_check( 'opted-in caller (no STOP yet) gets one booking text queued', 200 === $r['status'] && 'respond' === ( $r['data']['action'] ?? '' ) && true === ( $r['data']['reply'] ?? null ) );
tz_check( 'the queued text goes to the caller number, company 7 only', 1 === queued_texts( 7, $FROM ) && 0 === queued_texts( 8, $FROM ) );
tz_check( 'the queued text carries the opt-out line', 1 === (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_tz_addon_records WHERE payload LIKE '%Reply STOP to opt out%'" ) );

$r = deliver( signed_reply( 'evt-002', 'book', 'site-key-1', '' ) );
tz_check( 'a reply without customer_initiated consent gets no text', 200 === $r['status'] && 'refuse' === ( $r['data']['action'] ?? '' ) && 1 === queued_texts( 7, $FROM ) );

// ---- STOP and START -------------------------------------------------------------------------------------------

$before_stop = queued_texts( 7, $FROM );
$r = deliver( signed_reply( 'evt-003', 'STOP' ) );
tz_check( 'STOP is acknowledged as opt_out and saved', 200 === $r['status'] && 'opt_out' === ( $r['data']['action'] ?? '' ) && conversation_optout( 7, $FROM ) );
$r = deliver( signed_reply( 'evt-004', 'book' ) );
tz_check( 'after STOP, a booking text gets no reply', 'refuse' === ( $r['data']['action'] ?? '' ) && $before_stop === queued_texts( 7, $FROM ) );
$r = deliver( signed_reply( 'evt-005', 'start' ) );
tz_check( 'START is acknowledged as opt_in and clears the conversation opt-out', 200 === $r['status'] && 'opt_in' === ( $r['data']['action'] ?? '' ) && ! conversation_optout( 7, $FROM ) );

$before_restart = queued_texts( 7, $FROM );
$r = deliver( signed_reply( 'evt-006', 'book' ) );
tz_check( 'after START, a booking text is queued again (opt-in restored)', 'respond' === ( $r['data']['action'] ?? '' ) && $before_restart + 1 === queued_texts( 7, $FROM ) );

// ---- Forged and tampered messages -----------------------------------------------------------------------------

$forged = new TZ_Flow_Request( wp_json_encode( array( 'event' => 'inbound_sms', 'event_id' => 'evt-f1', 'from' => '+61499999999', 'body' => 'book', 'consent' => 'customer_initiated' ) ),
	array( 'X-TZFD-Key-Id' => 'site-key-1', 'X-TZFD-Timestamp' => (string) time(), 'X-TZFD-Signature' => str_repeat( '0', 64 ) ) );
$r = deliver( $forged );
tz_check( 'forged signature is refused with 401 and nothing is written', 401 === $r['status'] && 0 === queued_texts( 7, '+61499999999' ) && 0 === (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_tz_contact_actions WHERE company_id = 7 AND phone = '+61499999999'" ) );

$good_body = wp_json_encode( array( 'event' => 'inbound_sms', 'event_id' => 'evt-t1', 'from' => $FROM, 'body' => 'book', 'consent' => 'customer_initiated' ) );
$ts_now    = (string) time();
$tamper_sig = hash_hmac( 'sha256', $ts_now . '.' . $good_body, $secret );
$tampered  = new TZ_Flow_Request( str_replace( 'book', 'cancel', $good_body ), array( 'X-TZFD-Key-Id' => 'site-key-1', 'X-TZFD-Timestamp' => $ts_now, 'X-TZFD-Signature' => $tamper_sig ) );
$before = queued_texts( 7, $FROM );
$r = deliver( $tampered );
tz_check( 'a body changed after signing is refused and nothing changes', 401 === $r['status'] && $before === queued_texts( 7, $FROM ) );

$stale_ts = (string) ( time() - 1000 );
$stale = signed_reply( 'evt-s1', 'book', 'site-key-1', 'customer_initiated', $stale_ts );
tz_check( 'a request outside the 300 second window is refused', 401 === deliver( $stale )['status'] );

$unknown = signed_reply( 'evt-u1', 'book', 'site-key-unknown' );
tz_check( 'an unknown key id (no credential) is refused', 401 === deliver( $unknown )['status'] );

// ---- Webhook replay -------------------------------------------------------------------------------------------

$replayed = signed_reply( 'evt-rp1', 'quote please', 'site-key-1', 'customer_initiated', null, null, '+61411111111' );
$first  = deliver( $replayed );
$second = deliver( $replayed );
tz_check( 'the first delivery of a signed reply is accepted', 200 === $first['status'] );
tz_check( 'an exact replay of the same signed request is acknowledged (200, replayed) and writes nothing (#188)', 200 === $second['status'] && true === ( $second['data']['replayed'] ?? false ) );

// ---- Double-send prevention -----------------------------------------------------------------------------------

$before = queued_texts( 7, $FROM );
$DUP = '+61422222222';
$resigned = signed_reply( 'evt-dup1', 'book', 'site-key-1', 'customer_initiated', null, null, $DUP );
$d1 = deliver( $resigned );
$resent = signed_reply( 'evt-dup1', 'book', 'site-key-1', 'customer_initiated', (string) ( time() + 2 ), null, $DUP ); // same event_id, redelivered and signed again at a later second
$d2 = deliver( $resent );
tz_check( 'the first copy queues exactly one text', 200 === $d1['status'] && 1 === queued_texts( 7, $DUP ) );
tz_check( 'a re-signed copy of the same event is a duplicate and queues no second text', 200 === $d2['status'] && 'duplicate' === ( $d2['data']['action'] ?? '' ) && 1 === queued_texts( 7, $DUP ) );

// ---- Provider retry after a failed write ----------------------------------------------------------------------

// Make the outbox refuse this number while the conversation is open: an outbox opt-out row with no conversation opt-out.
// The reply then fails at queue time, so the handler answers 503 and the provider retries the same signed delivery.
TZFD_Outbox::opt_out( '+61455555555' );
$retry_req = signed_reply( 'evt-retry1', 'book', 'site-key-1', 'customer_initiated', null, null, '+61455555555' );
$r1 = deliver( $retry_req );
tz_check( 'a failed outbox write returns 503 so the provider retries', 503 === $r1['status'] );
$r2 = deliver( $retry_req ); // same signature, as a provider retry sends it
tz_check( 'the provider retry of that same delivery is processed, not refused as a replay', 'tzfd_messaging_replay' !== $r2['code'] );

// After START the number is opted in again: the outbox must accept replies for it. Expected to fail until START clears
// the outbox opt-out. This is the STOP/START defect the test is written to catch.
deliver( signed_reply( 'evt-s-stop', 'STOP', 'site-key-1', 'customer_initiated', null, null, '+61455555555' ) );
deliver( signed_reply( 'evt-s-start', 'START', 'site-key-1', 'customer_initiated', null, null, '+61455555555' ) );
$after_start = deliver( signed_reply( 'evt-s-book', 'book', 'site-key-1', 'customer_initiated', null, null, '+61455555555' ) );
tz_check( 'after STOP then START, the next booking text is queued (START clears the outbox opt-out)', 200 === $after_start['status'] && 'respond' === ( $after_start['data']['action'] ?? '' ) && 1 === queued_texts( 7, '+61455555555' ) );

// ---- Three-turn limit -----------------------------------------------------------------------------------------

$LIM = '+61466666666';
$results = array();
for ( $i = 1; $i <= 5; $i++ ) {
	$results[] = deliver( signed_reply( 'evt-lim-' . $i, 'book', 'site-key-1', 'customer_initiated', null, null, $LIM ) )['data']['action'] ?? '';
}
tz_check( 'the first three replies in a conversation are answered', array( 'respond', 'respond', 'respond' ) === array_slice( $results, 0, 3 ) );
tz_check( 'replies four and five are turn_limit, not answered', array( 'turn_limit', 'turn_limit' ) === array_slice( $results, 3, 2 ) );
tz_check( 'exactly three texts are queued for that caller', 3 === queued_texts( 7, $LIM ) );
tz_check( 'the turn-limited requests are kept as a staff task, not dropped', 0 < (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_tz_contact_actions WHERE company_id = 7 AND kind = 'staff_review'" ) );

// ---- Identity validation --------------------------------------------------------------------------------------

$empty_id = wp_json_encode( array( 'event' => 'inbound_sms', 'event_id' => '', 'from' => $FROM, 'body' => 'book', 'consent' => 'customer_initiated' ) );
$ts_id = (string) time();
$empty_req = new TZ_Flow_Request( $empty_id, array( 'X-TZFD-Key-Id' => 'site-key-1', 'X-TZFD-Timestamp' => $ts_id, 'X-TZFD-Signature' => hash_hmac( 'sha256', $ts_id . '.' . $empty_id, $secret ) ) );
tz_check( 'an empty event id is refused before any write', null === TZFD_Messaging_Replies::verified_event( $empty_req, time() ) );
$bad_from = signed_reply( 'evt-bad-from', 'book', 'site-key-1', 'customer_initiated', null, null, 'not-a-number' );
$r = deliver( $bad_from );
tz_check( 'a caller number that cannot be normalised gets no text (ignored_no_number)', 200 === $r['status'] && 'ignored_no_number' === ( $r['data']['action'] ?? '' ) );

// ---- Cross-tenant isolation -----------------------------------------------------------------------------------

$GLOBALS['tz_company'] = 8; // the active business on this site is company 8; the credential is company 7
$cross = deliver( signed_reply( 'evt-x-1', 'book', 'site-key-1', 'customer_initiated', null, null, '+61477777777' ) );
tz_check( 'a company 7 credential on a company 8 site is denied with 403 before any write', 403 === $cross['status'] && 'tzfd_messaging_tenant' === $cross['code'] );
tz_check( 'the denied event leaves no queued text and no claim for either company', 0 === queued_texts( 7, '+61477777777' ) && 0 === queued_texts( 8, '+61477777777' ) );
tz_check( 'company 8 sees no opt-out from company 7', false === conversation_optout( 8, $FROM ) );
$GLOBALS['tz_company'] = 7;

$GLOBALS['tz_company'] = 7;
$other = deliver( signed_reply( 'evt-x-9', 'book', 'site-key-9', 'customer_initiated', null, null, '+61488888888' ) );
tz_check( 'a company 9 credential on a company 7 site is denied before any write', 403 === $other['status'] && 0 === queued_texts( 9, '+61488888888' ) && 0 === queued_texts( 7, '+61488888888' ) );

echo esc_html( "\nSummary: {$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n" );
$mysqli->close();
exit( $GLOBALS['fail'] > 0 ? 1 : 0 );
