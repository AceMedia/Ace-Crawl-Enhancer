<?php
/** Publication window for the native news sitemap. */
defined( 'ABSPATH' ) || exit;

function acecrawl_news_cutoff( DateTimeImmutable $now, $months ) {
    $month = $now->setTime( 12, 0 )->modify( 'first day of this month' )->modify( '-' . (int) $months . ' months' );
    $day   = min( (int) $now->format( 'j' ), (int) $month->format( 't' ) );
    return $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )
        ->setTime( (int) $now->format( 'H' ), (int) $now->format( 'i' ), (int) $now->format( 's' ) );
}

/** Null uses the site's original, unlimited provider. All lists share the same ordered IDs. */
function acecrawl_news_window_ids( $now = null ) {
    global $wpdb;
    $months = (int) acecrawl_sitemap_get_option( 'news_months' );
    if ( $months < 1 || ! acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        return null;
    }
    $excluded = wp_parse_id_list( apply_filters( 'acecrawl_sitemap_excluded_post_ids', array(), 'post' ) );
    $cutoff = acecrawl_news_cutoff( $now ?? current_datetime(), $months )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
    $eligible = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_date_gmt >= %s", $cutoff );
    $taxonomies = acecrawl_news_taxonomies();
    foreach ( (array) acecrawl_sitemap_get_option( 'news_terms' ) as $taxonomy => $ids ) {
        if ( ! isset( $taxonomies[ $taxonomy ] ) || ! $ids ) {
            continue;
        }
        $expanded = wp_parse_id_list( $ids );
        if ( is_taxonomy_hierarchical( $taxonomy ) ) {
            foreach ( $ids as $id ) {
                $children = get_term_children( $id, $taxonomy );
                if ( ! is_wp_error( $children ) ) {
                    $expanded = array_merge( $expanded, $children );
                }
            }
        }
        $tt_ids = get_terms( array( 'taxonomy' => $taxonomy, 'include' => $expanded, 'fields' => 'tt_ids', 'hide_empty' => false ) );
        if ( ! is_wp_error( $tt_ids ) && $tt_ids ) {
            $list = implode( ',', wp_parse_id_list( $tt_ids ) );
            $eligible .= " UNION SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($list)";
        }
    }
    $posts = $wpdb->posts;
    $predicate = $wpdb->prepare(
        " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = {$posts}.ID
              AND m.meta_key IN (%s, '_yoast_wpseo_meta-robots-noindex') AND m.meta_value = '1')",
        ACECRAWL_META_PREFIX . 'meta-robots-noindex'
    );
    $predicate .= " AND {$posts}.ID IN ($eligible)";
    if ( $excluded ) {
        $predicate .= " AND {$posts}.ID NOT IN (" . implode( ',', $excluded ) . ')';
    }
    $args = apply_filters( 'wp_sitemaps_posts_query_args', array(
        'post_type' => 'post', 'post_status' => 'publish', 'ignore_sticky_posts' => true,
        'orderby' => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
    ), 'post' );
    $args = apply_filters( 'acecrawl_sitemap_news_query_args', $args );
    $args['post_type'] = 'post';
    $args['post_status'] = 'publish';
    $args['fields'] = 'ids';
    $args['posts_per_page'] = -1;
    $args['no_found_rows'] = true;
    $args['cache_results'] = false;
    $args['suppress_filters'] = false;
    $query = new WP_Query();
    // Limit this clause to our own query, even when another filter runs a nested query.
    $where = static function ( $clause, $current ) use ( $query, $predicate ) {
        return $query === $current ? $clause . $predicate : $clause;
    };
    add_filter( 'posts_where', $where, 10, 2 );
    try {
        $ids = $query->query( $args );
    } finally {
        remove_filter( 'posts_where', $where );
    }
    if ( $wpdb->last_error ) {
        throw new RuntimeException( 'Could not read news sitemap membership.' );
    }
    return array_map( 'intval', $ids );
}

function acecrawl_news_window_signature( $provider ) {
    if ( ! in_array( $provider, array( 'news', 'index' ), true ) ) {
        return '';
    }
    $ids = acecrawl_news_window_ids();
    return null === $ids ? '' : md5( wp_json_encode( array( get_current_blog_id(), home_url( '/' ), get_locale(), acecrawl_sitemap_effective_post_max_urls(), $ids ) ) );
}

/** The native provider owns a single viewable subtype, irrespective of other registered CPTs. */
function acecrawl_news_taxonomies() {
    $provider = acecrawl_sitemap_get_provider();
    $taxonomies = array();
    foreach ( $provider ? $provider->get_object_subtypes() : array() as $type ) {
        foreach ( get_object_taxonomies( $type->name, 'objects' ) as $taxonomy ) {
            if ( $taxonomy->public && $taxonomy->show_ui ) {
                $taxonomies[ $taxonomy->name ] = $taxonomy;
            }
        }
    }
    return $taxonomies;
}

function acecrawl_news_terms_field() {
    $saved = (array) acecrawl_sitemap_get_option( 'news_terms' );
    echo '<p class="description">The news sitemap includes Posts. Select terms to keep older posts, including descendants of hierarchical terms.</p>';
    foreach ( acecrawl_news_taxonomies() as $name => $taxonomy ) {
        $query = array( 'taxonomy' => $name, 'hide_empty' => false, 'update_term_meta_cache' => false );
        $route = $taxonomy->show_in_rest ? rest_get_route_for_taxonomy_items( $name ) : '';
        $count = $route ? wp_count_terms( $query ) : 0;
        $search = ! is_wp_error( $count ) && $count > 250;
        if ( $search ) {
            // Fetch selected terms only. WordPress serves search results from this site's REST route.
            $query['include'] = $saved[ $name ] ?? array();
        }
        $terms = $search && ! $query['include'] ? array() : get_terms( $query );
        if ( is_wp_error( $terms ) ) {
            continue;
        }
        echo '<div>';
        if ( $search ) {
            $settings_scripts = require ACECRAWL_PATH . 'build/settings-scripts.asset.php';
            wp_enqueue_script( 'acecrawl-news-terms', ACECRAWL_URL . $settings_scripts['news-terms'], array( 'wp-api-fetch', 'wp-url' ), '1.0', true );
            printf( '<label>Search %s <input type="search" data-news-route="%s"></label> <button class="button" type="button" data-news-search>Find terms</button> <span role="status"></span>', esc_html( $taxonomy->labels->name ), esc_attr( $route ) );
        }
        $field = 'acecrawl_sitemap_options[news_terms][' . $name . '][]';
        // Keep selections outside the current language's term list when this form is saved.
        foreach ( array_diff( $saved[ $name ] ?? array(), wp_list_pluck( $terms, 'term_id' ) ) as $hidden ) {
            printf( '<input type="hidden" name="%s" value="%d">', esc_attr( $field ), (int) $hidden );
        }
        printf( '<p><label>%s<br><input type="hidden" name="%s" value=""><select multiple name="%s">', esc_html( $taxonomy->labels->name ), esc_attr( $field ), esc_attr( $field ) );
        foreach ( $terms as $term ) {
            printf( '<option value="%d"%s>%s (%s)</option>', (int) $term->term_id, in_array( $term->term_id, $saved[ $name ] ?? array(), true ) ? ' selected="selected"' : '', esc_html( $term->name ), esc_html( $term->slug ) );
        }
        echo '</select></label></p></div>';
    }
}
