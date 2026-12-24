<?php
/**
 * Standalone test: the public view-count route only accepts hits sent by a
 * page on this site, for a countable post, with a clean referrer.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ACECRAWL_REST_NAMESPACE', 'acecrawl/v1' );
define( 'ACECRAWL_TABLE_PREFIX', 'acecrawl_' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['t'] = array( 'route' => null, 'queries' => array(), 'posts' => array() );

class WP_REST_Request {
    private $params;
    public function __construct( $params ) { $this->params = $params; }
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}
class WP_REST_Response {
    public $status;
    public function __construct( $data = null, $status = 200 ) { $this->status = $status; }
    public function header() {}
}
class AceCrawlRetentionReport {
    public static function settings() { return array( 'post_types' => array( 'post' ), 'older_than_years' => 1 ); }
}
class Test_DB {
    public $prefix = 'wp_';
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function query( $query ) { $GLOBALS['t']['queries'][] = $query; return 1; }
}
$GLOBALS['wpdb'] = new Test_DB();

function add_action() {}
function add_filter() {}
function do_action() {}
function apply_filters( $hook, $value ) { return $value; }
function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return $value; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function esc_url_raw( $url, $protocols = array( 'http', 'https' ) ) {
    $scheme = strtolower( (string) parse_url( (string) $url, PHP_URL_SCHEME ) );
    return in_array( $scheme, $protocols, true ) ? (string) $url : '';
}
function home_url() { return 'https://www.example.org'; }
function site_url() { return 'https://example.org/wp'; }
function current_time() { return '2026-12-24'; }
function get_post( $id ) { return $GLOBALS['t']['posts'][ is_object( $id ) ? $id->ID : $id ] ?? null; }
function get_post_time( $format, $gmt, $post ) { return $post->time; }
function is_post_type_viewable( $type ) { return 'secret' !== $type; }
function register_rest_route( $namespace, $route, $args ) { $GLOBALS['t']['route'] = $args; }

require dirname( __DIR__ ) . '/includes/class-ace-seo-view-tracker.php';

$fail = 0;
function check( $label, $ok ) { global $fail; if ( ! $ok ) { $fail++; echo "FAIL $label\n"; } }
function hit( $params, $server ) {
    $_SERVER = $server + array( 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Firefox/140.0' );
    $GLOBALS['t']['queries'] = array();
    AceCrawlViewTracker::rest_hit( new WP_REST_Request( $params ) );
    return count( $GLOBALS['t']['queries'] );
}
function post_row( $id, $changes = array() ) {
    $GLOBALS['t']['posts'][ $id ] = (object) ( $changes + array( 'ID' => $id, 'post_status' => 'publish', 'post_type' => 'post', 'post_password' => '', 'time' => strtotime( '-3 years' ) ) );
}
post_row( 5 );
post_row( 6, array( 'post_password' => 'letmein' ) );
post_row( 7, array( 'post_status' => 'draft' ) );
post_row( 8, array( 'post_type' => 'secret' ) );

AceCrawlViewTracker::register_routes();
$route = $GLOBALS['t']['route'];
check( 'route is not open to every request', '__return_true' !== $route['permission_callback'] && is_callable( $route['permission_callback'] ) );
check( 'post ID is validated against its schema', 1 === $route['args']['p']['minimum'] && 'rest_validate_request_arg' === $route['args']['p']['validate_callback'] && 'rest_sanitize_request_arg' === $route['args']['p']['sanitize_callback'] );
check( 'referrer is validated and sanitised', 'rest_validate_request_arg' === $route['args']['r']['validate_callback'] && is_callable( $route['args']['r']['sanitize_callback'] ) );

$allowed = static function ( $server ) { $_SERVER = $server; return AceCrawlViewTracker::hit_allowed(); };
check( 'same-site origin allowed', true === $allowed( array( 'HTTP_ORIGIN' => 'https://www.example.org' ) ) );
check( 'origin without www allowed', true === $allowed( array( 'HTTP_ORIGIN' => 'https://example.org' ) ) );
check( 'same-site referer allowed when origin is absent', true === $allowed( array( 'HTTP_REFERER' => 'https://www.example.org/a-post/' ) ) );
check( 'other site refused', false === $allowed( array( 'HTTP_ORIGIN' => 'https://evil.example' ) ) );
check( 'lookalike host refused', false === $allowed( array( 'HTTP_ORIGIN' => 'https://example.org.evil.example' ) ) );
check( 'other-site origin beats a same-site referer', false === $allowed( array( 'HTTP_ORIGIN' => 'https://evil.example', 'HTTP_REFERER' => 'https://example.org/' ) ) );
check( 'no origin or referer refused', false === $allowed( array() ) );
check( 'null origin with nothing else refused', false === $allowed( array( 'HTTP_ORIGIN' => 'null' ) ) );
check( 'null origin from a same-origin page allowed (no-referrer policy)', true === $allowed( array( 'HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'same-origin' ) ) );
check( 'no origin from a same-origin page allowed', true === $allowed( array( 'HTTP_SEC_FETCH_SITE' => 'same-origin' ) ) );
check( 'cross-site fetch with a null origin refused', false === $allowed( array( 'HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'cross-site' ) ) );
check( 'same-origin page on another of the site\'s domains allowed', true === $allowed( array( 'HTTP_ORIGIN' => 'https://alias.example', 'HTTP_SEC_FETCH_SITE' => 'same-origin' ) ) );
check( 'named foreign origin refused when only same-site', false === $allowed( array( 'HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'same-site' ) ) );
check( 'named foreign origin refused when cross-site', false === $allowed( array( 'HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site' ) ) );

check( 'clean referrer kept', 'https://www.google.com/search?q=a' === AceCrawlViewTracker::clean_referrer( 'https://www.google.com/search?q=a' ) );
check( 'android app referrer kept', 'android-app://com.google.android.gm' === AceCrawlViewTracker::clean_referrer( 'android-app://com.google.android.gm' ) );
check( 'script referrer dropped', '' === AceCrawlViewTracker::clean_referrer( 'javascript:alert(1)' ) );
check( 'oversized referrer dropped', '' === AceCrawlViewTracker::clean_referrer( 'https://a.example/' . str_repeat( 'a', 2100 ) ) );
check( 'list referrer dropped', '' === AceCrawlViewTracker::clean_referrer( array( 'https://a.example/' ) ) );

check( 'search referrer classified', array( 'search', 'google.com' ) === AceCrawlViewTracker::classify_referrer( 'https://www.google.com/' ) );
check( 'malformed host filed as direct', array( 'direct', '' ) === AceCrawlViewTracker::classify_referrer( 'https://bad host"><x/' ) );
check( 'android app host kept', 'com.google.android.gm' === AceCrawlViewTracker::classify_referrer( 'android-app://com.google.android.gm' )[1] );

check( 'countable post recorded twice (views and referrer)', 2 === hit( array( 'p' => 5, 'r' => 'https://www.google.com/' ), array() ) );
check( 'password-protected post not counted', 0 === hit( array( 'p' => 6 ), array() ) );
check( 'draft not counted', 0 === hit( array( 'p' => 7 ), array() ) );
check( 'post type with no public page not counted', 0 === hit( array( 'p' => 8 ), array() ) );
check( 'unknown post not counted', 0 === hit( array( 'p' => 999 ), array() ) );
check( 'bot user agent not counted', 0 === hit( array( 'p' => 5 ), array( 'HTTP_USER_AGENT' => 'curl/8.5' ) ) );

echo $fail ? "FAILED $fail\n" : "PASS view hit route: 31 checks\n";
exit( $fail ? 1 : 0 );
