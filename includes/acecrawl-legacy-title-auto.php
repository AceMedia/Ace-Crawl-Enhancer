<?php
/** EXPERIMENTAL transactional title recovery, not a release build. */
defined('ABSPATH') || exit;
final class AceCrawlLegacyTitleOwnership {
 const CURRENT='_acecrawl_title'; const OLD='_ace_seo_title'; const MARKER='_acecrawl_title_restore_v1'; const GLOBAL_MARKER='acecrawl_title_global_delete_v1';
 public static function register() {
  add_filter('get_post_metadata',array(__CLASS__,'get'),999,4);
  add_filter('add_post_metadata',array(__CLASS__,'write'),999,5);
  add_filter('update_post_metadata',array(__CLASS__,'write'),999,5);
  add_filter('delete_post_metadata',array(__CLASS__,'delete'),999,5);
 }
 /** Null means use the usual current-key lookup, not an empty fallback. */
 public static function fallback($id) {
  global $wpdb;
  $global=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s",self::GLOBAL_MARKER));
  if ($wpdb->last_error || null!==$global) { return null; }
  $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s,%s,%s) ORDER BY meta_id",(int)$id,self::OLD,self::CURRENT,self::MARKER),ARRAY_A);
  if ($wpdb->last_error || !is_array($rows)) { return null; }
  $old=array(); foreach ($rows as $row) {
   if ($row['meta_key']===self::CURRENT || $row['meta_key']===self::MARKER) { return null; }
   if ($row['meta_key']===self::OLD) { $old[]=$row['meta_value']; }
  }
  return count($old)===1 && !is_serialized($old[0]) ? $old[0] : null;
 }
 public static function get($check,$id,$key,$single) {
  if (null!==$check || self::CURRENT!==$key) { return $check; }
  $old=self::fallback($id);
  return null===$old ? null : array($old);
 }
 /** Mark a record before a write/delete so retained old data cannot return later. */
 private static function mark($id) {
  global $wpdb;
  // Fresh records without a legacy value need no marker or advisory lock.
  $old=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",(int)$id,self::OLD));
  if ($wpdb->last_error) { return false; } if (null===$old) { return true; }
  if (!isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix)) { return false; }
  $lock='acecrawl-title-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix,(int)$id))),0,32);
  if ('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)',$lock))) { return false; }
  try {
   $connection=$wpdb->get_var('SELECT CONNECTION_ID()'); if ($wpdb->last_error || !ctype_digit((string)$connection)) { return false; }
   $exists=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",(int)$id,self::MARKER));
   if ($wpdb->last_error) { return false; } if (null!==$exists) { return true; }
   $old=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",(int)$id,self::OLD));
   if ($wpdb->last_error) { return false; } if (null===$old) { return true; }
   $sql=$wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) SELECT %d,%s,%s WHERE CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()",(int)$id,self::MARKER,'completed',(int)$connection,$lock);
   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with the WordPress postmeta table and bound values.
   if (false===$wpdb->query($sql) || $wpdb->last_error) { return false; }
   $exists=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",(int)$id,self::MARKER));
   if (!$wpdb->last_error && null!==$exists) { wp_cache_delete((int)$id,'post_meta'); return true; }
   return false;
  } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
 }
 /** Test physical current rows without consulting the read-through filter/cache. */
 private static function physical($id,$value=null,$specific=false) {
  global $wpdb;
  $sql="SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s";
  $args=array((int)$id,self::CURRENT);
  if ($specific) { $sql.=' AND meta_value = %s'; $args[]=maybe_serialize($value); }
  $sql.=' LIMIT 1';
  // Only fixed query fragments are combined; the ID, key and optional metadata value are prepared.
  // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed fragments with all values passed through prepare.
  $found=$wpdb->get_var($wpdb->prepare($sql,$args));
  return $wpdb->last_error ? null : null!==$found;
 }
 public static function write($check,$id,$key,$value,$extra) {
  if (null!==$check || self::CURRENT!==$key) { return $check; }
  $physical=self::physical($id); if (null===$physical) { return false; }
  $old=self::fallback($id);
  if ('add_post_metadata'===current_filter() && $extra && ($physical || null!==$old)) { return false; }
  if ('update_post_metadata'===current_filter() && !empty($extra)) {
   if ($physical) { $matched=self::physical($id,$extra,true); if (null===$matched) { return false; } if (!$matched) { return null; } }
   elseif (null!==$old && maybe_serialize($extra)!==maybe_serialize($old)) { return false; }
  }
  if (!self::mark($id)) { set_transient('acecrawl_auto_title_issue_v1',1,HOUR_IN_SECONDS); return false; }
  return null;
 }
 public static function delete($check,$id,$key,$value,$all) {
  if (null!==$check || self::CURRENT!==$key) { return $check; }
  $specific=''!==$value && null!==$value && false!==$value;
  if (!$all) {
   $physical=self::physical($id); if (null===$physical) { return false; }
   $old=self::fallback($id);
   if ($specific) {
    if ($physical) { $matched=self::physical($id,$value,true); if (null===$matched) { return false; } if (!$matched) { return null; } }
    elseif (null===$old || maybe_serialize($value)!==maybe_serialize($old)) { return false; }
   }
   if (!self::mark($id)) { set_transient('acecrawl_auto_title_issue_v1',1,HOUR_IN_SECONDS); return false; }
   // A virtual legacy-only value was logically deleted; core has no current row to delete.
   return !$physical && null!==$old ? true : null;
  }
  global $wpdb;
  $old=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",self::OLD));
  if ($wpdb->last_error) { return false; } if (null===$old) { return null; }
  // A value-specific global deletion requires per-value authority, not a global tombstone.
  if ($specific) { return false; }
  add_option(self::GLOBAL_MARKER,'1','',false);
  $global=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s",self::GLOBAL_MARKER));
  if ($wpdb->last_error || null===$global) { return false; }
  $current=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",self::CURRENT));
  if ($wpdb->last_error) { return false; }
  return null===$current ? true : null;
 }
}

