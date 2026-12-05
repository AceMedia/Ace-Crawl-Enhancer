<?php
/** Experimental, opt-out-preserving automatic recovery of legacy presentation settings. */
defined('ABSPATH') || exit;
function acecrawl_auto_general_settings() {
 // acecrawl-source-only:start
 // Source checkouts retain the original names and do not need the release migration.
 return 'source_install';
 // acecrawl-source-only:end
 global $wpdb;
 $old='ace_seo_options'; $current='acecrawl_options'; $marker='acecrawl_auto_general_settings_v1';
 $oldrow=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s",$old));
 if ($wpdb->last_error) return 'failed';
 if (null===$oldrow) return 'no_source';
 $already=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s",$marker));
 if ($wpdb->last_error) return 'failed';
 if (null!==$already) return 'seen';
 $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$wpdb->options));
 if ($wpdb->last_error || strtoupper((string)$engine)!=='INNODB') return 'unsupported_engine';
 $tx=$wpdb->get_var('SELECT @@in_transaction');
 if ($wpdb->last_error || (string)$tx!=='0') return 'unsupported_transaction';
 $connection=$wpdb->get_var('SELECT CONNECTION_ID()');
 if ($wpdb->last_error || !ctype_digit((string)$connection)) return 'unsupported_connection';
 $timeout=$wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
 if ($wpdb->last_error || !ctype_digit((string)$timeout) || (int)$timeout<1) return 'unsupported_timeout';
 if (false===$wpdb->query('SET SESSION innodb_lock_wait_timeout = 3')) return 'failed';
 $default=array(
  'general'=>array('separator'=>'|','site_name'=>get_bloginfo('name'),'home_title'=>'','home_description'=>get_bloginfo('description')),
  'social'=>array('facebook_app_id'=>'','twitter_username'=>'','default_image'=>''),
  'advanced'=>array('clean_permalinks'=>0),
  'ai'=>array('openai_api_key'=>'','ai_content_analysis'=>0,'ai_keyword_suggestions'=>0,'ai_content_optimization'=>0,'ai_web_search'=>0),
  'performance'=>array('pagespeed_api_key'=>'','pagespeed_monitoring'=>0,'pagespeed_alerts'=>0,'core_web_vitals'=>0),
 );
 $result='failed';
 try {
  if (false===$wpdb->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false===$wpdb->query('START TRANSACTION')) throw new RuntimeException('transaction');
  $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name FOR UPDATE",$old,$current,$marker),ARRAY_A);
  if ($wpdb->last_error || !is_array($rows)) throw new RuntimeException('read');
  $values=array(); foreach($rows as $row) $values[$row['option_name']]=$row['option_value'];
  if (array_key_exists($marker,$values)) $result='seen';
  elseif (!array_key_exists($old,$values)) $result='no_source';
  elseif (array_key_exists($current,$values)) $result='owned_current';
  else {
   $raw=$values[$old];
   if (strlen($raw)>1048576 || !is_serialized($raw)) $result='unsupported_source';
   else {
    $source=@unserialize($raw,array('allowed_classes'=>false));
    if (!is_array($source) || !isset($source['general']) || !is_array($source['general'])) $result='unsupported_source';
    else {
     foreach (array('separator','site_name','home_title','home_description') as $key) {
      if (array_key_exists($key,$source['general']) && is_string($source['general'][$key]) && strlen($source['general'][$key])<=8192) $default['general'][$key]=$source['general'][$key];
     }
     if (array_key_exists('capitalise_names',$source['general']) && in_array($source['general']['capitalise_names'],array(true,false,0,1,'0','1'),true)) $default['general']['capitalise_names']=$source['general']['capitalise_names'] ? 1 : 0;
     $write=$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()=%d AND @@in_transaction=1",$current,serialize($default),(int)$connection));
     if ($write!==1 || $wpdb->last_error) throw new RuntimeException('insert');
     $result='copied';
    }
   }
  }
  if (in_array($result,array('copied','owned_current','unsupported_source'),true)) {
   $write=$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()=%d AND @@in_transaction=1",$marker,$result,(int)$connection));
   if ($write!==1 || $wpdb->last_error) throw new RuntimeException('marker');
  }
  $check=$wpdb->get_var('SELECT CONNECTION_ID()');
  $active=$wpdb->get_var('SELECT @@in_transaction');
  if ((string)$check!==(string)$connection || (string)$active!=='1' || false===$wpdb->query('COMMIT')) throw new RuntimeException('commit');
  $after=$wpdb->get_var('SELECT CONNECTION_ID()');
  if ($wpdb->last_error || (string)$after!==(string)$connection) throw new RuntimeException('commit connection lost');
 } catch (Throwable $e) { $wpdb->query('ROLLBACK'); $result='failed'; }
 finally { $wpdb->query($wpdb->prepare('SET SESSION innodb_lock_wait_timeout = %d',(int)$timeout)); }
 if (in_array($result,array('copied','failed'),true)) {
  wp_cache_delete($current,'options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options');
 }
 return $result;
}
