<?php
/**
 * Tests for issue #26 wiring: administrator-configured languages, the capability check on saving them, consent-gated
 * hosted translation and payload minimisation. Issue #402: the language list is kept per company (TZFD_Scoped_Store),
 * so tenant isolation of the language option is tested here too.
 *
 * Runs in two modes:
 * - Standalone (php tests/ai-assist/run-multilingual-wp-tests.php): WordPress stand-ins below hold options, users and filters.
 * - Inside WordPress (tests/runtime/run-wp-runtime.sh, via wp eval-file): the real option, user and filter APIs are used,
 *   and state is cleaned up at the end.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }

$GLOBALS['mt_pass'] = 0;
$GLOBALS['mt_fail'] = 0;
function mt( $name, $ok ) {
    if ( $ok ) { $GLOBALS['mt_pass']++; } else { $GLOBALS['mt_fail']++; echo 'FAIL ' . $name . "\n"; }
}

// ---- WordPress stand-ins (declared only when WordPress has not already loaded them) -------------------------------
if ( ! function_exists( '__' ) ) { function __( $text, $domain = '' ) { return $text; } }
if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); } }
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $thing ) { return $thing instanceof WP_Error; } }
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        public function __construct( $code = '', $message = '' ) { $this->code = $code; }
        public function get_error_code() { return $this->code; }
    }
}
$GLOBALS['mt_options'] = array();
$GLOBALS['mt_caps']    = array();
$GLOBALS['mt_filters'] = array();
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $name, $default = false ) {
        return array_key_exists( $name, $GLOBALS['mt_options'] ) ? $GLOBALS['mt_options'][ $name ] : $default;
    }
}
if ( ! function_exists( 'update_option' ) ) {
    function update_option( $name, $value, $autoload = null ) { $GLOBALS['mt_options'][ $name ] = $value; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
    function delete_option( $name ) { unset( $GLOBALS['mt_options'][ $name ] ); return true; }
}
if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ) { return ! empty( $GLOBALS['mt_caps'][ $capability ] ); }
}
if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $tag, $callback ) { $GLOBALS['mt_filters'][ $tag ] = $callback; }
}
if ( ! function_exists( 'remove_all_filters' ) ) {
    function remove_all_filters( $tag ) { unset( $GLOBALS['mt_filters'][ $tag ] ); }
}
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $tag, $value, ...$args ) {
        if ( ! isset( $GLOBALS['mt_filters'][ $tag ] ) ) { return $value; }
        return call_user_func( $GLOBALS['mt_filters'][ $tag ], $value, ...$args );
    }
}
if ( ! function_exists( 'do_action' ) ) { function do_action( $tag, ...$args ) { return null; } }

$inside_wp = function_exists( 'wp_set_current_user' );

// Standalone only: a company context, so the request-company code paths run. Company 1 owns the legacy site values,
// company 2 is the tenant that acts in these tests. Inside WordPress the real company is used.
if ( ! $inside_wp && ! class_exists( 'TZFD_Local_Business', false ) ) {
    class TZFD_Local_Business {
        public static function id() { return (int) $GLOBALS['mt_company']; }
        public static function default_id() { return 1; }
    }
    $GLOBALS['mt_company'] = 2;
}

/** Sets or clears an option through the API the plugin reads from. */
function mt_option( $name, $value = null ) {
    if ( null === $value ) { delete_option( $name ); } else { update_option( $name, $value ); }
}

/** Sets or clears one company's reply-language list through the scoped store (null clears it). */
function mt_locales( $company, $value = null ) {
    if ( null === $value ) { TZFD_Scoped_Store::delete( TZFD_AI_Multilingual::OPTION, $company ); } else { TZFD_Scoped_Store::update( TZFD_AI_Multilingual::OPTION, $value, $company ); }
}

/** Grants or removes the administrator capability for the next call. */
function mt_as_admin( $admin ) {
    if ( function_exists( 'wp_set_current_user' ) ) {
        $ids = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
        wp_set_current_user( $admin && ! empty( $ids ) ? (int) $ids[0] : 0 );
    } else {
        $GLOBALS['mt_caps'] = $admin ? array( 'manage_options' => true ) : array();
    }
}

$dir = dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk/includes/';
if ( ! class_exists( 'TZFD_Hosted_AI_Connector' ) ) { require_once $dir . 'class-tzfd-hosted-ai-connector.php'; }
if ( ! class_exists( 'TZFD_AI_Multilingual' ) ) { require_once $dir . 'ai-assist/class-tzfd-ai-multilingual.php'; }
if ( ! class_exists( 'TZFD_Scoped_Store' ) ) { require_once $dir . 'class-tzfd-scoped-store.php'; }

/** The request's company: standalone 2 (stand-in), inside WordPress the real company, which must be non-zero. */
$co = (int) TZFD_Scoped_Store::company_id();
mt( 'a request company is available for the tests', $co > 0 );

