<?php
/**
 * Ace SEO Schema Graph — single JSON-LD @graph builder and provider registry.
 *
 * Every schema node on a page flows through here: the page-type nodes built by
 * AceCrawlFrontend, the built-in providers registered by AceCrawlSchema (LocalBusiness,
 * Product, FAQ), and any nodes registered by other plugins via
 * acecrawl_register_schema_provider() or the acecrawl_schema_graph filter.
 *
 * Nodes are de-duplicated by @id and stripped of per-node @context; the printer
 * emits one <script type="application/ld+json"> with a single @context + @graph.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AceCrawlSchemaGraph {

    /** Object cache group for rendered JSON-LD payloads. */
    const CACHE_GROUP = 'acecrawl_schema';

    /** Option holding the cache generation, bumped when site-wide output changes. */
    const CACHE_VERSION_OPTION = 'acecrawl_schema_cache_version';

    /** Stored payload format. Bump when the shape of a cached entry changes. */
    const CACHE_FORMAT = 1;

    /** @var array<string, callable> Registered providers, keyed by id. */
    private static $providers = [];

    /** @var bool True when this request already dropped the whole generation. */
    private static $invalidated_all = false;

    /** @var bool True once the invalidation hooks are registered. */
    private static $hooks_registered = false;

    /** @var string[] Options whose change can alter output on several URLs. */
    private static $invalidating_options = [
        'acecrawl_options',
        'blogname',
        'blogdescription',
        'show_on_front',
        'page_on_front',
        'page_for_posts',
        'permalink_structure',
        'site_icon',
    ];

    /**
     * Register a schema provider. Call on or before wp_head (init is ideal).
     *
     * The callback receives (array $context) and returns one node (associative
     * array with @type), a list of nodes, or null/[] to add nothing.
     *
     * @param string   $id       Unique provider id, e.g. 'my-plugin/event'.
     * @param callable $callback Node builder.
     */
    public static function register_provider($id, callable $callback) {
        self::$providers[$id] = $callback;
    }

    /**
     * Remove a registered provider (e.g. to replace a built-in).
     */
    public static function unregister_provider($id) {
        unset(self::$providers[$id]);
    }

    /**
     * Build the final graph: run providers, apply the public filter, de-dupe.
     *
     * @param array $nodes   Nodes already built for this page.
     * @param array $context Page context: queried_object, is_front_page, etc.
     * @return array Final list of nodes.
     */
    public static function build(array $nodes, array $context = []) {
        foreach (self::$providers as $id => $callback) {
            $result = call_user_func($callback, $context);
            if (empty($result)) {
                continue;
            }
            // A single node (has @type) or a list of nodes.
            if (isset($result['@type'])) {
                $result = [$result];
            }
            foreach ($result as $node) {
                if (is_array($node) && !empty($node['@type'])) {
                    $nodes[] = $node;
                }
            }
        }

        /**
         * Filter the complete schema graph for the current page.
         *
         * @param array $nodes   List of schema.org nodes (no @context on nodes).
         * @param array $context Page context array.
         */
        $nodes = apply_filters('acecrawl_schema_graph', $nodes, $context);

        return self::normalize($nodes);
    }

    /**
     * Strip per-node @context and de-duplicate nodes by @id (first one wins;
     * later duplicates are merged into it so providers can enrich core nodes).
     */
    private static function normalize(array $nodes) {
        $by_id = [];
        $output = [];

        foreach ($nodes as $node) {
            if (!is_array($node) || empty($node['@type'])) {
                continue;
            }
            unset($node['@context']);

            $id = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : null;
            if ($id !== null && isset($by_id[$id])) {
                // Merge extra properties into the existing node without
                // overwriting anything it already declares.
                $output[$by_id[$id]] += $node;
                continue;
            }

            if ($id !== null) {
                $by_id[$id] = count($output);
            }
            $output[] = $node;
        }

        return array_values($output);
    }

    /**
     * Print the graph as a single JSON-LD script tag.
     */
    public static function render(array $graph) {
        $json = self::encode($graph);
        if ('' === $json) {
            return;
        }

        self::print_json_string($json);
    }

    /**
     * Whether the current request may reuse a shared cached payload.
     *
     * Logged-in users, 404s and search pages are skipped because their markup can
     * differ per visitor or is never linked. A query string is skipped because it
     * changes the WebPage @id without changing the page, so the same content would
     * fill the cache under every tracking or search URL.
     *
     * @param string $url Current request URL.
     * @return bool
     */
    public static function is_cacheable_request($url) {
        if (is_user_logged_in() || is_404() || is_search()) {
            return false;
        }

        if (false !== strpos((string) $url, '?')) {
            return false;
        }

        /**
         * Whether to cache the rendered schema graph.
         *
         * Defaults to true when a persistent object cache is in use. Returning true
         * without one keeps the payload for the rest of the request only.
         *
         * @param bool $enabled Cache enablement.
         */
        return (bool) apply_filters('acecrawl_schema_cache_enabled', wp_using_ext_object_cache());
    }

    /**
     * Object cache key for one URL. The generation and plugin version make old
     * entries unreachable after an invalidation or an update, so nothing has to
     * walk the cache group to drop it.
     *
     * @param string $url Request URL.
     * @return string
     */
    public static function cache_key($url) {
        $key = implode('|', [
            self::CACHE_FORMAT,
            (int) get_current_blog_id(),
            self::cache_generation(),
            defined('ACECRAWL_VERSION') ? ACECRAWL_VERSION : '0',
            untrailingslashit((string) $url),
        ]);

        return 'json_' . md5($key);
    }

    /**
     * Current cache generation.
     *
     * @return int
     */
    public static function cache_generation() {
        return max(1, (int) get_option(self::CACHE_VERSION_OPTION, 1));
    }

    /**
     * Read a cached payload.
     *
     * @param string $url Request URL.
     * @return string JSON, or an empty string on a miss.
     */
    public static function get_cached_json($url) {
        $found = false;
        $cached = wp_cache_get(self::cache_key($url), self::CACHE_GROUP, false, $found);

        if (!$found || !is_string($cached) || '' === $cached) {
            return '';
        }

        return $cached;
    }

    /**
     * Store a payload for one URL.
     *
     * @param string $url  Request URL.
     * @param string $json Encoded graph.
     * @return bool
     */
    public static function set_cached_json($url, $json) {
        if (!is_string($json) || '' === $json) {
            return false;
        }

        /**
         * How long a cached schema payload lives, in seconds.
         *
         * Return 0 to keep it until the next invalidation instead of expiring it.
         *
         * @param int $ttl Time to live. Default 12 hours.
         */
        $ttl = max(0, (int) apply_filters('acecrawl_schema_cache_ttl', 12 * HOUR_IN_SECONDS));

        return (bool) wp_cache_set(self::cache_key($url), $json, self::CACHE_GROUP, $ttl);
    }

    /**
     * Encode the graph, or return a string that prints from the cache. Used on a
     * cache miss so the payload is encoded once even when the write fails.
     *
     * @param array  $graph Built graph.
     * @param string $url   Request URL.
     * @return bool True when the graph was printed from a fresh cache write.
     */
    public static function render_cached(array $graph, $url) {
        $json = self::encode($graph);
        if ('' === $json) {
            return false;
        }

        self::set_cached_json($url, $json);
        self::print_json_string($json);

        return true;
    }

    /**
     * Wrap and encode a graph. JSON_HEX_TAG and JSON_HEX_AMP encode every <, > and &,
     * so no value can close the script element whatever its case.
     *
     * @param array $graph Built graph.
     * @return string JSON, or an empty string on failure.
     */
    public static function encode(array $graph) {
        if (empty($graph)) {
            return '';
        }

        $output = [
            '@context' => 'https://schema.org',
            '@graph'   => $graph,
        ];

        $json = wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

        return is_string($json) ? $json : '';
    }

    /**
     * Print already encoded JSON-LD.
     *
     * @param string $json Encoded graph.
     */
    public static function print_json_string($json) {
        if (!is_string($json) || '' === $json) {
            return;
        }

        wp_print_inline_script_tag($json, array('type' => 'application/ld+json'));
    }

    /**
     * Print data as a JSON-LD script tag. JSON_HEX_TAG and JSON_HEX_AMP encode every <, > and &,
     * so no value can close the script element whatever its case, and WordPress prints the tag.
     *
     * @param array $data Schema data.
     */
    public static function print_json_ld(array $data) {
        $json = wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        if (false === $json) {
            return;
        }
        wp_print_inline_script_tag($json, array('type' => 'application/ld+json'));
    }

    /**
     * Drop one cached URL, or every payload when no URL is given.
     *
     * @param string $url Optional request URL.
     * @return bool
     */
    public static function invalidate($url = '') {
        if ('' !== $url) {
            return (bool) wp_cache_delete(self::cache_key($url), self::CACHE_GROUP);
        }

        if (self::$invalidated_all) {
            return true;
        }
        self::$invalidated_all = true;

        return (bool) update_option(self::CACHE_VERSION_OPTION, self::cache_generation() + 1, true);
    }

    /**
     * Drop every payload. Registered on the hooks that can change output on any URL.
     *
     * @return bool
     */
    public static function invalidate_all() {
        return self::invalidate();
    }

    /**
     * Drop the cache for a saved post.
     *
     * @param int          $post_id Post ID.
     * @param WP_Post|null $post    Post object when available.
     * @param bool         $update  Whether this is an update.
     */
    public static function invalidate_post($post_id, $post = null, $update = false) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $post_type = $post instanceof WP_Post ? $post->post_type : get_post_type($post_id);

        // An attachment edit cannot change public schema; the post that uses it
        // saves its own thumbnail ID and clears the cache on its own hook.
        if ('attachment' === $post_type) {
            return;
        }

        $permalink = get_permalink($post_id);
        if (is_string($permalink) && '' !== $permalink) {
            self::invalidate($permalink);
        }

        $status = $post instanceof WP_Post ? $post->post_status : get_post_status($post_id);

        // A published post shows up in archive lists and in its children's
        // breadcrumbs, so the whole generation has to move.
        if ('publish' === $status && is_post_type_viewable($post_type)) {
            self::invalidate();
        }
    }

    /**
     * Drop the cache when a post enters or leaves the published set.
     *
     * @param string  $new_status New status.
     * @param string  $old_status Old status.
     * @param WP_Post $post       Post object.
     */
    public static function invalidate_status_change($new_status, $old_status, $post = null) {
        if (('publish' === $new_status) === ('publish' === $old_status)) {
            return;
        }

        self::invalidate();
    }

    /**
     * Drop the cache when a term changes. Term names and hierarchy feed the
     * breadcrumb trail and the term archive nodes.
     */
    public static function invalidate_term() {
        self::invalidate();
    }

    /**
     * Drop the cache when term meta changes (title, description, social image).
     */
    public static function invalidate_term_meta() {
        self::invalidate();
    }

    /**
     * Drop the cache when a user profile changes. The author name and URL are
     * copied into Article and ProfilePage nodes.
     */
    public static function invalidate_author() {
        self::invalidate();
    }

    /**
     * Register invalidation hooks. The graph file loads on every request, so these
     * fire on admin saves too. The old frontend-only hook never did.
     */
    public static function init_cache_invalidation() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;

        add_action('save_post', [__CLASS__, 'invalidate_post'], 10, 3);
        add_action('transition_post_status', [__CLASS__, 'invalidate_status_change'], 10, 3);
        add_action('created_term', [__CLASS__, 'invalidate_term']);
        add_action('edited_term', [__CLASS__, 'invalidate_term']);
        add_action('delete_term', [__CLASS__, 'invalidate_term']);
        add_action('added_term_meta', [__CLASS__, 'invalidate_term_meta']);
        add_action('updated_term_meta', [__CLASS__, 'invalidate_term_meta']);
        add_action('deleted_term_meta', [__CLASS__, 'invalidate_term_meta']);
        add_action('profile_update', [__CLASS__, 'invalidate_author']);
        add_action('activated_plugin', [__CLASS__, 'invalidate_all']);
        add_action('deactivated_plugin', [__CLASS__, 'invalidate_all']);
        add_action('switch_theme', [__CLASS__, 'invalidate_all']);

        foreach (self::$invalidating_options as $option) {
            add_action('update_option_' . $option, [__CLASS__, 'invalidate_all']);
        }
    }
}

if (!function_exists('acecrawl_register_schema_provider')) {
    /**
     * Public helper for other plugins to inject schema.org nodes into the
     * Ace SEO graph. See docs/schema-api.md in the plugin for examples.
     *
     * @param string   $id       Unique provider id, e.g. 'my-plugin/event'.
     * @param callable $callback function( array $context ): array|null
     */
    function acecrawl_register_schema_provider($id, callable $callback) {
        AceCrawlSchemaGraph::register_provider($id, $callback);
    }
}

// Loaded on every request, before the frontend-only classes, so cache
// invalidation also runs on admin, REST and CLI saves.
AceCrawlSchemaGraph::init_cache_invalidation();
