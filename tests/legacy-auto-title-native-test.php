<?php
/** Disposable-only integration coverage for experimental title restoration. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
if (!class_exists('AceCrawlLegacyTitleAutoCopy')) throw new RuntimeException('Active plugin required');
global $wpdb; $hook='acecrawl_auto_title_batch';$ids=array();
if (get_option('acecrawl_auto_title_cursor_v1',false)!==false || get_option('acecrawl_title_global_delete_v1',false)!==false || wp_next_scheduled($hook) || $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key=%s",'_ace_seo_title'))) throw new RuntimeException('Clean disposable site required');
try {
 $cron=serialize(_get_cron_array());if(acecrawl_auto_title_maybe_schedule()!=='no_legacy' || serialize(_get_cron_array())!==$cron)throw new RuntimeException('Empty site scheduled work');
 for($i=0;$i<27;$i++){$id=wp_insert_post(array('post_title'=>'Automatic title fixture '.$i,'post_status'=>'publish'));$ids[]=$id;add_post_meta($id,'_ace_seo_title','legacy '.$i);}
 if(acecrawl_auto_title_maybe_schedule()!=='scheduled' || !in_array(acecrawl_auto_title_maybe_schedule(),array('already_scheduled','recent'),true))throw new RuntimeException('Scheduler failure');
 $when=wp_next_scheduled($hook);wp_unschedule_event($when,$hook);$first=acecrawl_auto_title_run_scheduled();if($first['status']!=='more'||count($first['records'])!==25||!wp_next_scheduled($hook))throw new RuntimeException('First batch failure');
 $when=wp_next_scheduled($hook);wp_unschedule_event($when,$hook);$second=acecrawl_auto_title_run_scheduled();if($second['status']!=='complete'||count($second['records'])!==2||wp_next_scheduled($hook))throw new RuntimeException('Second batch failure');
 $current=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s",$ids[0],'_acecrawl_title'));if($current!=='legacy 0')throw new RuntimeException('Old title not copied');
 if(!update_post_meta($ids[0],'_acecrawl_title','edited'))throw new RuntimeException('Edit failed');if(!delete_post_meta($ids[0],'_acecrawl_title'))throw new RuntimeException('Delete failed');if(get_post_meta($ids[0],'_acecrawl_title',true)!=='')throw new RuntimeException('Deleted title resurrected');
 $wpdb->delete($wpdb->postmeta,array('post_id'=>$ids[1],'meta_key'=>'_acecrawl_title'));wp_cache_delete($ids[1],'post_meta');if(get_post_meta($ids[1],'_acecrawl_title',true)!=='')throw new RuntimeException('Direct SQL delete resurrected');
 echo "PASS automatic title copy, bounded scheduling, edit and deletion\n";
} finally {wp_clear_scheduled_hook($hook);delete_option('acecrawl_auto_title_cursor_v1');delete_option('acecrawl_title_global_delete_v1');foreach($ids as $id)wp_delete_post($id,true);}