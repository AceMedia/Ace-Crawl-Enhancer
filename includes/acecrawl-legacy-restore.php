<?php
/** Reviewed, offline restoration of individual legacy metadata records. */
defined( 'ABSPATH' ) || exit;
function acecrawl_legacy_review_rows($post_id, $kind, $lock = false) {
 global $wpdb;
 $map = array(
  'title' => array('_ace_seo_title','_acecrawl_title','_acecrawl_title_restore_v1'),
  'term-title' => array('_ace_seo_title','_acecrawl_title','_acecrawl_title_restore_v1'),
  'description' => array('_ace_seo_metadesc','_acecrawl_metadesc','_acecrawl_metadesc_restore_v1'),
  'term-description' => array('_ace_seo_desc','_acecrawl_desc','_acecrawl_desc_restore_v1'),
  'canonical' => array('_ace_seo_canonical','_acecrawl_canonical','_acecrawl_canonical_restore_v1'),
  'nofollow' => array('_ace_seo_meta-robots-nofollow','_acecrawl_meta-robots-nofollow','_acecrawl_nofollow_restore_v1'),
  'term-nofollow' => array('_ace_seo_meta-robots-nofollow','_acecrawl_meta-robots-nofollow','_acecrawl_term_nofollow_restore_v1'),
  'term-redirect' => array('_ace_seo_redirect','_acecrawl_redirect','_acecrawl_term_redirect_restore_v1'),
  'advanced-robots' => array('_ace_seo_meta-robots-adv','_acecrawl_meta-robots-adv','_acecrawl_advanced_robots_restore_v1'),
  'focus-keyword' => array('_ace_seo_focuskw','_acecrawl_focuskw','_acecrawl_focuskw_restore_v1'),
  'cornerstone' => array('_ace_seo_is_cornerstone','_acecrawl_is_cornerstone','_acecrawl_cornerstone_restore_v1'),
  'breadcrumb-title' => array('_ace_seo_bctitle','_acecrawl_bctitle','_acecrawl_bctitle_restore_v1'),
  'faq-schema' => array('_ace_seo_faq-schema','_acecrawl_faq-schema','_acecrawl_faq_schema_restore_v1'),
  'unavailable-after' => array('_ace_seo_unavailable_after','_acecrawl_unavailable_after','_acecrawl_unavailable_after_restore_v1'),
  'opengraph-title' => array('_ace_seo_opengraph-title','_acecrawl_opengraph-title','_acecrawl_opengraph-title_restore_v1'),
  'opengraph-description' => array('_ace_seo_opengraph-description','_acecrawl_opengraph-description','_acecrawl_opengraph-description_restore_v1'),
  'opengraph-image' => array('_ace_seo_opengraph-image','_acecrawl_opengraph-image','_acecrawl_opengraph-image_restore_v1'),
  'twitter-title' => array('_ace_seo_twitter-title','_acecrawl_twitter-title','_acecrawl_twitter-title_restore_v1'),
  'twitter-description' => array('_ace_seo_twitter-description','_acecrawl_twitter-description','_acecrawl_twitter-description_restore_v1'),
  'twitter-image' => array('_ace_seo_twitter-image','_acecrawl_twitter-image','_acecrawl_twitter-image_restore_v1'),
  'redirect' => array('_ace_seo_redirect_to','_ace_seo_redirect_settings','_acecrawl_redirect_to','_acecrawl_redirect_settings','_acecrawl_redirect_restore_v1'),
 );
 if (!isset($map[$kind]) || (int)$post_id < 1) { throw new RuntimeException('Invalid record'); }
 $is_term = in_array($kind,array('term-title','term-description','term-nofollow','term-redirect'),true);
 $table = $is_term ? $wpdb->termmeta : $wpdb->postmeta;
 $id_column = $is_term ? 'term_id' : 'post_id';
 $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$table} FORCE INDEX ({$id_column}) WHERE {$id_column} = %d ORDER BY meta_id" . ($lock ? ' FOR UPDATE' : ''),(int)$post_id),ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table, column and lock clause are fixed internally; the object ID is prepared.
 if ($wpdb->last_error) { throw new RuntimeException('Metadata query failed'); }
 $values=array_fill_keys($map[$kind],array());
 foreach ($rows as $row) { if (isset($values[$row['meta_key']])) { $values[$row['meta_key']][]=$row['meta_value']; } }
 return $values;
}
function acecrawl_legacy_review_hash($post_id, $kind, $values) {
 global $wpdb;
 $site_url=home_url('/');
 if (!isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix) || $wpdb->prefix==='' || !is_string($site_url) || $site_url==='') { throw new RuntimeException('Cannot establish site identity'); }
 $site_identity=hash('sha256',serialize(array($site_url,$wpdb->dbname,$wpdb->prefix)));
 foreach ($values as &$entries) { foreach ($entries as &$entry) { $entry=base64_encode($entry); } unset($entry); } unset($entries);
 $encoded=wp_json_encode(array('site'=>get_current_blog_id(),'site_identity'=>$site_identity,'post'=>(int)$post_id,'kind'=>$kind,'values'=>$values),JSON_UNESCAPED_SLASHES);
 if (!is_string($encoded)) { throw new RuntimeException('Cannot encode review data'); }
 return hash('sha256',$encoded);
}
function acecrawl_legacy_review_apply($post_id,$kind,$expected) {
 global $wpdb;
 $is_term = in_array($kind,array('term-title','term-description','term-nofollow','term-redirect'),true);
 $object = $is_term ? get_term($post_id) : get_post($post_id);
 if (!preg_match('/^[a-f0-9]{64}$/D',(string)$expected) || !$object || is_wp_error($object)) { return 'invalid'; }
 $table = $is_term ? $wpdb->termmeta : $wpdb->postmeta;
 $id_column = $is_term ? 'term_id' : 'post_id';
 $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',$table));
 if (strtoupper((string)$engine)!=='INNODB') { return 'unsupported_engine'; }
 $transaction=$wpdb->get_var('SELECT @@in_transaction');
 if ($wpdb->last_error || (string)$transaction!=='0') { return 'unsupported_transaction_state'; }
 $timeout=$wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
 if ($wpdb->last_error || !ctype_digit((string)$timeout) || (int)$timeout < 1) { return 'unsupported_lock_timeout'; }
 if (false===$wpdb->query('SET SESSION innodb_lock_wait_timeout = 3')) { return 'unsupported_lock_timeout'; }
 try {
  if (false===$wpdb->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false===$wpdb->query('START TRANSACTION')) { return 'transaction_failed'; }

  $values=acecrawl_legacy_review_rows($post_id,$kind,true); $keys=array_keys($values);
  if (!hash_equals(acecrawl_legacy_review_hash($post_id,$kind,$values),$expected)) { $status='changed'; }
  elseif ($kind!=='redirect') {
   if ($values[$keys[2]]) { $status='seen'; }
   elseif (count($values[$keys[0]])!==1 || is_serialized($values[$keys[0]][0])) { $status='unsupported_source'; }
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
   if (false===$wpdb->insert($table,array($id_column=>(int)$post_id,'meta_key'=>$key,'meta_value'=>$value),array('%d','%s','%s'))) { throw new RuntimeException('insert failed'); }
  }
  if (false===$wpdb->query('COMMIT')) { throw new RuntimeException('commit failed'); }
 } catch (Throwable $e) { $wpdb->query('ROLLBACK'); return 'failed'; } finally { $wpdb->query($wpdb->prepare('SET SESSION innodb_lock_wait_timeout = %d', (int)$timeout)); }
 if ($status==='copied') { wp_cache_delete((int)$post_id,$is_term ? 'term_meta' : 'post_meta'); }
 return $status;
}
