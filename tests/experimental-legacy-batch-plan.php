<?php
/** Disposable-only prototype of a bounded, reviewed, per-site metadata batch. */
defined('ABSPATH') || exit;
function acecrawl_experimental_batch_guard() {
 if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') { throw new RuntimeException('Explicit disposable local test setup required'); }
}
function acecrawl_experimental_batch_identity() {
 global $wpdb; $site_url=home_url('/');
 if (!isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix) || $wpdb->prefix==='' || !is_string($site_url) || $site_url==='') { throw new RuntimeException('Cannot establish site identity'); }
 return hash('sha256',serialize(array($site_url,$wpdb->dbname,$wpdb->prefix)));
}
function acecrawl_experimental_batch_digest($plan) {
 $bytes=wp_json_encode($plan,JSON_UNESCAPED_SLASHES);
 if (!is_string($bytes)) { throw new RuntimeException('Cannot encode plan'); }
 return hash('sha256',$bytes);
}
function acecrawl_experimental_batch_plan($kind,$after=0,$limit=50) {
 acecrawl_experimental_batch_guard(); global $wpdb;
 // A deliberately small scope: other metadata needs separate semantic review.
 $map=array('title'=>array('post','_ace_seo_title'),'description'=>array('post','_ace_seo_metadesc'),'term-title'=>array('term','_ace_seo_title'),'term-description'=>array('term','_ace_seo_desc'));
 if (!isset($map[$kind]) || !is_int($after) || $after<0 || !is_int($limit) || $limit<1 || $limit>100) { throw new InvalidArgumentException('Invalid batch'); }
 $term=$map[$kind][0]==='term'; $table=$term ? $wpdb->termmeta : $wpdb->postmeta; $id=$term?'term_id':'post_id';
 $rows=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT {$id} FROM {$table} WHERE {$id} > %d AND meta_key = %s ORDER BY {$id} ASC LIMIT %d",$after,$map[$kind][1],$limit));
 if ($wpdb->last_error || !is_array($rows)) { throw new RuntimeException('Cannot enumerate batch'); }
 $records=array();
 foreach ($rows as $raw_id) {
  if (!ctype_digit((string)$raw_id) || (int)$raw_id < 1 || (string)(int)$raw_id!==(string)$raw_id) { throw new RuntimeException('Unsupported object ID'); }
  $id_value=(int)$raw_id; $values=acecrawl_legacy_review_rows($id_value,$kind); $encoded=$values;
  foreach ($encoded as &$entries) { foreach ($entries as &$entry) { if (strlen($entry)>4096) { throw new RuntimeException('Metadata exceeds review limit'); } $entry=base64_encode($entry); } unset($entry); } unset($entries);
  $records[]=array('id'=>$id_value,'review_hash'=>acecrawl_legacy_review_hash($id_value,$kind,$values),'values_base64'=>$encoded);
 }
 return array('format'=>1,'site'=>(int)get_current_blog_id(),'site_identity'=>acecrawl_experimental_batch_identity(),'kind'=>$kind,'after'=>$after,'limit'=>$limit,'records'=>$records);
}
function acecrawl_experimental_batch_apply($plan,$approved_digest) {
 acecrawl_experimental_batch_guard(); global $wpdb;
 if (!is_array($plan) || !is_string($approved_digest) || !preg_match('/^[a-f0-9]{64}$/D',$approved_digest) || !hash_equals(acecrawl_experimental_batch_digest($plan),$approved_digest) || ($plan['format']??null)!==1 || ($plan['site']??null)!==(int)get_current_blog_id() || ($plan['site_identity']??'')!==acecrawl_experimental_batch_identity() || !isset($plan['records']) || !is_array($plan['records']) || count($plan['records'])>100 || !in_array($plan['kind']??'',array('title','description','term-title','term-description'),true)) { throw new RuntimeException('Invalid or wrong-site plan'); }
 $out=array(); $ids=array();
 foreach ($plan['records'] as $record) {
  if (!is_array($record) || !isset($record['id'],$record['review_hash'],$record['values_base64']) || !is_int($record['id']) || $record['id']<1 || isset($ids[$record['id']]) || !is_string($record['review_hash']) || !preg_match('/^[a-f0-9]{64}$/D',$record['review_hash']) || !is_array($record['values_base64'])) { throw new RuntimeException('Invalid plan record'); }
  $ids[$record['id']]=true;
  $suffix=in_array($plan['kind'],array('title','term-title'),true) ? 'title' : ($plan['kind']==='description' ? 'metadesc' : 'desc');
  $expected_keys=array('_ace_seo_'.$suffix,'_acecrawl_'.$suffix,'_acecrawl_'.$suffix.'_restore_v1');
  if (array_keys($record['values_base64'])!==$expected_keys) { throw new RuntimeException('Invalid review fields'); }
  $decoded=array();
  foreach ($record['values_base64'] as $key=>$entries) {
   if (!is_array($entries) || count($entries)>100) { throw new RuntimeException('Invalid review values'); }
   $decoded[$key]=array(); foreach ($entries as $entry) {
    if (!is_string($entry) || strlen($entry)>5464 || false===($value=base64_decode($entry,true)) || base64_encode($value)!==$entry || strlen($value)>4096) { throw new RuntimeException('Invalid review value'); }
    $decoded[$key][]=$value;
   }
  }
  if (!hash_equals(acecrawl_legacy_review_hash($record['id'],$plan['kind'],$decoded),$record['review_hash'])) { throw new RuntimeException('Review values do not match fingerprint'); }
 }
 foreach ($plan['records'] as $record) {
  $id=$record['id'];
  $status=acecrawl_legacy_review_apply($id,$plan['kind'],$record['review_hash']);
  if ($status==='changed') {
   // A completed marker is never overwritten. It may represent an earlier partial run
   // or a deliberate later edit/deletion, both of which require no automatic write.
   $current=acecrawl_legacy_review_rows($id,$plan['kind']); $keys=array_keys($current);
   if (isset($current[$keys[2]]) && $current[$keys[2]]===array('completed')) { $status='already_seen'; }
  }
  $out[]=array('id'=>$id,'status'=>$status);
 }
 return $out;
}
