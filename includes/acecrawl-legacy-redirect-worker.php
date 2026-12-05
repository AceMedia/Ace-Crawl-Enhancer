<?php
/** Bounded per-site recovery of supported legacy redirects. */
defined('ABSPATH') || exit;
function acecrawl_auto_redirect_worker($limit=25) {
 global $wpdb;
 if (!is_int($limit) || $limit<1 || $limit>25 || !isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix) || $wpdb->prefix==='') { return array('status'=>'unsupported'); }
 $lock='acecrawl-redirect-scan-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix))),0,32);
 if ('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock))) { return array('status'=>'busy'); }
 try {
  $connection=$wpdb->get_var('SELECT CONNECTION_ID()'); if ($wpdb->last_error || !ctype_digit((string)$connection)) { return array('status'=>'failed'); }
  $key='acecrawl_auto_redirect_cursor_v1';
  $cursor=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$key));
  if ($wpdb->last_error || (null!==$cursor && (!ctype_digit((string)$cursor) || (string)(int)$cursor!==(string)$cursor))) { return array('status'=>'invalid_cursor'); }
  $cursor=null===$cursor?0:(int)$cursor;
  $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_id,post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_id>%d ORDER BY meta_id ASC LIMIT %d",'_ace_seo_redirect_to',$cursor,$limit),ARRAY_A);
  if ($wpdb->last_error || !is_array($rows)) { return array('status'=>'query_failed'); }
  $out=array(); $started=microtime(true);
  foreach ($rows as $row) {
   if (microtime(true)-$started>3.0) { break; }
   $meta=(string)($row['meta_id']??''); $post=(string)($row['post_id']??'');
   if (!ctype_digit($meta) || !ctype_digit($post) || (string)(int)$meta!==$meta || (string)(int)$post!==$post || (int)$meta<1 || (int)$post<1) { return array('status'=>'unsupported_id','records'=>$out); }
   $result=AceCrawlLegacyRedirectAuto::copy((int)$post);
   $out[]=array('meta_id'=>(int)$meta,'post_id'=>(int)$post,'status'=>$result);
   if (!in_array($result,array('copied','seen','no_legacy','unsupported_source','unsupported_settings','conflict','orphan'),true)) { return array('status'=>'stopped','records'=>$out); }
   if (in_array($result,array('unsupported_source','unsupported_settings','conflict','orphan'),true)) {
    add_option('acecrawl_auto_redirect_needs_review_v1','1','',false);
    $review=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acecrawl_auto_redirect_needs_review_v1'));
    if ($wpdb->last_error || $review!=='1') return array('status'=>'review_flag_failed','records'=>$out);
   }
   // Cursor must only advance on the connection that owns the scan lock.
   $sql=$wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",$key,$meta,(int)$connection,$lock);
   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above against the fixed WordPress options table with bound values.
   if (false===$wpdb->query($sql) || $wpdb->last_error) { return array('status'=>'cursor_write_failed','records'=>$out); }
   $saved=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$key));
   if ($wpdb->last_error || (string)$saved!==$meta) { return array('status'=>'cursor_write_failed','records'=>$out); }
   $owner=$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$lock));
   if ($wpdb->last_error || (string)$owner!==(string)$connection) { return array('status'=>'lost_scan_lock','records'=>$out); }
   wp_cache_delete($key,'options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options');
   $cursor=(int)$meta;
  }
  return array('status'=>count($out)===count($rows) && count($rows)<$limit ? 'complete' : 'more','cursor'=>$cursor,'records'=>$out);
 } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
}
