<?php
/**
 * Ace Sitemap Powertools (merged into Ace Crawl Enhancer).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/acecrawl-noindex-safety.php';

if ( ! defined( 'ACECRAWL_SITEMAP_POWERTOOLS_VERSION' ) ) {
    define( 'ACECRAWL_SITEMAP_POWERTOOLS_VERSION', '1.0.4' );
}

require_once __DIR__ . '/ace-sitemap-news-window.php';

function acecrawl_sitemap_default_options() {
    return array(
        'enable_custom_routes'     => 1,
        'serve_custom_routes'      => 1,
        'enable_news_provider'     => 1,
        'news_months'               => 0,
        'news_terms'           => array(),
        'enable_authors_provider'  => 1,
        'enable_categories_route'  => 1,
        'enable_tags_route'        => 1,
        'enable_custom_header'     => 1,
        'enable_index_link'        => 1,
        'enable_recent_marker'     => 1,
        'enable_legacy_redirects'  => 1,
        'disable_canonical_redirects' => 1,
        'post_max_urls'            => 250,
        'enable_sitemap_cache'     => 1,
        'enable_index_lastmod'     => 1,
        'sitemap_cache_ttl'        => 600,
        'excluded_sitemap_providers'   => array(),
        'excluded_sitemap_post_types'  => array(),
        'excluded_sitemap_taxonomies'  => array( 'ace_event' ),
        'sitemap_taxonomy_min_posts'   => array(),
        'enable_root_tag_archive_fallback' => 1,
        'enable_root_tag_links'           => 1,
        'enable_tag_base_redirect'        => 0,
    );
}

function acecrawl_sitemap_get_options() {
    $defaults = acecrawl_sitemap_default_options();
    $saved    = get_option( 'acecrawl_sitemap_options' );

    if ( ! is_array( $saved ) ) {
        $saved = array();
    }

    return array_merge( $defaults, $saved );
}

function acecrawl_sitemap_get_option( $key ) {
    $options = acecrawl_sitemap_get_options();

    return isset( $options[ $key ] ) ? $options[ $key ] : null;
}

function acecrawl_sitemap_has_redis_cache_plugin() {
    // acecrawl-source-only:start
    if ( defined( 'ACE_REDIS_CACHE_PLUGIN_FILE' ) || function_exists( 'ace_redis_cache' ) ) {
        return true;
    }
    // acecrawl-source-only:end
    return defined( 'ACEREDIS_CACHE_PLUGIN_FILE' ) || function_exists( 'aceredis_cache' ) || class_exists( 'AceMedia\\RedisCache\\AceRedisCache' );
}

function acecrawl_sitemap_redis_cache_available() {
    if ( ! acecrawl_sitemap_has_redis_cache_plugin() ) {
        return false;
    }

    if ( function_exists( 'wp_using_ext_object_cache' ) ) {
        return wp_using_ext_object_cache();
    }

    return true;
}

function acecrawl_sitemap_effective_post_max_urls() {
    $limit = (int) acecrawl_sitemap_get_option( 'post_max_urls' );

    if ( $limit < 1 ) {
        $limit = 250;
    }

    return max( 1, $limit );
}

function acecrawl_sitemap_is_enabled( $key ) {
    /**
     * Filter whether a Sitemap Powertools feature is on. Used to switch the whole
     * feature set off when the site discourages search engines.
     *
     * @param bool   $enabled Whether the feature is enabled by its saved option.
     * @param string $key     Feature key.
     */
    return (bool) apply_filters( 'acecrawl_sitemap_is_enabled', (bool) acecrawl_sitemap_get_option( $key ), $key );
}

function acecrawl_sitemap_excluded_sitemap_post_types() {
    $saved = acecrawl_sitemap_get_option( 'excluded_sitemap_post_types' );
    if ( ! is_array( $saved ) ) {
        $saved = array();
    }

    return (array) apply_filters(
        'acecrawl_sitemap_excluded_sitemap_post_types',
        array_values( array_unique( array_map( 'sanitize_key', $saved ) ) )
    );
}

function acecrawl_sitemap_excluded_sitemap_taxonomies() {
    $saved = acecrawl_sitemap_get_option( 'excluded_sitemap_taxonomies' );
    if ( ! is_array( $saved ) ) {
        $saved = array( 'ace_event' );
    }

    return (array) apply_filters(
        'acecrawl_sitemap_excluded_sitemap_taxonomies',
        array_values( array_unique( array_merge( array( 'post_format' ), array_map( 'sanitize_key', $saved ) ) ) )
    );
}

/**
 * Every taxonomy that can have a sitemap on this site: public, viewable, and not
 * post_format (which is always left out). Core taxonomies are included, so a site
 * can drop tags as easily as a plugin's taxonomy.
 *
 * @return array taxonomy => array( label, description, builtin )
 */
function acecrawl_sitemap_detected_sitemap_taxonomies() {
    $taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
    if ( ! is_array( $taxonomies ) ) {
        return array();
    }

    $items = array();
    foreach ( $taxonomies as $name => $object ) {
        if ( 'post_format' === $name || ! is_taxonomy_viewable( $object ) ) {
            continue;
        }

        $slug = $name;
        if ( isset( $object->rewrite['slug'] ) && is_string( $object->rewrite['slug'] ) ) {
            $slug = trim( $object->rewrite['slug'], '/' );
        }

        $items[ $name ] = array(
            'label'       => isset( $object->labels->name ) ? $object->labels->name : $name,
            'description' => 'Taxonomy slug: ' . $slug . ( $object->_builtin ? '' : ', added by a plugin or theme' ),
            'builtin'     => (bool) $object->_builtin,
        );
    }

    // Core taxonomies first, then the rest alphabetically.
    uksort( $items, function ( $a, $b ) use ( $items ) {
        if ( $items[ $a ]['builtin'] !== $items[ $b ]['builtin'] ) {
            return $items[ $a ]['builtin'] ? -1 : 1;
        }
        return strcmp( $a, $b );
    } );

    return $items;
}

/**
 * The taxonomies a news or content site usually wants out of its sitemaps: tags
 * (thin, numerous, overlapping) and anything a plugin or theme registered.
 * Categories stay in. Offered as a one-click preset in the settings; it is not
 * applied to a site on its own, so an existing site's sitemaps never change
 * until someone chooses to.
 *
 * @return string[]
 */
function acecrawl_sitemap_recommended_excluded_taxonomies() {
    $excluded = array( 'post_tag' );
    foreach ( acecrawl_sitemap_detected_sitemap_taxonomies() as $name => $item ) {
        if ( empty( $item['builtin'] ) ) {
            $excluded[] = $name;
        }
    }

    return (array) apply_filters( 'acecrawl_sitemap_recommended_excluded_taxonomies', array_values( array_unique( $excluded ) ) );
}

/**
 * The fewest published posts a term needs before it is listed in its taxonomy's
 * sitemap. 0 keeps core's behaviour (any term with at least one post).
 *
 * @param string $taxonomy Taxonomy name.
 * @return int
 */
function acecrawl_sitemap_taxonomy_min_posts( $taxonomy ) {
    $saved = acecrawl_sitemap_get_option( 'sitemap_taxonomy_min_posts' );
    $min   = is_array( $saved ) && isset( $saved[ $taxonomy ] ) ? (int) $saved[ $taxonomy ] : 0;

    return max( 0, (int) apply_filters( 'acecrawl_sitemap_taxonomy_min_posts', $min, $taxonomy ) );
}

/**
 * Carry the minimum post count into the term query core runs for a taxonomy
 * sitemap (and for its page count, which uses the same arguments).
 *
 * @param array  $args     WP_Term_Query arguments.
 * @param string $taxonomy Taxonomy name.
 * @return array
 */
function acecrawl_sitemap_taxonomy_query_args( $args, $taxonomy ) {
    $min = acecrawl_sitemap_taxonomy_min_posts( $taxonomy );
    if ( $min > 1 ) {
        $args['acecrawl_sitemap_min_posts'] = $min;
    }
    // Core uses these same arguments for URL lists and page counts.
    $args['acecrawl_sitemap_noindex_guard'] = true;
    $yoast = get_option( 'wpseo_taxonomy_meta', array() );
    $terms = is_array( $yoast ) && isset( $yoast[$taxonomy] ) && is_array( $yoast[$taxonomy] ) ? $yoast[$taxonomy] : array();
    $excluded = array();
    foreach ( $terms as $term_id => $metadata ) {
        $value = is_array( $metadata ) ? ( $metadata['wpseo_noindex'] ?? '' ) : '';
        if ( is_scalar( $value ) && 'noindex' === strtolower( trim( (string) $value ) ) && (int) $term_id > 0 ) { $excluded[] = (int) $term_id; }
    }
    if ( $excluded ) {
        $args['exclude'] = array_values( array_unique( array_merge( wp_parse_id_list( $args['exclude'] ?? array() ), $excluded ) ) );
    }
    return $args;
}
add_filter( 'wp_sitemaps_taxonomies_query_args', 'acecrawl_sitemap_taxonomy_query_args', 10, 2 );

/**
 * WP_Term_Query has no minimum count argument, so apply it as a WHERE on the
 * term_taxonomy count column, only for queries that carry our marker.
 *
 * @param array $pieces     Query clauses.
 * @param array $taxonomies Taxonomies.
 * @param array $args       Query arguments.
 * @return array
 */
function acecrawl_sitemap_taxonomy_min_posts_clause( $pieces, $taxonomies, $args ) {
    if ( ! empty( $args['acecrawl_sitemap_min_posts'] ) ) {
        $pieces['where'] .= ' AND tt.count >= ' . absint( $args['acecrawl_sitemap_min_posts'] );
    }

    return $pieces;
}
add_filter( 'terms_clauses', 'acecrawl_sitemap_taxonomy_min_posts_clause', 10, 3 );

/** Exclude a term if any current or legacy metadata row explicitly says noindex. */
function acecrawl_sitemap_taxonomy_noindex_clause( $pieces, $taxonomies, $args ) {
    global $wpdb;
    if ( ! empty( $args['acecrawl_sitemap_noindex_guard'] ) ) {
        $keys = acecrawl_noindex_term_keys();
        $pieces['where'] .= $wpdb->prepare(
            " AND NOT EXISTS (SELECT 1 FROM {$wpdb->termmeta} acecrawl_visibility WHERE acecrawl_visibility.term_id = t.term_id AND acecrawl_visibility.meta_key IN (" . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') AND acecrawl_visibility.meta_value = %s)',
            array_merge( $keys, array( 'noindex' ) )
        );
    }
    return $pieces;
}
add_filter( 'terms_clauses', 'acecrawl_sitemap_taxonomy_noindex_clause', 10, 3 );

/**
 * With a minimum in place a term enters or leaves the sitemap when its post
 * count crosses it, which is a count update rather than a term edit. Mark the
 * taxonomy's stored sitemap stale when that happens.
 *
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy name.
 */
function acecrawl_sitemap_taxonomy_count_changed( $tt_id, $taxonomy ) {
    if ( is_string( $taxonomy ) && function_exists( 'acecrawl_sitemap_gen_mark_dirty' ) && acecrawl_sitemap_taxonomy_min_posts( $taxonomy ) > 1 ) {
        acecrawl_sitemap_gen_mark_dirty( 'taxonomies:' . $taxonomy );
    }
}
add_action( 'edited_term_taxonomy', 'acecrawl_sitemap_taxonomy_count_changed', 10, 2 );

function acecrawl_sitemap_excluded_sitemap_providers() {
    $saved = acecrawl_sitemap_get_option( 'excluded_sitemap_providers' );
    if ( ! is_array( $saved ) ) {
        $saved = array();
    }

    return (array) apply_filters(
        'acecrawl_sitemap_excluded_sitemap_providers',
        array_values( array_unique( array_map( 'sanitize_key', $saved ) ) )
    );
}

function acecrawl_sitemap_detected_custom_providers() {
    if ( ! function_exists( 'wp_sitemaps_get_server' ) ) {
        return array();
    }

    $providers = wp_sitemaps_get_server()->registry->get_providers();
    if ( ! is_array( $providers ) ) {
        return array();
    }

    $items = array();
    foreach ( $providers as $name => $provider ) {
        if ( in_array( $name, array( 'posts', 'taxonomies', 'users', 'news', 'authors' ), true ) ) {
            continue;
        }

        $items[ $name ] = array(
            'label'       => $name,
            'description' => is_object( $provider ) ? get_class( $provider ) : 'Provider',
        );
    }

    ksort( $items );
    return $items;
}

function acecrawl_sitemap_detected_custom_post_types() {
    $post_types = get_post_types( array( 'public' => true ), 'objects' );
    if ( ! is_array( $post_types ) ) {
        return array();
    }

    $items = array();
    foreach ( $post_types as $name => $object ) {
        if ( in_array( $name, array( 'post', 'page', 'attachment' ), true ) ) {
            continue;
        }

        $slug = $name;
        if ( isset( $object->rewrite['slug'] ) && is_string( $object->rewrite['slug'] ) ) {
            $slug = trim( $object->rewrite['slug'], '/' );
        }

        $items[ $name ] = array(
            'label'       => isset( $object->labels->name ) ? $object->labels->name : $name,
            'description' => 'Post type slug: ' . $slug,
        );
    }

    ksort( $items );
    return $items;
}

function acecrawl_sitemap_detected_custom_taxonomies() {
    $taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
    if ( ! is_array( $taxonomies ) ) {
        return array();
    }

    $items = array();
    foreach ( $taxonomies as $name => $object ) {
        if ( in_array( $name, array( 'category', 'post_tag', 'post_format' ), true ) ) {
            continue;
        }

        $slug = $name;
        if ( isset( $object->rewrite['slug'] ) && is_string( $object->rewrite['slug'] ) ) {
            $slug = trim( $object->rewrite['slug'], '/' );
        }

        $items[ $name ] = array(
            'label'       => isset( $object->labels->name ) ? $object->labels->name : $name,
            'description' => 'Taxonomy slug: ' . $slug,
        );
    }

    ksort( $items );
    return $items;
}

function acecrawl_sitemap_can_use_root_level_tag_slug( $slug ) {
    $slug = sanitize_title( (string) $slug );
    if ( '' === $slug ) {
        return false;
    }

    if ( get_category_by_slug( $slug ) instanceof WP_Term ) {
        return false;
    }

    if ( get_page_by_path( $slug, OBJECT, 'page' ) ) {
        return false;
    }

    $post_types = get_post_types(
        array(
            'publicly_queryable' => true,
        ),
        'names'
    );
    unset( $post_types['attachment'] );

    if ( ! empty( $post_types ) && get_page_by_path( $slug, OBJECT, array_values( $post_types ) ) ) {
        return false;
    }

    return true;
}

function acecrawl_sitemap_resolve_root_slug_to_tag_archive( $query_vars ) {
    if ( is_admin() || ! acecrawl_sitemap_root_tag_archives_enabled() ) {
        return $query_vars;
    }

    // A query string only matters when it carries something WordPress itself would act on (?s=, ?p=,
    // ?preview= …). Tracking and cache-busting arguments (utm_*, fbclid, gclid) are not query vars, and
    // bailing on those 404'd every campaign link to a root-level tag.
    global $wp;
    $public_vars  = ( $wp instanceof WP && is_array( $wp->public_query_vars ) ) ? $wp->public_query_vars : array();
    $steering_get = array_diff( array_intersect( $public_vars, array_keys( AceCrawlInput::query( true ) ) ), array( 'paged' ) );
    if ( ! empty( $steering_get ) ) {
        return $query_vars;
    }

    $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
    if ( '' === $request_uri ) {
        return $query_vars;
    }

    $path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
    $path = trim( $path, '/' );
    if ( '' === $path ) {
        return $query_vars;
    }

    $home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
    $home_path = trim( $home_path, '/' );
    if ( '' !== $home_path ) {
        if ( $path === $home_path ) {
            $path = '';
        } elseif ( 0 === strpos( $path, $home_path . '/' ) ) {
            $path = substr( $path, strlen( $home_path ) + 1 );
        }
    }

    // /slug/ or its pagination, /slug/page/N/ — nothing deeper.
    $path_paged = 0;
    if ( preg_match( '#^([^/]+)/page/([0-9]+)$#', $path, $paged_match ) ) {
        $path       = $paged_match[1];
        $path_paged = absint( $paged_match[2] );
    }

    if ( '' === $path || false !== strpos( $path, '/' ) ) {
        return $query_vars;
    }

    $slug = sanitize_title( $path );
    if ( '' === $slug || in_array( $slug, array( 'tag', 'category' ), true ) ) {
        return $query_vars;
    }

    foreach ( array( 'tag', 'tag_id', 'taxonomy', 'term', 'post_type', 'attachment' ) as $key ) {
        if ( ! empty( $query_vars[ $key ] ) ) {
            return $query_vars;
        }
    }

    // A more specific rewrite rule (a plugin's own route, such as /results/ for racing results)
    // already mapped this path to a different page: that rule wins over a tag of the same slug.
    // WordPress's catch-all page rule maps /slug/ to pagename=slug, which still falls through.
    if ( ! empty( $query_vars['pagename'] ) && sanitize_title( basename( (string) $query_vars['pagename'] ) ) !== $slug ) {
        return $query_vars;
    }

    if ( ! acecrawl_sitemap_can_use_root_level_tag_slug( $slug ) ) {
        return $query_vars;
    }

    $tag = get_term_by( 'slug', $slug, 'post_tag' );
    if ( ! $tag || is_wp_error( $tag ) ) {
        return $query_vars;
    }

    $resolved = array( 'tag' => $slug );
    $paged = $path_paged ? $path_paged : absint( $query_vars['paged'] ?? 0 );
    if ( $paged > 1 ) {
        $resolved['paged'] = $paged;
    }

    return $resolved;
}
add_filter( 'request', 'acecrawl_sitemap_resolve_root_slug_to_tag_archive', 20 );

function acecrawl_sitemap_use_root_level_tag_links( $termlink, $term, $taxonomy ) {
    if ( 'post_tag' !== $taxonomy || ! $term instanceof WP_Term || ! acecrawl_sitemap_root_tag_links_enabled() ) {
        return $termlink;
    }

    if ( ! acecrawl_sitemap_can_use_root_level_tag_slug( $term->slug ) ) {
        return $termlink;
    }

    return home_url( user_trailingslashit( $term->slug ) );
}
add_filter( 'term_link', 'acecrawl_sitemap_use_root_level_tag_links', 20, 3 );

