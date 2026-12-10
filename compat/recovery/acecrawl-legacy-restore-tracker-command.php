<?php
/** Reviewed offline tracker table recovery command. */
defined( 'ABSPATH' ) || exit;
if (!defined('WP_CLI') || !WP_CLI) { throw new RuntimeException('WP-CLI required'); }
WP_CLI::add_command('acecrawl legacy-restore-tracker',function($args,$assoc) {
 require_once __DIR__.'/acecrawl-legacy-restore-table.php';
 $kind=$assoc['table'] ?? '';
 $tables=array('hits'=>'ace_seo_post_hits','referrers'=>'ace_seo_post_referrers');
 if (!is_string($kind) || !isset($tables[$kind])) { WP_CLI::error('Specify --table=hits or --table=referrers.'); }
 $table=$tables[$kind];
 if (!isset($assoc['apply-hash'])) {
  $review=AceCrawlLegacyAnalyticsRestore::inspect($table);
  WP_CLI::warning('This scans up to 100000 rows and prints a sample which can contain sensitive data. Protect terminal output and verify a backup before applying.');
  WP_CLI::line(wp_json_encode($review,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)); return;
 }
 if (!is_string($assoc['apply-hash']) || !isset($assoc['offline-confirmed']) || true!==$assoc['offline-confirmed']) { WP_CLI::error('Valid review hash and --offline-confirmed required after draining readers and writers.'); }
 if (wp_using_ext_object_cache() || file_exists(WP_CONTENT_DIR.'/object-cache.php')) { WP_CLI::error('Persistent object cache or drop-in detected.'); }
 $maintenance=@file_get_contents(ABSPATH.'.maintenance');
 if (!is_string($maintenance) || !preg_match('/^<\?php\s+\$upgrading\s*=\s*(\d+)\s*;\s*(?:\?>)?\s*$/D',$maintenance,$match) || (int)$match[1]>time() || time()-(int)$match[1]>=600) { WP_CLI::error('Fresh standard WordPress maintenance marker required.'); }
 try { $result=AceCrawlLegacyAnalyticsRestore::copy($table,$assoc['apply-hash']); } catch (Throwable $e) { WP_CLI::error('Copy interrupted. Keep the site offline and inspect both tables, the ownership marker and backups before retrying.'); }
 if (($result['status'] ?? '')==='copy_uncertain') { WP_CLI::error('Copy outcome uncertain. Keep the site offline and inspect both tables, the ownership marker and backups before retrying.'); }
 if (($result['status'] ?? '')!=='copied') { WP_CLI::error('No data restored: '.($result['status'] ?? 'unknown')); }
 WP_CLI::success('Tracker data copied; original table retained. Clear external caches before resuming traffic.');
});
