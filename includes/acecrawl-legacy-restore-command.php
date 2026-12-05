<?php
/** Manually reviewed offline legacy restoration command. */
if (!defined('WP_CLI') || !WP_CLI) { throw new RuntimeException('WP-CLI required'); }
require_once __DIR__ . '/acecrawl-legacy-restore.php';
WP_CLI::add_command('acecrawl legacy-restore', function($args,$assoc) {
 $raw_post=$assoc['post'] ?? ''; $kind=$assoc['kind'] ?? '';
 if (!is_string($raw_post) || !preg_match('/^[1-9][0-9]*$/D',$raw_post) || (string)(int)$raw_post !== $raw_post || !is_string($kind) || !in_array($kind,array('title','redirect'),true)) { WP_CLI::error('Specify an existing --post and --kind=title or redirect.'); }
 $post=(int)$raw_post;
 if (!get_post($post) || (isset($assoc['apply-hash']) && !is_string($assoc['apply-hash']))) { WP_CLI::error('Invalid post or review hash.'); }
 if (!isset($assoc['apply-hash'])) {
  $values=acecrawl_legacy_review_rows($post,$kind);
  WP_CLI::line(wp_json_encode(array('site'=>get_current_blog_id(),'post'=>$post,'kind'=>$kind,'values'=>$values,'review_hash'=>acecrawl_legacy_review_hash($post,$kind,$values)),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
  WP_CLI::warning('Review these values; restoring an old value can undo an earlier deletion. The hash authorises only this exact snapshot.');
  return;
 }
 // These are minimum checks, not proof that all PHP/CLI readers have drained.
 if (!isset($assoc['offline-confirmed']) || true !== $assoc['offline-confirmed']) { WP_CLI::error('Stop and drain all site readers and writers, then pass --offline-confirmed; clear all external caches before resuming traffic.'); }
 if (wp_using_ext_object_cache() || file_exists(WP_CONTENT_DIR . '/object-cache.php')) { WP_CLI::error('Persistent object cache or object-cache drop-in detected; restoration refused.'); }
 $maintenance=@file_get_contents(ABSPATH . '.maintenance');
 if (!is_string($maintenance) || !preg_match('/^<\?php\s+\$upgrading\s*=\s*(\d+)\s*;\s*(?:\?>)?\s*$/D',$maintenance,$match) || (int)$match[1] > time() || time()-(int)$match[1] >= 600) { WP_CLI::error('Fresh standard WordPress maintenance marker required; restoration refused.'); }
 // A marker can be bypassed by custom maintenance filters and cannot drain existing readers.

 $result=acecrawl_legacy_review_apply($post,$kind,$assoc['apply-hash']);
 if ($result!=='copied') { WP_CLI::error('No data restored: '.$result); }
 WP_CLI::success('Reviewed values restored; original legacy rows retained. Clear external caches before resuming traffic.');
});
