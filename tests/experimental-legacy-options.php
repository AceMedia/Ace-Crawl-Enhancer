<?php
/**
 * Experimental additive option copy. Not loaded by the release.
 * The explicit mapping is incomplete; dynamic option families and network options
 * require separate reconciliation. Shared AI settings are intentionally excluded.
 * Existing target values always win, and marker-only states require manual review.
 */
defined( 'ABSPATH' ) || exit;
final class AceCrawlExperimentalLegacyOptions {
    /** Only identifiers owned by Crawl. Shared AI options deliberately excluded. */
    const OPTIONS = array(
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
        'ace_seo_version' => 'acecrawl_version',
        'ace_sitemap_cache_version' => 'acecrawl_sitemap_cache_version',
        'ace_sitemap_powertools_legacy_cache_purged' => 'acecrawl_sitemap_legacy_cache_purged',
        'ace_sitemap_powertools_options' => 'acecrawl_sitemap_options',
    );
    /**
     * A marker is written BEFORE a target copy. On crash the next run reports
     * absent target for review instead of resurrecting a deliberately deleted option.
     * Existing target values always win and old values are never deleted.
     */
    public static function run() {
        $out = array( 'copied' => array(), 'matched' => array(), 'conflicts' => array(), 'missing_after_seen' => array() );
        $missing = new stdClass();
        foreach ( self::OPTIONS as $old => $new ) {
            $source = get_option( $old, $missing );
            if ( $source === $missing ) { continue; }
            $marker = 'acecrawl_legacy_option_seen_' . hash( 'sha256', $old );
            $first = add_option( $marker, 1, '', false );
            $target = get_option( $new, $missing );
            if ( $target === $missing && ! $first ) {
                $out['missing_after_seen'][] = $new;
                continue;
            }
            if ( $target === $missing ) {
                if ( add_option( $new, $source, '', false ) ) { $out['copied'][] = $new; continue; }
                $target = get_option( $new, $missing );
            }
            if ( $target !== $missing && serialize( $target ) === serialize( $source ) ) {
                $out['matched'][] = $new;
            } else {
                $out['conflicts'][] = $new;
            }
        }
        return $out;
    }
}
