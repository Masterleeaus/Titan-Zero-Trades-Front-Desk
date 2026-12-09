<?php
/**
 * Per-calendar delegated access (issue #189).
 *
 * A calendar's tz_fd_user_access list names the users delegated to that one calendar. The list must open only that
 * calendar, and it must never open data on its own: the page capability tz_fd_access is required as well. A user who
 * holds the capability keeps the existing access (unchanged). A user who is listed but lacks the capability is refused,
 * for each calendar and for each booking record. A negative control shows the scenarios are not trivially true.
 *
 * WordPress and the database are stubbed. Run: php -d error_reporting=-1 tests/security/delegated-calendar-tests.php
 * (from the repository root). Not shipped in the plugin package.
 */
define( 'ABSPATH', __DIR__ . '/' );

// ---- WordPress and plugin stubs ---------------------------------------------------------------------------------
$GLOBALS['caps']    = array();   // user id => array of capabilities
$GLOBALS['current'] = 0;         // current user id
function is_admin() { return true; }
function is_user_logged_in() { return $GLOBALS['current'] > 0; }
function get_current_user_id() { return (int) $GLOBALS['current']; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['caps'][ $GLOBALS['current'] ] ?? array(), true ); }
function absint( $n ) { return abs( (int) $n ); }
function get_option( $name, $default = false ) { return $default; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
class TZFD_Local_Business { public static function id() { return 7; } }

/**
 * In-memory tz_forms and tz_bookings. The SQL is matched by its shape, which is enough for the three reads used by
 * the per-calendar checks. last_error is always empty.
 */
final class TZ_Fake_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $forms = array();     // id => array( company_id, tz_fd_user_access )
    public $bookings = array();  // id => array( company_id, formid )
    public function prepare( $sql, ...$args ) { return array( 'sql' => $sql, 'args' => $args ); }
    public function get_var( $p ) {
        $a = $p['args'];
        if ( false !== strpos( $p['sql'], 'SELECT company_id FROM' ) ) {
            $row = $this->forms[ $a[1] ] ?? null;
            return $row ? $row['company_id'] : null;
        }
        if ( false !== strpos( $p['sql'], 'SELECT tz_fd_user_access FROM' ) ) {
            $row = $this->forms[ $a[1] ] ?? null;
            return ( $row && (int) $row['company_id'] === (int) $a[2] ) ? $row['tz_fd_user_access'] : null;
        }
        return null;
    }
    public function get_row( $p ) {
        $a = $p['args'];
        if ( false !== strpos( $p['sql'], 'SELECT id, tz_fd_user_access FROM' ) ) { // [forms, id, company]
            $row = $this->forms[ $a[1] ] ?? null;
            return ( $row && (int) $row['company_id'] === (int) $a[2] ) ? (object) array( 'id' => $a[1], 'tz_fd_user_access' => $row['tz_fd_user_access'] ) : null;
        }
        if ( false !== strpos( $p['sql'], 'SELECT b.id, b.formid, f.tz_fd_user_access FROM' ) ) { // [bookings, forms, company, id, company]
            $b = $this->bookings[ $a[3] ] ?? null;
            if ( ! $b || (int) $b['company_id'] !== (int) $a[4] ) { return null; }
            $f = $this->forms[ $b['formid'] ] ?? null;
            if ( ! $f || (int) $f['company_id'] !== (int) $a[2] ) { return null; }
            return (object) array( 'id' => $a[3], 'formid' => $b['formid'], 'tz_fd_user_access' => $f['tz_fd_user_access'] );
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new TZ_Fake_Wpdb();

$base = __DIR__ . '/../../titan-zero-trades-front-desk/includes/';
require_once $base . 'class-tzfd-tables.php';
require_once $base . 'class-tzfd-scoped-store.php';
require_once $base . 'class-tzfd-access-list.php';
require_once $base . 'class-tzfd-admin-report-scope.php';
require_once $base . 'class-tzfd-admin-booking-access.php';

// ---- fixtures -----------------------------------------------------------------------------------------------------
const DELEGATE = 21;   // listed on calendar 5, no tz_fd_access (for example a subscriber)
const MANAGER  = 22;   // holds tz_fd_access, listed nowhere
const OTHER    = 23;   // no capability, listed on calendar 6 only

$GLOBALS['caps'] = array(
    DELEGATE => array(),
    MANAGER  => array( 'tz_fd_access' ),
    OTHER    => array(),
);
$list_for = function ( array $ids ) { return serialize( array_values( $ids ) ); };
$wpdb = $GLOBALS['wpdb'];
$wpdb->forms = array(
    5 => array( 'company_id' => 7, 'tz_fd_user_access' => $list_for( array( DELEGATE ) ) ),
    6 => array( 'company_id' => 7, 'tz_fd_user_access' => $list_for( array( OTHER ) ) ),
    9 => array( 'company_id' => 8, 'tz_fd_user_access' => $list_for( array( DELEGATE ) ) ), // another company
);
$wpdb->bookings = array(
    101 => array( 'company_id' => 7, 'formid' => 5 ), // on calendar 5
    102 => array( 'company_id' => 7, 'formid' => 6 ), // on calendar 6
);

// ---- harness ------------------------------------------------------------------------------------------------------
$pass = 0; $fail = 0;
function check( $name, $ok ) {
    global $pass, $fail;
    if ( $ok ) { $pass++; } else { $fail++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
}
function as_user( $id ) { $GLOBALS['current'] = $id; }

// Report scope: the calendar's list screen and export.
as_user( DELEGATE );
check( 'report scope: listed user without tz_fd_access is refused for its own calendar', false === TZFD_Admin_Report_Scope::authorized( 5 ) );
check( 'report scope: listed user is refused for a calendar it is not listed on', false === TZFD_Admin_Report_Scope::authorized( 6 ) );
check( 'report scope: listed user is refused the all-calendar view', false === TZFD_Admin_Report_Scope::authorized( 0 ) );
as_user( MANAGER );
check( 'report scope control: user with tz_fd_access keeps access to any calendar of the company', true === TZFD_Admin_Report_Scope::authorized( 5 ) && true === TZFD_Admin_Report_Scope::authorized( 6 ) );
check( 'report scope: a calendar of another company is refused even with tz_fd_access', false === TZFD_Admin_Report_Scope::authorized( 9 ) );

// Booking actions: the record-level check on bulk and single actions.
as_user( DELEGATE );
check( 'booking access: listed user without tz_fd_access cannot mark a booking on its calendar', false === TZFD_Admin_Booking_Access::authorize_request( array( 'statusmark' => 'approve', 'c0' => '101', 'cal' => '5' ), '5' ) );
check( 'booking access: listed user cannot delete on its calendar', false === TZFD_Admin_Booking_Access::authorize_request( array( 'del' => 'all', 'cal' => '5' ), '5' ) );
as_user( MANAGER );
check( 'booking access control: tz_fd_access user can mark a booking on calendar 5', true === TZFD_Admin_Booking_Access::authorize_request( array( 'statusmark' => 'approve', 'c0' => '101', 'cal' => '5' ), '5' ) );
check( 'booking access control: tz_fd_access user cannot act on a booking of another calendar named as calendar 5', false === TZFD_Admin_Booking_Access::authorize_request( array( 'statusmark' => 'approve', 'c0' => '102', 'cal' => '5' ), '5' ) );

echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
exit( $fail > 0 ? 1 : 0 );