final class AceCrawlLegacyTitleAutoCopy {
 private static $cleaning=array();
 const OLD='_ace_seo_title'; const CURRENT='_acecrawl_title'; const MARKER='_acecrawl_title_restore_v1'; const GLOBAL_MARKER='acecrawl_title_global_delete_v1';
 private static $busy=false;
 public static function register() {
  // Reuse the separately tested marker-first write/delete filters, but not its virtual getter.
  add_filter('add_post_metadata',array('AceCrawlLegacyTitleOwnership','write'),999,5);
  add_filter('update_post_metadata',array('AceCrawlLegacyTitleOwnership','write'),999,5);
  add_filter('delete_post_metadata',array('AceCrawlLegacyTitleOwnership','delete'),999,5);
  add_filter('get_post_metadata',array(__CLASS__,'get'),999,4);
 }
 public static function get($check,$id,$key,$single) {
  if (null!==$check || self::$busy || self::CURRENT!==$key) { return $check; }
  self::$busy=true;
  try {
   $status=self::copy($id);
   if (in_array($status,array('copied','owned_current','seen','unsupported_source'),true) && function_exists('acecrawl_auto_title_maybe_schedule')) { acecrawl_auto_title_maybe_schedule(); }
   if (in_array($status,array('no_legacy','globally_disabled','unsupported','busy','failed','verification_failed'),true)) { return null; }
   // Read current and marker from DB rather than trusting a late stale Redis cache fill.
   global $wpdb;
   $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s) ORDER BY meta_id",(int)$id,self::CURRENT,self::MARKER),ARRAY_A);
   if ($wpdb->last_error || !is_array($rows)) { return null; }
   $values=array(); $marked=false;
   foreach ($rows as $row) { if ($row['meta_key']===self::CURRENT) { $values[]=maybe_unserialize($row['meta_value']); } elseif ($row['meta_key']===self::MARKER) { $marked=true; } }
   if ($marked && $values) { return $values; }
   if ($marked) { wp_cache_delete((int)$id,'post_meta'); }
   return null;
  } finally { self::$busy=false; }
 }
 public static function copy($id) {
  global $wpdb; $id=(int)$id;
  $cleanup_key=$wpdb->dbname.':'.$wpdb->prefix.':'.$id; if(isset(self::$cleaning[$cleanup_key])) return 'busy';
  if ($id<1 || !isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix)) { return 'unsupported'; }
  // Fast read-only preflight keeps fresh records out of transaction/lock paths.
  $pre=$wpdb->get_results($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s)",$id,self::OLD,self::MARKER),ARRAY_A);
  if ($wpdb->last_error || !is_array($pre)) { return 'failed'; }
  $old=false; foreach ($pre as $row) { if ($row['meta_key']===self::MARKER) { return 'seen'; } if ($row['meta_key']===self::OLD) { $old=true; } }
  if (!$old) { return 'no_legacy'; }
  foreach (array($wpdb->posts,$wpdb->postmeta,$wpdb->options) as $table) {
   $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
   if ($wpdb->last_error || strtoupper((string)$engine)!=='INNODB') { return 'unsupported'; }
  }
  $db=AceCrawlLegacyDedicatedDB::open();
  if (!$db) return 'unsupported';
  $committing=false;
  $lock='acecrawl-title-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix,$id))),0,32);
  if ('1'!==(string)$db->get_var($db->prepare('SELECT GET_LOCK(%s, 1)',$lock))) { $db->close(); return 'busy'; }
  try {
   $connection=$db->get_var('SELECT CONNECTION_ID()');
   if ($db->last_error || !ctype_digit((string)$connection) || false===$db->query('SET SESSION innodb_lock_wait_timeout=3')) { return 'failed'; }
   if (false===$db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false===$db->query('START TRANSACTION')) { return 'failed'; }
   // Global delete and per-object copy lock the option gap/row before postmeta range.
   $global=$db->get_var($db->prepare("SELECT option_id FROM {$db->options} WHERE option_name=%s FOR UPDATE",self::GLOBAL_MARKER));
   if ($db->last_error) { throw new RuntimeException('Cannot lock global marker'); }
   if (null!==$global) { $status='globally_disabled'; }
   else {
    $post=$db->get_var($db->prepare("SELECT ID FROM {$db->posts} WHERE ID=%d FOR UPDATE",$id));
    if ($db->last_error) { throw new RuntimeException('Cannot lock post'); }
    if (null===$post) { $status='orphan'; }
    else {
    $rows=$db->get_results($db->prepare("SELECT meta_key,meta_value FROM {$db->postmeta} FORCE INDEX (post_id) WHERE post_id=%d ORDER BY meta_id FOR UPDATE",$id),ARRAY_A);
    if ($db->last_error || !is_array($rows)) { throw new RuntimeException('Cannot lock metadata'); }
    foreach (array($db->options,$db->posts,$db->postmeta) as $table) { $engine=$db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)); if ($db->last_error || strtoupper((string)$engine)!=='INNODB') throw new RuntimeException('engine changed'); }
    $values=array(self::OLD=>array(),self::CURRENT=>array(),self::MARKER=>array());
    foreach ($rows as $row) { if (isset($values[$row['meta_key']])) { $values[$row['meta_key']][]=$row['meta_value']; } }
    if ($values[self::MARKER]) { $status='seen'; }
    elseif (!$values[self::OLD]) { $status='no_legacy'; }
    elseif ($values[self::CURRENT]) { $status='owned_current'; $copy=array(self::MARKER=>'completed'); }
    elseif (count($values[self::OLD])!==1 || is_serialized($values[self::OLD][0])) { $status='unsupported_source'; }
    else { $status='copied'; $copy=array(self::CURRENT=>$values[self::OLD][0],self::MARKER=>'completed'); }
    if (isset($copy)) foreach ($copy as $key=>$value) {
     $sql=$db->prepare("INSERT INTO {$db->postmeta} (post_id,meta_key,meta_value) SELECT %d,%s,%s WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",$id,$key,$value,(int)$connection,$lock);
     // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with the WordPress postmeta table and bound values.
     if (1!==$db->query($sql)) { throw new RuntimeException('Guarded insert failed'); }
    }
    }
   }
   $committing=true; if (false===$db->query('COMMIT')) { throw new RuntimeException('Commit failed'); }
   // WordPress may reconnect and retry COMMIT after the transaction was lost.
   $postcommit=$db->get_row($db->prepare('SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(%s) AS lock_owner',$lock),ARRAY_A);
   if ($db->last_error || !is_array($postcommit) || (string)$postcommit['connection_id']!==(string)$connection || (string)$postcommit['lock_owner']!==(string)$connection || !$db->verify_peer()) { $status='verification_failed'; }
  } catch (Throwable $e) { if (!$committing) { $db->query('ROLLBACK'); return 'failed'; } $status='commit_uncertain'; }
  finally { $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)',$lock)); $db->close(); }
  if (in_array($status,array('copied','owned_current','commit_uncertain','verification_failed'),true)) {
   try { wp_cache_delete($id,'post_meta'); } catch (Throwable $e) { return 'verification_failed'; }
   if ($status==='copied') { self::$cleaning[$cleanup_key]=true; try { clean_post_cache($id); if (class_exists('AceCrawl_Frontend_Performance',false)) AceCrawl_Frontend_Performance::clear_post_cache($id); $url=get_permalink($id); if (is_string($url) && $url!=='' && function_exists('acecrawl_purge_cached_url')) acecrawl_purge_cached_url($url); } catch (Throwable $e) { return 'verification_failed'; } finally { unset(self::$cleaning[$cleanup_key]); } }
   if (in_array($status,array('commit_uncertain','verification_failed'),true)) { self::$cleaning[$cleanup_key]=true; try { clean_post_cache($id); if (class_exists('AceCrawl_Frontend_Performance',false)) AceCrawl_Frontend_Performance::clear_post_cache($id); $url=get_permalink($id); if (is_string($url) && $url!=='' && function_exists('acecrawl_purge_cached_url')) acecrawl_purge_cached_url($url); } catch (Throwable $e) { return 'verification_failed'; } finally { unset(self::$cleaning[$cleanup_key]); } return $status; }
   $marker=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s LIMIT 1",$id,self::MARKER));
   if ($wpdb->last_error || null===$marker) { return 'verification_failed'; }
  }
  return $status;
 }
}

