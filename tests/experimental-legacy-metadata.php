<?php
/**
 * Experimental, opt-in migration primitive. Not loaded in release builds.
 * It does not exclude third-party writers, persist checkpoints or conflict reports,
 * reconcile edits made after downgrade, cover user/comment metadata, or migrate tables.
 * The grouping query may scan a large table even when the returned batch is small.
 * A first-observation marker with no target requires manual review, including after
 * a crash before copy; it is deliberately never treated as completed automatically.
 */
defined( 'ABSPATH' ) || exit;

final class AceCrawlExperimentalLegacyMetadata {
    /**
     * Process a bounded number of legacy object/key groups for the current site.
     * Cursor is the minimum legacy meta_id in the last group. Old rows remain intact.
     * A conflicting target is reported, never modified. Caller stores cursor only
     * after this method returns and must arrange a later pass to pick up late writes.
     */
    public static function batch( $kind, $cursor = 0, $limit = 100 ) {
        global $wpdb;
        $tables = array(
            'post' => array( $wpdb->postmeta, 'meta_id', 'post_id' ),
            'term' => array( $wpdb->termmeta, 'meta_id', 'term_id' ),
        );
        if ( ! isset( $tables[$kind] ) || $cursor < 0 || $limit < 1 || $limit > 1000 ) {
            throw new InvalidArgumentException( 'Invalid legacy metadata migration arguments.' );
        }
        list( $table, $row_id, $object_id ) = $tables[$kind];
        $lock = 'acecrawl-' . substr( hash( 'sha256', $wpdb->dbname . ':' . $table ), 0, 48 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
            throw new RuntimeException( 'Legacy metadata migration is already running.' );
        }
        try {
            $like = $wpdb->esc_like( '_ace_seo_' ) . '%';
            $groups = $wpdb->get_results( $wpdb->prepare(
                "SELECT `$object_id` AS object_id, meta_key, MIN(`$row_id`) AS first_id FROM `$table` WHERE meta_key LIKE %s GROUP BY `$object_id`, meta_key HAVING MIN(`$row_id`) > %d ORDER BY first_id LIMIT %d",
                $like, $cursor, $limit
            ) );
            if ( null === $groups || $wpdb->last_error ) { throw new RuntimeException( 'Cannot enumerate legacy metadata.' ); }
            $out = array( 'cursor' => (int) $cursor, 'copied' => 0, 'matched' => 0, 'conflicts' => array(), 'missing_after_seen' => array() );
            foreach ( $groups as $group ) {
                $old = (string) $group->meta_key;
                if ( 0 !== strpos( $old, '_ace_seo_' ) ) { throw new RuntimeException( 'Unexpected metadata key.' ); }
                $new = '_acecrawl_' . substr( $old, strlen( '_ace_seo_' ) );
                $id = (int) $group->object_id;
                // Record first observation before a copy; after a crash or deliberate deletion,
                // an absent new key requires review instead of resurrecting the old value.
                $marker = 'acecrawl_legacy_meta_seen_' . hash( 'sha256', $kind . ':' . $id . ':' . $old );
                $first = add_option( $marker, 1, '', false );
                $values = static function ( $key ) use ( $wpdb, $table, $object_id, $id ) {
                    $rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM `$table` WHERE `$object_id` = %d AND meta_key = %s", $id, $key ) );
                    if ( $wpdb->last_error ) { throw new RuntimeException( 'Cannot read metadata values.' ); }
                    sort( $rows, SORT_STRING );
                    return $rows;
                };
                $original = $values( $old );
                $existing = $values( $new );
                if ( ! $existing && ! $first ) {
                    $out['missing_after_seen'][] = array( 'kind' => $kind, 'object_id' => $id, 'key' => $old );
                    $out['cursor'] = (int) $group->first_id;
                    continue;
                }
                if ( ! $existing ) {
                    // A single statement copies every value for this key only if no target exists.
                    $sql = $wpdb->prepare( "INSERT INTO `$table` (`$object_id`, meta_key, meta_value) SELECT src.`$object_id`, %s, src.meta_value FROM `$table` AS src WHERE src.`$object_id` = %d AND src.meta_key = %s AND NOT EXISTS (SELECT 1 FROM `$table` AS dst WHERE dst.`$object_id` = %d AND dst.meta_key = %s)", $new, $id, $old, $id, $new );
                    if ( false === $wpdb->query( $sql ) ) { throw new RuntimeException( 'Cannot copy metadata values.' ); }
                    $existing = $values( $new );
                    if ( 'post' === $kind ) { clean_post_cache( $id ); }
                    wp_cache_delete( $id, $kind . '_meta' );
                    if ( $existing === $original ) { ++$out['copied']; }
                } elseif ( $existing === $original ) {
                    ++$out['matched'];
                }
                if ( $existing !== $original ) { $out['conflicts'][] = array( 'kind' => $kind, 'object_id' => $id, 'key' => $old ); }
                $out['cursor'] = (int) $group->first_id;
            }
            $out['more'] = count( $groups ) === (int) $limit;
            return $out;
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }
}
