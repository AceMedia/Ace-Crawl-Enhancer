<?php
/**
 * Experimental metadata API bridge, never loaded by the release.
 * A site-specific mode is required and must only be set after conflict-free review.
 * Direct SQL, meta_query and writes made before bridge registration are not covered.
 * Preserved rows on the opposite prefix can become stale after an upgrade/downgrade.
 */
defined( 'ABSPATH' ) || exit;
final class AceCrawlExperimentalLegacyApiBridge {
    /** Map the other plugin-owned prefix to the site's explicitly selected prefix. */
    private static function key( $key ) {
        if ( ! is_string( $key ) ) { return ''; }
        $mode = get_option( 'acecrawl_experimental_metadata_mode', '' );
        $from = 'legacy' === $mode ? '_acecrawl_' : ( 'current' === $mode ? '_ace_seo_' : '' );
        $to = 'legacy' === $mode ? '_ace_seo_' : ( 'current' === $mode ? '_acecrawl_' : '' );
        if ( '' === $from || 0 !== strpos( $key, $from ) ) { return ''; }
        return $to . substr( $key, strlen( $from ) );
    }
    public static function register() {
        foreach ( array( 'post', 'term' ) as $type ) {
            add_filter( "get_{$type}_metadata", static function ( $check, $id, $key, $single ) use ( $type ) {
                if ( null !== $check || '' === ( $mapped = self::key( $key ) ) ) { return $check; }
                $values = get_metadata_raw( $type, $id, $mapped, false );
                if ( ! is_array( $values ) || ! $values ) { return $single ? '' : array(); }
                return $single ? array( $values[0] ) : $values;
            }, 10, 4 );
            add_filter( "update_{$type}_metadata", static function ( $check, $id, $key, $value, $previous ) use ( $type ) {
                if ( null !== $check || '' === ( $mapped = self::key( $key ) ) ) { return $check; }
                return update_metadata( $type, $id, $mapped, $value, $previous );
            }, 10, 5 );
            add_filter( "add_{$type}_metadata", static function ( $check, $id, $key, $value, $unique ) use ( $type ) {
                if ( null !== $check || '' === ( $mapped = self::key( $key ) ) ) { return $check; }
                return add_metadata( $type, $id, $mapped, $value, $unique );
            }, 10, 5 );
            add_filter( "delete_{$type}_metadata", static function ( $check, $id, $key, $value, $all ) use ( $type ) {
                if ( null !== $check || '' === ( $mapped = self::key( $key ) ) ) { return $check; }
                return delete_metadata( $type, $id, $mapped, $value, $all );
            }, 10, 5 );
        }
    }
}
