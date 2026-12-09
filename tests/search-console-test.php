<?php
/** Run: php tests/search-console-test.php. Stubs WordPress and Site Kit; no network. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = '' ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function esc_url_raw( $url ) { return $url; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_transient( $key ) { return $GLOBALS['store'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['store'][ $key ] = $value; }
function wp_remote_request( $url, $args ) { $GLOBALS['sent'][] = $url; return array_shift( $GLOBALS['replies'] ); }
function wp_remote_retrieve_body( $reply ) { return json_encode( $reply['body'] ); }
function wp_remote_retrieve_response_code( $reply ) { return $reply['code']; }
class AceCrawlSiteKit {
	const SCOPE_SEARCH_CONSOLE = 'scope';
	public static function is_active() { return true; }
	public static function get_search_console_property_id() { return $GLOBALS['property']; }
	public static function get_access_token( $scopes ) { return $GLOBALS['token']; }
}
require dirname( __DIR__ ) . '/includes/admin/class-ace-seo-search-console.php';

$passed = 0;
function sc_check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } ++$GLOBALS['passed']; }
function sc_fresh() { $GLOBALS['store'] = $GLOBALS['sent'] = $GLOBALS['replies'] = array(); $GLOBALS['property'] = 'https://example.test/'; $GLOBALS['token'] = 'token'; }
$sc = 'AceCrawlSearchConsole';

sc_check( 'quota' === $sc::failure_reason( 429 ), 'HTTP 429 is a quota failure.' );
sc_check( 'quota' === $sc::failure_reason( 403, array( 'errors' => array( array( 'reason' => 'rateLimitExceeded' ) ) ) ), 'A structured rate limit on a 403 is a quota failure.' );
sc_check( 'quota' === $sc::failure_reason( 400, array( 'status' => 'RESOURCE_EXHAUSTED' ) ), 'RESOURCE_EXHAUSTED is a quota failure.' );
sc_check( 'scope_missing' === $sc::failure_reason( 401 ), 'HTTP 401 means the sign-in was not accepted.' );
sc_check( 'scope_missing' === $sc::failure_reason( 403, array( 'message' => 'Request had insufficient authentication scopes.' ) ), 'A scope refusal is named.' );
sc_check( 'url_not_in_property' === $sc::failure_reason( 403, array( 'message' => 'The inspected URL is not part of this property.' ) ), 'An address outside the property is named.' );
sc_check( 'forbidden' === $sc::failure_reason( 403, array( 'message' => 'User does not have sufficient permission for site.' ) ), 'Any other 403 is a plain refusal.' );
sc_check( 'api_error' === $sc::failure_reason( 500, array( 'message' => 'Backend error' ) ), 'A server error stays generic.' );
sc_check( 'api_error' === $sc::failure_reason( 403 ) ? false : true, 'A bare 403 is not generic.' );

sc_check( $sc::url_in_property( 'https://example.test/a/', 'https://example.test/' ), 'A prefix property holds its own pages.' );
sc_check( $sc::url_in_property( 'https://EXAMPLE.test/a/', 'https://example.test/' ), 'Host case does not matter.' );
sc_check( ! $sc::url_in_property( 'http://example.test/a/', 'https://example.test/' ), 'The scheme has to match a prefix property.' );
sc_check( ! $sc::url_in_property( 'https://example.test:8443/a/', 'https://example.test/' ), 'The port has to match a prefix property.' );
sc_check( ! $sc::url_in_property( 'https://example.test/shop/', 'https://example.test/blog/' ), 'The path has to sit under a prefix property.' );
sc_check( $sc::url_in_property( 'http://news.example.test/a', 'sc-domain:example.test' ), 'A domain property holds its subdomains on any scheme.' );
sc_check( ! $sc::url_in_property( 'https://notexample.test/a', 'sc-domain:example.test' ), 'A domain property rejects a lookalike host.' );
sc_check( ! $sc::url_in_property( '/relative', 'https://example.test/' ), 'A relative address belongs nowhere.' );

sc_fresh();
$result = $sc::inspect_url( 'https://elsewhere.test/a/' );
sc_check( 'url_not_in_property' === $sc::error_reason( $result ) && array() === $GLOBALS['sent'], 'An outside address is refused without asking Google.' );

sc_fresh();
$GLOBALS['token'] = new WP_Error( 'sitekit_refresh_failed', 'Site Kit could not refresh the sign-in.' );
$result = $sc::inspect_url( 'https://example.test/a/' );
sc_check( 'Site Kit could not refresh the sign-in.' === $result->get_error_message() && 'not_connected' === $sc::error_reason( $result ), 'A Site Kit sign-in failure keeps its own message.' );

sc_fresh();
$GLOBALS['replies'][] = array( 'code' => 200, 'body' => array( 'inspectionResult' => array( 'indexStatusResult' => array( 'verdict' => 'PASS', 'coverageState' => 'Submitted and indexed' ) ) ) );
$result = $sc::inspect_url( 'https://example.test/a/' );
$sc::inspect_url( 'https://example.test/a/' );
sc_check( 'PASS' === $result['verdict'] && 1 === count( $GLOBALS['sent'] ), 'A verdict is returned and then served from the cache.' );

sc_fresh();
$GLOBALS['replies'][] = array( 'code' => 429, 'body' => array( 'error' => array( 'message' => 'Quota exceeded', 'status' => 'RESOURCE_EXHAUSTED' ) ) );
$first  = $sc::inspect_url( 'https://example.test/a/' );
$second = $sc::inspect_url( 'https://example.test/b/' );
sc_check( 'quota' === $sc::error_reason( $first ) && 'quota' === $sc::error_reason( $second ) && 1 === count( $GLOBALS['sent'] ), 'Once the quota is spent, later checks wait without asking Google.' );
$data = $first->get_error_data();
sc_check( 'Quota exceeded' === $data['google'] && 429 === $data['status'], "Google's own message and status are kept for diagnosis." );

sc_fresh();
$GLOBALS['replies'][] = array( 'code' => 500, 'body' => array( 'error' => array( 'message' => 'Backend error' ) ) );
$result = $sc::inspect_url( 'https://example.test/a/' );
sc_check( 'Backend error' === $result->get_error_message() && array() === $GLOBALS['store'], 'An unexplained failure shows what Google said and pauses nothing.' );

echo "search-console-test: {$passed} checks passed\n";
