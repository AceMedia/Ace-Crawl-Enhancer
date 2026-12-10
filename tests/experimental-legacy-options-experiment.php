<?php
/** Destructive synthetic fixture: use only in a disposable local WordPress database. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException( 'Explicit disposable local test setup required.' );
}
require __DIR__ . '/experimental-legacy-options.php';
$legacy=['test'=>'old']; $conflict=['test'=>'new']; $ai=['mode'=>'disabled','updated_at'=>123456];
update_option('ace_seo_timing_suggestions',$legacy); delete_option('acecrawl_timing_suggestions');
update_option('ace_seo_social_settings',$legacy); update_option('acecrawl_social_settings',$conflict);
update_option('ace_ai_connection_v1',$ai); delete_option('acemedia_ai_connection_v1');
$a=AceCrawlExperimentalLegacyOptions::run();
if(get_option('ace_seo_timing_suggestions')!==$legacy || get_option('acecrawl_timing_suggestions')!==$legacy)throw new Exception('missing first copy');
if(get_option('ace_seo_social_settings')!==$legacy || get_option('acecrawl_social_settings')!==$conflict || !in_array('acecrawl_social_settings',$a['conflicts'],true))throw new Exception('conflict overwritten or not reported');
if(get_option('ace_ai_connection_v1')!==$ai || get_option('acemedia_ai_connection_v1')!==false)throw new Exception('shared AI changed');
$b=AceCrawlExperimentalLegacyOptions::run();
if(in_array('acecrawl_timing_suggestions',$b['copied'],true) || !in_array('acecrawl_timing_suggestions',$b['matched'],true))throw new Exception('repeat mismatch');
delete_option('acecrawl_timing_suggestions');
$c=AceCrawlExperimentalLegacyOptions::run();
if(get_option('acecrawl_timing_suggestions')!==false || !in_array('acecrawl_timing_suggestions',$c['missing_after_seen'],true))throw new Exception('deleted option resurrected');
if(get_option('ace_seo_timing_suggestions')!==$legacy || get_option('ace_ai_connection_v1')!==$ai)throw new Exception('old source or AI altered');
echo wp_json_encode(['first'=>$a,'second'=>$b,'after_deletion'=>$c]).PHP_EOL;
