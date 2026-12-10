<?php
/** Synthetic read-only checks for the legacy data warning. */
define( 'ABSPATH', __DIR__ );
$GLOBALS['legacy_fixture_options'] = array();
$GLOBALS['legacy_fixture_cap'] = true;
$GLOBALS['legacy_fixture_actions'] = array();
$GLOBALS['legacy_fixture_cron'] = array();
function get_option( $name, $default = false ) { return $GLOBALS['legacy_fixture_options'][$name] ?? $default; }
function __( $message, $domain ) { return $message; }
function esc_html( $message ) { return htmlspecialchars( $message, ENT_QUOTES, 'UTF-8' ); }
function _get_cron_array() { return $GLOBALS['legacy_fixture_cron']; }
function current_user_can( $cap ) { return $GLOBALS['legacy_fixture_cap']; }
function esc_html__( $message, $domain ) { return htmlspecialchars( $message, ENT_QUOTES, 'UTF-8' ); }
function add_action( $name, $callback ) { $GLOBALS['legacy_fixture_actions'][$name] = $callback; }
class LegacyWarningFixtureDB {
 public $options = 'wp_options'; public $postmeta = 'wp_postmeta'; public $termmeta = 'wp_termmeta'; public $prefix = 'wp_';
 public $legacy_meta = false; public $legacy_table = false; public $last_error = ''; public $queries = array();
 function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
 function prepare( $q, $arg ) { return array( $q, $arg ); }
 function get_var( $q ) { $this->queries[] = $q; if ( strpos( $q[0], 'SELECT legacy_row.option_id' ) === 0 ) { $pairs = array_slice( $q[1], 0, (int) ( count( $q[1] ) * 2 / 3 ) ); for ( $i = 0; $i < count( $pairs ); $i += 2 ) { $old = $pairs[$i]; $new = $pairs[$i+1]; if ( array_key_exists( $old, $GLOBALS['legacy_fixture_options'] ) && ( ! array_key_exists( $new, $GLOBALS['legacy_fixture_options'] ) || serialize( $GLOBALS['legacy_fixture_options'][$old] ) !== serialize( $GLOBALS['legacy_fixture_options'][$new] ) ) ) { return 1; } } return null; } if ( strpos( $q[0], 'SELECT meta_id' ) === 0 ) { return $this->legacy_meta ? 1 : null; } return $this->legacy_table ? str_replace( '\\_', '_', $q[1] ) : null; }
}
$GLOBALS['wpdb'] = new LegacyWarningFixtureDB();
require dirname( __DIR__ ) . '/compat/recovery/acecrawl-legacy-warning.php';
function check_legacy_warning( $ok, $message ) { if ( ! $ok ) throw new RuntimeException( $message ); echo "PASS $message\n"; }
check_legacy_warning( ! acecrawl_has_unconverted_legacy_data(), 'Fresh site does not warn' );
$GLOBALS['legacy_fixture_options'] = array( 'ace_seo_version' => '1.0.98', 'acecrawl_version' => '1.0.112' );
check_legacy_warning( ! acecrawl_legacy_data_status()['settings'], 'Expected old and current version difference does not warn' );
$GLOBALS['legacy_fixture_options'] = array();
$GLOBALS['legacy_fixture_options']['ace_seo_options'] = array( 'example' => 'saved' );
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Old settings trigger warning' );
$GLOBALS['legacy_fixture_options']['ace_seo_options'] = false;
check_legacy_warning( acecrawl_legacy_data_status()['settings'], 'An existing false-valued legacy option is detected' );
$GLOBALS['legacy_fixture_options'] = array(); $GLOBALS['wpdb']->legacy_meta = true;
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Old metadata without old settings triggers warning' );
$GLOBALS['wpdb']->legacy_meta = false; $GLOBALS['wpdb']->legacy_table = true;
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Old table triggers warning' );
$GLOBALS['legacy_fixture_options']['acecrawl_data_converted'] = 1;
check_legacy_warning( acecrawl_has_unconverted_legacy_data(), 'Converted marker does not conceal old table' );
$GLOBALS['wpdb']->legacy_table = false;
$GLOBALS['wpdb']->legacy_meta = true;
check_legacy_warning( acecrawl_legacy_data_status()['metadata'], 'Converted marker does not conceal old metadata' );
$GLOBALS['wpdb']->legacy_meta = false;
$GLOBALS['legacy_fixture_options']['ace_seo_options'] = array( 'retained-for-rollback' => true );
check_legacy_warning( acecrawl_legacy_data_status()['settings'], 'Data-converted marker alone does not conceal legacy settings' );
$GLOBALS['legacy_fixture_options']['acecrawl_names_converted'] = true;
check_legacy_warning( acecrawl_legacy_data_status()['settings'], 'Names marker alone does not conceal missing current settings' );
$GLOBALS['legacy_fixture_options']['acecrawl_options'] = $GLOBALS['legacy_fixture_options']['ace_seo_options'];
check_legacy_warning( ! acecrawl_has_unconverted_legacy_data(), 'Equal current and retained legacy settings do not warn' );
$GLOBALS['legacy_fixture_options']['acecrawl_options'] = array( 'different' => true );
check_legacy_warning( acecrawl_legacy_data_status()['settings'], 'Differing old and current settings trigger warning' );
$GLOBALS['legacy_fixture_cron'] = array( 123 => array( 'ace_seo_digest' => array() ) );
check_legacy_warning( acecrawl_legacy_data_status()['scheduled'], 'Old scheduled jobs trigger warning even after conversion' );
$GLOBALS['legacy_fixture_cron'] = array( 123 => 'malformed' );
check_legacy_warning( acecrawl_legacy_data_status()['inspection_error'], 'Malformed cron state is reported safely' );
$GLOBALS['legacy_fixture_cron'] = array();
$GLOBALS['wpdb']->last_error = 'synthetic inspection error';
check_legacy_warning( acecrawl_legacy_data_status()['inspection_error'], 'Failed inspection is visible' );
$GLOBALS['wpdb']->last_error = '';
$GLOBALS['wpdb']->legacy_table = true;
$GLOBALS['legacy_fixture_options'] = array(); $GLOBALS['legacy_fixture_cap'] = false;
ob_start(); acecrawl_legacy_data_admin_notice(); $out = ob_get_clean();
check_legacy_warning( '' === $out, 'Unauthorised user sees no notice' );
$GLOBALS['legacy_fixture_cap'] = true;
ob_start(); acecrawl_legacy_data_admin_notice(); $out = ob_get_clean();
check_legacy_warning( strpos( $out, 'older version' ) !== false, 'Admin sees actionable notice' );
check_legacy_warning( isset( $GLOBALS['legacy_fixture_actions']['admin_notices'] ), 'Notice is registered' );
foreach ( $GLOBALS['wpdb']->queries as $q ) { check_legacy_warning( preg_match( '/^(SELECT|SHOW) /', $q[0] ) === 1, 'Queries are read-only' ); }
