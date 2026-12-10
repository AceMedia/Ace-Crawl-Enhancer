<?php
/** Automatic recovery of supported legacy scalar SEO metadata. */
defined('ABSPATH') || exit;
final class AceCrawlLegacyScalarAuto {
 private static $cleaning=array(); private static $reading=array(); private static $site_gate=array(); private static $empty=array();
 private static function map() { return array(
  'post'=>array(
   '_acecrawl_metadesc'=>array('_ace_seo_metadesc','_acecrawl_metadesc_restore_v1'),
   '_acecrawl_canonical'=>array('_ace_seo_canonical','_acecrawl_canonical_restore_v1'),
   '_acecrawl_opengraph-title'=>array('_ace_seo_opengraph-title','_acecrawl_opengraph-title_restore_v1'),
   '_acecrawl_opengraph-description'=>array('_ace_seo_opengraph-description','_acecrawl_opengraph-description_restore_v1'),
   '_acecrawl_opengraph-image'=>array('_ace_seo_opengraph-image','_acecrawl_opengraph-image_restore_v1'),
   '_acecrawl_twitter-title'=>array('_ace_seo_twitter-title','_acecrawl_twitter-title_restore_v1'),
   '_acecrawl_twitter-description'=>array('_ace_seo_twitter-description','_acecrawl_twitter-description_restore_v1'),
   '_acecrawl_twitter-image'=>array('_ace_seo_twitter-image','_acecrawl_twitter-image_restore_v1'),
  ),
  'term'=>array('_acecrawl_title'=>array('_ace_seo_title','_acecrawl_title_restore_v1'),'_acecrawl_desc'=>array('_ace_seo_desc','_acecrawl_desc_restore_v1'),'_acecrawl_redirect'=>array('_ace_seo_redirect','_acecrawl_term_redirect_restore_v1')),
 ); }
 public static function old_map($type) { $all=self::map();if(!isset($all[$type]))return array();$out=array();foreach($all[$type] as $current=>$pair)$out[$pair[0]]=$current;return $out; }
 private static function tables($type) { global $wpdb; return $type==='post'?array($wpdb->posts,$wpdb->postmeta,'ID','post_id','post_meta'):array($wpdb->terms,$wpdb->termmeta,'term_id','term_id','term_meta'); }
 private static function site($type) { global $wpdb; return $wpdb->dbname.':'.$wpdb->prefix.':'.$type; }
 public static function register() {
  foreach(array('post','term') as $type) { add_filter('get_'.$type.'_metadata',array(__CLASS__,'read'),999,4);foreach(array('add','update','delete') as $op)add_filter($op.'_'.$type.'_metadata',array(__CLASS__,'before'),999,5);foreach(array('added','updated','deleted') as $op)add_action($op.'_'.$type.'_meta',array(__CLASS__,'clear'),999,4); }
  add_action('switch_blog',array(__CLASS__,'clear'),999,0);
  add_action('admin_notices',array(__CLASS__,'notice'));
 }
 public static function notice() {
  if (!current_user_can('manage_options')) return;
  if (get_option('acecrawl_auto_scalar_bulk_delete_blocked_v1')==='1') echo '<div class="notice notice-warning"><p>' . esc_html__('A bulk deletion of SEO metadata was blocked while older data exists. Review the legacy data before trying again.', 'ace-crawl-enhancer') . '</p></div>';
  if (get_option('acecrawl_auto_scalar_needs_review_v1')==='1') echo '<div class="notice notice-warning"><p>' . esc_html__('Some legacy SEO metadata could not be recovered automatically. Review the older values before relying on them.', 'ace-crawl-enhancer') . '</p></div>';
 }
 public static function clear($meta_id=null,$id=null,$key=null,$value=null) {
  if ($key===null) {self::$site_gate=array();self::$empty=array();return;}
  foreach(self::map() as $items)foreach($items as $pair)if($key===$pair[0]||$key===$pair[1]){self::$site_gate=array();self::$empty=array();return;}
 }
 private static function may_exist($type) {
  global $wpdb;$site=self::site($type);if(array_key_exists($site,self::$site_gate))return self::$site_gate[$site];$map=self::map()[$type];$keys=array();foreach($map as $pair){$keys[]=$pair[0];$keys[]=$pair[1];}
  $placeholders=implode(',',array_fill(0,count($keys),'%s'));$table=self::tables($type)[1];
  $sql=$wpdb->prepare("SELECT meta_id FROM {$table} WHERE meta_key IN ($placeholders) LIMIT 1",$keys);
  // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed WordPress post/term table, generated placeholders and bound metadata keys.
  $found=$wpdb->get_var($sql);if($wpdb->last_error)return true;return self::$site_gate[$site]=($found!==null);
 }
 public static function read($check,$id,$key,$single) {
  if($check!==null)return $check;$type=current_filter()==='get_term_metadata'?'term':'post';$map=self::map();if(!isset($map[$type][$key])||!self::may_exist($type))return $check;
  global $wpdb;$table=self::tables($type);$token=self::site($type).':'.(int)$id.':'.$key;if(isset(self::$reading[$token]))return $check;if(isset(self::$empty[$token]))return null;$pair=$map[$type][$key];
  $pre=$wpdb->get_results($wpdb->prepare("SELECT meta_key FROM {$table[1]} WHERE {$table[3]}=%d AND meta_key IN (%s,%s)",$id,$pair[0],$pair[1]),ARRAY_A);if($wpdb->last_error||!is_array($pre))return null;if(!$pre){self::$empty[$token]=true;return null;}
  self::$reading[$token]=true;try{$status=self::copy($type,$id,$key);if(in_array($status,array('copied','owned_current','seen','unsupported_source'),true) && function_exists('acecrawl_auto_scalar_maybe_schedule'))acecrawl_auto_scalar_maybe_schedule();if(!in_array($status,array('copied','owned_current','seen'),true))return null;$rows=$wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$table[1]} WHERE {$table[3]}=%d AND meta_key=%s ORDER BY meta_id",$id,$key));if($wpdb->last_error||!is_array($rows))return null;if(!$rows){wp_cache_delete($id,$table[4]);return null;}return array_map('maybe_unserialize',$rows);}finally{unset(self::$reading[$token]);}
 }
 public static function before($check,$id,$key,$value,$extra) {
  if($check!==null)return $check;$type=strpos(current_filter(),'_term_metadata')!==false?'term':'post';$map=self::map();if(!isset($map[$type][$key]))return $check;global $wpdb;$table=self::tables($type);$pair=$map[$type][$key];
  if(strpos(current_filter(),'delete_')===0 && $extra){$found=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$table[1]} WHERE meta_key=%s LIMIT 1",$pair[0]));if($wpdb->last_error)return false;if($found===null)return null;add_option('acecrawl_auto_scalar_bulk_delete_blocked_v1','1','',false);return false;}
  $old=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$table[1]} WHERE {$table[3]}=%d AND meta_key=%s LIMIT 1",$id,$pair[0]));if($wpdb->last_error)return false;if($old===null)return null;self::clear();$status=self::copy($type,$id,$key,true);return in_array($status,array('copied','owned_current','seen'),true)?null:false;
 }
 public static function copy($type,$id,$key,$before_write=false) {
  global $wpdb; $cleanup_key=$wpdb->dbname.':'.$wpdb->prefix.':'.$type.':'.(int)$id.':'.$key; if(isset(self::$cleaning[$cleanup_key])) return 'busy';
  global $wpdb;$id=(int)$id;$map=self::map();if($id<1||!isset($map[$type][$key])||empty($wpdb->dbname)||(!isset($wpdb->prefix)||!is_string($wpdb->prefix)))return 'unsupported';$pair=$map[$type][$key];$t=self::tables($type);
  $pre=$wpdb->get_results($wpdb->prepare("SELECT meta_key FROM {$t[1]} WHERE {$t[3]}=%d AND meta_key IN (%s,%s)",$id,$pair[0],$pair[1]),ARRAY_A);if($wpdb->last_error||!is_array($pre))return 'failed';$old=false;foreach($pre as $row){if($row['meta_key']===$pair[1])return 'seen';$old=true;}if(!$old)return 'no_legacy';
  foreach(array($t[0],$t[1]) as $table){$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));if($wpdb->last_error||strtoupper((string)$engine)!=='INNODB')return 'unsupported';}
  $db=AceCrawlLegacyDedicatedDB::open();if(!$db)return 'unsupported';$committing=false;
  $lock='acecrawl-scalar-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix,$type,$id,$key))),0,32);if('1'!==(string)$db->get_var($db->prepare('SELECT GET_LOCK(%s, 1)',$lock))){$db->close();return 'busy';}
  try {if(false===$db->query('SET SESSION innodb_lock_wait_timeout=3'))return 'failed';$connection=$db->get_var('SELECT CONNECTION_ID()');if($db->last_error||!ctype_digit((string)$connection))return 'failed';if(false===$db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE')||false===$db->query('START TRANSACTION'))return 'failed';
   // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed WordPress posts/terms table and its matching ID column; object ID is prepared.
   $object=$db->get_var($db->prepare("SELECT {$t[2]} FROM {$t[0]} WHERE {$t[2]}=%d FOR UPDATE",$id));if($db->last_error)throw new RuntimeException('object');
   if($object===null)$status='orphan';else{$rows=$db->get_results($db->prepare("SELECT meta_key,meta_value FROM {$t[1]} FORCE INDEX ({$t[3]}) WHERE {$t[3]}=%d ORDER BY meta_id FOR UPDATE",$id),ARRAY_A);if($db->last_error||!is_array($rows))throw new RuntimeException('metadata');foreach(array($t[0],$t[1]) as $table){$engine=$db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));if($db->last_error||strtoupper((string)$engine)!=='INNODB')throw new RuntimeException('engine changed');}$v=array_fill_keys(array($pair[0],$key,$pair[1]),array());foreach($rows as $row)if(isset($v[$row['meta_key']]))$v[$row['meta_key']][]=$row['meta_value'];
    if($v[$pair[1]])$status='seen';elseif(!$v[$pair[0]])$status='no_legacy';elseif($v[$key]){$status='owned_current';$write=array($pair[1]=>'completed');}elseif(count($v[$pair[0]])!==1||is_serialized($v[$pair[0]][0]))$status='unsupported_source';else{$status='copied';$write=array($key=>$v[$pair[0]][0],$pair[1]=>'completed');}
    if($before_write&&$status==='unsupported_source'){$status='owned_current';$write=array($pair[1]=>'completed');}
    if(isset($write))foreach($write as $name=>$value){
     $sql=$db->prepare("INSERT INTO {$t[1]} ({$t[3]},meta_key,meta_value) SELECT %d,%s,%s WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",$id,$name,$value,(int)$connection,$lock);
     // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed WordPress post/term table and ID column; values were bound immediately above.
     if(1!==$db->query($sql))throw new RuntimeException('insert');
    }
   }
   $committing=true;if(false===$db->query('COMMIT'))throw new RuntimeException('commit');$after=$db->get_row($db->prepare('SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(%s) AS lock_owner',$lock),ARRAY_A);if($db->last_error||!is_array($after)||(string)$after['connection_id']!==(string)$connection||(string)$after['lock_owner']!==(string)$connection||!$db->verify_peer())$status='commit_uncertain';
  }catch(Throwable $e){if(!$committing){$db->query('ROLLBACK');return 'failed';}$status='commit_uncertain';}finally{$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)',$lock));$db->close();}
  if(in_array($status,array('copied','owned_current','commit_uncertain'),true)){try{self::clear();wp_cache_delete($id,$t[4]);}catch(Throwable $e){return 'verification_failed';}}
  if(in_array($status,array('copied','commit_uncertain'),true)) {self::$cleaning[$cleanup_key]=true;try {if($type==='post'){clean_post_cache($id);if(class_exists('AceCrawl_Frontend_Performance',false))AceCrawl_Frontend_Performance::clear_post_cache($id);$url=get_permalink($id);}else{clean_term_cache($id);$url=get_term_link($id);}if(is_string($url)&&$url!==''&&!is_wp_error($url)&&function_exists('acecrawl_purge_cached_url'))acecrawl_purge_cached_url($url);}catch(Throwable $e){return 'verification_failed';}finally{unset(self::$cleaning[$cleanup_key]);}}
  return $status;
 }
}
