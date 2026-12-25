<?php
if (!defined('ABSPATH')) { exit; }

// acecrawl-source-only:start
// Source installs from before the acecrawl prefix keep their old names working. The release build leaves this out.
// A site marked converted by `wp acecrawl convert-names` skips the layer; the command itself stays available.
if ( file_exists( ACECRAWL_PATH . 'compat/legacy-names.php' ) ) {
    require_once ACECRAWL_PATH . 'compat/legacy-names.php';
    AceCrawlLegacyNames::start();
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        require_once ACECRAWL_PATH . 'compat/convert-names-command.php';
    }
}
// acecrawl-source-only:end
// acecrawl-source-only:start
if ( function_exists( 'acecrawl_recovery_load_runtime' ) ) {
    acecrawl_recovery_load_runtime();
}
// acecrawl-source-only:end
require_once ACECRAWL_PATH . 'includes/acecrawl-noindex-safety.php';
require_once ACECRAWL_PATH . 'includes/class-ace-seo-assets.php';
require_once ACECRAWL_PATH . 'includes/class-ace-seo-input.php';
require_once ACECRAWL_PATH . 'includes/class-ace-seo-abilities.php';
AceCrawlAbilities::init();
require_once ACECRAWL_PATH . 'includes/shared-ai/bootstrap.php';
require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-ai-connection-savebar.php';
AceCrawlAiConnectionSavebar::register();
require_once ACECRAWL_PATH . 'includes/ace-seo-discourage.php';
require_once ACECRAWL_PATH . 'includes/ace-sitemap-powertools.php';
require_once ACECRAWL_PATH . 'includes/ace-sitemap-generations.php';

define('ACECRAWL_FORM_PREFIX', 'yoast_wpseo_'); // Keep form prefix for compatibility with existing templates

/**
 * A term or archive name as titles and breadcrumbs show it. With "Capitalise names" on (Settings >
 * General), a name stored in lower case ("guides", "bet builder tips") starts with a capital, so a title
 * or crumb reads as a heading; the stored name is untouched.
 */
function acecrawl_display_name($name) {
    $name = (string) $name;
    $options = get_option('acecrawl_options', []);
    if ('' === $name || empty($options['general']['capitalise_names'])) {
        return $name;
    }
    return function_exists('mb_strtoupper')
        ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1)
        : ucfirst($name);
}

/**
 * Main plugin class
 */
class AceCrawlEnhancer {
    
    /**
     * Public metadata must never depend on a visitor's password or capabilities.
     * Otherwise a cache or crawler can retain content from a restricted post.
     */
    public static function current_request_has_public_metadata() {
        if ( is_preview() ) {
            return false;
        }
        $post = get_queried_object();
        if ( $post instanceof WP_Post ) {
            return '' === (string) $post->post_password && is_post_publicly_viewable( $post );
        }
        return ! is_singular();
    }

    /**
     * Single instance of the plugin
     */
    private static $instance = null;
    
    /**
     * Meta fields definition - compatible with Yoast structure
     */
    public static $meta_fields = [
        'general' => [
            'focuskw' => [
                'type' => 'text',
                'title' => 'Focus Keyword',
                'description' => 'The main keyword you want this content to rank for',
                'default_value' => '',
            ],
            'title' => [
                'type' => 'text',
                'title' => 'SEO Title',
                'description' => 'The title that appears in search engines',
                'default_value' => '',
                'maxlength' => 60,
            ],
            'metadesc' => [
                'type' => 'textarea',
                'title' => 'Meta Description',
                'description' => 'The description that appears in search engines',
                'default_value' => '',
                'maxlength' => 160,
                'rows' => 3,
            ],
            'linkdex' => [
                'type' => 'hidden',
                'default_value' => '0',
            ],
            'content_score' => [
                'type' => 'hidden',
                'default_value' => '0',
            ],
            'is_cornerstone' => [
                'type' => 'checkbox',
                'title' => 'Cornerstone Content',
                'description' => 'Mark this as cornerstone content',
                'default_value' => 'false',
            ],
        ],
        'advanced' => [
            'unavailable_after' => [
                'type' => 'text',
                'title' => 'Unavailable after',
                'description' => 'YYYY-MM-DD. From that day search engines drop the page from results (robots unavailable_after); it stays published. Time-boxed post types can get this automatically on publish (Ace SEO → Retention).',
                'default_value' => '',
            ],
            'redirect_to' => [
                'type' => 'text',
                'title' => 'Redirect to',
                'description' => 'A URL to send this post to with a 301 — a stronger page on the same subject — or the word "gone" to answer 410. Leave blank for neither.',
                'default_value' => '',
            ],
            'retention_timing' => [
                'type' => 'select',
                'title' => 'When this article matters',
                'description' => 'Tells the retention report which dates to judge it on. Evergreen: any period. Set dates: the event or season it covers (below). Automatic: a window around its publication anniversary, treated as an estimate.',
                'default_value' => '',
                'options' => [
                    '' => 'Automatic (anniversary estimate)',
                    'evergreen' => 'Evergreen — relevant all year',
                    'dates' => 'Set dates — the event or season below',
                ],
            ],
            'relevant_from' => [
                'type' => 'text',
                'title' => 'Relevant from',
                'description' => 'YYYY-MM-DD. First day of the event or season this article covers; used with "Set dates".',
                'default_value' => '',
            ],
            'relevant_to' => [
                'type' => 'text',
                'title' => 'Relevant to',
                'description' => 'YYYY-MM-DD. Last day of that event or season. Its traffic is only judged once the whole period has passed and been recorded.',
                'default_value' => '',
            ],
            'meta-robots-noindex' => [
                'type' => 'select',
                'title' => 'Search Engine Visibility',
                'description' => 'Allow search engines to show this content in search results?',
                'default_value' => '0',
                'options' => [
                    '0' => 'Default (Index)',
                    '2' => 'Yes (Index)',
                    '1' => 'No (No-index)',
                ],
            ],
            'meta-robots-nofollow' => [
                'type' => 'select',
                'title' => 'Follow Links',
                'description' => 'Should search engines follow links on this content?',
                'default_value' => '0',
                'options' => [
                    '0' => 'Yes (Follow)',
                    '1' => 'No (No-follow)',
                ],
            ],
            'meta-robots-adv' => [
                'type' => 'multiselect',
                'title' => 'Advanced Meta Robots',
                'description' => 'Advanced robots meta settings',
                'default_value' => '',
                'options' => [
                    'noimageindex' => 'No Image Index',
                    'noarchive' => 'No Archive',
                    'nosnippet' => 'No Snippet',
                ],
            ],
            'canonical' => [
                'type' => 'url',
                'title' => 'Canonical URL',
                'description' => 'The canonical URL for this content',
                'default_value' => '',
            ],
            'bctitle' => [
                'type' => 'text',
                'title' => 'Breadcrumbs Title',
                'description' => 'Title to use in breadcrumb navigation',
                'default_value' => '',
            ],
            'faq-schema' => [
                'type' => 'checkbox',
                'title' => 'FAQ Schema',
                'description' => 'Generate FAQPage structured data from question-style headings in this content',
                'default_value' => '0',
            ],
        ],
        'social' => [
            'opengraph-title' => [
                'type' => 'text',
                'title' => 'Facebook Title',
                'description' => 'Title for Facebook sharing',
                'default_value' => '',
                'maxlength' => 95,
            ],
            'opengraph-description' => [
                'type' => 'textarea',
                'title' => 'Facebook Description',
                'description' => 'Description for Facebook sharing',
                'default_value' => '',
                'maxlength' => 300,
                'rows' => 3,
            ],
            'opengraph-image' => [
                'type' => 'image',
                'title' => 'Facebook Image',
                'description' => 'Image for Facebook sharing',
                'default_value' => '',
            ],
            'twitter-title' => [
                'type' => 'text',
                'title' => 'Twitter Title',
                'description' => 'Title for Twitter sharing',
                'default_value' => '',
                'maxlength' => 70,
            ],
            'twitter-description' => [
                'type' => 'textarea',
                'title' => 'Twitter Description',
                'description' => 'Description for Twitter sharing',
                'default_value' => '',
                'maxlength' => 200,
                'rows' => 3,
            ],
            'twitter-image' => [
                'type' => 'image',
                'title' => 'Twitter Image',
                'description' => 'Image for Twitter sharing',
                'default_value' => '',
            ],
        ],
    ];
    
    /**
     * Get meta fields array
     */
    public static function get_meta_fields() {
        return self::$meta_fields;
    }
    
    /**
     * Get single instance
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Constructor
     */
    private function __construct() {
        $this->init_hooks();
    }
    
    /**
     * Initialize WordPress hooks
     */
    private function init_hooks() {
        add_action('init', [$this, 'init']);
        add_action('admin_init', [$this, 'maybe_upgrade']);

        // Conditional loading for better performance
        if (!is_admin()) {
            // Prevent Jetpack SEO from overriding titles (conflicts with ACE manual titles)
            add_filter('jetpack_seo_custom_titles', '__return_false', 1);

            // Frontend-only hooks
            add_action('wp_enqueue_scripts', [$this, 'frontend_scripts']);
            add_action('wp_head', [$this, 'output_head_tags']);
            
            // Skip REST API for logged-out users unless needed
            if (is_user_logged_in() || !apply_filters('acecrawl_skip_rest_api', false)) {
                add_action('rest_api_init', [$this, 'register_rest_routes']);
            }
            
            // Frontend SEO output (run late to override theme defaults)
            // Use a very late priority so we override themes that append site/tagline.
            add_filter('wp_title', [$this, 'filter_title'], 999);
            add_filter('document_title_parts', [$this, 'filter_document_title_parts'], 999);
            add_filter('document_title_separator', [$this, 'filter_document_title_separator'], 999);
            add_action('wp_head', [$this, 'output_meta_description'], 1);
            // We emit our own canonical (below) for every page type — drop WordPress core's
            // rel_canonical so singular pages don't get a second, duplicate <link rel="canonical">.
            remove_action('wp_head', 'rel_canonical');
            add_action('wp_head', [$this, 'output_canonical'], 2);
            add_action('template_redirect', [$this, 'send_robots_header'], 5);
            add_action('wp_head', [$this, 'output_robots_meta'], 3);
            // Straight after the title and ahead of the styles core prints at priority 8. Share
            // scrapers (LinkedIn) stop reading the head early, and this needs no page buffer.
            add_action('wp_head', [$this, 'output_opengraph_tags'], 4);
            add_action('wp_head', [$this, 'output_twitter_tags'], 5);
            // Share scrapers (LinkedIn) read the oEmbed title, which is the bare page name:
            // "Home" on a static front page. Give them the homepage SEO title instead.
            add_filter('oembed_response_data', [$this, 'filter_oembed_title'], 10, 2);
        } else {
            // Admin-only hooks
            add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);
            add_action('load-post.php', [$this, 'maybe_migrate_post_data']);
            add_action('load-post-new.php', [$this, 'maybe_migrate_post_data']);
            add_action('load-term.php', [$this, 'maybe_migrate_taxonomy_data']);
            
            // Add admin notices for migration status
            add_action('admin_notices', [$this, 'display_migration_notices']);
            
            // Admin columns (skip for frontend users)
            if (!apply_filters('acecrawl_skip_admin_columns', false)) {
                add_filter('manage_posts_columns', [$this, 'add_admin_columns']);
                add_filter('manage_pages_columns', [$this, 'add_admin_columns']);
                add_action('manage_posts_custom_column', [$this, 'populate_admin_columns'], 10, 2);
                add_action('manage_pages_custom_column', [$this, 'populate_admin_columns'], 10, 2);
            }
        }
        
        // Always needed
        add_action('init', [$this, 'register_meta_fields']);
        add_action('acecrawl_optimize_database', [$this, 'run_background_optimization']);
        
