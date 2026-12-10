<?php
/** Destructive synthetic fixture: use only in a disposable local WordPress database. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException( 'Explicit disposable local test setup required.' );
}
require __DIR__ . '/experimental-legacy-metadata.php';
require __DIR__ . '/experimental-legacy-options.php';
require __DIR__ . '/experimental-legacy-cron.php';
$id=wp_insert_post(['post_title'=>'Crash before copy','post_status'=>'publish']); $old='_ace_seo_crash_probe';
update_post_meta($id,$old,'legacy'); add_option('acecrawl_legacy_meta_seen_'.hash('sha256','post:'.$id.':'.$old),1,'',false);
update_option('ace_seo_digest_latest','old option'); delete_option('acecrawl_digest_latest'); add_option('acecrawl_legacy_option_seen_'.hash('sha256','ace_seo_digest_latest'),1,'',false);
$t=time()+120000; $args=['synthetic-crash-marker']; $hook='ace_seo_optimize_database';
wp_schedule_single_event($t,$hook,$args,true); add_option('acecrawl_legacy_cron_seen_'.hash('sha256',$hook.':'.$t.':'.serialize($args)),1,'',false);
$m=AceCrawlExperimentalLegacyMetadata::batch('post',0,1000); $o=AceCrawlExperimentalLegacyOptions::run(); $c=AceCrawlExperimentalLegacyCron::run();
$meta=false; foreach($m['missing_after_seen'] as $x)if($x['object_id']===$id && $x['key']===$old)$meta=true;
$cron=false; foreach($c['missing_after_seen'] as $x)if($x['hook']===$hook && $x['timestamp']===$t)$cron=true;
if(!$meta || metadata_exists('post',$id,'_acecrawl_crash_probe') || get_post_meta($id,$old,true)!=='legacy')throw new Exception('metadata crash marker failed');
if(!in_array('acecrawl_digest_latest',$o['missing_after_seen'],true) || get_option('acecrawl_digest_latest')!==false || get_option('ace_seo_digest_latest')!=='old option')throw new Exception('option crash marker failed');
if(!$cron || wp_get_scheduled_event('acecrawl_optimize_database',$args,$t) || !wp_get_scheduled_event($hook,$args,$t))throw new Exception('cron crash marker failed');
echo 'PASS simulated before-copy crash for metadata, option, and cron markers; no target recreated'.PHP_EOL;
