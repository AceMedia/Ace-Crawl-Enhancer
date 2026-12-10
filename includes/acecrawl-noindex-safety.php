<?php
/** Honour every stored noindex and nofollow instruction, including Yoast's, in pages and sitemaps. */
defined( 'ABSPATH' ) || exit;

/** Keys checked together for sitemap visibility. Duplicate names are harmless. */
function acecrawl_noindex_post_keys() {
    return acecrawl_noindex_unique_keys( apply_filters( 'acecrawl_noindex_post_keys', array( ACECRAWL_META_PREFIX . 'meta-robots-noindex', '_yoast_wpseo_meta-robots-noindex' ) ) );
}

/** Advanced robots can contain comma-separated directives. */
function acecrawl_noindex_post_advanced_keys() {
    return acecrawl_noindex_unique_keys( apply_filters( 'acecrawl_noindex_post_advanced_keys', array( ACECRAWL_META_PREFIX . 'meta-robots-adv', '_yoast_wpseo_meta-robots-adv' ) ) );
}

/** Placeholder values for a post noindex predicate. */
function acecrawl_noindex_post_sql_values() {
    return array_merge( acecrawl_noindex_post_keys(), acecrawl_noindex_post_advanced_keys(), array( '(^|,)[[:space:]]*(noindex|none)[[:space:]]*(,|$)' ) );
}

/** SQL fragment only for trusted, fixed column names; values are prepared separately. */
function acecrawl_noindex_post_sql_predicate( $alias = '' ) {
    $prefix = 'pm' === $alias ? 'pm.' : '';
    $keys     = implode( ', ', array_fill( 0, count( acecrawl_noindex_post_keys() ), '%s' ) );
    $advanced = implode( ', ', array_fill( 0, count( acecrawl_noindex_post_advanced_keys() ), '%s' ) );
    return "(({$prefix}meta_key IN ({$keys}) AND {$prefix}meta_value = '1') OR ({$prefix}meta_key IN ({$advanced}) AND LOWER({$prefix}meta_value) REGEXP %s))";
}

/** Keys that hide a term from sitemaps. */
function acecrawl_noindex_term_keys() {
    return acecrawl_noindex_unique_keys( apply_filters( 'acecrawl_noindex_term_keys', array( ACECRAWL_META_PREFIX . 'noindex' ) ) );
}

/** A stored noindex is protective, including on a database error. */
function acecrawl_has_protective_noindex( $id, $type, $taxonomy = '' ) {
    global $wpdb;
    if ( 'post' === $type ) {
        $table = $wpdb->postmeta;
        $sql = "SELECT meta_id FROM {$table} WHERE post_id = %d AND " . acecrawl_noindex_post_sql_predicate() . ' LIMIT 1';
        $args = array_merge( array( (int) $id ), acecrawl_noindex_post_sql_values() );
    } elseif ( 'term' === $type ) {
        $table = $wpdb->termmeta;
        $sql = "SELECT meta_id FROM {$table} WHERE term_id = %d AND meta_key IN (" . implode( ', ', array_fill( 0, count( acecrawl_noindex_term_keys() ), '%s' ) ) . ') AND meta_value = %s LIMIT 1';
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

/** A stored explicit nofollow is protective, including on a database error. */
function acecrawl_has_protective_nofollow( $id, $type ) {
    global $wpdb;
    if ( 'post' === $type ) { $table = $wpdb->postmeta; $column = 'post_id'; }
    elseif ( 'term' === $type ) { $table = $wpdb->termmeta; $column = 'term_id'; }
    else { return true; }
    $nofollow = acecrawl_noindex_unique_keys( apply_filters( 'acecrawl_nofollow_keys', array( ACECRAWL_META_PREFIX . 'meta-robots-nofollow' ) ) );
    $in       = implode( ',', array_fill( 0, count( $nofollow ), '%s' ) );
    if ( 'post' === $type ) {
        $advanced = acecrawl_noindex_post_advanced_keys();
        $sql      = "SELECT meta_id FROM {$table} WHERE {$column} = %d AND ((meta_key IN ({$in}) AND meta_value = %s) OR (meta_key IN (" . implode( ',', array_fill( 0, count( $advanced ), '%s' ) ) . ') AND LOWER(meta_value) REGEXP %s)) LIMIT 1';
        $args     = array_merge( array( (int) $id ), $nofollow, array( '1' ), $advanced, array( '(^|,)[[:space:]]*none[[:space:]]*(,|$)' ) );
    } else {
        $sql  = "SELECT meta_id FROM {$table} WHERE {$column} = %d AND meta_key IN ({$in}) AND meta_value = %s LIMIT 1";
        $args = array_merge( array( (int) $id ), $nofollow, array( '1' ) );
    }
    // Table and column come from fixed WordPress metadata names; the key lists are placeholders and every value is prepared.
    $found = $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed table/column choice; values are prepared.
    return (bool) $found || (bool) $wpdb->last_error;
}

/** Plain, distinct meta key strings in their original order. */
function acecrawl_noindex_unique_keys( $keys ) {
    $keys = array_values( array_unique( array_filter( array_map( 'strval', (array) $keys ), 'strlen' ) ) );
    return $keys ? $keys : array( '' );
}
