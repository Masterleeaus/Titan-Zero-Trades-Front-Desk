<?php
/**
 * Pure PHP tests for the owner conversation-summary screen (issue #402): privacy (nothing stored, contact details not
 * shown), cost (bounded, no hosted call) and source links (each statement cites its message).
 * No WordPress: the functions the screen uses are stubbed below. The database read and the privacy export and erase are
 * covered by tests/runtime/ai-summary-screen-wp-tests.php inside WordPress.
 * Run: php tests/ai-assist/run-summary-screen-tests.php   (from the repository root)
 */
define( 'ABSPATH', __DIR__ );
$GLOBALS['sc_pass'] = 0;
$GLOBALS['sc_fail'] = 0;
function sc( $name, $ok ) {
    if ( $ok ) { $GLOBALS['sc_pass']++; } else { $GLOBALS['sc_fail']++; echo 'FAIL ' . $name . "\n"; }
}

// ---- WordPress stand-ins. Every write and every filter call is recorded so a test can prove nothing was stored. --------
$GLOBALS['sc_writes']  = array();
$GLOBALS['sc_filters'] = array();
if ( ! function_exists( '__' ) ) { function __( $text, $domain = '' ) { return $text; } }
if ( ! function_exists( 'esc_html__' ) ) { function esc_html__( $text, $domain = '' ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); } }
if ( ! function_exists( 'esc_html' ) ) { function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); } }
if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
if ( ! function_exists( 'admin_url' ) ) { function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; } }
if ( ! function_exists( 'add_query_arg' ) ) { function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); } }
if ( ! function_exists( 'update_option' ) ) { function update_option( $name, $value, $autoload = null ) { $GLOBALS['sc_writes'][] = 'update_option:' . $name; return true; } }
if ( ! function_exists( 'add_option' ) ) { function add_option( $name, $value = '', $d = '', $autoload = null ) { $GLOBALS['sc_writes'][] = 'add_option:' . $name; return true; } }
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $tag, $value, ...$args ) { $GLOBALS['sc_filters'][] = $tag; return $value; } }
if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return $default; } }
if ( ! class_exists( 'TZFD_Admin_Menu', false ) ) {
    class TZFD_Admin_Menu { const ENQUIRIES = 'tz_fd_enquiries'; }
}

$dir = dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk/includes/ai-assist/';
require_once $dir . 'class-tzfd-ai-summary-screen.php';

$enquiry = array(
    'id'                  => 7,
    'enquiry'             => 'Hi, can you book Deep Clean? Email sam@example.com or call 0412 345 678. Is Friday free?',
    'received_utc'        => '2026-11-20 09:00:00',
    'privacy_consent_utc' => '2026-11-20 09:00:00',
);

// ---- Thread and consent come from the enquiry row ---------------------------------------------------------------
$thread = TZFD_AI_Summary_Screen::thread_from_enquiry( $enquiry );
sc( 'thread: one customer message with the enquiry id', 1 === count( $thread ) && 'enq-7' === $thread[0]['id'] && 'customer' === $thread[0]['from'] );
sc( 'consent: recorded privacy consent time counts', true === TZFD_AI_Summary_Screen::consent_from_enquiry( $enquiry ) );
sc( 'consent: no consent time means no summary', false === TZFD_AI_Summary_Screen::consent_from_enquiry( array_merge( $enquiry, array( 'privacy_consent_utc' => null ) ) ) );

// ---- Privacy: nothing stored, contact details not shown ---------------------------------------------------------
$GLOBALS['sc_writes'] = array();
$GLOBALS['sc_filters'] = array();
$result = TZFD_AI_Summary_Screen::summarise_enquiry( $enquiry );
sc( 'privacy: building a summary writes nothing', array() === $GLOBALS['sc_writes'] );
sc( 'cost: building a summary calls no hook, so no hosted connector', array() === $GLOBALS['sc_filters'] );
sc( 'privacy: engine result is a non-authoritative draft', 'summary' === $result['status'] && true === $result['non_authoritative'] );

