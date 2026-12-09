<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom table, company-scoped and bound with prepare().
/**
 * Owner-visible conversation summaries (issue #402). Admin screen behind the tz_fd_access capability.
 *
 * - Shows a non-authoritative draft for one enquiry, built by TZFD_AI_Conversation_Summary. The enquiry stays the record.
 * - Nothing is stored. Summaries are built on each view and are not saved, so there is nothing to export or erase.
 * - Minimal reads: the query selects the enquiry text, name, received time and consent time only. Email and phone are
 *   never read here. The engine also redacts contact details from the text it keeps.
 * - Company-scoped: the enquiry must belong to the request's company (TZFD_Scoped_Store::company_id()).
 * - No hosted call is made. The summary is local and deterministic.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzfd-ai-conversation-summary.php';
require_once __DIR__ . '/../class-tzfd-scoped-store.php';
require_once __DIR__ . '/../class-tzfd-tables.php';

final class TZFD_AI_Summary_Screen {
    const PAGE       = 'tzfd-ai-summaries';
    const LIST_LIMIT = 20;

    public static function register() {
        add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 15 );
    }

    public static function add_page() {
        add_submenu_page(
            'tzfd',
            __( 'Conversation summaries', 'titan-zero-trades-front-desk' ),
            __( 'Conversation summaries', 'titan-zero-trades-front-desk' ),
            TZFD_AI_Conversation_Summary::READ_CAPABILITY,
            self::PAGE,
            array( __CLASS__, 'render_page' )
        );
    }

    /** Thread for one enquiry: the customer's enquiry text as one customer message. Pure. */
    public static function thread_from_enquiry( array $row ) {
        return array(
            array(
                'id'     => 'enq-' . absint( $row['id'] ?? 0 ),
                'from'   => 'customer',
                'text'   => (string) ( $row['enquiry'] ?? '' ),
                'at_utc' => (string) ( $row['received_utc'] ?? '' ),
            ),
        );
    }

    /** Consent for the summary: the enquiry carries a recorded privacy consent time. Pure. */
    public static function consent_from_enquiry( array $row ) {
        return ! empty( $row['privacy_consent_utc'] );
    }

    /** One enquiry in one company, without contact columns. Null when it is not found. */
    public static function load_enquiry( $enquiry_id, $company_id ) {
        global $wpdb;
        $id  = absint( $enquiry_id );
        $cid = absint( $company_id );
        if ( $id < 1 || $cid < 1 ) { return null; }
        $table = $wpdb->prefix . TZFD_Tables::ENQUIRIES;
        $row   = $wpdb->get_row( $wpdb->prepare(
            'SELECT id, enquiry, received_utc, privacy_consent_utc FROM %i WHERE id = %d AND company_id = %d',
            $table, $id, $cid
        ), ARRAY_A );
        return ( is_array( $row ) && empty( $wpdb->last_error ) ) ? $row : null;
    }

    /** Recent enquiry ids for one company, newest first. Ids and dates only. */
    public static function recent_enquiries( $company_id ) {
        global $wpdb;
        $cid = absint( $company_id );
        if ( $cid < 1 ) { return array(); }
        $table = $wpdb->prefix . TZFD_Tables::ENQUIRIES;
        $rows  = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, received_utc FROM %i WHERE company_id = %d ORDER BY id DESC LIMIT %d',
            $table, $cid, self::LIST_LIMIT
        ), ARRAY_A );
        return ( is_array( $rows ) && empty( $wpdb->last_error ) ) ? $rows : array();
    }

    /**
     * Runs the engine for one enquiry row. No records are linked, so any action word in the enquiry text is flagged as
     * unsupported. Returns the engine result unchanged.
     */
    public static function summarise_enquiry( array $row ) {
        return TZFD_AI_Conversation_Summary::summarise(
            self::thread_from_enquiry( $row ),
            self::consent_from_enquiry( $row ),
            array(),
            array( TZFD_AI_Conversation_Summary::READ_CAPABILITY => true )
        );
    }

    /**
     * HTML for one engine result. Every field is escaped. Each source message id is shown as a link to the Enquiries
     * screen, so the owner can open the record the draft came from.
     */
    public static function render_result( array $result ) {
        $status = $result['status'] ?? 'forbidden';
        if ( 'summary' !== $status ) {
            $text = ( 'blocked' === $status )
                ? __( 'No summary is made: this enquiry has no recorded privacy consent.', 'titan-zero-trades-front-desk' )
                : __( 'No summary is shown.', 'titan-zero-trades-front-desk' );
            return '<p class="tzfd-ai-summary-blocked">' . esc_html( $text ) . '</p>';
        }
        $enquiries_url = admin_url( 'admin.php?page=' . TZFD_Admin_Menu::ENQUIRIES );
        $out  = '<div class="tzfd-ai-summary">';
        $out .= '<p class="description">' . esc_html__( 'Draft for your review. It is not saved, and the enquiry remains the record.', 'titan-zero-trades-front-desk' ) . '</p>';

        $out .= '<h2>' . esc_html__( 'What the customer asked', 'titan-zero-trades-front-desk' ) . '</h2>';
        if ( ! empty( $result['stated_request'] ) ) {
            $out .= '<p>' . esc_html( $result['stated_request'] ) . ' ' . self::source_link( $result['stated_request_source'], $enquiries_url ) . '</p>';
        } else {
            $out .= '<p>' . esc_html__( 'No request could be identified.', 'titan-zero-trades-front-desk' ) . '</p>';
        }

        $out .= '<h2>' . esc_html__( 'Open questions', 'titan-zero-trades-front-desk' ) . '</h2>';
        if ( empty( $result['outstanding'] ) ) {
            $out .= '<p>' . esc_html__( 'None found.', 'titan-zero-trades-front-desk' ) . '</p>';
        } else {
            $out .= '<ul>';
            foreach ( $result['outstanding'] as $question ) {
                $out .= '<li>' . esc_html( $question['text'] ) . ' ' . self::source_link( $question['source'], $enquiries_url ) . '</li>';
            }
            $out .= '</ul>';
        }

        $out .= '<h2>' . esc_html__( 'Next step', 'titan-zero-trades-front-desk' ) . '</h2>';
        $out .= '<p>' . esc_html( $result['next_step'] ) . '</p>';

        if ( ! empty( $result['uncertainty'] ) ) {
            $out .= '<h2>' . esc_html__( 'Check before acting', 'titan-zero-trades-front-desk' ) . '</h2><ul>';
            foreach ( $result['uncertainty'] as $note ) {
                $out .= '<li>' . esc_html( $note ) . '</li>';
            }
            $out .= '</ul>';
        }

        $out .= '<p class="description">' . esc_html__( 'Sources: ', 'titan-zero-trades-front-desk' ) . esc_html( implode( ', ', (array) $result['source_message_ids'] ) ) . '</p>';
        $out .= '</div>';
        return $out;
    }

    /** Link to the Enquiries screen for one message id such as enq-12. */
    private static function source_link( $message_id, $url ) {
        return '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $message_id ) . '</a>';
    }

    public static function render_page() {
        if ( ! current_user_can( TZFD_AI_Conversation_Summary::READ_CAPABILITY ) ) {
            wp_die( esc_html__( 'You are not allowed to view this page.', 'titan-zero-trades-front-desk' ), '', array( 'response' => 403 ) );
        }
        $company = TZFD_Scoped_Store::company_id();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter; no state change.
        $enquiry_id = isset( $_GET['enquiry'] ) ? absint( wp_unslash( $_GET['enquiry'] ) ) : 0;
        $back_url   = admin_url( 'admin.php?page=' . self::PAGE );

        echo '<div class="wrap tzfd-ai-summaries">';
        echo '<h1>' . esc_html__( 'Conversation summaries', 'titan-zero-trades-front-desk' ) . '</h1>';
        if ( $company < 1 ) {
            echo '<p>' . esc_html__( 'No company is selected, so there are no enquiries to summarise.', 'titan-zero-trades-front-desk' ) . '</p></div>';
            return;
        }
        if ( $enquiry_id > 0 ) {
            $row = self::load_enquiry( $enquiry_id, $company );
            echo '<p><a href="' . esc_url( $back_url ) . '">' . esc_html__( 'Back to the list', 'titan-zero-trades-front-desk' ) . '</a></p>';
            if ( null === $row ) {
                echo '<p>' . esc_html__( 'Enquiry not found.', 'titan-zero-trades-front-desk' ) . '</p>';
            } else {
                echo self::render_result( self::summarise_enquiry( $row ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_result() escapes every field.
            }
        } else {
            $list = self::recent_enquiries( $company );
            if ( empty( $list ) ) {
                echo '<p>' . esc_html__( 'No enquiries yet.', 'titan-zero-trades-front-desk' ) . '</p>';
            } else {
                echo '<p class="description">' . esc_html__( 'Choose an enquiry to see a draft summary.', 'titan-zero-trades-front-desk' ) . '</p><ul>';
                foreach ( $list as $item ) {
                    $url = add_query_arg( array( 'page' => self::PAGE, 'enquiry' => absint( $item['id'] ) ), admin_url( 'admin.php' ) );
                    echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( sprintf( /* translators: %d: enquiry number */ __( 'Enquiry %d', 'titan-zero-trades-front-desk' ), absint( $item['id'] ) ) ) . '</a> ' . esc_html( (string) $item['received_utc'] ) . '</li>';
                }
                echo '</ul>';
            }
        }
        echo '</div>';
    }
}
