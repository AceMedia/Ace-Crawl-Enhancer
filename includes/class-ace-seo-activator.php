<?php
/**
 * Plugin activation and deactivation hooks
 * 
 * @package AceCrawlEnhancer
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Activation handler
 */
class AceCrawlActivator {
    
    /**
     * Run on plugin activation
     */
    public static function activate( $network_wide = false ) {
        if ( is_multisite() && $network_wide ) {
            self::for_each_site( array( __CLASS__, 'activate' ) );
            return;
        }
        // Check WordPress version
        if ( ! self::check_requirements() ) {
            return;
        }
        
        // Recover old-only presentation settings for each site before defaults are seeded.
        $recovery_status = acecrawl_auto_general_settings();

        // Do not create an apparent user-owned value while recovery is deferred.
        self::set_default_options( acecrawl_general_defaults_allowed( $recovery_status ) );

        // Tune sitemap defaults for large sites.
        self::maybe_configure_sitemap_defaults();
        
        // Create necessary database tables
        self::create_tables();
        
        // Schedule database optimization for background processing
        self::schedule_database_optimization();
        
        // Add sitemap powertools rewrites if available
        if ( function_exists( 'acecrawl_sitemap_add_rewrite_rules' ) ) {
            acecrawl_sitemap_add_rewrite_rules();
        }

        // Schedule any cron jobs
        self::schedule_events();
        
        // Set activation flag
        update_option( 'acecrawl_activation_date', current_time( 'mysql' ), false );
        update_option( 'acecrawl_version', ACECRAWL_VERSION, false );
    }
    
