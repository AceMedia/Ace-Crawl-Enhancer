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
        self::remove_sitemap_leases();
        self::clean_transients();
        foreach ( (array) _get_cron_array() as $events ) {
            foreach ( $events as $hook => $instances ) {
                if ( 0 === strpos( (string) $hook, 'acecrawl_' ) ) {
                    wp_unschedule_hook( $hook );
                }
            }
        }
        self::remove_sitemap_store();
        // Retain all settings, SEO metadata, redirects, analytics and retention data for reinstallation.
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

    /** Release only the disposable sitemap coordination keys. */
    private static function remove_sitemap_leases() {
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( 'acecrawl_sitemap_lease_' ) . '%'
        ) );
        foreach ( $names as $name ) {
            delete_option( $name );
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
    
}

// Run the uninstaller.
AceCrawlUninstaller::uninstall();
