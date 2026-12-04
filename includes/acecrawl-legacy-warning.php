<?php
/** Detect legacy Crawl data that the release cannot yet read. No migration is performed. */
defined( 'ABSPATH' ) || exit;

/** True if an unconverted site still contains known legacy plugin data. */
function acecrawl_has_unconverted_legacy_data() {
	global $wpdb;
	if ( get_option( 'acecrawl_data_converted', false ) ) {
		return false;
	}
	// A legacy version or settings option is a strong signal, but legacy metadata can exist without it.
	foreach ( array( 'ace_seo_version', 'ace_seo_options', 'ace_seo_settings', 'ace_sitemap_powertools_options' ) as $name ) {
		if ( false !== get_option( $name, false ) ) {
			return true;
		}
	}
	$prefix = $wpdb->esc_like( '_ace_seo_' ) . '%';
	foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$table} WHERE meta_key LIKE %s LIMIT 1", $prefix ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}
	}
	foreach ( array( 'ace_seo_redirects', 'ace_seo_analytics', 'ace_retention_jobs' ) as $suffix ) {
		$name = $wpdb->prefix . $suffix;
		if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}
	}
	return false;
}

/** Alert administrators without altering or deleting the old data. */
function acecrawl_legacy_data_admin_notice() {
	if ( ! current_user_can( 'manage_options' ) || ! acecrawl_has_unconverted_legacy_data() ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>' . esc_html__( 'Ace Crawl Enhancer found data from an older version. This release may not display or use that data. The data has not been removed; keep a backup and avoid relying on this release until compatibility is resolved.', 'ace-crawl-enhancer' ) . '</p></div>';
}
add_action( 'admin_notices', 'acecrawl_legacy_data_admin_notice' );
