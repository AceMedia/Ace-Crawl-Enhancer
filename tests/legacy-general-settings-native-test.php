<?php
/** Disposable database fixture; run with plugins skipped. */
$implementation = getenv('ACE_SETTINGS_IMPL');
if (!$implementation || !is_file($implementation)) throw new RuntimeException('Set ACE_SETTINGS_IMPL to the unpacked release implementation');
require $implementation;
global $wpdb;
$original=$wpdb->options;
$table=$wpdb->prefix.'crawl_options_fixture_'.substr(md5(uniqid('',true)),0,10);
if (!preg_match('/^[a-zA-Z0-9_]+$/D',$table)) throw new RuntimeException('Unsafe table');
if (false===$wpdb->query("CREATE TABLE $table LIKE $original")) throw new RuntimeException('fixture create');
$wpdb->options=$table;
wp_cache_flush();
function expect_crawl($condition,$message) { if (!$condition) throw new RuntimeException($message); }
function source_crawl($data) { global $wpdb; $wpdb->insert($wpdb->options,array('option_name'=>'ace_seo_options','option_value'=>serialize($data),'autoload'=>'no')); }
function reset_crawl() { global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options}"); foreach(array('acecrawl_options','ace_seo_options','alloptions','notoptions') as $name) wp_cache_delete($name,'options'); }
try {
 expect_crawl(acecrawl_auto_general_settings()==='no_source','no source');
 source_crawl(array('general'=>array('site_name'=>'Old Site','separator'=>'~','home_description'=>'Example','capitalise_names'=>0),'ai'=>array('ai_web_search'=>1,'openai_api_key'=>'do not copy'),'performance'=>array('pagespeed_monitoring'=>1)));
 expect_crawl(acecrawl_auto_general_settings()==='copied','copy');
 $value=get_option('acecrawl_options');
 expect_crawl($value['general']['site_name']==='Old Site' && $value['general']['separator']==='~' && $value['general']['capitalise_names']===0,'general');
 expect_crawl($value['ai']['openai_api_key']==='' && $value['ai']['ai_web_search']===0 && $value['performance']['pagespeed_monitoring']===0 && $value['performance']['core_web_vitals']===0,'opt out');
 $delete=delete_option('acecrawl_options'); wp_cache_flush(); $status=acecrawl_auto_general_settings(); $v=get_option('acecrawl_options'); if (!($status==='seen' && false===$v)) throw new RuntimeException('tombstone '.wp_json_encode(array($delete,$status,$v,$wpdb->get_results("SELECT option_name FROM {$wpdb->options}",ARRAY_A))));
 reset_crawl(); source_crawl(array('general'=>array('site_name'=>'old')));
 add_option('acecrawl_options',array('general'=>array('site_name'=>'new')));
 expect_crawl(acecrawl_auto_general_settings()==='owned_current','current ownership');
 expect_crawl(get_option('acecrawl_options')['general']['site_name']==='new','preserve current');
 delete_option('acecrawl_options'); wp_cache_flush(); expect_crawl(acecrawl_auto_general_settings()==='seen' && false===get_option('acecrawl_options'),'owned tombstone');
 reset_crawl(); source_crawl(array('general'=>'invalid'));
 expect_crawl(acecrawl_auto_general_settings()==='unsupported_source','invalid source');
 expect_crawl(acecrawl_auto_general_settings()==='seen' && false===get_option('acecrawl_options'),'invalid marked');
 echo wp_json_encode(array('result'=>'pass','php'=>PHP_VERSION,'wp'=>$GLOBALS['wp_version'],'multisite'=>is_multisite())).PHP_EOL;
} finally {
 $wpdb->options=$original;
 $wpdb->query("DROP TABLE $table");
 foreach(array('acecrawl_options','ace_seo_options','alloptions','notoptions') as $name) wp_cache_delete($name,'options');
}
