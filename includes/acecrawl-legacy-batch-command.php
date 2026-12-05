<?php
/** Explicitly reviewed offline metadata batch command. */
defined( 'ABSPATH' ) || exit;
if (!defined('WP_CLI') || !WP_CLI) { throw new RuntimeException('WP-CLI required'); }
/** Require a canonical, private local parent outside known web-served roots. */
function acecrawl_legacy_batch_private_path($path) {
 if (!is_string($path) || strpos($path,'/')!==0 || strpos($path,"\0")!==false || strpos($path,'://')!==false) { return false; }
 $parent=dirname($path); $resolved=realpath($parent);
 if (!is_string($resolved) || $resolved!==$parent || !is_dir($resolved)) { return false; }
 $stat=@lstat($resolved);
 if (!is_array($stat) || ($stat['mode'] & 0170000)!==0040000 || ($stat['mode'] & 077)!==0 || (int)$stat['uid']!==posix_geteuid()) { return false; }
 $roots=array(ABSPATH,WP_CONTENT_DIR);
 if (isset($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== '') {
  if (!is_string($_SERVER['DOCUMENT_ROOT'])) { return false; }
  // WordPress slashes server values; preserve the actual filesystem name before resolving it.
  $document_root=wp_unslash($_SERVER['DOCUMENT_ROOT']);
  if (strpos($document_root,"\0")!==false || !is_string($webroot=realpath($document_root)) || !is_dir($webroot)) { return false; }
  $roots[]=$webroot;
 }
 foreach ($roots as $root) {
  $webroot=realpath($root);
  if (is_string($webroot) && ($resolved===$webroot || strpos($resolved.'/',rtrim($webroot,'/').'/')===0)) { return false; }
 }
 return true;
}
WP_CLI::add_command('acecrawl legacy-batch',function($args,$assoc) {
 require_once __DIR__.'/acecrawl-legacy-batch.php';
 if (!function_exists('acecrawl_legacy_review_rows')) { require_once __DIR__.'/acecrawl-legacy-restore.php'; }
 // Fail closed on platforms where Unix owner-only mode cannot be verified.
 if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_geteuid')) { WP_CLI::error('Owner-only local plan files cannot be verified on this platform.'); }
 if (!isset($assoc['plan-file'])) {
  $kind=$assoc['kind'] ?? ''; $after=$assoc['after'] ?? '0'; $limit=$assoc['limit'] ?? '50'; $path=$assoc['output'] ?? '';
  if (!is_string($kind) || !in_array($kind,array('title','description','term-title','term-description'),true) || !is_string($after) || !ctype_digit($after) || ((string)(int)$after!==$after) || !is_string($limit) || !ctype_digit($limit) || (string)(int)$limit!==$limit || (int)$limit<1 || (int)$limit>100 || !acecrawl_legacy_batch_private_path($path)) { WP_CLI::error('Specify valid kind, cursor, limit and an absolute path in an owner-only local directory outside web-served roots.'); }
  try { $plan=acecrawl_legacy_batch_plan($kind,(int)$after,(int)$limit); $digest=acecrawl_legacy_batch_digest($plan); } catch (Throwable $e) { WP_CLI::error('Could not create the plan; check the site and database. No records were changed.'); }
  $bytes=wp_json_encode(array('plan'=>$plan,'digest'=>$digest),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
  if (!is_string($bytes) || strlen($bytes)>2097152) { WP_CLI::error('Plan is too large or cannot be encoded.'); }
  $old_umask=umask(0077); $handle=@fopen($path,'x'); umask($old_umask); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive owner-only creation and descriptor verification are required for sensitive plans.
  if (!$handle) { WP_CLI::error('Could not create a new plan file; existing paths are never overwritten.'); }
  $stat=fstat($handle); $secure=is_array($stat) && ($stat['mode'] & 0170000)===0100000 && ($stat['mode'] & 077)===0 && (int)$stat['uid']===posix_geteuid();
  $written=0; if ($secure) { while ($written<strlen($bytes)) { $n=fwrite($handle,substr($bytes,$written)); if (false===$n || 0===$n) { break; } $written+=$n; } $secure=($written===strlen($bytes) && fflush($handle)); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the verified exclusive descriptor, not a replaceable pathname.
  clearstatcache(true,$path); $path_stat=@lstat($path);
  $secure=$secure && is_array($path_stat) && ($path_stat['mode'] & 0170000)===0100000 && $path_stat['dev']===$stat['dev'] && $path_stat['ino']===$stat['ino'];
  fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the verified descriptor.
  if (!$secure) { WP_CLI::error('Plan could not be securely written. An incomplete owner-only file may remain; inspect and remove it.'); }
  WP_CLI::warning('Plan contains sensitive base64-encoded values. Review every record; an absent current value may represent intentional deletion.');
  WP_CLI::line('Plan digest: '.$digest.'; records: '.count($plan['records'])); return;
 }
 $path=$assoc['plan-file'];
 if (!acecrawl_legacy_batch_private_path($path) || is_link($path) || !is_file($path) || !is_readable($path)) { WP_CLI::error('Invalid plan file or private parent directory.'); }
 clearstatcache(true,$path); $before=@lstat($path);
 if (!is_array($before) || ($before['mode'] & 0170000)!==0100000) { WP_CLI::error('Plan must be a regular file, not a symlink.'); }
 $handle=@fopen($path,'rb'); if (!$handle) { WP_CLI::error('Cannot open plan.'); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A descriptor is required to verify inode, owner and permissions before reading.
 $stat=fstat($handle); clearstatcache(true,$path); $after=@lstat($path);
 if (!is_array($stat) || !is_array($after) || ($stat['mode'] & 0170000)!==0100000 || ($after['mode'] & 0170000)!==0100000 || $before['dev']!==$stat['dev'] || $before['ino']!==$stat['ino'] || $after['dev']!==$stat['dev'] || $after['ino']!==$stat['ino'] || ($stat['mode'] & 077)!==0 || (int)$stat['uid']!==posix_geteuid() || $stat['size']>2097152) { fclose($handle); WP_CLI::error('Plan changed or is not an owner-only regular file.'); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the descriptor on failed identity or permissions verification.
 $raw=stream_get_contents($handle,2097153); fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read and close the verified descriptor.
 if (!is_string($raw) || strlen($raw)>2097152) { WP_CLI::error('Plan is unreadable or too large.'); }
 $file=json_decode($raw,true);
 if (!is_array($file) || !isset($file['plan'],$file['digest']) || !is_string($file['digest']) || !hash_equals(acecrawl_legacy_batch_digest($file['plan']),$file['digest'])) { WP_CLI::error('Invalid or changed plan file.'); }
 if (!isset($assoc['approved-hash'])) {
  $records=$file['plan']['records'] ?? null;
  if (!is_array($records) || count($records)>100) { WP_CLI::error('Invalid plan records.'); }
  $preview=array();
  foreach ($records as $record) {
   if (!is_array($record) || !isset($record['id'],$record['values_base64']) || !is_array($record['values_base64'])) { WP_CLI::error('Invalid plan record.'); }
   $values=array();
   foreach ($record['values_base64'] as $key=>$entries) {
    if (!is_string($key) || !is_array($entries) || count($entries)>100) { WP_CLI::error('Invalid plan values.'); }
    $values[$key]=array(); foreach ($entries as $entry) {
     if (!is_string($entry) || strlen($entry)>5464 || false===($value=base64_decode($entry,true)) || base64_encode($value)!==$entry || strlen($value)>4096) { WP_CLI::error('Invalid plan value.'); }
     $values[$key][]=1===preg_match('//u',$value) ? $value : array('base64'=>$entry);
    }
   }
   $preview[]=array('id'=>$record['id'],'values'=>$values);
  }
  WP_CLI::warning('Review output contains sensitive values. Protect terminal output and logs; missing current values can reflect intentional deletion.');
  WP_CLI::line(wp_json_encode(array('digest'=>$file['digest'],'site'=>$file['plan']['site']??null,'kind'=>$file['plan']['kind']??'','records'=>$preview),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)); return;
 }
 if (!is_string($assoc['approved-hash']) || !hash_equals($file['digest'],$assoc['approved-hash']) || !isset($assoc['offline-confirmed']) || true!==$assoc['offline-confirmed']) { WP_CLI::error('Approved plan hash and --offline-confirmed required.'); }
 if (wp_using_ext_object_cache() || file_exists(WP_CONTENT_DIR.'/object-cache.php')) { WP_CLI::error('Persistent object cache or drop-in detected.'); }
 $maintenance=@file_get_contents(ABSPATH.'.maintenance');
 if (!is_string($maintenance) || !preg_match('/^<\?php\s+\$upgrading\s*=\s*(\d+)\s*;\s*(?:\?>)?\s*$/D',$maintenance,$match) || (int)$match[1]>time() || time()-(int)$match[1]>=600) { WP_CLI::error('Fresh standard WordPress maintenance marker required.'); }
 try { $out=acecrawl_legacy_batch_apply($file['plan'],$assoc['approved-hash']); } catch (Throwable $e) { WP_CLI::error('Plan rejected or interrupted. Check the site and plan; previously reported or committed records may need review before retrying.'); }
 foreach ($out as $record) { if (($record['status']??'')==='commit_uncertain') { WP_CLI::warning('Commit outcome uncertain; remaining records were not processed. Keep the site offline and inspect the destination, ownership marker and backups before retrying.'); break; } }
 WP_CLI::warning('Clear external caches before resuming traffic. Check every result; this command does not automatically resolve conflicts.');
 WP_CLI::line(wp_json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
});
