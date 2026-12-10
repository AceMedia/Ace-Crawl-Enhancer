<?php
/** Experimental CLI review flow. Not loaded by the release. */
function acecrawl_experimental_review_rows($post_id, $kind, $lock = false) {
 global $wpdb;
 if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES') { throw new RuntimeException('Explicit disposable local test setup required'); }
 $map = array(
  'title' => array('_ace_seo_title','_acecrawl_title','_acecrawl_title_restore_v1'),
  'redirect' => array('_ace_seo_redirect_to','_ace_seo_redirect_settings','_acecrawl_redirect_to','_acecrawl_redirect_settings','_acecrawl_redirect_restore_v1'),
 );
 if (!isset($map[$kind]) || (int)$post_id < 1) { throw new RuntimeException('Invalid record'); }
 $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} FORCE INDEX (post_id) WHERE post_id = %d ORDER BY meta_id" . ($lock ? ' FOR UPDATE' : ''),(int)$post_id),ARRAY_A);
 if ($wpdb->last_error) { throw new RuntimeException('Metadata query failed'); }
 $values=array_fill_keys($map[$kind],array());
 foreach ($rows as $row) { if (isset($values[$row['meta_key']])) { $values[$row['meta_key']][]=$row['meta_value']; } }
 return $values;
}
function acecrawl_experimental_review_hash($post_id, $kind, $values) {
 $encoded=wp_json_encode(array('site'=>get_current_blog_id(),'post'=>(int)$post_id,'kind'=>$kind,'values'=>$values),JSON_UNESCAPED_SLASHES);
 if (!is_string($encoded)) { throw new RuntimeException('Cannot encode review data'); }
 return hash('sha256',$encoded);
}
function acecrawl_experimental_review_apply($post_id,$kind,$expected) {
 global $wpdb;
 if (!preg_match('/^[a-f0-9]{64}$/D',(string)$expected) || !get_post($post_id)) { return 'invalid'; }
 $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',$wpdb->postmeta));
 if (strtoupper((string)$engine)!=='INNODB') { return 'unsupported_engine'; }
 $transaction=$wpdb->get_var('SELECT @@in_transaction');
 if ($wpdb->last_error || (string)$transaction!=='0') { return 'unsupported_transaction_state'; }
 if (false===$wpdb->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false===$wpdb->query('START TRANSACTION')) { return 'transaction_failed'; }
 try {
  $values=acecrawl_experimental_review_rows($post_id,$kind,true); $keys=array_keys($values);
  if (!hash_equals(acecrawl_experimental_review_hash($post_id,$kind,$values),$expected)) { $status='changed'; }
  elseif ($kind==='title') {
   if ($values[$keys[2]]) { $status='seen'; }
   elseif (count($values[$keys[0]])!==1) { $status='unsupported_source'; }
   elseif ($values[$keys[1]]) { $status='conflict'; }
   else { $copy=array($keys[1]=>$values[$keys[0]][0],$keys[2]=>'completed'); $status='copied'; }
  } else {
   if ($values[$keys[4]]) { $status='seen'; }
   elseif (count($values[$keys[0]])!==1 || count($values[$keys[1]])!==1) { $status='unsupported_source'; }
   elseif ($values[$keys[2]] || $values[$keys[3]]) { $status='conflict'; }
   else {
    $s=@unserialize($values[$keys[1]][0], array('allowed_classes' => false));
    if (!is_array($s) || !isset($s['target']) || $s['target']!==$values[$keys[0]][0] || !empty($s['expires']) || !empty($s['trash'])) { $status='unsupported_settings'; }
    else { $copy=array($keys[2]=>$values[$keys[0]][0],$keys[3]=>$values[$keys[1]][0],$keys[4]=>'completed'); $status='copied'; }
   }
  }
  if ($status==='copied') foreach ($copy as $key=>$value) {
   if (false===$wpdb->insert($wpdb->postmeta,array('post_id'=>(int)$post_id,'meta_key'=>$key,'meta_value'=>$value),array('%d','%s','%s'))) { throw new RuntimeException('insert failed'); }
  }
  if (false===$wpdb->query('COMMIT')) { throw new RuntimeException('commit failed'); }
 } catch (Throwable $e) { $wpdb->query('ROLLBACK'); return 'failed'; }
 if ($status==='copied') { wp_cache_delete((int)$post_id,'post_meta'); }
 return $status;
}
