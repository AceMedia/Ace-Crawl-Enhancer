<?php
/** Standalone: the core Breadcrumbs block gets the plugin trail. No WordPress is loaded. */
if ( PHP_SAPI !== 'cli' ) {
    exit;
}
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['hooks']   = array();
$GLOBALS['filters'] = array();
$GLOBALS['admin']   = false;
function add_filter( $name, $cb ) { $GLOBALS['hooks'][ $name ] = $cb; }
function apply_filters( $name, $value, ...$args ) { return isset( $GLOBALS['filters'][ $name ] ) ? $GLOBALS['filters'][ $name ]( $value ) : $value; }
function is_admin() { return $GLOBALS['admin']; }
function wp_specialchars_decode( $s, $q = ENT_NOQUOTES ) { return htmlspecialchars_decode( $s, $q ); }
function get_queried_object_id() { return 5; }
function get_queried_object() { return null; }
function is_singular() { return $GLOBALS['singular'] ?? false; }
function in_the_loop() { return false; }
function is_front_page() { return false; }
function is_home() { return false; }
function is_category() { return false; }
function is_tag() { return false; }
function is_tax() { return false; }
function is_post_type_archive() { return false; }
function is_search() { return false; }
function is_author() { return false; }
function is_date() { return false; }
function is_404() { return false; }
function esc_html__( $t ) { return $t; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function esc_url_raw( $u ) { return $u; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }

require_once dirname( __DIR__ ) . '/includes/frontend/class-ace-seo-breadcrumbs.php';
$checks = 0;
function check( $ok, $message ) {
    global $checks;
    ++$checks;
    if ( ! $ok ) {
        throw new RuntimeException( $message );
    }
}

$plugin = array(
    array( 'label' => 'Home', 'url' => 'https://example.test/', 'is_current' => false ),
    array( 'label' => 'News', 'url' => 'https://example.test/news/', 'is_current' => false ),
    array( 'label' => 'Tom &amp; Jerry', 'url' => '', 'is_current' => true ),
);
$GLOBALS['filters']['acecrawl_breadcrumb_items'] = static function () use ( $plugin ) { return $plugin; };
$core = array( array( 'label' => 'Home', 'url' => 'https://example.test/' ), array( 'label' => 'Other' ) );

AceCrawl_Breadcrumbs::init();
check( isset( $GLOBALS['hooks']['block_core_breadcrumbs_items'] ) && isset( $GLOBALS['hooks']['render_block_context'] ), 'Both hooks are added' );

$render = static function ( $attrs = array(), $context = array(), $items = null ) use ( $core ) {
    AceCrawl_Breadcrumbs::remember_core_block( $context, array( 'blockName' => 'core/breadcrumbs', 'attrs' => $attrs ) );
    return AceCrawl_Breadcrumbs::sync_core_items( null === $items ? $core : $items );
};

$out = $render();
check( 3 === count( $out ), 'The core trail is replaced by the plugin trail' );
check( 'https://example.test/news/' === $out[1]['url'], 'Linked items keep their url' );
check( ! isset( $out[2]['url'] ), 'The current item has no url, as core expects' );
check( 'Tom & Jerry' === $out[2]['label'], 'Labels are decoded so core does not escape them twice' );

$out = $render( array( 'showCurrentItem' => false ) );
check( 2 === count( $out ) && 'News' === $out[1]['label'], 'A block that hides the current item loses it here too' );
$out = $render( array( 'showHomeItem' => false ) );
check( 2 === count( $out ) && 'News' === $out[0]['label'], 'A block that hides Home loses it here too' );
$out = $render( array( 'showHomeItem' => false, 'showCurrentItem' => false ) );
check( 1 === count( $out ) && 'News' === $out[0]['label'], 'Both settings apply together' );

check( $core === AceCrawl_Breadcrumbs::sync_core_items( $core ), 'Without a block seen, the core trail is kept' );

$GLOBALS['singular'] = true;
check( $core === $render( array(), array( 'postId' => 9 ) ), 'A Query Loop block for another post keeps the core trail' );
check( 3 === count( $render( array(), array( 'postId' => 5 ) ) ), 'A block for the queried post uses the plugin trail' );
$GLOBALS['singular'] = false;

$GLOBALS['filters']['acecrawl_sync_core_breadcrumbs'] = static function () { return false; };
check( $core === $render(), 'The opt-out filter keeps the core trail' );
unset( $GLOBALS['filters']['acecrawl_sync_core_breadcrumbs'] );

$GLOBALS['admin'] = true;
check( $core === $render(), 'Admin and editor requests keep the core trail' );
$GLOBALS['admin'] = false;

$GLOBALS['filters']['acecrawl_breadcrumb_items'] = static function () { return array(); };
check( $core === $render(), 'An empty plugin trail keeps the core trail' );

echo "OK: $checks checks passed\n";
