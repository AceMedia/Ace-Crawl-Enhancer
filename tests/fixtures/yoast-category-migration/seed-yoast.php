<?php
// Run with Yoast SEO active and as the sole source of SEO output.
// Four categories: explicit Yoast values with noindex, Yoast defaults only, one that will later hold Ace values
// of its own, and an indexable one with only a custom canonical.
$explicit = array(
	'wpseo_title'           => 'Explicit term SEO title',
	'wpseo_desc'            => 'Explicit term SEO description.',
	'wpseo_canonical'       => 'https://example.org/chosen-term/',
	'wpseo_noindex'         => 'noindex',
	'wpseo_opengraph-title' => 'Explicit term social title',
);
$made = array();
foreach ( array( 'explicit' => 'Fixture explicit', 'default' => 'Fixture default', 'existing' => 'Fixture existing', 'canonical' => 'Fixture canonical' ) as $key => $name ) {
	$term         = wp_insert_term( $name, 'category' );
	$made[ $key ] = (int) $term['term_id'];
	$post         = wp_insert_post( array( 'post_title' => "Post in $name", 'post_content' => 'Body.', 'post_status' => 'publish' ) );
	wp_set_post_categories( $post, array( $made[ $key ] ) );
}
WPSEO_Taxonomy_Meta::set_values( $made['explicit'], 'category', $explicit );
// An indexable category with only a custom canonical: Yoast prints no canonical at all on a noindex term.
WPSEO_Taxonomy_Meta::set_values( $made['canonical'], 'category', array( 'wpseo_canonical' => 'https://example.org/chosen-indexable-term/' ) );
WPSEO_Taxonomy_Meta::set_values( $made['existing'], 'category', array( 'wpseo_title' => 'Yoast title that must not win', 'wpseo_desc' => 'Yoast description that must not win.' ) );
// Yoast prints from its indexables, which are rebuilt when a term is saved rather than when the option changes.
foreach ( $made as $id ) {
	wp_update_term( $id, 'category', array() );
}
update_option( 'acecrawl_fixture_terms', $made );
echo wp_json_encode( array( 'terms' => $made, 'stored' => get_option( 'wpseo_taxonomy_meta' ) ) );
