<?php
/** Bootstrap isolated package against a disposable synthetic options table. */
global $wpdb;
$original=$wpdb->options;
$table=$wpdb->prefix.'crawl_boot_fixture_'.substr(md5(uniqid('',true)),0,10);
if (!preg_match('/^[a-zA-Z0-9_]+$/D',$table) || false===$wpdb->query("CREATE TABLE $table LIKE $original")) throw new RuntimeException('fixture');
try {
 $wpdb->options=$table; wp_cache_flush();
 $wpdb->insert($table,array('option_name'=>'ace_seo_options','option_value'=>serialize(array('general'=>array('site_name'=>'Bootstrap test','separator'=>'+'),'ai'=>array('ai_web_search'=>1))),'autoload'=>'no'));
 require getenv('ACE_SETTINGS_PACKAGE').'/accelerated-crawl-enhancer.php';
 $row=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $table WHERE option_name=%s",'acecrawl_options'));
 $data=maybe_unserialize($row);
 if (!is_array($data) || $data['general']['site_name']!=='Bootstrap test' || $data['ai']['ai_web_search']!==0) throw new RuntimeException('Bootstrap migration failed '.wp_json_encode($data));
 echo wp_json_encode(array('result'=>'pass','wp'=>$GLOBALS['wp_version'],'php'=>PHP_VERSION)).PHP_EOL;
} finally { $wpdb->options=$original; $wpdb->query("DROP TABLE $table"); wp_cache_flush(); }
