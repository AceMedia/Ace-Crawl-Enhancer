<?php
/** Source-only bridge must preserve explicit old/new robots safety comparisons. */
define( 'ABSPATH', __DIR__ );
define( 'ACECRAWL_META_PREFIX', '_ace_seo_' );
require dirname( __DIR__ ) . '/compat/legacy-data.php';
foreach ( array(
    "SELECT meta_id FROM wp_postmeta WHERE meta_key IN ('_ace_seo_meta-robots-noindex', '_acecrawl_meta-robots-noindex')",
    "SELECT meta_id FROM wp_termmeta WHERE meta_key IN ('_ace_seo_noindex', '_acecrawl_noindex')",
    "SELECT meta_id FROM wp_postmeta WHERE meta_key IN ('_ace_seo_meta-robots-nofollow', '_acecrawl_meta-robots-nofollow')",
    "SELECT meta_value FROM wp_postmeta WHERE meta_key IN ('_ace_seo_meta-robots-adv', '_acecrawl_meta-robots-adv')",
) as $query ) {
    if ( AceCrawlLegacyData::sql( $query ) !== $query ) { throw new RuntimeException( 'Robots safety keys were rewritten.' ); }
}
$query = "SELECT meta_id FROM wp_postmeta WHERE meta_key = '_acecrawl_title'";
if ( strpos( AceCrawlLegacyData::sql( $query ), "'_ace_seo_title'" ) === false ) { throw new RuntimeException( 'Ordinary source compatibility rewrite stopped working.' ); }
echo "PASS robots safety queries bypass source-only namespace rewrite.\n";
