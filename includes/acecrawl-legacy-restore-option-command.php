<?php
/** Reviewed offline settings restoration command. */
defined( 'ABSPATH' ) || exit;
if (!defined('WP_CLI') || !WP_CLI) { throw new RuntimeException('WP-CLI required'); }
WP_CLI::add_command('acecrawl legacy-restore-option', function($args,$assoc) {
 require_once __DIR__ . '/acecrawl-legacy-restore-option.php';
 $legacy=$assoc['option'] ?? ''; $map=acecrawl_legacy_option_map();
 if (!is_string($legacy) || !isset($map[$legacy]) || (isset($assoc['apply-hash']) && !is_string($assoc['apply-hash']))) { WP_CLI::error('Select an allowed legacy option.'); }
 if (!isset($assoc['apply-hash'])) {
  $rows=acecrawl_legacy_option_rows($legacy); $preview=$rows;
  foreach ($preview as &$record) { if (is_array($record)) { $record['value_base64']=base64_encode($record['value']); if (1 !== preg_match('//u', $record['value'])) { unset($record['value']); $record['value_notice']='Non-UTF-8 bytes: inspect value_base64.'; } } } unset($record);
  WP_CLI::warning('Settings may contain secrets; protect terminal output and logs.');
  WP_CLI::line(wp_json_encode(array('site'=>get_current_blog_id(),'legacy_option'=>$legacy,'values'=>$preview,'review_hash'=>acecrawl_legacy_option_hash($legacy,$rows)),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
  return;
 }
 if (!isset($assoc['offline-confirmed']) || true!==$assoc['offline-confirmed']) { WP_CLI::error('Stop and drain all site readers and writers, then pass --offline-confirmed; clear external caches before resuming traffic.'); }
 if (wp_using_ext_object_cache() || file_exists(WP_CONTENT_DIR . '/object-cache.php')) { WP_CLI::error('Persistent object cache or object-cache drop-in detected; restoration refused.'); }
 $maintenance=@file_get_contents(ABSPATH . '.maintenance');
 if (!is_string($maintenance) || !preg_match('/^<\?php\s+\$upgrading\s*=\s*(\d+)\s*;\s*(?:\?>)?\s*$/D',$maintenance,$match) || (int)$match[1]>time() || time()-(int)$match[1]>=600) { WP_CLI::error('Fresh standard WordPress maintenance marker required.'); }
 $replace=isset($assoc['replace-current']) && true===$assoc['replace-current'];
 $result=acecrawl_legacy_option_apply($legacy,$assoc['apply-hash'],$replace);
 if ($result==='commit_uncertain') { WP_CLI::error('Commit outcome uncertain. Keep the site offline and inspect the destination, ownership marker and backups before retrying.'); }
 if ($result!=='copied') { WP_CLI::error('No data restored: '.$result); }
 WP_CLI::success('Reviewed setting restored; prior value retained in the restoration marker. Clear external caches before resuming traffic.');
});
