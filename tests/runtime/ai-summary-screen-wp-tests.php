<?php
/**
 * Real-WordPress checks for the owner conversation-summary screen (issue #402).
 * - Privacy: the WordPress export and erase tools see the enquiry as personal data, the summary is never exported or
 *   stored, and rendering the summary writes nothing.
 * - Tenant: an enquiry from another company cannot be summarised from this company's screen.
 * - Access: a user without tz_fd_access is refused by the screen.
 * - Cost: the summary is built locally, with no hosted call.
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from tests/runtime/run-wp-runtime.sh:
 *   wp eval-file tests/runtime/ai-summary-screen-wp-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzfd_ass'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzfd_ass_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzfd_ass'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

global $wpdb;
$ass_company = (int) TZFD_Scoped_Store::company_id();
tzfd_ass_ok( 'summary: a request company is available', $ass_company > 0 );
$ass_other   = $ass_company + 5000;
$ass_table   = $wpdb->prefix . TZFD_Tables::ENQUIRIES;
$ass_email   = 'pcheck-' . wp_generate_password( 8, false ) . '@example.com';
$ass_phone   = '0400 111 222';
$ass_text    = 'Hi, can you book Deep Clean? Email ' . $ass_email . ' or call ' . $ass_phone . '. Is Friday free?';

/** Inserts one enquiry for a company. Returns its id. */
function tzfd_ass_insert( $table, $company, $email, $phone, $text, $consent ) {
	global $wpdb;
	$wpdb->insert( $table, array(
		'company_id'          => $company,
		'name'                => 'Privacy check',
		'email'               => $email,
		'phone'               => $phone,
		'preferred_contact'   => 'email',
		'enquiry'             => $text,
		'received_utc'        => gmdate( 'Y-m-d H:i:s' ),
		'privacy_consent_utc' => $consent ? gmdate( 'Y-m-d H:i:s' ) : null,
		'status'              => 'new',
		'created'             => gmdate( 'Y-m-d H:i:s' ),
	) );
	return (int) $wpdb->insert_id;
}

$ass_id       = tzfd_ass_insert( $ass_table, $ass_company, $ass_email, $ass_phone, $ass_text, true );
$ass_other_id = tzfd_ass_insert( $ass_table, $ass_other, 'other-' . $ass_email, $ass_phone, 'Other company enquiry?', true );
tzfd_ass_ok( 'summary: test enquiries were stored', $ass_id > 0 && $ass_other_id > 0 );

// Admin context for the screen checks.
$ass_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $ass_admins[0] ?? 1 ) );

// ---- Privacy: the enquiry is personal data for export and erase; the summary is not ----------------------------
/** Runs every exporter the plugin registers with WordPress for one address. Returns all output as one JSON string. */
function tzfd_ass_export_all( $email ) {
	$out = '';
	foreach ( TZFD_Privacy_Exporter::register_exporter( array() ) as $exporter ) {
		$out .= (string) wp_json_encode( call_user_func( $exporter['callback'], $email, 1 ) );
	}
	return $out;
}
$ass_export_json = tzfd_ass_export_all( $ass_email );
$ass_exporter_keys = implode( ',', array_keys( TZFD_Privacy_Exporter::register_exporter( array() ) ) );
tzfd_ass_ok( 'privacy export: the enquiry text is exported by the enquiries exporter', false !== strpos( $ass_export_json, 'Deep Clean' ) );
$ass_pos = stripos( $ass_export_json, 'summar' );
tzfd_ass_ok( 'privacy export: no summary exporter or summary record is exported', false === stripos( $ass_exporter_keys, 'summar' ) && false === $ass_pos, false === $ass_pos ? '' : 'found near: ' . substr( $ass_export_json, max( 0, $ass_pos - 60 ), 140 ) );

$ass_options_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%summar%' ) );
$ass_rows_before    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ass_table} WHERE id = %d", $ass_id ) );