function acecrawl_sitemap_redirect_tag_base_to_root_slug() {
    if ( is_admin() || ! is_tag() || ! acecrawl_sitemap_tag_base_redirect_enabled() ) {
        return;
    }

    $term = get_queried_object();
    if ( ! $term instanceof WP_Term || empty( $term->slug ) ) {
        return;
    }

    if ( ! acecrawl_sitemap_can_use_root_level_tag_slug( $term->slug ) ) {
        return;
    }

    $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
    if ( '' === $request_uri ) {
        return;
    }

    $path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
    $path = trim( $path, '/' );

    $home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
    $home_path = trim( $home_path, '/' );
    if ( '' !== $home_path ) {
        if ( $path === $home_path ) {
            $path = '';
        } elseif ( 0 === strpos( $path, $home_path . '/' ) ) {
            $path = substr( $path, strlen( $home_path ) + 1 );
        }
    }

    $prefix = 'tag/' . $term->slug;
    if ( $path !== $prefix && 0 !== strpos( $path, $prefix . '/' ) ) {
        return;
    }

    $suffix = substr( $path, strlen( $prefix ) );
    if ( false === $suffix ) {
        $suffix = '';
    }

    $target = home_url( user_trailingslashit( $term->slug . ltrim( $suffix, '/' ) ) );
    $query_string = isset( $_SERVER['QUERY_STRING'] ) ? substr( esc_url_raw( '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) ), 1 ) : '';
    if ( '' !== $query_string ) {
        $target .= ( false === strpos( $target, '?' ) ? '?' : '&' ) . $query_string;
    }

    wp_safe_redirect( $target, 301 );
    exit;
}
add_action( 'template_redirect', 'acecrawl_sitemap_redirect_tag_base_to_root_slug', 1 );

function acecrawl_sitemap_register_settings() {
    register_setting( 'acecrawl_sitemap_powertools', 'acecrawl_sitemap_options', 'acecrawl_sitemap_sanitize_options' );

    add_settings_section(
        'acecrawl_sitemap_section_routing',
        'Clean URLs',
        '__return_false',
        'acecrawl-sitemap'
    );

    add_settings_field(
        'enable_custom_routes',
        'Clean sitemap URLs',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'enable_custom_routes',
            'label' => 'Enable clean sitemap URLs (e.g. /sitemap.xml, /news-1.xml).',
            'description' => acecrawl_sitemap_clean_urls_description(),
        )
    );

    add_settings_field(
        'serve_custom_routes',
        'Serve clean routes',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'serve_custom_routes',
            'label' => 'Serve clean routes directly (fallback if rewrites fail).',
        )
    );

    add_settings_field(
        'enable_legacy_redirects',
        'Legacy redirects',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'enable_legacy_redirects',
            'label' => 'Redirect legacy wp-sitemap URLs to clean URLs.',
        )
    );

    add_settings_field(
        'disable_canonical_redirects',
        'Disable canonical redirects',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'disable_canonical_redirects',
            'label' => 'Prevent canonical redirects for sitemap URLs.',
        )
    );

    add_settings_field(
        'enable_root_tag_archive_fallback',
        'Root Tag Archive Fallback',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'enable_root_tag_archive_fallback',
            'label' => 'Allow root-level tag archives like /slug/ when there is no slug collision.',
        )
    );

    add_settings_field(
        'enable_root_tag_links',
        'Root Tag Links',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'enable_root_tag_links',
            'label' => 'Generate root-level tag links when a tag slug is safe to use.',
        )
    );

    add_settings_field(
        'enable_tag_base_redirect',
        'Tag Base Redirect',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_routing',
        array(
            'key' => 'enable_tag_base_redirect',
            'label' => 'Redirect /tag/slug/ requests to /slug/ when the root-level route is safe.',
        )
    );

    add_settings_section(
        'acecrawl_sitemap_section_providers',
        'Clean URL Mapping',
        '__return_false',
        'acecrawl-sitemap'
    );

    add_settings_field(
        'enable_news_provider',
        'News URL',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_providers',
        array(
            'key' => 'enable_news_provider',
            'label' => 'Rename the posts sitemap URL to /news-*.xml (removes /posts-*.xml).',
        )
    );

    add_settings_field( 'news_months', 'News publication window', 'acecrawl_sitemap_field_number', 'acecrawl-sitemap', 'acecrawl_sitemap_section_providers',
        array( 'key' => 'news_months', 'label' => 'Calendar months. Zero keeps all publication dates.' ) );
    add_settings_field( 'news_terms', 'News age exceptions', 'acecrawl_news_terms_field', 'acecrawl-sitemap', 'acecrawl_sitemap_section_providers' );

    add_settings_field(
        'enable_authors_provider',
        'Authors URL',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_providers',
        array(
            'key' => 'enable_authors_provider',
            'label' => 'Rename the users sitemap URL to /authors-*.xml.',
        )
    );

    add_settings_field(
        'enable_categories_route',
        'Categories URL',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_providers',
        array(
            'key' => 'enable_categories_route',
            'label' => 'Rename the categories sitemap URL to /categories-*.xml.',
        )
    );

    add_settings_field(
        'enable_tags_route',
        'Tags URL',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_providers',
        array(
            'key' => 'enable_tags_route',
            'label' => 'Rename the tags sitemap URL to /tags-*.xml.',
        )
    );

    add_settings_section(
        'acecrawl_sitemap_section_display',
        'Styles & Display',
        '__return_false',
        'acecrawl-sitemap'
    );

    add_settings_field(
        'enable_custom_header',
        'Header branding',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_display',
        array(
            'key' => 'enable_custom_header',
            'label' => 'Show logo, title, and description in the XSL header.',
        )
    );

    add_settings_section(
        'acecrawl_sitemap_section_detected',
        'Detected Plugin Sitemaps',
        '__return_false',
        'acecrawl-sitemap'
    );

    add_settings_field(
        'excluded_sitemap_providers',
        'Third-Party Providers',
        'acecrawl_sitemap_field_detected_sitemaps',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_detected',
        array(
            'key' => 'excluded_sitemap_providers',
            'choices' => acecrawl_sitemap_detected_custom_providers(),
            'empty_label' => 'No third-party sitemap providers detected.',
        )
    );

    add_settings_field(
        'excluded_sitemap_taxonomies',
        'Custom Taxonomy Sitemaps',
        'acecrawl_sitemap_field_detected_sitemaps',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_detected',
        array(
            'key' => 'excluded_sitemap_taxonomies',
            'choices' => acecrawl_sitemap_detected_custom_taxonomies(),
            'empty_label' => 'No custom public taxonomies detected.',
        )
    );

    add_settings_field(
        'excluded_sitemap_post_types',
        'Custom Post Type Sitemaps',
        'acecrawl_sitemap_field_detected_sitemaps',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_detected',
        array(
            'key' => 'excluded_sitemap_post_types',
            'choices' => acecrawl_sitemap_detected_custom_post_types(),
            'empty_label' => 'No custom public post types detected.',
        )
    );

    add_settings_field(
        'enable_index_link',
        'Index link',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_display',
        array(
            'key' => 'enable_index_link',
            'label' => 'Show a link back to the sitemap index on sub-sitemaps.',
        )
    );

    add_settings_field(
        'enable_recent_marker',
        'Most recent marker',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_display',
        array(
            'key' => 'enable_recent_marker',
            'label' => 'Highlight page 1 as “most recent” when a sitemap has 5+ pages.',
        )
    );

    add_settings_section(
        'acecrawl_sitemap_section_performance',
        'Performance',
        '__return_false',
        'acecrawl-sitemap'
    );

    add_settings_field(
        'post_max_urls',
        'Post URLs per sitemap',
        'acecrawl_sitemap_field_number',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_performance',
        array(
            'key' => 'post_max_urls',
            'label' => 'Max URLs per posts sitemap. Uses a safe default of 250 when empty or set below 1.',
            'min' => 1,
        )
    );

    add_settings_field(
        'enable_sitemap_cache',
        'Enable sitemap cache',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_performance',
        array(
            'key' => 'enable_sitemap_cache',
            'label' => 'Cache sitemap index and sitemap pages for faster cold loads.',
        )
    );

    add_settings_field(
        'enable_index_lastmod',
        'Index lastmod',
        'acecrawl_sitemap_field_checkbox',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_performance',
        array(
            'key' => 'enable_index_lastmod',
            'label' => 'Include lastmod in sitemap index entries (posts/pages/news only).',
        )
    );

    add_settings_field(
        'sitemap_cache_ttl',
        'Sitemap cache TTL (seconds)',
        'acecrawl_sitemap_field_number',
        'acecrawl-sitemap',
        'acecrawl_sitemap_section_performance',
        array(
            'key' => 'sitemap_cache_ttl',
            'label' => 'Cache duration for sitemap index and pages (min 60 seconds).',
            'min' => 60,
        )
    );
}
add_action( 'admin_init', 'acecrawl_sitemap_register_settings' );

function acecrawl_sitemap_sanitize_options( $input ) {
    $input     = is_array( $input ) ? $input : array();
    $defaults  = acecrawl_sitemap_default_options();
    $checkboxes = array(
        'enable_custom_routes',
        'serve_custom_routes',
        'enable_news_provider',
        'enable_authors_provider',
        'enable_categories_route',
        'enable_tags_route',
        'enable_custom_header',
        'enable_index_link',
        'enable_recent_marker',
        'enable_legacy_redirects',
        'disable_canonical_redirects',
        'enable_sitemap_cache',
        'enable_index_lastmod',
        'enable_root_tag_archive_fallback',
        'enable_root_tag_links',
        'enable_tag_base_redirect',
    );
    $integers = array( 'post_max_urls', 'sitemap_cache_ttl' );
    $arrays = array(
        'excluded_sitemap_providers',
        'excluded_sitemap_post_types',
        'excluded_sitemap_taxonomies',
    );

    $output = array();

    $previous = acecrawl_sitemap_get_options();
    $months = filter_var( $input['news_months'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 1200 ) ) );
    $output['news_months'] = false === $months ? $previous['news_months'] : $months;
    $output['news_terms'] = $previous['news_terms'];
    foreach ( acecrawl_news_taxonomies() as $taxonomy => $object ) {
        $submitted = $input['news_terms'][ $taxonomy ] ?? null;
        if ( ! is_array( $submitted ) ) {
            continue;
        }
        $terms = array();
        foreach ( $submitted as $value ) {
            if ( is_scalar( $value ) && ctype_digit( (string) $value ) && (int) $value > 0 && get_term( (int) $value, $taxonomy ) instanceof WP_Term ) {
                $terms[] = (int) $value;
            }
        }
        $output['news_terms'][ $taxonomy ] = array_values( array_unique( $terms ) );
    }

    foreach ( $checkboxes as $key ) {
        $output[ $key ] = ! empty( $input[ $key ] ) ? 1 : 0;
    }

    foreach ( $integers as $key ) {
        $value = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? absint( $input[ $key ] ) : 0;
        $output[ $key ] = $value;
    }
    // The sitemap protocol allows 50,000 URLs a file; 0 keeps the default. The cache lasts from a minute to a year.
    $output['post_max_urls']     = min( 50000, $output['post_max_urls'] );
    $output['sitemap_cache_ttl'] = max( 60, min( YEAR_IN_SECONDS, $output['sitemap_cache_ttl'] ) );

    if ( ! acecrawl_sitemap_has_redis_cache_plugin() ) {
        $output['enable_sitemap_cache'] = 0;
    }

    foreach ( $arrays as $key ) {
        $values = isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? $input[ $key ] : array();
        $output[ $key ] = array_values( array_unique( array_map( 'sanitize_key', $values ) ) );
    }

    $output['sitemap_taxonomy_min_posts'] = array();
    if ( isset( $input['sitemap_taxonomy_min_posts'] ) && is_array( $input['sitemap_taxonomy_min_posts'] ) ) {
        foreach ( $input['sitemap_taxonomy_min_posts'] as $taxonomy => $min ) {
            $taxonomy = sanitize_key( $taxonomy );
            $min      = is_scalar( $min ) ? absint( $min ) : 0;
            if ( '' !== $taxonomy && $min > 1 ) {
                $output['sitemap_taxonomy_min_posts'][ $taxonomy ] = min( $min, 100000 );
            }
        }
    }

    $detected_toggle_map = array(
        'excluded_sitemap_providers'  => 'providers',
        'excluded_sitemap_post_types' => 'post_types',
        'excluded_sitemap_taxonomies' => 'taxonomies',
    );

    foreach ( $detected_toggle_map as $option_key => $detected_plural ) {
        $detected_key = 'detected_sitemap_' . $detected_plural;
        $enabled_key  = 'enabled_sitemap_' . $detected_plural;
        $detected     = isset( $input[ $detected_key ] ) && is_array( $input[ $detected_key ] ) ? array_values( array_unique( array_map( 'sanitize_key', $input[ $detected_key ] ) ) ) : array();
        $enabled      = isset( $input[ $enabled_key ] ) && is_array( $input[ $enabled_key ] ) ? array_values( array_unique( array_map( 'sanitize_key', $input[ $enabled_key ] ) ) ) : array();

        if ( ! empty( $detected ) ) {
            $output[ $option_key ] = array_values( array_diff( $detected, $enabled ) );
        }
    }

    return array_merge( $defaults, $output );
}

function acecrawl_sitemap_route_description( $route ) {
    $provider = isset( $route['provider'] ) ? $route['provider'] : '';
    $subtype  = isset( $route['subtype'] ) ? $route['subtype'] : '';

    if ( 'news' === $provider ) {
        return 'posts (news)';
    }

    if ( 'authors' === $provider ) {
        return 'authors (users)';
    }

    if ( 'taxonomies' === $provider ) {
        if ( $subtype ) {
            $source   = in_array( $subtype, array( 'category', 'post_tag' ), true ) ? '' : ' (plugin)';
            return 'taxonomy: ' . $subtype . $source;
        }
        return 'taxonomy';
    }

    if ( 'posts' === $provider ) {
        if ( $subtype ) {
            $source    = in_array( $subtype, array( 'post', 'page' ), true ) ? '' : ' (plugin)';
            return 'post type: ' . $subtype . $source;
        }
        return 'posts';
    }

    return $subtype ? $provider . ': ' . $subtype : $provider;
}

function acecrawl_sitemap_root_tag_archives_enabled() {
    return (bool) acecrawl_sitemap_get_option( 'enable_root_tag_archive_fallback' );
}

function acecrawl_sitemap_root_tag_links_enabled() {
    return (bool) acecrawl_sitemap_get_option( 'enable_root_tag_links' );
}

function acecrawl_sitemap_tag_base_redirect_enabled() {
    return (bool) acecrawl_sitemap_get_option( 'enable_tag_base_redirect' );
}

function acecrawl_sitemap_clean_urls_description() {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) ) {
        return '<p class="description">Enable clean URLs to show the active route list.</p>';
    }

    $routes = acecrawl_sitemap_custom_routes();
    if ( empty( $routes ) ) {
        return '<p class="description">No clean URL routes are currently active.</p>';
    }

    $items = array();
    foreach ( $routes as $slug => $route ) {
        $description = acecrawl_sitemap_route_description( $route );
        $items[] = '<li><code>/' . esc_html( $slug ) . '-1.xml</code> → ' . esc_html( $description ) . '</li>';
    }

    $html  = '<p class="description">Active clean URL routes:</p>';
    $html .= '<ul class="ace-sitemap-powertools-route-list">' . implode( '', $items ) . '</ul>';

    if ( function_exists( 'wp_sitemaps_get_server' ) ) {
        $providers = wp_sitemaps_get_server()->registry->get_providers();
    } else {
        $providers = array();
    }

    $mapped_providers = array();
    foreach ( $routes as $route ) {
        if ( isset( $route['provider'] ) ) {
            $mapped_providers[] = $route['provider'];
        }
    }
    $mapped_providers = array_unique( $mapped_providers );

    $excluded_slugs = apply_filters(
        'acecrawl_sitemap_excluded_clean_slugs',
        array( 'popular' )
    );
    $excluded_post_types = acecrawl_sitemap_excluded_sitemap_post_types();
    $excluded_taxonomies = acecrawl_sitemap_excluded_sitemap_taxonomies();
    $excluded_providers  = acecrawl_sitemap_excluded_sitemap_providers();

    $core = array( 'posts', 'taxonomies', 'users' );
    $extra = array();
    $extra_provider_names = array();
    foreach ( $providers as $name => $provider ) {
        if ( in_array( $name, $core, true ) ) {
            continue;
        }
        if ( in_array( $name, $mapped_providers, true ) ) {
            continue;
        }
        $class = is_object( $provider ) ? get_class( $provider ) : 'Unknown';
        $extra_provider_names[] = $name;
        $extra[] = '<li><strong>' . esc_html( $name ) . '</strong> (plugin) <code>' . esc_html( $class ) . '</code></li>';
    }

    $forced_extra = array();
    if ( in_array( 'acemedia_glossary', $excluded_post_types, true ) ) {
        $forced_extra['glossary'] = '<li><strong>glossary</strong> (plugin) <code>/glossary-1.xml</code> <code>post type: acemedia_glossary</code></li>';
    }
    if ( in_array( 'popular', $excluded_slugs, true ) ) {
        $forced_extra['popular'] = '<li><strong>popular</strong> (plugin) <code>/popular-1.xml</code></li>';
    }

    foreach ( $forced_extra as $name => $html_line ) {
        if ( ! in_array( $name, $extra_provider_names, true ) ) {
            $extra_provider_names[] = $name;
            $extra[] = $html_line;
        }
    }

    if ( $extra ) {
        $html .= '<p class="description">Other non-core sitemap providers (not mapped to clean URLs):</p>';
        $html .= '<ul class="ace-sitemap-powertools-route-list">' . implode( '', $extra ) . '</ul>';
    }

    $excluded_items = array();
    foreach ( $excluded_slugs as $slug ) {
        $skip = false;
        foreach ( $extra_provider_names as $provider_name ) {
            if ( $provider_name === $slug || false !== strpos( $provider_name, $slug ) || false !== strpos( $slug, $provider_name ) ) {
                $skip = true;
                break;
            }
        }
        if ( $skip ) {
            continue;
        }
        $excluded_items[] = '<li><code>/' . esc_html( $slug ) . '-1.xml</code></li>';
    }

    foreach ( $excluded_post_types as $post_type ) {
        $post_type_object = get_post_type_object( $post_type );
        $slug = $post_type;
        if ( $post_type_object && isset( $post_type_object->rewrite['slug'] ) && is_string( $post_type_object->rewrite['slug'] ) ) {
            $slug = trim( $post_type_object->rewrite['slug'], '/' );
        }
        if ( in_array( $slug, $excluded_slugs, true ) ) {
            continue;
        }
        $skip = false;
        foreach ( $extra_provider_names as $provider_name ) {
            if ( $provider_name === $post_type || $provider_name === $slug || false !== strpos( $provider_name, $slug ) || false !== strpos( $slug, $provider_name ) ) {
                $skip = true;
                break;
            }
        }
        if ( $skip ) {
            continue;
        }
        $excluded_items[] = '<li><code>/' . esc_html( $slug ) . '-1.xml</code> (post type: ' . esc_html( $post_type ) . ')</li>';
    }

    foreach ( $excluded_taxonomies as $taxonomy ) {
        $taxonomy_object = get_taxonomy( $taxonomy );
        if ( ! $taxonomy_object ) {
            continue;
        }

        $slug = $taxonomy;
        if ( isset( $taxonomy_object->rewrite['slug'] ) && is_string( $taxonomy_object->rewrite['slug'] ) ) {
            $slug = trim( $taxonomy_object->rewrite['slug'], '/' );
        }

        $excluded_items[] = '<li><code>/' . esc_html( $slug ) . '-1.xml</code> (taxonomy: ' . esc_html( $taxonomy ) . ')</li>';
    }

    foreach ( $excluded_providers as $provider_name ) {
        $excluded_items[] = '<li><strong>' . esc_html( $provider_name ) . '</strong> (provider disabled)</li>';
    }

    if ( $excluded_items ) {
        $html .= '<p class="description">Plugin-managed sitemap routes (excluded from clean URLs):</p>';
        $html .= '<ul class="ace-sitemap-powertools-route-list">' . implode( '', $excluded_items ) . '</ul>';
    }

    return $html;
}

function acecrawl_sitemap_field_checkbox( $args ) {
    $options = acecrawl_sitemap_get_options();
    $key     = $args['key'];
    $label   = isset( $args['label'] ) ? $args['label'] : '';
    $description = isset( $args['description'] ) ? $args['description'] : '';
    $value   = ! empty( $options[ $key ] );

    echo '<label>';
    echo '<input type="checkbox" name="acecrawl_sitemap_options[' . esc_attr( $key ) . ']" value="1" ' . checked( $value, true, false ) . ' />';
    echo ' ' . esc_html( $label ) . '</label>';
    if ( $description ) {
        echo wp_kses_post( $description );
    }
}

function acecrawl_sitemap_field_number( $args ) {
    $options = acecrawl_sitemap_get_options();
    $key     = $args['key'];
    $label   = isset( $args['label'] ) ? $args['label'] : '';
    $min     = isset( $args['min'] ) ? (int) $args['min'] : 0;
    $value   = isset( $options[ $key ] ) ? (int) $options[ $key ] : 0;

    echo '<input type="number" name="acecrawl_sitemap_options[' . esc_attr( $key ) . ']" min="' . esc_attr( $min ) . '" value="' . esc_attr( $value ) . '" />';
    if ( $label ) {
        echo '<p class="description">' . esc_html( $label ) . '</p>';
    }
}

function acecrawl_sitemap_field_detected_sitemaps( $args ) {
    $options     = acecrawl_sitemap_get_options();
    $key         = $args['key'];
    $choices     = isset( $args['choices'] ) && is_array( $args['choices'] ) ? $args['choices'] : array();
    $empty_label = isset( $args['empty_label'] ) ? $args['empty_label'] : 'No items detected.';
    $excluded    = isset( $options[ $key ] ) && is_array( $options[ $key ] ) ? array_map( 'sanitize_key', $options[ $key ] ) : array();

    if ( empty( $choices ) ) {
        echo '<p class="description">' . esc_html( $empty_label ) . '</p>';
        return;
    }

    foreach ( $choices as $value => $choice ) {
        $label       = isset( $choice['label'] ) ? $choice['label'] : $value;
        $description = isset( $choice['description'] ) ? $choice['description'] : '';
        $checked     = ! in_array( sanitize_key( $value ), $excluded, true );

        echo '<label style="display:block;margin-bottom:8px;">';
        echo '<input type="checkbox" name="acecrawl_sitemap_options[' . esc_attr( $key ) . '][]" value="' . esc_attr( $value ) . '" ' . checked( $checked, true, false ) . ' />';
        echo ' ' . esc_html( $label );
        if ( $description ) {
            echo ' <span class="description">(' . esc_html( $description ) . ')</span>';
        }
        echo '</label>';
    }

    echo '<p class="description">Unchecked items will be excluded from the sitemap index and sitemap routes.</p>';
}

