<?php
// Calls the same taxonomy import the settings screen batch uses, then reports what is stored.
$prefix = defined( 'ACECRAWL_META_PREFIX' ) ? ACECRAWL_META_PREFIX : ACE_SEO_META_PREFIX;
$terms  = get_option( 'acecrawl_fixture_terms' );
$out    = array( 'bulk_copied' => AceCrawlEnhancer::bulk_migrate_yoast_taxonomy_data(), 'direct_copied' => array(), 'stored' => array() );
foreach ( $terms as $key => $id ) {
	$out['direct_copied'][ $key ] = AceCrawlEnhancer::migrate_yoast_taxonomy_data( $id, 'category' );
	foreach ( get_term_meta( $id ) as $meta_key => $values ) {
		if ( 0 === strpos( $meta_key, $prefix ) && false === strpos( $meta_key, 'migration_check' ) ) {
			$out['stored'][ $key ][ substr( $meta_key, strlen( $prefix ) ) ] = $values[0];
		}
	}
}
echo wp_json_encode( $out );
