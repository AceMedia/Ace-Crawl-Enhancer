<?php
/** Synthetic tests for Article suppression on WooCommerce product pages. */
define( 'ABSPATH', __DIR__ );

$GLOBALS['article_test_filters'] = array();
$GLOBALS['article_test_actions'] = array();
$GLOBALS['article_test_post_types'] = array( 'post' => true, 'page' => true );
$GLOBALS['article_test_providers'] = array();

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['article_test_filters'][ $tag ][ $priority ][] = array( 'fn' => $callback, 'args' => $accepted_args );
    return true;
}
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['article_test_actions'][ $tag ][ $priority ][] = $callback;
    return true;
}
function apply_filters( $tag, $value ) {
    if ( empty( $GLOBALS['article_test_filters'][ $tag ] ) ) {
        return $value;
    }
    $extra = array_slice( func_get_args(), 2 );
    $hooks = $GLOBALS['article_test_filters'][ $tag ];
    ksort( $hooks );
    foreach ( $hooks as $callbacks ) {
        foreach ( $callbacks as $callback ) {
            $args  = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $callback['args'] - 1 ) ) );
            $value = call_user_func_array( $callback['fn'], $args );
        }
    }
    return $value;
}
function sanitize_key( $key ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function post_type_exists( $post_type ) {
    return ! empty( $GLOBALS['article_test_post_types'][ $post_type ] );
}
function acecrawl_register_schema_provider( $id, $callback ) {
    $GLOBALS['article_test_providers'][ $id ] = $callback;
}
class WP_Post {
    public $post_type;
    public function __construct( $post_type ) {
        $this->post_type = $post_type;
    }
}

require dirname( __DIR__ ) . '/includes/integrations/class-ace-seo-integrations.php';

function check_article( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    echo "PASS $message\n";
}
function emit_article( $post_type ) {
    return apply_filters( 'acecrawl_emit_article', true, new WP_Post( $post_type ) );
}

AceCrawlIntegrations::init();
check_article( isset( $GLOBALS['article_test_actions']['template_redirect'][1] ), 'Adapters run once on template_redirect' );

// Without WooCommerce nothing touches the Article gate.
AceCrawlIntegrations::run_adapters();
check_article( empty( $GLOBALS['article_test_filters']['acecrawl_emit_article'] ), 'No WooCommerce leaves the Article gate alone' );
check_article( true === emit_article( 'post' ), 'Posts still emit Article without WooCommerce' );

// WooCommerce loaded but the product post type is not registered yet.
if ( ! function_exists( 'wc_get_product' ) ) {
    function wc_get_product() {
        return null;
    }
}
AceCrawlIntegrations::run_adapters();
check_article( empty( $GLOBALS['article_test_filters']['acecrawl_emit_article'] ), 'A missing product post type is not suppressed' );

// Real page load: WooCommerce and its product post type are both present.
$GLOBALS['article_test_post_types']['product'] = true;
AceCrawlIntegrations::run_adapters();
check_article( true === emit_article( 'post' ), 'Posts keep their Article node on a WooCommerce site' );
check_article( true === emit_article( 'page' ), 'Pages keep their Article node on a WooCommerce site' );
check_article( false === emit_article( 'product' ), 'Products no longer emit an Article node' );

// A site that wants the Article back can still say so.
add_filter( 'acecrawl_emit_article', function () { return true; }, 20 );
check_article( true === emit_article( 'product' ), 'A later priority can re-enable Article for products' );

// The directory adapter keeps suppressing its own mapped post types.
$GLOBALS['article_test_post_types']['events'] = true;
add_filter( 'acecrawl_directory_post_types', function () {
    return array( 'event' => 'events', 'job' => 'job_listings' );
} );
$GLOBALS['article_test_filters']['acecrawl_emit_article'] = array();
AceCrawlIntegrations::run_adapters();
check_article( false === apply_filters( 'acecrawl_emit_article', true, new WP_Post( 'events' ) ), 'Mapped directory post types still skip Article' );
check_article( true === apply_filters( 'acecrawl_emit_article', true, new WP_Post( 'job_listings' ) ), 'Unregistered mapped post types are left alone' );
check_article( isset( $GLOBALS['article_test_providers']['directory/business'] ), 'Directory providers still register' );
