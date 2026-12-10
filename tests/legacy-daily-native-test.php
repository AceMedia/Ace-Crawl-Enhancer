<?php
/** Destructive synthetic analytics test, only for an explicitly marked empty disposable site. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
if (!class_exists('AceCrawlLegacyAnalyticsRestore')) require_once dirname(__DIR__).'/compat/recovery/acecrawl-legacy-restore-table.php';
global $wpdb; $old=$wpdb->prefix.'ace_seo_daily_views'; $new=$wpdb->prefix.'acecrawl_daily_views'; $marker='acecrawl_legacy_table_seen_'.hash('sha256','ace_seo_daily_views');
foreach([$old,$new] as $table){if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===$table) throw new RuntimeException('Fixture requires both analytics tables to be absent');} if(get_option($marker,null)!==null)throw new RuntimeException('Fixture marker already exists');
$schema="(day date NOT NULL, views bigint(20) unsigned NOT NULL DEFAULT 0, PRIMARY KEY(day)) ENGINE=InnoDB";
if(false===$wpdb->query("CREATE TABLE `$old` $schema") || false===$wpdb->query("CREATE TABLE `$new` LIKE `$old`")) throw new RuntimeException('Cannot create fixture tables');
$enabled_before=get_option('acecrawl_aggregate_views',null); update_option('acecrawl_aggregate_views',0);
try {
 for($i=0;$i<101;$i++) if(false===$wpdb->insert($old,['day'=>gmdate('Y-m-d',strtotime('2020-01-01')+$i*86400),'views'=>$i]))throw new RuntimeException('Seed failed');
 $first=AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_daily_views'); $wpdb->update($old,['views'=>999],['day'=>'2020-02-20']);
 $stale=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_daily_views',$first['hash']); $fresh=AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_daily_views'); $copy=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_daily_views',$fresh['hash']); $rows=(int)$wpdb->get_var("SELECT COUNT(*) FROM `$new`");
 $again=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_daily_views',AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_daily_views')['hash']); $wpdb->query("DELETE FROM `$new`"); $deleted=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_daily_views',AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_daily_views')['hash']);
 if((int)get_option('acecrawl_aggregate_views',1)!==0)throw new RuntimeException('Disabled aggregate views was enabled');
 if($first['source_count']!==101 || $stale['status']!=='changed' || $copy['status']!=='copied' || $rows!==101 || $again['status']!=='nonempty_target' || $deleted['status']!=='missing_after_seen') throw new RuntimeException('Analytics fixture failed');
 echo wp_json_encode(['rows_101'=>true,'same_count_update_rejected'=>true,'copied'=>true,'nonempty_rejected'=>true,'no_resurrection'=>true]).PHP_EOL;
} finally { $wpdb->query("DROP TABLE IF EXISTS `$new`"); $wpdb->query("DROP TABLE IF EXISTS `$old`"); delete_option($marker); if(null===$enabled_before)delete_option('acecrawl_aggregate_views');else update_option('acecrawl_aggregate_views',$enabled_before); }


