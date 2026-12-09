<?php
// Run with the Crawl build under test active and Yoast inactive, before the import.
$prefix = defined( 'ACECRAWL_META_PREFIX' ) ? ACECRAWL_META_PREFIX : ACE_SEO_META_PREFIX;
$terms  = get_option( 'acecrawl_fixture_terms' );
update_term_meta( $terms['existing'], $prefix . 'title', 'Existing Ace term title' );
update_term_meta( $terms['existing'], $prefix . 'desc', 'Existing Ace term description.' );
echo wp_json_encode( array( 'prefix' => $prefix, 'version' => defined( 'ACECRAWL_VERSION' ) ? ACECRAWL_VERSION : ( defined( 'ACE_SEO_VERSION' ) ? ACE_SEO_VERSION : 'unknown' ) ) );
