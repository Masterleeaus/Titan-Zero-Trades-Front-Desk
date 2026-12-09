<?php
/**
 * Standalone tests for the AI Services connector screen (TZFD_AI_Services_Page, issues #4 and #261).
 * Run: php -l on the page file, then: php tests/unit/ai-services-admin-tests.php
 * No WordPress install and no network: option storage and WP escaping helpers are in-memory shims.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_opts'] = array();

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['tz_opts'] ) ? $GLOBALS['tz_opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['tz_opts'][ $k ] ); return true; }
function apply_filters( $tag, $value, ...$args ) {
    if ( isset( $GLOBALS['tz_filters'][ $tag ] ) ) { return call_user_func( $GLOBALS['tz_filters'][ $tag ], $value, ...$args ); }
    return array_key_exists( $tag, $GLOBALS['tz_filter_values'] ?? array() ) ? $GLOBALS['tz_filter_values'][ $tag ] : $value;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return true; }
function add_submenu_page( ...$args ) { return 'hook'; }
function add_option( $k, $v, $d = '', $autoload = null ) { if ( array_key_exists( $k, $GLOBALS['tz_opts'] ) ) { return false; } $GLOBALS['tz_opts'][ $k ] = $v; return true; }
$GLOBALS['tz_can']      = true; // Capability switch for the handler tests. Defaults to allowed.
$GLOBALS['tz_nonce_ok'] = true; // Nonce switch for the handler tests. Defaults to valid.
function current_user_can( $cap ) { return (bool) $GLOBALS['tz_can']; }
function check_admin_referer( $action = -1 ) { if ( ! $GLOBALS['tz_nonce_ok'] ) { throw new RuntimeException( 'wp_die' ); } return true; }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) { if ( $echo ) { echo ''; } return ''; }
function wp_unslash( $v ) { return $v; }
// Real WordPress exits after a redirect. The shim throws instead, so a handler's redirect URL can be read in a test.
function wp_safe_redirect( $u ) { throw new RuntimeException( 'redirect:' . $u ); }
function wp_die( $m = '', $t = 0 ) { throw new RuntimeException( 'wp_die' ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function __( $s, $d = '' ) { return $s; }
function checked( $c, $cur = true, $echo = true ) { $r = $c ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }

require __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-central-tenant.php';
require __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-ai-services-page.php';
require_once __DIR__ . '/../../titan-zero-trades-front-desk/includes/class-tzfd-central-tenant.php';
$GLOBALS['tz_filter_values'] = array();

$GLOBALS['tz_fail'] = 0;
$GLOBALS['tz_pass'] = 0;
function check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

function render_page() {
    ob_start();
    TZFD_AI_Services_Page::render();
    return ob_get_clean();
}

$P       = 'TZFD_AI_Services_Page';
$allowed = TZFD_AI_Connector::disclosure()['data_classes'];

// Scope normalisation: only disclosed scopes survive, duplicates collapse, non-strings drop.
$scopes = $P::normalise_scopes( array( $allowed[0], $allowed[0], 'root.everything', 42, null, array( 'x' ) ), $allowed );
check( 'scopes keep only disclosed values', $scopes === array( $allowed[0] ), json_encode( $scopes ) );
check( 'empty submission yields no scopes', array() === $P::normalise_scopes( array(), $allowed ) );
check( 'unknown-only submission yields no scopes', array() === $P::normalise_scopes( array( 'delete.all' ), $allowed ) );

// Retention: whole days 1..365 only.
check( 'retention accepts 30', 30 === $P::normalise_retention( '30' ) && 30 === $P::normalise_retention( 30 ) );
check( 'retention accepts bounds 1 and 365', 1 === $P::normalise_retention( '1' ) && 365 === $P::normalise_retention( '365' ) );
check( 'retention refuses 0, 366, negatives', false === $P::normalise_retention( '0' ) && false === $P::normalise_retention( '366' ) && false === $P::normalise_retention( '-5' ) );
check( 'retention refuses decimals, words and arrays', false === $P::normalise_retention( '3.5' ) && false === $P::normalise_retention( 'ten' ) && false === $P::normalise_retention( array( 3 ) ) );
check( 'retention refuses null and 1e2', false === $P::normalise_retention( null ) && false === $P::normalise_retention( '1e2' ) );

// Event rows: only four fields, bad rows skipped, latency clamped.
$rows = $P::event_rows( array(
    array( 'at' => 100, 'feature' => 'faq.answer', 'status' => 'ok', 'latency_ms' => 12, 'payload' => 'SECRET-BODY', 'secret' => 'SECRET-KEY' ),
    'not-an-array',
    array( 'at' => 101, 'feature' => 'agent.run', 'status' => 'offline', 'latency_ms' => -4 ),
) );
check( 'event rows skip non-array entries', 2 === count( $rows ) );
check( 'event rows keep only redacted fields', array( 'at', 'feature', 'status', 'latency_ms' ) === array_keys( $rows[0] ) );
check( 'event latency is never negative', 0 === $rows[1]['latency_ms'] );

// Usage and fair-use text comes from the descriptor (issue #372 item 3).
$usage_assistant = $P::usage_text( array( 'usage_model' => 'fair use with published hosted budgets; not unlimited' ) );
check( 'usage line keeps fair-use wording', 'Fair use with published hosted budgets; not unlimited.' === $usage_assistant, $usage_assistant );
$usage_agent = $P::usage_text( array( 'usage_model' => 'hosted budgets per company; SMS and voice are passed through at disclosed provider cost' ) );
check( 'usage line shows SMS and voice pass-through', false !== strpos( $usage_agent, 'SMS and voice are passed through' ) );
check( 'free level without usage model says no hosted usage', false !== strpos( $P::usage_text( array() ), 'No hosted usage' ) );
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'page renders usage and fair-use column', false !== strpos( $html, 'Usage and fair use' ) && false !== strpos( $html, 'Fair use with published hosted budgets' ) );
check( 'page renders SMS and voice pass-through', false !== strpos( $html, 'SMS and voice are passed through at disclosed provider cost' ) );

// Render: default state, no consent, no secret shown.
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'page shows no consent by default', false !== strpos( $html, 'None recorded' ) );
check( 'page shows no hosted event rows by default', false !== strpos( $html, 'No hosted AI events recorded' ) );
check( 'consent boxes are unticked by default', false === strpos( $html, "checked='checked'" ) );

// Pair the site with a secret, grant one scope, log an event, then render again.
$secret = 'S3CRET-' . str_repeat( 'k', 40 );
TZFD_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-a', $secret );
TZFD_AI_Connector::grant_consent( array( $allowed[0] ) );
TZFD_AI_Connector::set_entitlements( array( 'free_ai' ) );
$GLOBALS['tz_opts'][ TZFD_AI_Connector::EVENT_OPTION ] = array( array( 'at' => time(), 'feature' => 'faq.answer', 'status' => 'ok', 'latency_ms' => 9 ) );
$html = render_page();
check( 'page shows granted scope after consent', false !== strpos( $html, 'Granted for: ' . htmlspecialchars( $allowed[0], ENT_QUOTES ) ) );
check( 'granted scope box is ticked', 1 === preg_match( '/value="' . preg_quote( htmlspecialchars( $allowed[0], ENT_QUOTES ), '/' ) . '"\s+checked=\'checked\'/', $html ) );
check( 'revoke control appears after consent', false !== strpos( $html, 'Revoke consent' ) );
check( 'event log row renders', false !== strpos( $html, 'faq.answer' ) && false !== strpos( $html, '>9<' ) );
check( 'provider secret is never rendered', false === strpos( $html, $secret ) && false === strpos( $html, 'S3CRET' ) );
check( 'endpoint is shown only as set or not set', false !== strpos( $html, 'Set' ) && false === strpos( $html, 'hosted.example.test' ) );

// Revocation clears consent for the screen as well.
TZFD_AI_Connector::revoke_consent();
$html = render_page();
check( 'after revocation the screen shows no consent', false !== strpos( $html, 'None recorded' ) && false === strpos( $html, 'Revoke consent' ) );

// Connector-side retention accepts the page's values.
check( 'connector accepts retention set by the page', $P::normalise_retention( '45' ) === 45 && TZFD_AI_Connector::set_retention_days( 45 ) && 45 === TZFD_AI_Connector::retention_days() );

// Usage and passthrough terms (#372 item 3): every usage model in the descriptor is rendered on the page.
$desc_levels = TZFD_AI_Services::descriptors()['levels'];
$html        = render_page();
check( 'usage section heading renders', false !== strpos( $html, 'Usage and passthrough terms' ) );
check( 'assistant usage model renders', false !== strpos( $html, htmlspecialchars( $desc_levels['assistant']['usage_model'], ENT_QUOTES ) ) );
check( 'agent team usage model renders SMS and voice passthrough', false !== strpos( $html, htmlspecialchars( $desc_levels['agent_team']['usage_model'], ENT_QUOTES ) ) && false !== strpos( $html, 'SMS and voice are passed through' ) );
check( 'free level shows no hosted usage model', false !== strpos( $html, 'No hosted usage model for this level.' ) );
// Agent Team panel: this standalone run does not load the gateway, so the panel must degrade, not fatal.
$html = render_page();
check( 'agent panel heading renders', false !== strpos( $html, 'Agent Team controls' ) );
check( 'agent panel says unavailable when the gateway is not loaded', false !== strpos( $html, 'Agent permissions are not available on this build.' ) );
check( 'agent panel adds no write form', false === strpos( $html, 'tzfd_agent_state' ) && false === strpos( $html, 'tzfd_agent_grant' ) );
// Connect and disconnect screen (#333): the secret field is write-only and the page shows only paired / not paired.
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'unpaired screen offers the connect hosted account form (pairing code, issue #347)', false !== strpos( $html, 'name="pairing_code"' ) && false === strpos( $html, 'name="endpoint"' ) && false === strpos( $html, 'name="secret"' ) );
check( 'unpaired screen has no disconnect control', false === strpos( $html, 'tzfd_ai_connector_disconnect' ) );
check( 'pairing code input is a text field with no value attribute and autocomplete off', 1 === preg_match( '/<input type="text" id="tzfd-ai-pairing-code" name="pairing_code"[^>]*>/', $html, $m ) && false === strpos( $m[0], 'value=' ) && false !== strpos( $m[0], 'autocomplete="off"' ) );
check( 'connect form posts to the connect action', false !== strpos( $html, 'value="tzfd_ai_connector_connect"' ) );
check( 'connect control stays disabled until hosted pairing is live', 1 === preg_match( '/<input type="text" id="tzfd-ai-pairing-code"[^>]* disabled \/>/', $html ) && 1 === preg_match( '/<button type="submit" class="button button-secondary" disabled>/', $html ) );
// #452 reconciled with #504: an endpoint alone is not enough. Without a provisioned site credential the control stays disabled.
$GLOBALS['tz_filters']['tzfd_ai_pairing_endpoint'] = function () { return 'https://pair.example.test/api/tzfd/pair'; };
$html = render_page();
check( 'endpoint without a site credential keeps the connect control disabled', 1 === preg_match( '/<input type="text" id="tzfd-ai-pairing-code"[^>]* disabled \\/>/', $html ) );
check( 'endpoint without a site credential explains the missing credential', false !== strpos( $html, 'no site credential yet' ) );
unset( $GLOBALS['tz_filters']['tzfd_ai_pairing_endpoint'] );
$html = render_page();
check( 'connect control returns to disabled when the endpoint is unset again', 1 === preg_match( '/<input type="text" id="tzfd-ai-pairing-code"[^>]* disabled \/>/', $html ) );

// #452: disconnect also removes the Central company pairing, so the site can be re-paired to another company.
$now    = time();
$nonce  = bin2hex( random_bytes( 16 ) );
$claims = array(
    'contract' => 'central-pairing/1', 'site' => 'site-a', 'company_uuid' => '11111111-1111-4111-8111-111111111111',
    'operations' => array( 'hosted.request' ), 'nonce' => $nonce, 'issued_at' => $now, 'expires_at' => $now + 600,
    'feature_endpoint' => 'https://hosted.example.test/ai',
);
$cbody  = json_encode( $claims );
$cheads = array( 'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $nonce, 'X-TZFD-Signature' => TZFD_Central_Tenant::sign( $secret, (string) $now, $nonce, $cbody ) );
$paired = TZFD_Central_Tenant::connect( $cbody, $cheads, 'site-a', $secret, $now );
check( 'central pairing is stored before disconnect', ! empty( $paired['ok'] ) && TZFD_Central_Tenant::status()['connected'] );
TZFD_AI_Connector::disconnect();
check( 'disconnect removes the central pairing and its credential', false === TZFD_Central_Tenant::status()['connected'] && 'not_paired' === TZFD_Central_Tenant::resolve( 'site-a', TZFD_Central_Tenant::OPERATION_HOSTED, $now )['reason'] );

TZFD_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-a', $secret );
$html = render_page();
check( 'paired screen replaces the connect form with disconnect', false === strpos( $html, 'name="pairing_code"' ) && false !== strpos( $html, 'value="tzfd_ai_connector_disconnect"' ) );
check( 'paired screen never renders the secret', false === strpos( $html, $secret ) && false === strpos( $html, 'S3CRET' ) );

TZFD_AI_Connector::disconnect();
$html = render_page();
check( 'after disconnect the connect form returns', false !== strpos( $html, 'name="pairing_code"' ) && false === strpos( $html, 'value="tzfd_ai_connector_disconnect"' ) );
check( 'after disconnect the secret is not stored', false === TZFD_AI_Connector::status()['secret_set'] );

$GLOBALS['tz_opts'] = array();
$_GET['tzfd_ai'] = 'connect_invalid';
$html = render_page();
check( 'invalid connection notice is shown', false !== strpos( $html, 'Connection not saved' ) );
$_GET['tzfd_ai'] = 'disconnected';
$html = render_page();
check( 'disconnect notice is shown', false !== strpos( $html, 'Hosted AI disconnected' ) );
unset( $_GET['tzfd_ai'] );

// Login step states (issue #504, local part): the connect control follows real configuration, never UI state.
$GLOBALS['tz_opts'] = array();
$_GET['tzfd_ai'] = 'connect_saved';
// The endpoint now defaults to the owner-recorded Central URL, so turn it off explicitly for this state.
$GLOBALS['tz_filters']['tzfd_ai_pairing_endpoint'] = function () { return ''; };
check( 'pairing_ready is off with no endpoint', 'off' === TZFD_AI_Services_Page::pairing_ready() );
$html = render_page();
check( 'off state: connect control is disabled and says pairing is not available', 1 === preg_match( '/<button type="submit" class="button button-secondary" disabled>/', $html ) && false !== strpos( $html, 'not available on this site yet' ) );
check( 'off state: a next-step line asks the owner to connect', false !== strpos( $html, 'Next step: connect the hosted account below.' ) );
unset( $GLOBALS['tz_filters']['tzfd_ai_pairing_endpoint'] );
unset( $_GET['tzfd_ai'] );

$GLOBALS['tz_filter_values']['tzfd_ai_pairing_endpoint'] = 'https://central.titanzero.io/api/tzfd/pair';
check( 'pairing_ready is no_secret when an endpoint is set but no credential is provisioned', 'no_secret' === TZFD_AI_Services_Page::pairing_ready() );
$html = render_page();
check( 'no_secret state: control stays disabled and says a site credential is needed', 1 === preg_match( '/<button type="submit" class="button button-secondary" disabled>/', $html ) && false !== strpos( $html, 'no site credential yet' ) );

$GLOBALS['tz_filter_values']['tzfd_central_site_secret'] = str_repeat( 'a', 64 );
check( 'pairing_ready is ready with an endpoint and a provisioned credential', 'ready' === TZFD_AI_Services_Page::pairing_ready() );
$html = render_page();
check( 'ready state: connect input and button are enabled', 1 === preg_match( '/<input type="text" id="tzfd-ai-pairing-code"[^>]* required \/>/', $html ) && 1 === preg_match( '/<button type="submit" class="button button-secondary">/', $html ) );
check( 'ready state: the secret is never rendered', false === strpos( $html, str_repeat( 'a', 64 ) ) );
check( 'ready state: no disabled-reason sentence is shown', false === strpos( $html, 'stays disabled' ) );
unset( $GLOBALS['tz_filter_values']['tzfd_ai_pairing_endpoint'], $GLOBALS['tz_filter_values']['tzfd_central_site_secret'] );

// Pairing status to notice mapping (handle_connect redirects after this mapping, so the mapping is tested directly).
check( 'paired maps to connect_saved', 'connect_saved' === TZFD_AI_Services_Page::pairing_notice( 'paired' ) );
check( 'pairing_off maps to pair_off', 'pair_off' === TZFD_AI_Services_Page::pairing_notice( 'pairing_off' ) );
check( 'busy and offline map to pair_offline', 'pair_offline' === TZFD_AI_Services_Page::pairing_notice( 'busy' ) && 'pair_offline' === TZFD_AI_Services_Page::pairing_notice( 'offline' ) );
check( 'secret_missing maps to pair_not_provisioned', 'pair_not_provisioned' === TZFD_AI_Services_Page::pairing_notice( 'secret_missing' ) );
check( 'rejected maps to pair_rejected', 'pair_rejected' === TZFD_AI_Services_Page::pairing_notice( 'rejected' ) );
check( 'invalid_response, invalid_code and unknown statuses map to connect_invalid', 'connect_invalid' === TZFD_AI_Services_Page::pairing_notice( 'invalid_response' ) && 'connect_invalid' === TZFD_AI_Services_Page::pairing_notice( 'invalid_code' ) && 'connect_invalid' === TZFD_AI_Services_Page::pairing_notice( 'something_raw' ) );

$_GET['tzfd_ai'] = 'pair_not_provisioned';
$html = render_page();
check( 'pair_not_provisioned notice is shown and says nothing was sent', false !== strpos( $html, 'does not have one. Nothing was sent.' ) );
$_GET['tzfd_ai'] = 'pair_rejected';
$html = render_page();
check( 'pair_rejected notice is shown and keeps the previous connection', false !== strpos( $html, 'did not accept this pairing code' ) );
unset( $_GET['tzfd_ai'] );

// Next-step line follows the connection, consent and plan state.
$GLOBALS['tz_opts'] = array();
TZFD_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-b', str_repeat( 'b', 64 ) );
$html = render_page();
check( 'connected without consent: next step is consent', false !== strpos( $html, 'Next step: grant hosted data consent below.' ) );
TZFD_AI_Connector::grant_consent( array( 'faq.read' ) );
$html = render_page();
check( 'consent granted and no verified plan: next step explains the free level', false !== strpos( $html, 'stays on the free level' ) );

// ---- Connector handlers: capability and nonce failures, code never echoed (#452, #457, #372) -----------
// Each handler either wp_die()s (throws 'wp_die') before any change, or redirects (throws 'redirect:<url>').
function run_handler( $fn ) {
    try {
        $fn();
        return 'returned';
    } catch ( RuntimeException $e ) {
        return $e->getMessage();
    }
}

$GLOBALS['tz_opts'] = array();
$hs_secret = 'H5ECRET-' . str_repeat( 'q', 40 );
$hs_code   = 'PAIR-CODE-7788';
TZFD_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-h', $hs_secret );
TZFD_AI_Connector::grant_consent( array( $allowed[0] ) );
$hs_calls = 0;
$GLOBALS['tz_filters']['tzfd_ai_pairing_endpoint'] = function () { return 'https://pair.example.test/api/tzfd/pair'; };
$GLOBALS['tz_filter_values']['tzfd_central_site_secret'] = str_repeat( 'b', 64 );
$GLOBALS['tz_filters']['tzfd_ai_pairing_transport'] = function ( $value, $request ) use ( &$hs_calls ) {
    $hs_calls++;
    return array( 'status_code' => 403, 'body' => '', 'headers' => array() );
};

// Capability failure: a user without tz_fd_access is stopped before any change.
$GLOBALS['tz_can'] = false;
$_POST = array( 'pairing_code' => $hs_code );
check( 'connect without capability wp_dies', 'wp_die' === run_handler( array( $P, 'handle_connect' ) ) && 0 === $hs_calls );
check( 'disconnect without capability wp_dies and keeps the connection', 'wp_die' === run_handler( array( $P, 'handle_disconnect' ) ) && TZFD_AI_Connector::status()['secret_set'] );
check( 'revoke without capability wp_dies and keeps consent', 'wp_die' === run_handler( array( $P, 'handle_revoke' ) ) && TZFD_AI_Connector::status()['consent'] );
$GLOBALS['tz_can'] = true;

// Nonce failure: a valid capability with a bad or missing nonce is stopped before any change.
$GLOBALS['tz_nonce_ok'] = false;
check( 'connect with a bad nonce wp_dies and sends nothing', 'wp_die' === run_handler( array( $P, 'handle_connect' ) ) && 0 === $hs_calls );
check( 'disconnect with a bad nonce keeps the secret and endpoint', 'wp_die' === run_handler( array( $P, 'handle_disconnect' ) ) && TZFD_AI_Connector::status()['secret_set'] && TZFD_AI_Connector::status()['endpoint_set'] );
check( 'revoke with a bad nonce keeps consent', 'wp_die' === run_handler( array( $P, 'handle_revoke' ) ) && TZFD_AI_Connector::status()['consent'] );
$_POST = array( 'scopes' => array( $allowed[0] ) );
check( 'consent save with a bad nonce wp_dies', 'wp_die' === run_handler( array( $P, 'handle_consent' ) ) );
$GLOBALS['tz_nonce_ok'] = true;
$_POST = array();

// Rejected pairing: the code is sent once, never appears in the redirect, the options or the page, and the old connection stays.
$_POST = array( 'pairing_code' => $hs_code );
$out = run_handler( array( $P, 'handle_connect' ) );
check( 'rejected pairing redirects with the pair_rejected notice', 0 === strpos( $out, 'redirect:' ) && false !== strpos( $out, 'tzfd_ai=pair_rejected' ), $out );
check( 'rejected pairing sent the code once', 1 === $hs_calls );
check( 'the pairing code is not in the redirect URL', false === strpos( $out, $hs_code ) );
check( 'the pairing code is not stored in any option', false === strpos( serialize( $GLOBALS['tz_opts'] ), $hs_code ) );
check( 'rejected pairing keeps the previous secret and consent', TZFD_AI_Connector::status()['secret_set'] && TZFD_AI_Connector::status()['consent'] );
$_GET['tzfd_ai'] = 'pair_rejected';
$html = render_page();
check( 'rendered page after a rejected pairing never shows the code', false === strpos( $html, $hs_code ) && false === strpos( $html, $hs_secret ) );
$_GET = array();
$_POST = array();

// Disconnect with a valid capability and nonce removes the connection and redirects with the notice.
$out = run_handler( array( $P, 'handle_disconnect' ) );
check( 'valid disconnect redirects with the disconnected notice', 0 === strpos( $out, 'redirect:' ) && false !== strpos( $out, 'tzfd_ai=disconnected' ), $out );
check( 'valid disconnect removes the secret, endpoint and consent', ! TZFD_AI_Connector::status()['secret_set'] && ! TZFD_AI_Connector::status()['endpoint_set'] && ! TZFD_AI_Connector::status()['consent'] );

// Status row: connection state only, never the endpoint URL or the secret.
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'status shows Not paired before connecting', false !== strpos( $html, 'Not paired' ) );
TZFD_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-h', $hs_secret );
$html = render_page();
check( 'status shows Paired after connecting, without the endpoint URL', false !== strpos( $html, 'Paired with the hosted service' ) && false === strpos( $html, 'hosted.example.test' ) && false === strpos( $html, $hs_secret ) );

echo "\n{$GLOBALS['tz_pass']} passed, {$GLOBALS['tz_fail']} failed\n";
exit( 0 === $GLOBALS['tz_fail'] ? 0 : 1 );
