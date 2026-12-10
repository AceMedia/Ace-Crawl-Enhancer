<?php
/** Destructive synthetic fixture: use only in a disposable local WordPress database. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException( 'Explicit disposable local test setup required.' );
}
require __DIR__ . '/experimental-legacy-cron.php';
$t=time()+100000;
$single=['synthetic-single']; $repeat=['synthetic-recurring']; $match=['synthetic-match']; $conflict=['synthetic-conflict']; $unsupported=['synthetic-unsupported']; $other=['synthetic-other'];
wp_schedule_single_event($t,'ace_seo_orphan_scan',$single,true);
wp_schedule_event($t+100,'daily','ace_seo_trending_weekly',$repeat,true);
wp_schedule_single_event($t+200,'ace_seo_tracking_check',$match,true);
wp_schedule_single_event($t+200,'acecrawl_tracking_check',$match,true);
wp_schedule_single_event($t+300,'ace_seo_digest',$conflict,true);
wp_schedule_single_event($t+400,'acecrawl_digest',$conflict,true);
wp_schedule_single_event($t+500,'ace_ai_test_hook',$other,true);
$cron=_get_cron_array(); $cron[$t+600]['ace_seo_daily_performance_check'][md5(serialize($unsupported))]=['schedule'=>'absent_custom_interval','args'=>$unsupported,'interval'=>1234]; _set_cron_array($cron);
$has=function($result,$category,$hook){foreach($result[$category] as $row) if($row['hook']===$hook)return true; return false;};
$a=AceCrawlExperimentalLegacyCron::run();
if(!$has($a,'copied','ace_seo_orphan_scan') || !$has($a,'copied','ace_seo_trending_weekly'))throw new Exception('single or recurring did not copy');
if(!$has($a,'matched','ace_seo_tracking_check') || !$has($a,'conflicts','ace_seo_digest') || !$has($a,'unsupported','ace_seo_daily_performance_check'))throw new Exception('match conflict or unsupported missing');
if(!wp_get_scheduled_event('ace_seo_orphan_scan',$single,$t) || !wp_get_scheduled_event('ace_seo_trending_weekly',$repeat,$t+100))throw new Exception('old events removed');
if(!wp_get_scheduled_event('acecrawl_orphan_scan',$single,$t) || !wp_get_scheduled_event('acecrawl_trending_weekly',$repeat,$t+100))throw new Exception('new events missing');
if(!wp_get_scheduled_event('acecrawl_digest',$conflict,$t+400) || wp_get_scheduled_event('acecrawl_digest',$conflict,$t+300))throw new Exception('conflicting event overwritten');
if(!wp_get_scheduled_event('ace_ai_test_hook',$other,$t+500))throw new Exception('shared AI event changed');
$b=AceCrawlExperimentalLegacyCron::run();
if(!$has($b,'matched','ace_seo_orphan_scan'))throw new Exception('repeat did not match');
wp_unschedule_event($t,'acecrawl_orphan_scan',$single,true);
$c=AceCrawlExperimentalLegacyCron::run();
if(!$has($c,'missing_after_seen','ace_seo_orphan_scan') || wp_get_scheduled_event('acecrawl_orphan_scan',$single,$t))throw new Exception('deleted event resurrected');
echo wp_json_encode(['first'=>$a,'second'=>$b,'after_deletion'=>$c]).PHP_EOL;
