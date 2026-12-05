<?php
/** Bounded per-site scalar metadata recovery worker. */
defined('ABSPATH') || exit;
function acecrawl_auto_scalar_worker($limit=25) {
 global $wpdb;if(!is_int($limit)||$limit<1||$limit>25||empty($wpdb->dbname)||(!isset($wpdb->prefix)||!is_string($wpdb->prefix)))return array('status'=>'unsupported');
 $lock='acecrawl-scalar-scan-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix))),0,32);if('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock)))return array('status'=>'busy');
 try {
  $connection=$wpdb->get_var('SELECT CONNECTION_ID()');if($wpdb->last_error||!ctype_digit((string)$connection))return array('status'=>'failed');$out=array();$started=microtime(true);
  foreach(array('post','term') as $type){
   $map=AceCrawlLegacyScalarAuto::old_map($type);$table=$type==='post'?$wpdb->postmeta:$wpdb->termmeta;$column=$type==='post'?'post_id':'term_id';$key='acecrawl_auto_scalar_'.$type.($type==='term'?'_cursor_v2':'_cursor_v1');$cursor=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$key));
   if($wpdb->last_error||(null!==$cursor&&(!ctype_digit((string)$cursor)||(string)(int)$cursor!==(string)$cursor)))return array('status'=>'invalid_cursor','records'=>$out);$cursor=null===$cursor?0:(int)$cursor;
   $remaining=$limit-count($out);if($remaining<1)return array('status'=>'more','records'=>$out);$old=array_keys($map);$placeholders=implode(',',array_fill(0,count($old),'%s'));$args=array_merge($old,array($cursor,$remaining));$sql=$wpdb->prepare("SELECT meta_id,{$column} AS object_id,meta_key FROM {$table} WHERE meta_key IN ($placeholders) AND meta_id>%d ORDER BY meta_id ASC LIMIT %d",$args);
   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed WordPress post/term table and ID column, generated placeholders and bound values.
   $rows=$wpdb->get_results($sql,ARRAY_A);if($wpdb->last_error||!is_array($rows))return array('status'=>'query_failed','records'=>$out);
   foreach($rows as $row){if(microtime(true)-$started>3.0)return array('status'=>'more','records'=>$out);$meta=(string)($row['meta_id']??'');$id=(string)($row['object_id']??'');$oldkey=$row['meta_key']??'';if(!ctype_digit($meta)||!ctype_digit($id)||(string)(int)$meta!==$meta||(string)(int)$id!==$id||(int)$meta<1||(int)$id<1||!isset($map[$oldkey]))return array('status'=>'unsupported_id','records'=>$out);
    $result=AceCrawlLegacyScalarAuto::copy($type,(int)$id,$map[$oldkey]);$out[]=array('type'=>$type,'meta_id'=>(int)$meta,'object_id'=>(int)$id,'status'=>$result);
    if(!in_array($result,array('copied','owned_current','seen','no_legacy','unsupported_source','orphan'),true))return array('status'=>'stopped','records'=>$out);
    if(in_array($result,array('unsupported_source','orphan'),true)){add_option('acecrawl_auto_scalar_needs_review_v1','1','',false);$flag=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acecrawl_auto_scalar_needs_review_v1'));if($wpdb->last_error||$flag!=='1')return array('status'=>'review_flag_failed','records'=>$out);}
    $sql=$wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",$key,$meta,(int)$connection,$lock);
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared immediately above with the fixed WordPress options table and bound values.
    if(false===$wpdb->query($sql)||$wpdb->last_error)return array('status'=>'cursor_write_failed','records'=>$out);
    $saved=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$key));if($wpdb->last_error||(string)$saved!==$meta)return array('status'=>'cursor_write_failed','records'=>$out);$owner=$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$lock));if($wpdb->last_error||(string)$owner!==(string)$connection)return array('status'=>'lost_scan_lock','records'=>$out);wp_cache_delete($key,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
   }
   if(count($rows)===$remaining)return array('status'=>'more','records'=>$out);
  }
  return array('status'=>'complete','records'=>$out);
 }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
}
