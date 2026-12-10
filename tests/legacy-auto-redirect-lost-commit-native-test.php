<?php
/** Explicitly disposable local-lab test of lost connection immediately before COMMIT. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
$lab=getenv('CRAWL_AGENT_LAB');
if (!$lab || !is_dir($lab) || !file_exists($lab.'/db.sock') || DB_HOST!=='localhost:'.$lab.'/db.sock' || !class_exists('AceCrawlLegacyRedirectAuto')) throw new RuntimeException('Expected disposable local lab socket and active candidate');
global $wpdb;$hook='acecrawl_auto_redirect_batch';if (wp_next_scheduled($hook) || get_transient('acecrawl_auto_redirect_schedule_check_v1')) throw new RuntimeException('Clean redirect scheduler fixture required');$id=0;$filter=null;$prior=$wpdb->suppress_errors(true);
try {
 $id=wp_insert_post(array('post_title'=>'Disposable redirect commit failure','post_status'=>'publish'));
 if (!$id || is_wp_error($id)) throw new RuntimeException('Fixture creation failed');
 add_post_meta($id,'_ace_seo_redirect_to','https://example.test/commit-fixture');
 add_post_meta($id,'_ace_seo_redirect_settings',array('target'=>'https://example.test/commit-fixture','code'=>302));
 $connection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');if ($connection<1) throw new RuntimeException('Missing connection');
 $killed=false;
 $filter=function($sql) use($connection,&$killed,$lab) {
  if (!$killed && strtoupper(trim($sql))==='COMMIT') {
   $db=new mysqli('localhost','root','','',0,$lab.'/db.sock');
   if (!$db->query('KILL CONNECTION '.(int)$connection)) throw new RuntimeException('Could not kill disposable connection');
   $db->close();$killed=true;
  }
  return $sql;
 };
 add_filter('query',$filter);$status=AceCrawlLegacyRedirectAuto::copy($id);remove_filter('query',$filter);$filter=null;
 $rows=$wpdb->get_col($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s,%s)",$id,'_acecrawl_redirect_to','_acecrawl_redirect_settings','_acecrawl_redirect_restore_v1'));
 if (!$killed || $status!=='commit_uncertain' || $rows || $wpdb->last_error) throw new RuntimeException('Lost commit incorrectly accepted');
 if (get_post_meta($id,'_ace_seo_redirect_to',true)!=='https://example.test/commit-fixture') throw new RuntimeException('Legacy source changed');
 echo "PASS redirect connection loss at COMMIT\n";
} finally { if ($filter) remove_filter('query',$filter); $wpdb->suppress_errors($prior);if ($id) wp_delete_post($id,true);wp_clear_scheduled_hook($hook);delete_transient('acecrawl_auto_redirect_schedule_check_v1'); }
