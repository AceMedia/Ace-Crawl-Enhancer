<?php
/**
 * The names this plugin stores data under: metadata keys, tables, its post type and its REST namespace.
 * Everything else reads them from here, so each is set in one place.
 */
defined( 'ABSPATH' ) || exit;

$acecrawl_names = array(
	'meta'      => '_acecrawl_',
	'user_meta' => 'acecrawl_',
	'table'     => 'acecrawl_',
	'retention' => 'acecrawl_retention_',
	'plan'      => 'acecrawl_plan',
);
// acecrawl-source-only:start
// A source install from before the data took the acecrawl prefix keeps reading its old names until
// `wp acecrawl convert-data` has moved the data and marked the site. A site the plugin has never run
// on (no version stored, no view table under the old name) starts on the new names.
if ( ! get_option( 'acecrawl_data_converted' ) ) {
	if ( ! get_option( 'acecrawl_version' ) && ! get_option( 'ace_seo_version' ) && null === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $GLOBALS['wpdb']->esc_like( $GLOBALS['wpdb']->prefix . 'ace_seo_post_hits' ) ) ) ) {
		update_option( 'acecrawl_data_converted', time(), true );
	} else {
		$acecrawl_names = array(
			'meta'      => '_ace_seo_',
			'user_meta' => 'ace_seo_',
			'table'     => 'ace_seo_',
			'retention' => 'ace_retention_',
			'plan'      => 'ace_retention_plan',
		);
	}
}
// acecrawl-source-only:end
define( 'ACECRAWL_META_PREFIX', $acecrawl_names['meta'] );
define( 'ACECRAWL_USER_META_PREFIX', $acecrawl_names['user_meta'] );
define( 'ACECRAWL_TABLE_PREFIX', $acecrawl_names['table'] );
define( 'ACECRAWL_RETENTION_TABLE_PREFIX', $acecrawl_names['retention'] );
define( 'ACECRAWL_PLAN_POST_TYPE', $acecrawl_names['plan'] );
define( 'ACECRAWL_REST_NAMESPACE', 'acecrawl/v1' );
unset( $acecrawl_names );
// acecrawl-source-only:start
if ( file_exists( ACECRAWL_PATH . 'compat/legacy-data.php' ) ) {
	require_once ACECRAWL_PATH . 'compat/legacy-data.php';
	AceCrawlLegacyData::bridge();
}

/** True when the Ace Redis Cache on this site still answers to its names from before 0.10.0. */
function acecrawl_old_redis_cache_names() {
	return ! function_exists( 'aceredis_cache' ) && function_exists( 'ace_redis_cache' );
}
add_action(
	'plugins_loaded',
	static function () {
		if ( ! acecrawl_old_redis_cache_names() ) {
			return;
		}
		add_filter( 'ace_redis_cache_excluded_urls', 'acecrawl_sitemap_filter_redis_cache_exclusions' );
		add_filter( 'ace_rc_sitemap_prime_delay', 'acecrawl_sitemap_filter_redis_sitemap_prime_delay' );
		add_filter( 'ace_rc_sitemap_prime_urls', 'acecrawl_sitemap_gen_filter_redis_prime_urls', 20 );
	},
	20
);
// acecrawl-source-only:end

/** Ask Ace Redis Cache, when it is active, to drop its stored copies of one address. */
function acecrawl_purge_cached_url( $url ) {
	do_action( 'aceredis_cache_purge_url', $url );
	// acecrawl-source-only:start
	if ( acecrawl_old_redis_cache_names() ) {
		do_action( 'ace_redis_cache_purge_url', $url );
	}
	// acecrawl-source-only:end
}
