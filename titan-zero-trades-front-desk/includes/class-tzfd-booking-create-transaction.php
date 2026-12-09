<?php
/**
 * Atomic creation of a Front Desk booking and its final stored payload.
 * No post-save actions are invoked by this component.
 * GPL-2.0-only.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzfd-recurring-series.php';

final class TZFD_Booking_Create_Transaction {
    /**
     * Result is success, failed or unknown. An unknown COMMIT acknowledgement
     * is not proof of a rollback and MUST NOT invite an automatic retry.
     */
    public static function create( $db, $company_id, array $initial_row, array $params, $intake_mode ) {
        if ( ! is_object( $db ) || ! method_exists( $db, 'query' ) || ! method_exists( $db, 'insert' ) ||
             ! isset( $db->prefix ) || ! is_string( $db->prefix ) ||
             ! is_int( $company_id ) || $company_id < 1 ||
             ! class_exists( 'TZFD_Tables' ) || ! class_exists( 'TZFD_Final_Booking_Write' ) ||
             ! class_exists( 'TZFD_Transaction_Storage' ) ) {
            return array( 'status' => 'failed', 'id' => 0 );
        }
        $table = $db->prefix . TZFD_Tables::BOOKINGS;
        if ( ! TZFD_Transaction_Storage::require_innodb( array( $table ), $db ) ) {
            return array( 'status' => 'failed', 'id' => 0 );
        }
        $started = false;
        $commit_attempted = false;
        try {
            $started = false !== $db->query( 'START TRANSACTION' ) && empty( $db->last_error );
            if ( ! $started ) { return array( 'status' => 'failed', 'id' => 0 ); }
            $initial_row['company_id'] = $company_id;
            if ( false === $db->insert( $table, $initial_row ) || empty( $db->insert_id ) || ! empty( $db->last_error ) ) {
                return array( 'status' => 'failed', 'id' => 0 );
            }
            $id = (int) $db->insert_id;
            if ( $id < 1 ) { return array( 'status' => 'failed', 'id' => 0 ); }
            $params['itemnumber'] = $id;
            if ( TZFD_Intake_Mode::MODE_REQUEST === $intake_mode ) {
                $params = TZFD_Intake_Mode::request_payload( $params );
            }
            if ( ! TZFD_Final_Booking_Write::persist( $db, $id, $company_id, serialize( $params ) ) ) {
                return array( 'status' => 'failed', 'id' => 0 );
            }
            // The acknowledgement can be lost even if the database committed.
            $commit_attempted = true;
            $committed = $db->query( 'COMMIT' );
            if ( false === $committed || ! empty( $db->last_error ) ) {
                return array( 'status' => 'unknown', 'id' => $id );
            }
            return array( 'status' => 'success', 'id' => $id, 'params' => $params );
        } catch ( Throwable $exception ) {
            return array( 'status' => $commit_attempted ? 'unknown' : 'failed', 'id' => 0 );
        } finally {
            if ( $started && ! $commit_attempted ) {
                try { $db->query( 'ROLLBACK' ); } catch ( Throwable $ignored ) { /* Preserve original failure. */ }
            }
        }
    }

    /**
     * Writes every occurrence of one recurring series in a single transaction (issue #363, T3). All or nothing: a
     * refused occurrence, a failed write or a failed read-back rolls every occurrence back.
     *
     * @param array         $jobs        One entry per occurrence: array( 'initial_row' => array, 'params' => array ).
     *                                   1 to TZFD_Recurring_Series::MAX_OCCURRENCES entries.
     * @param callable|null $is_free     Optional. Called with each job inside the transaction before its insert.
     *                                   Returning false refuses the whole series (for example, a clash with a booking).
     * @return array status (success, failed or unknown), ids (int[]), params (one payload per id, on success).
     *               An unknown COMMIT acknowledgement is not proof of a rollback and MUST NOT invite a retry.
     */
    public static function create_series( $db, $company_id, array $jobs, $intake_mode, $is_free = null ) {
        $refused = array( 'status' => 'failed', 'ids' => array() );
        if ( ! is_object( $db ) || ! method_exists( $db, 'query' ) || ! method_exists( $db, 'insert' ) ||
             ! isset( $db->prefix ) || ! is_string( $db->prefix ) ||
             ! is_int( $company_id ) || $company_id < 1 ||
             empty( $jobs ) || count( $jobs ) > TZFD_Recurring_Series::MAX_OCCURRENCES || array_values( $jobs ) !== $jobs ||
             ( null !== $is_free && ! is_callable( $is_free ) ) ||
             ! class_exists( 'TZFD_Tables' ) || ! class_exists( 'TZFD_Final_Booking_Write' ) ||
             ! class_exists( 'TZFD_Transaction_Storage' ) || ! class_exists( 'TZFD_Recurring_Series' ) ) {
            return $refused;
        }
        $table = $db->prefix . TZFD_Tables::BOOKINGS;
        if ( ! TZFD_Transaction_Storage::require_innodb( array( $table ), $db ) ) {
            return $refused;
        }
        $started          = false;
        $commit_attempted = false;
        $ids              = array();
        $payloads         = array();
        try {
            $started = false !== $db->query( 'START TRANSACTION' ) && empty( $db->last_error );
            if ( ! $started ) { return $refused; }
            foreach ( $jobs as $job ) {
                if ( ! is_array( $job ) || ! isset( $job['initial_row'], $job['params'] ) || ! is_array( $job['initial_row'] ) || ! is_array( $job['params'] ) ) {
                    return $refused;
                }
                if ( null !== $is_free && true !== call_user_func( $is_free, $job ) ) { return $refused; }
                $row               = $job['initial_row'];
                $row['company_id'] = $company_id;
                if ( false === $db->insert( $table, $row ) || empty( $db->insert_id ) || ! empty( $db->last_error ) ) {
                    return $refused;
                }
                $id = (int) $db->insert_id;
                if ( $id < 1 ) { return $refused; }
                $params                 = $job['params'];
                $params['itemnumber']   = $id;
                if ( TZFD_Intake_Mode::MODE_REQUEST === $intake_mode ) {
                    $params = TZFD_Intake_Mode::request_payload( $params );
                }
                if ( ! TZFD_Final_Booking_Write::persist( $db, $id, $company_id, serialize( $params ) ) ) {
                    return $refused;
                }
                $ids[]      = $id;
                $payloads[] = $params;
            }
            $commit_attempted = true;
            $committed        = $db->query( 'COMMIT' );
            if ( false === $committed || ! empty( $db->last_error ) ) {
                return array( 'status' => 'unknown', 'ids' => $ids );
            }
            return array( 'status' => 'success', 'ids' => $ids, 'params' => $payloads );
        } catch ( Throwable $exception ) {
            return array( 'status' => $commit_attempted ? 'unknown' : 'failed', 'ids' => $commit_attempted ? $ids : array() );
        } finally {
            if ( $started && ! $commit_attempted ) {
                try { $db->query( 'ROLLBACK' ); } catch ( Throwable $ignored ) { /* Preserve original failure. */ }
            }
        }
    }
}