function acecrawl_sitemap_render_settings_page() {
    echo '<div class="wrap">';
    echo '<h1>Ace Sitemap Powertools</h1>';
    echo '<p>Configure clean sitemap URLs and output. After changing routes, re-save permalinks to flush rewrite rules.</p>';
    echo '<form method="post" action="options.php">';
    settings_fields( 'acecrawl_sitemap_powertools' );
    do_settings_sections( 'acecrawl-sitemap' );
    submit_button();
    echo '</form>';

    acecrawl_sitemap_gen_render_status_panel();
    echo '</div>';
}

function acecrawl_sitemap_get_provider() {
    if ( ! class_exists( 'WP_Sitemaps_Posts' ) ) {
        return null;
    }

    if ( ! class_exists( 'AceCrawl_News_Posts_Sitemaps_Provider' ) ) {
        class AceCrawl_News_Posts_Sitemaps_Provider extends WP_Sitemaps_Posts {
            public function __construct() {
                parent::__construct();
                $this->name = 'news';
            }

            public function get_sitemap_type_data() {
                $pages = $this->get_max_num_pages( 'post' );
                if ( $pages < 1 ) {
                    return array();
                }

                return array(
                    array(
                        'name'  => '',
                        'pages' => $pages,
                    ),
                );
            }

            public function get_object_subtypes() {
                $post_type = get_post_type_object( 'post' );
                if ( ! $post_type || ! is_post_type_viewable( $post_type ) ) {
                    return array();
                }

                return array( 'post' => $post_type );
            }

            public function get_url_list( $page_num, $object_subtype = '' ) {
                $ids = acecrawl_news_window_ids();
                if ( null !== $ids ) {
                    $size = acecrawl_sitemap_effective_post_max_urls();
                    return acecrawl_sitemap_build_posts_sitemap_url_list( 'post', $page_num, array_slice( $ids, ( max( 1, (int) $page_num ) - 1 ) * $size, $size ) );
                }
                add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'news_query_args' ), 20, 2 );
                $list = parent::get_url_list( $page_num, 'post' );
                remove_filter( 'wp_sitemaps_posts_query_args', array( $this, 'news_query_args' ), 20 );
                return $list;
            }

            public function get_max_num_pages( $object_subtype = '' ) {
                $ids = acecrawl_news_window_ids();
                if ( null !== $ids ) {
                    return (int) ceil( count( $ids ) / acecrawl_sitemap_effective_post_max_urls() );
                }
                add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'news_query_args' ), 20, 2 );
                $pages = parent::get_max_num_pages( 'post' );
                remove_filter( 'wp_sitemaps_posts_query_args', array( $this, 'news_query_args' ), 20 );
                return $pages;
            }

            /**
             * The news sitemap's query, separately from the regular posts sitemap's: a post kept out
             * of the news feed (retention) is still listed in the regular one.
             */
            public function news_query_args( $args, $post_type ) {
                return 'post' === $post_type ? (array) apply_filters( 'acecrawl_sitemap_news_query_args', $args ) : $args;
            }
        }
    }

    return new AceCrawl_News_Posts_Sitemaps_Provider();
}

function acecrawl_sitemap_register_news_provider( $wp_sitemaps ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        return;
    }

    $provider = acecrawl_sitemap_get_provider();
    if ( ! $provider ) {
        return;
    }

    $wp_sitemaps->registry->add_provider( 'news', $provider );
}
add_action( 'wp_sitemaps_init', 'acecrawl_sitemap_register_news_provider' );

function acecrawl_sitemap_custom_routes() {
    static $blogs = array();
    $blog_id = get_current_blog_id();
    if ( ! array_key_exists( $blog_id, $blogs ) ) {
        $blogs[ $blog_id ] = null;
    }
    $cache =& $blogs[ $blog_id ];

    if ( null !== $cache ) {
        return $cache;
    }

    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) ) {
        $cache = array();
        return $cache;
    }

    $excluded_slugs = apply_filters(
        'acecrawl_sitemap_excluded_clean_slugs',
        array( 'popular' )
    );
    $excluded_post_types = acecrawl_sitemap_excluded_sitemap_post_types();
    $excluded_taxonomies = acecrawl_sitemap_excluded_sitemap_taxonomies();

    $routes = array();

    if ( acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        $routes['news'] = array( 'provider' => 'news', 'subtype' => '' );
    } else {
        $routes['posts'] = array( 'provider' => 'posts', 'subtype' => 'post' );
    }

    if ( acecrawl_sitemap_is_enabled( 'enable_authors_provider' ) ) {
        $routes['authors'] = array( 'provider' => 'authors', 'subtype' => '' );
    }

    // An excluded taxonomy gets no clean route either: it would only answer an empty sitemap.
    if ( acecrawl_sitemap_is_enabled( 'enable_categories_route' ) && ! in_array( 'category', $excluded_taxonomies, true ) ) {
        $routes['categories'] = array( 'provider' => 'taxonomies', 'subtype' => 'category' );
    }

    if ( acecrawl_sitemap_is_enabled( 'enable_tags_route' ) && ! in_array( 'post_tag', $excluded_taxonomies, true ) ) {
        $routes['tags'] = array( 'provider' => 'taxonomies', 'subtype' => 'post_tag' );
    }

    $taxonomies = get_taxonomies(
        array(
            'public' => true,
        ),
        'objects'
    );

    foreach ( $taxonomies as $taxonomy => $taxonomy_object ) {
        if ( in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
            continue;
        }

        if ( in_array( $taxonomy, $excluded_taxonomies, true ) ) {
            continue;
        }

        $slug = $taxonomy;
        if ( isset( $taxonomy_object->rewrite['slug'] ) && is_string( $taxonomy_object->rewrite['slug'] ) ) {
            $slug = $taxonomy_object->rewrite['slug'];
        }

        $slug = trim( (string) $slug, '/' );
        if ( '' === $slug || isset( $routes[ $slug ] ) || in_array( $slug, $excluded_slugs, true ) ) {
            continue;
        }

        $routes[ $slug ] = array(
            'provider' => 'taxonomies',
            'subtype'  => $taxonomy,
        );
    }

    $post_types = get_post_types( array( 'public' => true ), 'objects' );
    unset( $post_types['attachment'] );
    if ( acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        unset( $post_types['post'] );
    }

    foreach ( $post_types as $post_type => $post_type_object ) {
        if ( in_array( $post_type, $excluded_post_types, true ) ) {
            continue;
        }

        $slug = $post_type;
        $subtype = $post_type;
        if ( isset( $post_type_object->rewrite['slug'] ) && is_string( $post_type_object->rewrite['slug'] ) ) {
            $slug = $post_type_object->rewrite['slug'];
        }

        if ( 'page' === $post_type ) {
            $slug = 'pages';
        }

        if ( 'acemedia_glossary' === $post_type ) {
            $subtype = 'glossary';
        }

        $slug = trim( $slug, '/' );
        if ( ! $slug || isset( $routes[ $slug ] ) || in_array( $slug, $excluded_slugs, true ) ) {
            continue;
        }

        $routes[ $slug ] = array( 'provider' => 'posts', 'subtype' => $subtype );
    }

    foreach ( $excluded_slugs as $slug ) {
        if ( isset( $routes[ $slug ] ) ) {
            unset( $routes[ $slug ] );
        }
    }

    $cache = apply_filters( 'acecrawl_sitemap_custom_routes', $routes );
    return $cache;
}

function acecrawl_sitemap_add_rewrite_rules() {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) ) {
        return;
    }

    add_rewrite_rule( '^sitemap\\.xml$', 'index.php?sitemap=index', 'top' );
    add_rewrite_rule( '^sitemap\\.xsl$', 'index.php?sitemap-stylesheet=sitemap', 'top' );
    add_rewrite_rule( '^sitemap-index\\.xsl$', 'index.php?sitemap-stylesheet=index', 'top' );

    $routes = acecrawl_sitemap_custom_routes();
    foreach ( $routes as $slug => $route ) {
        $slug = trim( (string) $slug, '/' );
        if ( '' === $slug ) {
            continue;
        }

        $pattern = preg_quote( $slug, '~' );
        $query   = 'index.php?sitemap=' . $route['provider'] . '&paged=$matches[1]';
        if ( ! empty( $route['subtype'] ) ) {
            $query .= '&sitemap-subtype=' . $route['subtype'];
        }

        add_rewrite_rule( '^' . $pattern . '\\.xml$', 'index.php?sitemap=' . $route['provider'] . '&paged=1' . ( ! empty( $route['subtype'] ) ? '&sitemap-subtype=' . $route['subtype'] : '' ), 'top' );
        add_rewrite_rule( '^' . $pattern . '-([0-9]+)\\.xml$', $query, 'top' );
        add_rewrite_rule( '^' . $pattern . '-([0-9]+)$', $query, 'top' );
    }
}
add_action( 'init', 'acecrawl_sitemap_add_rewrite_rules' );

function acecrawl_sitemap_get_cache_version() {
    $version = 0;

    if ( acecrawl_sitemap_redis_cache_available() ) {
        $version = (int) wp_cache_get( 'acecrawl_sitemap_cache_version', 'acecrawl_sitemap_meta' );
        if ( $version < 1 ) {
            $version = 1;
            wp_cache_set( 'acecrawl_sitemap_cache_version', $version, 'acecrawl_sitemap_meta' );
        }
    } else {
        $version = (int) get_option( 'acecrawl_sitemap_cache_version', 1 );
    }

    return $version > 0 ? $version : 1;
}

function acecrawl_sitemap_bump_cache_version() {
    if ( acecrawl_sitemap_redis_cache_available() ) {
        $version = (int) wp_cache_incr( 'acecrawl_sitemap_cache_version', 1, 'acecrawl_sitemap_meta' );
        if ( $version < 1 ) {
            $current = acecrawl_sitemap_get_cache_version();
            wp_cache_set( 'acecrawl_sitemap_cache_version', $current + 1, 'acecrawl_sitemap_meta' );
        }
        return;
    }

    $version = acecrawl_sitemap_get_cache_version();
    update_option( 'acecrawl_sitemap_cache_version', $version + 1 );
}

/** Noindex changes invalidate object-cache lists immediately, including direct metadata edits. */
function acecrawl_sitemap_on_noindex_meta_change( $meta_id, $post_id, $meta_key, $meta_value ) {
    if ( in_array( $meta_key, array_merge( acecrawl_noindex_post_keys(), acecrawl_noindex_post_advanced_keys() ), true ) ) {
        acecrawl_sitemap_bump_cache_version();
    }
}
add_action( 'added_post_meta', 'acecrawl_sitemap_on_noindex_meta_change', 10, 4 );
add_action( 'updated_post_meta', 'acecrawl_sitemap_on_noindex_meta_change', 10, 4 );
add_action( 'deleted_post_meta', 'acecrawl_sitemap_on_noindex_meta_change', 10, 4 );

/** Term visibility changes also invalidate object-cached taxonomy lists. */
function acecrawl_sitemap_on_term_noindex_meta_change( $meta_id, $term_id, $meta_key, $meta_value ) {
    if ( in_array( $meta_key, acecrawl_noindex_term_keys(), true ) ) { acecrawl_sitemap_bump_cache_version(); }
}
add_action( 'added_term_meta', 'acecrawl_sitemap_on_term_noindex_meta_change', 10, 4 );
add_action( 'updated_term_meta', 'acecrawl_sitemap_on_term_noindex_meta_change', 10, 4 );
add_action( 'deleted_term_meta', 'acecrawl_sitemap_on_term_noindex_meta_change', 10, 4 );

/** Identify only the Yoast taxonomy settings that suppress indexing. */
function acecrawl_sitemap_yoast_noindex_set( $value ) {
    $found = array();
    foreach ( is_array( $value ) ? $value : array() as $taxonomy => $terms ) {
        if ( ! is_string( $taxonomy ) || ! is_array( $terms ) ) { continue; }
        foreach ( $terms as $term_id => $metadata ) {
            $flag = is_array( $metadata ) ? ( $metadata['wpseo_noindex'] ?? '' ) : '';
            if ( (int) $term_id > 0 && is_scalar( $flag ) && 'noindex' === strtolower( trim( (string) $flag ) ) ) {
                $found[$taxonomy . ':' . (int) $term_id] = true;
            }
        }
    }
    ksort( $found );
    return $found;
}

/** Yoast stores taxonomy settings as one option, so an addition can affect many URLs. */
function acecrawl_sitemap_yoast_taxonomy_option_changed( $old, $new ) {
    $before = acecrawl_sitemap_yoast_noindex_set( $old );
    $after = acecrawl_sitemap_yoast_noindex_set( $new );
    if ( $before === $after ) { return; }
    acecrawl_sitemap_bump_cache_version();
    if ( array_diff_key( $after, $before ) && function_exists( 'acecrawl_sitemap_gen_hold_all' ) ) {
        acecrawl_sitemap_gen_hold_all();
    } elseif ( function_exists( 'acecrawl_sitemap_gen_mark_dirty' ) ) {
        acecrawl_sitemap_gen_mark_dirty( 'all' );
    }
}
add_action( 'update_option_wpseo_taxonomy_meta', 'acecrawl_sitemap_yoast_taxonomy_option_changed', 10, 2 );
add_action( 'add_option_wpseo_taxonomy_meta', function ( $option, $value ) { acecrawl_sitemap_yoast_taxonomy_option_changed( array(), $value ); }, 10, 2 );
add_action( 'delete_option_wpseo_taxonomy_meta', function () { acecrawl_sitemap_bump_cache_version(); if ( function_exists( 'acecrawl_sitemap_gen_mark_dirty' ) ) { acecrawl_sitemap_gen_mark_dirty( 'all' ); } } );

function acecrawl_sitemap_bump_cache_version_debounced( $scope ) {
    $scope = sanitize_key( (string) $scope );
    if ( '' === $scope ) {
        $scope = 'global';
    }

    // Keep this lease until expiry: it debounces repeated invalidations.
    if ( ! acecrawl_sitemap_lock_acquire( 'bump:' . $scope, 15 ) ) {
        return false;
    }
    acecrawl_sitemap_bump_cache_version();
    return true;
}

function acecrawl_sitemap_is_public_sitemap_post( $post ) {
    if ( ! ( $post instanceof WP_Post ) ) {
        return false;
    }

    $post_type_object = get_post_type_object( $post->post_type );
    if ( ! $post_type_object ) {
        return false;
    }

    return is_post_type_viewable( $post_type_object );
}

function acecrawl_sitemap_maybe_bump_cache_version_on_save( $post_id, $post, $update ) {
    if ( ! $update || ! ( $post instanceof WP_Post ) ) {
        return;
    }

    if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
        return;
    }

    if ( ! acecrawl_sitemap_is_public_sitemap_post( $post ) ) {
        return;
    }

    if ( 'publish' !== $post->post_status ) {
        return;
    }

    acecrawl_sitemap_bump_cache_version_debounced( 'save_post_' . (int) $post_id );
}

function acecrawl_sitemap_maybe_bump_cache_version_on_transition( $new_status, $old_status, $post ) {
    if ( ! ( $post instanceof WP_Post ) ) {
        return;
    }

    if ( wp_is_post_autosave( $post->ID ) || wp_is_post_revision( $post->ID ) ) {
        return;
    }

    if ( ! acecrawl_sitemap_is_public_sitemap_post( $post ) ) {
        return;
    }

    if ( $new_status === $old_status ) {
        return;
    }

    if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
        return;
    }

    acecrawl_sitemap_bump_cache_version_debounced( 'transition_post_' . (int) $post->ID );
}

function acecrawl_sitemap_maybe_bump_cache_version_on_delete( $post_id, $post ) {
    if ( ! ( $post instanceof WP_Post ) ) {
        return;
    }

    if ( ! acecrawl_sitemap_is_public_sitemap_post( $post ) ) {
        return;
    }

    if ( 'publish' !== $post->post_status ) {
        return;
    }

    acecrawl_sitemap_bump_cache_version_debounced( 'delete_post_' . (int) $post_id );
}

function acecrawl_sitemap_cache_get_stale( $key ) {
    $key = 'visibility-v3:' . $key;
    if ( ! acecrawl_sitemap_cache_enabled() ) {
        return null;
    }

    if ( acecrawl_sitemap_redis_cache_available() ) {
        $found  = false;
        $stale  = wp_cache_get( 'stale:' . $key, 'acecrawl_sitemap', false, $found );
        return $found ? $stale : null;
    }

    $option_key = acecrawl_sitemap_cache_option_key( $key );
    $stored     = get_option( $option_key );

    if ( ! is_array( $stored ) || ! array_key_exists( 'data', $stored ) ) {
        return null;
    }

    return $stored['data'];
}

function acecrawl_sitemap_cache_lock_key( $key ) {
    return 'acecrawl_sitemap_cache_lock_' . md5( (string) $key );
}

/**
 * Acquire a per-site lease, returning its owner token or false on contention/error.
 *
 * Use the options table's unique key on every installation, including those with a
 * persistent object cache. WordPress has no portable atomic cache compare/delete;
 * a cached get followed by delete can release a successor's lease. These private,
 * non-autoloaded rows are accessed only through SQL, never the options cache.
 * Database time avoids clock skew between PHP workers. An expired lease can be
 * replaced only by a conditional write; a failed database write never grants it.
 *
 * @param string $key Lease scope.
 * @param int    $ttl Lifetime in seconds (bounded to 1 second through 1 hour).
 * @return string|false Owner token, or false.
 */
function acecrawl_sitemap_lock_acquire( $key, $ttl ) {
    global $wpdb;

    if ( ! $wpdb ) {
        return false;
    }

    $name  = 'acecrawl_sitemap_lease_' . md5( (string) $key );
    $token = wp_generate_uuid4();
    $ttl   = max( 1, min( 3600, (int) $ttl ) );
    $rows  = $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, CONCAT(%s, ':', UNIX_TIMESTAMP() + %d), 'no')",
        $name, $token, $ttl
    ) );

    if ( false === $rows ) {
        return false;
    }
    if ( 1 === $rows ) {
        return $token;
    }

    if ( acecrawl_sitemap_db_is_sqlite() ) {
        // SQLite has no SUBSTRING_INDEX(): read the lease, check its expiry here, and take it over only if it is still the value read.
        $held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
        if ( ! is_string( $held ) || (int) substr( (string) strrchr( $held, ':' ), 1 ) > time() ) {
            return false;
        }
        $rows = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $token . ':' . ( time() + $ttl ), $name, $held
        ) );
        return 1 === $rows ? $token : false;
    }

    $rows = $wpdb->query( $wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = CONCAT(%s, ':', UNIX_TIMESTAMP() + %d) WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) <= UNIX_TIMESTAMP()",
        $token, $ttl, $name
    ) );
    return 1 === $rows ? $token : false;
}

/** Release only the lease held by this owner, even if it has since expired. */
function acecrawl_sitemap_lock_release( $key, $token ) {
    global $wpdb;

    if ( ! $wpdb || ! is_string( $token ) || '' === $token ) {
        return false;
    }

    if ( acecrawl_sitemap_db_is_sqlite() ) {
        return 1 === $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
            'acecrawl_sitemap_lease_' . md5( (string) $key ), $wpdb->esc_like( $token . ':' ) . '%'
        ) );
    }

    return 1 === $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name = %s AND SUBSTRING_INDEX(option_value, ':', 1) = %s",
        'acecrawl_sitemap_lease_' . md5( (string) $key ), $token
    ) );
}