/** Records every payload it receives and returns the response chosen by the test. */
function mt_connector( $response ) {
    return new class( $response ) {
        public $calls = array();
        private $response;
        public function __construct( $response ) { $this->response = $response; }
        public function send( $capability, $payload ) {
            $this->calls[] = array( 'capability' => $capability, 'payload' => $payload );
            return $this->response;
        }
    };
}

function mt_set_connector( $connector ) {
    remove_all_filters( TZFD_Hosted_AI_Connector::FILTER );
    add_filter( TZFD_Hosted_AI_Connector::FILTER, function () use ( $connector ) { return $connector; } );
}

// Start from a clean state.
mt_option( TZFD_AI_Multilingual::OPTION );
mt_locales( $co );
mt_locales( 901 );
mt_locales( 902 );
mt_option( TZFD_Hosted_AI_Connector::CONSENT );
$vars = array( 'service' => 'Deep Clean', 'date' => '2026-11-20' );

// ---- Administrator-configured languages (per company) ---------------------------------------------------------------
mt_as_admin( false );
$saved = TZFD_AI_Multilingual::save_configured_locales( array( 'es-MX', 'fr' ), $co );
mt( 'non-admin cannot save languages', false === $saved && array() === TZFD_AI_Multilingual::configured_locales( $co ) );

mt_as_admin( true );
$saved = TZFD_AI_Multilingual::save_configured_locales( array( 'en_au', '<script>', 'es-MX', 'es-MX', 'fr', 'de', 'it', 'pt', 'nl' ), $co );
mt( 'admin save drops invalid, dedupes and caps at five', $saved === array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ) );
mt( 'configured_locales reads the saved list for that company', TZFD_AI_Multilingual::configured_locales( $co ) === array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ) );
mt( 'save with unchanged value still reports success', TZFD_AI_Multilingual::save_configured_locales( array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ), $co ) === array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ) );
mt( 'save with no company is refused and writes no site-wide option', false === TZFD_AI_Multilingual::save_configured_locales( array( 'fr' ), 0 ) && null === get_option( TZFD_AI_Multilingual::OPTION, null ) );

mt_locales( $co, array( '<b>', 'ar', 'not a tag!' ) );
mt( 'corrupt stored value is sanitised on read', TZFD_AI_Multilingual::configured_locales( $co ) === array( 'ar' ) );
mt_locales( $co, 'garbage' );
mt( 'non-array stored value reads as empty', TZFD_AI_Multilingual::configured_locales( $co ) === array() );
mt_as_admin( false );

// ---- Tenant isolation of the language option (issue #402) -----------------------------------------------------------
mt_as_admin( true );
TZFD_AI_Multilingual::save_configured_locales( array( 'es' ), 901 );
mt( 'tenant A list is saved for tenant A', TZFD_AI_Multilingual::configured_locales( 901 ) === array( 'es' ) );
mt( 'tenant B cannot read tenant A languages', TZFD_AI_Multilingual::configured_locales( 902 ) === array() );
TZFD_AI_Multilingual::save_configured_locales( array( 'fr' ), 902 );
mt( 'tenant B save does not change tenant A list', TZFD_AI_Multilingual::configured_locales( 901 ) === array( 'es' ) && TZFD_AI_Multilingual::configured_locales( 902 ) === array( 'fr' ) );
mt_option( TZFD_AI_Multilingual::OPTION, array( 'de' ) );
mt( 'a raw site-wide value is not read by tenant A or B', TZFD_AI_Multilingual::configured_locales( 901 ) === array( 'es' ) && TZFD_AI_Multilingual::configured_locales( 902 ) === array( 'fr' ) );
mt( 'a raw site-wide value is not read with no company', TZFD_AI_Multilingual::configured_locales( 0 ) === array() );
mt_as_admin( false );
if ( ! $inside_wp ) {
    // Standalone stand-in: company 1 is the legacy owner, so a site-wide value saved before scoping moves to it only.
    // Forget the migration marker and cache first, so this check runs the one-time copy.
    mt_option( TZFD_AI_Multilingual::OPTION );
    delete_option( 'tzfd_c1_scope_migrated' );
    delete_option( TZFD_Scoped_Store::option_name( TZFD_AI_Multilingual::OPTION, 1 ) );
    TZFD_Scoped_Store::reset_cache();
    mt_option( TZFD_AI_Multilingual::OPTION, array( 'de' ) );
    mt( 'legacy site-wide value is inherited by the default company only', TZFD_AI_Multilingual::configured_locales( 1 ) === array( 'de' ) && TZFD_AI_Multilingual::configured_locales( 2 ) === array() );
    delete_option( 'tzfd_c1_scope_migrated' );
    delete_option( TZFD_Scoped_Store::option_name( TZFD_AI_Multilingual::OPTION, 1 ) );
    TZFD_Scoped_Store::reset_cache();
}
mt_option( TZFD_AI_Multilingual::OPTION );

