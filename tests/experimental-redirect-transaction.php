<?php
/** Experimental ONLY. Call only in explicitly authorised disposable fixture databases. */
function acecrawl_experimental_redirect_copy( $post_id ) {
 global $wpdb;
 if ( ! defined('WP_CLI') || ! WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES' ) { throw new RuntimeException('Explicit disposable local test setup required'); }
 $post_id = (int) $post_id;
 if ($post_id < 1) { return 'invalid'; }
 $marker = '_acecrawl_redirect_migration_v1';
 $keys = array('_ace_seo_redirect_to','_ace_seo_redirect_settings','_acecrawl_redirect_to','_acecrawl_redirect_settings',$marker);
 $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->postmeta));
 if (strtoupper((string)$engine) !== 'INNODB') { return 'unsupported_engine'; }
 // @@in_transaction is deliberately required: do not commit a caller's transaction.
 $in_transaction = $wpdb->get_var('SELECT @@in_transaction');
 if ($wpdb->last_error || (string)$in_transaction !== '0') { return 'unsupported_transaction_state'; }
 if (false === $wpdb->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || false === $wpdb->query('START TRANSACTION')) { return 'transaction_failed'; }
 $status = 'failed';
 try {
  // The non-unique post_id index and SERIALIZABLE next-key locks cover existing rows and inserts for this post.
  $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} FORCE INDEX (post_id) WHERE post_id = %d FOR UPDATE", $post_id), ARRAY_A);
  if ($wpdb->last_error) { throw new RuntimeException('metadata lock failed'); }
  $values = array_fill_keys($keys, array());
  foreach ($rows as $row) { if (isset($values[$row['meta_key']])) { $values[$row['meta_key']][] = $row['meta_value']; } }
  if ($values[$marker]) { $status = 'seen'; }
  elseif (count($values[$keys[0]]) !== 1 || count($values[$keys[1]]) !== 1) { $status = 'unsupported_legacy_pair'; }
  elseif ($values[$keys[2]] || $values[$keys[3]]) { $status = 'conflict'; }
  else {
   $settings = @unserialize($values[$keys[1]][0], array('allowed_classes' => false));
   if (!is_array($settings) || !isset($settings['target']) || $settings['target'] !== $values[$keys[0]][0] || !empty($settings['expires']) || !empty($settings['trash'])) { $status = 'unsupported_settings'; }
   else {
    foreach (array($keys[2] => $values[$keys[0]][0], $keys[3] => $values[$keys[1]][0], $marker => 'completed') as $key => $value) {
     if (false === $wpdb->insert($wpdb->postmeta, array('post_id'=>$post_id,'meta_key'=>$key,'meta_value'=>$value),array('%d','%s','%s'))) { throw new RuntimeException('insert failed'); }
    }
    $status = 'copied';
   }
  }
  if (false === $wpdb->query('COMMIT')) { throw new RuntimeException('commit failed'); }
 } catch (Throwable $e) { $wpdb->query('ROLLBACK'); return 'failed'; }
 if ($status === 'copied') { wp_cache_delete($post_id, 'post_meta'); }
 return $status;
}
