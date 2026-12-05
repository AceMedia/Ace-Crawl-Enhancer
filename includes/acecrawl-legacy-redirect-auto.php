<?php
/** Automatic preservation of supported legacy redirect metadata. */
defined('ABSPATH') || exit;
final class AceCrawlLegacyRedirectAuto {
 const OLD_TARGET='_ace_seo_redirect_to', OLD_SETTINGS='_ace_seo_redirect_settings', TARGET='_acecrawl_redirect_to', SETTINGS='_acecrawl_redirect_settings', MARKER='_acecrawl_redirect_restore_v1';
 private static $reading=false; private static $site_gate=array(); private static $empty_objects=array();
 public static function clear_read_cache($meta_id=null,$id=null,$key=null,$value=null) {
  if ($key===null || in_array($key,array(self::OLD_TARGET,self::OLD_SETTINGS,self::MARKER),true)) { self::$site_gate=array(); self::$empty_objects=array(); }
 }
 private static function site_key() { global $wpdb; return $wpdb->dbname.':'.$wpdb->prefix; }
 private static function legacy_may_exist() {
  global $wpdb; $site=self::site_key();
  if (array_key_exists($site,self::$site_gate)) return self::$site_gate[$site];
  $found=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s,%s) LIMIT 1",self::OLD_TARGET,self::OLD_SETTINGS,self::MARKER));
  if ($wpdb->last_error) return true;
  return self::$site_gate[$site]=($found!==null);
 }
 private static function lockname($id) { global $wpdb; return 'acecrawl-redirect-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix,(int)$id))),0,30); }
 /** Materialize only records with a legacy pair; marked records are read directly to avoid stale cache revival. */
 public static function read($check,$id,$key,$single) {
  if ($check!==null || self::$reading || !in_array($key,array(self::TARGET,self::SETTINGS),true)) return $check;
  global $wpdb;
  if (!self::legacy_may_exist()) return null;
  $object=self::site_key().':'.(int)$id;
  if (isset(self::$empty_objects[$object])) return null;
  $pre=$wpdb->get_results($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s,%s)",$id,self::OLD_TARGET,self::OLD_SETTINGS,self::MARKER),ARRAY_A);
  if ($wpdb->last_error || !is_array($pre)) return null;
  if (!$pre) { self::$empty_objects[$object]=true; return null; }
  self::$reading=true;
  try {
   $status=self::copy($id);
   if (in_array($status,array('seen','copied'),true) && function_exists('acecrawl_auto_redirect_maybe_schedule')) acecrawl_auto_redirect_maybe_schedule();
   if (!in_array($status,array('seen','copied'),true)) return null;
   $rows=$wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s ORDER BY meta_id",$id,$key));
   if ($wpdb->last_error || !is_array($rows)) return null;
   if (!$rows) { wp_cache_delete($id,'post_meta'); return null; }
   return array_map('maybe_unserialize',$rows);
  } finally { self::$reading=false; }
 }
 private static function valid_settings($s,$target) {
  if (!is_array($s) || !isset($s['target']) || !is_string($s['target']) || $s['target']==='' || $s['target']!==$target || !empty($s['trash']) || !empty($s['completed'])) return false;
  foreach ($s as $setting) if (!is_scalar($setting) && $setting!==null) return false;
  if (isset($s['code']) && ((!is_int($s['code']) && !is_string($s['code'])) || !in_array((string)$s['code'],array('301','302','307','308'),true))) return false;
  if (isset($s['paused']) && !in_array($s['paused'],array(true,false,0,1,'0','1'),true)) return false;
  if (isset($s['expires']) && ((!is_int($s['expires']) && !is_string($s['expires'])) || !ctype_digit((string)$s['expires']) || (string)(int)$s['expires']!==(string)$s['expires'])) return false;
  return true;
 }
 private static function existing_expiry_event($raw,$id,$expiry) {
  if (!is_string($raw)) return false;
  $cron=@unserialize($raw,array('allowed_classes'=>false));
  if (!is_array($cron)) return false;
  $args=array((int)$id,(int)$expiry);$hash=md5(serialize($args));
  $event=$cron[(int)$expiry]['acecrawl_redirect_expire'][$hash]??null;
  return is_array($event) && array_key_exists('schedule',$event) && $event['schedule']===false && isset($event['args']) && $event['args']===$args;
 }
 public static function copy($id,$before_write=false) {
  global $wpdb; $id=(int)$id; if ($id<1) return 'invalid';
  $pre=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s,%s)",$id,self::OLD_TARGET,self::OLD_SETTINGS,self::MARKER),ARRAY_A);
  if ($wpdb->last_error || !is_array($pre)) return 'failed';
  $old=false; $pre_targets=array(); $pre_settings=array();
  foreach ($pre as $row) { if ($row['meta_key']===self::MARKER) return 'seen'; $old=true; if ($row['meta_key']===self::OLD_TARGET) $pre_targets[]=$row['meta_value']; elseif ($row['meta_key']===self::OLD_SETTINGS) $pre_settings[]=$row['meta_value']; }
  if (!$old) return 'no_legacy';
  $needs_cron=false;
  if (count($pre_targets)===1 && count($pre_settings)===1) {
   $pre_value=@unserialize($pre_settings[0],array('allowed_classes'=>false));
   $needs_cron=self::valid_settings($pre_value,$pre_targets[0]) && !empty($pre_value['expires']) && empty($pre_value['paused']) && (int)$pre_value['expires']>time();
  }
  $tables=array($wpdb->posts,$wpdb->postmeta); if ($needs_cron) $tables[]=$wpdb->options;
  foreach ($tables as $table) {
   $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
   if ($wpdb->last_error || strtoupper((string)$engine)!=='INNODB') return 'unsupported';
  }
  $tx=$wpdb->get_var('SELECT @@in_transaction'); if ($wpdb->last_error || (string)$tx!=='0') return 'unsupported';
  $timeout=$wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
  if ($wpdb->last_error || !ctype_digit((string)$timeout) || (int)$timeout<1) return 'unsupported';
  $lock=self::lockname($id); if ('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)',$lock))) return 'busy';
  try {
   if (false===$wpdb->query('SET SESSION innodb_lock_wait_timeout=3')) return 'failed';
   $connection=$wpdb->get_var('SELECT CONNECTION_ID()');
   if ($wpdb->last_error || !ctype_digit((string)$connection)) return 'failed';
   if (false===$wpdb->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false===$wpdb->query('START TRANSACTION')) return 'failed';
   // Lock cron before object rows when a future event must be verified.
   $cron=null;
   if ($needs_cron) {
    $cron=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE",'cron'));
    if ($wpdb->last_error) throw new RuntimeException('cron');
   }
   $post=$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE",$id));
   if ($wpdb->last_error) throw new RuntimeException('post');
   if ($post===null) { $status='orphan'; $v=array(self::OLD_TARGET=>array(),self::OLD_SETTINGS=>array()); } else {
   $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} FORCE INDEX (post_id) WHERE post_id=%d FOR UPDATE",$id),ARRAY_A);
   if ($wpdb->last_error || !is_array($rows)) throw new RuntimeException('query');
   $v=array_fill_keys(array(self::OLD_TARGET,self::OLD_SETTINGS,self::TARGET,self::SETTINGS,self::MARKER),array());
   foreach ($rows as $row) if (isset($v[$row['meta_key']])) $v[$row['meta_key']][]=$row['meta_value'];
   if ($v[self::MARKER]) $status='seen';
   elseif (count($v[self::OLD_TARGET])!==1 || count($v[self::OLD_SETTINGS])>1) $status='unsupported_source';
   elseif ($v[self::TARGET] || $v[self::SETTINGS]) $status='conflict';
   elseif (!$v[self::OLD_SETTINGS]) {
    // A target without a settings record used the existing default 301 behavior.
    $target=$v[self::OLD_TARGET][0];
    if ($target==='' || is_serialized($target)) $status='unsupported_source';
    else { $copy=array(self::TARGET=>$target,self::MARKER=>'completed'); $status='copied'; }
   } else {
    $s=@unserialize($v[self::OLD_SETTINGS][0],array('allowed_classes'=>false));
    $valid=self::valid_settings($s,$v[self::OLD_TARGET][0]);
    if ($valid && !empty($s['expires']) && empty($s['paused']) && (int)$s['expires']>time()) {
     // Current redirect responses are explicitly non-cacheable only for managed rules with a creation time.
     if (!isset($s['created']) || (!is_int($s['created']) && !is_string($s['created'])) || !ctype_digit((string)$s['created']) || (int)$s['created']<1 || (string)(int)$s['created']!==(string)$s['created'] || !$needs_cron || !self::existing_expiry_event($cron,$id,(int)$s['expires'])) $valid=false;
    }
    if (!$valid) $status='unsupported_settings';
    else { $copy=array(self::TARGET=>$v[self::OLD_TARGET][0],self::SETTINGS=>$v[self::OLD_SETTINGS][0],self::MARKER=>'completed'); $status='copied'; }
   }
   if ($status==='copied') foreach ($copy as $key=>$value) {
    $sql=$wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) SELECT %d,%s,%s WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID() AND @@in_transaction=1",$id,$key,$value,(int)$connection,$lock);
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above against the fixed WordPress postmeta table with bound values.
    if (1!==$wpdb->query($sql)) throw new RuntimeException('insert');
   }
   }
   if ($before_write && in_array($status,array('unsupported_source','unsupported_settings','conflict'),true) && ($v[self::OLD_TARGET] || $v[self::OLD_SETTINGS])) {
    $sql=$wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) SELECT %d,%s,%s WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID() AND @@in_transaction=1",$id,self::MARKER,'completed',(int)$connection,$lock);
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above against the fixed WordPress postmeta table with bound values.
    if (1!==$wpdb->query($sql)) throw new RuntimeException('marker');
    $status='owned_current';
   }
   if (false===$wpdb->query('COMMIT')) throw new RuntimeException('commit');
   $postcommit=$wpdb->get_row($wpdb->prepare('SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(%s) AS lock_owner',$lock),ARRAY_A);
   if ($wpdb->last_error || !is_array($postcommit) || (string)$postcommit['connection_id']!==(string)$connection || (string)$postcommit['lock_owner']!==(string)$connection) $status='commit_uncertain';
  } catch (Throwable $e) { $wpdb->query('ROLLBACK'); return 'failed'; }
  finally { $wpdb->query($wpdb->prepare('SET SESSION innodb_lock_wait_timeout=%d',(int)$timeout)); $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
  if (in_array($status,array('copied','owned_current'),true)) { self::clear_read_cache(); wp_cache_delete($id,'post_meta'); }
  // This is after commit; never invalidate for a skipped or failed copy.
  if ($status==='copied') {
   if (class_exists('AceCrawlRedirects',false)) AceCrawlRedirects::purge($id);
   else {
    clean_post_cache($id);
    if (class_exists('AceCrawl_Frontend_Performance',false)) AceCrawl_Frontend_Performance::clear_post_cache($id);
    if (function_exists('acecrawl_purge_cached_url')) {
     $url=get_permalink($id);
     if ($url) acecrawl_purge_cached_url($url);
     if (!empty($s['source_url']) && is_string($s['source_url']) && $s['source_url']!==$url) acecrawl_purge_cached_url($s['source_url']);
    }
   }
  }
  return $status;
 }
}