/** Remove expired debounce leases during WordPress's daily transient cleanup. */
function acecrawl_sitemap_lock_gc() {
    global $wpdb;

    if ( $wpdb && acecrawl_sitemap_db_is_sqlite() ) {
        $leases = $wpdb->get_results( $wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000",
            $wpdb->esc_like( 'acecrawl_sitemap_lease_' ) . '%'
        ) );
        foreach ( (array) $leases as $lease ) {
            if ( (int) substr( (string) strrchr( (string) $lease->option_value, ':' ), 1 ) <= time() ) {
                $wpdb->delete( $wpdb->options, array( 'option_name' => $lease->option_name, 'option_value' => $lease->option_value ) );
            }
        }
        return;
    }

    if ( $wpdb ) {
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) <= UNIX_TIMESTAMP() LIMIT 1000",
            $wpdb->esc_like( 'acecrawl_sitemap_lease_' ) . '%'
        ) );
    }
}
add_action( 'wp_scheduled_delete', 'acecrawl_sitemap_lock_gc' );

function acecrawl_sitemap_cache_acquire_lock( $key ) {
    return acecrawl_sitemap_lock_acquire( acecrawl_sitemap_cache_lock_key( $key ), 30 );
}

function acecrawl_sitemap_cache_release_lock( $key, $token ) {
    return acecrawl_sitemap_lock_release( acecrawl_sitemap_cache_lock_key( $key ), $token );
}

function acecrawl_sitemap_cache_remember( $key, $callback, $fallback = null ) {
    // A background generation build is itself the cache; reading this layer there would
    // hand it the very list it is replacing.
    if ( ! acecrawl_sitemap_cache_enabled() || ( function_exists( 'acecrawl_sitemap_gen_is_building' ) && acecrawl_sitemap_gen_is_building() ) ) {
        // Without a cache, no other request can populate a value for a waiter.
        return is_callable( $callback ) ? call_user_func( $callback ) : $fallback;
    }

    $cached = acecrawl_sitemap_cache_get( $key );
    if ( null !== $cached ) {
        return $cached;
    }

    $stale = acecrawl_sitemap_cache_get_stale( $key );
    $lock = acecrawl_sitemap_cache_acquire_lock( $key );
    if ( ! $lock ) {
        if ( null !== $stale ) {
            return $stale;
        }

        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            usleep( 250000 );
            $cached = acecrawl_sitemap_cache_get( $key );
            if ( null !== $cached ) {
                return $cached;
            }
        }

        return $fallback;
    }

    try {
        $value = is_callable( $callback ) ? call_user_func( $callback ) : $fallback;
        acecrawl_sitemap_cache_set( $key, $value );
        return $value;
    } finally {
        acecrawl_sitemap_cache_release_lock( $key, $lock );
    }
}

function acecrawl_sitemap_get_cache_ttl() {
    $ttl = (int) acecrawl_sitemap_get_option( 'sitemap_cache_ttl' );
    if ( $ttl < 60 ) {
        $ttl = 60;
    }
    return (int) apply_filters( 'acecrawl_sitemap_cache_ttl', $ttl );
}

function acecrawl_sitemap_cache_enabled() {
    if ( function_exists( 'acecrawl_sitemap_gen_is_building' ) && acecrawl_sitemap_gen_is_building() ) {
        return false;
    }
    return acecrawl_sitemap_is_enabled( 'enable_sitemap_cache' ) && acecrawl_sitemap_redis_cache_available();
}

function acecrawl_sitemap_purge_cache() {
    // Rebuilds in the background; the current sitemaps stay online meanwhile.
    acecrawl_sitemap_gen_mark_dirty( 'all', true );

    if ( acecrawl_sitemap_redis_cache_available() ) {
        acecrawl_sitemap_bump_cache_version();
        return;
    }

    global $wpdb;

    if ( ! $wpdb ) {
        return;
    }

    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name REGEXP %s",
        $wpdb->esc_like( 'acecrawl_sitemap_cache_' ) . '%',
        '^acecrawl_sitemap_cache_[0-9a-f]{32}$'
    ) );
    acecrawl_sitemap_bump_cache_version();
}

/**
 * Garbage-collect the DB-backed sitemap cache.
 *
 * Historically these `acecrawl_sitemap_cache_*` rows were written to wp_options as a
 * fallback when no persistent object cache was present, with no expiry or cleanup —
 * which let wp_options bloat to multiple GB. Deletes are batched with a bounded loop
 * so a large backlog can't hold a long table lock or run away. cache_set() no longer
 * writes these rows on any code path, so this is a cleanup of legacy data only.
 *
 * @return int Number of rows deleted.
 */
function acecrawl_sitemap_gc_option_cache() {
    global $wpdb;

    if ( ! $wpdb ) {
        return 0;
    }

    $max_batches = 50; // hard cap: at most 50k rows per run, keeps locks/runtime bounded
    $deleted     = 0;

    // Match the hashed legacy key format. The active cache-version option shares its prefix.
    $sql = $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name REGEXP %s LIMIT 1000",
        $wpdb->esc_like( 'acecrawl_sitemap_cache_' ) . '%',
        '^acecrawl_sitemap_cache_[0-9a-f]{32}$'
    );
    for ( $i = 0; $i < $max_batches; $i++ ) {
        $rows = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared once above for this bounded batch loop.
        if ( ! $rows ) {
            break;
        }
        $deleted += (int) $rows;
    }

    if ( $deleted > 0 && function_exists( 'error_log' ) ) {
        error_log( sprintf( 'Ace-Crawl-Enhancer: removed %d legacy acecrawl_sitemap_cache_* option rows.', $deleted ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log for a background failure the site owner needs to see.
    }

    return $deleted;
}

/**
 * One-time cleanup of legacy DB-backed sitemap cache rows.
 *
 * Because cache_set() no longer writes these rows, the bloat is purely historical, so a
 * permanent cron isn't warranted — we purge once (flag-gated) after this code is in place.
 * On sites that never had the bloat this is a single indexed DELETE returning 0 rows.
 * Runs over several admin requests if there is a very large backlog (50k/run cap).
 */
function acecrawl_sitemap_maybe_purge_legacy_cache() {
    if ( get_option( 'acecrawl_sitemap_legacy_cache_purged' ) ) {
        return;
    }

    $deleted = acecrawl_sitemap_gc_option_cache();

    // Only mark complete once a run comes back under the per-run cap (i.e. backlog drained).
    if ( $deleted < 50000 ) {
        update_option( 'acecrawl_sitemap_legacy_cache_purged', 1, false );
    }
}
add_action( 'admin_init', 'acecrawl_sitemap_maybe_purge_legacy_cache' );

function acecrawl_sitemap_cache_option_key( $key ) {
    return 'acecrawl_sitemap_cache_' . md5( (string) $key );
}

function acecrawl_sitemap_cache_get( $key ) {
    $key = 'visibility-v3:' . $key;
    if ( ! acecrawl_sitemap_cache_enabled() ) {
        return null;
    }

    $found = false;
    $cached = wp_cache_get( $key, 'acecrawl_sitemap', false, $found );
    if ( $found ) {
        return $cached;
    }

    if ( ! acecrawl_sitemap_redis_cache_available() ) {
        $option_key = acecrawl_sitemap_cache_option_key( $key );
        $stored = get_option( $option_key );
        if ( ! is_array( $stored ) || ! isset( $stored['t'] ) || ! array_key_exists( 'data', $stored ) ) {
            return null;
        }

        $ttl = acecrawl_sitemap_get_cache_ttl();
        if ( $ttl > 0 && ( time() - (int) $stored['t'] ) > $ttl ) {
            return null;
        }

        return $stored['data'];
    }

    return null;
}

function acecrawl_sitemap_cache_set( $key, $value ) {
    $key = 'visibility-v3:' . $key;
    if ( ! acecrawl_sitemap_cache_enabled() ) {
        return;
    }

    $ttl = acecrawl_sitemap_get_cache_ttl();
    wp_cache_set( $key, $value, 'acecrawl_sitemap', $ttl );
    wp_cache_set( 'stale:' . $key, $value, 'acecrawl_sitemap', max( $ttl * 2, $ttl + 60 ) );

    // NOTE: we deliberately do NOT fall back to update_option() here. cache_enabled()
    // already requires a persistent object cache (redis_cache_available()), so this is
    // only reached when Redis is the backing store. Writing each sitemap chunk (~0.4 MB)
    // to wp_options as a permanent, never-expiring row is what previously bloated
    // wp_options to multiple GB. Legacy rows are cleared once by
    // acecrawl_sitemap_maybe_purge_legacy_cache().
}

function acecrawl_sitemap_filter_redis_cache_exclusions( $exclusions ) {
    if ( ! acecrawl_sitemap_cache_enabled() ) {
        return $exclusions;
    }

    $exclusions[] = 'sitemap.xml';
    $exclusions[] = 'wp-sitemap';
    $exclusions[] = 'sitemap-stylesheet';

    $routes = function_exists( 'acecrawl_sitemap_custom_routes' ) ? acecrawl_sitemap_custom_routes() : array();
    foreach ( array_keys( (array) $routes ) as $slug ) {
        $slug = trim( (string) $slug );
        if ( '' !== $slug ) {
            $exclusions[] = $slug . '.xml';
            $exclusions[] = $slug . '-';
        }
    }

    return array_values( array_unique( array_filter( $exclusions ) ) );
}
add_filter( 'aceredis_cache_excluded_urls', 'acecrawl_sitemap_filter_redis_cache_exclusions' );

function acecrawl_sitemap_filter_redis_sitemap_prime_delay( $delay ) {
    if ( ! acecrawl_sitemap_cache_enabled() ) {
        return $delay;
    }

    return max( 300, acecrawl_sitemap_get_cache_ttl() );
}
add_filter( 'aceredis_sitemap_prime_delay', 'acecrawl_sitemap_filter_redis_sitemap_prime_delay' );

// Invalidate sitemap cache only when public sitemap content changes.
add_action( 'save_post', 'acecrawl_sitemap_maybe_bump_cache_version_on_save', 20, 3 );
add_action( 'deleted_post', 'acecrawl_sitemap_maybe_bump_cache_version_on_delete', 20, 2 );
add_action( 'transition_post_status', 'acecrawl_sitemap_maybe_bump_cache_version_on_transition', 20, 3 );
add_action( 'edited_term', 'acecrawl_sitemap_bump_cache_version', 20, 0 );
add_action( 'delete_term', 'acecrawl_sitemap_bump_cache_version', 20, 0 );
add_action( 'user_register', 'acecrawl_sitemap_bump_cache_version', 20, 0 );
add_action( 'profile_update', 'acecrawl_sitemap_bump_cache_version', 20, 0 );

function acecrawl_sitemap_handle_purge_cache_request() {
    if ( ! is_admin() ) {
        return;
    }

    if ( empty( $_POST['acecrawl_sitemap_purge_cache'] ) ) {
        return;
    }

    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    if ( empty( $_POST['acecrawl_sitemap_purge_cache_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['acecrawl_sitemap_purge_cache_nonce'] ?? '' ) ), 'acecrawl_sitemap_purge_cache' ) ) {
        return;
    }

    acecrawl_sitemap_purge_cache();
    update_option( 'acecrawl_sitemap_purge_notice', 1, false );
}
add_action( 'admin_init', 'acecrawl_sitemap_handle_purge_cache_request' );

function acecrawl_sitemap_ajax_purge_cache() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    check_ajax_referer( 'acecrawl_sitemap_purge_cache', 'nonce' );

    acecrawl_sitemap_purge_cache();
    wp_send_json_success( array(
        'cache_version' => acecrawl_sitemap_get_cache_version(),
    ) );
}
add_action( 'wp_ajax_acecrawl_sitemap_purge_cache', 'acecrawl_sitemap_ajax_purge_cache' );

function acecrawl_sitemap_admin_notices() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( $screen && false === strpos( (string) $screen->id, 'acecrawl-settings' ) ) {
        return;
    }

    if ( get_option( 'acecrawl_sitemap_large_site_notice' ) ) {
        echo '<div class="notice notice-info is-dismissible"><p><strong>Ace Sitemap:</strong> Large site detected (1000+ posts). We disabled sitemap index <code>lastmod</code> by default to reduce expensive cold-load work while keeping per-URL <code>lastmod</code> in sub-sitemaps. You can re-enable it in the Sitemaps → Caching section.</p></div>';
        delete_option( 'acecrawl_sitemap_large_site_notice' );
    }

    if ( get_option( 'acecrawl_sitemap_purge_notice' ) ) {
        echo '<div class="notice notice-success is-dismissible"><p>Sitemap cache cleared.</p></div>';
        delete_option( 'acecrawl_sitemap_purge_notice' );
    }
}
add_action( 'admin_notices', 'acecrawl_sitemap_admin_notices' );

/**
 * Whether a provider still offers a subtype. Providers list their subtypes after the
 * wp_sitemaps_post_types / wp_sitemaps_taxonomies filters, so an excluded post type or
 * taxonomy is missing here. Providers without subtypes (users, news) always pass.
 */
function acecrawl_sitemap_subtype_is_offered( $provider, $subtype ) {
    if ( '' === (string) $subtype || ! is_object( $provider ) || ! method_exists( $provider, 'get_object_subtypes' ) ) {
        return true;
    }

    $subtypes = (array) $provider->get_object_subtypes();
    return empty( $subtypes ) || isset( $subtypes[ $subtype ] );
}

function acecrawl_sitemap_serve_custom_routes() {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) || ! acecrawl_sitemap_is_enabled( 'serve_custom_routes' ) ) {
        return;
    }

    if ( headers_sent() ) {
        return;
    }

    $requested_sitemap = sanitize_key( (string) get_query_var( 'sitemap' ) );
    if ( '' !== $requested_sitemap ) {
        $wp_sitemaps = wp_sitemaps_get_server();

        if ( 'index' === $requested_sitemap ) {
            $sitemap_list = acecrawl_sitemap_get_cached_index_list( $wp_sitemaps );
            if ( null === $sitemap_list ) {
                acecrawl_sitemap_send_unavailable();
            }
            if ( acecrawl_sitemap_should_render_human_view() ) {
                acecrawl_sitemap_render_index_html( $sitemap_list );
            } else {
                acecrawl_sitemap_render_index_xml( $wp_sitemaps, $sitemap_list );
            }
            exit;
        }

        $route = array(
            'provider' => $requested_sitemap,
            'subtype'  => sanitize_key( (string) get_query_var( 'sitemap-subtype' ) ),
        );
        $page = absint( get_query_var( 'paged' ) );
        if ( $page < 1 ) {
            $page = 1;
        }

        $provider = $wp_sitemaps->registry->get_provider( $route['provider'] );
        if ( ! $provider ) {
            return;
        }

        // A subtype the provider no longer offers (a post type or taxonomy left out of the
        // sitemaps) is gone, even when a list built before it was excluded is still stored.
        $url_list = acecrawl_sitemap_subtype_is_offered( $provider, $route['subtype'] )
            ? acecrawl_sitemap_get_cached_url_list( $provider, $route, $page )
            : array();
        if ( null === $url_list ) {
            acecrawl_sitemap_send_unavailable();
        }
        if ( empty( $url_list ) ) {
            global $wp_query;
            if ( $wp_query ) {
                $wp_query->set_404();
            }
            status_header( 404 );
            return;
        }

        if ( acecrawl_sitemap_should_render_human_view() ) {
            acecrawl_sitemap_render_sitemap_html( $url_list );
        } else {
            acecrawl_sitemap_render_sitemap_xml( $wp_sitemaps, $url_list, 'news' === $route['provider'] );
        }
        exit;
    }

    $path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
    if ( ! $path ) {
        return;
    }

    $path = trim( $path, '/' );
    if ( 'sitemap.xml' === $path ) {
        $wp_sitemaps  = wp_sitemaps_get_server();
        $sitemap_list = acecrawl_sitemap_get_cached_index_list( $wp_sitemaps );
        if ( null === $sitemap_list ) {
            acecrawl_sitemap_send_unavailable();
        }

        if ( acecrawl_sitemap_should_render_human_view() ) {
            acecrawl_sitemap_render_index_html( $sitemap_list );
        } else {
            acecrawl_sitemap_render_index_xml( $wp_sitemaps, $sitemap_list );
        }
        exit;
    }

    $slug = '';
    $page = 0;

    if ( preg_match( '~^([a-z0-9_-]+)\.xml$~i', $path, $matches ) ) {
        $slug = sanitize_key( $matches[1] );
        $page = 1;
    } elseif ( preg_match( '~^([a-z0-9_-]+)-(\d+)(\.xml)?$~i', $path, $matches ) ) {
        $slug = sanitize_key( $matches[1] );
        $page = max( 1, (int) $matches[2] );
    }

    if ( '' === $slug || $page < 1 ) {
        return;
    }

    $routes = acecrawl_sitemap_custom_routes();
    if ( ! isset( $routes[ $slug ] ) ) {
        return;
    }

    // A discouraged site serves no sitemaps — unless it is trying to get out of the
    // index, where the sitemap is what brings a crawler back to read each noindex.
    if ( function_exists( 'acecrawl_site_is_discouraged' ) && acecrawl_site_is_discouraged()
        && 'block' === acecrawl_discourage_mode() ) {
        global $wp_query;
        if ( $wp_query ) {
            $wp_query->set_404();
        }
        status_header( 404 );
        return;
    }

    $route      = $routes[ $slug ];
    $wp_sitemaps = wp_sitemaps_get_server();
    $provider   = $wp_sitemaps->registry->get_provider( $route['provider'] );
    if ( ! $provider ) {
        return;
    }

    $url_list = acecrawl_sitemap_get_cached_url_list( $provider, $route, $page );
    if ( null === $url_list ) {
        acecrawl_sitemap_send_unavailable();
    }
    if ( empty( $url_list ) ) {
        global $wp_query;
        if ( $wp_query ) {
            $wp_query->set_404();
        }
        status_header( 404 );
        return;
    }

    if ( acecrawl_sitemap_should_render_human_view() ) {
        acecrawl_sitemap_render_sitemap_html( $url_list );
    } else {
        acecrawl_sitemap_render_sitemap_xml( $wp_sitemaps, $url_list, 'news' === $route['provider'] );
    }
    exit;
}
add_action( 'template_redirect', 'acecrawl_sitemap_serve_custom_routes', 0 );

/**
 * Return 410 Gone for legacy sitemap URL patterns that no longer exist on this site.
 *
 * Runs at template_redirect priority -1, before the serve function, so the
 * response exits immediately with no sitemap processing cost.
 *
 * Each site maintains its own pattern list via the filter below. Add patterns
 * when migrating away from another sitemap plugin that left old URLs indexed.
 *
 * @return void
 */
function acecrawl_sitemap_handle_legacy_gone(): void {
    $path = isset( $_SERVER['REQUEST_URI'] )
        ? wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH )
        : '';

    if ( ! $path ) {
        return;
    }

    $path = ltrim( $path, '/' );

    /**
     * Regex patterns matched against the URL path, leading slash stripped,
     * that should return 410 Gone.
     *
     * @param string[] $patterns Array of PCRE regex patterns.
     */
    $patterns = apply_filters(
        'acecrawl_sitemap_legacy_gone_patterns',
        array(
            '~^post-sitemap\d*(-\d+)?\.xml$~i',
            '~^image-sitemap(-\d+)?\.xml$~i',
            '~^news-sitemap(-\d+)?\.xml$~i',
            '~^sitemap-\d+\.xml$~i',
        )
    );

    foreach ( $patterns as $pattern ) {
        if ( preg_match( $pattern, $path ) ) {
            nocache_headers();
            status_header( 410 );

            if ( ! headers_sent() ) {
                header( 'Content-Type: text/html; charset=UTF-8' );
            }

            echo '<!DOCTYPE html><html><head><title>410 Gone</title></head><body>'
                . '<h1>Gone</h1><p>This sitemap URL no longer exists.</p>'
                . '</body></html>';
            exit;
        }
    }
}
add_action( 'template_redirect', 'acecrawl_sitemap_handle_legacy_gone', -1 );

function acecrawl_sitemap_mark_valid_core_sitemap_success() {
    if ( ! function_exists( 'wp_sitemaps_get_server' ) ) {
        return;
    }

    $sitemap = sanitize_key( (string) get_query_var( 'sitemap' ) );
    if ( '' === $sitemap ) {
        return;
    }

    $wp_sitemaps = wp_sitemaps_get_server();

    if ( 'index' === $sitemap ) {
        if ( ! empty( $wp_sitemaps->index->get_sitemap_list() ) ) {
            acecrawl_sitemap_send_success_status();
        }
        return;
    }

    $provider = $wp_sitemaps->registry->get_provider( $sitemap );
    if ( ! $provider ) {
        return;
    }

    $page = absint( get_query_var( 'paged' ) );
    if ( $page < 1 ) {
        $page = 1;
    }

    $subtype  = sanitize_key( (string) get_query_var( 'sitemap-subtype' ) );
    $url_list = $provider->get_url_list( $page, $subtype );
    if ( ! empty( $url_list ) ) {
        acecrawl_sitemap_send_success_status();
    }
}
add_action( 'template_redirect', 'acecrawl_sitemap_mark_valid_core_sitemap_success', 9 );