    /** Run a lifecycle operation for every site, restoring the caller's site. */
    public static function for_each_site( $callback ) {
        $offset = 0;
        do {
            $ids = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ) );
            foreach ( $ids as $id ) {
                switch_to_blog( (int) $id );
                try {
                    call_user_func( $callback, false );
                } finally {
                    restore_current_blog();
                }
            }
            $offset += count( $ids );
        } while ( count( $ids ) === 100 );
    }

    /** Initialise a new site only when this plugin is network active. */
    public static function initialize_site( $site ) {
        $active = (array) get_site_option( 'active_sitewide_plugins', array() );
        if ( ! isset( $active[ ACECRAWL_BASENAME ] ) ) {
            return;
        }
        switch_to_blog( (int) $site->blog_id );
        try {
            self::activate();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Check if requirements are met
     */
    private static function check_requirements() {
        global $wp_version;
        
        // Check WordPress version
        if ( version_compare( $wp_version, '6.0', '<' ) ) {
            deactivate_plugins( ACECRAWL_BASENAME );
            wp_die( 
                esc_html__( 'Ace SEO requires WordPress 6.0 or higher.', 'ace-crawl-enhancer' ),
                esc_html__( 'Plugin Activation Error', 'ace-crawl-enhancer' ),
                array( 'back_link' => true )
            );
            return false;
        }
        
        // Check PHP version
        if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
            deactivate_plugins( ACECRAWL_BASENAME );
            wp_die( 
                esc_html__( 'Ace SEO requires PHP 7.4 or higher.', 'ace-crawl-enhancer' ),
                esc_html__( 'Plugin Activation Error', 'ace-crawl-enhancer' ),
                array( 'back_link' => true )
            );
            return false;
        }
        
        return true;
    }
    
    /**
     * Set default plugin options
     */
    private static function set_default_options( $seed_unified_options = true ) {
        // Unified settings structure
        if ( $seed_unified_options && ! get_option( 'acecrawl_options' ) ) {
            $default_options = array(
                'general' => array(
                    'separator' => '|',
                    'site_name' => get_bloginfo( 'name' ),
                    'home_title' => '',
                    'home_description' => get_bloginfo( 'description' ),
                ),
                'social' => array(
                    'facebook_app_id' => '',
                    'twitter_username' => '',
                    'default_image' => '',
                ),
                'advanced' => array(
                    'clean_permalinks' => 0,
                ),
                'ai' => array(
                    'openai_api_key' => '',
                    'ai_content_analysis' => 0,
                    'ai_keyword_suggestions' => 0,
                    'ai_content_optimization' => 0,
                    'ai_web_search' => 0,
                ),
                'performance' => array(
                    'pagespeed_api_key' => '',
                    'pagespeed_monitoring' => 0,
                    'pagespeed_alerts' => 0,
                    'core_web_vitals' => 1,
                ),
            );
            update_option( 'acecrawl_options', $default_options );
        }
        
        // Legacy settings for backward compatibility
        if ( ! get_option( 'acecrawl_settings' ) ) {
            $default_settings = array(
                'site_name' => get_bloginfo( 'name' ),
                'site_description' => get_bloginfo( 'description' ),
                'separator' => '-',
                'schema_enabled' => true,
                'conflict_detection' => true
            );
            update_option( 'acecrawl_settings', $default_settings );
        }
        
        // Social settings
        if ( ! get_option( 'acecrawl_social_settings' ) ) {
            $social_settings = array(
                'og_enabled' => true,
                'twitter_enabled' => true,
                'default_og_image' => '',
                'facebook_app_id' => '',
                'twitter_username' => '',
                'twitter_card_type' => 'summary_large_image'
            );
            update_option( 'acecrawl_social_settings', $social_settings );
        }
        
        // Advanced settings  
        if ( ! get_option( 'acecrawl_advanced_settings' ) ) {
            $advanced_settings = array(
                'noindex_empty_categories' => true,
                'noindex_paginated_pages' => false,
                'force_rewrite_titles' => true,
                'disable_attachment_pages' => true,
                'redirect_attachment_urls' => true,
                'clean_head' => true
            );
            update_option( 'acecrawl_advanced_settings', $advanced_settings );
        }
    }

    private static function maybe_configure_sitemap_defaults() {
        if ( ! function_exists( 'wp_count_posts' ) ) {
            return;
        }

        $counts = wp_count_posts( 'post' );
        $published = isset( $counts->publish ) ? (int) $counts->publish : 0;
        $threshold = (int) apply_filters( 'acecrawl_sitemap_large_site_threshold', 1000 );

        if ( $published < $threshold ) {
            return;
        }

        $options = get_option( 'acecrawl_sitemap_options' );
        if ( ! is_array( $options ) ) {
            $options = array();
        }

        if ( array_key_exists( 'enable_index_lastmod', $options ) ) {
            return;
        }

        if ( function_exists( 'acecrawl_sitemap_default_options' ) ) {
            $options = array_merge( acecrawl_sitemap_default_options(), $options );
        }

        $options['enable_index_lastmod'] = 0;
        update_option( 'acecrawl_sitemap_options', $options );
        update_option( 'acecrawl_sitemap_large_site_notice', 1, false );
    }
    
    /**
     * Create necessary database tables
     */
    private static function create_tables() {
        global $wpdb;
        
        $charset_collate = $wpdb->get_charset_collate();
        
        // Analytics table for tracking SEO performance
        $analytics_table = $wpdb->prefix . ACECRAWL_TABLE_PREFIX . 'analytics';
        $analytics_sql = "CREATE TABLE $analytics_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            date_recorded datetime DEFAULT CURRENT_TIMESTAMP,
            seo_score int(3) DEFAULT 0,
            readability_score int(3) DEFAULT 0,
            focus_keyword varchar(255) DEFAULT '',
            title_length int(3) DEFAULT 0,
            description_length int(3) DEFAULT 0,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY date_recorded (date_recorded)
        ) $charset_collate;";
        
        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $analytics_sql );
    }
    
    /** Prepare an empty recovery destination only for a site with a legacy analytics table. */
    public static function maybe_prepare_legacy_analytics_destination() {
        if ( ! current_user_can( 'manage_options' ) || get_option( 'acecrawl_analytics_destination_checked', false ) ) { return; }
        global $wpdb;
        $old = $wpdb->prefix . 'ace_seo_analytics';
        $current = $wpdb->prefix . ACECRAWL_TABLE_PREFIX . 'analytics';
        $old_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) );
        if ( $wpdb->last_error || $old_found !== $old ) { return; }
        $current_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $current ) ) );
        if ( $wpdb->last_error ) { return; }
        if ( $current_found !== $current ) {
            if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $current ) ) { return; }
            $charset_collate = $wpdb->get_charset_collate();
            // IF NOT EXISTS never alters a destination created concurrently by another process.
            $created = $wpdb->query( "CREATE TABLE IF NOT EXISTS `{$current}` (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                post_id bigint(20) NOT NULL,
                date_recorded datetime DEFAULT CURRENT_TIMESTAMP,
                seo_score int(3) DEFAULT 0,
                readability_score int(3) DEFAULT 0,
                focus_keyword varchar(255) DEFAULT '',
                title_length int(3) DEFAULT 0,
                description_length int(3) DEFAULT 0,
                PRIMARY KEY (id), KEY post_id (post_id), KEY date_recorded (date_recorded)
            ) {$charset_collate}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier is restricted above; charset is generated by wpdb.
            if ( false === $created || $wpdb->last_error ) { return; }
            $current_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $current ) ) );
            if ( $wpdb->last_error || $current_found !== $current ) { return; }
        }
        // Never copy legacy rows and do not recreate the table after deliberate deletion.
        update_option( 'acecrawl_analytics_destination_checked', 1, false );
    }

    /**
     * Schedule database optimization for background processing
     */
    private static function schedule_database_optimization() {
        // Schedule immediate background optimization
        if ( ! wp_next_scheduled( 'acecrawl_optimize_database' ) ) {
            // Schedule for 30 seconds from now to allow activation to complete
            wp_schedule_single_event( time() + 30, 'acecrawl_optimize_database' );
            
            // Set a flag that optimization is pending
            update_option( 'acecrawl_db_optimization_pending', true, false );
            update_option( 'acecrawl_db_optimization_scheduled', current_time( 'mysql' ), false );
        }
    }
    
    /**
     * Optimize database performance with indexes (background task)
     */
    private static function optimize_database() {
        // Include the database optimizer
        if ( file_exists( ACECRAWL_PATH . 'includes/database/class-database-optimizer.php' ) ) {
            require_once ACECRAWL_PATH . 'includes/database/class-database-optimizer.php';
            
            if ( class_exists( 'AceCrawl_Database_Optimizer' ) ) {
                $optimizer = new AceCrawl_Database_Optimizer();
                $results = $optimizer->create_indexes();
                
                // Log the optimization results
                if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
                    error_log( 'ACE SEO Background: Database optimization completed - ' . print_r( $results, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, WordPress.PHP.DevelopmentFunctions.error_log_print_r -- diagnostic output, written only when WP_DEBUG_LOG is on.
                }
                
                // Clear pending flag and store completion status
                delete_option( 'acecrawl_db_optimization_pending' );
                update_option( 'acecrawl_db_optimized', current_time( 'mysql' ), false );
                update_option( 'acecrawl_db_optimization_results', $results, false );
            }
        }
    }
    
    /**
     * Schedule cron events
     */
    private static function schedule_events() {
        // Cleanup legacy cron hooks removed from the plugin.
        wp_clear_scheduled_hook( 'acecrawl_generate_sitemap' );
        wp_clear_scheduled_hook( 'acecrawl_cleanup_analytics' );

        // The runtime owns the public background optimisation callback.
    }
}

