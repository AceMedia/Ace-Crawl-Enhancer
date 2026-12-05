<?php
/** Exercises registered CLI command on an explicitly marked disposable local site only. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
if (file_exists(ABSPATH.'.maintenance') || file_exists(WP_CONTENT_DIR.'/object-cache.php') || wp_using_ext_object_cache()) throw new RuntimeException('Fixture requires a fresh site without maintenance or persistent object cache');
$id=wp_insert_post(['post_title'=>'CLI restore fixture','post_status'=>'publish']); update_post_meta($id,'_ace_seo_title','reviewed old title');
$site=' --url='.escapeshellarg(home_url('/'));
$run=function($args)use($site){return WP_CLI::runcommand('acecrawl legacy-restore '.$args.$site,['return'=>'all','exit_error'=>false,'launch'=>true]);};
try {
 $review=$run('--post='.$id.' --kind=title'); $data=json_decode($review->stdout,true); if($review->return_code!==0 || empty($data['review_hash'])) throw new RuntimeException('Review failed'); $hash=$data['review_hash'];
 $no_offline=$run('--post='.$id.' --kind=title --apply-hash='.$hash); if($no_offline->return_code===0) throw new RuntimeException('Missing offline gate accepted');
 $no_maintenance=$run('--post='.$id.' --kind=title --apply-hash='.$hash.' --offline-confirmed'); if($no_maintenance->return_code===0) throw new RuntimeException('Missing maintenance gate accepted');
 file_put_contents(ABSPATH.'.maintenance','<?php $upgrading = '.time().'; ?>');
 $apply=$run('--post='.$id.' --kind=title --apply-hash='.$hash.' --offline-confirmed'); wp_cache_delete($id,'post_meta'); if($apply->return_code!==0 || get_post_meta($id,'_acecrawl_title',true)!=='reviewed old title') throw new RuntimeException('Reviewed apply failed: '.$apply->stderr);
 echo wp_json_encode(['review'=>true,'offline_gate'=>true,'maintenance_gate'=>true,'apply'=>true]).PHP_EOL;
} finally { @unlink(ABSPATH.'.maintenance'); wp_delete_post($id,true); }
