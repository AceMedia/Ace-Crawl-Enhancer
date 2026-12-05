<?php
/** Synthetic fixture: only use an explicitly marked disposable local WordPress site. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Explicit disposable local test setup required.' ); }
require __DIR__ . '/experimental-legacy-api-bridge.php';
global $wpdb;
$id=wp_insert_post(['post_title'=>'Bridge fixture','post_status'=>'publish']); $id2=wp_insert_post(['post_title'=>'Bridge fixture two','post_status'=>'publish']);
$t=wp_insert_term('Bridge '.wp_generate_password(6,false),'category'); if(is_wp_error($t))throw new Exception('term'); $tid=$t['term_id'];
update_post_meta($id,'_ace_seo_title','legacy initial'); update_post_meta($id,'_acecrawl_title','current stale'); update_term_meta($tid,'_ace_seo_title','legacy term');
AceCrawlExperimentalLegacyApiBridge::register();
update_option('acecrawl_experimental_metadata_mode','legacy');
if(get_post_meta($id,'_acecrawl_title',true)!=='legacy initial' || get_term_meta($tid,'_acecrawl_title',true)!=='legacy term')throw new Exception('legacy reads');
update_post_meta($id,'_acecrawl_title','legacy edited'); update_term_meta($tid,'_acecrawl_title','term edited');
if(get_post_meta($id,'_ace_seo_title',true)!=='legacy edited' || get_term_meta($tid,'_ace_seo_title',true)!=='term edited')throw new Exception('legacy updates');
$raw=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s",$id,'_acecrawl_title')); if($raw!=='current stale')throw new Exception('opposite row did not remain stale');
add_post_meta($id,'_acecrawl_multi','one'); add_post_meta($id,'_acecrawl_multi','two'); if(get_post_meta($id,'_acecrawl_multi',false)!==['one','two'])throw new Exception('legacy multiples');
add_term_meta($tid,'_acecrawl_multi','one'); add_term_meta($tid,'_acecrawl_multi','two'); if(get_term_meta($tid,'_acecrawl_multi',false)!==['one','two'])throw new Exception('term multiples');
add_post_meta($id,'_acecrawl_remove_all','x'); add_post_meta($id2,'_acecrawl_remove_all','x'); if(!delete_metadata('post',0,'_acecrawl_remove_all','',true))throw new Exception('delete all failed');
$count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key='_ace_seo_remove_all'"); if($count!==0)throw new Exception('delete all remained');
delete_term_meta($tid,'_acecrawl_multi'); if(get_term_meta($tid,'_ace_seo_multi',false)!==[])throw new Exception('term delete');
$prior=function($v,$object,$key){return $key==='_acecrawl_precedence' ? ['prefilter wins'] : $v;}; add_filter('get_post_metadata',$prior,1,3);
if(get_post_meta($id,'_acecrawl_precedence',true)!=='prefilter wins')throw new Exception('prior get filter lost'); remove_filter('get_post_metadata',$prior,1);
$direct=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s AND meta_value=%s",$id,'_acecrawl_title','legacy edited')); if($direct!==0)throw new Exception('direct SQL unexpectedly bridged');
$query=new WP_Query(['post_type'=>'post','meta_key'=>'_acecrawl_title','meta_value'=>'legacy edited','fields'=>'ids']); if(in_array($id,$query->posts,true))throw new Exception('meta_query unexpectedly bridged');
$prior_update=function($v,$object,$key){return $key==='_acecrawl_blocked' ? false : $v;}; add_filter('update_post_metadata',$prior_update,1,3);
if(update_post_meta($id,'_acecrawl_blocked','forbidden')!==false || metadata_exists('post',$id,'_ace_seo_blocked'))throw new Exception('prior update filter lost'); remove_filter('update_post_metadata',$prior_update,1);
update_post_meta($id,'_ace_seo_delete_blocked','keep');
$prior_delete=function($v,$object,$key){return $key==='_acecrawl_delete_blocked' ? false : $v;}; add_filter('delete_post_metadata',$prior_delete,1,3);
if(delete_post_meta($id,'_acecrawl_delete_blocked')!==false || get_post_meta($id,'_ace_seo_delete_blocked',true)!=='keep')throw new Exception('prior delete filter lost'); remove_filter('delete_post_metadata',$prior_delete,1);
update_option('acecrawl_experimental_metadata_mode','current');
if(get_post_meta($id,'_ace_seo_title',true)!=='current stale')throw new Exception('current mapped read');
update_post_meta($id,'_ace_seo_title','current edited'); if(get_post_meta($id,'_acecrawl_title',true)!=='current edited')throw new Exception('current mapped write');
update_term_meta($tid,'_ace_seo_title','current term'); if(get_term_meta($tid,'_acecrawl_title',true)!=='current term')throw new Exception('current term write');
update_option('acecrawl_experimental_metadata_mode','');
if(get_post_meta($id,'_ace_seo_title',true)!=='legacy edited' || get_post_meta($id,'_acecrawl_title',true)!=='current edited')throw new Exception('disabled mode');
echo wp_json_encode(['legacy_post_term'=>true,'current_post_term'=>true,'disabled'=>true,'multiple_values'=>true,'delete_all'=>true,'prefilter_priority'=>true,'direct_sql_unbridged'=>true,'meta_query_unbridged'=>true,'opposite_prefix_stale'=>true]).PHP_EOL;