function acecrawl_sitemap_get_cached_index_list( $wp_sitemaps ) {
    if ( acecrawl_sitemap_gen_enabled() ) {
        return acecrawl_sitemap_gen_get(
            acecrawl_sitemap_gen_index_key(),
            array( 'provider' => 'index', 'subtype' => '', 'page' => 0 ),
            function () use ( $wp_sitemaps ) {
                return $wp_sitemaps->index->get_sitemap_list();
            }
        );
    }

    $sitemap_list = null;

    if ( acecrawl_sitemap_cache_enabled() ) {
        $cache_key    = 'index_list_v' . acecrawl_sitemap_get_cache_version() . acecrawl_news_window_signature( 'index' );
        $sitemap_list = acecrawl_sitemap_cache_get( $cache_key );
    }

    if ( ! is_array( $sitemap_list ) ) {
        $sitemap_list = $wp_sitemaps->index->get_sitemap_list();
        if ( acecrawl_sitemap_cache_enabled() && is_array( $sitemap_list ) ) {
            acecrawl_sitemap_cache_set( $cache_key, $sitemap_list );
        }
    }

    return is_array( $sitemap_list ) ? $sitemap_list : array();
}

function acecrawl_sitemap_get_cached_url_list( $provider, $route, $page ) {
    if ( acecrawl_sitemap_gen_enabled() ) {
        return acecrawl_sitemap_gen_get(
            acecrawl_sitemap_gen_url_key( $route['provider'], $route['subtype'], $page ),
            array( 'provider' => sanitize_key( (string) $route['provider'] ), 'subtype' => sanitize_key( (string) $route['subtype'] ), 'page' => (int) $page ),
            function () use ( $provider, $route, $page ) {
                return $provider->get_url_list( $page, $route['subtype'] );
            }
        );
    }

    $url_list = null;

    if ( acecrawl_sitemap_cache_enabled() ) {
        $cache_key = sprintf(
            'url_list_v%d_%s_%s_%d',
            acecrawl_sitemap_get_cache_version(),
            sanitize_key( (string) $route['provider'] ),
            sanitize_key( (string) $route['subtype'] ),
            (int) $page
        );
        $cache_key .= acecrawl_news_window_signature( $route['provider'] );
        $url_list = acecrawl_sitemap_cache_get( $cache_key );
    }

    if ( ! is_array( $url_list ) ) {
        $url_list = $provider->get_url_list( $page, $route['subtype'] );
        if ( acecrawl_sitemap_cache_enabled() && is_array( $url_list ) ) {
            acecrawl_sitemap_cache_set( $cache_key, $url_list );
        }
    }

    return is_array( $url_list ) ? $url_list : array();
}

/**
 * Nothing to serve yet (first build still running elsewhere): ask the client to come back
 * rather than answering with an empty sitemap that looks like a real one.
 */
function acecrawl_sitemap_send_unavailable() {
    status_header( 503 );
    header( 'Retry-After: 30' );
    header( 'Cache-Control: no-store' );
    header( 'X-Robots-Tag: noindex, follow', true );
    exit;
}

function acecrawl_sitemap_is_probable_bot_request() {
    $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
    if ( '' === $ua ) {
        return true;
    }

    $needles = array(
        'bot',
        'crawler',
        'spider',
        'slurp',
        'bingpreview',
        'mediapartners-google',
			'google-inspectiontool',
        'adsbot',
        'google-read-aloud',
        'googleother',
        'google-safety',
        'facebookexternalhit',
        'linkedinbot',
        'duckduckbot',
        'applebot',
        'yandex',
        'baiduspider',
        'ahrefsbot',
        'semrushbot',
    );

    foreach ( $needles as $needle ) {
        if ( false !== strpos( $ua, $needle ) ) {
            return true;
        }
    }

    return false;
}

function acecrawl_sitemap_should_render_human_view() {
    if ( isset( $_GET['bot'] ) ) {
        return false;
    }

    if ( isset( $_GET['human'] ) ) {
        return true;
    }

    if ( acecrawl_sitemap_is_probable_bot_request() ) {
        return false;
    }

    $accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) ) : '';

    // Fail towards XML: a client that sends no Accept header is far more likely a fetcher we
    // failed to recognise than a person, and a person shown XML loses a stylesheet while a
    // parser shown HTML loses the sitemap (GSC read the HTML view as "no subsitemaps").
    if ( '' === $accept ) {
        return false;
    }

    return false !== strpos( $accept, 'text/html' );
}

function acecrawl_sitemap_render_index_xml( $wp_sitemaps, $sitemap_list ) {
    if ( ! isset( $wp_sitemaps->renderer ) || ! is_object( $wp_sitemaps->renderer ) ) {
        return;
    }

    acecrawl_sitemap_send_response_cache_headers( true );
    acecrawl_sitemap_send_success_status();
    header( 'Content-Type: application/xml; charset=UTF-8' );
    $xml = $wp_sitemaps->renderer->get_sitemap_index_xml( $sitemap_list );
    if ( ! empty( $xml ) ) {
        echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML generated and escaped by the core sitemap renderer.
    }
}

function acecrawl_sitemap_render_sitemap_xml( $wp_sitemaps, $url_list, $news = false ) {
    if ( ! isset( $wp_sitemaps->renderer ) || ! is_object( $wp_sitemaps->renderer ) ) {
        return;
    }

    acecrawl_sitemap_send_response_cache_headers( $news );
    acecrawl_sitemap_send_success_status();
    header( 'Content-Type: application/xml; charset=UTF-8' );
    $xml = $wp_sitemaps->renderer->get_sitemap_xml( $url_list );
    if ( ! empty( $xml ) ) {
        echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML generated and escaped by the core sitemap renderer.
    }
}

function acecrawl_sitemap_send_success_status() {
    global $wp_query;

    if ( $wp_query instanceof WP_Query ) {
        $wp_query->is_404 = false;
    }

    status_header( 200 );
}

function acecrawl_sitemap_send_response_cache_headers( $includes_news = false ) {
    $ttl = (int) apply_filters(
        'acecrawl_sitemap_response_cache_ttl',
        acecrawl_sitemap_get_cache_ttl()
    );

    if ( $ttl < 60 ) {
        $ttl = 60;
    }

    // News membership can change when time passes without any post being saved.
    if ( $includes_news && acecrawl_sitemap_is_enabled( 'enable_news_provider' ) && acecrawl_sitemap_get_option( 'news_months' ) > 0 ) {
        $ttl = 0;
    }

    if ( ! headers_sent() ) {
        header( 'Cache-Control: public, max-age=' . $ttl . ', must-revalidate' );
        header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + $ttl ) . ' GMT' );
        header( 'X-Robots-Tag: noindex, follow', true );
        // The same URL serves XML to bots and HTML to people, so shared caches must key on
        // what decided the format — without this, one cached human view can poison Googlebot
        // for the whole TTL. UA-vary fragmentation is acceptable on sitemap routes only.
        header( 'Vary: User-Agent, Accept' );
    }
}

function acecrawl_sitemap_get_human_view_css() {
    // Before WordPress 7.2 core supplies the base CSS and runs wp_sitemaps_stylesheet_css,
    // which is where acecrawl_sitemap_stylesheet_css() adds the branded header styles.
    if ( acecrawl_sitemap_core_has_stylesheets() && class_exists( 'WP_Sitemaps_Stylesheet' ) ) {
        $stylesheet = new WP_Sitemaps_Stylesheet();
        if ( method_exists( $stylesheet, 'get_stylesheet_css' ) ) {
            return (string) $stylesheet->get_stylesheet_css();
        }
    }

    // WordPress 7.2 dropped sitemap stylesheets and that method now returns nothing, so the
    // readable view carries the same base rules itself and adds the header styles directly.
    $align = function_exists( 'is_rtl' ) && is_rtl() ? 'right' : 'left';
    $css   = 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;color:#444}'
        . '#sitemap{max-width:980px;margin:0 auto}'
        . '#sitemap__table{width:100%;border:solid 1px #ccc;border-collapse:collapse}'
        . '#sitemap__table tr td.loc{direction:ltr}'
        . '#sitemap__table tr th{text-align:' . $align . '}'
        . '#sitemap__table tr td,#sitemap__table tr th{padding:10px}'
        . '#sitemap__table tr:nth-child(odd) td{background-color:#eee}'
        . 'a:hover{text-decoration:none}';

    return function_exists( 'acecrawl_sitemap_stylesheet_css' ) ? (string) acecrawl_sitemap_stylesheet_css( $css ) : $css;
}

function acecrawl_sitemap_get_human_theme_stylesheet_links() {
    $urls = array();

    if ( function_exists( 'get_stylesheet_uri' ) ) {
        $main = get_stylesheet_uri();
        if ( is_string( $main ) && '' !== $main ) {
            $urls[] = $main;
        }
    }

    if ( function_exists( 'get_stylesheet_directory' ) && function_exists( 'get_stylesheet_directory_uri' ) ) {
        $theme_dir = trailingslashit( get_stylesheet_directory() );
        $theme_uri = trailingslashit( get_stylesheet_directory_uri() );

        if ( file_exists( $theme_dir . 'library/css/style.css' ) ) {
            $urls[] = $theme_uri . 'library/css/style.css';
        }

        if ( file_exists( $theme_dir . 'library/css/dark-mode.css' ) ) {
            $urls[] = $theme_uri . 'library/css/dark-mode.css';
        }
    }

    return array_values( array_unique( $urls ) );
}

function acecrawl_sitemap_get_human_theme_global_styles() {
    if ( ! function_exists( 'wp_get_global_stylesheet' ) ) {
        return '';
    }

    $css = wp_get_global_stylesheet( array( 'variables', 'presets', 'base' ) );
    return is_string( $css ) ? $css : '';
}

/**
 * @font-face rules for the fonts the active theme declares in theme.json, so the
 * human sitemap can use the theme's body font. Empty before WordPress 6.4.
 */
function acecrawl_sitemap_get_human_font_face_css() {
    if ( ! function_exists( 'wp_print_font_faces' ) ) {
        return '';
    }

    ob_start();
    wp_print_font_faces();
    $html = (string) ob_get_clean();

    if ( ! preg_match_all( '#<style[^>]*>(.*?)</style>#s', $html, $matches ) ) {
        return '';
    }

    return trim( implode( '', $matches[1] ) );
}

/**
 * The theme's body font as a CSS value, from global styles. A preset reference becomes
 * its custom property; empty when the theme sets no body font.
 */
function acecrawl_sitemap_get_human_font_family() {
    if ( ! function_exists( 'wp_get_global_styles' ) ) {
        return '';
    }

    $family = wp_get_global_styles( array( 'typography', 'fontFamily' ) );
    if ( ! is_string( $family ) || '' === trim( $family ) ) {
        return '';
    }

    if ( preg_match( '/^var:preset\|font-family\|([a-z0-9-]+)$/', $family, $match ) ) {
        return 'var(--wp--preset--font-family--' . $match[1] . ')';
    }

    // Raw CSS value from theme.json: drop anything that could close the declaration.
    return trim( str_replace( array( ';', '{', '}', '<', '>' ), '', $family ) );
}

function acecrawl_sitemap_get_human_theme_override_css() {
    $family = acecrawl_sitemap_get_human_font_family();
    $css    = '' !== $family ? '#sitemap,#sitemap *{font-family:' . $family . ',sans-serif !important;}' : '';
    $css   .= 'body{background:var(--wp--preset--color--background,#fff);color:var(--wp--preset--color--foreground,#1a1a1a);}#sitemap__table{border-color:var(--wp--preset--color--lightgrey,#d9d9d9);}#sitemap__table th,#sitemap__table td{border-color:var(--wp--preset--color--lightgrey,#d9d9d9);}#sitemap__table tbody tr:nth-child(odd){background:color-mix(in srgb,var(--wp--preset--color--background,#fff) 94%,var(--wp--preset--color--tertiary,#1a1a1a) 6%);}#sitemap__table tbody tr:hover{background:color-mix(in srgb,var(--wp--preset--color--background,#fff) 85%,var(--wp--preset--color--primary,#2271b1) 15%);}#sitemap__table tr td.loc a,#sitemap__table tr td.loc span{color:var(--wp--preset--color--tertiary,#1a1a1a);}#sitemap__table tr td.loc a:hover{color:var(--wp--preset--color--primary,#2271b1);}#sitemap__header p,#sitemap__content .text{color:var(--wp--preset--color--darkgrey,#666);}.sitemap-brand__title{color:var(--wp--preset--color--primary,#2271b1);}';

    /**
     * Filters the theme-matching CSS added to the human-readable sitemap view.
     *
     * @param string $css CSS rules.
     */
    return (string) apply_filters( 'acecrawl_sitemap_human_theme_css', $css );
}

function acecrawl_sitemap_render_html_header( $title, $count, $context ) {
    acecrawl_sitemap_send_response_cache_headers();
    header( 'Content-Type: text/html; charset=UTF-8' );
    status_header( 200 );

    $title_text = esc_html( $title );
    $css        = acecrawl_sitemap_get_human_view_css();
    $font_face  = acecrawl_sitemap_get_human_font_face_css();
    $theme_css  = acecrawl_sitemap_get_human_theme_global_styles();
    $overrides  = acecrawl_sitemap_get_human_theme_override_css();
    $theme_links = acecrawl_sitemap_get_human_theme_stylesheet_links();
    $learn_more = sprintf(
        '<a href="%s">%s</a>',
        esc_url( __( 'https://www.sitemaps.org/', 'ace-crawl-enhancer' ) ),
        esc_html__( 'Learn more about XML sitemaps.', 'ace-crawl-enhancer' )
    );
    $summary = sprintf(
        /* translators: %s: number of URLs. */
        esc_html__( 'Number of URLs in this XML Sitemap: %s.', 'ace-crawl-enhancer' ),
        number_format_i18n( (int) $count )
    );

    $header_html = acecrawl_sitemap_stylesheet_header_html( $context );
    if ( '' === $header_html ) {
        $description = esc_html__( 'This XML Sitemap is generated by WordPress to make your content more visible for search engines.', 'ace-crawl-enhancer' );
        $header_html = '<div id="sitemap__header"><h1>' . $title_text . '</h1><p>' . $description . '</p><p>' . $learn_more . '</p></div>';
    }

    echo '<!doctype html><html ';
    language_attributes( 'html' );
    echo '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . esc_html( $title ) . '</title>';
    $style_handles = array();
    foreach ( $theme_links as $index => $theme_link ) {
        $handle = 'acecrawl-sitemap-theme-' . absint( $index );
        wp_enqueue_style( $handle, $theme_link, array(), ACECRAWL_SITEMAP_POWERTOOLS_VERSION );
        $style_handles[] = $handle;
    }
    wp_register_style( 'acecrawl-sitemap-human', false, $style_handles, ACECRAWL_SITEMAP_POWERTOOLS_VERSION );
    wp_enqueue_style( 'acecrawl-sitemap-human' );
    wp_add_inline_style( 'acecrawl-sitemap-human', wp_strip_all_tags( $font_face . "\n" . $theme_css . "\n" . $css . "\n" . $overrides ) );
    // This standalone document has no wp_head(): print only its registered dependencies.
    wp_print_styles( array( 'acecrawl-sitemap-human' ) );
    echo '</head><body><div id="sitemap">';
    echo wp_kses_post( $header_html );
    echo '<div id="sitemap__content"><p class="text">' . esc_html( $summary ) . '</p>';
}

function acecrawl_sitemap_render_html_footer() {
    echo '</div></div></body></html>';
}

function acecrawl_sitemap_is_page_one_loc( $loc ) {
    if ( ! is_string( $loc ) || '' === $loc ) {
        return false;
    }

    return (bool) preg_match( '~(?:-1\.xml|-1(?:$|\?)|[?&]paged=1(?:$|&))~i', $loc );
}

function acecrawl_sitemap_recent_prefix_from_loc( $loc ) {
    if ( false !== strpos( $loc, '-1.xml' ) ) {
        return preg_replace( '~-1\.xml.*$~i', '-', $loc );
    }

    if ( false !== strpos( $loc, '-1' ) ) {
        return preg_replace( '~-1(?:$|\?).*$~i', '-', $loc );
    }

    if ( false !== strpos( $loc, '&paged=1' ) ) {
        return substr( $loc, 0, strpos( $loc, '&paged=1' ) ) . 'paged=';
    }

    if ( false !== strpos( $loc, '?paged=1' ) ) {
        return substr( $loc, 0, strpos( $loc, '?paged=1' ) ) . 'paged=';
    }

    return '';
}

function acecrawl_sitemap_html_should_mark_recent( $loc, $sitemap_list ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_recent_marker' ) ) {
        return false;
    }

    if ( ! acecrawl_sitemap_is_page_one_loc( $loc ) ) {
        return false;
    }

    $prefix = acecrawl_sitemap_recent_prefix_from_loc( $loc );
    if ( '' === $prefix ) {
        return false;
    }

    $count = 0;
    foreach ( (array) $sitemap_list as $entry ) {
        $entry_loc = isset( $entry['loc'] ) ? (string) $entry['loc'] : '';
        if ( '' !== $entry_loc && 0 === strpos( $entry_loc, $prefix ) ) {
            $count++;
        }
    }

    return $count >= 5;
}

