<?php
/** Explicitly disposable coverage for unscheduled target-only legacy redirects. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local fixture required');
if (!class_exists('AceCrawlLegacyRedirectAuto') || wp_next_scheduled('acecrawl_auto_redirect_batch') || get_transient('acecrawl_auto_redirect_schedule_check_v1')) throw new RuntimeException('Candidate plugin and clean scheduler required');
global $wpdb;$ids=array();$filter=null;$previous=$wpdb->suppress_errors(true);
try {
 foreach(array('normal','gone','conflict','empty','serialized','malformed','duplicate','rollback') as $kind) {
  $id=wp_insert_post(array('post_title'=>'Disposable target-only '.$kind,'post_status'=>'publish'));if(!$id || is_wp_error($id))throw new RuntimeException('fixture');$ids[$kind]=$id;
  $target='https://example.test/'.$kind;
  if($kind==='empty') $target='';
  if($kind==='gone') $target='gone';
  add_post_meta($id,'_ace_seo_redirect_to',$kind==='serialized'?array('unexpected'):$target);
  if($kind==='malformed') $wpdb->insert($wpdb->postmeta,array('post_id'=>$id,'meta_key'=>'_ace_seo_redirect_settings','meta_value'=>'a:broken'));
  if($kind==='duplicate') add_post_meta($id,'_ace_seo_redirect_to','https://example.test/other');
  if($kind==='conflict') $wpdb->insert($wpdb->postmeta,array('post_id'=>$id,'meta_key'=>'_acecrawl_redirect_to','meta_value'=>'https://example.test/current'));
 }
 $normal=AceCrawlRedirects::settings($ids['normal']);if($normal['target']!=='https://example.test/normal'||$normal['code']!==301||metadata_exists('post',$ids['normal'],'_acecrawl_redirect_settings'))throw new RuntimeException('301 restoration failed');
 if(AceCrawlRedirects::settings($ids['gone'])['target']!=='gone')throw new RuntimeException('410 sentinel not restored');
 if(!delete_post_meta($ids['normal'],'_acecrawl_redirect_to') || AceCrawlRedirects::settings($ids['normal'])['target']!=='')throw new RuntimeException('deleted rule resurrected');
 if(AceCrawlLegacyRedirectAuto::copy($ids['conflict'])!=='conflict' || get_post_meta($ids['conflict'],'_acecrawl_redirect_to',true)!=='https://example.test/current')throw new RuntimeException('current conflict overwritten');
 foreach(array('empty','serialized','duplicate') as $kind) if(AceCrawlLegacyRedirectAuto::copy($ids[$kind])!=='unsupported_source')throw new RuntimeException('invalid source '.$kind);
 if(AceCrawlLegacyRedirectAuto::copy($ids['malformed'])!=='unsupported_settings')throw new RuntimeException('malformed settings accepted');
 $filter=function($sql){return stripos($sql,'INSERT INTO')!==false && strpos($sql,'_acecrawl_redirect_restore_v1')!==false?'SELECT * FROM acecrawl_missing_target_fixture':$sql;};add_filter('query',$filter);$status=AceCrawlLegacyRedirectAuto::copy($ids['rollback']);remove_filter('query',$filter);$filter=null;$rows=$wpdb->get_col($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s)",$ids['rollback'],'_acecrawl_redirect_to','_acecrawl_redirect_restore_v1'));if($status!=='failed'||$rows)throw new RuntimeException('target-only rollback failed');
 echo "PASS target-only 301, conflict, deletion, invalid data and rollback\n";
} finally {if($filter)remove_filter('query',$filter);$wpdb->suppress_errors($previous);foreach($ids as $id)wp_delete_post($id,true);wp_clear_scheduled_hook('acecrawl_auto_redirect_batch');delete_transient('acecrawl_auto_redirect_schedule_check_v1');}
