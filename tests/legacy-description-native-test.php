<?php
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
require_once WP_PLUGIN_DIR . '/ace-crawl-enhancer/compat/recovery/acecrawl-legacy-restore.php';
function dh($id,$kind){return acecrawl_legacy_review_hash($id,$kind,acecrawl_legacy_review_rows($id,$kind));}
$p=wp_insert_post(['post_title'=>'Description fixture','post_status'=>'publish']);update_post_meta($p,'_ace_seo_metadesc','legacy');$ph=dh($p,'description');$copy=acecrawl_legacy_review_apply($p,'description',$ph);$value=get_post_meta($p,'_acecrawl_metadesc',true);delete_post_meta($p,'_acecrawl_metadesc');$seen=acecrawl_legacy_review_apply($p,'description',dh($p,'description'));$deleted=!metadata_exists('post',$p,'_acecrawl_metadesc');
$t=wp_insert_term('Description Test '.wp_generate_uuid4(),'category')['term_id'];update_term_meta($t,'_ace_seo_desc','old');$th=dh($t,'term-description');update_term_meta($t,'_acecrawl_desc','new');$stale=acecrawl_legacy_review_apply($t,'term-description',$th);$conflict=acecrawl_legacy_review_apply($t,'term-description',dh($t,'term-description'));$current=get_term_meta($t,'_acecrawl_desc',true);echo wp_json_encode(compact('copy','value','seen','deleted','stale','conflict','current'));if($copy!=='copied'||$value!=='legacy'||$seen!=='seen'||!$deleted||$stale!=='changed'||$conflict!=='conflict'||$current!=='new')throw new Exception('description test failed');


