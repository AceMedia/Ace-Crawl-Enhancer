<?php
/** Preserve explicit legacy and current noindex instructions during upgrades. */
defined( 'ABSPATH' ) || exit;

/** Keys checked together for sitemap visibility. Duplicate names are harmless. */
function acecrawl_noindex_post_keys() {
    return array( ACECRAWL_META_PREFIX . 'meta-robots-noindex', '_ace_seo_meta-robots-noindex', '_acecrawl_meta-robots-noindex', '_yoast_wpseo_meta-robots-noindex' );
}

/** Advanced robots can contain comma-separated directives. */
function acecrawl_noindex_post_advanced_keys() {
    return array( ACECRAWL_META_PREFIX . 'meta-robots-adv', '_ace_seo_meta-robots-adv', '_acecrawl_meta-robots-adv', '_yoast_wpseo_meta-robots-adv' );
}

/** Placeholder values for a post noindex predicate. */
function acecrawl_noindex_post_sql_values() {
    return array_merge( acecrawl_noindex_post_keys(), acecrawl_noindex_post_advanced_keys(), array( '(^|,)[[:space:]]*(noindex|none)[[:space:]]*(,|$)' ) );
}

/** SQL fragment only for trusted, fixed column names; values are prepared separately. */
function acecrawl_noindex_post_sql_predicate( $alias = '' ) {
    $prefix = 'pm' === $alias ? 'pm.' : '';
    return "(({$prefix}meta_key IN (%s, %s, %s, %s) AND {$prefix}meta_value = '1') OR ({$prefix}meta_key IN (%s, %s, %s, %s) AND LOWER({$prefix}meta_value) REGEXP %s))";
}

/** Keys used by the two versions for taxonomy visibility. */
function acecrawl_noindex_term_keys() {
    return array( ACECRAWL_META_PREFIX . 'noindex', '_ace_seo_noindex', '_acecrawl_noindex' );
}

/** A stored noindex from either Crawl namespace is protective, including on DB error. */
function acecrawl_has_protective_noindex( $id, $type, $taxonomy = '' ) {
    global $wpdb;
    if ( 'post' === $type ) {
        $table = $wpdb->postmeta;
        $sql = "SELECT meta_id FROM {$table} WHERE post_id = %d AND " . acecrawl_noindex_post_sql_predicate() . ' LIMIT 1';
        $args = array_merge( array( (int) $id ), acecrawl_noindex_post_sql_values() );
    } elseif ( 'term' === $type ) {
        $table = $wpdb->termmeta;
        $sql = "SELECT meta_id FROM {$table} WHERE term_id = %d AND meta_key IN (%s, %s, %s) AND meta_value = %s LIMIT 1";
        $args = array_merge( array( (int) $id ), acecrawl_noindex_term_keys(), array( 'noindex' ) );
    } else {
        return true;
    }
    // The table is a WordPress-owned postmeta or termmeta name; the predicate contains only fixed SQL and every value is passed to prepare.
    $found = $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed table choice and predicate; all values are prepared.
    if ( $wpdb->last_error || $found ) { return true; }
    if ( 'term' === $type && '' !== $taxonomy ) {
        $yoast = get_option( 'wpseo_taxonomy_meta', array() );
        $value = is_array( $yoast ) ? ( $yoast[$taxonomy][(int) $id]['wpseo_noindex'] ?? '' ) : '';
        return is_scalar( $value ) && 'noindex' === strtolower( trim( (string) $value ) );
    }
    return false;
}

/** A legacy or current explicit nofollow remains protective until reviewed. */
function acecrawl_has_protective_nofollow( $id, $type ) {
    global $wpdb;
    if ( 'post' === $type ) { $table = $wpdb->postmeta; $column = 'post_id'; }
    elseif ( 'term' === $type ) { $table = $wpdb->termmeta; $column = 'term_id'; }
    else { return true; }
    // Table and column are selected from fixed WordPress metadata names; all values are prepared.
    if ( 'post' === $type ) {
        $found = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$table} WHERE {$column} = %d AND ((meta_key IN (%s,%s) AND meta_value = %s) OR (meta_key IN (%s,%s,%s) AND LOWER(meta_value) REGEXP %s)) LIMIT 1", (int) $id, '_ace_seo_meta-robots-nofollow', '_acecrawl_meta-robots-nofollow', '1', '_ace_seo_meta-robots-adv', '_acecrawl_meta-robots-adv', '_yoast_wpseo_meta-robots-adv', '(^|,)[[:space:]]*none[[:space:]]*(,|$)' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed table/column choice; values are prepared.
    } else {
        $found = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$table} WHERE {$column} = %d AND meta_key IN (%s,%s) AND meta_value = %s LIMIT 1", (int) $id, '_ace_seo_meta-robots-nofollow', '_acecrawl_meta-robots-nofollow', '1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed table/column choice; values are prepared.
    }
    return (bool) $found || (bool) $wpdb->last_error;
}

/** Preserve recognised restrictive legacy advanced directives without copying metadata. */
function acecrawl_legacy_restrictive_robots( $post_id ) {
    global $wpdb;
    $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s,%s)",(int)$post_id,'_ace_seo_meta-robots-adv','_acecrawl_meta-robots-adv'),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress postmeta table; ID and both keys are prepared.
    if ($wpdb->last_error || !is_array($rows)) { return array('noindex','nofollow','noarchive','nosnippet','noimageindex'); }
    $allow=array('nofollow','noarchive','nosnippet','noimageindex'); $out=array();
    foreach ($rows as $row) { if ($row['meta_key']!=='_ace_seo_meta-robots-adv') { continue; } foreach (explode(',',(string)$row['meta_value']) as $token) { $token=strtolower(trim($token)); if (in_array($token,$allow,true)) { $out[]=$token; } } }
    return array_values(array_unique($out));
}
