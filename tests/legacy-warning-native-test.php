<?php
/** Synthetic fixture: only use a fresh disposable local WordPress site. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Explicit disposable local test setup required.' ); }
if ( ! function_exists( 'acecrawl_legacy_data_status' ) ) { throw new RuntimeException( 'Activate the candidate plugin in the disposable fixture.' ); }
global $wpdb;
$clean=acecrawl_legacy_data_status(); if(in_array(true,$clean,true))throw new Exception('clean false positive '.wp_json_encode($clean));
$old=['headline'=>'old value']; update_option('ace_seo_social_settings',$old);
update_option('acecrawl_data_converted',1); update_option('acecrawl_names_converted',1); update_option('acecrawl_legacy_migrated',2);
$a=acecrawl_legacy_data_status(); if(!$a['settings'])throw new Exception('old-only social setting not detected with markers');
update_option('acecrawl_social_settings',$old); $b=acecrawl_legacy_data_status(); if($b['settings'])throw new Exception('equal settings flagged');
update_option('acecrawl_social_settings',['headline'=>'new value']); $c=acecrawl_legacy_data_status(); if(!$c['settings'])throw new Exception('different settings missed');
$before=$wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} ORDER BY option_id",ARRAY_A); $d=acecrawl_legacy_data_status(); $after=$wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} ORDER BY option_id",ARRAY_A); if($before!==$after)throw new Exception('status mutated options');
$original=$wpdb->options; $wpdb->options=$wpdb->prefix.'does_not_exist'; $suppressed=$wpdb->suppress_errors(true); $e=acecrawl_legacy_data_status(); $wpdb->options=$original; $wpdb->suppress_errors($suppressed);
if(!$e['inspection_error'])throw new Exception('SQL error not reported');
echo wp_json_encode(['clean'=>$clean,'old_only'=>$a,'equal'=>$b,'different'=>$c,'snapshot_unchanged'=>$before===$after,'sql_failure_reported'=>$e['inspection_error']]).PHP_EOL;