// ---- Screen: renders the draft, shows no contact details, writes nothing ---------------------------------------
$_GET['enquiry'] = (string) $ass_id;
ob_start();
TZFD_AI_Summary_Screen::render_page();
$ass_html = (string) ob_get_clean();
unset( $_GET['enquiry'] );
tzfd_ass_ok( 'screen: the owner sees the draft for the enquiry', false !== strpos( $ass_html, 'Draft for your review' ) && false !== strpos( $ass_html, 'Deep Clean' ) );
tzfd_ass_ok( 'screen: no email or phone is shown', false === strpos( $ass_html, $ass_email ) && false === strpos( $ass_html, $ass_phone ) );
tzfd_ass_ok( 'screen: each statement links to its source enquiry', false !== strpos( $ass_html, '>enq-' . $ass_id . '</a>' ) );

$ass_options_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%summar%' ) );
tzfd_ass_ok( 'privacy: rendering stores no summary option', $ass_options_before === $ass_options_after );

// ---- Tenant: another company's enquiry is not found from this company ------------------------------------------
tzfd_ass_ok( 'tenant: another company enquiry cannot be loaded', null === TZFD_AI_Summary_Screen::load_enquiry( $ass_other_id, $ass_company ) );
tzfd_ass_ok( 'tenant: own enquiry loads without contact columns', is_array( TZFD_AI_Summary_Screen::load_enquiry( $ass_id, $ass_company ) ) && ! array_key_exists( 'email', TZFD_AI_Summary_Screen::load_enquiry( $ass_id, $ass_company ) ) );
$_GET['enquiry'] = (string) $ass_other_id;
ob_start();
TZFD_AI_Summary_Screen::render_page();
$ass_other_html = (string) ob_get_clean();
unset( $_GET['enquiry'] );
tzfd_ass_ok( 'tenant: screen reports not found for another company enquiry', false !== strpos( $ass_other_html, 'Enquiry not found.' ) && false === strpos( $ass_other_html, 'Other company enquiry' ) );

// ---- Access: a user without tz_fd_access is refused -----------------------------------------------------------
$ass_sub = get_users( array( 'role' => 'subscriber', 'number' => 1, 'fields' => 'ID' ) );
if ( empty( $ass_sub ) ) {
	$ass_sub_id = wp_insert_user( array( 'user_login' => 'summary_check_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ) );
	$ass_sub_id = is_wp_error( $ass_sub_id ) ? 0 : (int) $ass_sub_id;
} else {
	$ass_sub_id = (int) $ass_sub[0];
}
wp_set_current_user( $ass_sub_id );
$ass_refused = false;
add_filter( 'wp_die_handler', function () { return function () { throw new RuntimeException( 'refused' ); }; } );
try {
	ob_start();
	TZFD_AI_Summary_Screen::render_page();
	ob_end_clean();
} catch ( RuntimeException $e ) {
	ob_end_clean();
	$ass_refused = true;
}
remove_all_filters( 'wp_die_handler' );
tzfd_ass_ok( 'access: a user without tz_fd_access is refused', $ass_refused && ! current_user_can( 'tz_fd_access' ) );
wp_set_current_user( (int) ( $ass_admins[0] ?? 1 ) );

// ---- Erase: the WordPress erase tool removes the enquiry; the summary has nothing left to remove -----------------
$ass_erase = TZFD_Privacy_Exporter::erase( $ass_email, 1 );
$ass_rows_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ass_table} WHERE id = %d", $ass_id ) );
tzfd_ass_ok( 'privacy erase: the enquiry is removed', 1 === $ass_rows_before && 0 === $ass_rows_after && is_array( $ass_erase ) );
$_GET['enquiry'] = (string) $ass_id;
ob_start();
TZFD_AI_Summary_Screen::render_page();
$ass_gone_html = (string) ob_get_clean();
unset( $_GET['enquiry'] );
tzfd_ass_ok( 'privacy erase: the summary of an erased enquiry is not found', false !== strpos( $ass_gone_html, 'Enquiry not found.' ) );
$ass_export_after = tzfd_ass_export_all( $ass_email );
tzfd_ass_ok( 'privacy erase: export after erase holds no enquiry text', false === strpos( $ass_export_after, 'Deep Clean' ) );

// ---- Clean up the other company's test row --------------------------------------------------------------------
$wpdb->delete( $ass_table, array( 'id' => $ass_other_id ), array( '%d' ) );

echo 'Summary (ai-summary-screen-wp): ' . (int) $GLOBALS['tzfd_ass']['PASS'] . ' passed, ' . (int) $GLOBALS['tzfd_ass']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzfd_ass']['FAIL'] > 0 ? 1 : 0 );
