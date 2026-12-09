<?php
/**
 * Static checks that a refused capability check answers 403, not 500 (issue #187).
 *
 * WordPress wp_die( $message, $title, $args ) reads the status from $args['response'] and falls back to 500.
 * A call written as wp_die( $message, 403 ) passes 403 as the TITLE, so the refusal is sent as HTTP 500.
 * This test fails if any plugin file refuses a capability check with a bare status argument, and it checks that
 * each capability refusal names its 403 in the args array. A negative control proves the scanner catches the bad form.
 *
 * Run: php -d error_reporting=-1 tests/security/refusal-status-tests.php   (from the repository root)
 * Not shipped in the plugin package.
 */

$root = dirname( __DIR__, 2 ) . '/titan-zero-trades-front-desk';

/** Lines of a wp_die( ... ); statement that starts at $start. Stops at the first line that ends with ';'. */
function refusal_statement( array $lines, $start ) {
    $stmt = '';
    for ( $i = $start; $i < min( count( $lines ), $start + 8 ); $i++ ) {
        $stmt .= $lines[ $i ] . "\n";
        if ( false !== strpos( $lines[ $i ], ';' ) ) { break; }
    }
    return $stmt;
}

/** Returns "file:line" for each wp_die() whose second argument is a bare status code. */
function bare_status_calls( string $source, string $label ) {
    $hits = array();
    $lines = explode( "\n", $source );
    foreach ( $lines as $n => $line ) {
        if ( false === strpos( $line, 'wp_die(' ) ) { continue; }
        $stmt = refusal_statement( $lines, $n );
        if ( preg_match( '/wp_die\s*\(.*?\)\s*,\s*[0-9]{3}\s*\)\s*;/s', $stmt ) ) { $hits[] = $label . ':' . ( $n + 1 ); }
    }
    return $hits;
}

/** Returns "file:line" for each capability refusal (`! current_user_can(...)`) whose wp_die() lacks a 403 in its args. */
function capability_refusals_without_403( string $source, string $label ) {
    $bad = array();
    $lines = explode( "\n", $source );
    foreach ( $lines as $n => $line ) {
        if ( ! preg_match( '/!\s*current_user_can\s*\(/', $line ) && ! preg_match( '/!\s*\(?\s*current_user_can\s*\(/', $line ) ) { continue; }
        for ( $j = $n; $j < min( count( $lines ), $n + 3 ); $j++ ) {
            if ( false === strpos( $lines[ $j ], 'wp_die(' ) ) { continue; }
            $stmt = refusal_statement( $lines, $j );
            if ( ! preg_match( "/'response'\\s*=>\\s*403/", $stmt ) ) { $bad[] = $label . ':' . ( $j + 1 ); }
            break;
        }
    }
    return $bad;
}

// ---- negative control: the scanner must flag the old form and must pass the fixed form -----------------------
$old = "if ( ! current_user_can( 'tz_fd_access' ) ) {\n    wp_die( esc_html__( 'You are not allowed.', 'x' ), 403 );\n}\n";
$new = "if ( ! current_user_can( 'tz_fd_access' ) ) {\n    wp_die( esc_html__( 'You are not allowed.', 'x' ), '', array( 'response' => 403 ) );\n}\n";
$ctl_bare = bare_status_calls( $old, 'control-old' );
$ctl_cap  = capability_refusals_without_403( $old, 'control-old' );
$ctl_ok   = capability_refusals_without_403( $new, 'control-new' );

$pass = 0; $fail = 0;
function check( $name, $ok ) {
    global $pass, $fail;
    if ( $ok ) { $pass++; } else { $fail++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
}
check( 'control: scanner flags wp_die( msg, 403 ) as a bare status', 1 === count( $ctl_bare ) );
check( 'control: scanner flags a capability refusal without args 403', 1 === count( $ctl_cap ) );
check( 'control: scanner passes a capability refusal with args array 403', array() === $ctl_ok );

// ---- the plugin itself ------------------------------------------------------------------------------------------
$bare = array();
$cap  = array();
$files = 0;
$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $iterator as $file ) {
    if ( 'php' !== $file->getExtension() ) { continue; }
    $path = $file->getPathname();
    $source = file_get_contents( $path );
    if ( false === $source ) { continue; }
    $files++;
    $rel = substr( $path, strlen( $root ) + 1 );
    $bare = array_merge( $bare, bare_status_calls( $source, $rel ) );
    $cap  = array_merge( $cap, capability_refusals_without_403( $source, $rel ) );
}
check( 'plugin: scanned a non-trivial number of PHP files (' . $files . ')', $files > 100 );
check( 'plugin: no wp_die() passes a bare status code (' . count( $bare ) . ' found: ' . implode( ', ', $bare ) . ')', array() === $bare );
check( 'plugin: every capability refusal answers 403 in its args (' . count( $cap ) . ' found: ' . implode( ', ', $cap ) . ')', array() === $cap );

echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
exit( $fail > 0 ? 1 : 0 );
