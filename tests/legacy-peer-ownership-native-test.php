<?php
/** Run only in a marked disposable local WP-CLI installation with the candidate active. */
global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES') {
 throw new RuntimeException('Disposable local fixture required.');
}
if (!class_exists('AceCrawlLegacyScalarAuto') || !function_exists('acecrawl_auto_general_settings')) throw new RuntimeException('Candidate must be active.');
$table='acecrawl_fixture_options_'.bin2hex(random_bytes(5));$original=$wpdb->options;$id=0;$filter=null;
if (false===$wpdb->query("CREATE TABLE `$table` LIKE `$original`")) throw new RuntimeException('Could not create isolated options table.');
try {
 $id=wp_insert_post(array('post_title'=>'Peer transaction test','post_status'=>'draft'),true);
 if (is_wp_error($id) || !$id) throw new RuntimeException('Could not create fixture post.');
 add_post_meta($id,'_ace_seo_metadesc','legacy fixture');$hits=0;
 $filter=static function($sql) use (&$hits) { if (stripos(ltrim($sql),'INSERT INTO')===0 && strpos($sql,'_acecrawl_metadesc_restore_v1')!==false) { ++$hits;return 'COMMIT'; } return $sql; };
 add_filter('query',$filter,20);
 $status=AceCrawlLegacyScalarAuto::copy('post',$id,'_acecrawl_metadesc');
 remove_filter('query',$filter,20);$filter=null;
 $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s)",$id,'_acecrawl_metadesc','_acecrawl_metadesc_restore_v1'),ARRAY_A);
 if ($hits!==0 || $status!=='copied' || count($rows)!==2) throw new RuntimeException('Peer query filter or atomic copy failed.');
 $wpdb->options=$table;
 $legacy=serialize(array('general'=>array('site_name'=>'fixture','separator'=>'-')));
 if (false===$wpdb->insert($table,array('option_name'=>'ace_seo_options','option_value'=>$legacy,'autoload'=>'no'))) throw new RuntimeException('Could not seed legacy option.');
 $status=acecrawl_auto_general_settings();
 if ($status!=='copied') throw new RuntimeException('Settings copy failed: '.$status);
 $wpdb->delete($table,array('option_name'=>'acecrawl_options'));
 $status=acecrawl_auto_general_settings();
 $rows=(int)$wpdb->get_var("SELECT COUNT(*) FROM `$table` WHERE option_name='acecrawl_options'");
 if ($status!=='seen' || $rows!==0) throw new RuntimeException('Deleted settings resurrected.');
 echo "PASS peer query isolation, atomic metadata, settings ownership and no resurrection\n";
} finally {
 if ($filter) remove_filter('query',$filter,20);
 $wpdb->options=$original;
 if ($id && !is_wp_error($id)) wp_delete_post($id,true);
 $wpdb->query("DROP TABLE `$table`");
}
