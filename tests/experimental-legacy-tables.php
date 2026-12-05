<?php
/**
 * Experimental, opt-in legacy table copy. Not loaded by the release.
 * This takes table locks and can block site traffic; use only in disposable tests.
 * Nonempty targets, schema differences, triggers and foreign keys are refused.
 * Old and new data are never merged. A seen marker with an empty destination
 * requires manual review instead of restoring potentially deleted target data.
 * A source write after the locked copy is not synchronised. It is not suitable
 * for production or for use alongside older versions without further design.
 */
defined( 'ABSPATH' ) || exit;
final class AceCrawlExperimentalLegacyTables {
    const TABLES = array(
        'ace_seo_analytics' => 'acecrawl_analytics',
        'ace_seo_redirects' => 'acecrawl_redirects',
        'ace_seo_crawl_errors' => 'acecrawl_crawl_errors',
        'ace_seo_post_hits' => 'acecrawl_post_hits',
        'ace_seo_post_referrers' => 'acecrawl_post_referrers',
        'ace_seo_daily_views' => 'acecrawl_daily_views',
        'ace_retention_jobs' => 'acecrawl_retention_jobs',
        'ace_retention_events' => 'acecrawl_retention_events',
    );
    private static function checked_table( $name ) {
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $name ) ) { throw new RuntimeException( 'Unsafe table name.' ); }
        return $name;
    }
    private static function read_columns( $table ) {
        global $wpdb;
        $rows = $wpdb->get_results( "SHOW FULL COLUMNS FROM `$table`", ARRAY_A );
        if ( $wpdb->last_error || ! is_array( $rows ) || ! $rows ) { throw new RuntimeException( 'Could not inspect table columns.' ); }
        return array_map( static function ( $row ) {
            return array_intersect_key( $row, array_flip( array( 'Field', 'Type', 'Collation', 'Null', 'Default', 'Extra' ) ) );
        }, $rows );
    }
    private static function index_shapes( $table ) {
        global $wpdb;
        $rows = $wpdb->get_results( "SHOW INDEX FROM `$table`", ARRAY_A );
        if ( $wpdb->last_error || ! is_array( $rows ) ) { throw new RuntimeException( 'Could not inspect table indexes.' ); }
        $groups = array();
        foreach ( $rows as $row ) {
            if ( empty( $row['Column_name'] ) ) { throw new RuntimeException( 'Functional indexes require manual review.' ); }
            $name = $row['Key_name'];
            $groups[$name][(int) $row['Seq_in_index']] = array( 'primary' => 'PRIMARY' === $name, 'unique' => (int) $row['Non_unique'] === 0, 'column' => $row['Column_name'], 'sub_part' => $row['Sub_part'], 'sort' => $row['Collation'], 'type' => $row['Index_type'] );
        }
        $shapes = array();
        foreach ( $groups as $group ) { ksort( $group ); $shapes[] = wp_json_encode( array_values( $group ) ); }
        sort( $shapes, SORT_STRING );
        return $shapes;
    }
    private static function table_info( $name ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $name ) ), ARRAY_A );
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not inspect table status.' ); }
        return is_array( $row ) && $row['Name'] === $name ? $row : null;
    }
    /** Copy a specified recognised table; invoke only in a disposable database. */
    public static function copy( $suffix ) {
        global $wpdb;
        if ( ! isset( self::TABLES[$suffix] ) ) { throw new InvalidArgumentException( 'Unknown legacy table.' ); }
        $old = self::checked_table( $wpdb->prefix . $suffix );
        $new = self::checked_table( $wpdb->prefix . self::TABLES[$suffix] );
        $old_info = self::table_info( $old ); $new_info = self::table_info( $new );
        if ( ! $old_info ) { return array( 'status' => 'missing_source' ); }
        if ( ! $new_info ) { return array( 'status' => 'missing_target' ); }
        if ( strcasecmp( $old_info['Engine'], 'InnoDB' ) || strcasecmp( $new_info['Engine'], 'InnoDB' ) ) { return array( 'status' => 'unsupported_engine' ); }
        foreach ( array( $old, $new ) as $table ) {
            $create = $wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N );
            if ( $wpdb->last_error || ! isset( $create[1] ) ) { throw new RuntimeException( 'Could not inspect table creation.' ); }
            if ( stripos( $create[1], 'FOREIGN KEY' ) !== false ) { return array( 'status' => 'foreign_keys' ); }
            if ( preg_match( '/\bCHECK\s*\(/i', $create[1] ) ) { return array( 'status' => 'check_constraints' ); }
            $triggers = $wpdb->get_results( $wpdb->prepare( 'SHOW TRIGGERS LIKE %s', $wpdb->esc_like( $table ) ) );
            if ( $wpdb->last_error || ! is_array( $triggers ) ) { throw new RuntimeException( 'Could not inspect triggers.' ); }
            if ( $triggers ) { return array( 'status' => 'triggers' ); }
        }
        if ( self::read_columns( $old ) !== self::read_columns( $new ) || self::index_shapes( $old ) !== self::index_shapes( $new ) ) { return array( 'status' => 'schema_mismatch' ); }
        $advisory = 'acecrawl-table-' . substr( hash( 'sha256', $wpdb->dbname . ':' . $old ), 0, 40 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $advisory ) ) ) { return array( 'status' => 'busy' ); }
        $locked = false;
        $old_wait = $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
        if ( $wpdb->last_error || ! is_numeric( $old_wait ) ) {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $advisory ) );
            throw new RuntimeException( 'Could not read session lock timeout.' );
        }
        try {
            if ( false === $wpdb->query( 'SET SESSION lock_wait_timeout = 3' ) ) { throw new RuntimeException( 'Could not set a bounded lock timeout.' ); }
            $marker = 'acecrawl_legacy_table_seen_' . hash( 'sha256', $suffix );
            $first = add_option( $marker, 1, '', false );
            if ( false === $wpdb->query( "LOCK TABLES `$old` READ, `$new` WRITE" ) ) { return array( 'status' => 'lock_failed' ); }
            $locked = true;
            // Verify schema again after acquiring metadata/table locks.
            if ( self::read_columns( $old ) !== self::read_columns( $new ) || self::index_shapes( $old ) !== self::index_shapes( $new ) ) { return array( 'status' => 'schema_mismatch' ); }
            $source = $wpdb->get_var( "SELECT COUNT(*) FROM `$old`" );
            if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not count source rows.' ); }
            $target = $wpdb->get_var( "SELECT COUNT(*) FROM `$new`" );
            if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not count target rows.' ); }
            if ( (int) $target > 0 ) { return array( 'status' => 'nonempty_target', 'source_count' => (int) $source, 'target_count' => (int) $target ); }
            if ( ! $first ) { return array( 'status' => 'missing_after_seen', 'source_count' => (int) $source ); }
            if ( ! (int) $source ) { return array( 'status' => 'empty_source' ); }
            $copied = $wpdb->query( "INSERT INTO `$new` SELECT * FROM `$old`" );
            if ( false === $copied ) { throw new RuntimeException( 'Table copy failed; the source remains untouched.' ); }
            return array( 'status' => 'copied', 'source_count' => (int) $source, 'copied_count' => (int) $copied );
        } finally {
            if ( $locked ) { $wpdb->query( 'UNLOCK TABLES' ); }
            $wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', (int) $old_wait ) );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $advisory ) );
        }
    }
}
