<?php
/** Destructive synthetic fixture: use only in a disposable local WordPress database. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException( 'Explicit disposable local test setup required.' );
}
require __DIR__ . '/experimental-legacy-metadata.php';
$post=wp_insert_post(['post_title'=>'Legacy deletion marker','post_status'=>'publish']);
$term=wp_insert_term('Legacy marker '.wp_generate_password(6,false),'category');
if(is_wp_error($term))throw new Exception($term->get_error_message()); $term=$term['term_id'];
update_post_meta($post,'_ace_seo_marker_test','old post'); update_term_meta($term,'_ace_seo_marker_test','old term');
$a=AceCrawlExperimentalLegacyMetadata::batch('post',0,1000); $b=AceCrawlExperimentalLegacyMetadata::batch('term',0,1000);
if(get_post_meta($post,'_acecrawl_marker_test',true)!=='old post' || get_term_meta($term,'_acecrawl_marker_test',true)!=='old term')throw new Exception('initial copy failed');
delete_post_meta($post,'_acecrawl_marker_test'); delete_term_meta($term,'_acecrawl_marker_test');
$c=AceCrawlExperimentalLegacyMetadata::batch('post',0,1000); $d=AceCrawlExperimentalLegacyMetadata::batch('term',0,1000);
$has=function($r,$kind,$id){foreach($r['missing_after_seen'] as $item)if($item['kind']===$kind && $item['object_id']===$id && $item['key']==='_ace_seo_marker_test')return true; return false;};
if(!$has($c,'post',$post) || !$has($d,'term',$term) || metadata_exists('post',$post,'_acecrawl_marker_test') || metadata_exists('term',$term,'_acecrawl_marker_test'))throw new Exception('deleted target resurrected or missing warning');
if(get_post_meta($post,'_ace_seo_marker_test',true)!=='old post' || get_term_meta($term,'_ace_seo_marker_test',true)!=='old term')throw new Exception('legacy value lost');
echo wp_json_encode(['post'=>$post,'term'=>$term,'post_missing'=>$has($c,'post',$post),'term_missing'=>$has($d,'term',$term)]).PHP_EOL;
