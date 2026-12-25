<?php
/**
 * Standalone test: the daily PageSpeed check runs without an admin request,
 * skips failed tests and alerts only on real low scores.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ACECRAWL_META_PREFIX', '_acecrawl_' );

class WP_Error {
    public $code;
    public function __construct( $code = '', $message = '', $data = '' ) { $this->code = $code; }
}
class AceCrawlApiHelper {
    public static $enabled = true;
    public static $scores  = array();
    public static function is_performance_monitoring_enabled() { return self::$enabled; }
    public static function make_pagespeed_request( $url, $strategy ) {
        if ( ! isset( self::$scores[ $url ] ) ) { return new WP_Error( 'failed', 'Request failed' ); }
        return array( 'lighthouseResult' => array( 'categories' => array( 'performance' => array( 'score' => self::$scores[ $url ] ) ) ) );
    }
}

$GLOBALS['t'] = array( 'options' => array(), 'mail' => array(), 'cron' => 0, 'cleared' => 0, 'ajax' => 0 );
function add_action() {}
function add_filter() {}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function home_url( $path = '' ) { return 'https://example.org' . $path; }
function get_permalink( $id ) { return 7 === (int) $id ? 'https://example.org/' : 'https://example.org/post-' . (int) $id . '/'; }
function get_posts() { return array( 11, 12 ); }
function current_time() { return '2026-12-24 10:00:00'; }
function get_bloginfo() { return 'Test'; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_option( $name, $fallback = false ) { return $GLOBALS['t']['options'][ $name ] ?? $fallback; }
function update_option( $name, $value ) { $GLOBALS['t']['options'][ $name ] = $value; return true; }
function wp_mail( $to, $subject, $message ) { $GLOBALS['t']['mail'][] = $message; return true; }
function wp_next_scheduled() { return $GLOBALS['t']['cron'] ? 1 : false; }
function wp_schedule_event() { $GLOBALS['t']['cron'] = 1; }
function wp_clear_scheduled_hook() { $GLOBALS['t']['cron'] = 0; $GLOBALS['t']['cleared']++; }
function check_ajax_referer() { $GLOBALS['t']['ajax']++; throw new RuntimeException( 'The scheduled check asked for an admin request.' ); }
function current_user_can() { return false; }
function wp_die() { throw new RuntimeException( 'wp_die' ); }
function wp_send_json_success() { throw new RuntimeException( 'The scheduled check tried to send a response.' ); }
function get_post_meta() { return $GLOBALS['t']['meta'] ?? ''; }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }

require dirname( __DIR__ ) . '/includes/admin/class-ace-seo-pagespeed.php';

$fail = 0;
function check( $label, $ok ) { global $fail; if ( ! $ok ) { $fail++; echo "FAIL $label\n"; } }

$GLOBALS['t']['options'] = array(
    'page_on_front'    => 7,
    'admin_email'      => 'admin@example.org',
    'acecrawl_options' => array( 'performance' => array( 'pagespeed_alerts' => 1 ) ),
);
AceCrawlApiHelper::$scores = array( 'https://example.org/' => 0.91, 'https://example.org/post-11/' => 0.32 );

$monitor = new AceCrawlPageSpeed();
check( 'monitoring scheduled when enabled', 1 === $GLOBALS['t']['cron'] );

$monitor->scheduled_performance_check();
$stored = $GLOBALS['t']['options']['acecrawl_performance_monitoring'] ?? null;
check( 'no admin request needed', 0 === $GLOBALS['t']['ajax'] );
check( 'results stored', is_array( $stored ) && 2 === count( $stored ) );
check( 'home page tested once', is_array( $stored ) && 1 === count( array_keys( array_column( $stored, 'url' ), 'https://example.org/', true ) ) );
check( 'scores read', is_array( $stored ) && array( 91, 32 ) === array_column( $stored, 'mobile_score' ) );
check( 'failed test not stored', is_array( $stored ) && ! in_array( 'https://example.org/post-12/', array_column( $stored, 'url' ), true ) );
check( 'one alert, for the low score only', 1 === count( $GLOBALS['t']['mail'] ) && false !== strpos( $GLOBALS['t']['mail'][0], 'post-11' ) );

// Every test failing keeps the earlier results and sends nothing.
AceCrawlApiHelper::$scores = array();
$GLOBALS['t']['mail']      = array();
$monitor->scheduled_performance_check();
check( 'earlier results kept when all tests fail', $stored === $GLOBALS['t']['options']['acecrawl_performance_monitoring'] );
check( 'no alert for failed tests', array() === $GLOBALS['t']['mail'] );

// A stored report holding a failed test prints a dash, not a fatal error.
$GLOBALS['t']['meta'] = array( 'mobile' => new WP_Error( 'failed' ), 'desktop' => array() );
ob_start();
$monitor->populate_performance_column( 'acecrawl_performance_score', 5 );
$cell = ob_get_clean();
check( 'failed stored report prints a dash', false !== strpos( $cell, '—' ) && false === strpos( $cell, '%' ) );

// Turning monitoring off removes the schedule.
AceCrawlApiHelper::$enabled = false;
new AceCrawlPageSpeed();
check( 'schedule cleared when disabled', 0 === $GLOBALS['t']['cron'] && 1 === $GLOBALS['t']['cleared'] );
$GLOBALS['t']['mail'] = array();
$monitor->scheduled_performance_check();
check( 'disabled check does nothing', array() === $GLOBALS['t']['mail'] );

echo $fail ? "FAILED $fail\n" : "PASS pagespeed cron: 12 checks\n";
exit( $fail ? 1 : 0 );
