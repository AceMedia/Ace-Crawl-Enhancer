<?php
/** Automatic recovery of legacy general settings. */
defined('ABSPATH') || exit;
function acecrawl_auto_general_settings() {
 global $wpdb;
 // acecrawl-source-only:start
 return 'source_install';
 // acecrawl-source-only:end
 $old='ace_seo_options';$current='acecrawl_options';$marker='acecrawl_auto_general_settings_v1';
 $oldid=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s",$old));
 if($wpdb->last_error)return 'failed';if($oldid===null)return 'no_source';
 $seen=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s",$marker));
 if($wpdb->last_error)return 'failed';if($seen!==null)return 'seen';
 if(wp_using_ext_object_cache() || (defined('WP_CONTENT_DIR')&&(file_exists(WP_CONTENT_DIR.'/object-cache.php')||is_link(WP_CONTENT_DIR.'/object-cache.php'))))return 'unsupported_cache';
 $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$wpdb->options));
 if($wpdb->last_error||strtoupper((string)$engine)!=='INNODB')return 'unsupported_engine';
 $db=AceCrawlLegacyDedicatedDB::open();if(!$db)return 'unsupported';
 $lock='acecrawl-general-'.substr(hash('sha256',serialize(array($wpdb->dbname,$wpdb->prefix))),0,32);
 if('1'!==(string)$db->get_var($db->prepare('SELECT GET_LOCK(%s,2)',$lock))){$db->close();return 'busy';}
 $committing=false;
 try {
  $connection=$db->get_var('SELECT CONNECTION_ID()');if($db->last_error||!ctype_digit((string)$connection))throw new RuntimeException('connection');
  if(false===$db->query('SET SESSION innodb_lock_wait_timeout=3')||false===$db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE')||false===$db->query('START TRANSACTION'))throw new RuntimeException('start');
  $rows=$db->get_results($db->prepare("SELECT option_name,BINARY option_value AS option_value FROM {$db->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name FOR UPDATE",$old,$current,$marker),ARRAY_A);
  if($db->last_error||!is_array($rows))throw new RuntimeException('rows');
  $engine=$db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$db->options));
  if($db->last_error||strtoupper((string)$engine)!=='INNODB')throw new RuntimeException('engine');
  $values=array();foreach($rows as $row)$values[$row['option_name']]=$row['option_value'];
  if(array_key_exists($marker,$values))$status='seen';
  elseif(!array_key_exists($old,$values))$status='no_source';
  elseif(array_key_exists($current,$values))$status='owned_current';
  else {
   $raw=$values[$old];$src=(strlen($raw)<=1048576&&is_serialized($raw))?@unserialize($raw,array('allowed_classes'=>false)):false;
   if(!is_array($src)||!isset($src['general'])||!is_array($src['general']))$status='unsupported_source';
   else {
    $out=array('general'=>array('separator'=>'|','site_name'=>get_bloginfo('name'),'home_title'=>'','home_description'=>get_bloginfo('description')),'social'=>array('facebook_app_id'=>'','twitter_username'=>'','default_image'=>''),'advanced'=>array('clean_permalinks'=>0),'ai'=>array('openai_api_key'=>'','ai_content_analysis'=>0,'ai_keyword_suggestions'=>0,'ai_content_optimization'=>0,'ai_web_search'=>0),'performance'=>array('pagespeed_api_key'=>'','pagespeed_monitoring'=>0,'pagespeed_alerts'=>0,'core_web_vitals'=>0));
    foreach(array('separator','site_name','home_title','home_description') as $key)if(array_key_exists($key,$src['general'])&&is_string($src['general'][$key])&&strlen($src['general'][$key])<=8192)$out['general'][$key]=$src['general'][$key];
    if(array_key_exists('capitalise_names',$src['general'])&&in_array($src['general']['capitalise_names'],array(true,false,0,1,'0','1'),true))$out['general']['capitalise_names']=$src['general']['capitalise_names']?1:0;
    $sql=$db->prepare("INSERT INTO {$db->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",$current,serialize($out),(int)$connection,$lock);
    if(1!==$db->query($sql))throw new RuntimeException('insert');$status='copied';
   }
  }
  if(in_array($status,array('copied','owned_current','unsupported_source'),true)){
   $sql=$db->prepare("INSERT INTO {$db->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",$marker,$status,(int)$connection,$lock);
   if(1!==$db->query($sql))throw new RuntimeException('marker');
  }
  $committing=true;if(false===$db->query('COMMIT'))throw new RuntimeException('commit');
  if(!$db->verify_peer())$status='commit_uncertain';
 }catch(Throwable $e){if(!$committing){$db->query('ROLLBACK');$status='failed';}else $status='commit_uncertain';}
 finally{$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)',$lock));$db->close();wp_cache_delete($current,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');}
 return $status;
}

/** True only when automatic defaults may be created without claiming unresolved legacy settings. */
function acecrawl_general_defaults_allowed( $status ) {
 return in_array( $status, array( 'no_source', 'seen', 'unsupported_source', 'source_install' ), true );
}

/** Preserve newly recovered settings and defer automatic writes while recovery is unresolved. */
function acecrawl_update_automatic_general_options( $options ) {
 if ( false === get_option( 'acecrawl_options', false ) ) {
  $status = acecrawl_auto_general_settings();
  if ( ! acecrawl_general_defaults_allowed( $status ) ) {
   return false;
  }
 }
 return update_option( 'acecrawl_options', $options );
}