function acecrawl_sitemap_render_index_html( $sitemap_list ) {
    if ( ! is_array( $sitemap_list ) ) {
        $sitemap_list = array();
    }

    $has_lastmod = false;
    foreach ( $sitemap_list as $entry ) {
        if ( ! empty( $entry['lastmod'] ) ) {
            $has_lastmod = true;
            break;
        }
    }

    acecrawl_sitemap_render_html_header( 'XML Sitemap', count( $sitemap_list ), 'index' );
    echo '<table id="sitemap__table"><thead><tr><th class="loc">' . esc_html__( 'URL', 'ace-crawl-enhancer' ) . '</th>';
    if ( $has_lastmod ) {
        echo '<th class="lastmod">' . esc_html__( 'Last Modified', 'ace-crawl-enhancer' ) . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ( $sitemap_list as $entry ) {
        $loc     = isset( $entry['loc'] ) ? esc_url( $entry['loc'] ) : '';
        $raw_loc = isset( $entry['loc'] ) ? (string) $entry['loc'] : '';
        $lastmod = isset( $entry['lastmod'] ) ? esc_html( (string) $entry['lastmod'] ) : '—';
        if ( '' === $loc ) {
            continue;
        }

        $is_recent = acecrawl_sitemap_html_should_mark_recent( $raw_loc, $sitemap_list );

        echo '<tr><td class="loc">';
        if ( $is_recent ) {
            echo '<strong><a href="' . esc_url( $loc ) . '">' . esc_html( $loc ) . '</a></strong> <span class="muted">(most recent)</span>';
        } else {
            echo '<a href="' . esc_url( $loc ) . '">' . esc_html( $loc ) . '</a>';
        }
        echo '</td>';
        if ( $has_lastmod ) {
            echo '<td class="lastmod">' . esc_html( $lastmod ) . '</td>';
        }
        echo '</tr>';
    }

    echo '</tbody></table>';
    acecrawl_sitemap_render_html_footer();
}

function acecrawl_sitemap_render_sitemap_html( $url_list ) {
    if ( ! is_array( $url_list ) ) {
        $url_list = array();
    }

    $has_lastmod    = false;
    $has_changefreq = false;
    $has_priority   = false;
    foreach ( $url_list as $entry ) {
        if ( ! empty( $entry['lastmod'] ) ) {
            $has_lastmod = true;
        }
        if ( ! empty( $entry['changefreq'] ) ) {
            $has_changefreq = true;
        }
        if ( ! empty( $entry['priority'] ) ) {
            $has_priority = true;
        }
    }

    acecrawl_sitemap_render_html_header( 'XML Sitemap', count( $url_list ), 'sitemap' );
    echo '<table id="sitemap__table"><thead><tr><th class="loc">' . esc_html__( 'URL', 'ace-crawl-enhancer' ) . '</th>';
    if ( $has_lastmod ) {
        echo '<th class="lastmod">' . esc_html__( 'Last Modified', 'ace-crawl-enhancer' ) . '</th>';
    }
    if ( $has_changefreq ) {
        echo '<th class="changefreq">' . esc_html__( 'Change Frequency', 'ace-crawl-enhancer' ) . '</th>';
    }
    if ( $has_priority ) {
        echo '<th class="priority">' . esc_html__( 'Priority', 'ace-crawl-enhancer' ) . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ( $url_list as $entry ) {
        $loc        = isset( $entry['loc'] ) ? esc_url( $entry['loc'] ) : '';
        $lastmod    = isset( $entry['lastmod'] ) ? esc_html( (string) $entry['lastmod'] ) : '—';
        $changefreq = isset( $entry['changefreq'] ) ? esc_html( (string) $entry['changefreq'] ) : '—';
        $priority   = isset( $entry['priority'] ) ? esc_html( (string) $entry['priority'] ) : '—';

        if ( '' === $loc ) {
            continue;
        }

        echo '<tr><td class="loc"><a href="' . esc_url( $loc ) . '">' . esc_html( $loc ) . '</a></td>';
        if ( $has_lastmod ) {
            echo '<td class="lastmod">' . esc_html( $lastmod ) . '</td>';
        }
        if ( $has_changefreq ) {
            echo '<td class="changefreq">' . esc_html( $changefreq ) . '</td>';
        }
        if ( $has_priority ) {
            echo '<td class="priority">' . esc_html( $priority ) . '</td>';
        }
        echo '</tr>';
    }

    echo '</tbody></table>';
    acecrawl_sitemap_render_html_footer();
}

function acecrawl_sitemap_redirect_legacy_urls() {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) || ! acecrawl_sitemap_is_enabled( 'enable_legacy_redirects' ) ) {
        return;
    }

    if ( headers_sent() ) {
        return;
    }

    $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? strtolower( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
    $is_legacy   = false !== strpos( $request_uri, 'wp-sitemap' )
        || false !== strpos( $request_uri, 'sitemap=index' )
        || false !== strpos( $request_uri, 'sitemap-stylesheet=' );

    if ( ! $is_legacy ) {
        return;
    }

    $stylesheet = sanitize_key( get_query_var( 'sitemap-stylesheet' ) );
    if ( $stylesheet ) {
        if ( false === strpos( $request_uri, 'sitemap-stylesheet=' ) ) {
            $target = home_url( '/?sitemap-stylesheet=' . $stylesheet );
            wp_safe_redirect( $target, 301 );
            exit;
        }

        return;
    }

    $sitemap = sanitize_key( get_query_var( 'sitemap' ) );
    if ( 'index' === $sitemap ) {
        wp_safe_redirect( home_url( '/sitemap.xml' ), 301 );
        exit;
    }

    if ( $sitemap ) {
        $subtype = sanitize_key( get_query_var( 'sitemap-subtype' ) );
        $page    = absint( get_query_var( 'paged' ) );
        if ( $page < 1 ) {
            $page = 1;
        }

        $target = acecrawl_sitemap_build_custom_url( $sitemap, $subtype, $page );
        if ( $target ) {
            wp_safe_redirect( $target, 301 );
            exit;
        }
    }
}
add_action( 'template_redirect', 'acecrawl_sitemap_redirect_legacy_urls', 0 );

function acecrawl_sitemap_disable_canonical_redirects( $redirect_url, $requested_url ) {
    if ( ! acecrawl_sitemap_is_enabled( 'disable_canonical_redirects' ) ) {
        return $redirect_url;
    }

    if ( get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) ) {
        return false;
    }

    $path = '';
    if ( is_string( $requested_url ) && $requested_url ) {
        $path = wp_parse_url( $requested_url, PHP_URL_PATH );
    }

    if ( ! $path && isset( $_SERVER['REQUEST_URI'] ) ) {
        $path = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
    }

    if ( $path && preg_match( '~/(sitemap\.xml|sitemap\.xsl|sitemap-index\.xsl)$~i', $path ) ) {
        return false;
    }

    if ( $path && false !== stripos( $path, 'wp-sitemap' ) ) {
        return false;
    }

    if ( $path ) {
        $routes = acecrawl_sitemap_custom_routes();
        foreach ( array_keys( $routes ) as $slug ) {
            if ( preg_match( '~/' . preg_quote( $slug, '~' ) . '-\d+(\.xml)?$~i', $path ) ) {
                return false;
            }
        }
    }

    return $redirect_url;
}
add_filter( 'redirect_canonical', 'acecrawl_sitemap_disable_canonical_redirects', 0, 2 );

function acecrawl_sitemap_stylesheet_urls( $url, $type ) {
    if ( 'sitemap' === $type ) {
        return home_url( '/?sitemap-stylesheet=sitemap&v=' . ACECRAWL_SITEMAP_POWERTOOLS_VERSION );
    }

    return home_url( '/?sitemap-stylesheet=index&v=' . ACECRAWL_SITEMAP_POWERTOOLS_VERSION );
}

/**
 * Hook one of core's sitemap stylesheet filters, on the WordPress versions that still use them.
 *
 * WordPress 7.2 dropped XSL stylesheets from core sitemaps, because browsers are removing XSLT.
 * From 7.2 the wp_sitemaps_stylesheet_* filters are deprecated and their results ignored, and
 * a callback left on one logs a deprecation notice on every sitemap request. Before 7.2 they
 * are still how the stylesheet is kept off the sitemap and how its content is adjusted.
 *
 * @param string   $hook     A wp_sitemaps_stylesheet_* filter name.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 */
function acecrawl_sitemap_add_stylesheet_filter( $hook, $callback, $priority = 10 ) {
    if ( acecrawl_sitemap_core_has_stylesheets() ) {
        add_filter( $hook, $callback, $priority );
    }
}

/**
 * Whether this WordPress still builds XSL stylesheets for core sitemaps (before 7.2).
 */
function acecrawl_sitemap_core_has_stylesheets() {
    $version = function_exists( 'wp_get_wp_version' ) ? wp_get_wp_version() : ( $GLOBALS['wp_version'] ?? '' );
    return version_compare( (string) $version, '7.2-alpha', '<' );
}

function acecrawl_sitemap_stylesheet_url( $url ) {
    return false;
}
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_url', 'acecrawl_sitemap_stylesheet_url' );

function acecrawl_sitemap_stylesheet_index_url( $url ) {
    return false;
}
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_index_url', 'acecrawl_sitemap_stylesheet_index_url' );

function acecrawl_sitemap_get_authors_provider() {
    if ( ! class_exists( 'WP_Sitemaps_Users' ) ) {
        return null;
    }

    if ( ! class_exists( 'AceCrawl_Authors_Sitemaps_Provider' ) ) {
        class AceCrawl_Authors_Sitemaps_Provider extends WP_Sitemaps_Users {
            public function __construct() {
                parent::__construct();
                $this->name = 'authors';
            }
        }
    }

    return new AceCrawl_Authors_Sitemaps_Provider();
}

function acecrawl_sitemap_register_authors_provider( $wp_sitemaps ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_authors_provider' ) ) {
        return;
    }

    $provider = acecrawl_sitemap_get_authors_provider();
    if ( ! $provider ) {
        return;
    }

    $wp_sitemaps->registry->add_provider( 'authors', $provider );
}
add_action( 'wp_sitemaps_init', 'acecrawl_sitemap_register_authors_provider' );

function acecrawl_sitemap_disable_users_provider( $provider, $name ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_authors_provider' ) ) {
        return $provider;
    }

    if ( 'users' !== $name ) {
        return $provider;
    }

    return false;
}
add_filter( 'wp_sitemaps_add_provider', 'acecrawl_sitemap_disable_users_provider', 20, 2 );

function acecrawl_sitemap_disable_excluded_providers( $provider, $name ) {
    $excluded_providers = acecrawl_sitemap_excluded_sitemap_providers();
    if ( in_array( sanitize_key( (string) $name ), $excluded_providers, true ) ) {
        return false;
    }

    return $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'acecrawl_sitemap_disable_excluded_providers', 25, 2 );

function acecrawl_sitemap_post_types_filter( $post_types ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        $excluded_post_types = acecrawl_sitemap_excluded_sitemap_post_types();
        foreach ( $excluded_post_types as $post_type ) {
            if ( isset( $post_types[ $post_type ] ) ) {
                unset( $post_types[ $post_type ] );
            }
        }
        return $post_types;
    }

    if ( isset( $post_types['post'] ) ) {
        unset( $post_types['post'] );
    }

    $excluded_post_types = acecrawl_sitemap_excluded_sitemap_post_types();
    foreach ( $excluded_post_types as $post_type ) {
        if ( isset( $post_types[ $post_type ] ) ) {
            unset( $post_types[ $post_type ] );
        }
    }

    return $post_types;
}
add_filter( 'wp_sitemaps_post_types', 'acecrawl_sitemap_post_types_filter' );

function acecrawl_sitemap_taxonomies_filter( $taxonomies ) {
    $excluded_taxonomies = acecrawl_sitemap_excluded_sitemap_taxonomies();

    foreach ( $excluded_taxonomies as $taxonomy ) {
        if ( isset( $taxonomies[ $taxonomy ] ) ) {
            unset( $taxonomies[ $taxonomy ] );
        }
    }

    return $taxonomies;
}
add_filter( 'wp_sitemaps_taxonomies', 'acecrawl_sitemap_taxonomies_filter' );

/**
 * Collapse no-op segments out of a URL's path.
 *
 * A site can lift its category archives to the root by setting the category
 * base to ".", and get_term_link() then hands back paths like /./football/.
 * The archive resolves either way, so nothing looks broken on the site, but
 * every term URL in the sitemap goes to search engines with the "/./" still
 * in it. Normalise the path so what we publish is the URL we actually want
 * indexed.
 *
 * @param string $url URL to tidy.
 * @return string
 */
function acecrawl_sitemap_normalise_url( $url ) {
    if ( ! is_string( $url ) || false === strpos( $url, '/' ) ) {
        return $url;
    }

    $parts = wp_parse_url( $url );
    if ( empty( $parts['path'] ) ) {
        return $url;
    }

    $path = preg_replace( '#/\.(?=/|$)#', '', $parts['path'] );
    $path = preg_replace( '#/{2,}#', '/', $path );
    if ( '' === $path ) {
        $path = '/';
    }

    if ( $path === $parts['path'] ) {
        return $url;
    }

    return ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//' )
        . ( isset( $parts['host'] ) ? $parts['host'] : '' )
        . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
        . $path
        . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
}

/**
 * Tidy the URL on a taxonomy sitemap entry.
 *
 * Only taxonomy entries are filtered: term links are the one place a rewrite
 * base can inject a no-op segment, and post, page and author URLs are not
 * built that way.
 *
 * @param array $entry Sitemap entry.
 * @return array
 */
function acecrawl_sitemap_normalise_taxonomy_entry( $entry ) {
    if ( isset( $entry['loc'] ) ) {
        $entry['loc'] = acecrawl_sitemap_normalise_url( $entry['loc'] );
    }

    return $entry;
}
add_filter( 'wp_sitemaps_taxonomies_entry', 'acecrawl_sitemap_normalise_taxonomy_entry' );

/**
 * Tidy every term link the site builds.
 *
 * The canonical and the sitemap were fixed at the point of output, but the
 * links in menus, category lists and post meta come straight from
 * get_term_link() and still carried the "/./". They are internal links
 * pointing at a form the canonical says is not the URL, so normalise at
 * source and let every consumer inherit it.
 *
 * Runs late so it tidies whatever earlier filters — including this
 * plugin's own root-level tag links at priority 20 — have produced.
 *
 * @param string $termlink Term URL.
 * @return string
 */
function acecrawl_sitemap_normalise_term_link( $termlink ) {
    return acecrawl_sitemap_normalise_url( $termlink );
}
add_filter( 'term_link', 'acecrawl_sitemap_normalise_term_link', 99 );

function acecrawl_sitemap_should_short_circuit_posts_sitemap( $post_type ) {
    if ( ! post_type_exists( $post_type ) ) {
        return false;
    }

    $post_type_object = get_post_type_object( $post_type );
    if ( ! $post_type_object || ! is_post_type_viewable( $post_type_object ) ) {
        return false;
    }

    return true;
}

function acecrawl_sitemap_posts_order_sql( $post_type ) {
    global $wpdb;

    if ( 'post' === $post_type ) {
        return "{$wpdb->posts}.post_modified DESC, {$wpdb->posts}.ID DESC";
    }

    return "{$wpdb->posts}.ID ASC";
}

function acecrawl_sitemap_get_noindex_meta_map( $post_ids ) {
    global $wpdb;
    $noindex_predicate = acecrawl_noindex_post_sql_predicate( '' );

    $post_ids = array_values( array_filter( array_map( 'intval', (array) $post_ids ) ) );
    if ( empty( $post_ids ) ) {
        return array();
    }

    $placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
    $sql          = $wpdb->prepare(
        "SELECT post_id, meta_key, meta_value
        FROM {$wpdb->postmeta}
        WHERE post_id IN ({$placeholders})
            AND {$noindex_predicate}",
        array_merge( $post_ids, acecrawl_noindex_post_sql_values() )
    );
    $rows         = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above.
    if ( $wpdb->last_error ) {
        throw new RuntimeException( 'Cannot verify sitemap noindex metadata.' );
    }
    $excluded_ids = array();

    if ( $rows ) {
        foreach ( $rows as $row ) {
            $excluded_ids[ (int) $row->post_id ] = true;
        }
    }

    return $excluded_ids;
}

function acecrawl_sitemap_get_visible_post_ids_for_page( $post_type, $page_num, $per_page ) {
    global $wpdb;

    if ( acecrawl_sitemap_stable_pages_supported( $post_type ) ) {
        $map = acecrawl_sitemap_page_map( $post_type );
        if ( $map ) {
            $range = acecrawl_sitemap_page_range( $map, (int) $page_num );
            return $range ? acecrawl_sitemap_visible_ids_in_range( $post_type, $range[0], $range[1] ) : array();
        }
    }

    $page_num = max( 1, (int) $page_num );
    $per_page = max( 1, (int) $per_page );
    $offset   = ( $page_num - 1 ) * $per_page;
    $collected_ids = array();
    $visible_seen  = 0;
    $scan_offset   = 0;
    $batch_size    = max( 250, $per_page * 2 );
    $order_sql     = acecrawl_sitemap_posts_order_sql( $post_type );

    while ( count( $collected_ids ) < $per_page ) {
        $sql = $wpdb->prepare(
            "SELECT ID
            FROM {$wpdb->posts}
            WHERE post_type = %s
                AND post_status = 'publish'
            ORDER BY {$order_sql}
            LIMIT %d, %d",
            $post_type,
            $scan_offset,
            $batch_size
        );
        $candidate_ids = array_map( 'intval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above.

        if ( empty( $candidate_ids ) ) {
            break;
        }

        $excluded_ids = acecrawl_sitemap_get_noindex_meta_map( $candidate_ids );
        // Site-level opt-out for URLs that are published and indexable but do not belong in a
        // sitemap — e.g. a page whose canonical points at another URL, which Search Console
        // would only ever report as "Duplicate, Google chose different canonical". Additive:
        // defaults to no exclusions, so existing sites are unaffected.
        $filtered_out = apply_filters( 'acecrawl_sitemap_excluded_post_ids', array(), $post_type );
        foreach ( (array) $filtered_out as $fid ) {
            $excluded_ids[ (int) $fid ] = true;
        }
        foreach ( $candidate_ids as $candidate_id ) {
            if ( isset( $excluded_ids[ $candidate_id ] ) ) {
                continue;
            }

            if ( $visible_seen < $offset ) {
                ++$visible_seen;
                continue;
            }

            $collected_ids[] = $candidate_id;
            if ( count( $collected_ids ) >= $per_page ) {
                break;
            }
        }

        if ( count( $candidate_ids ) < $batch_size ) {
            break;
        }

        $scan_offset += $batch_size;
    }

    return $collected_ids;
}

function acecrawl_sitemap_get_visible_post_count( $post_type ) {
    global $wpdb;
    $noindex_predicate = acecrawl_noindex_post_sql_predicate( 'pm' );

    $published_count = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(ID)
            FROM {$wpdb->posts}
            WHERE post_type = %s
                AND post_status = 'publish'",
            $post_type
        )
    );

    if ( $wpdb->last_error ) {
        throw new RuntimeException( 'Cannot count published sitemap posts.' );
    }
    if ( $published_count < 1 ) {
        return 0;
    }

    // The predicate is a fixed helper fragment with a fixed pm alias; its values are prepared below.
    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The predicate contains fixed SQL and placeholders only.
    $excluded_count = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(DISTINCT pm.post_id)
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p
                ON p.ID = pm.post_id
            WHERE p.post_type = %s
                AND p.post_status = 'publish'
                AND {$noindex_predicate}",
            array_merge( array( $post_type ), acecrawl_noindex_post_sql_values() )
        )
    );

    if ( $wpdb->last_error ) {
        throw new RuntimeException( 'Cannot verify sitemap noindex count.' );
    }
    $filtered_out = apply_filters( 'acecrawl_sitemap_excluded_post_ids', array(), $post_type );

    // Only subtract per-site excluded ids that are actually published posts of this type and are
    // NOT already counted in $excluded_count (i.e. not already noindex). Subtracting the raw
    // filtered-out count blind double-counted any id that was both filtered and noindex, and
    // counted ids of other post types or non-published ids, so max_num_pages under-reported and
    // the last page of URLs was silently dropped from the index.
    $filtered_ids = array_unique( array_map( 'intval', (array) $filtered_out ) );
    $extra        = 0;
    if ( $filtered_ids ) {
        $filtered_ids = array_values( $filtered_ids );
        $placeholders = implode( ', ', array_fill( 0, count( $filtered_ids ), '%d' ) );
        // The ID list contains only %d placeholders; the predicate is fixed SQL with prepared values.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- No user-supplied SQL is interpolated.
        $extra = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(p.ID) FROM {$wpdb->posts} p
                WHERE p.ID IN ({$placeholders})
                    AND p.post_type = %s
                    AND p.post_status = 'publish'
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} pm
                        WHERE pm.post_id = p.ID
                            AND {$noindex_predicate}
                    )",
                array_merge( $filtered_ids, array( $post_type ), acecrawl_noindex_post_sql_values() )
            )
        );
        if ( $wpdb->last_error ) {
            throw new RuntimeException( 'Cannot verify sitemap exclusions.' );
        }
    }

    return max( 0, $published_count - $excluded_count - $extra );
}

/* ------------------------------------------------------------ Stable pages */

/**
 * Stable page membership for ID-ordered post types under background generation.
 *
 * Offset paging puts post N on page ceil(N / per page), so one post published, removed or
 * noindexed moves every later post along a slot and every later page changes. On a site that
 * publishes all day that left every page permanently stale and the worker never caught up.
 * Instead each page owns a fixed ID range, recorded once in a small page map: an edit changes
 * exactly one page, a page is a single range query however deep it sits, and new posts fill
 * the open-ended last page until it splits. Pages that thin out below a fill floor (or empty)
 * trigger one full rebalance. Ordering is unchanged (ID ascending), so a page holds the same
 * posts it would have held, give or take what has since been removed.
 */
function acecrawl_sitemap_stable_pages_supported( $post_type ) {
    global $wpdb;
    $on = function_exists( 'acecrawl_sitemap_gen_enabled' ) && acecrawl_sitemap_gen_enabled()
        && "{$wpdb->posts}.ID ASC" === acecrawl_sitemap_posts_order_sql( $post_type );
    return (bool) apply_filters( 'acecrawl_sitemap_stable_pages', $on, $post_type );
}

/** Published, not noindexed, not excluded by filter: IDs after $after up to $upto (null = open). */
function acecrawl_sitemap_visible_ids_in_range( $post_type, $after = 0, $upto = null ) {
    global $wpdb;
    $noindex_predicate = acecrawl_noindex_post_sql_predicate( 'pm' );

    $upper = null === $upto ? '' : $wpdb->prepare( ' AND p.ID <= %d', (int) $upto );
    // The optional upper bound is prepared as an integer; the predicate is fixed SQL with prepared values.
    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Both interpolated fragments are trusted.
    $ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
        "SELECT p.ID
        FROM {$wpdb->posts} p
        WHERE p.post_type = %s
            AND p.post_status = 'publish'
            AND p.ID > %d{$upper}
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->postmeta} pm
                WHERE pm.post_id = p.ID
                    AND {$noindex_predicate}
            )
        ORDER BY p.ID ASC",
        array_merge( array( $post_type, (int) $after ), acecrawl_noindex_post_sql_values() )
    ) ) );
    if ( $wpdb->last_error ) {
        throw new RuntimeException( 'Cannot verify sitemap page visibility.' );
    }

    $filtered = (array) apply_filters( 'acecrawl_sitemap_excluded_post_ids', array(), $post_type );
    if ( $filtered && $ids ) {
        $ids = array_values( array_diff( $ids, array_map( 'intval', $filtered ) ) );
    }
    return $ids;
}

