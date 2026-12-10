<?php
/**
 * Old-name data recovery for installs from before the acecrawl prefix.
 *
 * Source builds only: scripts/build-release.py leaves compat/ out of the release ZIP, so the
 * wordpress.org plugin never reads or writes the old names. Loaded from the main plugin file,
 * after includes/acecrawl-names.php, through an acecrawl-source-only block.
 */
defined( 'ABSPATH' ) || exit;

/**
 * Automatic recovery hooks every metadata read, so it runs only on a site whose data has not been
 * converted yet (`wp acecrawl convert-data` sets acecrawl_data_converted, and a site with no old data
 * gets it on first run). The reviewed WP-CLI recovery commands stay available on every site.
 */
function acecrawl_recovery_automatic() {
    return ! get_option( 'acecrawl_data_converted' );
}

require_once __DIR__ . '/acecrawl-legacy-dedicated-db.php';
require_once __DIR__ . '/acecrawl-legacy-general-settings.php';
if ( acecrawl_recovery_automatic() ) {
    $acecrawl_general_recovery_status = acecrawl_auto_general_settings();
    if ($acecrawl_general_recovery_status === 'unsupported_cache') { add_action('admin_notices', static function () { if (current_user_can('manage_options')) echo '<div class="notice notice-warning"><p>' . esc_html__('Legacy general settings need review: automatic recovery is deferred while an object-cache drop-in is active.', 'ace-crawl-enhancer') . '</p></div>'; }); }
    elseif ( ! acecrawl_general_defaults_allowed( $acecrawl_general_recovery_status ) && ! in_array( $acecrawl_general_recovery_status, array( 'copied', 'owned_current' ), true ) ) { add_action( 'admin_notices', static function () { if ( current_user_can( 'manage_options' ) ) echo '<div class="notice notice-warning"><p>' . esc_html__( 'Legacy general settings could not be recovered automatically. Review the legacy data before creating new settings.', 'ace-crawl-enhancer' ) . '</p></div>'; } ); }

    /** Hold back automatic writes of the general settings while old settings still await recovery. */
    add_filter( 'acecrawl_allow_automatic_general_options', static function ( $allowed ) {
        if ( $allowed && false === get_option( 'acecrawl_options', false ) ) {
            return acecrawl_general_defaults_allowed( acecrawl_auto_general_settings() );
        }
        return $allowed;
    } );

    /** Old-name robots keys stay effective until that metadata has been converted. */
    add_filter( 'acecrawl_noindex_post_keys', static function ( $keys ) { return array_merge( (array) $keys, array( '_ace_seo_meta-robots-noindex', '_acecrawl_meta-robots-noindex' ) ); } );
    add_filter( 'acecrawl_noindex_post_advanced_keys', static function ( $keys ) { return array_merge( (array) $keys, array( '_ace_seo_meta-robots-adv', '_acecrawl_meta-robots-adv' ) ); } );
    add_filter( 'acecrawl_noindex_term_keys', static function ( $keys ) { return array_merge( (array) $keys, array( '_ace_seo_noindex', '_acecrawl_noindex' ) ); } );
    add_filter( 'acecrawl_nofollow_keys', static function ( $keys ) { return array_merge( (array) $keys, array( '_ace_seo_meta-robots-nofollow', '_acecrawl_meta-robots-nofollow' ) ); } );
    add_filter( 'acecrawl_restrictive_robots', static function ( $robots, $post_id ) { return array_merge( (array) $robots, acecrawl_legacy_restrictive_robots( $post_id ) ); }, 10, 2 );
    add_action( 'admin_init', 'acecrawl_recovery_prepare_analytics_destination' );
}

/** Load the recovery workers and commands; called from includes/plugin-runtime.php. */
function acecrawl_recovery_load_runtime() {
    if ( acecrawl_recovery_automatic() ) {
        require_once __DIR__ . '/acecrawl-legacy-warning.php';
        require_once __DIR__ . '/acecrawl-legacy-title-auto.php';
        require_once __DIR__ . '/acecrawl-legacy-title-worker.php';
        require_once __DIR__ . '/acecrawl-legacy-title-scheduler.php';
        require_once __DIR__ . '/acecrawl-legacy-scalar-auto.php';
        require_once __DIR__ . '/acecrawl-legacy-scalar-worker.php';
        require_once __DIR__ . '/acecrawl-legacy-scalar-scheduler.php';
        AceCrawlLegacyScalarAuto::register();
        require_once __DIR__ . '/acecrawl-legacy-redirect-auto.php';
        require_once __DIR__ . '/acecrawl-legacy-redirect-materialize.php';
        require_once __DIR__ . '/acecrawl-legacy-redirect-worker.php';
        require_once __DIR__ . '/acecrawl-legacy-redirect-scheduler.php';
        AceCrawlLegacyRedirectMaterialize::register();
        AceCrawlLegacyTitleAutoCopy::register();
    }
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        require_once __DIR__ . '/acecrawl-legacy-restore-command.php';
        require_once __DIR__ . '/acecrawl-legacy-restore-option-command.php';
        require_once __DIR__ . '/acecrawl-legacy-restore-table-command.php';
        require_once __DIR__ . '/acecrawl-legacy-restore-daily-command.php';
        require_once __DIR__ . '/acecrawl-legacy-restore-tracker-command.php';
        require_once __DIR__ . '/acecrawl-legacy-batch-command.php';
    }
}

/** Preserve recognised restrictive legacy advanced directives without copying metadata. */
function acecrawl_legacy_restrictive_robots( $post_id ) {
    global $wpdb;
    $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s,%s)",(int)$post_id,'_ace_seo_meta-robots-adv','_acecrawl_meta-robots-adv'),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress postmeta table; ID and both keys are prepared.
    if ($wpdb->last_error || !is_array($rows)) { return array('noindex','nofollow','noarchive','nosnippet','noimageindex'); }
    $allow=array('nofollow','noarchive','nosnippet','noimageindex'); $out=array();
    foreach ($rows as $row) { if ($row['meta_key']!=='_ace_seo_meta-robots-adv') { continue; } foreach (explode(',',(string)$row['meta_value']) as $token) { $token=strtolower(trim($token)); if (in_array($token,$allow,true)) { $out[]=$token; } } }
    return array_values(array_unique($out));
}

/** Prepare an empty recovery destination only for a site with a legacy analytics table. */
function acecrawl_recovery_prepare_analytics_destination() {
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
