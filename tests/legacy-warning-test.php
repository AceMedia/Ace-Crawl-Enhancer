<?php
/** Synthetic read-only checks for the legacy data warning. */
define( 'ABSPATH', __DIR__ );
$GLOBALS['legacy_fixture_options'] = array();
$GLOBALS['legacy_fixture_cap'] = true;
$GLOBALS['legacy_fixture_actions'] = array();
function get_option( $name, $default = false ) { return $GLOBALS['legacy_fixture_options'][$name] ?? $default; }
function current_user_can( $cap ) { return $GLOBALS['legacy_fixture_cap']; }
function esc_html__( $message, $domain ) { return htmlspecialchars( $message, ENT_QUOTES, 'UTF-8' ); }
function add_action( $name, $callback ) { $GLOBALS['legacy_fixture_actions'][$name] = $callback; }
class LegacyWarningFixtureDB {
 public $postmeta = 'wp_postmeta'; public $termmeta = 'wp_termmeta'; public $prefix = 'wp_';
 public $legacy_meta = false; public $legacy_table = false; public $queries = array();
 function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
 function prepare( $q, $arg ) { return array( $q, $arg ); }
 function get_var( $q ) { $this->queries[] = $q; if ( strpos( $q[0], 'SELECT meta_id' ) === 0 ) { return $this->legacy_meta ? 1 : null; } return $this->legacy_table ? str_replace( '\\_', '_', $q[1] ) : null; }
}
$GLOBALS['wpdb'] = new LegacyWarningFixtureDB();
require dirname( __DIR__ ) . '/includes/acecrawl-legacy-warning.php';
function check_legacy_warning( $ok, $message ) { if ( ! $ok ) throw new RuntimeException( $message ); echo "PASS $message\n"; }
check_legacy_warning( ! acecrawl_has_unconverted_legacy_data(), 'Fresh site does not warn' );
$GLOBALS['legacy_fixture_options']['ace_seo_options'] = array( 'example' => 'saved' );
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Old settings trigger warning' );
$GLOBALS['legacy_fixture_options'] = array(); $GLOBALS['wpdb']->legacy_meta = true;
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Old metadata without old settings triggers warning' );
$GLOBALS['wpdb']->legacy_meta = false; $GLOBALS['wpdb']->legacy_table = true;
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Old table triggers warning' );
$GLOBALS['legacy_fixture_options']['acecrawl_data_converted'] = 1;
check_legacy_warning( ! acecrawl_has_unconverted_legacy_data(), 'Marked converted data does not warn' );
$GLOBALS['legacy_fixture_options'] = array(); $GLOBALS['legacy_fixture_cap'] = false;
ob_start(); acecrawl_legacy_data_admin_notice(); $out = ob_get_clean();
check_legacy_warning( '' === $out, 'Unauthorised user sees no notice' );
$GLOBALS['legacy_fixture_cap'] = true;
ob_start(); acecrawl_legacy_data_admin_notice(); $out = ob_get_clean();
check_legacy_warning( strpos( $out, 'older version' ) !== false, 'Admin sees actionable notice' );
check_legacy_warning( isset( $GLOBALS['legacy_fixture_actions']['admin_notices'] ), 'Notice is registered' );
foreach ( $GLOBALS['wpdb']->queries as $q ) { check_legacy_warning( preg_match( '/^(SELECT|SHOW) /', $q[0] ) === 1, 'Queries are read-only' ); }
