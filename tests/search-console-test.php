<?php
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error {
	public $code; public $message; public $data;
	function __construct( $code = '', $message = '', $data = '' ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	function get_error_message() { return $this->message; }
	function get_error_data() { return $this->data; }
}
function is_wp_error( $r ) { return $r instanceof WP_Error; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function esc_url_raw( $u ) { return $u; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function get_transient( $k ) { return $GLOBALS['cache'][ $k ] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['cache'][ $k ] = $v; }
function wp_remote_request( $url, $args ) { $GLOBALS['calls'][] = $url; return array_shift( $GLOBALS['responses'] ); }
function wp_remote_retrieve_body( $r ) { return json_encode( $r['body'] ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
class AceCrawlSiteKit {
	const SCOPE_SEARCH_CONSOLE = 'search';
	static function is_active() { return true; }
	static function get_search_console_property_id() { return $GLOBALS['property']; }
	static function get_access_token( $s ) { return $GLOBALS['token']; }
}
require dirname( __DIR__ ) . '/includes/admin/class-ace-seo-search-console.php';

$checks = 0;
function expect( $ok, $message ) { ++$GLOBALS['checks']; if ( ! $ok ) { throw new RuntimeException( $message ); } }
function reason( $e ) { return is_wp_error( $e ) && is_array( $e->data ) ? ( $e->data['reason'] ?? '' ) : ''; }
function reset_state() { $GLOBALS['cache'] = $GLOBALS['calls'] = $GLOBALS['responses'] = array(); $GLOBALS['property'] = 'https://example.com/'; $GLOBALS['token'] = 'tok'; }

expect( 'quota' === AceCrawlSearchConsole::classify_error( 429, '' ), '429 is quota.' );
expect( 'scope_missing' === AceCrawlSearchConsole::classify_error( 403, 'Request had insufficient authentication scopes.' ), '403 scope message is scope_missing.' );
expect( 'quota' === AceCrawlSearchConsole::classify_error( 403, 'x rateLimitExceeded' ), 'Structured rate limit on 403 is quota.' );
expect( 'quota' === AceCrawlSearchConsole::classify_error( 200, 'RESOURCE_EXHAUSTED' ), 'RESOURCE_EXHAUSTED is quota.' );
expect( 'scope_missing' === AceCrawlSearchConsole::classify_error( 401, '' ), '401 is scope_missing.' );
expect( 'url_not_in_property' === AceCrawlSearchConsole::classify_error( 403, 'The inspected URL is not part of this property' ), 'Foreign URL is classified.' );
expect( 'forbidden' === AceCrawlSearchConsole::classify_error( 403, 'User does not have sufficient permission' ), 'Plain 403 is forbidden.' );
expect( 'api_error' === AceCrawlSearchConsole::classify_error( 500, 'boom' ), '500 is api_error.' );

expect( AceCrawlSearchConsole::url_in_property( 'https://example.com/a/', 'https://example.com/' ), 'Prefix property matches.' );
expect( ! AceCrawlSearchConsole::url_in_property( 'https://evil.test/', 'https://example.com/' ), 'Prefix property rejects other host.' );
expect( AceCrawlSearchConsole::url_in_property( 'https://EXAMPLE.com/a/', 'https://example.com/' ), 'Host case is ignored.' );
expect( ! AceCrawlSearchConsole::url_in_property( 'http://example.com/a/', 'https://example.com/' ), 'Scheme must match.' );
expect( ! AceCrawlSearchConsole::url_in_property( 'https://example.com/other/', 'https://example.com/blog/' ), 'Path prefix must match.' );
expect( AceCrawlSearchConsole::url_in_property( 'https://blog.example.com/x', 'sc-domain:example.com' ), 'Domain property matches subdomain.' );
expect( ! AceCrawlSearchConsole::url_in_property( 'https://badexample.com/x', 'sc-domain:example.com' ), 'Domain property rejects lookalike.' );

reset_state(); $GLOBALS['token'] = new WP_Error( 'x', 'y' );
$r = AceCrawlSearchConsole::inspect_url( 'https://example.com/p/' );
expect( 'scope_missing' === reason( $r ), 'Missing token gives scope_missing.' );
expect( 0 === count( $GLOBALS['calls'] ), 'No Google call without a token.' );

reset_state();
$r = AceCrawlSearchConsole::inspect_url( 'https://other.test/p/' );
expect( 'url_not_in_property' === reason( $r ) && 0 === count( $GLOBALS['calls'] ), 'Outside URL fails before any Google call.' );

reset_state();
$GLOBALS['responses'][] = array( 'code' => 200, 'body' => array( 'inspectionResult' => array( 'indexStatusResult' => array( 'verdict' => 'PASS', 'coverageState' => 'Submitted and indexed' ) ) ) );
$r = AceCrawlSearchConsole::inspect_url( 'https://example.com/p/' );
expect( 'PASS' === $r['verdict'] && 'Submitted and indexed' === $r['coverageState'], 'Verdict is normalised.' );
AceCrawlSearchConsole::inspect_url( 'https://example.com/p/' );
expect( 1 === count( $GLOBALS['calls'] ), 'Second inspect is served from cache.' );

reset_state();
$GLOBALS['responses'][] = array( 'code' => 429, 'body' => array( 'error' => array( 'message' => 'Quota exceeded' ) ) );
$r = AceCrawlSearchConsole::inspect_url( 'https://example.com/a/' );
expect( 'quota' === reason( $r ), '429 from Google gives quota.' );
$r = AceCrawlSearchConsole::inspect_url( 'https://example.com/b/' );
expect( 'quota' === reason( $r ) && 1 === count( $GLOBALS['calls'] ), 'Quota backs off without another Google call.' );

echo "OK ($checks checks)\n";
