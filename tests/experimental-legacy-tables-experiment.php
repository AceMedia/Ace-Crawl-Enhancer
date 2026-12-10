<?php
/** Use a fresh disposable local database for each case; no existing analytics tables. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Explicit disposable local test setup required.' ); }
require __DIR__ . '/experimental-legacy-tables.php';
global $wpdb;
$old=$wpdb->prefix.'ace_seo_analytics'; $new=$wpdb->prefix.'acecrawl_analytics';
$schema = "(id bigint(20) NOT NULL AUTO_INCREMENT, post_id bigint(20) NOT NULL, date_recorded datetime DEFAULT current_timestamp(), seo_score int(3) DEFAULT 0, readability_score int(3) DEFAULT 0, focus_keyword varchar(255) DEFAULT '', title_length int(3) DEFAULT 0, description_length int(3) DEFAULT 0, PRIMARY KEY (id), KEY post_id (post_id), KEY date_recorded (date_recorded)) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci";
if(false===$wpdb->query("CREATE TABLE `$old` $schema"))throw new Exception($wpdb->last_error);
if(false===$wpdb->query("CREATE TABLE `$new` $schema"))throw new Exception($wpdb->last_error);
$triggers=$wpdb->get_results("SHOW TRIGGERS LIKE '$old'"); if($wpdb->last_error || !is_array($triggers))throw new Exception('SHOW TRIGGERS failed');
$case=get_option('acecrawl_test_case');
if($case!=='empty') $wpdb->insert($old,['id'=>101,'post_id'=>7,'focus_keyword'=>'legacy keyword']);
if($case==='nonempty_conflict') $wpdb->insert($new,['id'=>101,'post_id'=>8,'focus_keyword'=>'different keyword']);
if($case==='nonempty_match') $wpdb->insert($new,['id'=>101,'post_id'=>7,'focus_keyword'=>'legacy keyword']);
if($case==='schema_mismatch') $wpdb->query("ALTER TABLE `$new` ADD COLUMN extra_test INT NULL");
if($case==='index_mismatch') $wpdb->query("ALTER TABLE `$new` DROP INDEX date_recorded");
if($case==='trigger') $wpdb->query("CREATE TRIGGER ace_test_trigger BEFORE INSERT ON `$new` FOR EACH ROW SET NEW.post_id = NEW.post_id");
if($case==='foreign_key') { $wpdb->query("CREATE TABLE ace_test_parent (id INT PRIMARY KEY) ENGINE=InnoDB"); $wpdb->query("ALTER TABLE `$new` ADD COLUMN parent_id INT NULL, ADD FOREIGN KEY (parent_id) REFERENCES ace_test_parent(id)"); }
if($case==='marker_only') add_option('acecrawl_legacy_table_seen_'.hash('sha256','ace_seo_analytics'),1,'',false);
$before=$wpdb->get_results("SELECT * FROM `$old`",ARRAY_A); $target_before=$wpdb->get_results("SELECT * FROM `$new`",ARRAY_A);
$r=AceCrawlExperimentalLegacyTables::copy('ace_seo_analytics');
$expected=['normal'=>'copied','nonempty_conflict'=>'nonempty_target','nonempty_match'=>'nonempty_target','marker_only'=>'missing_after_seen','empty'=>'empty_source','schema_mismatch'=>'schema_mismatch','index_mismatch'=>'schema_mismatch','trigger'=>'triggers','foreign_key'=>'foreign_keys'];
if(($r['status']??null)!==$expected[$case])throw new Exception('Case '.$case.' got '.wp_json_encode($r));
$after=$wpdb->get_results("SELECT * FROM `$old`",ARRAY_A); $target_after=$wpdb->get_results("SELECT * FROM `$new`",ARRAY_A);
if($before!==$after)throw new Exception('Original table altered');
if($case==='normal') { if($target_after!==$before)throw new Exception('Copy differs'); $again=AceCrawlExperimentalLegacyTables::copy('ace_seo_analytics'); if($again['status']!=='nonempty_target')throw new Exception('repeat not guarded'); }
else if($target_before!==$target_after)throw new Exception('Target altered on refusal');
if($wpdb->last_error)throw new Exception('database error '.$wpdb->last_error);
echo wp_json_encode(['case'=>$case,'result'=>$r,'source_rows'=>count($after),'target_rows'=>count($target_after),'show_triggers_privilege'=>'ok','lock_released'=>(string)$wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', 'acecrawl-table-'.substr(hash('sha256',$wpdb->dbname.':'.$old),0,40)))]).PHP_EOL;
