<?php
/**
 * Ace SEO Term Redirect
 *
 * 301s a taxonomy archive to another term or URL, driven entirely by the
 * `_acecrawl_redirect` term meta. Nothing site-specific lives here: the
 * mechanism ships with the plugin, the targets live in each site's database.
 *
 * Scope is the archive itself (including its paged and feed variants) only.
 * Posts beneath the term keep their own URLs, which matters on sites using a
 * /%category%/ permalink structure where the term is still a live section.
 *
 * @package AceCrawlEnhancer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawl_Term_Redirect {

    /**
     * Term meta key holding the redirect target.
     *
     * Accepts a term ID (same taxonomy) or an absolute URL.
     */
    const META_KEY = ACECRAWL_META_PREFIX . 'redirect';

    public function init() {
        add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 1 );
        add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'exclude_from_sitemap' ) );
        add_filter( 'terms_clauses', array( $this, 'exclude_redirect_clauses' ), 10, 3 );
    }

    /**
     * Keep redirecting terms out of the sitemap.
     *
     * A term that 301s has no business being submitted for crawling: it spends
     * crawl budget to arrive somewhere else, and the destination is listed in
     * its own right anyway. Core runs these args through get_terms() for both
     * the URL list and the page count, so filtering here keeps the entries and
     * the pagination consistent.
     *
     * @param array $args get_terms() arguments.
     * @return array
     */
    public function exclude_from_sitemap( $args ) {
        $args['acecrawl_exclude_redirects'] = true;
        return $args;
    }

    /** Restrict only sitemap queries, including their counts. */
    public function exclude_redirect_clauses( $clauses, $taxonomies, $args ) {
        if ( empty( $args['acecrawl_exclude_redirects'] ) ) {
            return $clauses;
        }
        global $wpdb;
        $clauses['where'] .= $wpdb->prepare(
            " AND NOT EXISTS (SELECT 1 FROM {$wpdb->termmeta} ac_redirect WHERE ac_redirect.term_id = t.term_id AND ac_redirect.meta_key = %s AND ac_redirect.meta_value <> '')",
            self::META_KEY
        );
        // acecrawl-source-only:start
        // Our own installs also hold back terms whose old-name redirect has not been recovered yet.
        $clauses['where'] .= $wpdb->prepare(
            " AND (EXISTS (SELECT 1 FROM {$wpdb->termmeta} ac_owned WHERE ac_owned.term_id = t.term_id AND ac_owned.meta_key = %s)"
            . " OR EXISTS (SELECT 1 FROM {$wpdb->termmeta} ac_current WHERE ac_current.term_id = t.term_id AND ac_current.meta_key = %s)"
            . " OR NOT EXISTS (SELECT 1 FROM {$wpdb->termmeta} ac_old WHERE ac_old.term_id = t.term_id AND ac_old.meta_key = %s))",
            '_acecrawl_term_redirect_restore_v1', self::META_KEY, '_ace_seo_redirect'
        );
        // acecrawl-source-only:end
        return $clauses;
    }

    /**
     * Redirect the current taxonomy archive if a target is configured.
     */
    public function maybe_redirect() {
        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
            return;
        }

        if ( ! is_category() && ! is_tag() && ! is_tax() ) {
            return;
        }

        $term = get_queried_object();
        if ( ! $term instanceof WP_Term ) {
            return;
        }

        $target = $this->resolve_target( $term );
        if ( '' === $target ) {
            return;
        }

        $target = $this->carry_over_request( $target, $term );

        wp_safe_redirect( $target, 301 );
        exit;
    }

    /**
     * Turn the stored meta value into an absolute URL.
     *
     * Returns an empty string when nothing is configured, when the target
     * cannot be resolved, or when it would redirect the term to itself.
     */
    public function resolve_target( WP_Term $term ) {
        $raw = get_term_meta( $term->term_id, self::META_KEY, true );
        $raw = is_string( $raw ) ? trim( $raw ) : '';

        /**
         * Filter a term's redirect target before it is used.
         *
         * @param string  $raw  Stored meta value (term ID or absolute URL).
         * @param WP_Term $term The term being viewed.
         */
        $raw = (string) apply_filters( 'acecrawl_term_redirect_target', $raw, $term );

        if ( '' === $raw ) {
            return '';
        }

        if ( is_numeric( $raw ) ) {
            $target_id = (int) $raw;

            // Self-reference would loop forever.
            if ( $target_id === (int) $term->term_id ) {
                return '';
            }

            $target_term = get_term( $target_id, $term->taxonomy );
            if ( ! $target_term instanceof WP_Term ) {
                return '';
            }

            // Only follow a single hop: if the destination itself redirects,
            // the chain is a configuration mistake rather than something to
            // resolve at request time.
            $link = get_term_link( $target_term );

            return is_wp_error( $link ) ? '' : $this->normalise( $link );
        }

        $url = esc_url_raw( $raw );
        if ( '' === $url || ! wp_http_validate_url( $url ) ) {
            return '';
        }

        $url = $this->normalise( $url );

        // wp_safe_redirect() would quietly send an off-site target to wp-admin
        // instead, so refuse it here rather than redirecting somewhere the
        // author plainly did not mean. Sites that genuinely want an external
        // target can permit the host via allowed_redirect_hosts.
        if ( '' === wp_validate_redirect( $url, '' ) ) {
            return '';
        }

        // Plain-query aliases can point back to this archive even when the site's
        // canonical term link uses pretty permalinks.
        $target_parts = wp_parse_url( $url ); $home_parts = wp_parse_url( home_url( '/' ) );
        $target_port = $target_parts['port'] ?? null; $home_port = $home_parts['port'] ?? null;
        if ( in_array( $target_port, array( 80, 443 ), true ) ) { $target_port = null; }
        if ( in_array( $home_port, array( 80, 443 ), true ) ) { $home_port = null; }
        if ( is_array( $target_parts ) && is_array( $home_parts )
            && strtolower( $target_parts['host'] ?? '' ) === strtolower( $home_parts['host'] ?? '' )
            && $target_port === $home_port ) {
            $target_args = array(); wp_parse_str( $target_parts['query'] ?? '', $target_args );
            $same_id = ( 'category' === $term->taxonomy && isset( $target_args['cat'] ) && is_scalar( $target_args['cat'] ) && ctype_digit( (string) $target_args['cat'] ) && (int) $target_args['cat'] === (int) $term->term_id )
                || ( 'post_tag' === $term->taxonomy && isset( $target_args['tag_id'] ) && is_scalar( $target_args['tag_id'] ) && ctype_digit( (string) $target_args['tag_id'] ) && (int) $target_args['tag_id'] === (int) $term->term_id );
            $taxonomy = get_taxonomy( $term->taxonomy );
            $slug_vars = array();
            if ( 'category' === $term->taxonomy ) { $slug_vars[] = 'category_name'; }
            if ( 'post_tag' === $term->taxonomy ) { $slug_vars[] = 'tag'; }
            if ( $taxonomy && ! empty( $taxonomy->query_var ) && is_string( $taxonomy->query_var ) ) { $slug_vars[] = $taxonomy->query_var; }
            if ( isset( $target_args['taxonomy'] ) && $term->taxonomy === $target_args['taxonomy'] ) { $slug_vars[] = 'term'; }
            foreach ( $slug_vars as $var ) {
                if ( isset( $target_args[$var] ) && is_string( $target_args[$var] ) && basename( trim( $target_args[$var], '/' ) ) === $term->slug ) { $same_id = true; }
            }
            if ( $same_id ) { return ''; }
        }

        // Never redirect a term to the URL it is already serving.
        $current = get_term_link( $term );
        if ( ! is_wp_error( $current ) ) {
            $current = $this->normalise( $current );
            if ( untrailingslashit( $current ) === untrailingslashit( $url ) ) {
                return '';
            }
            // Extra tracking parameters do not make the same archive a safe destination.
            $current_parts = wp_parse_url( $current ); $target_parts = wp_parse_url( $url );
            $current_port = $current_parts['port'] ?? null; $target_port = $target_parts['port'] ?? null;
            if ( in_array( $current_port, array( 80, 443 ), true ) ) { $current_port = null; }
            if ( in_array( $target_port, array( 80, 443 ), true ) ) { $target_port = null; }
            if ( is_array( $current_parts ) && is_array( $target_parts )
                && strtolower( $current_parts['host'] ?? '' ) === strtolower( $target_parts['host'] ?? '' )
                && $current_port === $target_port
                && untrailingslashit( $current_parts['path'] ?? '/' ) === untrailingslashit( $target_parts['path'] ?? '/' ) ) {
                $route_keys = array( 'cat', 'category_name', 'tag', 'tag_id', 'taxonomy', 'term' );
                $taxonomy = get_taxonomy( $term->taxonomy );
                if ( $taxonomy && ! empty( $taxonomy->query_var ) && is_string( $taxonomy->query_var ) ) { $route_keys[] = $taxonomy->query_var; }
                $old_query = array(); $new_query = array();
                wp_parse_str( $current_parts['query'] ?? '', $old_query ); wp_parse_str( $target_parts['query'] ?? '', $new_query );
                $old_route = array_intersect_key( $old_query, array_flip( $route_keys ) );
                $new_route = array_intersect_key( $new_query, array_flip( $route_keys ) );
                ksort( $old_route ); ksort( $new_route );
                if ( $old_route === $new_route ) { return ''; }
            }
        }

        return $url;
    }

    /**
     * Tidy the path of a resolved URL.
     *
     * Shares the sitemap's normaliser so a term's redirect target and its
     * sitemap entry can never disagree about the same URL.
     */
    private function normalise( $url ) {
        if ( function_exists( 'acecrawl_sitemap_normalise_url' ) ) {
            return acecrawl_sitemap_normalise_url( $url );
        }

        return $url;
    }

    /**
     * Preserve pagination, feeds and the query string across the redirect.
     *
     * A request for /old/page/3/ lands on /new/page/3/ rather than dumping
     * every paged URL onto the destination's first page.
     */
    private function carry_over_request( $target, WP_Term $term ) {
        global $wp_rewrite;
        $pretty = $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks();
        $fragment = '';
        $hash = strpos( $target, '#' );
        if ( false !== $hash ) { $fragment = substr( $target, $hash ); $target = substr( $target, 0, $hash ); }
        $target_query = '';
        $question = strpos( $target, '?' );
        if ( false !== $question ) { $target_query = substr( $target, $question + 1 ); $target = substr( $target, 0, $question ); }
        $suffix = $pretty ? $this->archive_suffix( $term ) : '';
        if ( '' !== $suffix ) { $target = user_trailingslashit( trailingslashit( $target ) . $suffix ); }

        // Source routing identifies the old archive; carrying it to the destination can
        // override the destination (for example ?cat=9&cat=8) and cause a loop.
        $routing = array( 'cat', 'category_name', 'tag', 'tag_id', 'taxonomy', 'term' );
        $taxonomy = get_taxonomy( $term->taxonomy );
        if ( $taxonomy && ! empty( $taxonomy->query_var ) && is_string( $taxonomy->query_var ) ) { $routing[] = $taxonomy->query_var; }
        if ( $pretty && '' !== $suffix ) { $routing[] = 'paged'; $routing[] = 'feed'; }
        $pairs = '' === $target_query ? array() : explode( '&', $target_query );
        $target_keys = array();
        foreach ( $pairs as $pair ) { $target_keys[] = rawurldecode( str_replace( '+', ' ', explode( '=', $pair, 2 )[0] ) ); }
        $query = isset( $_SERVER['QUERY_STRING'] ) ? substr( esc_url_raw( '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) ), 1 ) : '';
        foreach ( '' === $query ? array() : explode( '&', $query ) as $pair ) {
            if ( '' === $pair ) { continue; }
            $key = rawurldecode( str_replace( '+', ' ', explode( '=', $pair, 2 )[0] ) );
            if ( ! in_array( $key, $routing, true ) && ! in_array( $key, $target_keys, true ) ) { $pairs[] = $pair; }
        }
        return $target . ( $pairs ? '?' . implode( '&', $pairs ) : '' ) . $fragment;
    }

    /**
     * The part of the request path that sits below the term archive itself.
     */
    private function archive_suffix( WP_Term $term ) {
        $parts = array();

        $paged = (int) get_query_var( 'paged' );
        if ( $paged > 1 ) {
            global $wp_rewrite;
            $base    = ( $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->pagination_base )
                ? $wp_rewrite->pagination_base
                : 'page';
            $parts[] = $base . '/' . $paged;
        }

        if ( is_feed() ) {
            $feed    = get_query_var( 'feed' );
            $feed    = is_string( $feed ) ? rawurlencode( sanitize_text_field( $feed ) ) : '';
            $parts[] = 'feed' . ( $feed && 'feed' !== $feed ? '/' . $feed : '' );
        }

        return implode( '/', $parts );
    }
}
