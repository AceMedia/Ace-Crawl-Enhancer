<?php
/** Fault-injection checks; run only via WP-CLI on an explicitly marked disposable site. */
if ( ! defined('WP_CLI') || ! WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || get_option('acecrawl_disposable_fixture') !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException('Explicit disposable local test setup required.');
}
if ( ! function_exists('acecrawl_sitemap_get_visible_post_count') ) { throw new RuntimeException('Activate the candidate plugin.'); }
$id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Synthetic sitemap failure fixture' ), true );
if ( is_wp_error( $id ) ) { throw new RuntimeException('Cannot create fixture post.'); }
$excluded = static function( $ids, $type ) use ( $id ) { return 'post' === $type ? array( $id ) : $ids; };
$cases = array(
    'published count' => array( 'SELECT COUNT(ID)', static function() { acecrawl_sitemap_get_visible_post_count('post'); } ),
    'filtered exclusions' => array( 'SELECT COUNT(p.ID)', static function() { acecrawl_sitemap_get_visible_post_count('post'); } ),
    'visible page range' => array( 'SELECT p.ID', static function() { acecrawl_sitemap_visible_ids_in_range('post', 0, null); } ),
    'grouped page count' => array( 'SELECT INTERVAL(p.ID', static function() { acecrawl_sitemap_page_counts('post', array('n' => 1, 'b' => array())); } ),
);
global $wpdb;
$before = $wpdb->suppress_errors( true );
add_filter( 'acecrawl_sitemap_excluded_post_ids', $excluded, 10, 2 );
try {
    // Every query must also succeed without injection, including the filtered-ID branch.
    foreach ( $cases as $case ) { $case[1](); }
    echo "PASS normal sitemap queries\n";
    foreach ( $cases as $name => $case ) {
        $hit = false;
        $fault = static function( $sql ) use ( $case, &$hit ) {
            if ( strpos( $sql, $case[0] ) !== false ) { $hit = true; return 'SELECT missing_fixture_column FROM acecrawl_missing_fixture_table'; }
            return $sql;
        };
        add_filter( 'query', $fault, 999 );
        $thrown = false;
        try { $case[1](); } catch ( RuntimeException $e ) { $thrown = true; }
        finally { remove_filter( 'query', $fault, 999 ); }
        if ( ! $hit || ! $thrown ) { throw new RuntimeException( 'Failed to detect query failure: ' . $name ); }
        echo 'PASS ' . $name . " failure detected\n";
    }
} finally {
    remove_filter( 'acecrawl_sitemap_excluded_post_ids', $excluded, 10 );
    wp_delete_post( $id, true );
    $wpdb->suppress_errors( $before );
}
