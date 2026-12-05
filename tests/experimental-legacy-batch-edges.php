<?php
/** Destructive synthetic fixture: use only in a disposable local WordPress database. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) {
    throw new RuntimeException( 'Explicit disposable local test setup required.' );
}
require __DIR__ . '/experimental-legacy-metadata.php';
global $wpdb;
$id=wp_insert_post(['post_title'=>'Batch migration boundary','post_status'=>'publish']);
for($i=0;$i<125;$i++) add_post_meta($id,'_ace_seo_batch_'.$i,'v'.$i);
$term=wp_insert_term('Legacy boundary term '.wp_generate_password(6,false),'category');
if(is_wp_error($term)) throw new Exception($term->get_error_message());
$tid=$term['term_id']; add_term_meta($tid,'_ace_seo_title','term title'); add_term_meta($tid,'_ace_seo_multi','one'); add_term_meta($tid,'_ace_seo_multi','two'); add_term_meta($tid,'_ace_seo_conflict','old'); add_term_meta($tid,'_acecrawl_conflict','new');
$cursor=0; $passes=0; $total=0; $checkpoint=0;
do { $r=AceCrawlExperimentalLegacyMetadata::batch('post',$cursor,1); $passes++; $total += $r['copied']; if($r['more'] && $r['cursor']<=$cursor)throw new Exception('Cursor did not advance'); if ($passes===2) $checkpoint=$cursor; $cursor=$r['cursor']; if($passes>1000)throw new Exception('Loop'); } while($r['more']);
for($i=0;$i<125;$i++) if(get_post_meta($id,'_acecrawl_batch_'.$i,true)!=='v'.$i)throw new Exception('Missing batch '.$i);
$t=AceCrawlExperimentalLegacyMetadata::batch('term',0,100); if(get_term_meta($tid,'_acecrawl_title',true)!=='term title')throw new Exception('Term failed');
$restart=AceCrawlExperimentalLegacyMetadata::batch('post',$checkpoint,1); if($restart['copied']!==0)throw new Exception('Restart copied'); if(get_term_meta($tid,'_acecrawl_multi',false)!==['one','two'] || get_term_meta($tid,'_ace_seo_multi',false)!==['one','two'] || get_term_meta($tid,'_acecrawl_conflict',true)!=='new')throw new Exception('Term duplicate or conflict'); $repeat=AceCrawlExperimentalLegacyMetadata::batch('post',0,1000);
if($repeat['copied']!==0)throw new Exception('Repeat copied existing rows');
if($wpdb->last_error)throw new Exception($wpdb->last_error);
echo wp_json_encode(['post'=>$id,'term'=>$tid,'passes'=>$passes,'new_copies'=>$total,'term_result'=>$t,'repeat_copied'=>$repeat['copied']]).PHP_EOL;
