<?php
/** Destructive synthetic analytics test, only for an explicitly marked empty disposable site. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST')!=='1' || wp_get_environment_type()!=='local' || get_option('acecrawl_disposable_fixture')!=='YES') throw new RuntimeException('Explicit disposable local test setup required');
if (!class_exists('AceCrawlLegacyAnalyticsRestore')) require_once dirname(__DIR__).'/compat/recovery/acecrawl-legacy-restore-table.php';
global $wpdb; $old=$wpdb->prefix.'ace_seo_analytics'; $new=$wpdb->prefix.'acecrawl_analytics'; $marker='acecrawl_legacy_table_seen_'.hash('sha256','ace_seo_analytics');
foreach([$old,$new] as $table){if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===$table) throw new RuntimeException('Fixture requires both analytics tables to be absent');} if(get_option($marker,null)!==null)throw new RuntimeException('Fixture marker already exists');
$schema="(id bigint(20) NOT NULL AUTO_INCREMENT, post_id bigint(20) NOT NULL, date_recorded datetime DEFAULT CURRENT_TIMESTAMP, seo_score int(3) DEFAULT 0, readability_score int(3) DEFAULT 0, focus_keyword varchar(255) DEFAULT '', title_length int(3) DEFAULT 0, description_length int(3) DEFAULT 0, PRIMARY KEY (id), KEY post_id (post_id), KEY date_recorded (date_recorded)) ENGINE=InnoDB";
if(false===$wpdb->query("CREATE TABLE `$old` $schema") || false===$wpdb->query("CREATE TABLE `$new` LIKE `$old`")) throw new RuntimeException('Cannot create fixture tables');
try {
 for($i=0;$i<101;$i++) if(false===$wpdb->insert($old,['post_id'=>987657,'seo_score'=>$i]))throw new RuntimeException('Seed failed');
 $first=AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_analytics'); $id=$wpdb->get_var("SELECT id FROM `$old` ORDER BY id LIMIT 1 OFFSET 50"); $wpdb->update($old,['seo_score'=>999],['id'=>$id]);
 $stale=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_analytics',$first['hash']); $fresh=AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_analytics'); $copy=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_analytics',$fresh['hash']); $rows=(int)$wpdb->get_var("SELECT COUNT(*) FROM `$new`");
 $again=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_analytics',AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_analytics')['hash']); $wpdb->query("DELETE FROM `$new`"); $deleted=AceCrawlLegacyAnalyticsRestore::copy('ace_seo_analytics',AceCrawlLegacyAnalyticsRestore::inspect('ace_seo_analytics')['hash']);
 if($first['source_count']!==101 || $stale['status']!=='changed' || $copy['status']!=='copied' || $rows!==101 || $again['status']!=='nonempty_target' || $deleted['status']!=='missing_after_seen') throw new RuntimeException('Analytics fixture failed');
 echo wp_json_encode(['rows_101'=>true,'same_count_update_rejected'=>true,'copied'=>true,'nonempty_rejected'=>true,'no_resurrection'=>true]).PHP_EOL;
} finally { $wpdb->query("DROP TABLE IF EXISTS `$new`"); $wpdb->query("DROP TABLE IF EXISTS `$old`"); delete_option($marker); }
