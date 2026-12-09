<?php
/** Elect one shared AceMedia AI bundle across independently installed consumers. */
defined( 'ABSPATH' ) || exit;
$GLOBALS['acemedia_ai_bundles']['1.4.1'][__DIR__] = true;

// Earlier companion loaders consult their own registry at plugins_loaded priority -100.
// Register only when that library is present, after every active plugin has bootstrapped.
add_action( 'plugins_loaded', static function () {
	if ( isset( $GLOBALS['ace_ai_bundles'] ) ) {
		$GLOBALS['ace_ai_bundles'] = array_replace_recursive( $GLOBALS['ace_ai_bundles'], $GLOBALS['acemedia_ai_bundles'] );
		$GLOBALS['acemedia_ai_bundles'] = $GLOBALS['ace_ai_bundles'];
	}
}, -101 );

if ( ! function_exists( 'acemedia_ai_connection_service' ) ) {
	function acemedia_ai_connection_service() {
		if ( function_exists( 'ace_ai_connection_service' ) ) {
			return ace_ai_connection_service();
		}
		return $GLOBALS['acemedia_ai_connection_service'] ?? null;
	}
	add_action( 'plugins_loaded', static function () {
		// The earlier shared library owns the accessor and loads the elected version itself.
		if ( function_exists( 'ace_ai_connection_service' ) ) {
			return;
		}
		$bundles = $GLOBALS['acemedia_ai_bundles'];
		$versions = array_keys( $bundles );
		usort( $versions, 'version_compare' );
		$paths = array_keys( $bundles[ end( $versions ) ] );
		sort( $paths );
		require_once $paths[0] . '/service.php';
		$GLOBALS['acemedia_ai_connection_service'] = new \AceMedia\SharedAI\V1\Service();
		require_once $paths[0] . '/admin.php';
		\AceMedia\SharedAI\V1\Admin::register();
	}, -100 );
}