        // Homepage synchronization hook
        add_action('updated_post_meta', [$this, 'sync_homepage_meta'], 10, 4);
        add_action('updated_option', [$this, 'sync_homepage_settings_to_page'], 10, 3);
    }

    /**
     * One-time upgrade tasks when the plugin version changes (submodule bumps
     * don't re-run activation, so this is the only reliable upgrade path).
     */
    public function maybe_upgrade() {
        if (get_option('acecrawl_version') === ACECRAWL_VERSION) {
            return;
        }

        // Admin-only bookkeeping options shouldn't load on every front-end request.
        if (function_exists('wp_set_option_autoload_values')) {
            wp_set_option_autoload_values([
                'acecrawl_activation_date'                  => false,
                'acecrawl_db_optimized'                     => false,
                'acecrawl_db_optimization_results'          => false,
                'acecrawl_db_optimization_pending'          => false,
                'acecrawl_db_optimization_scheduled'        => false,
                'acecrawl_optimization_progress'            => false,
                'acecrawl_performance_monitoring'           => false,
                'acecrawl_sitemap_purge_notice'      => false,
                'acecrawl_sitemap_large_site_notice' => false,
                'acecrawl_sitemap_legacy_cache_purged' => false,
            ]);
        }

        update_option('acecrawl_version', ACECRAWL_VERSION, false);
    }

    /**
     * Initialize plugin
     */
    public function init() {
        // Translations load automatically from translate.wordpress.org (WordPress 4.6+).

        // Initialize components
        $this->init_admin();
        $this->init_frontend();

        // Register Gutenberg blocks
        $this->register_blocks();
    }
    
    /**
     * Initialize admin components
     */
    /** Load the Google integration handlers before REST route registration or scheduled work. */
    public function load_google_services() {
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-api-helper.php';
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-google-data.php';
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-search-console.php';
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-pagespeed.php';
        new AceCrawlGoogleData();
        new AceCrawlSearchConsole();
        new AceCrawlPageSpeed();
    }

    private function init_admin() {
        $load_google_services = is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI );

        // The Site Kit token bridge is a dependency-free helper. Load it on EVERY request (admin,
        // front-end, REST, WP-CLI and cron) so any code - not just the admin dashboard - can borrow
        // the site's connected Site Kit OAuth token to call Google APIs. It was previously admin-only,
        // so CLI/cron callers saw class_exists('AceCrawlSiteKit') === false.
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-sitekit.php';

        // Cron is not an admin request, so the orphan report cannot live behind
        // is_admin() — its scan would never run.
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-orphan-report.php';
        AceCrawlOrphanReport::init();

        // Same reason: the retention report builds itself on cron ticks.
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-retention-report.php';
        AceCrawlRetentionReport::init();
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-sheets-schedule.php';
        AceCrawlSheetsSchedule::init();
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-retention-actions.php';
        AceCrawlRetentionActions::init();
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-redirects.php';
        AceCrawlRedirects::init();
        // Timing rules suggested from the site's own assessment, recomputed after each check.
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-timing-suggestions.php';
        AceCrawl_Timing_Suggestions::init();
        // Traffic for exact dates (Analytics, Search Console, own tracking) for the evidence preview.
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-retention-evidence.php';
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-retention-dated-traffic.php';
        AceCrawl_Retention_Dated_Traffic::init();
        // Own view tracking for old posts (off by default): the beacon, its REST route and the rollup.
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-view-tracker.php';
        AceCrawlViewTracker::init();
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-aggregate-views.php';
        AceCrawlAggregateViews::init();
        // Retained posts on the front end (off by default): lighter render, continue reading.
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-retention-front.php';
        AceCrawlRetentionFront::init();
        // Readers panel in the block editor and its REST route (loaded on request in the panel).
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-retention-panel.php';
        AceCrawlRetentionPanel::init();
        // White hat status (off by default): assessed on cron after saves and event times.
        require_once ACECRAWL_PATH . 'includes/class-ace-seo-whitehat.php';
        AceCrawlWhiteHat::init();

        // The Search Console digest and the trending-topics list build on cron ticks too.
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-digest.php';
        AceCrawlDigest::init();
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-trending.php';
        AceCrawlTrending::init();
        require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-tracking.php';
        AceCrawlTracking::init();

        if (is_admin()) {
            require_once ACECRAWL_PATH . 'includes/admin/ace-seo-robots-file.php';
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-post-columns.php';
            AceCrawlPostColumns::init();
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-sheets.php';
            AceCrawlSheets::init();
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-admin.php';
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-metabox.php';
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-settings.php';
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-dashboard-cache.php';
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-ai-assistant.php';
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-dashboard.php';
        }

        
        // Always load database optimizer for performance
        require_once ACECRAWL_PATH . 'includes/database/class-database-optimizer.php';
        
        // Instantiate admin classes to register AJAX handlers and REST routes
        if ( is_admin() ) {
            new AceCrawl_Database_Optimizer();
        }

        if ( $load_google_services ) {
            $this->load_google_services();
        } else {
            // REST_REQUEST is defined after init. Load before the normal route callbacks run.
            add_action( 'rest_api_init', array( $this, 'load_google_services' ), 0 );
        }

        // WP-CLI: register the Search Console commands (Site Kit-gated at runtime).
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'AceCrawlSearchConsole' ) ) {
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-search-console-cli.php';
            AceCrawlSearchConsoleCli::register();
        }
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            AceCrawlRetentionReport::register_cli();
            AceCrawlWhiteHat::register_cli();
        }
    }
    
    /**
     * Initialize frontend components
     */
    private function init_frontend() {
        require_once ACECRAWL_PATH . 'includes/frontend/class-ace-seo-breadcrumbs.php';
        AceCrawl_Breadcrumbs::init();
        // Always available so other plugins can register schema providers
        // without guarding for the frontend context.
        require_once ACECRAWL_PATH . 'includes/frontend/class-ace-seo-schema-graph.php';

        if (!is_admin()) {
            // Load performance optimizer first for guests
            require_once ACECRAWL_PATH . 'includes/frontend/class-ace-seo-performance.php';

            // Load core frontend components
            require_once ACECRAWL_PATH . 'includes/frontend/class-ace-seo-frontend.php';
            require_once ACECRAWL_PATH . 'includes/frontend/class-ace-seo-schema.php';
            require_once ACECRAWL_PATH . 'includes/frontend/class-ace-seo-term-redirect.php';

            require_once ACECRAWL_PATH . 'includes/integrations/class-ace-seo-integrations.php';

            // Initialize core frontend services
            $performance = AceCrawl_Frontend_Performance::get_instance();
            $performance->init();
            ( new AceCrawl_Term_Redirect() )->init();
            new AceCrawlFrontend();
            new AceCrawlSchema();
            AceCrawlIntegrations::init();
        }
        
        // Load dashboard AJAX handler for admin
        if (is_admin()) {
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-dashboard-ajax.php';
            new AceCrawl_Dashboard_Ajax();
        }
        
        // Sitemap functionality removed - WordPress core sitemaps are used instead
    }

    /**
     * Register Gutenberg blocks
     */
    private function register_blocks() {
        if (!function_exists('register_block_type')) {
            return;
        }

        register_block_type(ACECRAWL_PATH, [
            'render_callback' => [$this, 'render_breadcrumbs_block'],
        ]);
        // acecrawl-source-only:start
        // Existing saved posts and templates contain this former block name. Keep it
        // available for rendering, but hide it from the inserter for new content.
        // The legacy namespace is required to match those saved block comments.
        if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'ace-seo/breadcrumbs' ) ) {
            $block_json = json_decode( (string) file_get_contents( ACECRAWL_PATH . 'block.json' ), true );
            register_block_type( 'ace-seo/breadcrumbs', [
                'attributes'      => (array) ( $block_json['attributes'] ?? [] ),
                'supports'        => array_merge( (array) ( $block_json['supports'] ?? [] ), [ 'inserter' => false ] ),
                'uses_context'    => (array) ( $block_json['usesContext'] ?? [] ),
                'render_callback' => [$this, 'render_breadcrumbs_block'],
            ] );
        }
        // acecrawl-source-only:end
    }

    /**
     * Render callback for the breadcrumbs block output.
     */
    public function render_breadcrumbs_block($attributes, $content, $block) {
        $defaults = [
            'textAlign' => '',
            'showHome' => true,
            'showCurrent' => true,
            'showLabel' => false,
            'labelText' => __('You are here:', 'ace-crawl-enhancer'),
            'separator' => '/',
            'ariaLabel' => __('Breadcrumbs', 'ace-crawl-enhancer'),
        ];

        $attributes = wp_parse_args((array) $attributes, $defaults);

        $context = [];

        if ($block instanceof WP_Block && !empty($block->context)) {
            $context = (array) $block->context;
        }

        $items = class_exists('AceCrawl_Breadcrumbs')
            ? AceCrawl_Breadcrumbs::get_items($context)
            : [];

        if (!$attributes['showHome'] && !empty($items)) {
            array_shift($items);
        }

        if (!$attributes['showCurrent'] && !empty($items)) {
            for ($i = count($items) - 1; $i >= 0; $i--) {
                if (!empty($items[$i]['is_current'])) {
                    array_splice($items, $i, 1);
                    break;
                }
            }
        }

        $separator = isset($attributes['separator']) ? $attributes['separator'] : '/';
        $separator = wp_strip_all_tags((string) $separator, true);
        $separator = trim($separator);
        if ($separator === '') {
            $separator = '/';
        }
        if (function_exists('mb_substr')) {
            $separator = mb_substr($separator, 0, 10);
        } else {
            $separator = substr($separator, 0, 10);
        }

        $label_text = isset($attributes['labelText']) ? $attributes['labelText'] : '';
        $label_text = wp_strip_all_tags((string) $label_text, true);

        $aria_label = isset($attributes['ariaLabel']) ? $attributes['ariaLabel'] : '';
        $aria_label = $aria_label !== '' ? sanitize_text_field($aria_label) : __('Breadcrumbs', 'ace-crawl-enhancer');

        if (empty($items)) {
            $placeholder_wrapper = [
                'class' => 'ace-seo-breadcrumbs ace-seo-breadcrumbs--placeholder',
                'aria-label' => $aria_label,
            ];

            $placeholder_content = '<span class="ace-seo-breadcrumbs__placeholder">'
                . esc_html__('Breadcrumbs will render here.', 'ace-crawl-enhancer')
                . '</span>';

            $nav_placeholder = '<nav ' . get_block_wrapper_attributes($placeholder_wrapper, $block) . '>' . $placeholder_content . '</nav>';

            return apply_filters('acecrawl_breadcrumbs_placeholder', $nav_placeholder, $attributes, $block);
        }

        $wrapper_classes = ['ace-seo-breadcrumbs'];
        $wrapper_styles = [];

        if (!empty($attributes['textAlign'])) {
            $text_align = in_array($attributes['textAlign'], ['left', 'center', 'right'], true)
                ? $attributes['textAlign']
                : '';

            if ($text_align) {
                $wrapper_classes[] = 'has-text-align-' . sanitize_html_class($text_align);
                $wrapper_styles[] = 'text-align:' . $text_align;
            }
        }

        $wrapper_attrs = [
            'class' => implode(' ', array_filter($wrapper_classes)),
            'aria-label' => $aria_label,
        ];

        if (!empty($wrapper_styles)) {
            $wrapper_attrs['style'] = implode(';', $wrapper_styles);
        }

        $nav_open = '<nav ' . get_block_wrapper_attributes($wrapper_attrs, $block) . '>';
        $nav_close = '</nav>';

        $markup = '';

        if (!empty($attributes['showLabel']) && $label_text !== '') {
            $markup .= '<span class="ace-seo-breadcrumbs__label">' . esc_html($label_text) . '</span>';
        }

        $markup .= '<ol class="ace-seo-breadcrumbs__list" itemscope itemtype="https://schema.org/BreadcrumbList">';

        foreach ($items as $index => $item) {
            $position = (int) $index + 1;
            $label    = isset($item['label']) ? wp_strip_all_tags((string) $item['label']) : '';
            $url      = isset($item['url']) ? $item['url'] : '';
            $current  = !empty($item['is_current']);

            $markup .= '<li class="ace-seo-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';

            if ($index > 0) {
                $markup .= '<span class="ace-seo-breadcrumbs__separator" aria-hidden="true">' . esc_html($separator) . '</span>';
            }

            if (!$current && !empty($url)) {
                $markup .= '<a class="ace-seo-breadcrumbs__link" href="' . esc_url($url) . '" itemprop="item">'
                    . '<span itemprop="name">' . esc_html($label) . '</span>'
                    . '</a>';
            } else {
                $markup .= '<span class="ace-seo-breadcrumbs__current" itemprop="name" aria-current="page">'
                    . esc_html($label)
                    . '</span>';
            }

            $markup .= '<meta itemprop="position" content="' . $position . '">';
            $markup .= '</li>';
        }

        $markup .= '</ol>';

        $full_markup = $nav_open . $markup . $nav_close;

        /**
         * Filter the final breadcrumbs markup for the block.
         *
         * @param string    $full_markup Breadcrumb HTML including the wrapper element.
         * @param array     $items       Breadcrumb items.
         * @param array     $attributes  Block attributes.
         * @param WP_Block  $block       Block instance.
         */
        return apply_filters('acecrawl_breadcrumbs_markup', $full_markup, $items, $attributes, $block);
    }
    

    
    /**
     * Register meta fields
     */
    public function register_meta_fields() {
        foreach (self::$meta_fields as $group => $fields) {
            foreach ($fields as $key => $field) {
                register_meta('post', ACECRAWL_META_PREFIX . $key, [
                    'type' => 'string',
                    'single' => true,
                    // Ensure Gutenberg REST can read/write these protected (underscore) keys
                    'show_in_rest' => [
                        'schema' => [
                            'type' => 'string',
                        ],
                    ],
                    'sanitize_callback' => [$this, 'sanitize_meta_value'],
                    // Explicit permission: users who can edit the post can edit its SEO meta
                    'auth_callback' => function($allowed, $meta_key, $post_id) {
                        // Allow reading/writing when the current user can edit the post
                        return current_user_can('edit_post', (int) $post_id);
                    },
                ]);
            }
        }
    }
    
    /**
     * Sanitize meta values
     */
    public function sanitize_meta_value($value, $meta_key, $object_type) {
        // Remove the prefix to get the field key
        $field_key = str_replace(ACECRAWL_META_PREFIX, '', $meta_key);
        
        // Find the field definition
        $field_def = null;
        foreach (self::$meta_fields as $group => $fields) {
            if (isset($fields[$field_key])) {
                $field_def = $fields[$field_key];
                break;
            }
        }
        
        if ('redirect_to' === $field_key) {
            // A URL or path keeps its percent-encoding; "gone" and a post ID stay plain text.
            return is_scalar($value) ? AceCrawlInput::pick_target(sanitize_text_field((string) $value), esc_url_raw(trim((string) $value), array('http', 'https'))) : '';
        }

        if (!$field_def) {
            return AceCrawlInput::restore_markers(sanitize_text_field(AceCrawlInput::keep_markers($value)));
        }

        // Every field is a single value, except that a multiselect may arrive as a list.
        if (!is_scalar($value) && !('multiselect' === $field_def['type'] && is_array($value))) {
            return '';
        }
        
        switch ($field_def['type']) {
            case 'textarea':
                // Titles and descriptions may hold markers such as %%category%%; see AceCrawlInput::keep_markers().
                return AceCrawlInput::restore_markers(sanitize_textarea_field(AceCrawlInput::keep_markers($value)));
            case 'url':
            case 'image':
                // An image field holds an address. sanitize_text_field() deletes percent-encoded
                // characters, which turns an address like wp-content%2Fuploads%2Fa.jpg into a 404.
                return esc_url_raw($value, array('http', 'https'));
            case 'select':
                // Only a listed choice; anything else goes back to the default. Empty stays empty.
                $value = sanitize_text_field($value);
                return '' === $value || isset($field_def['options'][$value]) ? $value : $field_def['default_value'];
            case 'email':
                return sanitize_email($value);
            case 'multiselect':
                // Only the listed choices, whether sent as a list or as comma-separated text.
                $chosen = is_array($value) ? array_filter($value, 'is_scalar') : explode(',', (string) $value);
                $chosen = array_map('sanitize_key', array_map('strval', $chosen));
                $known  = isset($field_def['options']) && is_array($field_def['options']) ? array_map('strval', array_keys($field_def['options'])) : array();
                return implode(',', array_values(array_intersect($known, $chosen)));
            default:
                return AceCrawlInput::restore_markers(sanitize_text_field(AceCrawlInput::keep_markers($value)));
        }
    }
    
    /**
     * Multibyte-safe string length helper
     * Counts user-perceived characters (grapheme clusters), so emojis count as 1
     */
    private function char_length($string) {
        $string = (string) $string;
        if (function_exists('grapheme_strlen')) {
            return grapheme_strlen($string);
        }
        // PCRE \X matches an extended grapheme cluster
        if (preg_match_all('/\X/u', $string, $m)) {
            return count($m[0]);
        }
        if (function_exists('mb_strlen')) {
            return mb_strlen($string, 'UTF-8');
        }
        if (function_exists('iconv_strlen')) {
            return iconv_strlen($string, 'UTF-8');
        }
        return strlen($string);
    }

    /**
     * Multibyte-safe substring by grapheme clusters
     */
    private function char_substr($string, $start, $length = null) {
        $string = (string) $string;
        if (function_exists('grapheme_substr')) {
            // grapheme_substr treats null length as to the end
            return grapheme_substr($string, (int)$start, $length === null ? null : (int)$length);
        }
        if (preg_match_all('/\X/u', $string, $m)) {
            $clusters = $m[0];
            $count = count($clusters);
            $s = (int)$start;
            if ($s < 0) { $s = max(0, $count + $s); }
            $l = $length === null ? $count - $s : (int)$length;
            if ($l < 0) { $l = 0; }
            return implode('', array_slice($clusters, $s, $l));
        }
        // Fallbacks
        if (function_exists('mb_substr')) {
            return mb_substr($string, (int)$start, $length === null ? null : (int)$length, 'UTF-8');
        }
        return substr($string, (int)$start, $length === null ? null : (int)$length);
    }

    /**
     * Trim string to max characters (grapheme-aware), optionally preserving word boundary
     */
    private function trim_to_length($string, $max, $suffix = '', $preserve_words = true) {
        $max = (int)$max;
        if ($max <= 0) { return ''; }
        if ($this->char_length($string) <= $max) { return $string; }
        $truncated = $this->char_substr($string, 0, $max);
        if ($preserve_words) {
            // Try not to cut mid-word; backtrack to last whitespace
            if (preg_match('/^(.+?)\s\S*$/u', $truncated, $m)) {
                $truncated = $m[1];
            }
        }
        return rtrim($truncated) . $suffix;
    }
    
    /**
     * Get meta value with fallback to default and Yoast migration
     * Optimized to use cached data on frontend for better performance
     */
    /**
     * Keys whose stored value may carry Yoast replacement variables.
     */
    private static $token_keys = array(
        'title', 'desc', 'opengraph-title', 'opengraph-description',
        'twitter-title', 'twitter-description',
        // Term meta is stored with underscores, post meta with hyphens.
        'opengraph_title', 'opengraph_description',
        'twitter_title', 'twitter_description',
    );

    /**
     * Expand Yoast-style %%variables%% left behind by migrated data.
     *
     * Yoast stored titles as templates and expanded them at render time. Values
     * migrated into this plugin keep that syntax, and without an expander the
     * raw "%%title%% %%page%%" ends up in the <title> tag. Handled on read so a
     * post's stored value is never rewritten and the editor keeps showing the
     * template it was given.
     *
     * @param string          $value  Stored value.
     * @param WP_Post|WP_Term $object Post or term the value belongs to.
     * @return string
     */
    /**
     * Run a stored value through the token expander when it makes sense to.
     *
     * Frontend only: the editor must keep showing the template that was saved,
     * or an author would unwittingly save the expanded text back over it.
     *
     * @param int    $object_id Post or term ID.
     * @param string $key       Meta key (without prefix).
     * @param mixed  $value     Stored value.
     * @param string $context   'post', or the taxonomy name for a term.
     * @return mixed
     */
    private static function maybe_expand($object_id, $key, $value, $context) {
        if (is_admin() || !is_string($value) || strpos($value, '%%') === false) {
            return $value;
        }

        if (!in_array($key, self::$token_keys, true)) {
            return $value;
        }

        $object = ('post' === $context)
            ? get_post($object_id)
            : get_term($object_id, $context);

        if (!$object || is_wp_error($object)) {
            return $value;
        }

        return self::expand_tokens($value, $object);
    }

    public static function expand_tokens($value, $object) {
        if (!is_string($value) || strpos($value, '%%') === false) {
            return $value;
        }

        $is_term = $object instanceof WP_Term;
        $paged   = max((int) get_query_var('paged'), (int) get_query_var('page'), 1);

        $replacements = array(
            '%%sitename%%'    => get_bloginfo('name'),
            '%%sitedesc%%'    => get_bloginfo('description'),
            '%%sep%%'         => apply_filters('acecrawl_title_separator', '-'),
            '%%currentyear%%' => date_i18n('Y'),
            '%%currentmonth%%'=> date_i18n('F'),
            '%%currentdate%%' => date_i18n(get_option('date_format')),
            /* translators: %d: current page number. */
            '%%page%%'        => $paged > 1 ? sprintf(__('Page %d', 'ace-crawl-enhancer'), $paged) : '',
            '%%pagenumber%%'  => (string) $paged,
            '%%search_term%%' => get_search_query(),
        );

        if ($is_term) {
            $replacements['%%title%%']            = $object->name;
            $replacements['%%term_title%%']       = $object->name;
            $replacements['%%term_description%%'] = wp_strip_all_tags($object->description);
            $replacements['%%category%%']         = $object->name;
        } elseif ($object instanceof WP_Post) {
            $categories = get_the_category($object->ID);
            $primary    = !empty($categories) ? $categories[0]->name : '';

            $replacements['%%title%%']            = $object->post_title;
            $replacements['%%excerpt%%']          = wp_strip_all_tags(get_the_excerpt($object));
            $replacements['%%excerpt_only%%']     = wp_strip_all_tags($object->post_excerpt);
            $replacements['%%date%%']             = get_the_date('', $object);
            $replacements['%%modified%%']         = get_the_modified_date('', $object);
            $replacements['%%author%%']           = get_the_author_meta('display_name', $object->post_author);
            $replacements['%%category%%']         = $primary;
            $replacements['%%primary_category%%'] = $primary;
            $replacements['%%post_type%%']        = $object->post_type;
        }

        /**
         * Filter the replacement map before it is applied.
         *
         * @param array           $replacements Token => value.
         * @param WP_Post|WP_Term $object       Object being rendered.
         */
        $replacements = apply_filters('acecrawl_token_replacements', $replacements, $object);

        $value = strtr($value, $replacements);

        // Drop anything unrecognised rather than printing it, then tidy the
        // gaps and dangling separators an emptied token leaves behind.
        $value = preg_replace('/%%[^%\s]+%%/', '', $value);
        $value = preg_replace('/\s{2,}/', ' ', $value);
        $value = trim($value);
        $value = trim($value, " \t-|–—·»«");

        return trim($value);
    }

    public static function get_meta_value($post_id, $key) {
        // Materialize supported legacy values before consulting the per-request SQL cache.
        if ('title' === $key) {
            $logical_value = get_post_meta($post_id, ACECRAWL_META_PREFIX . $key, true);
            if (!empty($logical_value)) { return self::maybe_expand($post_id, $key, $logical_value, 'post'); }
        } elseif (in_array($key, array('metadesc','canonical','opengraph-title','opengraph-description','opengraph-image','twitter-title','twitter-description','twitter-image'), true)) {
            $logical_value = get_post_meta($post_id, ACECRAWL_META_PREFIX . $key, true);
            if (is_string($logical_value) && !empty($logical_value)) { return self::maybe_expand($post_id, $key, $logical_value, 'post'); }
        }
        // On frontend, try to use cached data first for better performance
        if (!is_admin() && class_exists('AceCrawl_Frontend_Performance')) {
            $cached_value = AceCrawl_Frontend_Performance::get_meta($post_id, $key);
            if ($cached_value !== null) {
                return self::maybe_expand($post_id, $key, $cached_value, 'post');
            }
        }
        
        // First try to get plugin-specific meta
        $value = get_post_meta($post_id, ACECRAWL_META_PREFIX . $key, true);
        
        // If no plugin meta exists, check for Yoast data and migrate it
        if (empty($value)) {
            $yoast_value = get_post_meta($post_id, '_yoast_wpseo_' . $key, true);
            
            if (!empty($yoast_value)) {
                // Migrate Yoast data to plugin meta
                update_post_meta($post_id, ACECRAWL_META_PREFIX . $key, $yoast_value);
                $value = $yoast_value;
            }
        }
        
        // If still empty, try default value
        if (empty($value)) {
            // Find default value
            foreach (self::$meta_fields as $group => $fields) {
                if (isset($fields[$key]) && isset($fields[$key]['default_value'])) {
                    return $fields[$key]['default_value'];
                }
            }
            return '';
        }
        
        return self::maybe_expand($post_id, $key, $value, 'post');
    }
    
    /**
     * Migrate Yoast SEO data for a specific post
     */
    public static function migrate_yoast_data($post_id) {
        $migrated_count = 0;
        
        foreach (self::$meta_fields as $group => $fields) {
            foreach ($fields as $key => $field) {
                // Check if plugin meta already exists
                $plugin_value = get_post_meta($post_id, ACECRAWL_META_PREFIX . $key, true);
                
                if (empty($plugin_value)) {
                    // Check for Yoast data
                    $yoast_value = get_post_meta($post_id, '_yoast_wpseo_' . $key, true);
                    
                    if (!empty($yoast_value)) {
                        update_post_meta($post_id, ACECRAWL_META_PREFIX . $key, $yoast_value);
                        $migrated_count++;
                    }
                }
            }
        }
        
        // Handle special fields
        $cornerstone = get_post_meta($post_id, '_yoast_wpseo_is_cornerstone', true);
        if (!empty($cornerstone) && empty(get_post_meta($post_id, ACECRAWL_META_PREFIX . 'is_cornerstone', true))) {
            update_post_meta($post_id, ACECRAWL_META_PREFIX . 'is_cornerstone', $cornerstone);
            $migrated_count++;
        }
        
        return $migrated_count;
    }
    
    /**
     * Migrate Yoast SEO taxonomy data for a specific term
     */
    public static function migrate_yoast_taxonomy_data($term_id, $taxonomy) {
        $migrated_count = 0;
        $yoast_tax_meta = get_option('wpseo_taxonomy_meta', []);
        
        if (!isset($yoast_tax_meta[$taxonomy][$term_id])) {
            return 0;
        }
        
        $term_meta = $yoast_tax_meta[$taxonomy][$term_id];
        
        // Mapping of Yoast taxonomy fields to ACE fields
        $field_mapping = [
            'wpseo_title' => 'title',
            'wpseo_desc' => 'desc',
            'wpseo_canonical' => 'canonical',
            'wpseo_focuskw' => 'focuskw',
            'wpseo_noindex' => 'noindex',
            'wpseo_opengraph-title' => 'opengraph_title',
            'wpseo_opengraph-description' => 'opengraph_description',
            'wpseo_opengraph-image' => 'opengraph_image',
            'wpseo_twitter-title' => 'twitter_title',
            'wpseo_twitter-description' => 'twitter_description',
            'wpseo_twitter-image' => 'twitter_image',
            'wpseo_is_cornerstone' => 'is_cornerstone'
        ];
        
        foreach ($field_mapping as $yoast_key => $ace_key) {
            if (isset($term_meta[$yoast_key]) && !empty($term_meta[$yoast_key])) {
                // Check if ACE meta already exists
                $existing_value = get_term_meta($term_id, ACECRAWL_META_PREFIX . $ace_key, true);
                
                if (empty($existing_value)) {
                    update_term_meta($term_id, ACECRAWL_META_PREFIX . $ace_key, $term_meta[$yoast_key]);
                    $migrated_count++;
                }
            }
        }
        
        return $migrated_count;
    }
    
    /**
     * Get migration statistics
     */
    public static function get_migration_stats() {
        global $wpdb;
        
        // Count posts with Yoast data
        $yoast_posts = $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(DISTINCT post_id) 
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
            WHERE pm.meta_key LIKE %s
            AND p.post_status IN ('publish', 'draft', 'private', 'future')
        ", '_yoast_wpseo_%'));
        
        // Count posts with Ace SEO data
        $ace_posts = $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(DISTINCT post_id) 
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
            WHERE pm.meta_key LIKE %s
            AND p.post_status IN ('publish', 'draft', 'private', 'future')
        ", $wpdb->esc_like( ACECRAWL_META_PREFIX ) . '%'));
        
        // Count posts that need migration
        $pending_migration = $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(DISTINCT p.ID)
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            LEFT JOIN {$wpdb->postmeta} ace_check ON (p.ID = ace_check.post_id AND ace_check.meta_key = %s)
            WHERE pm.meta_key LIKE %s
            AND (ace_check.meta_value IS NULL OR ace_check.meta_value < %d)
            AND p.post_status IN ('publish', 'draft', 'private', 'future')
        ", ACECRAWL_META_PREFIX . 'migration_check', $wpdb->esc_like( '_yoast_wpseo_' ) . '%', time() - (7 * DAY_IN_SECONDS)));
        
        // Count taxonomies with Yoast data
        $yoast_tax_meta = get_option('wpseo_taxonomy_meta', []);
        $yoast_taxonomies = 0;
        $ace_taxonomies = 0;
        $pending_tax_migration = 0;
        
        foreach ($yoast_tax_meta as $taxonomy => $terms) {
            foreach ($terms as $term_id => $meta_data) {
                $yoast_taxonomies++;
                
                // Check if ACE meta exists for this term
                $ace_meta_exists = $wpdb->get_var($wpdb->prepare("
                    SELECT COUNT(*) 
                    FROM {$wpdb->termmeta} 
                    WHERE term_id = %d 
                    AND meta_key LIKE %s
                ", $term_id, $wpdb->esc_like( ACECRAWL_META_PREFIX ) . '%'));
                
                if ($ace_meta_exists > 0) {
                    $ace_taxonomies++;
                }
                
                // Check if migration is needed
                $migration_check = get_term_meta($term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', true);
                if (empty($migration_check) || (time() - $migration_check) > (7 * DAY_IN_SECONDS)) {
                    $pending_tax_migration++;
                }
            }
        }
        
        return [
            'yoast_posts' => intval($yoast_posts),
            'ace_posts' => intval($ace_posts),
            'pending_migration' => intval($pending_migration),
            'yoast_taxonomies' => intval($yoast_taxonomies),
            'ace_taxonomies' => intval($ace_taxonomies),
            'pending_tax_migration' => intval($pending_tax_migration)
        ];
    }
    
    /**
     * Bulk migrate all Yoast SEO taxonomy data
     */
    public static function bulk_migrate_yoast_taxonomy_data() {
        $yoast_tax_meta = get_option('wpseo_taxonomy_meta', []);
        $total_migrated = 0;
        
        foreach ($yoast_tax_meta as $taxonomy => $terms) {
            foreach ($terms as $term_id => $meta_data) {
                // Check if we've already migrated this term recently
                $migration_check = get_term_meta($term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', true);
                
                if (empty($migration_check) || (time() - $migration_check) > (7 * DAY_IN_SECONDS)) {
                    $migrated = self::migrate_yoast_taxonomy_data($term_id, $taxonomy);
                    $total_migrated += $migrated;
                    
                    // Mark as migrated
                    update_term_meta($term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', time());
                }
            }
        }
        
        return $total_migrated;
    }
    
    /**
     * Bulk migrate all Yoast SEO data (legacy method - kept for compatibility)
     */
    public static function bulk_migrate_yoast_data() {
        global $wpdb;
        
        // Get all posts that have Yoast meta and haven't been migrated recently
        $yoast_posts = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT p.ID
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            LEFT JOIN {$wpdb->postmeta} ace_check ON (p.ID = ace_check.post_id AND ace_check.meta_key = %s)
            WHERE pm.meta_key LIKE %s
            AND (ace_check.meta_value IS NULL OR ace_check.meta_value < %d)
            AND p.post_status IN ('publish', 'draft', 'private', 'future')
        ", ACECRAWL_META_PREFIX . 'migration_check', $wpdb->esc_like( '_yoast_wpseo_' ) . '%', time() - (7 * DAY_IN_SECONDS)));
        
        $total_migrated = 0;
        
        foreach ($yoast_posts as $post_id) {
            $migrated = self::migrate_yoast_data($post_id);
            $total_migrated += $migrated;
            
            // Mark as migrated
            update_post_meta($post_id, ACECRAWL_META_PREFIX . 'migration_check', time());
        }
        
        // Also migrate taxonomy data
        $taxonomy_migrated = self::bulk_migrate_yoast_taxonomy_data();
        $total_migrated += $taxonomy_migrated;
        
        return $total_migrated;
    }
    
    /**
     * Maybe migrate post data when loading post in admin
     */
    public function maybe_migrate_post_data() {
        global $post;
        
        if (!is_admin() || !$post || !$post->ID) {
            return;
        }
        
        // Check if we've already migrated this post recently (to avoid repeated migrations)
        $migration_check = get_post_meta($post->ID, ACECRAWL_META_PREFIX . 'migration_check', true);
        
        // If no migration check or it's been more than a day, check for migration
        if (empty($migration_check) || (time() - $migration_check) > DAY_IN_SECONDS) {
            $migrated = self::migrate_yoast_data($post->ID);
            
            // Mark this post as checked (whether or not anything was migrated)
            update_post_meta($post->ID, ACECRAWL_META_PREFIX . 'migration_check', time());
            
            if ($migrated > 0) {
                add_action('admin_notices', function() use ($migrated) {
                    echo '<div class="notice notice-info is-dismissible">';
                    echo '<p><strong>Ace SEO:</strong> Migrated ' . esc_html( $migrated ) . ' SEO fields from Yoast SEO for this post.</p>';
                    echo '</div>';
                });
            }
        }
    }
    
    /**
     * Maybe migrate taxonomy data when loading term in admin
     */
    public function maybe_migrate_taxonomy_data() {
        $screen = get_current_screen();
        if (!$screen || 'term' !== $screen->base || empty($screen->taxonomy)) {
            return;
        }

        // The term edit form passes the term itself, so no request input is read here.
        add_action($screen->taxonomy . '_pre_edit_form', [$this, 'migrate_taxonomy_data_for_term'], 10, 1);
    }

    /**
     * Copy a term's Yoast SEO fields across once a day, for a user who can edit that term.
     *
     * @param WP_Term $term Term being edited.
     */
    public function migrate_taxonomy_data_for_term($term) {
        if (!$term instanceof WP_Term || !current_user_can('edit_term', $term->term_id)) {
            return;
        }

        $term_id         = (int) $term->term_id;
        $migration_check = (int) get_term_meta($term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', true);
        if ($migration_check && (time() - $migration_check) <= DAY_IN_SECONDS) {
            return;
        }

        $migrated = self::migrate_yoast_taxonomy_data($term_id, $term->taxonomy);
        update_term_meta($term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', time());

        if ($migrated > 0) {
            printf(
                '<div class="notice notice-info is-dismissible"><p><strong>%1$s</strong> %2$s</p></div>',
                esc_html__('Ace SEO:', 'ace-crawl-enhancer'),
                esc_html(sprintf(
                    /* translators: 1: number of fields, 2: term name. */
                    __('Migrated %1$d SEO fields from Yoast SEO for %2$s.', 'ace-crawl-enhancer'),
                    (int) $migrated,
                    $term->name
                ))
            );
        }
    }
    
    /**
     * Frontend scripts
     */
    public function frontend_scripts() {
        // Frontend scripts if needed
    }
    
    /**
     * Enqueue admin scripts and styles
     */
    public function admin_scripts($hook) {
        // Only load on our plugin pages
        if (strpos($hook, 'acecrawl') === false) {
            return;
        }
        
        // Enqueue admin CSS
        wp_enqueue_style(
            'acecrawl-admin',
            ACECRAWL_URL . 'assets/css/admin.css',
            [],
            ACECRAWL_VERSION
        );
        
        // Tools UI is now integrated into the settings page.
    }
    
    /**
     * Register REST API routes
     */
    public function register_rest_routes() {
        register_rest_route(ACECRAWL_REST_NAMESPACE, '/analyze/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_analyze_content'],
            'permission_callback' => function( $request ) {
                return current_user_can( 'edit_post', absint( $request['id'] ) );
            },
        ]);
        
        register_rest_route(ACECRAWL_REST_NAMESPACE, '/preview/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_preview'],
            'permission_callback' => function( $request ) {
                return current_user_can( 'edit_post', absint( $request['id'] ) );
            },
        ]);

        register_rest_route(ACECRAWL_REST_NAMESPACE, '/performance/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_performance'],
            'permission_callback' => function( $request ) {
                return current_user_can( 'edit_post', absint( $request['id'] ) );
            },
        ]);
    }

    /**
     * REST: Get stored PageSpeed performance data for a post.
     * Returns the mobile subset of _acecrawl_pagespeed_report, matching
     * the shape expected by loadExistingPageSpeedData() in admin.js.
     */
    public function rest_get_performance($request) {
        $post_id = (int) $request['id'];
        $post = get_post($post_id);

        if (!$post) {
            return new WP_Error('invalid_post', 'Post not found', ['status' => 404]);
        }

        $report = get_post_meta($post_id, ACECRAWL_META_PREFIX . 'pagespeed_report', true);

        // Return {has_data: false} so JS success handler calls showNoDataMessage()
        // without triggering a red network error in DevTools.
        // A report saved by an older version may hold a failed test instead of scores.
        if (is_array($report)) {
            // The mobile result when that test succeeded, otherwise the desktop one.
            foreach (array('mobile', 'desktop') as $strategy) {
                if (is_array($report[$strategy] ?? null) && isset($report[$strategy]['performance_score'])) {
                    return rest_ensure_response($report[$strategy]);
                }
            }
        }

        return rest_ensure_response(['has_data' => false]);
    }
    
    /**
     * REST: Analyze content
     */
    public function rest_analyze_content($request) {
        $post_id = absint($request['id']);
        $post = get_post($post_id);
        
        if (!$post) {
            return new WP_Error('invalid_post', 'Post not found', ['status' => 404]);
        }
        
        return rest_ensure_response($this->analyse_post($post));
    }

    /**
     * The scores and recommendations for one post: what the REST route and the ability both return.
     *
     * @param int|WP_Post $post Post or post ID.
     * @return array|null Null when there is no such post.
     */
    public function analyse_post($post) {
        $post = get_post($post);
        if (!$post) {
            return null;
        }

        return [
            'seo_score' => $this->calculate_seo_score($post),
            'readability_score' => $this->calculate_readability_score($post),
            'recommendations' => $this->get_seo_recommendations($post),
        ];
    }
    
    /**
     * REST: Get preview
     */
    public function rest_get_preview($request) {
        $post_id = absint($request['id']);
        $post = get_post($post_id);
        
        if (!$post) {
            return new WP_Error('invalid_post', 'Post not found', ['status' => 404]);
        }
        
        $preview = [
            'title' => $this->get_seo_title($post),
            'description' => $this->get_meta_description($post),
            'url' => get_permalink($post),
        ];
        
        return rest_ensure_response($preview);
    }
    
    /**
     * Calculate SEO score
     */
    private function calculate_seo_score($post) {
        $score = 0;
        $total_checks = 0;
        
        // Check if focus keyword is set
        $focus_keyword = self::get_meta_value($post->ID, 'focuskw');
        if (!empty($focus_keyword)) {
            $score += 10;
            
            // Check keyword in title
            $title = $this->get_seo_title($post);
            if (stripos($title, $focus_keyword) !== false) {
                $score += 15;
            }
            
            // Check keyword in content
            if (stripos($post->post_content, $focus_keyword) !== false) {
                $score += 15;
            }
            
            // Check keyword in meta description
            $meta_desc = $this->get_meta_description($post);
            if (stripos($meta_desc, $focus_keyword) !== false) {
                $score += 10;
            }
        }
        $total_checks += 50;
        
        // Check meta description length
        $meta_desc = $this->get_meta_description($post);
        $meta_len = $this->char_length($meta_desc);
        if ($meta_len >= 120 && $meta_len <= 160) {
            $score += 15;
        }
        $total_checks += 15;
        
        // Check title length
        $title = $this->get_seo_title($post);
        $title_len = $this->char_length($title);
        if ($title_len >= 30 && $title_len <= 60) {
            $score += 15;
        }
        $total_checks += 15;
        
        // Check content length
        if (str_word_count($post->post_content) >= 300) {
            $score += 10;
        }
        $total_checks += 10;
        
        // Check images have alt text
        if (preg_match_all('/<img[^>]+>/i', $post->post_content, $matches)) {
            $images_with_alt = preg_match_all('/<img[^>]+alt=["\'][^"\']*["\'][^>]*>/i', $post->post_content);
            if ($images_with_alt === count($matches[0])) {
                $score += 10;
            }
        } else {
            $score += 10; // No images, so this check passes
        }
        $total_checks += 10;
        
        // Include PageSpeed performance data if available
        $performance_data = get_post_meta($post->ID, ACECRAWL_META_PREFIX . 'pagespeed_report', true);
        if (is_array($performance_data) && is_array($performance_data['mobile'] ?? null) && isset($performance_data['mobile']['performance_score'])) {
            $performance_score = $performance_data['mobile']['performance_score'];
            
            // Add performance score to SEO calculation (0-20 points based on performance)
            if ($performance_score >= 90) {
                $score += 20; // Excellent performance
            } elseif ($performance_score >= 70) {
                $score += 15; // Good performance
            } elseif ($performance_score >= 50) {
                $score += 10; // Average performance
            } elseif ($performance_score >= 30) {
                $score += 5; // Poor performance
            }
            // 0 points for very poor performance (< 30)
            
            $total_checks += 20;
        }
        
        return round(($score / $total_checks) * 100);
    }
    
    /**
     * Calculate readability score
     */
    private function calculate_readability_score($post) {
        // Simple readability check based on sentence and word length
        $content = wp_strip_all_tags($post->post_content);
        $sentences = preg_split('/[.!?]+/', $content, -1, PREG_SPLIT_NO_EMPTY);
        $words = str_word_count($content);
        
        if (count($sentences) === 0) {
            return 0;
        }
        
        $avg_words_per_sentence = $words / count($sentences);
        
        // Score based on average words per sentence (optimal: 15-20 words)
        if ($avg_words_per_sentence >= 15 && $avg_words_per_sentence <= 20) {
            return 85;
        } elseif ($avg_words_per_sentence >= 10 && $avg_words_per_sentence <= 25) {
            return 70;
        } else {
            return 50;
        }
    }
    
    /**
     * Get SEO recommendations
     */
    private function get_seo_recommendations($post) {
        $recommendations = [];
        $focus_keyword = self::get_meta_value($post->ID, 'focuskw');
        
        if (empty($focus_keyword)) {
            $recommendations[] = [
                'type' => 'warning',
                'text' => 'No focus keyword set. Add a focus keyword to improve SEO.',
            ];
        }
        
        $meta_desc = $this->get_meta_description($post);
        if (empty($meta_desc)) {
            $recommendations[] = [
                'type' => 'error',
                'text' => 'No meta description set. Add a meta description to improve search appearance.',
            ];
        } elseif ($this->char_length($meta_desc) < 120) {
            $recommendations[] = [
                'type' => 'warning',
                'text' => 'Meta description is too short. Aim for 120-160 characters.',
            ];
        } elseif ($this->char_length($meta_desc) > 160) {
            $recommendations[] = [
                'type' => 'warning',
                'text' => 'Meta description is too long. Keep it under 160 characters.',
            ];
        }
        
        $title = $this->get_seo_title($post);
        if ($this->char_length($title) > 60) {
            $recommendations[] = [
                'type' => 'warning',
                'text' => 'SEO title is too long. Keep it under 60 characters.',
            ];
        }
        
        if (str_word_count($post->post_content) < 300) {
            $recommendations[] = [
                'type' => 'warning',
                'text' => 'Content is quite short. Consider adding more content for better SEO.',
            ];
        }
        
        // PageSpeed performance recommendations
        $performance_data = get_post_meta($post->ID, ACECRAWL_META_PREFIX . 'pagespeed_report', true);
        if (is_array($performance_data) && is_array($performance_data['mobile'] ?? null) && isset($performance_data['mobile']['performance_score'])) {
            $mobile_score = $performance_data['mobile']['performance_score'];
            
            if ($mobile_score < 30) {
                $recommendations[] = [
                    'type' => 'error',
                    'text' => 'Page performance is very poor (Score: ' . $mobile_score . '%). This severely impacts SEO and user experience.',
                ];
            } elseif ($mobile_score < 50) {
                $recommendations[] = [
                    'type' => 'warning',
                    'text' => 'Page performance is poor (Score: ' . $mobile_score . '%). Consider optimizing images and reducing server response time.',
                ];
            } elseif ($mobile_score < 70) {
                $recommendations[] = [
                    'type' => 'warning',
                    'text' => 'Page performance could be improved (Score: ' . $mobile_score . '%). This affects SEO rankings.',
                ];
            } elseif ($mobile_score >= 90) {
                $recommendations[] = [
                    'type' => 'good',
                    'text' => 'Excellent page performance (Score: ' . $mobile_score . '%)! This positively impacts SEO.',
                ];
            }
            
            // Core Web Vitals specific recommendations
            $cwv = $performance_data['mobile']['core_web_vitals'] ?? array();
            
            if (isset($cwv['lcp']) && $cwv['lcp']['rating'] === 'poor') {
                $recommendations[] = [
                    'type' => 'warning',
                    'text' => 'Largest Contentful Paint (LCP) is poor: ' . $cwv['lcp']['displayValue'] . '. Optimize images and server response.',
                ];
            }
            
            if (isset($cwv['fid']) && $cwv['fid']['rating'] === 'poor') {
                $recommendations[] = [
                    'type' => 'warning',
                    'text' => 'First Input Delay (FID) is poor: ' . $cwv['fid']['displayValue'] . '. Reduce JavaScript execution time.',
                ];
            }
            
            if (isset($cwv['cls']) && $cwv['cls']['rating'] === 'poor') {
                $recommendations[] = [
                    'type' => 'warning',
                    'text' => 'Cumulative Layout Shift (CLS) is high: ' . $cwv['cls']['displayValue'] . '. Set dimensions for images and ads.',
                ];
            }
        }
        
        // AI-powered recommendations if available
        if ($this->is_ai_enabled()) {
            $ai_recommendations = $this->get_ai_recommendations($post);
            if (!is_wp_error($ai_recommendations)) {
                $recommendations = array_merge($recommendations, $ai_recommendations);
            }
        }
        
        return $recommendations;
    }
    
    /**
     * Check if AI features are enabled
     */
    private function is_ai_enabled() {
        $options = get_option('acecrawl_options', []);
        $ai_settings = $options['ai'] ?? [];
        
        return !empty($ai_settings['openai_api_key']) && 
               ($ai_settings['ai_content_analysis'] ?? 0);
    }
    
    /**
     * Get AI-powered recommendations
     */
    private function get_ai_recommendations($post) {
        if (!class_exists('AceCrawlApiHelper')) {
            return [];
        }
        
        $prompt = "Analyze this content for SEO improvements:\n\n";
        $prompt .= "Title: " . $post->post_title . "\n";
        $prompt .= "Content: " . wp_trim_words(wp_strip_all_tags($post->post_content), 200) . "\n\n";
        $prompt .= "Provide 3-5 specific, actionable SEO recommendations in this format:\n";
        $prompt .= "- [Recommendation text]\n";
        $prompt .= "Focus on: keyword optimization, content structure, readability, and technical SEO.";
        
        $response = AceCrawlApiHelper::make_openai_request($prompt);
        
        if (is_wp_error($response)) {
            return [];
        }
        
        // Parse AI response into recommendations array
        $lines = explode("\n", $response);
        $ai_recommendations = [];
        
        foreach ($lines as $line) {
            $line = trim($line);
            if (strpos($line, '- ') === 0) {
                $ai_recommendations[] = [
                    'type' => 'ai',
                    'text' => substr($line, 2), // Remove "- " prefix
                ];
            }
        }
        
        return $ai_recommendations;
    }
    
    /**
     * Get SEO title for post
     */
    private function get_seo_title($post) {
        // 1) ACE manual title
        $seo_title = self::get_meta_value($post->ID, 'title');
        if (!empty($seo_title)) {
            return apply_filters('acecrawl_singular_title', $seo_title, $post);
        }

        // 2) Yoast manual title (respect existing custom content)
        $yoast_title = get_post_meta($post->ID, '_yoast_wpseo_title', true);
        if (!empty($yoast_title)) {
            return apply_filters('acecrawl_singular_title', $yoast_title, $post);
        }
        
        // 3) Fallback to template
        return apply_filters('acecrawl_singular_title', $this->process_title_template($post), $post);
    }
    
    /**
     * Resolve a title/description template, treating an empty saved value as "use the default".
     *
     * A plain `$templates[$key] ?? $default` only falls back when the key is null/unset. The
     * settings screen can persist an *empty string* for a template (e.g. title_template_product
     * = ''), which `??` happily returns — blanking og:title/og:description, twitter:title/
     * description and the document title on products, categories, archives, search, author and
     * tag pages. Trimming and checking for '' here restores the intended default.
     */
    private function resolve_template($templates, $key, $default) {
        $template = isset($templates[$key]) && is_string($templates[$key]) ? trim($templates[$key]) : '';
        return '' !== $template ? $template : $default;
    }

    /**
     * Process title template for a post
     */
    private function process_title_template($post) {
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];

        $template_key = 'title_template_' . $post->post_type;
        $template = $this->resolve_template($templates, $template_key, '{title} {sep} {site_name}');

        return $this->replace_template_variables($template, $post);
    }
    
    /**
     * Process title template for special pages (archive, search, author)
     */
    private function process_special_page_title() {
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];
        
        $template = '{archive_title} {sep} {site_name}'; // Default fallback
        
        if (is_search()) {
            $template = $this->resolve_template($templates, 'title_template_search', 'Search results for "{search_term}" {sep} {site_name}');
        } elseif (is_author()) {
            $template = $this->resolve_template($templates, 'title_template_author', 'Articles by {author_name} {sep} {site_name}');
        } elseif (is_category()) {
            $template = $this->resolve_template($templates, 'title_template_category', '{category_name} archives {sep} {site_name}');
        } elseif (is_tag()) {
            $template = $this->resolve_template($templates, 'title_template_tag', '{tag_name} archives {sep} {site_name}');
        } elseif (is_date()) {
            $template = $this->resolve_template($templates, 'title_template_date', '{date_archive} archives {sep} {site_name}');
        } elseif (is_post_type_archive()) {
            // Handle custom post type archives
            $post_type = get_query_var('post_type');
            if (is_array($post_type)) {
                $post_type = reset($post_type);
            }
            $archive_template_key = 'title_template_archive_' . $post_type;
            $template = $this->resolve_template($templates, $archive_template_key, $this->resolve_template($templates, 'title_template_archive', '{archive_title} {sep} {site_name}'));
        } elseif (is_archive()) {
            $template = $this->resolve_template($templates, 'title_template_archive', '{archive_title} {sep} {site_name}');
        }
        
        return $this->replace_template_variables($template);
    }
    
    /**
     * Replace template variables with actual values
     */
    private function replace_template_variables($template, $post = null) {
        // Strip any accumulated slashes from template
        if (is_string($template)) {
            while (strpos($template, '\\\\') !== false) {
                $template = stripslashes($template);
            }
        }
        
        $options = get_option('acecrawl_options', []);
        $general = $options['general'] ?? [];
        
        $variables = [
            '{site_name}' => $general['site_name'] ?? get_bloginfo('name'),
            '{sep}' => ' ' . ($general['separator'] ?? '|') . ' ',
        ];
        
        // Add post-specific variables if post is provided
        if ($post) {
            $variables['{title}'] = $post->post_title;
            $variables['{excerpt}'] = $this->get_post_excerpt($post);
            $variables['{author}'] = get_the_author_meta('display_name', $post->post_author);
            $variables['{date}'] = get_the_date('', $post);
            $variables['{category}'] = $this->get_primary_category($post);
            $variables['{tag}'] = $this->get_primary_tag($post);
        }
        
        // Add special page variables
        if (is_archive()) {
            // Remove prefixes like "Category:" or "Tag:" from WordPress archive titles
            $archive_title = get_the_archive_title();
            $archive_title = preg_replace('/^(Category|Tag|Author|Archives?):\s*/', '', $archive_title);
            // Strip HTML tags including span tags that WordPress may add
            $archive_title = wp_strip_all_tags($archive_title);
            $variables['{archive_title}'] = acecrawl_display_name($archive_title);
        }
        
        if (is_search()) {
            $variables['{search_term}'] = get_search_query();
        }
        
        if (is_author()) {
            $author = get_queried_object();
            $variables['{author_name}'] = $author ? $author->display_name : '';
        }
        
        if (is_category()) {
            $category = get_queried_object();
            $variables['{category_name}'] = $category ? acecrawl_display_name($category->name) : '';
        }
        
        if (is_tag()) {
            $tag = get_queried_object();
            $variables['{tag_name}'] = $tag ? acecrawl_display_name($tag->name) : '';
        }
        
        // Add custom taxonomy support
        if (is_tax()) {
            $term = get_queried_object();
            if ($term) {
                $variables['{term_name}'] = acecrawl_display_name($term->name);
                $variables['{taxonomy_name}'] = $term->taxonomy;
                // Also set archive_title for custom taxonomies
                $variables['{archive_title}'] = acecrawl_display_name($term->name);
            }
        }
        
        if (is_date()) {
            if (is_year()) {
                $variables['{date_archive}'] = get_query_var('year');
            } elseif (is_month()) {
                $variables['{date_archive}'] = get_query_var('monthnum') . '/' . get_query_var('year');
            } elseif (is_day()) {
                $variables['{date_archive}'] = get_query_var('day') . '/' . get_query_var('monthnum') . '/' . get_query_var('year');
            }
        }

        // Add custom post type archive variables
        if (is_post_type_archive()) {
            $post_type = get_query_var('post_type');
            if (is_array($post_type)) {
                $post_type = reset($post_type);
            }
            if ($post_type) {
                $post_type_obj = get_post_type_object($post_type);
                if ($post_type_obj) {
                    $variables['{post_type_name}'] = $post_type_obj->labels->name;
                    $variables['{post_type_singular}'] = $post_type_obj->labels->singular_name;
                    $variables['{post_type_slug}'] = $post_type;
                    // Update archive_title for post type archives
                    $variables['{archive_title}'] = $post_type_obj->labels->name;
                }
            }
        }

        // Sanitize all variables to remove HTML tags and handle special characters properly
        foreach ($variables as $key => $value) {
            if (is_string($value)) {
                $variables[$key] = $this->sanitize_seo_text($value);
            }
        }
        
        // Let site/CPT plugins add their own placeholders ({venue}, {event_date},
        // {price}...) so templates can be keyword-rich without per-post meta.
        $variables = apply_filters('acecrawl_template_variables', $variables, $post);
        $result = str_replace(array_keys($variables), array_values($variables), $template);
        // Unresolved placeholders never leak; collapse the gaps they leave behind.
        $result = preg_replace('/\{[a-z_]+\}/', '', $result);
        // Runs of separators/commas left by empty placeholders collapse to one: the
        // strongest separator present wins ("| , " -> " | ", ", , " -> ", ").
        $result = preg_replace_callback('/(?:\s*[|,\-\x{2013}]\s*){2,}/u', function ($m) {
            return preg_match('/[|\-\x{2013}]/u', $m[0], $x) ? ' ' . $x[0] . ' ' : ', ';
        }, $result);
        $result = self::collapse_stranded_full_stops($result);
        $result = preg_replace('/\s+([.,])/', '$1', $result);
        $result = trim(preg_replace('/\s{2,}/', ' ', $result), " |-,");
        
        // Final cleanup of the result to ensure no HTML tags slip through
        $result = $this->sanitize_seo_text($result);
        
        return $result;
    }
    
    /**
     * Remove shortcode tags from text bound for a description, keeping the words
     * they wrap. Page builders (Avada, Divi, WPBakery) wrap whole pages in
     * enclosing shortcodes, so strip_shortcodes() would drop the text with them.
     * Registered tags go by name; unregistered ones left by an inactive builder
     * go when the name has an underscore or hyphen, or the tag has attributes or
     * a closing slash, so ordinary bracketed words such as [sic] stay.
     */
    public static function strip_shortcode_tags($text) {
        $text = (string) $text;
        if (false !== stripos($text, 'http')) {
            // An address alone on its line is an embed, not a sentence.
            $text = (string) preg_replace('/^[ \t]*https?:\/\/\S+[ \t]*$/mi', '', $text);
        }
        if (false === strpos($text, '[')) {
            return $text;
        }
        // A page-builder element whose whole body is an address (an image or video source).
        $text = (string) preg_replace('/\]\s*https?:\/\/[^\s\[\]<>"]+\s*(?=\[\/)/i', '] ', $text);
        $registered = isset($GLOBALS['shortcode_tags']) && is_array($GLOBALS['shortcode_tags']) ? array_keys($GLOBALS['shortcode_tags']) : [];
        $text = preg_replace_callback('/\[(\/?)([a-zA-Z][\w-]*)((?:\s[^\[\]]*)?)\]/', function ($m) use ($registered) {
            $named = in_array($m[2], $registered, true) || preg_match('/[_-]/', $m[2]);
            return ($named || '/' === $m[1] || '' !== trim($m[3])) ? ' ' : $m[0];
        }, $text);
        return trim(preg_replace('/[ \t]{2,}/', ' ', $text));
    }

    /**
     * The first image in a post's content, for share cards when there is no
     * social or featured image. An attachment ID is preferred so the size and
     * alt text are right; a bare URL is used when no attachment matches.
     *
     * @return array{url:string,width:int,height:int,alt:string}|string Empty string when none.
     */
    public static function first_content_image($content) {
        $content = (string) $content;
        $id  = 0;
        $url = '';
        $alt = '';
        if (preg_match('/<img\b[^>]*>/i', $content, $img, PREG_OFFSET_CAPTURE)) {
            $tag = $img[0][0];
            if (preg_match('/\bwp-image-(\d+)\b/', $tag, $m) || preg_match('/\bdata-id=["\']?(\d+)/', $tag, $m)) {
                $id = (int) $m[1];
            }
            if (preg_match('/\bsrc=["\']([^"\']+)["\']/i', $tag, $m)) {
                $url = html_entity_decode($m[1], ENT_QUOTES);
            }
            if (preg_match('/\balt=["\']([^"\']*)["\']/i', $tag, $m)) {
                $alt = html_entity_decode($m[1], ENT_QUOTES);
            }
        }
        // Page builder image shortcodes, e.g. Avada's [fusion_imageframe image_id="12|full"],
        // when they come before any <img>.
        if (preg_match('/\[[a-zA-Z][\w-]*\s[^\]]*\bimage_id=["\']?(\d+)/', $content, $m, PREG_OFFSET_CAPTURE)
            && (!$id && '' === $url || (isset($img) && $m[0][1] < $img[0][1]))) {
            $id  = (int) $m[1][0];
            $url = '';
            $alt = '';
        }
        if (!$id && '' !== $url && function_exists('attachment_url_to_postid')) {
            $id = (int) attachment_url_to_postid(preg_replace('/-\d+x\d+(?=\.\w+$)/', '', $url));
        }
        if ($id) {
            $src = wp_get_attachment_image_src($id, 'large');
            if ($src) {
                $att_alt = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
                return ['url' => (string) $src[0], 'width' => (int) $src[1], 'height' => (int) $src[2], 'alt' => '' !== $att_alt ? $att_alt : $alt];
            }
        }
        if ('' === $url || !preg_match('#^(https?:)?//#i', $url)) {
            return '';
        }
        return ['url' => $url, 'width' => 0, 'height' => 0, 'alt' => $alt];
    }

    /**
     * Get post excerpt for templates
     */
    private function get_post_excerpt($post) {
        if (!empty($post->post_excerpt)) {
            return wp_trim_words(self::strip_shortcode_tags($post->post_excerpt), 25);
        } else {
            // Extract only from paragraph blocks to avoid JavaScript/custom block code
            $clean_content = $this->extract_paragraph_content($post->post_content);
            return wp_trim_words($clean_content, 25);
        }
    }
    
    /**
     * Extract content only from paragraph blocks (Gutenberg)
     */
    private function extract_paragraph_content($content) {
        $content = self::strip_shortcode_tags($content);
        // Handle Gutenberg paragraph blocks
        if (has_blocks($content)) {
            $blocks = parse_blocks($content);
            $paragraph_content = '';
            
            foreach ($blocks as $block) {
                // Only get content from paragraph blocks
                if ($block['blockName'] === 'core/paragraph' && !empty($block['innerHTML'])) {
                    $paragraph_content .= $block['innerHTML'] . ' ';
                }
            }
            
            if (!empty($paragraph_content)) {
                return wp_strip_all_tags($paragraph_content);
            }
        }
        
        // Fallback for non-Gutenberg content - extract first paragraph
        $content = wp_strip_all_tags($content);
        $paragraphs = preg_split('/\n\s*\n/', trim($content));
        
        if (!empty($paragraphs[0])) {
            return $paragraphs[0];
        }
        
        return wp_trim_words($content, 30);
    }
    
    /**
     * Get primary category for post
     */
    private function get_primary_category($post) {
        $categories = get_the_category($post->ID);
        if (!empty($categories)) {
            return $categories[0]->name;
        }
        return '';
    }
    
    /**
     * Get primary tag for post
     */
    private function get_primary_tag($post) {
        $tags = get_the_tags($post->ID);
        if (!empty($tags)) {
            return $tags[0]->name;
        }
        return '';
    }
    
    /**
     * Get meta description for post
     */
    private function get_meta_description($post) {
        // 1) ACE manual meta description
        $meta_desc = self::get_meta_value($post->ID, 'metadesc');
        if (!empty($meta_desc)) {
            return apply_filters('acecrawl_singular_meta_description', $meta_desc, $post);
        }

        // 2) Yoast manual meta description (respect existing custom content)
        $yoast_desc = get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);
        if (!empty($yoast_desc)) {
            return apply_filters('acecrawl_singular_meta_description', $yoast_desc, $post);
        }
        
        // 3) Template fallback
        return apply_filters('acecrawl_singular_meta_description', $this->process_meta_template($post), $post);
    }
    
    /**
     * Process meta description template for a post
     */
    private function process_meta_template($post) {
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];
        
        $template_key = 'meta_template_' . $post->post_type;
        $template = $this->resolve_template($templates, $template_key, '{excerpt}');
        
        return $this->replace_template_variables($template, $post);
    }
    
    /**
     * Does this title already carry the site name at the end?
     *
     * Only the tail counts. A title may legitimately mention the brand in
     * passing ("Acme's guide to...") and still want the usual suffix;
     * one that ends with the site name does not.
     *
     * @param string $title Title to inspect.
     * @return bool
     */
    private static function title_is_self_branded($title) {
        $site = trim((string) get_bloginfo('name'));
        if ('' === $site || '' === trim((string) $title)) {
            return false;
        }

        $title = html_entity_decode($title, ENT_QUOTES, 'UTF-8');
        $tail  = trim(mb_substr($title, -mb_strlen($site)));

        return 0 === strcasecmp($tail, $site);
    }

    /**
     * Filter document title
     */
    public function filter_document_title_parts($title_parts) {
        if ( ! self::current_request_has_public_metadata() ) {
            return $title_parts;
        }
        if (is_home() || is_front_page()) {
            if (isset($title_parts['tagline'])) {
                $title_parts['tagline'] = '';
            }
        }

        if (is_singular()) {
            global $post;
            $seo_title = $this->get_seo_title($post);
            if (!empty($seo_title)) {
                // Ensure no HTML tags in title
                $title_parts['title'] = $this->sanitize_seo_text($seo_title, true);
                // Only clear site/tagline when the title came from a TEMPLATE — templates carry
                // {site_name}, so leaving the parts intact double-brands ("Post | Site - Site").
                // Manual _acecrawl_title/_yoast_wpseo_title values are stored WITHOUT the brand on
                // live sites and rely on the theme appending it — leave their parts untouched.
                $manual_title = self::get_meta_value($post->ID, 'title');
                if (empty($manual_title)) {
                    $manual_title = get_post_meta($post->ID, '_yoast_wpseo_title', true);
                }
                // A manual title that already ends in the site name brands
                // itself — a migrated Yoast template ending %%sitename%% does
                // exactly that once expanded — so appending the parts as well
                // gives "Post - Site - Site".
                if (empty($manual_title) || self::title_is_self_branded($title_parts['title'])) {
                    $title_parts['site']    = '';
                    $title_parts['tagline'] = '';
                    $title_parts['page']    = '';
                }
            }
        } elseif (is_home() || is_front_page()) {
            // Handle homepage title with synchronization
            $home_title = $this->get_homepage_title();
            if (!empty($home_title)) {
                $title_parts = [
                    'title'   => $this->sanitize_seo_text($home_title, true),
                    // Explicitly clear site/tagline/page so themes can't append them to manual titles
                    'site'    => '',
                    'tagline' => '',
                    'page'    => '',
                ];
            }
        } elseif (is_category() || is_tag() || is_tax()) {
            // Handle taxonomy pages
            $taxonomy_title = $this->get_taxonomy_title();
            if (!empty($taxonomy_title)) {
                $title_parts['title'] = $this->sanitize_seo_text($taxonomy_title, true);
                if (isset($title_parts['site'])) {
                    $title_parts['site'] = '';
                }
                if (isset($title_parts['tagline'])) {
                    $title_parts['tagline'] = '';
                }
            }
        } elseif (is_search() || is_archive() || is_author()) {
            // Handle special pages (search, archive, author)
            $special_title = $this->process_special_page_title();
            if (!empty($special_title)) {
                // Replace the entire title with our processed template, ensuring no HTML tags
                $title_parts = [
                    'title' => $this->sanitize_seo_text($special_title, true)
                ];
                $title_parts['site'] = '';
                $title_parts['tagline'] = '';
            }
        }
        
        // Titles WordPress builds itself (a 404, a page with no template) carry the site name from the
        // settings rather than the blog name, so every title brands the same way.
        $site_name = trim((string) (get_option('acecrawl_options', [])['general']['site_name'] ?? ''));
        if ('' !== $site_name && !empty($title_parts['site'])) {
            $title_parts['site'] = $site_name;
        }

        return $title_parts;
    }

    /**
     * WordPress's own title separator follows the plugin's, so core-built titles match the templates.
     */
    public function filter_document_title_separator($sep) {
        $configured = trim((string) (get_option('acecrawl_options', [])['general']['separator'] ?? ''));
        return '' !== $configured ? $configured : $sep;
    }
    
    /**
     * Get homepage title with synchronization between settings and page meta
     */
    public function filter_oembed_title($data, $post) {
        if (is_array($data) && $post instanceof WP_Post && 'page' === get_option('show_on_front')
            && (int) get_option('page_on_front') === (int) $post->ID) {
            $title = trim(wp_strip_all_tags($this->get_homepage_title()));
            if ($title !== '') {
                $data['title'] = $title;
            }
        }
        return $data;
    }

    private function get_homepage_title() {
        // WordPress reports the configured posts page as `is_home()`, even when
        // a different static page is the actual front page. Treat that posts
        // page as its own SEO document rather than borrowing the front page's
        // marketing title.
        if (is_home() && !is_front_page()) {
            $posts_page_id = (int) get_option('page_for_posts');
            $posts_page = $posts_page_id ? get_post($posts_page_id) : null;
            if ($posts_page instanceof WP_Post) {
                return $this->get_seo_title($posts_page);
            }
        }

        $options = get_option('acecrawl_options', []);
        $settings_title = $options['general']['home_title'] ?? '';
        
        // Check if homepage is a static page
        $page_on_front = get_option('page_on_front');
        $show_on_front = get_option('show_on_front');
        
        if ($show_on_front === 'page' && $page_on_front) {
            // Static homepage - check page meta first, then Yoast, then plugin settings
            $page_meta_title = self::get_meta_value($page_on_front, 'title');
            $yoast_title = get_post_meta($page_on_front, '_yoast_wpseo_title', true);
            
            if (!empty($page_meta_title)) {
                // Sync page meta to plugin settings if different
                if ($page_meta_title !== $settings_title) {
                    $options['general']['home_title'] = $page_meta_title;
                    if ( apply_filters( 'acecrawl_allow_automatic_general_options', true ) ) { update_option( 'acecrawl_options', $options ); }
                }
                return $page_meta_title;
            } elseif (!empty($yoast_title)) {
                return $yoast_title;
            } elseif (!empty($settings_title)) {
                // Sync plugin settings to page meta
                update_post_meta($page_on_front, ACECRAWL_META_PREFIX . 'title', $settings_title);
                return $settings_title;
            }
        } else {
            // Blog homepage - use plugin settings
            if (!empty($settings_title)) {
                return $settings_title;
            }
        }
        
        // Fallback to site name
        return get_bloginfo('name');
    }
    
    /**
     * Output meta description
     */
    public function output_meta_description() {
        if ( ! self::current_request_has_public_metadata() ) {
            return;
        }
        $meta_desc = '';
        $context   = '';
        if (is_singular()) {
            global $post;
            $meta_desc = $this->get_meta_description($post);
            $context   = 'singular';
        } elseif (is_home() || is_front_page()) {
            // Handle homepage meta description with synchronization
            $meta_desc = apply_filters('acecrawl_home_meta_description', $this->get_homepage_meta_description());
            $context   = 'home';
        } elseif (is_category() || is_tag() || is_tax()) {
            $meta_desc = $this->get_taxonomy_meta_description();
            $context   = 'taxonomy';
        } elseif (is_author()) {
            $meta_desc = $this->get_author_meta_description();
            $context   = 'author';
        } elseif (is_search()) {
            $meta_desc = $this->get_search_meta_description();
            $context   = 'search';
        } elseif (is_archive()) {
            $meta_desc = $this->get_archive_meta_description();
            $context   = 'archive';
        }

        /**
         * Filter the meta description for the current request, whatever kind of
         * page it is. The per-branch filters above still run first; this is the
         * one place a site can shape descriptions for archives, terms and search
         * results, which have no per-object meta of their own.
         *
         * @param string $meta_desc The description about to be printed.
         * @param string $context   singular|home|taxonomy|author|search|archive.
         */
        $meta_desc = apply_filters('acecrawl_meta_description', $meta_desc, $context);

        if (!empty($meta_desc)) {
            echo '<meta name="description" content="' . esc_attr($meta_desc) . '">' . "\n";
        }
    }
    
    /**
     * Get homepage meta description with synchronization between settings and page meta
     */
    private function get_homepage_meta_description() {
        if (is_home() && !is_front_page()) {
            $posts_page_id = (int) get_option('page_for_posts');
            $posts_page = $posts_page_id ? get_post($posts_page_id) : null;
            if ($posts_page instanceof WP_Post) {
                return $this->get_meta_description($posts_page);
            }
        }

        $options = get_option('acecrawl_options', []);
        $settings_desc = $options['general']['home_description'] ?? '';
        
        // Check if homepage is a static page
        $page_on_front = get_option('page_on_front');
        $show_on_front = get_option('show_on_front');
        
        if ($show_on_front === 'page' && $page_on_front) {
            // Static homepage - check page meta first, then plugin settings
            $page_meta_desc = self::get_meta_value($page_on_front, 'metadesc');
            
            if (!empty($page_meta_desc)) {
                // Sync page meta to plugin settings if different
                if ($page_meta_desc !== $settings_desc) {
                    $options['general']['home_description'] = $page_meta_desc;
                    if ( apply_filters( 'acecrawl_allow_automatic_general_options', true ) ) { update_option( 'acecrawl_options', $options ); }
                }
                return $page_meta_desc;
            } elseif (!empty($settings_desc)) {
                // Sync plugin settings to page meta
                update_post_meta($page_on_front, ACECRAWL_META_PREFIX . 'metadesc', $settings_desc);
                return $settings_desc;
            } else {
                // Generate from page content only when both settings and page meta are empty
                $page = get_post($page_on_front);
                if ($page) {
                    $auto_desc = $this->extract_paragraph_content($page->post_content);
                    $auto_desc = wp_trim_words($auto_desc, 25);
                    if (!empty($auto_desc)) {
                        // Save auto-generated description to both places
                        update_post_meta($page_on_front, ACECRAWL_META_PREFIX . 'metadesc', $auto_desc);
                        $options['general']['home_description'] = $auto_desc;
                        if ( apply_filters( 'acecrawl_allow_automatic_general_options', true ) ) { update_option( 'acecrawl_options', $options ); }
                        return $auto_desc;
                    }
                }
            }
        } else {
            // Blog homepage - use plugin settings only (do not fall back to tagline)
            if (!empty($settings_desc)) {
                return $settings_desc;
            }
        }

        // No tagline fallback to avoid injecting site description into manual titles
        return '';
    }
    
    /**
     * Sync homepage meta between page fields and plugin settings
     */
    public function sync_homepage_meta($meta_id, $post_id, $meta_key, $meta_value) {
        // Check if this is a homepage meta update
        $page_on_front = get_option('page_on_front');
        $show_on_front = get_option('show_on_front');
        
        if ($show_on_front !== 'page' || $page_on_front != $post_id) {
            return; // Not the homepage
        }
        
        // Only sync ACE SEO meta fields
        if (strpos($meta_key, ACECRAWL_META_PREFIX) !== 0) {
            return; // Not our meta field
        }
        
        $options = get_option('acecrawl_options', []);
        
        // Sync title changes
        if ($meta_key === ACECRAWL_META_PREFIX . 'title') {
            $options['general']['home_title'] = $meta_value;
            if ( apply_filters( 'acecrawl_allow_automatic_general_options', true ) ) { update_option( 'acecrawl_options', $options ); }
        }
        
        // Sync description changes
        if ($meta_key === ACECRAWL_META_PREFIX . 'metadesc') {
            $options['general']['home_description'] = $meta_value;
            if ( apply_filters( 'acecrawl_allow_automatic_general_options', true ) ) { update_option( 'acecrawl_options', $options ); }
        }
    }
    
    /**
     * Sync homepage settings to page meta when plugin settings are updated
     */
    public function sync_homepage_settings_to_page($option_name, $old_value, $new_value) {
        // Only sync ACE SEO options
        if ($option_name !== 'acecrawl_options') {
            return;
        }
        
        // Check if homepage is a static page
        $page_on_front = get_option('page_on_front');
        $show_on_front = get_option('show_on_front');
        
        if ($show_on_front !== 'page' || !$page_on_front) {
            return; // Not a static homepage
        }
        
        // Get the new homepage settings
        $new_home_title = $new_value['general']['home_title'] ?? '';
        $new_home_desc = $new_value['general']['home_description'] ?? '';
        
        // Get the old homepage settings for comparison
        $old_home_title = $old_value['general']['home_title'] ?? '';
        $old_home_desc = $old_value['general']['home_description'] ?? '';
        
        // Sync title if it changed in settings
        if ($new_home_title !== $old_home_title && !empty($new_home_title)) {
            update_post_meta($page_on_front, ACECRAWL_META_PREFIX . 'title', $new_home_title);
        }
        
        // Sync description if it changed in settings
        if ($new_home_desc !== $old_home_desc && !empty($new_home_desc)) {
            update_post_meta($page_on_front, ACECRAWL_META_PREFIX . 'metadesc', $new_home_desc);
        }
    }
    
    /**
     * Get taxonomy meta with Yoast fallback and migration
     */
    public static function get_taxonomy_meta($term_id, $taxonomy, $key) {
        // Per-request cache: this is called multiple times per page for title, desc, etc.
        static $meta_cache = [];
        $blog_id = get_current_blog_id();
        $cache_key = "{$blog_id}:{$term_id}:{$taxonomy}:{$key}";
        if ( array_key_exists( $cache_key, $meta_cache ) ) {
            return self::maybe_expand($term_id, $key, $meta_cache[ $cache_key ], $taxonomy);
        }

        // First try to get ACE SEO meta
        $value = get_term_meta($term_id, ACECRAWL_META_PREFIX . $key, true);
        
        // If no ACE meta exists, check for Yoast data and migrate it
        if (empty($value)) {
            // Cache the (potentially large) option for the duration of the request.
            static $yoast_by_blog = array();
            if ( ! array_key_exists( $blog_id, $yoast_by_blog ) ) {
                $yoast_by_blog[ $blog_id ] = get_option( 'wpseo_taxonomy_meta', [] );
            }
            $yoast_tax_meta = $yoast_by_blog[ $blog_id ];
            
            if (isset($yoast_tax_meta[$taxonomy][$term_id])) {
                // Map ACE keys to Yoast keys
                $key_mapping = [
                    'title' => 'wpseo_title',
                    'desc' => 'wpseo_desc',
                    'metadesc' => 'wpseo_desc', // Alternative mapping
                    'canonical' => 'wpseo_canonical',
                    'focuskw' => 'wpseo_focuskw',
                    'noindex' => 'wpseo_noindex',
                    'opengraph_title' => 'wpseo_opengraph-title',
                    'opengraph_description' => 'wpseo_opengraph-description',
                    'opengraph_image' => 'wpseo_opengraph-image',
                    'twitter_title' => 'wpseo_twitter-title',
                    'twitter_description' => 'wpseo_twitter-description',
                    'twitter_image' => 'wpseo_twitter-image',
                    'is_cornerstone' => 'wpseo_is_cornerstone'
                ];
                
                $yoast_key = isset($key_mapping[$key]) ? $key_mapping[$key] : 'wpseo_' . $key;
                
                if (isset($yoast_tax_meta[$taxonomy][$term_id][$yoast_key])) {
                    $yoast_value = $yoast_tax_meta[$taxonomy][$term_id][$yoast_key];
                    
                    if (!empty($yoast_value)) {
                        // Migrate Yoast data to term meta
                        update_term_meta($term_id, ACECRAWL_META_PREFIX . $key, $yoast_value);
                        $value = $yoast_value;
                    }
                }
            }
        }
        
        $meta_cache[ $cache_key ] = $value;

        return self::maybe_expand($term_id, $key, $value, $taxonomy);
    }
    
    /**
     * Get taxonomy title with Yoast fallback and template processing
     */
    private function get_taxonomy_title() {
        $term = get_queried_object();
        if (!$term || !is_a($term, 'WP_Term')) {
            return '';
        }
        
        // Use the new taxonomy meta function with Yoast fallback
        $seo_title = self::get_taxonomy_meta($term->term_id, $term->taxonomy, 'title');
        
        if (!empty($seo_title)) {
            // Process template variables in custom title
            return $this->replace_template_variables($seo_title);
        }
        
        // If no custom title, use archive template from settings
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];
        
        // Get appropriate template based on taxonomy type
        if (is_category()) {
            $template = $this->resolve_template($templates, 'title_template_category', '{category_name} {sep} {site_name}');
        } elseif (is_tag()) {
            $template = $this->resolve_template($templates, 'title_template_tag', '{tag_name} {sep} {site_name}');
        } else {
            // Custom taxonomy - use generic archive template
            $template = $this->resolve_template($templates, 'title_template_archive', '{archive_title} {sep} {site_name}');
        }
        
        return $this->replace_template_variables($template);
    }
    
    /**
     * Get taxonomy meta description
     */
    private function get_taxonomy_meta_description() {
        $term = get_queried_object();
        if (!$term || !is_a($term, 'WP_Term')) {
            return '';
        }
        
        // Use the new taxonomy meta function with Yoast fallback
        $meta_desc = self::get_taxonomy_meta($term->term_id, $term->taxonomy, 'desc');
        
        if (!empty($meta_desc)) {
            // Process template variables in custom description
            return $this->replace_template_variables($meta_desc);
        }
        
        // If no custom description, try term description
        if (!empty($term->description)) {
            return wp_trim_words(wp_strip_all_tags($term->description), 25);
        }
        
        // If no term description, use default template
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];
        
        // Get appropriate meta template based on taxonomy type
        if (is_category()) {
            $template = $this->resolve_template($templates, 'meta_template_category', 'Browse {category_name} articles and content.');
        } elseif (is_tag()) {
            $template = $this->resolve_template($templates, 'meta_template_tag', 'Articles tagged with {tag_name}.');
        } else {
            // Custom taxonomy - use generic template
            $template = $this->resolve_template($templates, 'meta_template_archive', 'Browse {archive_title} content.');
        }
        
        return $this->replace_template_variables($template);
    }
    
    /**
     * Get author meta description
     */
    private function get_author_meta_description() {
        $author = get_queried_object();
        if (!$author || !is_a($author, 'WP_User')) {
            return '';
        }
        
        // Check for custom meta description
        $meta_desc = get_user_meta($author->ID, ACECRAWL_META_PREFIX . 'metadesc', true);
        
        if (!empty($meta_desc)) {
            return $meta_desc;
        }
        
        // Fallback to author bio
        $bio = get_user_meta($author->ID, 'description', true);
        if (!empty($bio)) {
            return wp_trim_words(wp_strip_all_tags($bio), 25);
        }
        
        // Generate from author name
        return sprintf('Articles by %s on %s', $author->display_name, get_bloginfo('name'));
    }
    
    /**
     * Get search meta description
     */
    private function get_search_meta_description() {
        $search_query = get_search_query();
        
        if (empty($search_query)) {
            return 'Search results on ' . get_bloginfo('name');
        }
        
        global $wp_query;
        $results_count = $wp_query->found_posts;
        
        if ($results_count > 0) {
            return sprintf('Search results for "%s" - %d %s found on %s', 
                $search_query, 
                $results_count, 
                $results_count === 1 ? 'result' : 'results',
                get_bloginfo('name')
            );
        } else {
            return sprintf('No results found for "%s" on %s', $search_query, get_bloginfo('name'));
        }
    }
    
    /**
     * Get archive meta description
     */
    private function get_archive_meta_description() {
        if (is_date()) {
            // Date archive
            if (is_year()) {
                return sprintf('Articles from %s on %s', get_query_var('year'), get_bloginfo('name'));
            } elseif (is_month()) {
                $month_year = get_query_var('monthnum') . '/' . get_query_var('year');
                return sprintf('Articles from %s on %s', $month_year, get_bloginfo('name'));
            } elseif (is_day()) {
                $date = get_query_var('day') . '/' . get_query_var('monthnum') . '/' . get_query_var('year');
                return sprintf('Articles from %s on %s', $date, get_bloginfo('name'));
            }
        }
        
        // Check for custom post type archive templates
        if (is_post_type_archive()) {
            $post_type = get_query_var('post_type');
            if (is_array($post_type)) {
                $post_type = reset($post_type);
            }
            
            if ($post_type) {
                $options = get_option('acecrawl_options', []);
                $templates = $options['templates'] ?? [];
                $archive_meta_key = 'meta_template_archive_' . $post_type;
                
                // Check if we have a custom meta template for this post type archive
                if (!empty($templates[$archive_meta_key])) {
                    return $this->replace_template_variables($templates[$archive_meta_key]);
                }
            }
        }
        
        // Generic archive fallback
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];
        
        // Check for generic archive meta template
        if (!empty($templates['meta_template_archive'])) {
            return $this->replace_template_variables($templates['meta_template_archive']);
        }
        
        // Final fallback based on post type
        if (is_post_type_archive()) {
            $post_type = get_query_var('post_type');
            if (is_array($post_type)) {
                $post_type = reset($post_type);
            }
            $post_type_obj = get_post_type_object($post_type);
            if ($post_type_obj) {
                return sprintf('%s archive on %s', $post_type_obj->labels->name, get_bloginfo('name'));
            }
        }
        
        return 'Archive page on ' . get_bloginfo('name');
    }
    
    /**
     * Output canonical URL
     */
    public function output_canonical() {
        if (is_singular()) {
            global $post;
            $canonical = self::get_meta_value($post->ID, 'canonical');

            if (empty($canonical)) {
                $canonical = get_permalink($post);
            }

            $this->emit_canonical(apply_filters('acecrawl_singular_canonical', $canonical, $post));
        } elseif (is_home()) {
            // The posts index may live on its own configured page. Its canonical
            // is that page, not the static front page.
            $posts_page_id = (int) get_option('page_for_posts');
            $canonical = $posts_page_id ? get_permalink($posts_page_id) : home_url('/');
            $this->emit_canonical(apply_filters('acecrawl_home_canonical', $canonical));
        } elseif (is_front_page()) {
            // Static front page
            $page_on_front = get_option('page_on_front');
            if ($page_on_front) {
                $canonical = get_permalink($page_on_front);
            } else {
                $canonical = home_url('/');
            }
            $this->emit_canonical(apply_filters('acecrawl_home_canonical', $canonical));
        } elseif (is_category() || is_tag() || is_tax()) {
            // Taxonomy pages. A stored canonical wins, unless the term is
            // noindex: there it would name an address we have just asked
            // search engines to drop, and Yoast printed no canonical there
            // either, so a migrated site keeps the output it had.
            $term = get_queried_object();
            if ($term && isset($term->term_id)) {
                $canonical = '';
                $noindex   = 'noindex' === self::get_taxonomy_meta($term->term_id, $term->taxonomy, 'noindex')
                    || acecrawl_has_protective_noindex($term->term_id, 'term', $term->taxonomy);

                if (!$noindex) {
                    $canonical = self::get_taxonomy_meta($term->term_id, $term->taxonomy, 'canonical');
                }

                if (empty($canonical)) {
                    $canonical = get_term_link($term);
                }

                if (!is_wp_error($canonical) && !empty($canonical)) {
                    $this->emit_canonical(apply_filters('acecrawl_taxonomy_canonical', $canonical, $term));
                }
            }
        } elseif (is_author()) {
            // Author pages
            $author = get_queried_object();
            if ($author && isset($author->ID)) {
                $this->emit_canonical(get_author_posts_url($author->ID));
            }
        } elseif (is_search()) {
            // Search pages
            $this->emit_canonical(home_url('/') . '?s=' . urlencode(get_search_query()));
        } elseif (is_archive()) {
            // Other archive pages — post type archives, dates, authors handled
            // above. get_pagenum_link() falls back to the home URL plus the
            // current query string when it cannot work out the archive's own
            // link, which points a post type archive at the front page. Ask
            // for the archive's real link first and only fall back when there
            // isn't one.
            $canonical = '';

            if (is_post_type_archive()) {
                $post_type = get_query_var('post_type');
                $post_type = is_array($post_type) ? reset($post_type) : $post_type;
                $link      = $post_type ? get_post_type_archive_link($post_type) : false;

                if ($link) {
                    $canonical = $link;
                }
            }

            if ('' === $canonical) {
                $canonical = get_pagenum_link(get_query_var('paged') ?: 1, false);
            }

            $this->emit_canonical($canonical);
        }
    }

    /**
     * Drop named arguments from a URL, leaving no dangling "?".
     *
     * @param string $url  URL to clean.
     * @param array  $args Argument names to remove.
     * @return string
     */
    private static function remove_args($url, array $args) {
        $url = remove_query_arg($args, $url);

        return rtrim($url, '?');
    }

    /**
     * Remove query arguments that must never appear in a canonical URL.
     *
     * A site can carry a mode through its internal links by filtering
     * home_url() and friends — a beta toggle, a preview flag. Those filters
     * also reach the URL builders the canonical is made from, so the variant
     * ends up naming itself as canonical, which is an invitation to index it.
     * Sites declare their own arguments; this plugin knows none of them.
     *
     * @param string $url Canonical URL.
     * @return string
     */
    public static function strip_non_canonical_args($url) {
        if (!is_string($url) || strpos($url, '?') === false) {
            return $url;
        }

        $settings = get_option('acecrawl_options', array());
        $advanced = isset($settings['advanced']) && is_array($settings['advanced']) ? $settings['advanced'] : array();

        // Some sites drive real, distinct content from a query argument — an
        // individual map or venue view — and want those found on their own.
        // Others only ever carry tracking or a preview mode there. The site
        // says which it is; the plugin does not guess.
        if ('preserve' === ($advanced['canonical_variants'] ?? 'clean')) {
            $denied = (array) apply_filters('acecrawl_non_canonical_query_args', array());

            return empty($denied) ? $url : self::remove_args($url, $denied);
        }

        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if ('' === $query) {
            return $url;
        }

        parse_str($query, $current);
        if (empty($current)) {
            return $url;
        }

        /**
         * Query arguments allowed to remain in a canonical URL.
         *
         * Everything else goes. A canonical is a statement about which URL a
         * piece of content lives at, and a tracking parameter does not change
         * the content — leaving it in turns every shared link (utm_*, gclid,
         * fbclid) into a duplicate that nominates itself for indexing. Only
         * arguments that genuinely select different content belong here.
         *
         * @param array  $allowed Argument names to keep.
         * @param string $url     Canonical URL being built.
         */
        $configured = array_filter(array_map('trim', explode(',', (string) ($advanced['canonical_query_args'] ?? ''))));

        $allowed = (array) apply_filters(
            'acecrawl_canonical_query_args',
            array_merge(
                array('s', 'paged', 'page', 'p', 'page_id', 'cat', 'tag', 'author', 'year', 'monthnum', 'day'),
                $configured
            ),
            $url
        );

        /**
         * Additionally drop these, even if something allowed them above.
         *
         * Kept as its own hook so a site can name a mode-carrying argument
         * without having to restate the whole allowlist.
         *
         * @param array $args Argument names to remove.
         */
        $denied = (array) apply_filters('acecrawl_non_canonical_query_args', array());

        $keep = array();
        foreach ($current as $key => $value) {
            if (in_array($key, $denied, true)) {
                continue;
            }

            if (in_array($key, $allowed, true)) {
                $keep[$key] = $value;
            }
        }

        $base = strtok($url, '?');

        return empty($keep) ? $base : add_query_arg($keep, $base);
    }

    /**
     * A page of a query loop names itself as canonical.
     *
     * Block themes page their query loops with their own argument
     * (?query-3-page=2) rather than /page/2/. Each such page lists different
     * posts, so pointing it at page one would tell search engines to drop the
     * page, and with it the only plain links to the older posts. Google's
     * guidance for paginated lists is a self-referencing canonical on each
     * page. Turn off with the acecrawl_query_loop_page_canonical filter.
     *
     * @param string $canonical Canonical URL after cleaning.
     * @return string
     */
    private static function query_loop_page_canonical($canonical) {
        if (is_singular() || !apply_filters('acecrawl_query_loop_page_canonical', true)) {
            return $canonical;
        }

        foreach (AceCrawlInput::query(true) as $key => $value) {
            // \z, not $: a trailing newline is not part of a query loop's argument name.
            if (!is_string($key) || !preg_match('/\Aquery-(\d+)-page\z/', $key, $loop)) {
                continue;
            }
            $page = is_scalar($value) ? absint($value) : 0;
            if ($page > 1) {
                $canonical = add_query_arg(rawurlencode('query-' . $loop[1] . '-page'), $page, $canonical);
            }
        }

        return $canonical;
    }

    /**
     * Print a canonical tag, tidied.
     *
     * Every branch above goes through here so the normalising cannot be
     * forgotten for one page type. A site can lift its category archives to
     * the root by setting the category base to ".", and get_term_link() then
     * hands back /./football/ — fine to browse, but not what we want to name
     * as the canonical URL. Shares the sitemap's normaliser, so a term's
     * canonical, its sitemap entry and any redirect to it all agree.
     *
     * @param string $canonical Canonical URL.
     */
    private function emit_canonical($canonical) {
        if (empty($canonical)) {
            return;
        }

        if (function_exists('acecrawl_sitemap_normalise_url')) {
            $canonical = acecrawl_sitemap_normalise_url($canonical);
        }

        $canonical = self::strip_non_canonical_args($canonical);
        $canonical = self::query_loop_page_canonical($canonical);

        /**
         * Filter the canonical URL just before it is printed, for any kind of
         * page. Paginated archives, for instance, can point at their own page.
         *
         * @param string $canonical Canonical URL after normalisation.
         */
        $canonical = apply_filters('acecrawl_canonical', $canonical);

        if (empty($canonical)) {
            return;
        }

        echo '<link rel="canonical" href="' . esc_url($canonical) . '">' . "\n";
    }
    
    /**
     * Output robots meta tags
     */
    /**
     * Should this request refuse to be indexed, whatever page it is?
     *
     * Generic hook: a site declares its own conditions. Nothing here knows
     * what a given site's variant requests look like.
     *
     * @return bool
     */
    public static function force_noindex() {
        return (bool) apply_filters('acecrawl_force_noindex', false);
    }

    /**
     * Turn stored robots values into directives.
     *
     * @param string $noindex  '1' to hide from results.
     * @param string $nofollow '1' to stop links being followed.
     * @param string $adv      Comma-separated extra directives.
     * @return array
     */
    private static function collect_robots_directives($noindex, $nofollow, $adv) {
        $robots = array();

        if ('1' === $noindex) {
            $robots[] = 'noindex';
        }

        if ('1' === $nofollow) {
            $robots[] = 'nofollow';
        }

        if (!empty($adv)) {
            $robots = array_merge($robots, array_map('trim', explode(',', $adv)));
        }

        return $robots;
    }

    /**
     * Send the header form of the same instruction.
     *
     * The meta tag only helps for HTML. A header covers feeds, and reaches
     * anything that reads headers without parsing the body.
     */
    /** Preserve stricter stored directives when a request variant is forced noindex. */
    private static function forced_noindex_directives() {
        $robots = array('noindex');
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post) {
                $nofollow = acecrawl_has_protective_nofollow($post->ID, 'post');
                if (!$nofollow) {
                    $yoast_nofollow = get_post_meta($post->ID, '_yoast_wpseo_meta-robots-nofollow', true);
                    $nofollow = is_scalar($yoast_nofollow) && '1' === (string) $yoast_nofollow;
                }
                if ($nofollow) { $robots[] = 'nofollow'; }
                // Read only: generating a header must not trigger Yoast metadata migration.
                $advanced = get_post_meta($post->ID, ACECRAWL_META_PREFIX . 'meta-robots-adv', true);
                if (empty($advanced)) { $advanced = get_post_meta($post->ID, '_yoast_wpseo_meta-robots-adv', true); }
                $advanced = is_string($advanced) ? explode(',', $advanced) : array();
                $advanced = array_merge($advanced, (array) apply_filters( 'acecrawl_restrictive_robots', array(), $post->ID ));
                foreach ($advanced as $directive) {
                    $directive = strtolower(trim((string) $directive));
                    if ('none' === $directive) { $robots[] = 'nofollow'; }
                    elseif (in_array($directive, array('nofollow', 'noarchive', 'nosnippet', 'noimageindex'), true)) { $robots[] = $directive; }
                }
            }
        } elseif (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof WP_Term) {
                $nofollow = acecrawl_has_protective_nofollow($term->term_id, 'term');
                if (!$nofollow) {
                    // Match the existing Yoast taxonomy fallback without migrating during header generation.
                    $yoast = get_option('wpseo_taxonomy_meta', array());
                    $value = is_array($yoast) ? ($yoast[$term->taxonomy][$term->term_id]['wpseo_meta-robots-nofollow'] ?? '') : '';
                    $nofollow = is_scalar($value) && '1' === (string) $value;
                }
                if ($nofollow) { $robots[] = 'nofollow'; }
            }
        }
        if (!in_array('nofollow', $robots, true)) { $robots[] = 'follow'; }
        return array_values(array_unique($robots));
    }

    public function send_robots_header() {
        if (headers_sent() || !self::force_noindex()) {
            return;
        }

        header('X-Robots-Tag: ' . implode(', ', self::forced_noindex_directives()), true);
    }

    public function output_robots_meta() {
        // The site asks search engines to stay away: core's wp_robots filter
        // already prints a hard noindex, so anything we added here would only
        // read as a competing instruction.
        if (acecrawl_site_is_discouraged()) {
            return;
        }

        // A request can be a variant of a real page — a preview mode, a theme
        // toggle, anything reached by a query argument nobody should land on
        // from search. Those must say noindex whatever kind of page they are,
        // so this runs before the is_singular() branch below (archives and the
        // homepage never reach it otherwise). Stored restrictive directives still apply.
        if (self::force_noindex()) {
            echo '<meta name="robots" content="' . esc_attr(implode(', ', self::forced_noindex_directives())) . '">' . "\n";

            return;
        }

        $robots = array();

        if (is_singular()) {
            global $post;

            $robots = self::collect_robots_directives(
                acecrawl_has_protective_noindex($post->ID, 'post') ? '1' : self::get_meta_value($post->ID, 'meta-robots-noindex'),
                acecrawl_has_protective_nofollow($post->ID, 'post') ? '1' : self::get_meta_value($post->ID, 'meta-robots-nofollow'),
                self::get_meta_value($post->ID, 'meta-robots-adv')
            );
            $robots = array_merge($robots, (array) apply_filters( 'acecrawl_restrictive_robots', array(), $post->ID ));
        } elseif (is_category() || is_tag() || is_tax()) {
            // A term's Search Engine Visibility setting was being collected in
            // the admin and then never emitted, because this method only ever
            // considered singular pages. Terms store a word rather than the
            // posts' 1/2 flags.
            $term = get_queried_object();

            if ($term instanceof WP_Term) {
                $visibility = self::get_taxonomy_meta($term->term_id, $term->taxonomy, 'noindex');

                if ('noindex' === $visibility || acecrawl_has_protective_noindex($term->term_id, 'term', $term->taxonomy)) {
                    $robots[] = 'noindex';
                }

                if (acecrawl_has_protective_nofollow($term->term_id, 'term') || '1' === self::get_taxonomy_meta($term->term_id, $term->taxonomy, 'meta-robots-nofollow')) {
                    $robots[] = 'nofollow';
                }
            }
        }

        /**
         * Filter the robots directives for the current request.
         *
         * @param array $robots Directives, e.g. array('noindex').
         */
        $robots = (array) apply_filters('acecrawl_robots_directives', $robots);

        if (!empty($robots)) {
            echo '<meta name="robots" content="' . esc_attr(implode(', ', array_unique(array_filter($robots)))) . '">' . "\n";
        }
    }
    
    /**
     * Accept either a bare URL or an array from an image filter and return a
     * consistent shape. Width, height and alt are optional; scrapers lay the
     * card out on first share when they are present.
     *
     * @param string|array $image URL, or [url|src, width, height, alt].
     * @return array{url:string,width:int,height:int,alt:string}
     */
    private static function normalise_og_image($image) {
        $out = ['url' => '', 'width' => 0, 'height' => 0, 'alt' => ''];
        if (is_array($image)) {
            $out['url']    = (string) ($image['url'] ?? $image['src'] ?? $image[0] ?? '');
            $out['width']  = (int) ($image['width'] ?? $image[1] ?? 0);
            $out['height'] = (int) ($image['height'] ?? $image[2] ?? 0);
            $out['alt']    = (string) ($image['alt'] ?? $image[3] ?? '');
        } else {
            $out['url'] = (string) $image;
        }
        return $out;
    }

    /** Print og:image plus its width, height and alt where known. */
    private function print_og_image(array $image, $twitter = false) {
        if ('' === $image['url']) {
            return;
        }
        echo '<meta property="og:image" content="' . esc_url($image['url']) . '">' . "\n";
        if ($image['width'] > 0 && $image['height'] > 0) {
            echo '<meta property="og:image:width" content="' . (int) $image['width'] . '">' . "\n";
            echo '<meta property="og:image:height" content="' . (int) $image['height'] . '">' . "\n";
        }
        if ('' !== $image['alt']) {
            echo '<meta property="og:image:alt" content="' . esc_attr($image['alt']) . '">' . "\n";
        }
        if ($twitter) {
            echo '<meta name="twitter:image" content="' . esc_url($image['url']) . '">' . "\n";
        }
    }

    /**
     * Output Open Graph tags
     */
    /**
     * Print an ordered map of Open Graph properties.
     *
     * Keeps the two rules the rest of this class already follows: URL-valued properties are
     * escaped with esc_url, and og:title / og:description carry data-ace-seo="1" so
     * AceCrawlFrontend::filter_head_output() preserves them through the de-duplicating buffer.
     *
     * @param array $tags property => content, in emission order.
     */
    private function print_og_tags($tags) {
        if (empty($tags) || !is_array($tags)) {
            return;
        }
        $url_props  = ['og:url', 'og:image', 'og:image:url', 'og:image:secure_url', 'og:video', 'og:audio'];
        $marked     = ['og:title', 'og:description'];
        foreach ($tags as $prop => $content) {
            if ('' === $content || null === $content) {
                continue;
            }
            $value = in_array($prop, $url_props, true) ? esc_url($content) : esc_attr($content);
            echo '<meta property="' . esc_attr($prop) . '" content="' . ( in_array( $prop, $url_props, true ) ? esc_url( $content ) : esc_attr( $content ) ) . '"'
                . (in_array($prop, $marked, true) ? ' data-ace-seo="1"' : '') . '>' . "\n";
        }
    }

    public function output_opengraph_tags() {
        if ( ! self::current_request_has_public_metadata() ) {
            return;
        }
        // A static front page is also "singular"; let it fall through to the
        // homepage branch so it gets og:type=website (not article).
        if (is_singular() && ! is_front_page()) {
            global $post;
            
            // OG Title
            $og_title = self::get_meta_value($post->ID, 'opengraph-title');
            if (empty($og_title)) {
                $og_title = $this->get_seo_title($post);
            }
            $og_title = apply_filters('acecrawl_singular_og_title', $og_title, $post);
            if (!empty($og_title)) {
                echo '<meta property="og:title" content="' . esc_attr($og_title) . '" data-ace-seo="1">' . "\n";
            }
            
            // OG Description
            $og_desc = self::get_meta_value($post->ID, 'opengraph-description');
            if (empty($og_desc)) {
                $og_desc = $this->get_meta_description($post);
            }
            $og_desc = apply_filters('acecrawl_singular_og_description', $og_desc, $post);
            if (!empty($og_desc)) {
                echo '<meta property="og:description" content="' . esc_attr($og_desc) . '" data-ace-seo="1">' . "\n";
            }
            
            // OG Image: per-post meta -> featured image -> first image in the content -> the site's Default Social Image
            // (Settings -> Social). Without the last step a post published with no featured
            // image shares with NO card image at all.
            $og_image = self::get_meta_value($post->ID, 'opengraph-image');
            $og_dims  = null;
            if (empty($og_image) && has_post_thumbnail($post->ID)) {
                $og_src = wp_get_attachment_image_src(get_post_thumbnail_id($post->ID), 'large');
                if ($og_src) {
                    $og_image = $og_src[0];
                    $og_dims  = [(int) $og_src[1], (int) $og_src[2]];
                }
            }
            if (empty($og_image)) {
                $og_image = self::first_content_image($post->post_content);
            }
            if (empty($og_image)) {
                $ace_options = get_option('acecrawl_options', []);
                $og_image = (string) ($ace_options['social']['default_image'] ?? '');
            }
            $og_image = self::normalise_og_image($og_image);
            if ($og_dims && !$og_image['width']) {
                $og_image['width']  = (int) $og_dims[0];
                $og_image['height'] = (int) $og_dims[1];
            }
            /**
             * Filter the share image for a singular page. Return a URL, or an array
             * with url, width, height and alt. An empty value leaves the page with
             * no image tag. The same value feeds twitter:image.
             *
             * @param array   $og_image [url, width, height, alt] resolved so far.
             * @param WP_Post $post
             */
            $og_image = self::normalise_og_image(apply_filters('acecrawl_singular_og_image', $og_image, $post));
            // Width/height let scrapers lay the card out on the FIRST share,
            // before they have fetched the image file themselves.
            $this->print_og_image($og_image);
            
            // OG URL
            $og_url = apply_filters('acecrawl_singular_og_url', get_permalink($post), $post);
            echo '<meta property="og:url" content="' . esc_url($og_url) . '">' . "\n";
            // WooCommerce products are products, not articles.
            $og_type = ('product' === get_post_type($post)) ? 'product' : 'article';
            /**
             * Filter the og:type of a singular page. A page that is really a hub
             * or a listing is a "website", not an "article".
             *
             * @param string  $og_type
             * @param WP_Post $post
             */
            $og_type = apply_filters('acecrawl_singular_og_type', $og_type, $post);
            echo '<meta property="og:type" content="' . esc_attr($og_type) . '">' . "\n";
        } elseif (is_home() || is_front_page()) {
            // Handle homepage Open Graph tags.
            //
            // Every value below is filterable. Sites that route their own pages through the
            // front-page query (custom rewrite endpoints that are not real posts) can hook these
            // to describe THAT page instead of the site, rather than switching this method off
            // and printing a competing block. Each filter defaults to the value this branch
            // would otherwise have emitted, so a site that hooks nothing is unaffected.
            //
            // OG Title for homepage - use synchronized title
            $og_title = apply_filters('acecrawl_home_og_title', $this->get_homepage_title());

            // OG Description for homepage - use synchronized description
            $og_desc = apply_filters('acecrawl_home_og_description', $this->get_homepage_meta_description());

            // OG Image for homepage - from the front/posts page meta, then thumbnail.
            $home_id  = is_front_page() ? (int) get_option('page_on_front') : (int) get_option('page_for_posts');
            $og_image = $home_id ? self::get_meta_value($home_id, 'opengraph-image') : '';
            if (empty($og_image) && $home_id && has_post_thumbnail($home_id)) {
                $og_image = get_the_post_thumbnail_url($home_id, 'large');
            }
            // ...then the site's Default Social Image, as on singular pages, so the homepage never shares bare.
            if (empty($og_image)) {
                $og_image = (string) (get_option('acecrawl_options', [])['social']['default_image'] ?? '');
            }
            $og_image = self::normalise_og_image(apply_filters('acecrawl_home_og_image', $og_image));

            $default_og_url = $home_id ? get_permalink($home_id) : home_url('/');
            $og_url  = apply_filters('acecrawl_home_og_url', $default_og_url);
            $og_type = apply_filters('acecrawl_home_og_type', 'website');

            // Assembled in the order this branch has always emitted them. Extra properties
            // (og:image:width, og:locale, article:*) can be appended via acecrawl_home_og_tags.
            $og_tags = [];
            if (!empty($og_title)) {
                $og_tags['og:title'] = $og_title;
            }
            if (!empty($og_desc)) {
                $og_tags['og:description'] = $og_desc;
            }
            if ('' !== $og_image['url']) {
                $og_tags['og:image'] = $og_image['url'];
                if ($og_image['width'] > 0 && $og_image['height'] > 0) {
                    $og_tags['og:image:width']  = (string) $og_image['width'];
                    $og_tags['og:image:height'] = (string) $og_image['height'];
                }
                if ('' !== $og_image['alt']) {
                    $og_tags['og:image:alt'] = $og_image['alt'];
                }
            }
            if (!empty($og_url)) {
                $og_tags['og:url'] = $og_url;
            }
            if (!empty($og_type)) {
                $og_tags['og:type'] = $og_type;
            }
            $og_tags = apply_filters('acecrawl_home_og_tags', $og_tags);

            $this->print_og_tags($og_tags);
        } elseif (is_search() || is_archive() || is_author()) {
            // Handle special pages
            $og_term  = (is_category() || is_tag() || is_tax()) ? get_queried_object() : null;
            // A term's own social title, stored here or migrated from Yoast,
            // wins over the generated archive title.
            $og_title = $og_term instanceof WP_Term ? (string) self::get_taxonomy_meta($og_term->term_id, $og_term->taxonomy, 'opengraph_title') : '';
            if ('' === $og_title) {
                $og_title = $this->process_special_page_title();
            }
            // Filterable like its twitter sibling below, so the share title can
            // match whatever the document title was resolved to.
            $og_title = apply_filters('acecrawl_archive_og_title', $og_title, $og_term);
            if (!empty($og_title)) {
                echo '<meta property="og:title" content="' . esc_attr($og_title) . '" data-ace-seo="1">' . "\n";
            }

            // Optional OG description + image for archives/terms. Empty by default (no change
            // to existing behaviour) — sites can enrich via these filters, e.g. supply a term's
            // representative image and a tailored description. The image may be a URL or an
            // array with url, width, height and alt.
            $og_desc  = apply_filters('acecrawl_archive_og_description', '', $og_term);
            if (!empty($og_desc)) {
                echo '<meta property="og:description" content="' . esc_attr($og_desc) . '" data-ace-seo="1">' . "\n";
            }
            $og_image = self::normalise_og_image(apply_filters('acecrawl_archive_og_image', '', $og_term));
            // An archive the site gives no image of its own shares the Default Social Image.
            if ('' === $og_image['url']) {
                $og_image = self::normalise_og_image((string) (get_option('acecrawl_options', [])['social']['default_image'] ?? ''));
            }
            $this->print_og_image($og_image, true);

            /**
             * Filter the Open Graph URL for an archive or search page.
             *
             * @param string       $current_url Requested archive or search URL.
             * @param WP_Term|null $og_term     Queried term on taxonomy archives.
             */
            $current_url = apply_filters('acecrawl_archive_og_url', home_url(add_query_arg(null, null)), $og_term);
            echo '<meta property="og:url" content="' . esc_url($current_url) . '">' . "\n";
            echo '<meta property="og:type" content="website">' . "\n";
        }
    }
    
    /**
     * Output Twitter Card tags
     */
    public function output_twitter_tags() {
        if ( ! self::current_request_has_public_metadata() ) {
            return;
        }
        if (is_singular()) {
            global $post;
            
            echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
            
            // Twitter Title. Filterable, like the og title on the other branches: a static front
            // page served under another identity (a member's own domain, a white-labelled site)
            // is singular as far as WordPress is concerned, so this is the branch that runs for
            // it - and without a hook there was no way to make the share card say anything but
            // this site's own name.
            $twitter_title = self::get_meta_value($post->ID, 'twitter-title');
            if (empty($twitter_title)) {
                $twitter_title = $this->get_seo_title($post);
            }
            $twitter_title = apply_filters('acecrawl_twitter_title', $twitter_title, $post);
            if (!empty($twitter_title)) {
                echo '<meta name="twitter:title" content="' . esc_attr($twitter_title) . '">' . "\n";
            }
            
            // Twitter Description
            $twitter_desc = self::get_meta_value($post->ID, 'twitter-description');
            if (empty($twitter_desc)) {
                $twitter_desc = $this->get_meta_description($post);
            }
            $twitter_desc = apply_filters('acecrawl_twitter_description', $twitter_desc, $post);
            if (!empty($twitter_desc)) {
                echo '<meta name="twitter:description" content="' . esc_attr($twitter_desc) . '">' . "\n";
            }
            
            // Twitter Image: same chain as og:image, ending at the Default Social Image.
            $twitter_image = self::get_meta_value($post->ID, 'twitter-image');
            if (empty($twitter_image) && has_post_thumbnail($post->ID)) {
                $twitter_image = get_the_post_thumbnail_url($post->ID, 'large');
            }
            if (empty($twitter_image)) {
                $twitter_image = self::first_content_image($post->post_content);
            }
            if (empty($twitter_image)) {
                $ace_options = get_option('acecrawl_options', []);
                $twitter_image = (string) ($ace_options['social']['default_image'] ?? '');
            }
            $twitter_image = self::normalise_og_image(apply_filters('acecrawl_singular_og_image', self::normalise_og_image($twitter_image), $post));
            if ('' !== $twitter_image['url']) {
                echo '<meta name="twitter:image" content="' . esc_url($twitter_image['url']) . '">' . "\n";
            }
        } elseif (is_home() || is_front_page()) {
            // Handle homepage Twitter cards. Filterable for the same reason as the Open Graph
            // branch above, and defaulting to the values this branch has always emitted.
            $twitter_card = apply_filters('acecrawl_home_twitter_card', 'summary_large_image');
            if (!empty($twitter_card)) {
                echo '<meta name="twitter:card" content="' . esc_attr($twitter_card) . '">' . "\n";
            }

            // Twitter Title for homepage - use synchronized title
            $twitter_title = apply_filters('acecrawl_home_twitter_title', $this->get_homepage_title());
            if (!empty($twitter_title)) {
                echo '<meta name="twitter:title" content="' . esc_attr($twitter_title) . '">' . "\n";
            }

            // Twitter Description for homepage - use synchronized description
            $twitter_desc = apply_filters('acecrawl_home_twitter_description', $this->get_homepage_meta_description());
            if (!empty($twitter_desc)) {
                echo '<meta name="twitter:description" content="' . esc_attr($twitter_desc) . '">' . "\n";
            }

            // Twitter Image. No default — the homepage card has never carried one, so an
            // unhooked site emits exactly what it did before.
            $twitter_image = self::normalise_og_image(apply_filters('acecrawl_home_twitter_image', ''));
            if ('' !== $twitter_image['url']) {
                echo '<meta name="twitter:image" content="' . esc_url($twitter_image['url']) . '">' . "\n";
            }
        } elseif (is_search() || is_archive() || is_author()) {
            // Handle special pages. When the archive supplies a representative image
            // (via acecrawl_archive_og_image), upgrade to the large-image card and add
            // the matching description/image so the tweet renders a full card, not a
            // bare title. No image supplied -> unchanged "summary" default.
            $tw_term  = (is_category() || is_tag() || is_tax()) ? get_queried_object() : null;
            $tw_image = self::normalise_og_image(apply_filters('acecrawl_archive_og_image', '', $tw_term));
            echo '<meta name="twitter:card" content="' . ('' !== $tw_image['url'] ? 'summary_large_image' : 'summary') . '">' . "\n";

            // A term's own social title, falling back to its Open Graph title
            // the way Yoast does, then to the generated archive title.
            $twitter_title = $tw_term instanceof WP_Term ? (string) self::get_taxonomy_meta($tw_term->term_id, $tw_term->taxonomy, 'twitter_title') : '';
            if ('' === $twitter_title && $tw_term instanceof WP_Term) {
                $twitter_title = (string) self::get_taxonomy_meta($tw_term->term_id, $tw_term->taxonomy, 'opengraph_title');
            }
            if ('' === $twitter_title) {
                $twitter_title = $this->process_special_page_title();
            }
            // Filterable like its og siblings above. Without a hook here a site serving an
            // archive-shaped page under its own identity could set the document title and the
            // og:title and still have the twitter card announce this site's name instead.
            $twitter_title = apply_filters('acecrawl_archive_twitter_title', $twitter_title, $tw_term);
            if (!empty($twitter_title)) {
                echo '<meta name="twitter:title" content="' . esc_attr($twitter_title) . '">' . "\n";
            }
            $tw_desc = apply_filters('acecrawl_archive_og_description', '', $tw_term);
            if (!empty($tw_desc)) {
                echo '<meta name="twitter:description" content="' . esc_attr($tw_desc) . '">' . "\n";
            }
            // twitter:image itself is emitted by the Open Graph branch (same filter),
            // so we only set the card type + description here to avoid a duplicate tag.
        }
    }
    
    /**
     * Run background database optimization
     */
    public function run_background_optimization() {
        // Include the database optimizer
        if ( file_exists( ACECRAWL_PATH . 'includes/database/class-database-optimizer.php' ) ) {
            require_once ACECRAWL_PATH . 'includes/database/class-database-optimizer.php';
            
            if ( class_exists( 'AceCrawl_Database_Optimizer' ) ) {
                $optimizer = new AceCrawl_Database_Optimizer();
                $results = $optimizer->create_indexes();
                
                // Log the optimization results
                if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
                    error_log( 'ACE SEO Background Task: Database optimization completed - ' . print_r( $results, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, WordPress.PHP.DevelopmentFunctions.error_log_print_r -- diagnostic output, written only when WP_DEBUG_LOG is on.
                }
                
                // Clear pending flag and store completion status
                delete_option( 'acecrawl_db_optimization_pending' );
                update_option( 'acecrawl_db_optimized', current_time( 'mysql' ), false );
                update_option( 'acecrawl_db_optimization_results', $results, false );
                
                // Optionally send a notification (if user wants it)
                $this->send_optimization_notification( $results );
            }
        }
    }
    
    /**
     * Send optimization completion notification
     */
    private function send_optimization_notification( $results ) {
        // Only send if user has enabled notifications
        $send_notifications = get_option( 'acecrawl_send_notifications', false );
        if ( ! $send_notifications ) {
            return;
        }
        
        $admin_email = get_option( 'admin_email' );
        $site_name = get_bloginfo( 'name' );
        
        $subject = sprintf( '[%s] ACE SEO Database Optimization Complete', $site_name );
        
        $message = "Database optimization has been completed for your ACE SEO plugin.\n\n";
        $message .= "Optimization Results:\n";
        
        foreach ( $results as $table => $indexes ) {
            $message .= "\n" . strtoupper( str_replace( '_', ' ', $table ) ) . ":\n";
            foreach ( $indexes as $index_name => $result ) {
                $message .= "  • " . $index_name . ": " . $result['message'] . "\n";
            }
        }
        
        $message .= "\nYour SEO dashboard should now load significantly faster.\n";
        $message .= "\nThis optimization runs automatically when the plugin is activated.";
        
        wp_mail( $admin_email, $subject, $message );
    }
    
    /**
     * Add admin columns
     */
    public function add_admin_columns($columns) {
        $new_columns = [];
        
        foreach ($columns as $key => $title) {
            $new_columns[$key] = $title;
            
            if ($key === 'title') {
                $new_columns['acecrawl_score'] = 'SEO Score';
                $new_columns['acecrawl_focus'] = 'Focus Keyword';
            }
        }
        
        return $new_columns;
    }
    
    /**
     * Populate admin columns
     */
    public function populate_admin_columns($column, $post_id) {
        switch ($column) {
            case 'acecrawl_score':
                $post = get_post($post_id);
                $score = $this->calculate_seo_score($post);
                $color = $score >= 80 ? 'green' : ($score >= 60 ? 'orange' : 'red');
                echo '<span style="color: ' . esc_attr( $color ) . '; font-weight: bold;">' . esc_html( $score ) . '%</span>';
                break;
                
            case 'acecrawl_focus':
                $focus_keyword = self::get_meta_value($post_id, 'focuskw');
                echo !empty($focus_keyword) ? esc_html($focus_keyword) : '—';
                break;
        }
    }
    
    /**
     * Output head tags (compatibility method)
     */
    public function output_head_tags() {
        // This method exists for compatibility but individual methods handle output
    }
    
    /**
     * Filter title (legacy compatibility)
     */
    public function filter_title($title) {
        if ( ! self::current_request_has_public_metadata() ) {
            return $title;
        }
        // Legacy wp_title support for themes still using it; keep in sync with document_title_parts logic.
        if (is_home() || is_front_page()) {
            $home_title = $this->get_homepage_title();
            if (!empty($home_title)) {
                return $this->sanitize_seo_text($home_title, true);
            }
        }

        if (is_singular()) {
            global $post;
            $seo_title = $this->get_seo_title($post);
            if (!empty($seo_title)) {
                return $this->sanitize_seo_text($seo_title, true);
            }
        }

        if (is_category() || is_tag() || is_tax()) {
            $taxonomy_title = $this->get_taxonomy_title();
            if (!empty($taxonomy_title)) {
                return $this->sanitize_seo_text($taxonomy_title, true);
            }
        }

        if (is_search() || is_archive() || is_author()) {
            $special_title = $this->process_special_page_title();
            if (!empty($special_title)) {
                return $this->sanitize_seo_text($special_title, true);
            }
        }

        return $title;
    }
    
    /**
     * Display migration notices
     */
    public function display_migration_notices() {
        // Check for Yoast SEO data on taxonomy pages
        if ( isset( $_GET['tag_ID'] ) && isset( $_GET['taxonomy'] ) ) {
            $term_id = is_scalar( $_GET['tag_ID'] ) ? absint( wp_unslash( $_GET['tag_ID'] ) ) : 0;
            $taxonomy = sanitize_key( wp_unslash( $_GET['taxonomy'] ) );
            if ( ! $term_id || ! taxonomy_exists( $taxonomy ) || ! current_user_can( 'edit_term', $term_id ) ) {
                return;
            }
            
            $yoast_tax_meta = get_option( 'wpseo_taxonomy_meta', [] );
            if ( isset( $yoast_tax_meta[$taxonomy][$term_id] ) ) {
                // Check if ACE data already exists (indicating migration has happened)
                $migration_check = get_term_meta( $term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', true );
                
                global $wpdb;
                $ace_meta_count = $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key LIKE %s AND meta_value != ''",
                    $term_id,
                    $wpdb->esc_like( ACECRAWL_META_PREFIX ) . '%'
                ));
                
                // Only show notice if Yoast data exists but ACE data doesn't (not migrated yet)
                $has_ace_data = ( !empty( $migration_check ) || $ace_meta_count > 0 );
                
                if ( !$has_ace_data ) {
                    $term = get_term( $term_id, $taxonomy );
                    if ( $term && ! is_wp_error( $term ) ) {
                        echo '<div class="notice notice-info is-dismissible">';
                        echo '<p><strong>Ace SEO:</strong> Yoast SEO data detected for this ' . esc_html( $taxonomy ) . '. ';
                        echo 'The fields below show your existing Yoast data and will be migrated to Ace SEO when you save.</p>';
                        echo '</div>';
                    }
                } else {
                    // Show success notice if migration occurred recently (within last 5 minutes)
                    if ( $has_ace_data && !empty( $migration_check ) && ( time() - $migration_check ) < 300 ) { // 5 minutes
                        $term = get_term( $term_id, $taxonomy );
                        if ( $term && ! is_wp_error( $term ) ) {
                            echo '<div class="notice notice-success is-dismissible">';
                            echo '<p><strong>Ace SEO:</strong> Yoast SEO data for this ' . esc_html( $taxonomy ) . ' has been successfully migrated to ACE SEO!</p>';
                            echo '</div>';
                        }
                    }
                }
            }
        }
    }

    /**
     * Sanitize text for SEO output - removes HTML and handles special characters properly
     *
     * @param string $text The text to sanitize
     * @param bool $is_title Whether this is for a title (more aggressive cleaning)
     * @return string Sanitized text
     */
    /**
     * Full stops stranded by empty placeholders ("Title. . Site") collapse to one. An
     * ellipsis somebody wrote stays as written: "Not every pitch goes to plan..." used to
     * come out ending in a single full stop.
     */
    public static function collapse_stranded_full_stops($text) {
        return preg_replace_callback('/\s*\.\s*(?:\.\s*)+/', static function ($run) {
            return (preg_match('/\.{3,}/', $run[0], $ellipsis) ? $ellipsis[0] : '.') . ' ';
        }, (string) $text);
    }

    private function sanitize_seo_text($text, $is_title = false) {
        if (!is_string($text)) {
            return '';
        }

        // Strip all HTML tags including span tags
        $text = wp_strip_all_tags($text);
        
        // Decode HTML entities properly
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        
        // Clean up WordPress special characters
        $text = wp_specialchars_decode($text, ENT_QUOTES);
        
        // For titles, be more aggressive about cleaning
        if ($is_title) {
            // Remove any remaining problematic characters
            $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
            // Clean up multiple spaces
            $text = preg_replace('/\s+/', ' ', $text);
        }
        
        // Trim whitespace
        $text = trim($text);
        
        return $text;
    }
}

// Initialize the plugin
add_action('plugins_loaded', function() {
    AceCrawlEnhancer::get_instance();
});

// Include activator class
require_once ACECRAWL_PATH . 'includes/class-ace-seo-activator.php';

// Activation hook
register_activation_hook(ACECRAWL_FILE, array('AceCrawlActivator', 'activate'));

// Deactivation hook
register_deactivation_hook(ACECRAWL_FILE, array('AceCrawlDeactivator', 'deactivate'));

// acecrawl-source-only:start
if ( class_exists( 'AceCrawlLegacyNames', false ) ) {
    AceCrawlLegacyNames::boot();
}
// acecrawl-source-only:end