/**
 * Deactivation handler
 */
class AceCrawlDeactivator {
    
    /**
     * Run on plugin deactivation
     */
    public static function deactivate( $network_wide = false ) {
        if ( is_multisite() && $network_wide ) {
            AceCrawlActivator::for_each_site( array( __CLASS__, 'deactivate' ) );
            return;
        }
        // Clear scheduled events
        self::clear_scheduled_events();
        
        // Flush rewrite rules
        // Soft flush only this site's rewrite rules; shared caches belong to their owners.
        flush_rewrite_rules( false );
    }
    
    /**
     * Clear scheduled cron events
     */
    private static function clear_scheduled_events() {
        foreach ( (array) _get_cron_array() as $events ) {
            foreach ( $events as $hook => $instances ) {
                if ( preg_match( '/^ace_(?:seo|sitemap|retention)_/', $hook ) ) {
                    wp_unschedule_hook( $hook );
                }
            }
        }
        
        // Stop bounded legacy-recovery workers; keep cursors and ownership markers for reactivation.
        foreach ( array( 'acecrawl_auto_title_batch', 'acecrawl_auto_redirect_batch', 'acecrawl_auto_scalar_batch' ) as $hook ) {
            wp_clear_scheduled_hook( $hook );
        }
        delete_transient( 'acecrawl_auto_title_schedule_check_v1' );
        delete_transient( 'acecrawl_auto_redirect_schedule_check_v1' );
        delete_transient( 'acecrawl_auto_scalar_schedule_check_v1' );

        // Clear optimization flags
        delete_option( 'acecrawl_db_optimization_pending' );
    }
}

add_action( 'wp_initialize_site', array( 'AceCrawlActivator', 'initialize_site' ), 200 );
