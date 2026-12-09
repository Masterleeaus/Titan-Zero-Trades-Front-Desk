<?php
/**
 * WordPress runtime checks for the guided booking form wiring (issue #441): panel, confirmation, submit gate,
 * service finder field at submit, REST permission, and tenant isolation. Run under WP-CLI eval-file, from
 * run-wp-runtime.sh. Uses the real engine, the real catalogue validator and the installed plugin copy.
 * Nothing is written to a booking table and no external service is called.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$gbfr_inc = WP_PLUGIN_DIR . '/titan-zero-trades-front-desk/includes/';
require_once $gbfr_inc . 'class-tzfd-guided-booking-form.php';

$GLOBALS['gbfr_pass'] = 0;
$GLOBALS['gbfr_fail'] = 0;
function gbfr_check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['gbfr_pass']++; } else { $GLOBALS['gbfr_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

$F = 'TZFD_Guided_Booking_Form';
$company = (int) TZFD_Scoped_Store::company_id();
gbfr_check( 'company context resolves to a tenant', $company > 0, (string) $company );

// Tenant catalogue for this company: one resource that performs service 5 in Melbourne, weekdays 09:00 to 17:00.
$catalog = array(
    'schema_version' => 1,
    'locations'      => array( array( 'id' => 'mel', 'name' => 'Melbourne', 'timezone' => 'Australia/Melbourne', 'enabled' => true ) ),
    'resources'      => array( array(
        'id' => 'tech1', 'name' => 'Tech One', 'kind' => 'provider', 'location_id' => 'mel', 'capacity' => 1, 'enabled' => true,
        'service_ids' => array( '5' ),
        'weekly' => array_map( function ( $d ) { return array( 'day' => $d, 'start' => '09:00', 'end' => '17:00' ); }, array( 1, 2, 3, 4, 5 ) ),
    ) ),
);
update_option( TZFD_Scoped_Store::option_name( TZFD_Resource_Admin::OPTION, $company ), $catalog, false );

$services = array(
    array( 'id' => '5', 'name' => 'Deep Clean', 'duration_minutes' => 60 ),
    array( 'id' => '8', 'name' => 'Plumbing Repair', 'duration_minutes' => 30 ),
);
$finder = array(
    array( 'id' => 5, 'name' => 'Deep Clean', 'description' => '', 'archived' => 0 ),
    array( 'id' => 8, 'name' => 'Plumbing Repair', 'description' => '', 'archived' => 0 ),
);
$reservations = array();
add_filter( 'tzfd_guided_booking_services', function () use ( $services ) { return $services; } );
add_filter( 'tzfd_service_finder_services', function () use ( $finder ) { return $finder; } );
add_filter( 'tzfd_guided_booking_reservations', function ( $value ) use ( &$reservations ) { return $reservations; }, 10, 2 );

// 0. Default is off: no panel, and guided fields are ignored by the gate (the form behaves as before).
gbfr_check( 'guided booking is off by default', false === $F::enabled() );
$_GET = array( 'tzfd_gq' => 'deep clean' );
gbfr_check( 'off: no guided panel is added', false === strpos( apply_filters( 'tzfd_the_form', '<form method="post"></form>', 1 ), 'tzfd-guided' ) );
$_GET = array();
gbfr_check( 'off: guided fields do not gate a booking', in_array( $F::gate( array( 'tzfd_guided_service' => '5', 'tzfd_guided_token' => 'x', 'name' => 'Ana', '_pform_process' => '1' ) )['status'], array( 'pass', 'ready' ), true ) );
gbfr_check( 'off: a bad finder field is still refused', 'refuse' === $F::gate( array( 'tzfd_service_id' => '99', '_pform_process' => '1' ) )['status'] );

// Switch on for the rest of these checks (the owner switch is the option or this filter).
add_filter( 'tzfd_guided_booking_enabled', '__return_true' );

// 1. Wiring is in place on the booking form.
gbfr_check( 'panel is attached to tzfd_the_form', false !== has_filter( 'tzfd_the_form', array( $F, 'filter_form' ) ) );

// 2. Panel: a description finds the service; a chosen service lists engine times only.
$_GET = array( 'tzfd_gq' => 'I want to book a deep clean' );
$panel = apply_filters( 'tzfd_the_form', '<form method="post" action="/book/"></form>', 1 );
gbfr_check( 'panel offers the matching service', false !== strpos( $panel, 'Choose Deep Clean' ), '' );
$_GET = array( 'tzfd_gsvc' => '5' );
$panel = apply_filters( 'tzfd_the_form', '<form method="post" action="/book/"></form>', 1 );
preg_match( '/tzfd_gslot=([0-9T:\-]+Z)/', $panel, $m );
$offer = isset( $m[1] ) ? $m[1] : '';
gbfr_check( 'panel lists engine times for the service', '' !== $offer, $offer );
gbfr_check( 'service finder field is set for a numeric service', false !== strpos( $panel, 'tzfd_service=5' ) );

// 3. Choosing a listed time writes the hidden guided fields into the form.
$_GET = array( 'tzfd_gsvc' => '5', 'tzfd_gslot' => $offer );
$with_slot = apply_filters( 'tzfd_the_form', '<form method="post" action="/book/"><input name="name" /></form>', 1 );
gbfr_check( 'chosen time writes the hidden start field', false !== strpos( $with_slot, 'name="tzfd_guided_start" value="' . $offer . '"' ) );
gbfr_check( 'chosen time writes the resource field', false !== strpos( $with_slot, 'name="tzfd_guided_resource" value="tech1"' ) );
$_GET = array( 'tzfd_gsvc' => '5', 'tzfd_gslot' => '2026-10-10T22:00:00Z' );
$bogus = apply_filters( 'tzfd_the_form', '<form method="post" action="/book/"></form>', 1 );
gbfr_check( 'a time the engine did not offer is not written into the form', false === strpos( $bogus, 'tzfd_guided_start' ) );
$_GET = array();

// Posted values for the real gate: the company comes from the request, not from these fields.
$start = $offer;
$end   = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $offer ) + 3600 );
$base  = array(
    'tzfd_guided_service' => '5', 'tzfd_guided_start' => $start, 'tzfd_guided_end' => $end, 'tzfd_guided_resource' => 'tech1',
    'tzfd_service_id' => '5', 'name' => 'Ana', 'contact' => 'ana@example.com', 'notes' => '', '_pform_process' => '1',
);

// 4. Confirmation step through the real gate: no save on the first submit, then a token-bound submit is ready.
$first = $F::gate( $base );
gbfr_check( 'gate asks for confirmation on the first submit', 'confirm' === $first['status'] );
preg_match( '/name="tzfd_guided_token" value="([0-9a-f]{64})"/', $first['html'], $t );
$token = isset( $t[1] ) ? $t[1] : '';
gbfr_check( 'confirmation carries a token', '' !== $token );
gbfr_check( 'submit with the token is ready', 'ready' === $F::gate( $base + array( 'tzfd_guided_token' => $token ) )['status'] );

// 5. Negative paths on the real gate.
gbfr_check( 'tampered name after confirmation is refused', 'refuse' === $F::gate( array_merge( $base, array( 'tzfd_guided_token' => $token, 'name' => 'Bob' ) ) )['status'] );
gbfr_check( 'service finder value that is not in the catalogue is refused', 'refuse' === $F::gate( array( 'tzfd_service_id' => '99', '_pform_process' => '1' ) )['status'] );
gbfr_check( 'service finder value from a valid service passes', 'ready' === $F::gate( array( 'tzfd_service_id' => '5', '_pform_process' => '1' ) )['status'] );

$reservations = array( array( 'id' => 'r1', 'resource_id' => 'tech1', 'quantity' => 1, 'status' => 'confirmed', 'start' => $start, 'end' => $end ) );
gbfr_check( 'slot taken after confirmation is refused', 'refuse' === $F::gate( $base + array( 'tzfd_guided_token' => $token ) )['status'] );
$reservations = array();

// 6. Tenant isolation. A token minted for another company must not pass for this one.
$other_catalog = $catalog;
$other = $F::decide( $base, $services, $other_catalog, $company + 1, array(), $finder );
gbfr_check( 'a second tenant gets its own confirmation, not this tenant token', 'confirm' === $other['status'] );
preg_match( '/name="tzfd_guided_token" value="([0-9a-f]{64})"/', $other['html'], $o );
$foreign = isset( $o[1] ) ? $o[1] : '';
gbfr_check( 'foreign-tenant token is refused by this tenant gate', 'refuse' === $F::gate( $base + array( 'tzfd_guided_token' => $foreign ) )['status'] );

// 7. Fail closed without a snapshot, and for a tenant with no catalogue.
add_filter( 'tzfd_guided_booking_reservations', '__return_null', 20 );
gbfr_check( 'no reservation snapshot means no confirmation', 'refuse' === $F::gate( $base )['status'] );
remove_filter( 'tzfd_guided_booking_reservations', '__return_null', 20 );
delete_option( TZFD_Scoped_Store::option_name( TZFD_Resource_Admin::OPTION, $company ) );
gbfr_check( 'no saved catalogue means no confirmation', 'refuse' === $F::gate( $base )['status'] );
update_option( TZFD_Scoped_Store::option_name( TZFD_Resource_Admin::OPTION, $company ), $catalog, false );

// 8. Unauthorised: the guided REST routes need a valid REST nonce.
$server = rest_get_server();
$routes = array_keys( $server->get_routes() );
gbfr_check( 'guided step route is registered', in_array( '/tzfd/v1/guided-booking/step', $routes, true ) );
$anon = new WP_REST_Request( 'POST', '/tzfd/v1/guided-booking/step' );
$anon->set_body_params( array( 'text' => 'deep clean' ) );
$res = rest_do_request( $anon );
gbfr_check( 'guided step refuses a request without a nonce', in_array( $res->get_status(), array( 401, 403 ), true ), (string) $res->get_status() );
$authed = new WP_REST_Request( 'POST', '/tzfd/v1/guided-booking/step' );
$authed->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
$authed->set_header( 'Content-Type', 'application/json' );
$authed->set_body( '{"text":"I want to book a deep clean"}' );
$authed->set_body_params( array( 'text' => 'I want to book a deep clean' ) );
$res = rest_do_request( $authed );
gbfr_check( 'guided step answers with a valid nonce', 200 === $res->get_status(), (string) $res->get_status() );

echo 'Summary: ' . $GLOBALS['gbfr_pass'] . ' passed, ' . $GLOBALS['gbfr_fail'] . " failed (guided-booking-form-runtime-tests)\n";
