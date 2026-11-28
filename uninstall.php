<?php
/**
 * Uninstall functionality for Ace Crawl Enhancer
 * This file is called when the plugin is deleted from WordPress admin
 * 
 * @package AceCrawlEnhancer
 * @version 1.0.0
 */

// If uninstall not called from WordPress, then exit
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/**
 * Clean up plugin data on uninstall
 * Note: We preserve Yoast-compatible meta data so users can switch back or to other Yoast-compatible plugins
 */
class AceCrawlUninstaller {
    
    /**
     * Run uninstall process
     */
    public static function uninstall() {
        if ( is_multisite() ) {
            $offset = 0;
            do {
                $ids = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ) );
                foreach ( $ids as $id ) {
                    switch_to_blog( (int) $id );
                    try {
                        self::remove_site_data();
                    } finally {
                        restore_current_blog();
                    }
                }
                $offset += count( $ids );
            } while ( count( $ids ) === 100 );
        } else {
            self::remove_site_data();
        }
    }

    private static function remove_site_data() {
        self::remove_options();
        self::clean_transients();
        self::remove_custom_tables();
        foreach ( (array) _get_cron_array() as $events ) {
            foreach ( $events as $hook => $instances ) {
                if ( 0 === strpos( (string) $hook, 'acecrawl_' ) ) {
                    wp_unschedule_hook( $hook );
                }
            }
        }
        self::remove_sitemap_store();
        // SEO post metadata and shared AI service settings are deliberately retained.
        delete_option( 'rewrite_rules' );
    }

    /**
     * Remove the cached sitemap generations from uploads. They are rebuilt from the database
     * on demand, so nothing is lost. A store moved elsewhere with the
     * acecrawl_sitemap_generation_dir filter belongs to the host and is left alone.
     */
    private static function remove_sitemap_store() {
        $uploads = wp_upload_dir( null, false );
        if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        if ( ! WP_Filesystem() ) {
            return;
        }

        global $wp_filesystem;
        foreach ( array( 'ace-crawl-enhancer', 'ace-sitemaps' ) as $folder ) {
            $path = trailingslashit( $uploads['basedir'] ) . $folder;
            if ( $wp_filesystem->is_dir( $path ) ) {
                $wp_filesystem->delete( $path, true );
            }
        }
    }

    /**
     * Remove plugin options from database
     */
    private static function remove_options() {
        $options_to_remove = array(
            'acecrawl_settings',
            'acecrawl_social_settings', 
            'acecrawl_advanced_settings',
            'acecrawl_compatibility_settings',
            'acecrawl_version',
            'acecrawl_activation_date',
            'acecrawl_options',
            'acecrawl_db_optimized',
            'acecrawl_db_optimization_results',
            'acecrawl_db_optimization_pending',
            'acecrawl_db_optimization_scheduled',
            'acecrawl_optimization_progress',
            'acecrawl_performance_monitoring',
            'acecrawl_sitemap_options',
            'acecrawl_hits_db_version',
            'acecrawl_whitehat_options',
            'acecrawl_sitemap_purge_notice',
            'acecrawl_sitemap_large_site_notice',
            'acecrawl_sitemap_legacy_cache_purged',
            'acecrawl_sitemap_cache_version'
        );
        
        global $wpdb;
        // This includes disposable acecrawl_sitemap_lease_ options on each site.
        foreach ( array( 'acecrawl_' ) as $prefix ) {
            $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
            $options_to_remove = array_merge( $options_to_remove, $names );
        }
        foreach ( array_unique( $options_to_remove ) as $option ) {
            delete_option( $option );
        }
    }
    
    /**
     * Clean up transients created by the plugin
     */
    private static function clean_transients() {
        global $wpdb;
        
        foreach ( array( 'acecrawl_' ) as $prefix ) {
            $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_' . $prefix ) . '%' ) );
            foreach ( $names as $name ) {
                delete_transient( substr( $name, strlen( '_transient_' ) ) );
            }
        }
    }
    
    /**
     * Remove custom database tables
     */
    private static function remove_custom_tables() {
        global $wpdb;
        
        // If we had custom tables for analytics, sitemaps, etc.
        $tables_to_remove = array(
            $wpdb->prefix . 'acecrawl_analytics',
            $wpdb->prefix . 'acecrawl_redirects',
            $wpdb->prefix . 'acecrawl_crawl_errors',
            $wpdb->prefix . 'acecrawl_post_hits',
            $wpdb->prefix . 'acecrawl_post_referrers',
            $wpdb->prefix . 'acecrawl_daily_views',
            $wpdb->prefix . 'acecrawl_retention_jobs',
            $wpdb->prefix . 'acecrawl_retention_events'
        );
        // acecrawl-source-only:start
        // A source install that never ran `wp acecrawl convert-names` still has its tables under the old names.
        foreach ( array( 'ace_seo_analytics', 'ace_seo_redirects', 'ace_seo_crawl_errors', 'ace_seo_post_hits', 'ace_seo_post_referrers', 'ace_seo_daily_views', 'ace_retention_jobs', 'ace_retention_events' ) as $old_table ) {
            $tables_to_remove[] = $wpdb->prefix . $old_table;
        }
        // acecrawl-source-only:end
        
        foreach ( $tables_to_remove as $table ) {
            $wpdb->query( "DROP TABLE IF EXISTS {$table}" );
        }
    }
    
}

// Run the uninstaller.
AceCrawlUninstaller::uninstall();
