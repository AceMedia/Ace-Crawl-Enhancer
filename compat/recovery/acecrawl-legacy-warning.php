<?php
/** Detect legacy Crawl data that the release cannot yet read. No migration is performed. */
defined( 'ABSPATH' ) || exit;

/** Read-only indicators for the current site. A converted marker does not hide stranded data. */
function acecrawl_legacy_data_status() {
    global $wpdb;
    $status = array( 'settings' => false, 'metadata' => false, 'tables' => false, 'scheduled' => false, 'inspection_error' => false );
    // Compare only known Crawl-owned option names. Old rows may be retained for rollback,
    // so a conversion marker alone does not prove every setting was copied successfully.
    $option_names = array(
        'ace_retention_queue_schema' => 'acecrawl_retention_queue_schema',
        'ace_seo_activation_date' => 'acecrawl_activation_date',
        'ace_seo_advanced_settings' => 'acecrawl_advanced_settings',
        'ace_seo_db_optimization_pending' => 'acecrawl_db_optimization_pending',
        'ace_seo_db_optimization_results' => 'acecrawl_db_optimization_results',
        'ace_seo_db_optimization_scheduled' => 'acecrawl_db_optimization_scheduled',
        'ace_seo_db_optimized' => 'acecrawl_db_optimized',
        'ace_seo_digest_latest' => 'acecrawl_digest_latest',
        'ace_seo_optimization_progress' => 'acecrawl_optimization_progress',
        'ace_seo_options' => 'acecrawl_options',
        'ace_seo_orphan_scan_progress' => 'acecrawl_orphan_scan_progress',
        'ace_seo_retention_actions_log' => 'acecrawl_retention_actions_log',
        'ace_seo_retention_options' => 'acecrawl_retention_options',
        'ace_seo_retention_progress' => 'acecrawl_retention_progress',
        'ace_seo_settings' => 'acecrawl_settings',
        'ace_seo_social_settings' => 'acecrawl_social_settings',
        'ace_seo_timing_suggestions' => 'acecrawl_timing_suggestions',
        'ace_seo_tracking_alerts' => 'acecrawl_tracking_alerts',
        'ace_seo_trending_latest' => 'acecrawl_trending_latest',
        'ace_sitemap_cache_version' => 'acecrawl_sitemap_cache_version',
        'ace_sitemap_powertools_legacy_cache_purged' => 'acecrawl_sitemap_legacy_cache_purged',
        'ace_sitemap_powertools_options' => 'acecrawl_sitemap_options',
    );
    $cases = array(); $args = array();
    foreach ( $option_names as $old => $new ) { $cases[] = 'WHEN %s THEN %s'; $args[] = $old; $args[] = $new; }
    $placeholders = implode( ', ', array_fill( 0, count( $option_names ), '%s' ) );
    $args = array_merge( $args, array_keys( $option_names ) );
    $case_sql = implode( ' ', $cases );
    $sql = "SELECT legacy_row.option_id FROM {$wpdb->options} legacy_row LEFT JOIN {$wpdb->options} new_row ON new_row.option_name = CASE legacy_row.option_name {$case_sql} END WHERE legacy_row.option_name IN ({$placeholders}) AND (new_row.option_id IS NULL OR BINARY legacy_row.option_value <> BINARY new_row.option_value) LIMIT 1";
    // CASE and IN fragments are made exclusively from %s placeholders; the known option names are all prepared.
    $status['settings'] = (bool) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- All option names are prepared placeholders.
    if ( $wpdb->last_error ) { $status['inspection_error'] = true; }
    $prefix = $wpdb->esc_like( '_ace_seo_' ) . '%';
    foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
        $found = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$table} WHERE meta_key LIKE %s LIMIT 1", $prefix ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( $wpdb->last_error ) { $status['inspection_error'] = true; }
        if ( $found ) { $status['metadata'] = true; break; }
    }
    foreach ( array( 'ace_seo_redirects', 'ace_seo_analytics', 'ace_seo_crawl_errors', 'ace_seo_post_hits', 'ace_seo_post_referrers', 'ace_seo_daily_views', 'ace_retention_jobs', 'ace_retention_events' ) as $suffix ) {
        $name = $wpdb->prefix . $suffix;
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( $wpdb->last_error ) { $status['inspection_error'] = true; }
        if ( $name === $found ) { $status['tables'] = true; break; }
    }
    if ( function_exists( '_get_cron_array' ) ) {
        $known = array( 'ace_seo_cleanup_analytics', 'ace_seo_daily_performance_check', 'ace_seo_digest', 'ace_seo_generate_sitemap', 'ace_seo_optimize_database', 'ace_seo_orphan_daily', 'ace_seo_orphan_scan', 'ace_sitemap_regenerate', 'ace_seo_tracking_check', 'ace_seo_trending_weekly' );
        $cron = _get_cron_array();
        foreach ( is_array( $cron ) ? $cron : array() as $hooks ) {
            if ( ! is_array( $hooks ) ) { $status['inspection_error'] = true; continue; }
            foreach ( $known as $hook ) {
                if ( isset( $hooks[$hook] ) ) { $status['scheduled'] = true; break 2; }
            }
        }
    }
    return $status;
}

/** True if a known indicator or a failed inspection needs administrator attention. */
function acecrawl_has_unconverted_legacy_data() {
    return in_array( true, acecrawl_legacy_data_status(), true );
}

/** Alert administrators without altering or deleting the old data. */
function acecrawl_legacy_data_admin_notice() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $status = acecrawl_legacy_data_status();
    if ( ! in_array( true, $status, true ) ) { return; }
    $labels = array(
        'settings' => __( 'settings', 'ace-crawl-enhancer' ),
        'metadata' => __( 'SEO metadata', 'ace-crawl-enhancer' ),
        'tables' => __( 'plugin tables', 'ace-crawl-enhancer' ),
        'scheduled' => __( 'scheduled jobs', 'ace-crawl-enhancer' ),
    );
    $found = array();
    foreach ( $labels as $key => $label ) { if ( $status[$key] ) { $found[] = $label; } }
    echo '<div class="notice notice-warning"><p>' . esc_html__( 'Ace Crawl Enhancer found data from an older version or could not complete its compatibility check. This release may not display or use that data. Keep a backup and avoid relying on this release until compatibility is resolved.', 'ace-crawl-enhancer' ) . '</p>';
    if ( $found ) {
        /* translators: %s: categories of old plugin data detected. */
        echo '<p>' . esc_html( sprintf( __( 'Detected: %s.', 'ace-crawl-enhancer' ), implode( ', ', $found ) ) ) . '</p>';
    }
    if ( $status['metadata'] ) { echo '<p>' . esc_html__( 'For safety, noindex, nofollow and recognised restrictive legacy robots directives remain effective until the older metadata is reviewed.', 'ace-crawl-enhancer' ) . '</p>'; }
    if ( $status['metadata'] ) { echo '<p>' . esc_html__( 'Post titles may be restored automatically. Older plugins that continue to write legacy title fields will not update restored titles; update those plugins and review affected titles.', 'ace-crawl-enhancer' ) . '</p>'; }
    if ( $status['inspection_error'] ) { echo '<p>' . esc_html__( 'The compatibility check could not inspect all data. Check the database logs.', 'ace-crawl-enhancer' ) . '</p>'; }
    echo '</div>';
}
add_action( 'admin_notices', 'acecrawl_legacy_data_admin_notice' );
