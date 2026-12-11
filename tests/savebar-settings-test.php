<?php
/**
 * Every settings form that posts to its own handler declares data-ace-savebar and has a JSON
 * branch, so the shared save bar saves it and the no-JavaScript redirect still works.
 */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }

$root  = dirname( __DIR__ );
$n     = 0;
function check( $label, $ok ) {
    global $n;
    if ( ! $ok ) {
        fwrite( STDERR, 'FAIL ' . $label . PHP_EOL );
        exit( 1 );
    }
    ++$n;
    echo 'PASS ' . $label . PHP_EOL;
}
function src( $path ) {
    global $root;
    $code = file_get_contents( $root . '/' . $path );
    if ( false === $code ) {
        fwrite( STDERR, 'missing ' . $path . PHP_EOL );
        exit( 1 );
    }
    return $code;
}

$forms = array(
    'White hat'        => array( 'includes/class-ace-seo-whitehat.php', 'acecrawl_whitehat_save' ),
    'Aggregate views'  => array( 'includes/class-ace-seo-aggregate-views.php', 'acecrawl_aggregate_views' ),
    'Clarity'          => array( 'includes/admin/class-ace-seo-tracking-clarity.php', 'acecrawl_tracking_clarity' ),
    'Sheets'           => array( 'includes/admin/class-ace-seo-sheets.php', 'acecrawl_sheets_settings' ),
    'Sheets schedule'  => array( 'includes/class-ace-seo-sheets-schedule.php', 'acecrawl_sheets_schedule' ),
);
foreach ( $forms as $label => $spec ) {
    list( $path, $action ) = $spec;
    $code = src( $path );
    check( $label . ' form declares the save bar', false !== strpos( $code, 'data-ace-savebar="admin-post"' ) );
    check( $label . ' form turns autosave off', false !== strpos( $code, 'data-ace-savebar-autosave="0"' ) );
    check( $label . ' handler answers save-bar posts as JSON', false !== strpos( $code, "empty( \$_POST['acecrawl_json'] )" ) || false !== strpos( $code, "empty( \$in['acecrawl_json'] )" ) );
    if ( false !== strpos( $code, "\$in['acecrawl_json']" ) ) {
        check( $label . ' allows the acecrawl_json field through the input helper', false !== strpos( $code, "'acecrawl_json' => 'bool'" ) );
    }
    check( $label . ' handler keeps the redirect fallback', false !== strpos( $code, 'wp_safe_redirect' ) );
    check( $label . ' form keeps a no-JavaScript save button', false !== strpos( $code, '<noscript>' ) );
}

// Retention is the reference this follows; it must stay declared.
$retention = src( 'includes/admin/views/retention-settings.php' );
check( 'Retention form declares the save bar', false !== strpos( $retention, 'data-ace-savebar="admin-post"' ) );

// Clarity: Disconnect sits in its own form now, so a save-bar post can never disconnect.
$clarity = src( 'includes/admin/class-ace-seo-tracking-clarity.php' );
check( 'Clarity disconnect is a hidden field in its own form', false !== strpos( $clarity, 'name="disconnect" value="1"' ) );
check( 'Clarity token form has no disconnect button', false === strpos( $clarity, 'name="disconnect" value="1">Disconnect' ) );

