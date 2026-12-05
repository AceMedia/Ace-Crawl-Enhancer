<?php
/** Run against a fresh disposable local WordPress site containing the exact package under test. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException( 'Explicit disposable local test setup required.' );
}
if ( ! defined( 'ACECRAWL_PATH' ) ) { throw new RuntimeException( 'Activate the packaged Crawl plugin first.' ); }
if ( ! class_exists( 'AceCrawlApiHelper' ) ) { require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-api-helper.php'; }
$requests = array();
// Replace the disposable test site's HTTP filters: every request is faked or rejected.
remove_all_filters( 'pre_http_request' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$requests ) {
    $requests[] = array( 'url' => $url, 'args' => $args );
    if ( 'www.googleapis.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) { return new WP_Error( 'test_blocked', 'Unexpected URL was blocked.' ); }
    return array( 'headers' => array(), 'body' => wp_json_encode( array( 'lighthouseResult' => array( 'categories' => array( 'performance' => array( 'score' => 1 ) ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
$options = get_option( 'acecrawl_options', array() ); if ( ! is_array( $options ) ) { $options = array(); }
$options['performance']['pagespeed_api_key'] = ''; update_option( 'acecrawl_options', $options );
$one = AceCrawlApiHelper::make_pagespeed_request( 'https://example.test/anonymous-fixture', 'mobile' );
if ( is_wp_error( $one ) || count( $requests ) !== 1 ) { throw new RuntimeException( 'Anonymous PageSpeed request failed or was not made once.' ); }
parse_str( (string) wp_parse_url( $requests[0]['url'], PHP_URL_QUERY ), $query );
if ( ( $query['url'] ?? '' ) !== 'https://example.test/anonymous-fixture' || isset( $query['key'] ) || isset( $requests[0]['args']['headers']['Authorization'] ) ) { throw new RuntimeException( 'Anonymous PageSpeed parameters were unexpected.' ); }
$options['performance']['pagespeed_api_key'] = 'synthetic-api-key'; update_option( 'acecrawl_options', $options );
$two = AceCrawlApiHelper::make_pagespeed_request( 'https://example.test/key-fixture', 'desktop' );
if ( is_wp_error( $two ) || count( $requests ) !== 2 ) { throw new RuntimeException( 'Keyed PageSpeed request failed or was not made once.' ); }
parse_str( (string) wp_parse_url( $requests[1]['url'], PHP_URL_QUERY ), $query );
if ( ( $query['url'] ?? '' ) !== 'https://example.test/key-fixture' || ( $query['key'] ?? '' ) !== 'synthetic-api-key' ) { throw new RuntimeException( 'Configured PageSpeed key was not sent as expected.' ); }
$readme = file_get_contents( ACECRAWL_PATH . 'readme.txt' );
if ( false === $readme || false === strpos( $readme, 'with a configured API key if present; otherwise the request is anonymous' ) ) { throw new RuntimeException( 'Packaged readme does not describe the two PageSpeed credential paths.' ); }
echo "PASS mocked anonymous and configured-key PageSpeed requests match packaged disclosure; no real requests.\n";