/** Stored page maps, keyed by post type. Lives in the generation store beside the sequences. */
function acecrawl_sitemap_page_maps() {
    return function_exists( 'acecrawl_sitemap_gen_meta_get' ) ? (array) acecrawl_sitemap_gen_meta_get( 'pagemap' ) : array();
}

/** The stored map for a type when it is usable at the current page size, else null. Never builds. */
function acecrawl_sitemap_stored_page_map( $post_type ) {
    $map = acecrawl_sitemap_page_maps()[ $post_type ] ?? null;
    return is_array( $map ) && (int) ( $map['per'] ?? 0 ) === acecrawl_sitemap_effective_post_max_urls() ? $map : null;
}

/** The map for a type, built on first use (or when the page size changed). */
function acecrawl_sitemap_page_map( $post_type ) {
    if ( ! acecrawl_sitemap_stable_pages_supported( $post_type ) ) {
        return null;
    }
    $map = acecrawl_sitemap_stored_page_map( $post_type );
    return $map ? $map : acecrawl_sitemap_rebuild_page_map( $post_type );
}

/** Lay pages out afresh from the current visible IDs. Every page of the type changes. */
function acecrawl_sitemap_rebuild_page_map( $post_type ) {
    $per    = acecrawl_sitemap_effective_post_max_urls();
    $chunks = array_chunk( acecrawl_sitemap_visible_ids_in_range( $post_type ), $per );
    $bounds = array();
    foreach ( array_slice( $chunks, 0, -1 ) as $chunk ) {
        $bounds[] = (int) end( $chunk );
    }
    $map = array( 'per' => $per, 'b' => $bounds, 'n' => count( $chunks ), 'built' => time(), 'checked' => time() );

    acecrawl_sitemap_gen_meta_update( 'pagemap', function ( $maps ) use ( $post_type, $map ) {
        $maps[ $post_type ] = $map;
        return $maps;
    } );
    // A scope-wide mark, written now, so pages built from here on are current.
    acecrawl_sitemap_gen_mark_dirty( 'posts:' . $post_type, true );
    return $map;
}

/** [after, upto] for a page (upto null on the open-ended last page), or null when out of range. */
function acecrawl_sitemap_page_range( array $map, $page ) {
    $page = (int) $page;
    if ( $page < 1 || $page > (int) $map['n'] ) {
        return null;
    }
    $after = 1 === $page ? 0 : (int) $map['b'][ $page - 2 ];
    $upto  = $page === (int) $map['n'] ? null : (int) $map['b'][ $page - 1 ];
    return array( $after, $upto );
}

/** The page an ID belongs to under a map: the first page whose bound reaches it. */
function acecrawl_sitemap_page_for_id( array $map, $id ) {
    if ( (int) $map['n'] < 1 ) {
        return 0;
    }
    $bounds = $map['b'];
    $lo     = 0;
    $hi     = count( $bounds );
    while ( $lo < $hi ) {
        $mid = intdiv( $lo + $hi, 2 );
        if ( (int) $bounds[ $mid ] >= (int) $id ) {
            $hi = $mid;
        } else {
            $lo = $mid + 1;
        }
    }
    return $lo + 1;
}

/** True when the site runs on the SQLite database layer (WordPress Playground, for one). */
function acecrawl_sitemap_db_is_sqlite() {
    global $wpdb;
    return ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) || ( class_exists( 'WP_SQLite_DB', false ) && $wpdb instanceof WP_SQLite_DB );
}

/** Visible posts per page in one grouped query (index = page - 1). */
function acecrawl_sitemap_page_counts( $post_type, array $map ) {
    global $wpdb;
    $noindex_predicate = acecrawl_noindex_post_sql_predicate( 'pm' );
    $n = (int) $map['n'];
    if ( $n < 1 ) {
        return array();
    }
    // INTERVAL(ID, b1+1, b2+1, ...) is the zero-based page of each ID.
    $bounds       = array_map( function ( $b ) { return (int) $b + 1; }, $map['b'] );
    if ( ! $bounds ) {
        $bounds = array( PHP_INT_MAX ); // No boundaries: every ID falls in page 0.
    }
    if ( acecrawl_sitemap_db_is_sqlite() ) {
        // SQLite has no INTERVAL(); the same zero-based page as a portable CASE.
        $page_sql = 'CASE';
        foreach ( array_keys( $bounds ) as $i ) {
            $page_sql .= ' WHEN p.ID < %d THEN ' . (int) $i;
        }
        $page_sql .= ' ELSE ' . count( $bounds ) . ' END';
    } else {
        $page_sql = 'INTERVAL(p.ID, ' . implode( ', ', array_fill( 0, count( $bounds ), '%d' ) ) . ')';
    }
    // Page bounds are %d placeholders and the noindex predicate is fixed SQL with prepared values.
    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Both interpolated fragments are trusted.
    $rows         = $wpdb->get_results( $wpdb->prepare(
        "SELECT {$page_sql} AS k, COUNT(*) AS c, MAX(p.post_modified_gmt) AS m
        FROM {$wpdb->posts} p
        WHERE p.post_type = %s
            AND p.post_status = 'publish'
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->postmeta} pm
                WHERE pm.post_id = p.ID
                    AND {$noindex_predicate}
            )
        GROUP BY k",
        array_merge( $bounds, array( $post_type ), acecrawl_noindex_post_sql_values() )
    ) );
    if ( $wpdb->last_error ) {
        throw new RuntimeException( 'Cannot count visible sitemap page posts.' );
    }
    $out = array_fill( 0, $n, array( 'c' => 0, 'm' => '' ) );
    foreach ( (array) $rows as $row ) {
        $out[ min( $n - 1, (int) $row->k ) ] = array( 'c' => (int) $row->c, 'm' => (string) $row->m );
    }
    return $out;
}

/**
 * Keep a map in shape, at most once a minute: split an overgrown last page (only the last
 * page and the new ones change) and rebalance when any earlier page has thinned below the
 * fill floor (every page changes, so this is meant to be rare).
 */
function acecrawl_sitemap_maintain_page_map( $post_type ) {
    $map = acecrawl_sitemap_page_map( $post_type );
    if ( ! $map || time() - (int) ( $map['checked'] ?? 0 ) < (int) apply_filters( 'acecrawl_sitemap_stable_pages_check_interval', MINUTE_IN_SECONDS ) ) {
        return $map;
    }

    $per    = (int) $map['per'];
    $n      = (int) $map['n'];
    $counts = acecrawl_sitemap_page_counts( $post_type, $map );
    $floor  = (float) apply_filters( 'acecrawl_sitemap_stable_pages_min_fill', 0.25, $post_type );

    for ( $i = 0; $i < $n - 1; $i++ ) {
        if ( $counts[ $i ]['c'] < max( 1, (int) floor( $per * $floor ) ) ) {
            return acecrawl_sitemap_rebuild_page_map( $post_type );
        }
    }

    if ( $n < 1 ) {
        // Nothing was visible when the map was laid out; lay it out again once something is.
        $any = acecrawl_sitemap_visible_ids_in_range( $post_type );
        return $any ? acecrawl_sitemap_rebuild_page_map( $post_type ) : $map;
    }

    $map['checked'] = time();
    if ( $counts[ $n - 1 ]['c'] > $per ) {
        $last   = acecrawl_sitemap_page_range( $map, $n );
        $chunks = array_chunk( acecrawl_sitemap_visible_ids_in_range( $post_type, $last[0] ), $per );
        foreach ( array_slice( $chunks, 0, -1 ) as $chunk ) {
            $map['b'][] = (int) end( $chunk );
        }
        $map['n'] = count( $map['b'] ) + 1;
        for ( $page = $n; $page <= $map['n']; $page++ ) {
            acecrawl_sitemap_gen_mark_dirty( 'posts:' . $post_type, false, acecrawl_sitemap_gen_url_key( 'posts', $post_type, $page ) );
        }
    }

    acecrawl_sitemap_gen_meta_update( 'pagemap', function ( $maps ) use ( $post_type, $map ) {
        $maps[ $post_type ] = $map;
        return $maps;
    } );
    acecrawl_sitemap_gen_mark_dirty( null, true );
    return $map;
}

/** Before each worker pass: lay out or tidy the map of every type that can use one. */
function acecrawl_sitemap_page_maps_before_pass() {
    foreach ( get_post_types( array( 'public' => true ) ) as $post_type ) {
        if ( acecrawl_sitemap_should_short_circuit_posts_sitemap( $post_type ) && acecrawl_sitemap_stable_pages_supported( $post_type ) ) {
            acecrawl_sitemap_maintain_page_map( $post_type );
        }
    }
}
add_action( 'acecrawl_sitemap_generation_before_pass', 'acecrawl_sitemap_page_maps_before_pass' );

/** A mapped type's pages are tracked per page, so one edit rebuilds one page. */
function acecrawl_sitemap_page_map_keyed_scopes( $scopes, $provider, $subtype ) {
    if ( 'posts' === $provider && $subtype && acecrawl_sitemap_stable_pages_supported( $subtype ) && acecrawl_sitemap_stored_page_map( $subtype ) ) {
        $scopes[] = 'posts:' . $subtype;
    }
    return $scopes;
}
add_filter( 'acecrawl_sitemap_generation_keyed_scopes', 'acecrawl_sitemap_page_map_keyed_scopes', 10, 3 );

/** The page a post lives on, as a generation key; null (whole type) when there is no map. */
function acecrawl_sitemap_page_map_post_key( $key, $post ) {
    if ( null !== $key || ! ( $post instanceof WP_Post ) || ! acecrawl_sitemap_stable_pages_supported( $post->post_type ) ) {
        return $key;
    }
    $map  = acecrawl_sitemap_stored_page_map( $post->post_type );
    $page = $map ? acecrawl_sitemap_page_for_id( $map, $post->ID ) : 0;
    return $page > 0 ? acecrawl_sitemap_gen_url_key( 'posts', $post->post_type, $page ) : null;
}
add_filter( 'acecrawl_sitemap_generation_post_key', 'acecrawl_sitemap_page_map_post_key', 10, 2 );

function acecrawl_sitemap_build_posts_sitemap_url_list( $post_type, $page_num, $post_ids = null ) {
    $per_page = acecrawl_sitemap_effective_post_max_urls();
    $post_ids ??= acecrawl_sitemap_get_visible_post_ids_for_page( $post_type, $page_num, $per_page );

    if ( empty( $post_ids ) ) {
        $url_list = array();
    } else {
        $posts = get_posts(
            array(
                'post_type'              => $post_type,
                'post_status'            => 'publish',
                'post__in'               => $post_ids,
                'orderby'                => 'post__in',
                'posts_per_page'         => count( $post_ids ),
                'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- sitemap lookups must not be altered by other plugins' query filters.
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            )
        );

        $url_list = array();

        if ( 'page' === $post_type && 1 === (int) $page_num && 'posts' === get_option( 'show_on_front' ) ) {
            $sitemap_entry = array(
                'loc' => home_url( '/' ),
            );

            $latest_posts = get_posts(
                array(
                    'post_type'              => 'post',
                    'post_status'            => 'publish',
                    'orderby'                => 'date',
                    'order'                  => 'DESC',
                    'numberposts'            => 1,
                    'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- sitemap lookups must not be altered by other plugins' query filters.
                    'update_post_meta_cache' => false,
                    'update_post_term_cache' => false,
                )
            );

            if ( ! empty( $latest_posts[0]->post_modified_gmt ) ) {
                $sitemap_entry['lastmod'] = wp_date( DATE_W3C, strtotime( $latest_posts[0]->post_modified_gmt ) );
            }

            $url_list[] = apply_filters( 'wp_sitemaps_posts_show_on_front_entry', $sitemap_entry );
        }

        foreach ( $posts as $post ) {
            $sitemap_entry = array(
                'loc'     => get_permalink( $post ),
                'lastmod' => wp_date( DATE_W3C, strtotime( $post->post_modified_gmt ) ),
            );

            $url_list[] = apply_filters( 'wp_sitemaps_posts_entry', $sitemap_entry, $post, $post_type );
        }
    }

    return $url_list;
}

function acecrawl_sitemap_posts_pre_url_list( $url_list, $post_type, $page_num ) {
    if ( null !== $url_list || ! acecrawl_sitemap_should_short_circuit_posts_sitemap( $post_type ) ) {
        return $url_list;
    }

    $cache_key = sprintf(
        'posts_url_list_v%d_%s_%d_%d',
        acecrawl_sitemap_get_cache_version(),
        sanitize_key( $post_type ),
        (int) $page_num,
        acecrawl_sitemap_effective_post_max_urls()
    );

    return acecrawl_sitemap_cache_remember(
        $cache_key,
        function () use ( $post_type, $page_num ) {
            return acecrawl_sitemap_build_posts_sitemap_url_list( $post_type, $page_num );
        },
        array()
    );
}
add_filter( 'wp_sitemaps_posts_pre_url_list', 'acecrawl_sitemap_posts_pre_url_list', 10, 3 );

function acecrawl_sitemap_posts_pre_max_num_pages( $max_num_pages, $post_type ) {
    if ( null !== $max_num_pages || ! acecrawl_sitemap_should_short_circuit_posts_sitemap( $post_type ) ) {
        return $max_num_pages;
    }

    if ( acecrawl_sitemap_stable_pages_supported( $post_type ) ) {
        $map = acecrawl_sitemap_maintain_page_map( $post_type );
        if ( $map ) {
            $min_num_pages = ( 'page' === $post_type && 'posts' === get_option( 'show_on_front' ) ) ? 1 : 0;
            return max( $min_num_pages, (int) $map['n'] );
        }
    }

    $cache_key = sprintf(
        'posts_max_pages_v%d_%s_%d',
        acecrawl_sitemap_get_cache_version(),
        sanitize_key( $post_type ),
        acecrawl_sitemap_effective_post_max_urls()
    );

    return (int) acecrawl_sitemap_cache_remember(
        $cache_key,
        function () use ( $post_type ) {
            $visible_count  = acecrawl_sitemap_get_visible_post_count( $post_type );
            $max_num_pages  = (int) ceil( $visible_count / acecrawl_sitemap_effective_post_max_urls() );
            $min_num_pages  = ( 'page' === $post_type && 'posts' === get_option( 'show_on_front' ) ) ? 1 : 0;

            return max( $min_num_pages, $max_num_pages );
        },
        0
    );
}
add_filter( 'wp_sitemaps_posts_pre_max_num_pages', 'acecrawl_sitemap_posts_pre_max_num_pages', 10, 2 );

function acecrawl_sitemap_posts_query_args( $args, $post_type ) {
    if ( ! is_array( $args ) ) {
        return $args;
    }

    if ( 'post' === $post_type ) {
        $args['orderby'] = array(
            'modified' => 'DESC',
            'ID'       => 'DESC',
        );
        $args['order'] = 'DESC';
    }

    return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'acecrawl_sitemap_posts_query_args', 10, 2 );

function acecrawl_sitemap_max_urls( $max_urls, $object_type ) {
    if ( 'post' === $object_type ) {
        return acecrawl_sitemap_effective_post_max_urls();
    }

    return $max_urls;
}
add_filter( 'wp_sitemaps_max_urls', 'acecrawl_sitemap_max_urls', 10, 2 );

function acecrawl_sitemap_stylesheet_header_html( $context ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_header' ) ) {
        return '';
    }

    $site_name_raw    = get_bloginfo( 'name' );
    $site_name        = esc_xml( $site_name_raw );
    $site_name_attr   = esc_attr( $site_name_raw );
    $site_description = esc_xml( get_bloginfo( 'description' ) );
    $title_suffix     = ( 'index' === $context ) ? 'Sitemap Index' : 'Sitemap';
    $title_line       = esc_xml( trim( $site_name_raw . ' ' . $title_suffix ) );
    $logo_url         = '';

    if ( function_exists( 'get_custom_logo' ) ) {
        $custom_logo_id = get_theme_mod( 'custom_logo' );
        if ( $custom_logo_id ) {
            $logo_url = wp_get_attachment_image_url( $custom_logo_id, 'full' );
        }
    }

    if ( ! $logo_url ) {
        $logo_url = get_site_icon_url( 256 );
    }

    $logo_html = '';
    if ( $logo_url ) {
        $logo_html = '<a class="sitemap-brand__logo" href="' . esc_url( home_url( '/' ) ) . '"><img src="' . esc_url( $logo_url ) . '" alt="' . $site_name_attr . '" /></a>';
    }

    $description_html = '';
    if ( $site_description ) {
        $description_html = '<p class="sitemap-brand__description">' . $site_description . '</p>';
    }

    $index_link_html = '';
    if ( 'index' !== $context && acecrawl_sitemap_is_enabled( 'enable_index_link' ) ) {
        $index_link_html = '<a class="sitemap-brand__index-link" href="' . esc_url( home_url( '/sitemap.xml' ) ) . '">Sitemap Index</a>';
    }

    $header = '<div id="sitemap__header"><div class="sitemap-brand">'
        . $logo_html
        . '<h1 class="sitemap-brand__title">' . $title_line . '</h1>'
        . $description_html
        . $index_link_html
        . '</div></div>';

    return $header;
}

function acecrawl_sitemap_replace_stylesheet_header( $xsl_content ) {
    return acecrawl_sitemap_replace_stylesheet_header_for_context( $xsl_content, 'sitemap' );
}

function acecrawl_sitemap_replace_stylesheet_index_header( $xsl_content ) {
    return acecrawl_sitemap_replace_stylesheet_header_for_context( $xsl_content, 'index' );
}

function acecrawl_sitemap_replace_stylesheet_header_for_context( $xsl_content, $context ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_header' ) ) {
        return $xsl_content;
    }

    $header = acecrawl_sitemap_stylesheet_header_html( $context );
    $pattern = '/<div id="sitemap__header">.*?<\\/div>\\s*<div id="sitemap__content">/s';
    $replacement = $header . "\n\t\t\t\t\t<div id=\"sitemap__content\">";

    $updated = preg_replace( $pattern, $replacement, $xsl_content, 1 );
    if ( is_string( $updated ) ) {
        return $updated;
    }

    return $xsl_content;
}
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_content', 'acecrawl_sitemap_replace_stylesheet_header' );
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_index_content', 'acecrawl_sitemap_replace_stylesheet_index_header' );

function acecrawl_sitemap_fix_stylesheet_namespaces( $xsl_content ) {
    if ( false === strpos( $xsl_content, '<xsl:stylesheet' ) ) {
        return $xsl_content;
    }

    $needs_xsl_namespace     = false === strpos( $xsl_content, 'xmlns:xsl=' );
    $needs_sitemap_namespace = false === strpos( $xsl_content, 'xmlns:sitemap=' );

    if ( ! $needs_xsl_namespace && ! $needs_sitemap_namespace ) {
        return $xsl_content;
    }

    $updated = preg_replace_callback(
        '/<xsl:stylesheet\\b[^>]*>/',
        function ( $matches ) use ( $needs_xsl_namespace, $needs_sitemap_namespace ) {
            $tag = $matches[0];
            if ( $needs_xsl_namespace && false === strpos( $tag, 'xmlns:xsl=' ) ) {
                $tag = preg_replace(
                    '/<xsl:stylesheet\\b/',
                    '<xsl:stylesheet xmlns:xsl="http://www.w3.org/1999/XSL/Transform"',
                    $tag,
                    1
                );
            }

            if ( $needs_sitemap_namespace && false === strpos( $tag, 'xmlns:sitemap=' ) ) {
                $tag = preg_replace(
                    '/<xsl:stylesheet\\b/',
                    '<xsl:stylesheet xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9"',
                    $tag,
                    1
                );
            }

            return $tag;
        },
        $xsl_content,
        1
    );

    if ( is_string( $updated ) ) {
        return $updated;
    }

    return $xsl_content;
}
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_content', 'acecrawl_sitemap_fix_stylesheet_namespaces', 9999 );
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_index_content', 'acecrawl_sitemap_fix_stylesheet_namespaces', 9999 );

