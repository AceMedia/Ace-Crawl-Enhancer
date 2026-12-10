<?php
/** Forced-noindex output with synthetic posts and terms; disposable WP only. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES') throw new RuntimeException('Disposable local fixture required');
wp_set_current_user(1);
$instance=AceCrawlEnhancer::get_instance();
$force=static function(){ return true; };
add_filter('acecrawl_force_noindex',$force);
$cases=[
 'fresh'=>[[],['noindex','follow'],['nofollow']],
 'disabled'=>[['_ace_seo_meta-robots-nofollow'=>'0','_acecrawl_meta-robots-nofollow'=>'0'],['noindex','follow'],['nofollow']],
 'legacy-nofollow'=>[['_ace_seo_meta-robots-nofollow'=>'1','_acecrawl_meta-robots-nofollow'=>'0'],['noindex','nofollow'],['follow']],
 'current-nofollow'=>[['_acecrawl_meta-robots-nofollow'=>'1'],['noindex','nofollow'],['follow']],
 'yoast-nofollow'=>[['_yoast_wpseo_meta-robots-nofollow'=>'1'],['noindex','nofollow'],['follow']],
 'legacy-none'=>[['_ace_seo_meta-robots-adv'=>'none'],['noindex','nofollow'],['follow']],
 'legacy-advanced'=>[['_ace_seo_meta-robots-adv'=>'noarchive, nosnippet, noimageindex'],['noindex','follow','noarchive','nosnippet','noimageindex'],['nofollow']],
 'current-advanced'=>[['_acecrawl_meta-robots-adv'=>'noarchive, nosnippet'],['noindex','follow','noarchive','nosnippet'],['nofollow']],
 'yoast-advanced'=>[['_yoast_wpseo_meta-robots-adv'=>'nosnippet'],['noindex','follow','nosnippet'],['nofollow']],
];
$ids=[];$term_ids=[];$yoast_before=get_option('wpseo_taxonomy_meta',null);
try {
 foreach($cases as $name=>[$meta,$want,$reject]) {
  $id=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'Synthetic forced '.$name],true);
  if(is_wp_error($id))throw new RuntimeException('Cannot create post'); $ids[]=$id;
  foreach($meta as $key=>$value) update_post_meta($id,$key,$value);
  $GLOBALS['wp_query']=new WP_Query(['p'=>$id,'post_type'=>'post']); $GLOBALS['post']=get_post($id); setup_postdata($GLOBALS['post']);
  if(!is_singular())throw new RuntimeException('Synthetic post context failed');
  ob_start();$instance->output_robots_meta();$html=ob_get_clean();
  if(!preg_match('/content="([^"]*)"/',$html,$m))throw new RuntimeException('Missing forced robots tag: '.$name);
  $actual=array_map('trim',explode(',',$m[1]));foreach($want as $item)if(!in_array($item,$actual,true))throw new RuntimeException($name.' missing '.$item);foreach($reject as $item)if(in_array($item,$actual,true))throw new RuntimeException($name.' included '.$item);
  if ('yoast-advanced' === $name && metadata_exists('post',$id,'_acecrawl_meta-robots-adv')) throw new RuntimeException('Forced robots unexpectedly migrated Yoast data');
  if ('yoast-nofollow' === $name && metadata_exists('post',$id,'_acecrawl_meta-robots-nofollow')) throw new RuntimeException('Forced robots unexpectedly migrated Yoast nofollow');
  echo 'PASS forced post '.$name.PHP_EOL;
 }
 foreach(['fresh'=>null,'legacy'=>'1','yoast'=>'yoast'] as $name=>$flag) {
  $term=wp_insert_term('Synthetic forced '.$name,'category');if(is_wp_error($term))throw new RuntimeException('Cannot create term');$term_ids[]=$term['term_id'];
  if('1'===$flag)update_term_meta($term['term_id'],'_ace_seo_meta-robots-nofollow',$flag);
  if('yoast'===$flag)update_option('wpseo_taxonomy_meta',['category'=>[$term['term_id']=>['wpseo_meta-robots-nofollow'=>'1']]]);
  $GLOBALS['wp_query']=new WP_Query(['cat'=>$term['term_id']]);
  if(!is_category())throw new RuntimeException('Synthetic term context failed');
  ob_start();$instance->output_robots_meta();$html=ob_get_clean();
  if(!preg_match('/content="([^"]*)"/',$html,$m))throw new RuntimeException('Missing term robots');$actual=array_map('trim',explode(',',$m[1]));
  if(!in_array('noindex',$actual,true)||!in_array(null===$flag?'follow':'nofollow',$actual,true)||in_array(null===$flag?'nofollow':'follow',$actual,true))throw new RuntimeException('Wrong forced term '.$name);
  if('yoast'===$flag && metadata_exists('term',$term['term_id'],'_acecrawl_meta-robots-nofollow'))throw new RuntimeException('Forced robots unexpectedly migrated Yoast term data');
  echo 'PASS forced term '.$name.PHP_EOL;
 }
} finally {
 remove_filter('acecrawl_force_noindex',$force);foreach($ids as $id)wp_delete_post($id,true);foreach($term_ids as $id)wp_delete_term($id,'category');if(null===$yoast_before)delete_option('wpseo_taxonomy_meta');else update_option('wpseo_taxonomy_meta',$yoast_before);wp_reset_postdata();
}