$html = TZFD_AI_Summary_Screen::render_result( $result );
sc( 'privacy: raw email not shown on the screen', false === strpos( $html, 'sam@example.com' ) );
sc( 'privacy: raw phone not shown on the screen', false === strpos( $html, '0412 345 678' ) );
sc( 'privacy: draft says it is not saved', false !== strpos( $html, 'It is not saved' ) );
sc( 'privacy: rendering writes nothing', array() === $GLOBALS['sc_writes'] );

$source = file_get_contents( $dir . 'class-tzfd-ai-summary-screen.php' );
sc( 'privacy: screen source has no storage writes', ! preg_match( '/update_option\(|add_option\(|->insert\(|->update\(|->delete\(|->query\(/', $source ) );
preg_match( '/SELECT (.*?) FROM %i WHERE id = %d AND company_id/s', $source, $select );
sc( 'privacy: enquiry query selects no email or phone column', ! empty( $select ) && false === stripos( $select[1], 'email' ) && false === stripos( $select[1], 'phone' ) );

// ---- Blocked without consent: the screen says so and shows nothing else --------------------------------------
$blocked = TZFD_AI_Summary_Screen::render_result( TZFD_AI_Conversation_Summary::summarise( $thread, false, array(), array( 'tz_fd_access' => true ) ) );
sc( 'consent: blocked screen states no recorded consent', false !== strpos( $blocked, 'no recorded privacy consent' ) && false === strpos( $blocked, 'Deep Clean' ) );
sc( 'access: a user without tz_fd_access gets no summary', false === TZFD_AI_Conversation_Summary::can_read( array( 'read' => true ) ) );

// ---- Source links: every statement cites the message it came from ------------------------------------------------
sc( 'source links: request links to its enquiry', false !== strpos( $html, '>enq-7</a>' ) && false !== strpos( $html, 'href="https://example.test/wp-admin/admin.php?page=tz_fd_enquiries"' ) );
sc( 'source links: each open question cites its message', 2 === count( $result['outstanding'] ) && 'enq-7' === $result['outstanding'][0]['source'] && 'enq-7' === $result['outstanding'][1]['source'] && false !== strpos( $html, 'Is Friday free?' ) );
sc( 'source links: sources line lists every message id', false !== strpos( $html, 'Sources: enq-7' ) );

// ---- Fabricated action is flagged on the screen -----------------------------------------------------------------
$claim = TZFD_AI_Summary_Screen::summarise_enquiry( array_merge( $enquiry, array( 'enquiry' => 'Your booking is confirmed for Friday?' ) ) );
sc( 'fabrication: unsupported confirmed claim is flagged on the screen', false !== strpos( TZFD_AI_Summary_Screen::render_result( $claim ), 'Unsupported claim in thread' ) );

// ---- Cost: a long enquiry is bounded, and oversize text is dropped with a note, never sent --------------------
$long = array_merge( $enquiry, array( 'enquiry' => str_repeat( 'Is it free? ', 900 ) ) );
$oversize = TZFD_AI_Summary_Screen::summarise_enquiry( $long );
sc( 'cost: oversize enquiry is dropped and flagged as truncated', true === $oversize['truncated'] && false !== strpos( TZFD_AI_Summary_Screen::render_result( $oversize ), 'Thread truncated' ) );
sc( 'cost: oversize enquiry makes no hosted call and writes nothing', array() === $GLOBALS['sc_filters'] && array() === $GLOBALS['sc_writes'] );

// ---- Empty enquiry: no request found, still no storage ----------------------------------------------------------
$empty = TZFD_AI_Summary_Screen::summarise_enquiry( array_merge( $enquiry, array( 'enquiry' => '' ) ) );
sc( 'empty enquiry: states no request could be identified', false !== strpos( TZFD_AI_Summary_Screen::render_result( $empty ), 'No request could be identified.' ) );

$pass = $GLOBALS['sc_pass']; $fail = $GLOBALS['sc_fail'];
echo "Passed: $pass  Failed: $fail\n";
exit( $fail > 0 ? 1 : 0 );
