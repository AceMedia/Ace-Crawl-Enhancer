<?php
/** Term canonical, social output and sitemap visibility after a Yoast migration; disposable WP only. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES') throw new RuntimeException('Disposable local fixture required');
wp_set_current_user(1);
$instance = AceCrawlEnhancer::get_instance();
$terms = array();
$posts = array();
$yoast_before = get_option('wpseo_taxonomy_meta', null);
$capture = static function ($callback) { ob_start(); $callback(); return ob_get_clean(); };
$attribute = static function ($html, $pattern) { return preg_match($pattern, $html, $match) ? html_entity_decode($match[1], ENT_QUOTES) : ''; };
$make_term = static function ($name) use (&$terms, &$posts) {
    $term = wp_insert_term($name, 'category');
    if (is_wp_error($term)) throw new RuntimeException('Cannot create fixture term');
    $post = wp_insert_post(array('post_title' => 'Post in ' . $name, 'post_content' => 'Body.', 'post_status' => 'publish'));
    wp_set_post_categories($post, array((int) $term['term_id']));
    $terms[] = (int) $term['term_id'];
    $posts[] = $post;
    return (int) $term['term_id'];
};
$query_term = static function ($term_id) {
    $GLOBALS['wp_query'] = new WP_Query(array('cat' => $term_id));
};
$assert = static function ($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
};

try {
    $stored_id    = $make_term('Fixture stored canonical ' . wp_generate_uuid4());
    $hidden_id    = $make_term('Fixture noindex canonical ' . wp_generate_uuid4());
    $yoast_id     = $make_term('Fixture Yoast canonical ' . wp_generate_uuid4());
    $social_id    = $make_term('Fixture Yoast social ' . wp_generate_uuid4());
    $default_id   = $make_term('Fixture defaults ' . wp_generate_uuid4());
    $existing_id  = $make_term('Fixture existing Ace ' . wp_generate_uuid4());
    $import_id    = $make_term('Fixture Yoast import ' . wp_generate_uuid4());
    $sitemap_hide = $make_term('Fixture Yoast sitemap noindex ' . wp_generate_uuid4());

    update_term_meta($stored_id, ACECRAWL_META_PREFIX . 'canonical', 'https://example.org/chosen-term/');
    update_term_meta($hidden_id, ACECRAWL_META_PREFIX . 'canonical', 'https://example.org/hidden-term/');
    update_term_meta($hidden_id, ACECRAWL_META_PREFIX . 'noindex', 'noindex');
    update_term_meta($existing_id, ACECRAWL_META_PREFIX . 'title', 'Ace title kept');

    // Written before the first read: get_taxonomy_meta caches the option per request.
    $yoast = is_array($yoast_before) ? $yoast_before : array();
    $yoast['category'][$yoast_id]     = array('wpseo_canonical' => 'https://example.org/yoast-chosen/');
    $yoast['category'][$social_id]    = array('wpseo_opengraph-title' => 'Yoast social title', 'wpseo_twitter-title' => 'Yoast twitter title');
    $yoast['category'][$existing_id]  = array('wpseo_title' => 'Yoast title that must not win');
    $yoast['category'][$import_id]    = array('wpseo_title' => 'Yoast imported title');
    $yoast['category'][$sitemap_hide] = array('wpseo_noindex' => 'noindex');
    update_option('wpseo_taxonomy_meta', $yoast);

    $query_term($stored_id);
    $canonical = $attribute($capture(array($instance, 'output_canonical')), '/rel="canonical" href="([^"]*)"/');
    $assert('https://example.org/chosen-term/' === $canonical, 'Stored canonical not printed: ' . $canonical);
    echo 'PASS stored canonical' . PHP_EOL;

    $query_term($hidden_id);
    $canonical = $attribute($capture(array($instance, 'output_canonical')), '/rel="canonical" href="([^"]*)"/');
    $self      = get_term_link($hidden_id, 'category');
    $assert($self === $canonical, 'Noindex term should keep its own canonical, got ' . $canonical);
    $robots = $capture(array($instance, 'output_robots_meta'));
    $assert(false !== strpos($robots, 'noindex'), 'Noindex term lost its robots tag');
    echo 'PASS noindex term canonical' . PHP_EOL;

    $query_term($yoast_id);
    $canonical = $attribute($capture(array($instance, 'output_canonical')), '/rel="canonical" href="([^"]*)"/');
    $assert('https://example.org/yoast-chosen/' === $canonical, 'Yoast canonical not read: ' . $canonical);
    $assert('https://example.org/yoast-chosen/' === get_term_meta($yoast_id, ACECRAWL_META_PREFIX . 'canonical', true), 'Yoast canonical was not migrated on read');
    echo 'PASS Yoast canonical' . PHP_EOL;

    $query_term($social_id);
    $html = $capture(array($instance, 'output_opengraph_tags'));
    $assert('Yoast social title' === $attribute($html, '/property="og:title" content="([^"]*)"/'), 'Stored social title not printed');
    $html = $capture(array($instance, 'output_twitter_tags'));
    $assert('Yoast twitter title' === $attribute($html, '/name="twitter:title" content="([^"]*)"/'), 'Stored twitter title not printed');
    echo 'PASS stored social title' . PHP_EOL;

    $query_term($stored_id);
    update_term_meta($stored_id, ACECRAWL_META_PREFIX . 'opengraph_title', 'Term social title');
    $html = $capture(array($instance, 'output_opengraph_tags'));
    $assert('Term social title' === $attribute($html, '/property="og:title" content="([^"]*)"/'), 'Ace social title not printed');
    echo 'PASS Ace social title' . PHP_EOL;

    $query_term($default_id);
    $html = $capture(array($instance, 'output_opengraph_tags'));
    $generated = $attribute($html, '/property="og:title" content="([^"]*)"/');
    $assert('' !== $generated && false !== strpos($generated, 'Fixture defaults'), 'Generated archive title lost: ' . $generated);
    echo 'PASS generated social title' . PHP_EOL;

    $copied = AceCrawlEnhancer::migrate_yoast_taxonomy_data($existing_id, 'category');
    $assert(0 === $copied, 'Import overwrote an existing Ace value');
    $assert('Ace title kept' === get_term_meta($existing_id, ACECRAWL_META_PREFIX . 'title', true), 'Stored Ace title changed');
    echo 'PASS existing Ace value kept' . PHP_EOL;

    $assert(1 === AceCrawlEnhancer::migrate_yoast_taxonomy_data($import_id, 'category'), 'First import did not copy the Yoast title');
    $assert(0 === AceCrawlEnhancer::migrate_yoast_taxonomy_data($import_id, 'category'), 'Second import copied data again');
    $assert('Yoast imported title' === get_term_meta($import_id, ACECRAWL_META_PREFIX . 'title', true), 'Imported title not stored');
    echo 'PASS second import copies nothing' . PHP_EOL;

    $provider = new WP_Sitemaps_Taxonomies();
    $urls     = wp_list_pluck($provider->get_url_list(1, 'category'), 'loc');
    $members  = static function ($term_id) use ($urls) {
        $link = untrailingslashit((string) get_term_link($term_id, 'category'));
        foreach ($urls as $url) {
            if (untrailingslashit($url) === $link) return true;
        }
        return false;
    };
    $assert(false === $members($hidden_id), 'Ace noindex term listed in the categories sitemap');
    $assert(false === $members($sitemap_hide), 'Yoast noindex term listed in the categories sitemap');
    $assert(true === $members($default_id), 'Indexable category missing from the categories sitemap');
    echo 'PASS categories sitemap visibility' . PHP_EOL;
} finally {
    foreach ($posts as $post_id) wp_delete_post($post_id, true);
    foreach ($terms as $term_id) wp_delete_term($term_id, 'category');
    if (null === $yoast_before) delete_option('wpseo_taxonomy_meta');
    else update_option('wpseo_taxonomy_meta', $yoast_before);
    $GLOBALS['wp_query'] = new WP_Query();
    wp_reset_postdata();
}
