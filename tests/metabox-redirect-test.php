<?php
/** Regression: the generic metabox save must not write redirect_to (managed only, manage_options). Fixes #82. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/names.php';
require_once __DIR__ . '/wp-stubs.php';

$GLOBALS['meta'] = array();
$GLOBALS['can_manage'] = false;

function add_action() {}
function add_filter() {}
function get_taxonomies() { return array(); }
function get_post_types() { return array( 'post' ); }
function wp_verify_nonce( $nonce, $action ) { return 'good' === $nonce && 'acecrawl_save_meta' === $action; }
function current_user_can( $capability, $id = null ) {
    if ( 'manage_options' === $capability ) { return $GLOBALS['can_manage']; }
    return 'edit_post' === $capability; // the authoring user can edit the post
}
function update_post_meta( $post_id, $key, $value ) { $GLOBALS['meta'][ $key ] = $value; return true; }
function delete_post_meta( $post_id, $key ) { unset( $GLOBALS['meta'][ $key ] ); return true; }
function set_transient() { return true; }
function get_current_user_id() { return 7; }
function esc_url_raw( $value ) { return trim( (string) $value ); }
function get_post_meta( $post_id, $key = '', $single = false ) { return $GLOBALS['meta'][ $key ] ?? ''; }
function __return_empty_array() { return array(); }
function is_wp_error( $value ) { return false; }

class AceCrawlEnhancer {
    public static function get_meta_fields() {
        return array(
            'general' => array(
                'title' => array( 'type' => 'text' ),
            ),
            'advanced' => array(
                'redirect_to' => array( 'type' => 'text' ),
                'canonical' => array( 'type' => 'url' ),
            ),
        );
    }
}
class AceCrawlRedirects {
    public static $saves = 0;
    public static function save( $post_id, $input ) { self::$saves++; return true; }
}
class AceCrawlInput {
    public static function clean( $value, $type = 'text' ) { return $value; }
}

require dirname( __DIR__ ) . '/includes/admin/class-ace-seo-metabox.php';

$checks = 0;
function check_meta( $condition, $message ) {
    global $checks;
    ++$checks;
    if ( ! $condition ) { throw new RuntimeException( $message ); }
    echo "PASS $message\n";
}

$metabox = ( new ReflectionClass( 'AceCrawlMetabox' ) )->newInstanceWithoutConstructor();

// Crafted request from an edit_post-only user: no acecrawl_redirect_present marker.
$_POST = array(
    'acecrawl_meta_nonce' => 'good',
    'yoast_wpseo_redirect_to' => 'https://example.com/landed',
    'yoast_wpseo_title' => 'Hello',
);
$GLOBALS['meta'] = array();
$GLOBALS['can_manage'] = false;
AceCrawlRedirects::$saves = 0;
$metabox->save_meta_fields( 42 );
check_meta( ! isset( $GLOBALS['meta'][ ACECRAWL_META_PREFIX . 'redirect_to' ] ), 'Crafted redirect_to is not saved for edit_post-only user' );
check_meta( ( $GLOBALS['meta'][ ACECRAWL_META_PREFIX . 'title' ] ?? '' ) === 'Hello', 'Other SEO fields still save normally' );
check_meta( 0 === AceCrawlRedirects::$saves, 'Managed redirect save not called without manage_options or marker' );

// Same crafted value with the marker present but still no manage_options.
$_POST['acecrawl_redirect_present'] = '1';
$_POST['yoast_wpseo_redirect_to'] = 'gone';
$GLOBALS['meta'] = array();
$metabox->save_meta_fields( 42 );
check_meta( ! isset( $GLOBALS['meta'][ ACECRAWL_META_PREFIX . 'redirect_to' ] ), 'Marker alone does not save redirect_to without manage_options' );

// Managed path still works for administrators.
$GLOBALS['can_manage'] = true;
$_POST = array(
    'acecrawl_meta_nonce' => 'good',
    'acecrawl_redirect_present' => '1',
    'yoast_wpseo_redirect_to' => 'https://example.com/managed',
    'acecrawl_redirect_target' => 'https://example.com/managed',
);
$GLOBALS['meta'] = array();
AceCrawlRedirects::$saves = 0;
$metabox->save_meta_fields( 42 );
check_meta( ! isset( $GLOBALS['meta'][ ACECRAWL_META_PREFIX . 'redirect_to' ] ), 'Generic loop never writes redirect_to, even for administrators' );
check_meta( 1 === AceCrawlRedirects::$saves, 'Managed AceCrawlRedirects::save still runs for administrators' );

echo "PASS $checks metabox redirect checks\n";
