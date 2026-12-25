<?php
/** Regression: PageSpeed test endpoints must use the server-derived post URL, not the client URL. Fixes #83. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/names.php';
require_once __DIR__ . '/wp-stubs.php';

class DeniedRequest extends Exception {}
class WP_Error {
    public $code;
    public $data;
    public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return 'error'; }
    public function get_error_data() { return is_array( $this->data ) ? $this->data : array(); }
}
class WP_REST_Request {
    private $params;
    public function __construct( $params ) { $this->params = $params; }
    public function get_json_params() { return $this->params; }
}

$GLOBALS['can_edit'] = true;
function add_action() {}
function add_filter() {}
function check_ajax_referer() { return true; }
function current_user_can( $capability, $id = null ) {
    if ( 'edit_posts' === $capability ) { return true; }
    if ( 'edit_post' === $capability ) { return $GLOBALS['can_edit'] && 42 === (int) $id; }
    return false;
}
function get_permalink( $post_id ) { return 42 === (int) $post_id ? 'https://example.test/hello/' : false; }
function wp_send_json_error( $data, $code = null ) { throw new DeniedRequest( is_string( $data ) ? $data : 'json-error', $code ?: 500 ); }
function wp_send_json_success( $data ) { throw new DeniedRequest( 'json-success', 200 ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $data ) { return $data; }
function home_url() { return 'https://example.test'; }
function get_option( $key, $default = false ) { return $default; }
function wp_next_scheduled( $hook ) { return 0; }
function wp_schedule_event() { return true; }
function __return_true() { return true; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }

require dirname( __DIR__ ) . '/includes/admin/class-ace-seo-pagespeed.php';

$pagespeed = ( new ReflectionClass( 'AceCrawlPageSpeed' ) )->newInstanceWithoutConstructor();

$checks = 0;
function check_ps( $condition, $message ) {
    global $checks;
    ++$checks;
    if ( ! $condition ) { throw new RuntimeException( $message ); }
    echo "PASS $message\n";
}

// AJAX source check: the handler must require post_id, check edit_post, and derive the URL server-side.
$source = file_get_contents( dirname( __DIR__ ) . '/includes/admin/class-ace-seo-pagespeed.php' );
check_ps( false !== strpos( $source, "wp_send_json_error( array( 'message' => 'Post ID is required' ), 400 )" ), 'AJAX requires post_id' );
check_ps( false !== strpos( $source, "'missing_post_id'" ), 'REST requires post_id' );
check_ps( 3 === substr_count( $source, '$url = get_permalink( $post_id );' ), 'Both test endpoints (and the report) derive the URL from get_permalink' );

// Behavioural: missing post_id and wrong edit rights are rejected before any test runs.
$_POST = array( 'url' => 'https://example.com/', 'strategy' => 'mobile' );
$GLOBALS['can_edit'] = true;
try { $pagespeed->test_page_performance(); check_ps( false, 'AJAX without post_id is rejected' ); }
catch ( DeniedRequest $e ) { check_ps( 400 === $e->getCode(), 'AJAX without post_id is rejected (400)' ); }

$_POST = array( 'url' => 'https://example.com/', 'strategy' => 'mobile', 'post_id' => '999' );
$GLOBALS['can_edit'] = false;
try { $pagespeed->test_page_performance(); check_ps( false, 'AJAX without edit_post is rejected' ); }
catch ( DeniedRequest $e ) { check_ps( 403 === $e->getCode(), 'AJAX without edit_post is rejected (403)' ); }
$GLOBALS['can_edit'] = true;

$result = $pagespeed->rest_test_performance( new WP_REST_Request( array( 'url' => 'https://example.com/' ) ) );
check_ps( $result instanceof WP_Error && 'missing_post_id' === $result->get_error_code(), 'REST without post_id is rejected' );

$result = $pagespeed->rest_test_performance( new WP_REST_Request( array( 'url' => 'https://example.com/', 'post_id' => 999 ) ) );
check_ps( $result instanceof WP_Error && 'cannot_edit_post' === $result->get_error_code(), 'REST without edit_post is rejected' );

echo "PASS $checks pagespeed URL checks\n";
