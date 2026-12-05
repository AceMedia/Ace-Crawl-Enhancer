<?php
/** Disposable-lab command only; this file is not loaded by the plugin or release. */
if (!defined('WP_CLI') || !WP_CLI) { throw new RuntimeException('WP-CLI required'); }
require_once __DIR__ . '/experimental-legacy-review.php';
WP_CLI::add_command('acecrawl-experimental-review', function($args,$assoc) {
 if (getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES') { WP_CLI::error('Explicit disposable local test setup required'); }
 $post=isset($assoc['post']) ? (int)$assoc['post'] : 0; $kind=$assoc['kind'] ?? '';
 if (!$post || !in_array($kind,array('title','redirect'),true) || !get_post($post)) { WP_CLI::error('Specify an existing --post and --kind=title or redirect.'); }
 if (!isset($assoc['apply-hash'])) {
  $values=acecrawl_experimental_review_rows($post,$kind);
  WP_CLI::line(wp_json_encode(array('site'=>get_current_blog_id(),'post'=>$post,'kind'=>$kind,'values'=>$values,'review_hash'=>acecrawl_experimental_review_hash($post,$kind,$values)),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
  WP_CLI::warning('Review these values; restoring an old value can undo an earlier deletion. The hash authorises only this exact snapshot.');
  return;
 }
 $result=acecrawl_experimental_review_apply($post,$kind,$assoc['apply-hash']);
 if ($result!=='copied') { WP_CLI::error('No data restored: '.$result); }
 WP_CLI::success('Reviewed values restored; original legacy rows retained.');
});