/** Explain unsupported database conditions or a blocked ownership-marker write. */
function acecrawl_auto_title_admin_notice() {
 if (!current_user_can('manage_options')) { return; }
 global $wpdb; $was=$wpdb->suppress_errors(true);
 try {
  $legacy=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key=%s LIMIT 1",'_ace_seo_title'));
  if ($wpdb->last_error || null===$legacy) { return; }
  $supported=true;
  foreach (array($wpdb->posts,$wpdb->postmeta,$wpdb->options) as $table) {
   $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
   if ($wpdb->last_error || strtoupper((string)$engine)!=='INNODB') { $supported=false; break; }
  }
  if ($supported) { $probe=AceCrawlLegacyDedicatedDB::open(); if (!$probe) { $supported=false; } else { $probe->close(); } }
  if ($supported) { $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)','acecrawl-title-diagnostic')); if ($wpdb->last_error) { $supported=false; } }
  if (!$supported || get_transient('acecrawl_auto_title_issue_v1')) {
   echo '<div class="notice notice-warning"><p>'.esc_html__('Automatic legacy title recovery is unavailable or an ownership marker could not be saved. Existing data is retained; review database support and retry before relying on recovered titles.','ace-crawl-enhancer').'</p></div>';
  }
 } finally { $wpdb->suppress_errors($was); }
}
add_action('admin_notices','acecrawl_auto_title_admin_notice');