// ---- Fixed texts first, no hosted call -----------------------------------------------------------------------------
mt_locales( $co, array( 'en-AU', 'es' ) );
mt_option( TZFD_Hosted_AI_Connector::CONSENT, 'granted' );
$connector = mt_connector( array( 'ok' => true, 'text' => 'should not be used' ) );
mt_set_connector( $connector );
$r = TZFD_AI_Multilingual::reply_configured( 'booking_confirm_request', 'es-MX', $vars );
mt( 'fixed translation used before hosted', $r['source'] === 'fixed' && $r['text'] === 'Responda para confirmar su cita de Deep Clean el 2026-11-20.' );
mt( 'fixed translation makes no hosted call', count( $connector->calls ) === 0 );

// ---- Consent gate: hosted translation is refused without consent --------------------------------------------------
mt_locales( $co, array( 'en-AU', 'ar' ) );
mt_option( TZFD_Hosted_AI_Connector::CONSENT );
$connector = mt_connector( array( 'ok' => true, 'text' => 'مرحبا Deep Clean 2026-11-20' ) );
mt_set_connector( $connector );
$r = TZFD_AI_Multilingual::reply_configured( 'contact_human', 'ar', $vars );
mt( 'without consent no hosted call is made', count( $connector->calls ) === 0 );
mt( 'without consent English is returned with handoff', $r['action'] === 'handoff' && $r['source'] === 'english' && $r['reason'] === 'hosted_no_consent' );

// ---- With consent and a connector: accepted hosted translation, minimal payload ------------------------------------
mt_option( TZFD_Hosted_AI_Connector::CONSENT, 'granted' );
$connector = mt_connector( array( 'ok' => true, 'text' => 'يرجى الرد لتأكيد موعد Deep Clean في 2026-11-20.' ) );
mt_set_connector( $connector );
$r = TZFD_AI_Multilingual::reply_configured( 'booking_confirm_request', 'ar', $vars );
mt( 'consented hosted translation accepted and RTL', $r['source'] === 'hosted' && $r['action'] === 'use' && $r['dir'] === 'rtl' );
mt( 'hosted call goes through the single gateway capability free_ai with task translate', count( $connector->calls ) === 1 && $connector->calls[0]['capability'] === 'free_ai' && $connector->calls[0]['payload']['task'] === 'translate' );
$payload = count( $connector->calls ) ? $connector->calls[0]['payload'] : array();
mt( 'payload holds only the task, approved text and language tags', array_keys( $payload ) === array( 'task', 'text', 'from_locale', 'to_locale' ) );
mt( 'payload carries the service name and date verbatim', strpos( $payload['text'] ?? '', 'Deep Clean' ) !== false && strpos( $payload['text'] ?? '', '2026-11-20' ) !== false );
mt( 'payload has no customer contact details', strpos( json_encode( $payload ), '@' ) === false );

// ---- Hosted output that is unsafe or mistranslated is refused ------------------------------------------------------
$bad = array(
    'drops the service name' => array( 'ok' => true, 'text' => 'يرجى الرد لتأكيد موعدكم.' ),
    'contains markup'        => array( 'ok' => true, 'text' => '<b>Deep Clean</b> 2026-11-20' ),
    'not ok'                 => array( 'ok' => false, 'reason' => 'budget_exhausted' ),
    'bad shape'              => 'plain string',
);
foreach ( $bad as $label => $response ) {
    mt_set_connector( mt_connector( $response ) );
    $r = TZFD_AI_Multilingual::reply_configured( 'booking_confirm_request', 'ar', $vars );
    mt( 'hosted output refused: ' . $label, $r['source'] === 'english' && $r['action'] === 'handoff' );
}

// ---- Connector error codes are reported, never fatal -------------------------------------------------------------
mt_set_connector( new WP_Error( 'tzfd_hosted_ai_not_connected' ) );
$r = TZFD_AI_Multilingual::reply_configured( 'contact_human', 'ar', $vars );
mt( 'connector error reported as reason', $r['reason'] === 'hosted_not_connected' && $r['action'] === 'handoff' );

// ---- Invalid input never reaches the connector --------------------------------------------------------------------
$probe = mt_connector( array( 'ok' => true, 'text' => 'x' ) );
mt_set_connector( $probe );
$client = new TZFD_AI_Hosted_Gateway();
$out = $client->translate( "bad \xC3\x28 text", 'en-AU', 'ar' );
mt( 'invalid UTF-8 text refused before the connector', $out['ok'] === false && $out['reason'] === 'invalid_input' && count( $probe->calls ) === 0 );
$out = $client->translate( 'Hello', 'en-AU', '<script>' );
mt( 'invalid target tag refused before the connector', $out['ok'] === false && count( $probe->calls ) === 0 );

// ---- Leave no state behind ------------------------------------------------------------------------------------------
mt_option( TZFD_AI_Multilingual::OPTION );
mt_locales( $co );
mt_locales( 901 );
mt_locales( 902 );
mt_option( TZFD_Hosted_AI_Connector::CONSENT );
remove_all_filters( TZFD_Hosted_AI_Connector::FILTER );
if ( $inside_wp ) { wp_set_current_user( 0 ); }

echo "{$GLOBALS['mt_pass']} passed, {$GLOBALS['mt_fail']} failed\n";
exit( $GLOBALS['mt_fail'] > 0 ? 1 : 0 );
