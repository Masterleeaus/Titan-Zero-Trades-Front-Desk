<?php
/**
 * Unit checks for the guided booking form gate (TZFD_Guided_Booking_Form::decide, issue #441).
 * Covers the happy path (confirm, then submit), invalid slots, tampered and forged tokens, taken slots,
 * cross-tenant tokens, unavailable snapshots, and the service finder field read at submit.
 * Pure PHP, no WordPress needed. Not shipped in the plugin package.
 * Run: php -d error_reporting=-1 tests/unit/guided-booking-form-test.php   (exit 0 when every check passes)
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
}
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_attr__( $s, $d = '' ) { return esc_attr( $s ); }
function __( $s, $d = '' ) { return $s; }

$includes = getenv( 'TZFD_INCLUDES' ) ? getenv( 'TZFD_INCLUDES' ) : dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk/includes';
require_once $includes . '/class-tzfd-guided-booking-form.php';

$GLOBALS['gbfo_pass'] = 0;
$GLOBALS['gbfo_fail'] = 0;
function gbfo_check( $label, $ok ) {
    if ( $ok ) { $GLOBALS['gbfo_pass']++; return; }
    $GLOBALS['gbfo_fail']++;
    echo "FAIL: $label\n";
}

$F = 'TZFD_Guided_Booking_Form';

// Fixtures. Service 5 is Deep Clean (60 min) on resource tech1 in Melbourne, weekdays 09:00 to 17:00.
$guided_services = array(
    array( 'id' => '5', 'name' => 'Deep Clean', 'duration_minutes' => 60 ),
    array( 'id' => '8', 'name' => 'Plumbing Repair', 'duration_minutes' => 30 ),
);
$finder_services = array(
    array( 'id' => 5, 'name' => 'Deep Clean', 'description' => '', 'archived' => 0 ),
    array( 'id' => 8, 'name' => 'Plumbing Repair', 'description' => '', 'archived' => 0 ),
);
$catalog = array(
    'schema_version' => 1,
    'locations'      => array( array( 'id' => 'mel', 'name' => 'Melbourne', 'timezone' => 'Australia/Melbourne', 'enabled' => true ) ),
    'resources'      => array( array(
        'id' => 'tech1', 'name' => 'Tech One', 'kind' => 'provider', 'location_id' => 'mel', 'capacity' => 1, 'enabled' => true,
        'service_ids' => array( '5' ),
        'weekly' => array(
            array( 'day' => 1, 'start' => '09:00', 'end' => '17:00' ),
            array( 'day' => 2, 'start' => '09:00', 'end' => '17:00' ),
            array( 'day' => 3, 'start' => '09:00', 'end' => '17:00' ),
            array( 'day' => 4, 'start' => '09:00', 'end' => '17:00' ),
            array( 'day' => 5, 'start' => '09:00', 'end' => '17:00' ),
        ),
    ) ),
);

// Monday 2026-10-05 09:00 AEDT is 2026-10-04T22:00:00Z. Deep Clean runs one hour.
$START = '2026-10-04T22:00:00Z';
$END   = '2026-10-04T23:00:00Z';
$NONE  = array();

function gbfo_posted( $overrides = array() ) {
    $base = array(
        'tzfd_guided_service'  => '5',
        'tzfd_guided_start'    => '2026-10-04T22:00:00Z',
        'tzfd_guided_end'      => '2026-10-04T23:00:00Z',
        'tzfd_guided_resource' => 'tech1',
        'tzfd_service_id'      => '5',
        'name'                 => 'Ana',
        'contact'              => 'ana@example.com',
        'notes'                => '',
        '_pform_process'       => '1',
    );
    foreach ( $overrides as $key => $value ) {
        if ( null === $value ) { unset( $base[ $key ] ); } else { $base[ $key ] = $value; }
    }
    return $base;
}

function gbfo_decide( $posted, $company = 7, $reservations = array(), $services = null, $catalog_in = null ) {
    global $F, $guided_services, $finder_services, $catalog;
    return $F::decide( $posted, $services ?? $guided_services, $catalog_in ?? $catalog, $company, $reservations, $finder_services );
}

function gbfo_token( $html ) {
    return preg_match( '/name="tzfd_guided_token" value="([0-9a-f]{64})"/', (string) $html, $m ) ? $m[1] : '';
}

// 1. Not a booking submission: nothing guided and no finder field. The normal path continues untouched.
gbfo_check( 'plain form submit passes through', 'pass' === gbfo_decide( array( 'name' => 'Ana', '_pform_process' => '1' ) )['status'] );

// 2. Finder field read at submit (tzfd_service_id). A valid catalogue ID passes, an unknown one is refused.
gbfo_check( 'finder-only valid service continues', 'ready' === gbfo_decide( array( 'tzfd_service_id' => '5', '_pform_process' => '1' ) )['status'] );
$bad = gbfo_decide( array( 'tzfd_service_id' => '99', '_pform_process' => '1' ) );
gbfo_check( 'finder service not in catalogue is refused', 'refuse' === $bad['status'] && false !== strpos( $bad['html'], 'Please choose a valid service' ) );
gbfo_check( 'finder array input is refused', 'refuse' === gbfo_decide( array( 'tzfd_service_id' => array( '5' ) ) )['status'] );

// 3. Happy path, step 2: first submit shows the confirmation and does NOT save.
$posted  = gbfo_posted();
$confirm = gbfo_decide( $posted );
gbfo_check( 'first guided submit asks for confirmation, does not save', 'confirm' === $confirm['status'] );
$token = gbfo_token( $confirm['html'] ?? '' );
gbfo_check( 'confirmation carries a 64-character token', 64 === strlen( $token ) );
gbfo_check( 'confirmation shows service, local time and name', false !== strpos( $confirm['html'], 'Deep Clean' ) && false !== strpos( $confirm['html'], 'Mon 5 Oct 2026, 09:00 to 10:00 AEDT' ) && false !== strpos( $confirm['html'], 'Ana' ) );

// 4. Happy path, step 3: submit with the token saves through the existing path (status ready).
$ready = gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $token ) ) );
gbfo_check( 'submit with matching token is ready', 'ready' === $ready['status'] && isset( $ready['payload'] ) );

// 5. Escaping: customer text is echoed in the confirmation, never raw.
$xss = gbfo_decide( gbfo_posted( array( 'name' => '<script>alert(1)</script>' ) ) );
gbfo_check( 'confirmation escapes the customer name', 'confirm' === $xss['status'] && false === strpos( $xss['html'], '<script>' ) && false !== strpos( $xss['html'], '&lt;script&gt;' ) );

// 6. Negative: tampered fields after confirmation. Changing the name, slot or service invalidates the token.
gbfo_check( 'tampered name after confirmation is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $token, 'name' => 'Bob' ) ) )['status'] );
gbfo_check( 'tampered slot after confirmation is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $token, 'tzfd_guided_start' => '2026-10-05T22:00:00Z', 'tzfd_guided_end' => '2026-10-05T23:00:00Z' ) ) )['status'] );

// 7. Negative: a forged token. The token was an unkeyed SHA-256 of the payload before this change, so a
//    client could compute it. A hash without the site key must be refused.
$payload = array(
    'company_id' => '7', 'service_id' => '5', 'start' => $START, 'end' => $END, 'resources' => array( 'tech1' ),
    'name' => 'Ana', 'contact' => 'ana@example.com', 'notes' => '',
);
$forged = hash( 'sha256', json_encode( $payload ) );
gbfo_check( 'unkeyed hash of the choice is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $forged ) ) )['status'] );
gbfo_check( 'random token is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => str_repeat( 'a', 64 ) ) ) )['status'] );

// 8. Negative: slot taken between confirmation and submit (engine re-check).
$taken = array( array( 'id' => 'r1', 'resource_id' => 'tech1', 'quantity' => 1, 'status' => 'confirmed', 'start' => $START, 'end' => $END ) );
$r = gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $token ) ), 7, $taken );
gbfo_check( 'slot taken after confirmation is refused with a slot message', 'refuse' === $r['status'] && false !== strpos( $r['html'], 'no longer available' ) );
$r = gbfo_decide( gbfo_posted(), 7, $taken );
gbfo_check( 'slot taken before confirmation is never offered', 'refuse' === $r['status'] && false !== strpos( $r['html'], 'no longer available' ) );

// 9. Negative: reservation snapshot unavailable (null) fails closed. Nothing is confirmed or saved.
gbfo_check( 'unavailable snapshot does not confirm', 'refuse' === gbfo_decide( gbfo_posted(), 7, null )['status'] );
gbfo_check( 'unavailable snapshot does not save with a token', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $token ) ), 7, null )['status'] );

// 10. Invalid slots.
gbfo_check( 'end not one service length after start is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_end' => '2026-10-04T23:30:00Z' ) ) )['status'] );
gbfo_check( 'non-canonical start is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_start' => '2026-10-04 22:00:00' ) ) )['status'] );
gbfo_check( 'impossible date is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_start' => '2026-02-31T22:00:00Z', 'tzfd_guided_end' => '2026-02-31T23:00:00Z' ) ) )['status'] );
$sunday = gbfo_decide( gbfo_posted( array( 'tzfd_guided_start' => '2026-10-10T22:00:00Z', 'tzfd_guided_end' => '2026-10-10T23:00:00Z' ) ) );
gbfo_check( 'time outside working hours is refused at confirmation', 'refuse' === $sunday['status'] && false !== strpos( $sunday['html'], 'no longer available' ) );
gbfo_check( 'missing start field is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_start' => null ) ) )['status'] );

// 11. Service and resource checks.
gbfo_check( 'unknown guided service is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_service' => '77', 'tzfd_service_id' => null ) ) )['status'] );
gbfo_check( 'guided service differing from the finder field is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_service_id' => '8' ) ) )['status'] );
gbfo_check( 'resource not matching the service is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'tzfd_guided_resource' => 'tech9' ) ) )['status'] );
gbfo_check( 'guided submit with no company is refused', 'refuse' === gbfo_decide( gbfo_posted(), 0 )['status'] );

// 12. Invalid customer details.
gbfo_check( 'empty name is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'name' => '' ) ) )['status'] );
gbfo_check( 'bad contact is refused', 'refuse' === gbfo_decide( gbfo_posted( array( 'contact' => 'not-a-contact' ) ) )['status'] );

// 13. Cross-tenant. A token issued for company 7 must not work for company 8, and a company 8 request cannot use
//     company 7's catalogue (the company is taken from the request's tenant by gate(), so here we check the token).
$cross = gbfo_decide( gbfo_posted( array( 'tzfd_guided_token' => $token ) ), 8 );
gbfo_check( 'token from another company is refused', 'refuse' === $cross['status'] && false !== strpos( $cross['html'], 'no longer matches' ) );
$cross_confirm = gbfo_decide( gbfo_posted(), 8 );
gbfo_check( 'company 8 gets its own confirmation, not company 7 data', 'confirm' === $cross_confirm['status'] && gbfo_token( $cross_confirm['html'] ) !== $token );

// 14. Catalogue for another tenant is not used: an unreadable catalogue fails closed.
gbfo_check( 'invalid catalogue fails closed', 'refuse' === gbfo_decide( gbfo_posted(), 7, array(), null, array( 'schema_version' => 99 ) )['status'] );

echo "Summary: {$GLOBALS['gbfo_pass']} passed, {$GLOBALS['gbfo_fail']} failed (guided-booking-form-test)\n";
exit( 0 === $GLOBALS['gbfo_fail'] ? 0 : 1 );
