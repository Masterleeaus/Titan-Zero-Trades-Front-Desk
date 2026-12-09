<?php
/**
 * Connects the guided booking core (TZFD_Guided_Booking) to the public booking form (issue #441).
 *
 * Three parts, all on the existing booking form and its submit handler:
 *  1. Panel (tzfd_the_form filter): the customer describes a service, picks it, then picks a time. Times come from
 *     the local engine (TZFD_Guided_Booking::propose) over the owner's catalogue and a complete reservation snapshot.
 *     A chosen time is written into the form as hidden fields.
 *  2. Confirmation: the first submit of a guided booking does not save. It shows the summary and a confirmation
 *     token. The customer confirms, and the token is posted back with the form.
 *  3. Submit gate (decide(), called from the booking handler before anything is saved): re-checks the service and
 *     the slot, verifies the token against the exact choice, and reads tzfd_service_id (the service finder field).
 *     Nothing is written here. The existing booking path saves the booking after a 'ready' result.
 *
 * Data sources, all company-scoped:
 *  - services: filter tzfd_guided_booking_services (owner list; IDs must match the finder's numeric service IDs
 *    when both are used together);
 *  - catalogue: the company's saved resource catalogue (TZFD_Resource_Admin::OPTION);
 *  - reservations: filter tzfd_guided_booking_reservations, a complete snapshot for the company. The default is
 *    null, which fails closed (no times offered, no booking confirmed). Main has no mapping from stored bookings
 *    to resources, so the owner or an integration must supply the snapshot.
 *
 * GPL-2.0-only.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzfd-guided-booking.php';
require_once __DIR__ . '/class-tzfd-guided-booking-runtime.php';
require_once __DIR__ . '/class-tzfd-resource-admin.php';
require_once __DIR__ . '/class-tzfd-service-finder.php';
require_once __DIR__ . '/class-tzfd-service-finder-wiring.php';
require_once __DIR__ . '/class-tzfd-scoped-store.php';

final class TZFD_Guided_Booking_Form {
    const FILTER_SERVICES     = 'tzfd_guided_booking_services';
    const FILTER_RESERVATIONS = 'tzfd_guided_booking_reservations';

    // Hidden fields written into the booking form when a time is chosen.
    const F_SERVICE  = 'tzfd_guided_service';
    const F_START    = 'tzfd_guided_start';
    const F_END      = 'tzfd_guided_end';
    const F_RESOURCE = 'tzfd_guided_resource';
    const F_TOKEN    = 'tzfd_guided_token';

    // Query parameters for the panel (the finder uses tzfd_svc_q and tzfd_service).
    const P_QUERY   = 'tzfd_gq';
    const P_SERVICE = 'tzfd_gsvc';
    const P_SLOT    = 'tzfd_gslot';

    const WINDOW_DAYS  = 7;
    const OFFER_LIMIT  = 10;
    const STEP_MINUTES = 60;

    const MSG_SERVICE     = 'Please choose a valid service, date and appointment time before saving.';
    const MSG_SLOT        = 'That appointment time is no longer available. Please choose another time.';
    const MSG_CONFIRM     = 'The confirmation no longer matches your choice. Please review it again.';
    const MSG_UNAVAILABLE = 'Times could not be checked right now. You can still call the business directly.';

    /**
     * Owner switch. Off by default: the panel is not shown and guided fields are ignored. Turn on with the option
     * tzfd_guided_booking_enabled or the filter of the same name. Nothing in this class changes the default.
     */
    public static function enabled() {
        return (bool) apply_filters( 'tzfd_guided_booking_enabled', (bool) get_option( 'tzfd_guided_booking_enabled', false ) );
    }

    public static function boot() {
        add_filter( 'tzfd_the_form', array( __CLASS__, 'filter_form' ), 25, 2 );
    }

    /* ------------------------------------------------------------------ */
    /* Pure logic (no WordPress calls; covered by standalone unit tests)  */
    /* ------------------------------------------------------------------ */

    /**
     * Submit decision for one posted booking form.
     *
     * @param array $posted          Sanitised POST values, keyed by field name.
     * @param array $services        Raw guided service list (owner filter output).
     * @param array $catalog         Raw saved resource catalogue for the company.
     * @param int   $company_id      Company the request is scoped to (0 when none).
     * @param array|null $reservations Complete reservation snapshot, or null when unavailable.
     * @param array $finder_services Visible finder catalogue (TZFD_Service_Finder_Wiring::services()).
     * @return array status: pass (not a guided or finder submission), refuse, confirm or ready.
     *               html is set for refuse and confirm. payload is set for ready.
     */
    public static function decide( $posted, $services, $catalog, $company_id, $reservations, $finder_services ) {
        $posted     = is_array( $posted ) ? $posted : array();
        $has_finder = array_key_exists( TZFD_Service_Finder_Wiring::FIELD, $posted );
        $has_guided = array_key_exists( self::F_SERVICE, $posted ) || array_key_exists( self::F_START, $posted ) || array_key_exists( self::F_TOKEN, $posted );
        if ( ! $has_finder && ! $has_guided ) {
            return array( 'status' => 'pass' );
        }

        $finder_id = 0;
        if ( $has_finder ) {
            // The finder field is read at submit. Anything not in the visible catalogue is refused.
            $finder_id = TZFD_Service_Finder::validate_selection( self::scalar( $posted[ TZFD_Service_Finder_Wiring::FIELD ] ), is_array( $finder_services ) ? $finder_services : array() );
            if ( 0 === $finder_id ) { return self::refuse( self::MSG_SERVICE ); }
        }
        if ( ! $has_guided ) {
            return array( 'status' => 'ready' );
        }

        $company_id = (int) $company_id;
        if ( $company_id < 1 ) { return self::refuse( self::MSG_UNAVAILABLE ); }
        foreach ( array( self::F_SERVICE, self::F_START, self::F_END, self::F_RESOURCE ) as $field ) {
            if ( ! isset( $posted[ $field ] ) || ! is_string( $posted[ $field ] ) || '' === $posted[ $field ] ) {
                return self::refuse( self::MSG_SERVICE );
            }
        }

        try {
            $service_list = TZFD_Guided_Booking::normalise_services( is_array( $services ) ? $services : array() );
            $catalog      = TZFD_Resource_Catalog::validate( $catalog );
        } catch ( Throwable $e ) {
            return self::refuse( self::MSG_UNAVAILABLE );
        }

        $service_id = $posted[ self::F_SERVICE ];
        $service    = null;
        foreach ( $service_list as $row ) {
            if ( $row['id'] === $service_id ) { $service = $row; break; }
        }
        if ( null === $service ) { return self::refuse( self::MSG_SERVICE ); }
        if ( $finder_id > 0 && (string) $finder_id !== $service_id ) { return self::refuse( self::MSG_SERVICE ); }

        $resource = self::resource_for_service( $catalog, $service_id );
        if ( null === $resource || $posted[ self::F_RESOURCE ] !== $resource['resource_id'] ) {
            return self::refuse( self::MSG_SERVICE );
        }

        // The slot must be exactly one service-length window, in the canonical UTC form the engine emits.
        $start = $posted[ self::F_START ];
        $end   = $posted[ self::F_END ];
        $from  = self::instant( $start );
        if ( null === $from ) { return self::refuse( self::MSG_SERVICE ); }
        $to = $from->modify( '+' . (int) $service['duration_minutes'] . ' minutes' );
        if ( $to->format( 'Y-m-d\TH:i:s\Z' ) !== $end ) { return self::refuse( self::MSG_SERVICE ); }

        try {
            $values = TZFD_Guided_Booking::normalise_fields(
                array(
                    'name'    => isset( $posted['name'] ) ? self::scalar( $posted['name'] ) : '',
                    'contact' => isset( $posted['contact'] ) ? self::scalar( $posted['contact'] ) : '',
                    'notes'   => isset( $posted['notes'] ) ? self::scalar( $posted['notes'] ) : '',
                ),
                array( 'name', 'contact' )
            );
        } catch ( InvalidArgumentException $e ) {
            return self::refuse( $e->getMessage() );
        }

        if ( null === $reservations ) { return self::refuse( self::MSG_UNAVAILABLE ); }

        $slot     = array( 'start' => $start, 'end' => $end, 'resource_ids' => array( $resource['resource_id'] ) );
        $criteria = self::criteria( $company_id, $service, $start, $end, $resource, $service['duration_minutes'] );

        $token = isset( $posted[ self::F_TOKEN ] ) && is_string( $posted[ self::F_TOKEN ] ) ? $posted[ self::F_TOKEN ] : '';
        if ( '' === $token ) {
            // Step 2: confirm. Nothing is saved yet. The slot is re-checked so the summary is never shown for a taken time.
            $offer = TZFD_Guided_Booking::propose( $catalog, $criteria, $reservations );
            if ( 'ok' !== $offer['status'] ) {
                return self::refuse( 'engine_rejected' === $offer['status'] || 'engine_unavailable' === $offer['status'] ? self::MSG_UNAVAILABLE : self::MSG_SLOT );
            }
            if ( ! self::contains_slot( $offer['slots'], $slot ) ) { return self::refuse( self::MSG_SLOT ); }
            $confirmation = TZFD_Guided_Booking::confirmation( (string) $company_id, $catalog, $resource['location_id'], $service, $slot, $values );
            return array( 'status' => 'confirm', 'html' => self::confirm_html( $posted, $confirmation ) );
        }

        // Step 3: submit. The token must match the exact choice, and the slot is checked again by the engine.
        $result = TZFD_Guided_Booking::submit( (string) $company_id, $catalog, $criteria, $reservations, $service, $slot, $values, $token );
        if ( 'ready' === $result['status'] ) {
            return array( 'status' => 'ready', 'payload' => $result['payload'] );
        }
        if ( 'slot_unavailable' === $result['status'] ) { return self::refuse( self::MSG_SLOT ); }
        if ( 'confirmation_mismatch' === $result['status'] || 'tenant_mismatch' === $result['status'] ) { return self::refuse( self::MSG_CONFIRM ); }
        return self::refuse( self::MSG_UNAVAILABLE );
    }

    /**
     * First resource (by ID) that is enabled, has a location, and lists this service explicitly.
     *
     * @return array|null Keys: resource_id, location_id.
     */
    public static function resource_for_service( $catalog, $service_id ) {
        $locations = array();
        foreach ( (array) $catalog['locations'] as $location ) {
            if ( $location['enabled'] ) { $locations[ $location['id'] ] = true; }
        }
        $resources = (array) $catalog['resources'];
        usort( $resources, function ( $a, $b ) { return strcmp( $a['id'], $b['id'] ); } );
        foreach ( $resources as $resource ) {
            if ( ! $resource['enabled'] || '' === $resource['location_id'] || ! isset( $locations[ $resource['location_id'] ] ) ) { continue; }
            if ( ! in_array( $service_id, (array) $resource['service_ids'], true ) ) { continue; }
            return array( 'resource_id' => $resource['id'], 'location_id' => $resource['location_id'] );
        }
        return null;
    }

    /** Criteria that bind the engine to one company and one service window. */
    public static function criteria( $company_id, $service, $start, $end, $resource, $duration ) {
        $company = (string) $company_id;
        return array(
            'company_id'            => $company,
            'verified_company_id'   => $company,
            'snapshot_company_id'   => $company,
            'snapshot_complete'     => true,
            'required_resource_ids' => array( $resource['resource_id'] ),
            'service_id'            => $service['id'],
            'location_id'           => $resource['location_id'],
            'start'                 => $start,
            'end'                   => $end,
            'duration_minutes'      => (int) $duration,
            'step_minutes'          => self::STEP_MINUTES,
            'limit'                 => self::OFFER_LIMIT,
        );
    }

    /** Parses a canonical UTC instant (Y-m-d\TH:i:s\Z). Returns null for anything else. */
    public static function instant( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value ) ) { return null; }
        try {
            $when = new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
        } catch ( Exception $e ) {
            return null;
        }
        return $when->format( 'Y-m-d\TH:i:s\Z' ) === $value ? $when : null;
    }

    private static function contains_slot( $slots, $slot ) {
        foreach ( (array) $slots as $candidate ) {
            if ( $candidate['start'] === $slot['start'] && $candidate['end'] === $slot['end'] ) { return true; }
        }
        return false;
    }

    private static function scalar( $value ) {
        return is_string( $value ) ? $value : '';
    }

    /** Refusal with a plain, escaped message, ready to echo from the booking handler. */
    private static function refuse( $message ) {
        return array(
            'status' => 'refuse',
            'html'   => '<p class="tzfd-guided-refused" role="alert">' . esc_html( $message ) . '</p>',
        );
    }

    /** The confirmation page: summary lines, every posted field echoed back, and the token. */
    private static function confirm_html( $posted, $confirmation ) {
        $html  = '<div class="tzfd-guided-confirm" role="status"><h2>' . esc_html__( 'Please confirm your booking', 'titan-zero-trades-front-desk' ) . '</h2><ul>';
        foreach ( (array) $confirmation['lines'] as $line ) {
            $html .= '<li>' . esc_html( $line ) . '</li>';
        }
        $html .= '</ul><form method="post" action="">';
        foreach ( $posted as $key => $value ) {
            if ( self::F_TOKEN === $key || ! is_string( $key ) || ! preg_match( '/\A[a-z0-9_\-]+\z/', $key ) || ! is_string( $value ) ) { continue; }
            $html .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" />';
        }
        $html .= '<input type="hidden" name="' . esc_attr( self::F_TOKEN ) . '" value="' . esc_attr( $confirmation['token'] ) . '" />';
        $html .= '<input type="submit" value="' . esc_attr__( 'Confirm booking', 'titan-zero-trades-front-desk' ) . '" />';
        return $html . '</form></div>';
    }

    /* ------------------------------------------------------------------ */
    /* WordPress wiring                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Submit gate, called by the booking handler before anything is saved. Returns decide()'s result with the
     * company taken from the request's tenant, never from the posted fields.
     */
    public static function gate( $posted ) {
        if ( ! self::enabled() ) {
            // Off: guided fields are ignored, so the form behaves as before. The finder field is still read.
            $posted = array_diff_key( (array) $posted, array_flip( array( self::F_SERVICE, self::F_START, self::F_END, self::F_RESOURCE, self::F_TOKEN ) ) );
        }
        $company  = (int) TZFD_Scoped_Store::company_id();
        $services = apply_filters( 'tzfd_guided_booking_services', array() );
        $snapshot = apply_filters( 'tzfd_guided_booking_reservations', null, $company );
        return self::decide(
            $posted,
            is_array( $services ) ? $services : array(),
            self::catalog( $company ),
            $company,
            is_array( $snapshot ) ? $snapshot : null,
            TZFD_Service_Finder_Wiring::services()
        );
    }

    /** The company's saved catalogue, or an empty array when none can be read (decide() then refuses). */
    private static function catalog( $company ) {
        if ( $company < 1 ) { return array(); }
        return TZFD_Scoped_Store::get( TZFD_Resource_Admin::OPTION, TZFD_Resource_Catalog::empty_catalog(), $company );
    }

    /**
     * tzfd_the_form callback. Adds the guided panel above the form and, when a time is chosen, the hidden fields
     * inside each form. The panel only offers times the engine returns.
     */
    public static function filter_form( $html, $form_id = 0 ) {
        unset( $form_id );
        if ( ! is_string( $html ) || '' === $html || ! self::enabled() ) { return $html; }

        $company   = (int) TZFD_Scoped_Store::company_id();
        $raw       = apply_filters( 'tzfd_guided_booking_services', array() );
        $services  = self::safe_services( $raw );
        $query     = self::text_param( self::P_QUERY );
        $service   = self::service_param( $services );
        $slot      = self::text_param( self::P_SLOT );
        $catalog   = null;
        $snapshot  = null;
        $offers    = null;
        if ( '' !== $service ) {
            $catalog  = self::safe_catalog( $company );
            $snapshot = apply_filters( 'tzfd_guided_booking_reservations', null, $company );
            $snapshot = is_array( $snapshot ) ? $snapshot : null;
            $offers   = self::offers( $company, $catalog, $services, $service, $snapshot );
        }
        $chosen = null !== $offers ? self::chosen_slot( $offers, $slot ) : null;
        $page   = self::page_context();

        if ( null !== $chosen ) {
            $hidden = '<input type="hidden" name="' . esc_attr( self::F_SERVICE ) . '" value="' . esc_attr( $service ) . '" />'
                . '<input type="hidden" name="' . esc_attr( self::F_START ) . '" value="' . esc_attr( $chosen['start'] ) . '" />'
                . '<input type="hidden" name="' . esc_attr( self::F_END ) . '" value="' . esc_attr( $chosen['end'] ) . '" />'
                . '<input type="hidden" name="' . esc_attr( self::F_RESOURCE ) . '" value="' . esc_attr( $chosen['resource_id'] ) . '" />';
            $html = (string) preg_replace_callback( '/<form\b[^>]*>/i', function ( $m ) use ( $hidden ) { return $m[0] . $hidden; }, $html );
        }

        return self::panel( $query, $services, $service, $offers, $chosen, $page ) . $html;
    }

    /** Panel markup. Uses only tags the booking form output allows (div, p, a, form, input, label, h2, ul, li). */
    private static function panel( $query, $services, $service, $offers, $chosen, $page ) {
        $out = '<div class="tzfd-guided" id="tzfd-guided">';
        $out .= '<form class="tzfd-guided-form" method="get" action="' . esc_url( $page['action'] ) . '">';
        foreach ( $page['query'] as $key => $value ) {
            $out .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" />';
        }
        $out .= '<label for="tzfd-gq">' . esc_html__( 'Tell us what you need', 'titan-zero-trades-front-desk' ) . '</label>';
        $out .= '<input type="search" id="tzfd-gq" name="' . esc_attr( self::P_QUERY ) . '" value="' . esc_attr( $query ) . '" autocomplete="off" />';
        $out .= '<input type="submit" value="' . esc_attr__( 'Find a time', 'titan-zero-trades-front-desk' ) . '" />';
        $out .= '</form>';

        if ( '' !== $query ) {
            $step = TZFD_Guided_Booking_Runtime::guided_step( $query, $services );
            $out .= '<p role="status">' . esc_html( $step['message'] ) . '</p>';
            if ( in_array( $step['step'], array( 'confirm_service', 'choose_service' ), true ) ) {
                foreach ( $step['service_ids'] as $id ) {
                    $out .= '<div><a href="' . esc_url( self::link( array( self::P_SERVICE => $id ) + self::service_params( $id ), $page ) ) . '">'
                        . esc_html( sprintf( /* translators: %s: service name from the owner's list */ __( 'Choose %s', 'titan-zero-trades-front-desk' ), self::name_for( $services, $id ) ) )
                        . '</a></div>';
                }
            }
        }

        if ( '' !== $service && null === $offers ) {
            $out .= '<p>' . esc_html( self::MSG_UNAVAILABLE ) . '</p>';
        } elseif ( null !== $offers ) {
            if ( 'ok' !== $offers['status'] ) {
                $out .= '<p>' . esc_html( 'no_slots' === $offers['status'] ? 'No times are free in the next seven days.' : self::MSG_UNAVAILABLE ) . '</p>';
            } else {
                $out .= '<p>' . esc_html__( 'Free times:', 'titan-zero-trades-front-desk' ) . '</p>';
                foreach ( $offers['slots'] as $offer ) {
                    $out .= '<div><a href="' . esc_url( self::link( array( self::P_SLOT => $offer['start'] ) + array( self::P_SERVICE => $service ) + self::service_params( $service ), $page ) ) . '">'
                        . esc_html( $offer['label'] ) . '</a></div>';
                }
            }
        }
        if ( null !== $chosen ) {
            $out .= '<p role="status">' . esc_html( sprintf( /* translators: %s: local date and time of the chosen appointment */ __( 'Selected: %s. Fill in your details below and press submit. You will see a confirmation before the booking is saved.', 'titan-zero-trades-front-desk' ), $chosen['label'] ) ) . '</p>';
        }
        return $out . '</div>';
    }

    /**
     * Engine offers for one service over the next seven days, with local labels. Null when the company or the
     * snapshot is unavailable, so the panel says so instead of offering times.
     */
    private static function offers( $company, $catalog, $services, $service, $snapshot ) {
        if ( $company < 1 || null === $snapshot || array() === $catalog ) { return null; }
        $row = self::service_row( $services, $service );
        if ( null === $row ) { return null; }
        $resource = self::resource_for_service( TZFD_Resource_Catalog::validate( $catalog ), $service );
        if ( null === $resource ) { return null; }
        $from     = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
        $from     = $from->setTime( (int) $from->format( 'H' ) + 1, 0, 0 );
        $to       = $from->modify( '+' . self::WINDOW_DAYS . ' days' );
        $criteria = self::criteria( $company, $row, $from->format( 'Y-m-d\TH:i:s\Z' ), $to->format( 'Y-m-d\TH:i:s\Z' ), $resource, $row['duration_minutes'] );
        $result   = TZFD_Guided_Booking::propose( TZFD_Resource_Catalog::validate( $catalog ), $criteria, $snapshot );
        if ( 'ok' === $result['status'] ) {
            $zone = self::zone_for( $catalog, $resource['location_id'] );
            foreach ( $result['slots'] as $i => $slot ) {
                $result['slots'][ $i ]['label'] = self::label( $slot['start'], $zone );
            }
        }
        return $result;
    }

    /** The offer the customer picked, if it is one the engine just returned. */
    private static function chosen_slot( $offers, $start ) {
        if ( 'ok' !== $offers['status'] || '' === $start ) { return null; }
        foreach ( $offers['slots'] as $slot ) {
            if ( $slot['start'] === $start ) {
                return array( 'start' => $slot['start'], 'end' => $slot['end'], 'resource_id' => $slot['resource_ids'][0], 'label' => $slot['label'] );
            }
        }
        return null;
    }

    private static function service_row( $services, $id ) {
        foreach ( $services as $row ) {
            if ( $row['id'] === $id ) { return $row; }
        }
        return null;
    }

    private static function name_for( $services, $id ) {
        $row = self::service_row( $services, $id );
        return null === $row ? '' : $row['name'];
    }

    /** Finder parameter too, so a numeric service also writes tzfd_service_id into the form (existing finder path). */
    private static function service_params( $id ) {
        return ctype_digit( (string) $id ) && strlen( (string) $id ) <= 18 ? array( TZFD_Service_Finder_Wiring::PARAM_SERVICE => (string) $id ) : array();
    }

    private static function label( $start, $zone ) {
        $when = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
        return $when->setTimezone( $zone )->format( 'D j M Y, H:i T' );
    }

    private static function zone_for( $catalog, $location_id ) {
        foreach ( (array) $catalog['locations'] as $location ) {
            if ( $location['id'] === $location_id ) { return new DateTimeZone( $location['timezone'] ); }
        }
        return new DateTimeZone( 'UTC' );
    }

    private static function safe_services( $raw ) {
        try {
            return TZFD_Guided_Booking::normalise_services( is_array( $raw ) ? $raw : array() );
        } catch ( InvalidArgumentException $e ) {
            return array();
        }
    }

    private static function safe_catalog( $company ) {
        try {
            return TZFD_Resource_Catalog::validate( self::catalog( $company ) );
        } catch ( Throwable $e ) {
            return array();
        }
    }

    /** A service ID from the query, accepted only when it is in the owner's list. */
    private static function service_param( $services ) {
        $raw = self::text_param( self::P_SERVICE );
        if ( '' === $raw ) { return ''; }
        foreach ( $services as $row ) {
            if ( $row['id'] === $raw ) { return $raw; }
        }
        return '';
    }

    private static function text_param( $name ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only panel state; every value is validated against the owner's data before use.
        $raw = isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
        if ( ! is_string( $raw ) ) { return ''; }
        $raw = trim( preg_replace( '/[\x00-\x1F\x7F]/', ' ', $raw ) );
        return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 1000 ) : substr( $raw, 0, 1000 );
    }

    private static function link( $params, $page ) {
        return add_query_arg( array_merge( $page['query'], $params ), $page['action'] );
    }

    private static function page_context() {
        $permalink = function_exists( 'get_permalink' ) ? get_permalink() : '';
        $permalink = is_string( $permalink ) && '' !== $permalink ? $permalink : home_url( '/' );
        $parts     = wp_parse_url( $permalink );
        $action    = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
        parse_str( $parts['query'] ?? '', $query );
        $clean = array();
        foreach ( $query as $key => $value ) {
            if ( is_string( $value ) && preg_match( '/^[A-Za-z0-9_\-]+$/', (string) $key ) ) {
                $clean[ (string) $key ] = $value;
            }
        }
        return array( 'action' => $action, 'query' => $clean );
    }
}