// Shared AI: the library stays plugin-neutral. Its connection form joins a save bar only when a host
// opts in through acemedia_ai_connection_savebar; Crawl opts in and handles the JSON post itself.
// Sign-in, disconnect, import and model forms stay plain posts with their own buttons.
$shared = src( 'includes/shared-ai/admin.php' );
check( 'Shared AI declares one save-bar form', 1 === substr_count( $shared, 'data-ace-savebar="admin-post"' ) );
check( 'Shared AI save bar is opt-in through a neutral filter', false !== strpos( $shared, "apply_filters( 'acemedia_ai_connection_savebar', false" ) );
check( 'Shared AI keeps its own Save button without a host save bar', false !== strpos( $shared, "} else { submit_button( 'Save connection settings' ); }" ) );
check( 'Shared AI names no Crawl constant or save bar flag', ! preg_match( '/ACECRAWL_|acecrawl_json|acecrawl-savebar/', $shared ) );
check( 'Shared AI import stays a plain form', false !== strpos( $shared, 'enctype="multipart/form-data"' ) );
$host = src( 'includes/admin/class-ace-seo-ai-connection-savebar.php' );
check( 'Crawl opts the AI page into its save bar', false !== strpos( $host, "add_filter( 'acemedia_ai_connection_savebar', '__return_true' )" ) );
check( 'Crawl enqueues the save bar on the AI page', false !== strpos( $host, "wp_enqueue_script( 'acecrawl-savebar' )" ) );
check( 'Crawl loads the save bar through the settings script map', false !== strpos( $host, "build/settings-scripts.asset.php" ) );
check( 'Crawl answers the AI save bar post before the admin header', false !== strpos( $host, "add_action( 'admin_init', array( __CLASS__, 'save' ) )" ) );
check( 'Crawl handler only takes the settings intent', false !== strpos( $host, "'settings' !== \$intent" ) && false !== strpos( $host, "empty( \$_POST['acecrawl_json'] )" ) );
check( 'Crawl handler checks capability and the security token', false !== strpos( $host, 'current_user_can(' ) && false !== strpos( $host, 'check_admin_referer(' ) );
$runtime = src( 'includes/plugin-runtime.php' );
check( 'Crawl registers the AI page save bar', false !== strpos( $runtime, 'AceCrawlAiConnectionSavebar::register();' ) );

// Behaviour: the aggregate views handler saves and answers JSON when asked.
require_once __DIR__ . '/names.php';
require_once __DIR__ . '/wp-stubs.php';
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', $root . '/' ); }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! defined( 'ACECRAWL_REST_NAMESPACE' ) ) { define( 'ACECRAWL_REST_NAMESPACE', 'acecrawl/v1' ); }
if ( ! defined( 'ACECRAWL_TABLE_PREFIX' ) ) { define( 'ACECRAWL_TABLE_PREFIX', 'acecrawl_' ); }
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }

$GLOBALS['options'] = array();
$GLOBALS['json']    = null;
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }
function current_user_can( $cap ) { return true; }
function check_admin_referer( $action ) { return true; }
function wp_die( $message = '' ) { throw new RuntimeException( 'wp_die: ' . $message ); }
function wp_safe_redirect( $url ) { $GLOBALS['redirect'] = $url; throw new RuntimeException( 'redirect' ); }
function wp_send_json_success( $data ) { $GLOBALS['json'] = array( 'success' => true, 'data' => $data ); throw new RuntimeException( 'json' ); }
function wp_send_json_error( $data ) { $GLOBALS['json'] = array( 'success' => false, 'data' => $data ); throw new RuntimeException( 'json' ); }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function esc_html( $text ) { return $text; }
function esc_url( $url ) { return $url; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="_wpnonce" value="x">'; }
function checked( $checked, $current = true, $echo = true ) { $out = $checked == $current ? ' checked="checked"' : ''; if ( $echo ) { echo $out; } return $out; }
function submit_button( $text = '', $type = 'primary', $name = 'submit', $echo = true ) { $out = '<button type="submit">' . $text . '</button>'; if ( $echo ) { echo $out; } return $out; }
function add_action() {}
class WP_Error {
    public $message;
    public function __construct( $code, $message ) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
class AceCrawlViewTracker {
    public static function is_bot( $ua ) { return false; }
}

require $root . '/includes/class-ace-seo-aggregate-views.php';

function run_save( $post ) {
    $GLOBALS['json'] = null;
    $GLOBALS['redirect'] = null;
    $_POST = $post;
    try {
        AceCrawlAggregateViews::save();
    } catch ( RuntimeException $e ) {
        // wp_send_json_* and the redirect both end the request here.
    }
}

run_save( array( 'acecrawl_json' => '1' ) );
check( 'Aggregate views off answers JSON', ! empty( $GLOBALS['json']['success'] ) && ! isset( $GLOBALS['redirect'] ) );
check( 'Aggregate views off stores 0', 0 === (int) ( $GLOBALS['options'][ AceCrawlAggregateViews::OPTION ] ?? 1 ) );

run_save( array() );
check( 'Aggregate views plain post still redirects', null === $GLOBALS['json'] && ! empty( $GLOBALS['redirect'] ) );

echo $n . ' checks passed' . PHP_EOL;
