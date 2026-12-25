<?php
/** Standalone: the meta getters read Yoast values without writing them. No WordPress is loaded. */
$source = file_get_contents( dirname( __DIR__ ) . '/includes/plugin-runtime.php' );
$extract = static function ( $pattern, $label ) use ( $source ) {
    if ( ! preg_match( $pattern, $source, $method ) ) {
        throw new RuntimeException( $label . ' was not found in plugin-runtime.php.' );
    }
    return $method[0];
};
$post_method = $extract( '/public static function get_meta_value\(\$post_id, \$key\) \{.*?\n    \}\n/s', 'get_meta_value()' );
$term_method = $extract( '/public static function get_taxonomy_meta\(\$term_id, \$taxonomy, \$key\) \{.*?\n    \}\n/s', 'get_taxonomy_meta()' );

define( 'ACECRAWL_META_PREFIX', '_acecrawl_' );

$GLOBALS['acecrawl_read_test'] = array( 'post_meta' => array(), 'term_meta' => array(), 'options' => array(), 'writes' => array() );

function get_post_meta( $post_id, $key, $single = false ) {
    return isset( $GLOBALS['acecrawl_read_test']['post_meta'][ $post_id ][ $key ] ) ? $GLOBALS['acecrawl_read_test']['post_meta'][ $post_id ][ $key ] : '';
}

function update_post_meta( $post_id, $key, $value ) {
    $GLOBALS['acecrawl_read_test']['writes'][] = "post:$post_id:$key";
    $GLOBALS['acecrawl_read_test']['post_meta'][ $post_id ][ $key ] = $value;
    return true;
}

function get_term_meta( $term_id, $key, $single = false ) {
    return isset( $GLOBALS['acecrawl_read_test']['term_meta'][ $term_id ][ $key ] ) ? $GLOBALS['acecrawl_read_test']['term_meta'][ $term_id ][ $key ] : '';
}

function update_term_meta( $term_id, $key, $value ) {
    $GLOBALS['acecrawl_read_test']['writes'][] = "term:$term_id:$key";
    $GLOBALS['acecrawl_read_test']['term_meta'][ $term_id ][ $key ] = $value;
    return true;
}

function get_option( $name, $default = false ) {
    return isset( $GLOBALS['acecrawl_read_test']['options'][ $name ] ) ? $GLOBALS['acecrawl_read_test']['options'][ $name ] : $default;
}

function get_current_blog_id() {
    return 1;
}

function is_admin() {
    return false;
}

class AceCrawl_Frontend_Performance {
    public static $cached = array();

    public static function get_meta( $post_id, $key ) {
        return isset( self::$cached[ $post_id ][ $key ] ) ? self::$cached[ $post_id ][ $key ] : null;
    }
}

eval( 'final class AceCrawlReadOnlyFixture {
    public static $meta_fields = array( "general" => array( "title" => array( "default_value" => "Default title" ) ) );
    public static function maybe_expand( $object_id, $key, $value, $context ) { return "expanded:" . $value; }
    ' . $post_method . ' ' . $term_method . '
}' );

$check = static function ( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } echo "PASS $message\n"; };
$store = &$GLOBALS['acecrawl_read_test'];

// A post that only has Yoast data still renders that value, and nothing is copied.
$store['post_meta'][1]['_yoast_wpseo_title'] = 'Yoast only title';
$check( 'expanded:Yoast only title' === AceCrawlReadOnlyFixture::get_meta_value( 1, 'title' ), 'A Yoast post title is returned.' );

// focuskw is not in the front-end batch cache, so it is the hot path every page hits.
$store['post_meta'][2]['_yoast_wpseo_focuskw'] = 'yoast keyword';
$check( 'expanded:yoast keyword' === AceCrawlReadOnlyFixture::get_meta_value( 2, 'focuskw' ), 'A Yoast focus keyword is returned.' );

// Ward off the double write and cache invalidation the issue reports.
$check( array() === $store['writes'], 'Reading post meta wrote nothing.' );

// An existing Ace value wins and is returned unchanged.
$store['post_meta'][3]['_acecrawl_title'] = 'Ace title';
$store['post_meta'][3]['_yoast_wpseo_title'] = 'Yoast title';
$check( 'expanded:Ace title' === AceCrawlReadOnlyFixture::get_meta_value( 3, 'title' ), 'An Ace title wins over the Yoast value.' );

// The per-request front-end cache is still consulted before any Yoast lookup.
AceCrawl_Frontend_Performance::$cached[4]['metadesc'] = 'Cached description';
$check( 'expanded:Cached description' === AceCrawlReadOnlyFixture::get_meta_value( 4, 'metadesc' ), 'The front-end cache is returned when it has the key.' );

// With neither source the configured default still applies, and the default is not token-expanded.
$check( 'Default title' === AceCrawlReadOnlyFixture::get_meta_value( 5, 'title' ), 'The configured default is used when nothing is set.' );

// Taxonomy terms read the wpseo_taxonomy_meta option without copying it into term meta.
$store['options']['wpseo_taxonomy_meta'] = array( 'category' => array( 10 => array( 'wpseo_desc' => 'Yoast category description' ) ) );
$check( 'expanded:Yoast category description' === AceCrawlReadOnlyFixture::get_taxonomy_meta( 10, 'category', 'desc' ), 'A Yoast category description is returned.' );

$store['term_meta'][11]['_acecrawl_desc'] = 'Ace category description';
$store['options']['wpseo_taxonomy_meta']['category'][11] = array( 'wpseo_desc' => 'Yoast category description' );
$check( 'expanded:Ace category description' === AceCrawlReadOnlyFixture::get_taxonomy_meta( 11, 'category', 'desc' ), 'An Ace term description wins over the Yoast value.' );

$check( 'expanded:' === AceCrawlReadOnlyFixture::get_taxonomy_meta( 12, 'category', 'desc' ), 'A term with no data returns an empty string.' );

$check( array() === $store['writes'], 'Reading term meta wrote nothing.' );

// Calling twice must not write on the second pass either (the static request cache is in play).
AceCrawlReadOnlyFixture::get_taxonomy_meta( 10, 'category', 'desc' );
$check( array() === $store['writes'], 'Repeated taxonomy reads wrote nothing.' );
