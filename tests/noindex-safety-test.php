<?php
/** Synthetic tests for conservative legacy noindex checks. */
define( 'ABSPATH', __DIR__ );
define( 'ACECRAWL_META_PREFIX', '_acecrawl_' );
$GLOBALS['noindex_yoast_fixture'] = array();
$GLOBALS['noindex_filters'] = array();
function apply_filters( $tag, $value ) { return isset( $GLOBALS['noindex_filters'][ $tag ] ) ? $GLOBALS['noindex_filters'][ $tag ]( $value ) : $value; }
function get_option( $name, $default = false ) { return 'wpseo_taxonomy_meta' === $name ? $GLOBALS['noindex_yoast_fixture'] : $default; }
class AceCrawlNoindexFixtureDB {
    public $postmeta = 'wp_postmeta'; public $termmeta = 'wp_termmeta';
    public $last_error = ''; public $rows = array(); public $queries = array(); public $fail = false;
    public function prepare( $query, $args ) { return array( $query, $args ); }
    public function get_var( $prepared ) {
        $this->queries[] = $prepared; $this->last_error = $this->fail ? 'synthetic' : '';
        if ( $this->fail ) { return null; }
        $args = $prepared[1]; $id = array_shift( $args );
        $type = strpos( $prepared[0], $this->postmeta ) !== false ? 'post' : 'term';
        foreach ( $this->rows as $row ) {
            if ( $row[0] !== $type || $row[1] !== $id ) { continue; }
            if ( 'post' === $type ) {
                $keys = count( acecrawl_noindex_post_keys() ); $advanced = count( acecrawl_noindex_post_advanced_keys() );
                if ( in_array( $row[2], array_slice( $args, 0, $keys ), true ) && '1' === $row[3] ) { return 123; }
                if ( in_array( $row[2], array_slice( $args, $keys, $advanced ), true ) && preg_match( '/(^|,)\\s*(noindex|none)\\s*(,|$)/i', $row[3] ) ) { return 123; }
            } elseif ( in_array( $row[2], array_slice( $args, 0, count( acecrawl_noindex_term_keys() ) ), true ) && 'noindex' === $row[3] ) { return 123; }
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new AceCrawlNoindexFixtureDB();
require dirname( __DIR__ ) . '/includes/acecrawl-noindex-safety.php';
function check_noindex_safety( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } echo "PASS $message\n"; }
$db = $GLOBALS['wpdb'];
// The shipped plugin reads only its own and Yoast's keys.
$db->rows = array( array( 'post', 7, '_ace_seo_meta-robots-noindex', '1' ) );
check_noindex_safety( ! acecrawl_has_protective_noindex( 7, 'post' ), 'Release build ignores old-name noindex keys' );
check_noindex_safety( 2 === count( acecrawl_noindex_post_keys() ), 'Release build checks the current and Yoast noindex keys only' );
$db->rows = array();
// The rest runs with the keys compat/recovery/loader.php adds on our own installs.
$GLOBALS['noindex_filters'] = array(
    'acecrawl_noindex_post_keys'          => function ( $k ) { return array_merge( $k, array( '_ace_seo_meta-robots-noindex', '_acecrawl_meta-robots-noindex' ) ); },
    'acecrawl_noindex_post_advanced_keys' => function ( $k ) { return array_merge( $k, array( '_ace_seo_meta-robots-adv', '_acecrawl_meta-robots-adv' ) ); },
    'acecrawl_noindex_term_keys'          => function ( $k ) { return array_merge( $k, array( '_ace_seo_noindex', '_acecrawl_noindex' ) ); },
);
$bare = acecrawl_noindex_post_sql_predicate( '' );
$aliased = acecrawl_noindex_post_sql_predicate( 'pm' );
check_noindex_safety( substr_count( $bare, '%s' ) === count( acecrawl_noindex_post_sql_values() ), 'Bare noindex predicate has one placeholder per value' );
check_noindex_safety( substr_count( $aliased, '%s' ) === count( acecrawl_noindex_post_sql_values() ) && strpos( $aliased, 'pm.meta_key' ) !== false, 'Aliased noindex predicate has fixed columns and matching placeholders' );
check_noindex_safety( acecrawl_noindex_post_sql_predicate( 'pm; DROP TABLE wp_posts' ) === $bare, 'An arbitrary alias cannot enter the predicate' );
check_noindex_safety( ! acecrawl_has_protective_noindex( 7, 'post' ), 'Unmarked post remains indexable' );
foreach ( array( '_ace_seo_meta-robots-noindex', '_acecrawl_meta-robots-noindex', '_yoast_wpseo_meta-robots-noindex' ) as $key ) {
    $db->rows = array( array( 'post', 7, $key, '1' ) );
    check_noindex_safety( acecrawl_has_protective_noindex( 7, 'post' ), "Post noindex protected for $key" );
}
$db->rows = array( array( 'post', 7, '_ace_seo_meta-robots-noindex', '1' ), array( 'post', 7, '_acecrawl_meta-robots-noindex', '0' ) );
check_noindex_safety( acecrawl_has_protective_noindex( 7, 'post' ), 'Conflicting current index does not override legacy noindex' );
$db->rows = array( array( 'term', 9, '_ace_seo_noindex', 'noindex' ) );
check_noindex_safety( acecrawl_has_protective_noindex( 9, 'term' ), 'Legacy term noindex is protected' );
$db->rows = array( array( 'term', 9, '_acecrawl_noindex', 'noindex' ) );
check_noindex_safety( acecrawl_has_protective_noindex( 9, 'term' ), 'Current term noindex is protected' );
foreach ( array( '_ace_seo_meta-robots-adv', '_acecrawl_meta-robots-adv', '_yoast_wpseo_meta-robots-adv' ) as $key ) {
    $db->rows = array( array( 'post', 7, $key, 'noarchive, noindex' ) );
    check_noindex_safety( acecrawl_has_protective_noindex( 7, 'post' ), "Advanced noindex protected for $key" );
}
$db->rows = array( array( 'post', 7, '_ace_seo_meta-robots-adv', ' NoNe ' ) );
check_noindex_safety( acecrawl_has_protective_noindex( 7, 'post' ), 'Advanced none is protective' );
$db->rows = array( array( 'post', 7, '_acecrawl_meta-robots-adv', 'nonetheless' ) );
check_noindex_safety( ! acecrawl_has_protective_noindex( 7, 'post' ), 'Partial none token is not mistaken for none' );
$db->rows = array( array( 'post', 7, '_acecrawl_meta-robots-adv', 'noimageindex' ) );
check_noindex_safety( ! acecrawl_has_protective_noindex( 7, 'post' ), 'noimageindex is not mistaken for noindex' );
$db->rows = array();
$GLOBALS['noindex_yoast_fixture'] = array( 'category' => array( 9 => array( 'wpseo_noindex' => 'noindex' ) ) );
check_noindex_safety( acecrawl_has_protective_noindex( 9, 'term', 'category' ), 'Yoast taxonomy noindex is protected' );
check_noindex_safety( ! acecrawl_has_protective_noindex( 9, 'term', 'post_tag' ), 'Yoast taxonomy is scoped to its own taxonomy' );
$GLOBALS['noindex_yoast_fixture'] = array();
$db->rows = array( array( 'post', 7, '_other_meta-robots-noindex', '1' ) );
check_noindex_safety( ! acecrawl_has_protective_noindex( 7, 'post' ), 'Unrelated metadata does not affect result' );
$db->fail = true;
check_noindex_safety( acecrawl_has_protective_noindex( 7, 'post' ), 'Post inspection failure fails closed' );
check_noindex_safety( acecrawl_has_protective_noindex( 9, 'term' ), 'Term inspection failure fails closed' );
check_noindex_safety( acecrawl_has_protective_noindex( 7, 'unknown' ), 'Unknown object type fails closed' );
foreach ( $db->queries as $query ) { check_noindex_safety( strpos( $query[0], 'SELECT ' ) === 0, 'Inspection is read-only' ); }
