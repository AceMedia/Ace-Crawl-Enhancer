<?php
/**
 * Experimental additive cron copy. Not loaded by the release.
 * Old events remain, so a companion listening to old hooks could execute alongside
 * a copied event. Ownership/load-order policy and overlapping writers are unproven.
 * Unknown hooks and schedules are intentionally left alone.
 */
defined( 'ABSPATH' ) || exit;
final class AceCrawlExperimentalLegacyCron {
    const HOOKS = array(
        'ace_seo_cleanup_analytics' => 'acecrawl_cleanup_analytics',
        'ace_seo_daily_performance_check' => 'acecrawl_daily_performance_check',
        'ace_seo_digest' => 'acecrawl_digest',
        'ace_seo_generate_sitemap' => 'acecrawl_generate_sitemap',
        'ace_seo_optimize_database' => 'acecrawl_optimize_database',
        'ace_seo_orphan_daily' => 'acecrawl_orphan_daily',
        'ace_seo_orphan_scan' => 'acecrawl_orphan_scan',
        'ace_sitemap_regenerate' => 'acecrawl_sitemap_regenerate',
        'ace_seo_tracking_check' => 'acecrawl_tracking_check',
        'ace_seo_trending_weekly' => 'acecrawl_trending_weekly',
    );
    const SCHEDULES = array( 'ace_seo_four_weeks' => 'acecrawl_four_weeks' );
    /** Copy only known events, leaving old schedules in place for rollback. */
    public static function run() {
        $out = array( 'copied' => array(), 'matched' => array(), 'conflicts' => array(), 'unsupported' => array(), 'missing_after_seen' => array() );
        $cron = _get_cron_array();
        $schedules = wp_get_schedules();
        foreach ( is_array( $cron ) ? $cron : array() as $timestamp => $hooks ) {
            foreach ( $hooks as $old => $events ) {
                if ( ! isset( self::HOOKS[$old] ) ) { continue; }
                $new = self::HOOKS[$old];
                foreach ( $events as $event ) {
                    $args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
                    $schedule = $event['schedule'] ?? false;
                    $new_schedule = self::SCHEDULES[$schedule] ?? $schedule;
                    $label = array( 'hook' => $old, 'timestamp' => (int) $timestamp );
                    if ( $schedule && ( ! isset( $schedules[$new_schedule]['interval'], $event['interval'] ) || (int) $schedules[$new_schedule]['interval'] !== (int) $event['interval'] ) ) {
                        $out['unsupported'][] = $label; continue;
                    }
                    $marker = 'acecrawl_legacy_cron_seen_' . hash( 'sha256', $old . ':' . $timestamp . ':' . serialize( $args ) );
                    $first = add_option( $marker, 1, '', false );
                    $exact = wp_get_scheduled_event( $new, $args, (int) $timestamp );
                    if ( $exact ) {
                        if ( $exact->schedule === $new_schedule && ( ! $schedule || (int) $exact->interval === (int) $event['interval'] ) ) { $out['matched'][] = $label; }
                        else { $out['conflicts'][] = $label; }
                        continue;
                    }
                    if ( wp_next_scheduled( $new, $args ) ) { $out['conflicts'][] = $label; continue; }
                    if ( ! $first ) { $out['missing_after_seen'][] = $label; continue; }
                    $result = $schedule ? wp_schedule_event( (int) $timestamp, $new_schedule, $new, $args, true ) : wp_schedule_single_event( (int) $timestamp, $new, $args, true );
                    if ( is_wp_error( $result ) || ! $result ) { $out['unsupported'][] = $label; }
                    else { $out['copied'][] = $label; }
                }
            }
        }
        return $out;
    }
}