function acecrawl_sitemap_parse_loc( $loc ) {
    $parsed = array(
        'provider' => '',
        'subtype'  => '',
        'page'     => 0,
    );

    if ( preg_match( '~wp-sitemap-([a-z]+?)(?:-([a-z0-9_-]+))?-(\\d+)\\.xml~', $loc, $matches ) ) {
        $parsed['provider'] = $matches[1];
        $parsed['subtype']  = isset( $matches[2] ) ? $matches[2] : '';
        $parsed['page']     = (int) $matches[3];
        return $parsed;
    }

    if ( preg_match( '~[\\?&]sitemap=([^&]+)~', $loc, $matches ) ) {
        $parsed['provider'] = sanitize_key( $matches[1] );
    }

    if ( preg_match( '~[\\?&]sitemap-subtype=([^&]+)~', $loc, $matches ) ) {
        $parsed['subtype'] = sanitize_key( $matches[1] );
    }

    if ( preg_match( '~[\\?&]paged=(\\d+)~', $loc, $matches ) ) {
        $parsed['page'] = (int) $matches[1];
    }

    return $parsed;
}

function acecrawl_sitemap_route_lookup() {
    static $blogs = array();
    $blog_id = get_current_blog_id();
    if ( ! array_key_exists( $blog_id, $blogs ) ) {
        $blogs[ $blog_id ] = null;
    }
    $cache =& $blogs[ $blog_id ];

    if ( null !== $cache ) {
        return $cache;
    }

    $routes = acecrawl_sitemap_custom_routes();
    $lookup = array();

    foreach ( $routes as $slug => $route ) {
        $key = $route['provider'] . '|' . (string) $route['subtype'];
        if ( ! isset( $lookup[ $key ] ) ) {
            $lookup[ $key ] = $slug;
        }
    }

    $cache = $lookup;
    return $cache;
}

function acecrawl_sitemap_custom_loc_for_entry( $entry, $object_type, $object_subtype, $page ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) ) {
        return $entry;
    }

    // Custom .xml routes need rewrite rules. With plain permalinks retain core's
    // query-string URL, which also keeps the current multisite subdirectory.
    global $wp_rewrite;
    if ( $wp_rewrite && ! $wp_rewrite->using_permalinks() ) {
        return $entry;
    }

    if ( empty( $entry['loc'] ) ) {
        return $entry;
    }

    $parsed = acecrawl_sitemap_parse_loc( $entry['loc'] );
    if ( empty( $parsed['provider'] ) || empty( $parsed['page'] ) ) {
        return $entry;
    }

    $lookup = acecrawl_sitemap_route_lookup();
    $key    = $parsed['provider'] . '|' . (string) $parsed['subtype'];

    if ( ! isset( $lookup[ $key ] ) ) {
        return $entry;
    }

    $slug = trim( $lookup[ $key ], '/' );
    if ( '' === $slug ) {
        return $entry;
    }

    $max_pages = acecrawl_sitemap_get_max_pages_for_route( $parsed['provider'], $parsed['subtype'] );
    if ( 1 === (int) $parsed['page'] && $max_pages <= 1 ) {
        $entry['loc'] = home_url( '/' . $slug . '.xml' );
    } else {
        $entry['loc'] = home_url( '/' . $slug . '-' . $parsed['page'] . '.xml' );
    }
    return $entry;
}
add_filter( 'wp_sitemaps_index_entry', 'acecrawl_sitemap_custom_loc_for_entry', 10, 4 );

function acecrawl_sitemap_index_entry_lastmod( $entry, $object_type, $object_subtype, $page ) {
    if ( ! is_array( $entry ) ) {
        return $entry;
    }

    if ( ! empty( $entry['lastmod'] ) ) {
        return $entry;
    }

    if ( ! acecrawl_sitemap_should_set_index_lastmod( $object_type, $object_subtype ) ) {
        return $entry;
    }

    $lastmod = acecrawl_sitemap_get_index_entry_lastmod( $object_type, $object_subtype, $page );
    if ( $lastmod ) {
        $entry['lastmod'] = $lastmod;
    }

    return $entry;
}
add_filter( 'wp_sitemaps_index_entry', 'acecrawl_sitemap_index_entry_lastmod', 20, 4 );

function acecrawl_sitemap_should_set_index_lastmod( $provider, $subtype ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_index_lastmod' ) ) {
        return false;
    }

    // Keep this fast: only compute lastmod for primary content sitemaps.
    // "news" maps to posts; "posts" covers core posts/pages/custom types.
    $provider = sanitize_key( (string) $provider );
    $subtype  = sanitize_key( (string) $subtype );

    // Core's WP_Sitemaps_Posts announces itself as object_type "post" (SINGULAR) in the
    // wp_sitemaps_index_entry filter, while everything internal here says "posts". The gate
    // compared against the plural only, so it never matched a single entry core produced and
    // index lastmod has been dead since it shipped — on every site, post/page included.
    if ( 'post' === $provider ) {
        $provider = 'posts';
    }

    if ( 'news' === $provider ) {
        return true;
    }

    if ( 'posts' !== $provider ) {
        return false;
    }

    if ( '' === $subtype || 'post' === $subtype || 'page' === $subtype ) {
        return true;
    }

    // Viewable custom types qualify too. On a site whose content lives in a CPT (one site's
    // 'story' is 88 of its 99 index entries) the old post/page-only rule left the entire index
    // bare. The cost fear that motivated the narrow rule does not apply to this implementation:
    // lastmod is one get_lastpostmodified() per type, memoised per request AND persistently
    // cached, not a per-sub-sitemap scan.
    $object = get_post_type_object( $subtype );

    return $object && is_post_type_viewable( $object );
}

function acecrawl_sitemap_get_index_entry_lastmod( $provider, $subtype, $page ) {
    static $cache = array();

    $page = (int) $page;
    if ( $page < 1 ) {
        $page = 1;
    }

    $key = get_current_blog_id() . '|' . $provider . '|' . (string) $subtype . '|' . $page;
    if ( array_key_exists( $key, $cache ) ) {
        return $cache[ $key ];
    }

    $cache[ $key ] = '';

    $persistent_key = sprintf(
        'index_lastmod_v%d_%s_%s_%d',
        acecrawl_sitemap_get_cache_version(),
        sanitize_key( (string) $provider ),
        sanitize_key( (string) $subtype ),
        $page
    );
    $cached = acecrawl_sitemap_cache_get( $persistent_key );
    if ( is_string( $cached ) && '' !== $cached ) {
        $cache[ $key ] = $cached;
        return $cache[ $key ];
    }

    if ( ! function_exists( 'wp_sitemaps_get_server' ) ) {
        return $cache[ $key ];
    }

    $post_type = '';
    if ( 'news' === $provider ) {
        $post_type = 'post';
    } elseif ( 'posts' === $provider || 'post' === $provider ) { // core announces the singular
        $post_type = $subtype ? $subtype : 'post';
    }

    // With stable pages each page knows its own newest change, so a crawler re-reads only the
    // pages that moved instead of every page carrying the type-wide date.
    if ( $post_type && in_array( $provider, array( 'posts', 'post' ), true ) ) {
        $map = $post_type && acecrawl_sitemap_stable_pages_supported( $post_type ) ? acecrawl_sitemap_stored_page_map( $post_type ) : null;
        if ( $map ) {
            static $page_lastmods = array();
            $page_map_key = get_current_blog_id() . '|' . $post_type;
            if ( ! isset( $page_lastmods[ $page_map_key ] ) ) {
                $page_lastmods[ $page_map_key ] = wp_list_pluck( acecrawl_sitemap_page_counts( $post_type, $map ), 'm' );
            }
            $m = $page_lastmods[ $page_map_key ][ $page - 1 ] ?? '';
            if ( $m && '0000-00-00 00:00:00' !== $m ) {
                $cache[ $key ] = get_date_from_gmt( $m, 'c' );
                return $cache[ $key ];
            }
        }
    }

    if ( $post_type ) {
        $lastmod = get_lastpostmodified( 'GMT', $post_type );
        if ( $lastmod ) {
            $cache[ $key ] = get_date_from_gmt( $lastmod, 'c' );
            acecrawl_sitemap_cache_set( $persistent_key, $cache[ $key ] );
            return $cache[ $key ];
        }
    }

    return $cache[ $key ];
}

function acecrawl_sitemap_get_max_pages_for_route( $provider, $subtype ) {
    static $cache = array();

    if ( 'news' === $provider ) {
        $ids = acecrawl_news_window_ids();
        if ( null !== $ids ) {
            return (int) ceil( count( $ids ) / acecrawl_sitemap_effective_post_max_urls() );
        }
    }

    $key = get_current_blog_id() . '|' . $provider . '|' . (string) $subtype;
    if ( isset( $cache[ $key ] ) ) {
        return $cache[ $key ];
    }

    if ( ! function_exists( 'wp_sitemaps_get_server' ) ) {
        $cache[ $key ] = 0;
        return 0;
    }

    $persistent_key = sprintf(
        'max_pages_v%d_%s_%s',
        acecrawl_sitemap_get_cache_version(),
        sanitize_key( (string) $provider ),
        sanitize_key( (string) $subtype )
    );
    $cached = acecrawl_sitemap_cache_get( $persistent_key );
    if ( is_numeric( $cached ) ) {
        $cache[ $key ] = (int) $cached;
        return $cache[ $key ];
    }

    $wp_sitemaps = wp_sitemaps_get_server();
    $provider_obj = $wp_sitemaps->registry->get_provider( $provider );
    if ( ! $provider_obj ) {
        $cache[ $key ] = 0;
        return 0;
    }

    $cache[ $key ] = (int) $provider_obj->get_max_num_pages( $subtype );
    acecrawl_sitemap_cache_set( $persistent_key, $cache[ $key ] );
    return $cache[ $key ];
}

function acecrawl_sitemap_build_custom_url( $provider, $subtype, $page ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_routes' ) ) {
        return '';
    }

    if ( 'users' === $provider && acecrawl_sitemap_is_enabled( 'enable_authors_provider' ) ) {
        $provider = 'authors';
    }

    if ( 'posts' === $provider && 'post' === $subtype && acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        $provider = 'news';
        $subtype  = '';
    }

    $lookup = acecrawl_sitemap_route_lookup();
    $key    = $provider . '|' . (string) $subtype;

    if ( isset( $lookup[ $key ] ) ) {
        $slug = trim( $lookup[ $key ], '/' );
        if ( '' !== $slug ) {
            $max_pages = acecrawl_sitemap_get_max_pages_for_route( $provider, $subtype );
            if ( 1 === (int) $page && $max_pages <= 1 ) {
                return home_url( '/' . $slug . '.xml' );
            }
            return home_url( '/' . $slug . '-' . (int) $page . '.xml' );
        }
    }

    return '';
}

function acecrawl_sitemap_index_mark_recent( $xsl_content ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_recent_marker' ) ) {
        return $xsl_content;
    }

    $pattern = '#<td class="loc"><a href="\\{sitemap:loc\\}"><xsl:value-of select="sitemap:loc" \\/></a></td>#';

    $replacement = <<<'XSL'
<td class="loc">
	<xsl:variable name="loc" select="sitemap:loc" />
	<xsl:variable name="is-page-one">
		<xsl:choose>
			<xsl:when test="substring( $loc, string-length( $loc ) - string-length( '-1.xml' ) + 1 ) = '-1.xml'">1</xsl:when>
			<xsl:when test="substring( $loc, string-length( $loc ) - string-length( '-1' ) + 1 ) = '-1'">1</xsl:when>
			<xsl:when test="substring( $loc, string-length( $loc ) - string-length( 'paged=1' ) + 1 ) = 'paged=1'">1</xsl:when>
			<xsl:otherwise>0</xsl:otherwise>
		</xsl:choose>
	</xsl:variable>
	<xsl:variable name="prefix">
		<xsl:choose>
			<xsl:when test="$is-page-one = 1 and contains( $loc, '-1.xml' )">
				<xsl:value-of select="substring( $loc, 1, string-length( $loc ) - string-length( '1.xml' ) )" />
			</xsl:when>
			<xsl:when test="$is-page-one = 1 and contains( $loc, '-1' )">
				<xsl:value-of select="substring( $loc, 1, string-length( $loc ) - string-length( '1' ) )" />
			</xsl:when>
			<xsl:when test="$is-page-one = 1 and contains( $loc, '&amp;paged=1' )">
				<xsl:value-of select="concat( substring-before( $loc, '&amp;paged=1' ), 'paged=' )" />
			</xsl:when>
			<xsl:when test="$is-page-one = 1 and contains( $loc, '?paged=1' )">
				<xsl:value-of select="concat( substring-before( $loc, '?paged=1' ), 'paged=' )" />
			</xsl:when>
		</xsl:choose>
	</xsl:variable>
	<xsl:variable name="page-count">
		<xsl:choose>
			<xsl:when test="$is-page-one = 1 and string-length( $prefix ) &gt; 0">
				<xsl:value-of select="count( /sitemap:sitemapindex/sitemap:sitemap[ starts-with( sitemap:loc, $prefix ) ] )" />
			</xsl:when>
			<xsl:otherwise>0</xsl:otherwise>
		</xsl:choose>
	</xsl:variable>
	<xsl:choose>
        <xsl:when test="$is-page-one = 1 and number( $page-count ) &gt;= 5">
			<strong><a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc" /></a></strong>
			<xsl:text> (most recent)</xsl:text>
		</xsl:when>
		<xsl:otherwise>
			<a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc" /></a>
		</xsl:otherwise>
	</xsl:choose>
</td>
XSL;

    $updated = preg_replace( $pattern, $replacement, $xsl_content, 1 );
    if ( is_string( $updated ) ) {
        return $updated;
    }

    return $xsl_content;
}
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_index_content', 'acecrawl_sitemap_index_mark_recent', 20 );

function acecrawl_sitemap_stylesheet_css( $css ) {
    if ( ! acecrawl_sitemap_is_enabled( 'enable_custom_header' ) ) {
        return $css;
    }

    $extra = '
					.sitemap-brand {
						display: flex;
						gap: 10px;
						align-items: center;
						flex-direction: column;
						text-align: center;
					}

					.sitemap-brand__logo img {
						max-height: 48px;
						width: auto;
					}

					.sitemap-brand__title {
						margin: 0;
						font-size: 22px;
                        color: var(--wp--preset--color--primary, #1BAA55);
					}

					.sitemap-brand__description {
						margin: 0;
						color: #666;
					}

					.sitemap-brand__index-link {
						color: #1e73be;
						text-decoration: none;
						font-weight: 600;
					}

					.sitemap-brand__index-link:hover {
						text-decoration: underline;
					}

					#sitemap__content .text {
						text-align: center;
					}
';

    return $css . $extra;
}
acecrawl_sitemap_add_stylesheet_filter( 'wp_sitemaps_stylesheet_css', 'acecrawl_sitemap_stylesheet_css' );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'ace-sitemap-powertools check', 'acecrawl_sitemap_cli_check' );
}

function acecrawl_sitemap_cli_check( $args, $assoc_args ) {
    if ( function_exists( 'wp_sitemaps_get_server' ) ) {
        wp_sitemaps_get_server();
    }

    if ( ! acecrawl_sitemap_is_enabled( 'enable_news_provider' ) ) {
        WP_CLI::error( 'News sitemap provider is disabled in settings.' );
    }

    $provider = acecrawl_sitemap_get_provider();
    if ( ! $provider ) {
        WP_CLI::error( 'Sitemaps provider is unavailable. Is WordPress sitemaps enabled?' );
    }

    $recent_days = isset( $assoc_args['recent-days'] ) ? (int) $assoc_args['recent-days'] : 30;
    $count       = isset( $assoc_args['count'] ) ? (int) $assoc_args['count'] : 5;
    $post_type   = isset( $assoc_args['post-type'] ) ? sanitize_key( $assoc_args['post-type'] ) : 'post';
    if ( 'post' !== $post_type ) {
        WP_CLI::error( 'Only the native post type is exposed under the news sitemap.' );
    }

    $max      = (int) $provider->get_max_num_pages( $post_type );

    if ( $max < 1 ) {
        WP_CLI::error( 'No sitemap pages found for posts.' );
    }

    $first_url = acecrawl_sitemap_build_custom_url( 'news', '', 1 );
    $last_url  = acecrawl_sitemap_build_custom_url( 'news', '', $max );

    if ( ! $first_url || ! $last_url ) {
        $first_url = $provider->get_sitemap_url( '', 1 );
        $last_url  = $provider->get_sitemap_url( '', $max );
    }

    $first_url = apply_filters( 'acecrawl_sitemap_sanity_url', $first_url, 1, $max, $post_type );
    $last_url  = apply_filters( 'acecrawl_sitemap_sanity_url', $last_url, $max, $max, $post_type );

    $first_xml = acecrawl_sitemap_fetch_xml( $first_url );
    $last_xml  = acecrawl_sitemap_fetch_xml( $last_url );

    $first_lastmods = acecrawl_sitemap_extract_lastmods( $first_xml, $count );
    $last_lastmods  = acecrawl_sitemap_extract_lastmods( $last_xml, $count );

    if ( empty( $first_lastmods ) || empty( $last_lastmods ) ) {
        WP_CLI::error( 'Could not parse <lastmod> values from one or both sitemaps.' );
    }

    $first_timestamps = acecrawl_sitemap_to_timestamps( $first_lastmods );
    $last_timestamps  = acecrawl_sitemap_to_timestamps( $last_lastmods );

    if ( empty( $first_timestamps ) || empty( $last_timestamps ) ) {
        WP_CLI::error( 'Could not parse <lastmod> timestamps.' );
    }

    $now          = time();
    $recent_limit = $now - ( max( 1, $recent_days ) * DAY_IN_SECONDS );
    $recent_found = false;

    foreach ( $first_timestamps as $timestamp ) {
        if ( $timestamp >= $recent_limit ) {
            $recent_found = true;
            break;
        }
    }

    if ( ! $recent_found ) {
        WP_CLI::error( 'Page 1 <lastmod> values are not recent. Increase activity or adjust --recent-days.' );
    }

    $first_min = min( $first_timestamps );
    $last_max  = max( $last_timestamps );

    if ( $last_max >= $first_min ) {
        WP_CLI::error( 'Last page contains <lastmod> values that are not older than page 1.' );
    }

    WP_CLI::success( 'Sitemap sanity check passed.' );
    WP_CLI::log( 'Page 1 lastmod: ' . implode( ', ', $first_lastmods ) );
    WP_CLI::log( 'Page ' . $max . ' lastmod: ' . implode( ', ', $last_lastmods ) );
}

function acecrawl_sitemap_fetch_xml( $url ) {
    $response = wp_remote_get(
        $url,
        array(
            'timeout' => 10,
        )
    );

    if ( is_wp_error( $response ) ) {
        WP_CLI::error( 'Request failed for ' . $url . ': ' . $response->get_error_message() );
    }

    $code = (int) wp_remote_retrieve_response_code( $response );
    if ( $code < 200 || $code >= 300 ) {
        WP_CLI::error( 'Request failed for ' . $url . ' with HTTP status ' . $code . '.' );
    }

    return (string) wp_remote_retrieve_body( $response );
}

function acecrawl_sitemap_extract_lastmods( $xml, $limit ) {
    $limit = max( 1, (int) $limit );
    $mods  = array();

    if ( function_exists( 'simplexml_load_string' ) ) {
        $parsed = @simplexml_load_string( $xml );
        if ( $parsed && isset( $parsed->url ) ) {
            foreach ( $parsed->url as $url ) {
                if ( isset( $url->lastmod ) ) {
                    $mods[] = (string) $url->lastmod;
                }
                if ( count( $mods ) >= $limit ) {
                    break;
                }
            }
        }
    }

    if ( empty( $mods ) ) {
        if ( preg_match_all( '/<lastmod>([^<]+)<\/lastmod>/', $xml, $matches ) ) {
            $mods = array_slice( $matches[1], 0, $limit );
        }
    }

    return $mods;
}

function acecrawl_sitemap_to_timestamps( $lastmods ) {
    $timestamps = array();

    foreach ( $lastmods as $lastmod ) {
        $timestamp = strtotime( (string) $lastmod );
        if ( $timestamp ) {
            $timestamps[] = $timestamp;
        }
    }

    return $timestamps;
}
