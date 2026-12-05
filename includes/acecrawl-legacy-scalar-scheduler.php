<?php
/** Schedule bounded legacy scalar metadata recovery. */
defined('ABSPATH') || exit;
function acecrawl_auto_scalar_running($set=null){static $running=false;if($set!==null)$running=(bool)$set;return $running;}
function acecrawl_auto_scalar_maybe_schedule(){
global $wpdb;if(acecrawl_auto_scalar_running())return 'running';if(get_transient('acecrawl_auto_scalar_schedule_check_v1'))return 'recent';$found=false;$pending=false;
 foreach(array('post','term') as $type){$map=AceCrawlLegacyScalarAuto::old_map($type);$keys=array_keys($map);$table=$type==='post'?$wpdb->postmeta:$wpdb->termmeta;$placeholders=implode(',',array_fill(0,count($keys),'%s'));$sql=$wpdb->prepare("SELECT meta_id FROM {$table} WHERE meta_key IN ($placeholders) ORDER BY meta_id DESC LIMIT 1",$keys);
  // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed WordPress post/term table, generated placeholders and bound metadata keys.
  $latest=$wpdb->get_var($sql);if($wpdb->last_error)return 'error';if($latest===null)continue;$found=true;$cursor=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acecrawl_auto_scalar_'.$type.($type==='term'?'_cursor_v2':'_cursor_v1')));if($wpdb->last_error||(null!==$cursor&&(!ctype_digit((string)$cursor)||(string)(int)$cursor!==(string)$cursor))||!ctype_digit((string)$latest)||(string)(int)$latest!==(string)$latest)return 'error';if((int)$latest>(int)$cursor)$pending=true;}
 if(!$found)return 'no_legacy';if(!$pending){set_transient('acecrawl_auto_scalar_schedule_check_v1',1,5*MINUTE_IN_SECONDS);return 'complete';}if(wp_next_scheduled('acecrawl_auto_scalar_batch')){set_transient('acecrawl_auto_scalar_schedule_check_v1',1,5*MINUTE_IN_SECONDS);return 'already_scheduled';}$result=wp_schedule_single_event(time()+30,'acecrawl_auto_scalar_batch',array(),true);if(is_wp_error($result)||!$result)return 'schedule_failed';set_transient('acecrawl_auto_scalar_schedule_check_v1',1,5*MINUTE_IN_SECONDS);return 'scheduled';
}
function acecrawl_auto_scalar_run_scheduled(){
if(acecrawl_auto_scalar_running())return array('status'=>'busy');acecrawl_auto_scalar_running(true);
 try{$result=acecrawl_auto_scalar_worker(25);}
 catch(Throwable $e){
  // A callback can fail after a committed copy; flag review and retry rather than lose the worker.
  try { add_option('acecrawl_auto_scalar_needs_review_v1','1','',false); } catch(Throwable $ignored) {}
  $result=array('status'=>'failed');
 } finally{acecrawl_auto_scalar_running(false);}
 if(in_array($result['status']??'',array('more','busy'),true)){$delay=($result['status']??'')==='busy'?120:30;if(!wp_next_scheduled('acecrawl_auto_scalar_batch'))wp_schedule_single_event(time()+$delay,'acecrawl_auto_scalar_batch');}
 elseif(in_array($result['status']??'',array('stopped','failed','query_failed','cursor_write_failed','lost_scan_lock','invalid_cursor','unsupported','unsupported_id','review_flag_failed'),true)){if(!wp_next_scheduled('acecrawl_auto_scalar_batch'))wp_schedule_single_event(time()+HOUR_IN_SECONDS,'acecrawl_auto_scalar_batch');}return $result;
}
add_action('acecrawl_auto_scalar_batch','acecrawl_auto_scalar_run_scheduled');
add_action('admin_init',static function(){if(current_user_can('manage_options'))acecrawl_auto_scalar_maybe_schedule();});
