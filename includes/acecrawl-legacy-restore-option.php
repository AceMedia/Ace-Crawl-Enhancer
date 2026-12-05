<?php
/** Reviewed offline restoration of selected legacy settings. */
defined('ABSPATH') || exit;
function acecrawl_legacy_option_map() {
 return array('ace_seo_options'=>'acecrawl_options','ace_seo_settings'=>'acecrawl_settings','ace_seo_social_settings'=>'acecrawl_social_settings','ace_seo_advanced_settings'=>'acecrawl_advanced_settings','ace_seo_retention_options'=>'acecrawl_retention_options','ace_sitemap_powertools_options'=>'acecrawl_sitemap_options');
}
function acecrawl_legacy_option_rows($legacy,$lock=false) {
 global $wpdb;
 $map=acecrawl_legacy_option_map(); if (!isset($map[$legacy])) { throw new RuntimeException('Unsupported option'); }
 $names=array($legacy,$map[$legacy],'acecrawl_restore_' . md5($legacy));
 if ($lock) {
  $sql=$wpdb->prepare("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name FOR UPDATE",$names[0],$names[1],$names[2]);
 } else {
  $sql=$wpdb->prepare("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name",$names[0],$names[1],$names[2]);
 }
 // The fixed query above is prepared, including all three option names.
 $rows=$wpdb->get_results($sql,ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above; the lock clause is a fixed SQL literal.
 if ($wpdb->last_error) { throw new RuntimeException('Cannot read options'); }
 $result=array_fill_keys($names,null); foreach ($rows as $row) { $result[$row['option_name']]=array('value'=>$row['option_value'],'autoload'=>$row['autoload']); } return $result;
}
function acecrawl_legacy_option_hash($legacy,$values) {
 global $wpdb;
 $site_url=home_url('/');
 if (!isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix) || $wpdb->prefix==='' || !is_string($site_url) || $site_url==='') { throw new RuntimeException('Cannot establish site identity'); }
 $site_identity=hash('sha256',serialize(array($site_url,$wpdb->dbname,$wpdb->prefix)));
 foreach ($values as &$record) { if (is_array($record)) { $record['value']=base64_encode($record['value']); } } unset($record);
 $json=wp_json_encode(array('site'=>get_current_blog_id(),'site_identity'=>$site_identity,'legacy'=>$legacy,'values'=>$values),JSON_UNESCAPED_SLASHES);
 if (!is_string($json)) { throw new RuntimeException('Cannot encode review'); } return hash('sha256',$json);
}
function acecrawl_legacy_option_apply($legacy,$expected,$replace=false) {
 global $wpdb;
 if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D',$expected)) { return 'invalid'; }
 $map=acecrawl_legacy_option_map(); if (!isset($map[$legacy])) { return 'unsupported'; }
 $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$wpdb->options));
 if (strtoupper((string)$engine)!=='INNODB') { return 'unsupported_engine'; }
 $tx=$wpdb->get_var('SELECT @@in_transaction'); if ($wpdb->last_error || (string)$tx!=='0') { return 'unsupported_transaction_state'; }
 $timeout=$wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout'); if ($wpdb->last_error || !ctype_digit((string)$timeout) || (int)$timeout<1 || false===$wpdb->query('SET SESSION innodb_lock_wait_timeout = 3')) { return 'unsupported_lock_timeout'; }
 try {
  if (false===$wpdb->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false===$wpdb->query('START TRANSACTION')) { return 'transaction_failed'; }
  $rows=acecrawl_legacy_option_rows($legacy,true); $current=$map[$legacy]; $marker='acecrawl_restore_' . md5($legacy);
  if (!hash_equals(acecrawl_legacy_option_hash($legacy,$rows),$expected)) { $result='changed'; }
  elseif (null!==$rows[$marker]) { $result='seen'; }
  elseif (null===$rows[$legacy]) { $result='missing_source'; }
  elseif (null!==$rows[$current] && !$replace) { $result='conflict'; }
  elseif (strlen($rows[$legacy]['value'])>1048576 || (null!==$rows[$current] && strlen($rows[$current]['value'])>1048576)) { $result='too_large'; }
  else {
   // Preserve the exact overwritten value and autoload state; the source stays untouched.
   $previous=$rows[$current]; if (is_array($previous)) { $previous['value_base64']=base64_encode($previous['value']); unset($previous['value']); }
   $backup=wp_json_encode(array('previous'=>$previous),JSON_UNESCAPED_SLASHES);
   if (!is_string($backup) || false===$wpdb->insert($wpdb->options,array('option_name'=>$marker,'option_value'=>$backup,'autoload'=>'no'),array('%s','%s','%s'))) { throw new RuntimeException('marker failed'); }
   $data=array('option_value'=>$rows[$legacy]['value']);
   if (null===$rows[$current]) { $data['option_name']=$current; $data['autoload']='no'; $write=$wpdb->insert($wpdb->options,$data); }
   else { $write=$wpdb->update($wpdb->options,$data,array('option_name'=>$current),array('%s'),array('%s')); }
   if (false===$write) { throw new RuntimeException('option write failed'); }
   $result='copied';
  }
  if (false===$wpdb->query('COMMIT')) { throw new RuntimeException('commit failed'); }
 } catch (Throwable $e) { $wpdb->query('ROLLBACK'); return 'failed'; }
 finally { $wpdb->query($wpdb->prepare('SET SESSION innodb_lock_wait_timeout = %d',(int)$timeout)); }
 if ($result==='copied') { wp_cache_delete($current,'options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options'); }
 return $result;
}
