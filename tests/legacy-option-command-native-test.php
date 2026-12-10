<?php
/** Destructive synthetic CLI fixture; use only on an explicitly marked disposable local site. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
if (file_exists(ABSPATH.'.maintenance') || file_exists(WP_CONTENT_DIR.'/object-cache.php') || wp_using_ext_object_cache()) throw new RuntimeException('Fixture requires no maintenance or object-cache drop-in');
$old='ace_seo_social_settings'; $new='acecrawl_social_settings'; $marker='acecrawl_restore_'.md5($old); foreach([$old,$new,$marker] as $k) delete_option($k); add_option($old,'old'); add_option($new,'new'); update_option('ace_ai_connection_v1',['mode'=>'disabled']);
$site=' --url='.escapeshellarg(home_url('/')); $run=function($args)use($site){return WP_CLI::runcommand('acecrawl legacy-restore-option --option=ace_seo_social_settings '.$args.$site,['return'=>'all','exit_error'=>false,'launch'=>true]);};
try {
 $r=$run(''); $v=json_decode($r->stdout,true); if($r->return_code!==0 || empty($v['review_hash'])) throw new RuntimeException('Review failed'); $h=$v['review_hash'];
 if($run('--apply-hash='.$h)->return_code===0) throw new RuntimeException('Offline gate failed'); file_put_contents(ABSPATH.'.maintenance','<?php $upgrading = '.time().'; ?>');
 if($run('--apply-hash='.$h.' --offline-confirmed --replace-current=false')->return_code===0) throw new RuntimeException('Conflict not rejected');
 $r=$run('--apply-hash='.$h.' --offline-confirmed --replace-current'); wp_cache_delete($new,'options'); wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options'); $backup=json_decode(get_option($marker),true);
 if($r->return_code!==0 || get_option($new)!=='old' || base64_decode($backup['previous']['value_base64']??'')!=='new' || (get_option('ace_ai_connection_v1')['mode']??null)!=='disabled') throw new RuntimeException('Restoration failed '.wp_json_encode(['code'=>$r->return_code,'error'=>$r->stderr,'value'=>get_option($new),'backup'=>$backup,'ai'=>get_option('ace_ai_connection_v1')]));
 echo wp_json_encode(['review'=>true,'offline_gate'=>true,'conflict'=>true,'backup'=>true,'shared_ai_untouched'=>true]).PHP_EOL;
} finally { @unlink(ABSPATH.'.maintenance'); foreach([$old,$new,$marker] as $k) delete_option($k); }

