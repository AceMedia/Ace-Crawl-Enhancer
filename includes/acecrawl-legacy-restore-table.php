<?php
/**
 * Explicitly reviewed, offline legacy analytics and tracking table recovery.
 * This takes table locks and can block site traffic; require a drained maintenance window.
 * Nonempty targets, schema differences, triggers and foreign keys are refused.
 * Old and new data are never merged. A seen marker with an empty destination
 * requires manual review instead of restoring potentially deleted target data.
 * A source write after the locked copy is not synchronised. Do not use alongside old writers.
 */
defined( 'ABSPATH' ) || exit;
final class AceCrawlLegacyAnalyticsRestore {
    const TABLES = array( 'ace_seo_analytics' => 'acecrawl_analytics', 'ace_seo_daily_views' => 'acecrawl_daily_views', 'ace_seo_post_hits' => 'acecrawl_post_hits', 'ace_seo_post_referrers' => 'acecrawl_post_referrers' );
    private static function checked_table( $name ) {
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $name ) ) { throw new RuntimeException( 'Unsafe table name.' ); }
        return $name;
    }
    private static function read_columns( $table ) {
        global $wpdb;
        $rows = $wpdb->get_results( "SHOW FULL COLUMNS FROM `$table`", ARRAY_A );
        if ( $wpdb->last_error || ! is_array( $rows ) || ! $rows ) { throw new RuntimeException( 'Could not inspect table columns.' ); }
        return array_map( static function ( $row ) {
            return array_intersect_key( $row, array_flip( array( 'Field', 'Type', 'Collation', 'Null', 'Default', 'Extra' ) ) );
        }, $rows );
    }
    private static function index_shapes( $table ) {
        global $wpdb;
        $rows = $wpdb->get_results( "SHOW INDEX FROM `$table`", ARRAY_A );
        if ( $wpdb->last_error || ! is_array( $rows ) ) { throw new RuntimeException( 'Could not inspect table indexes.' ); }
        $groups = array();
        foreach ( $rows as $row ) {
            if ( empty( $row['Column_name'] ) ) { throw new RuntimeException( 'Functional indexes require manual review.' ); }
            $name = $row['Key_name'];
            $groups[$name][(int) $row['Seq_in_index']] = array( 'primary' => 'PRIMARY' === $name, 'unique' => (int) $row['Non_unique'] === 0, 'column' => $row['Column_name'], 'sub_part' => $row['Sub_part'], 'sort' => $row['Collation'], 'type' => $row['Index_type'] );
        }
        $shapes = array();
        foreach ( $groups as $group ) { ksort( $group ); $shapes[] = wp_json_encode( array_values( $group ) ); }
        sort( $shapes, SORT_STRING );
        return $shapes;
    }
    private static function table_info( $name ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $name ) ), ARRAY_A );
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not inspect table status.' ); }
        return is_array( $row ) && $row['Name'] === $name ? $row : null;
    }
    /** Binary-safe, bounded digest of rows in ID order, for reviewed snapshots. */
    private static function snapshot( $old, $new ) {
        global $wpdb;
        $count = $wpdb->get_var( "SELECT COUNT(*) FROM `$old`" );
        if ( $wpdb->last_error || ! is_numeric($count) || (int)$count > 100000 ) { throw new RuntimeException('Source count unavailable or above 100000 rows.'); }
        $target = $wpdb->get_var( "SELECT COUNT(*) FROM `$new`" );
        if ( $wpdb->last_error || ! is_numeric($target) ) { throw new RuntimeException('Target count unavailable.'); }
        $columns = self::read_columns($old);
        $names = array_column($columns, 'Field');
        $daily = $old === $wpdb->prefix . 'ace_seo_daily_views';
        $hits = $old === $wpdb->prefix . 'ace_seo_post_hits';
        $refs = $old === $wpdb->prefix . 'ace_seo_post_referrers';
        $expected_names = $daily ? array('day','views') : ($hits ? array('post_id','day','humans','bots') : ($refs ? array('post_id','day','source','host','hits') : array('id','post_id','date_recorded','seo_score','readability_score','focus_keyword','title_length','description_length')));
        if ($names !== $expected_names) { throw new RuntimeException('Unsupported table schema.'); }
        $site_url=home_url('/');
        if (!isset($wpdb->dbname,$wpdb->prefix) || !is_string($wpdb->dbname) || $wpdb->dbname==='' || !is_string($wpdb->prefix) || $wpdb->prefix==='' || !is_string($site_url) || $site_url==='') { throw new RuntimeException('Cannot establish site identity'); }
        $ctx=hash_init('sha256');
        hash_update($ctx,wp_json_encode(array('blog'=>get_current_blog_id(),'site_identity'=>hash('sha256',serialize(array($site_url,$wpdb->dbname,$wpdb->prefix))),'database'=>$wpdb->dbname,'source'=>$old,'target'=>$new,'columns'=>$columns,'indexes'=>self::index_shapes($old),'target_count'=>(int)$target,'source_count'=>(int)$count)));
        $last_id=$daily ? '0000-00-00' : '0'; $last_day='0000-00-00'; $last_host=''; $processed=0; $sample=array();
        while ($processed<(int)$count) {
            if ($daily) {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM `$old` WHERE day > %s ORDER BY day ASC LIMIT 50",$last_id),ARRAY_A);
            } elseif ($hits) {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM `$old` WHERE post_id > %d OR (post_id = %d AND day > %s) ORDER BY post_id ASC, day ASC LIMIT 50",(int)$last_id,(int)$last_id,$last_day),ARRAY_A);
            } elseif ($refs) {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM `$old` WHERE post_id > %d OR (post_id = %d AND day > %s) OR (post_id = %d AND day = %s AND host > %s) ORDER BY post_id ASC, day ASC, host ASC LIMIT 50",(int)$last_id,(int)$last_id,$last_day,(int)$last_id,$last_day,$last_host),ARRAY_A);
            } else {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM `$old` WHERE id > %d ORDER BY id ASC LIMIT 50",(int)$last_id),ARRAY_A);
            }
            if ($wpdb->last_error || !is_array($rows) || !$rows) { throw new RuntimeException('Cannot read source rows.'); }
            foreach ($rows as $row) {
                if ($daily) {
                    if (!isset($row['day']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',(string)$row['day']) || $row['day']==='0000-00-00') { throw new RuntimeException('Unsupported daily view date.'); }
                    $last_id=(string)$row['day'];
                } elseif ($hits || $refs) {
                    if (!isset($row['post_id'],$row['day']) || !preg_match('/^[1-9][0-9]*$/D',(string)$row['post_id']) || strlen((string)$row['post_id'])>strlen((string)PHP_INT_MAX) || (strlen((string)$row['post_id'])===strlen((string)PHP_INT_MAX) && strcmp((string)$row['post_id'],(string)PHP_INT_MAX)>0) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',(string)$row['day']) || $row['day']==='0000-00-00') { throw new RuntimeException('Unsupported tracker key.'); }
                    $last_id=(string)$row['post_id']; $last_day=(string)$row['day'];
                    if ($refs) { if (!isset($row['host']) || 1!==preg_match('//u',(string)$row['host']) || false!==strpos((string)$row['host'],"\0")) { throw new RuntimeException('Unsupported tracker host.'); } $last_host=(string)$row['host']; }
                } else {
                    if (!isset($row['id']) || !preg_match('/^[1-9][0-9]*$/D',(string)$row['id']) || strlen((string)$row['id'])>strlen((string)PHP_INT_MAX) || (strlen((string)$row['id'])===strlen((string)PHP_INT_MAX) && strcmp((string)$row['id'],(string)PHP_INT_MAX)>0)) { throw new RuntimeException('Unsupported analytics ID.'); }
                    $last_id=(string)$row['id'];
                }
                ++$processed;
                $encoded=array(); foreach ($names as $name) { $value=$row[$name]; if (null!==$value && strlen((string)$value)>4096) { throw new RuntimeException('Source field exceeds size limit.'); } $encoded[]=null===$value ? null : base64_encode((string)$value); }
                if (count($sample)<5) {
                    $preview=array(); foreach ($names as $name) { $value=$row[$name]; $preview[$name]=null===$value ? null : (1===preg_match('//u',(string)$value) ? (string)$value : array('base64'=>base64_encode((string)$value))); } $sample[]=$preview;
                }
                hash_update($ctx,wp_json_encode($encoded,JSON_UNESCAPED_SLASHES) . "\n");
            }
        }
        if ($processed !== (int)$count) { throw new RuntimeException('Source changed during inspection.'); }
        return array('hash'=>hash_final($ctx),'source_count'=>(int)$count,'target_count'=>(int)$target,'columns'=>$columns,'sample'=>$sample);
    }
    public static function inspect( $suffix ) {
        global $wpdb;
        if (!isset(self::TABLES[$suffix])) { throw new InvalidArgumentException('Unsupported table.'); }
        $old=self::checked_table($wpdb->prefix.$suffix); $new=self::checked_table($wpdb->prefix.self::TABLES[$suffix]);
        if (!self::table_info($old) || !self::table_info($new) || self::read_columns($old)!==self::read_columns($new) || self::index_shapes($old)!==self::index_shapes($new)) { throw new RuntimeException('Missing or incompatible table.'); }
        return self::snapshot($old,$new);
    }
    /** Copy only after review and a drained offline maintenance window. */
    public static function copy( $suffix, $expected = '' ) {
        global $wpdb;
        if ( !isset(self::TABLES[$suffix]) || ! preg_match('/^[a-f0-9]{64}$/D',(string)$expected) ) { throw new InvalidArgumentException( 'Invalid table or review hash.' ); }
        $transaction=$wpdb->get_var('SELECT @@in_transaction');
        if ($wpdb->last_error || (string)$transaction !== '0') { return array('status'=>'unsupported_transaction_state'); }
        $old = self::checked_table( $wpdb->prefix . $suffix );
        $new = self::checked_table( $wpdb->prefix . self::TABLES[$suffix] );
        $old_info = self::table_info( $old ); $new_info = self::table_info( $new );
        if ( ! $old_info ) { return array( 'status' => 'missing_source' ); }
        if ( ! $new_info ) { return array( 'status' => 'missing_target' ); }
        if ( strcasecmp( $old_info['Engine'], 'InnoDB' ) || strcasecmp( $new_info['Engine'], 'InnoDB' ) ) { return array( 'status' => 'unsupported_engine' ); }
        foreach ( array( $old, $new ) as $table ) {
            $create = $wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N );
            if ( $wpdb->last_error || ! isset( $create[1] ) ) { throw new RuntimeException( 'Could not inspect table creation.' ); }
            if ( stripos( $create[1], 'FOREIGN KEY' ) !== false ) { return array( 'status' => 'foreign_keys' ); }
            if ( preg_match( '/\bCHECK\s*\(/i', $create[1] ) ) { return array( 'status' => 'check_constraints' ); }
            $triggers = $wpdb->get_results( $wpdb->prepare( 'SHOW TRIGGERS LIKE %s', $wpdb->esc_like( $table ) ) );
            if ( $wpdb->last_error || ! is_array( $triggers ) ) { throw new RuntimeException( 'Could not inspect triggers.' ); }
            if ( $triggers ) { return array( 'status' => 'triggers' ); }
        }
        if ( self::read_columns( $old ) !== self::read_columns( $new ) || self::index_shapes( $old ) !== self::index_shapes( $new ) ) { return array( 'status' => 'schema_mismatch' ); }
        // LOCK TABLES can implicitly commit an existing transaction; do not change caller state.
        $transaction_state=$wpdb->get_row('SELECT @@autocommit AS autocommit, @@in_transaction AS in_transaction',ARRAY_A);
        if ($wpdb->last_error || !is_array($transaction_state) || (string)$transaction_state['autocommit']!=='1' || (string)$transaction_state['in_transaction']!=='0') { return array('status'=>'unsupported_transaction_state'); }
        $advisory = 'acecrawl-table-' . substr( hash( 'sha256', $wpdb->dbname . ':' . $old ), 0, 40 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $advisory ) ) ) { return array( 'status' => 'busy' ); }
        $locked = false;
        $owner_connection = $wpdb->get_var('SELECT CONNECTION_ID()');
        if ($wpdb->last_error || !ctype_digit((string)$owner_connection) || (int)$owner_connection < 1) { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$advisory)); throw new RuntimeException('Cannot identify lock connection.'); }
        $old_wait = $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
        if ( $wpdb->last_error || ! is_numeric( $old_wait ) ) {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $advisory ) );
            throw new RuntimeException( 'Could not read session lock timeout.' );
        }
        try {
            if ( false === $wpdb->query( 'SET SESSION lock_wait_timeout = 3' ) ) { throw new RuntimeException( 'Could not set a bounded lock timeout.' ); }
            $marker = 'acecrawl_legacy_table_seen_' . hash( 'sha256', $suffix );
            $options = self::checked_table($wpdb->options);
            if ( false === $wpdb->query( "LOCK TABLES `$old` READ, `$new` WRITE, `$options` WRITE" ) ) { return array( 'status' => 'lock_failed' ); }
            $locked = true;
            // Verify engine and schema again after acquiring metadata/table locks.
            $locked_old=self::table_info($old); $locked_new=self::table_info($new);
            if (!$locked_old || !$locked_new || strcasecmp($locked_old['Engine'],'InnoDB') || strcasecmp($locked_new['Engine'],'InnoDB')) { return array('status'=>'unsupported_engine'); }
            if ( self::read_columns( $old ) !== self::read_columns( $new ) || self::index_shapes( $old ) !== self::index_shapes( $new ) ) { return array( 'status' => 'schema_mismatch' ); }
            foreach (array($old,$new) as $table) {
                $create=$wpdb->get_row("SHOW CREATE TABLE `$table`",ARRAY_N);
                if ($wpdb->last_error || !isset($create[1])) { throw new RuntimeException('Cannot recheck table definition.'); }
                if (stripos($create[1],'FOREIGN KEY')!==false || preg_match('/\bCHECK\s*\(/i',$create[1])) { return array('status'=>'unsupported_constraints'); }
                $triggers=$wpdb->get_results($wpdb->prepare('SHOW TRIGGERS LIKE %s',$wpdb->esc_like($table)));
                if ($wpdb->last_error || !is_array($triggers)) { throw new RuntimeException('Cannot recheck triggers.'); }
                if ($triggers) { return array('status'=>'triggers'); }
            }
            $snapshot=self::snapshot($old,$new);
            if (!hash_equals($snapshot['hash'],$expected)) { return array('status'=>'changed'); }
            $source = $wpdb->get_var( "SELECT COUNT(*) FROM `$old`" );
            if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not count source rows.' ); }
            $target = $wpdb->get_var( "SELECT COUNT(*) FROM `$new`" );
            if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not count target rows.' ); }
            if ( (int) $target > 0 ) { return array( 'status' => 'nonempty_target', 'source_count' => (int) $source, 'target_count' => (int) $target ); }
            $seen=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM `$options` WHERE option_name = %s",$marker));
            if ($wpdb->last_error) { throw new RuntimeException('Cannot inspect ownership marker.'); }
            if (null!==$seen) { return array( 'status' => 'missing_after_seen', 'source_count' => (int) $source ); }
            if ( ! (int) $source ) { return array( 'status' => 'empty_source' ); }
            $marker_sql=$wpdb->prepare("INSERT INTO `$options` (option_name,option_value,autoload) SELECT %s,'1','no' WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",$marker,(int)$owner_connection,$advisory);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; the options table is checked and values are bound.
            if (1!==$wpdb->query($marker_sql)) { throw new RuntimeException('Cannot record ownership or lock connection was lost.'); }
            // A lost connection releases both table and advisory locks. Guard the INSERT itself
            // against wpdb silently reconnecting after the reviewed snapshot was taken.
            $sql=$wpdb->prepare("INSERT INTO `$new` SELECT * FROM `$old` WHERE CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()",(int)$owner_connection,$advisory);
            $copied = $wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared immediately above; both table names pass checked_table and connection/lock values use placeholders.
            if ( false === $copied || (int)$copied !== (int)$source ) { throw new RuntimeException( 'Table copy failed or its lock connection was lost; the source remains untouched.' ); }
            $after_copy=$wpdb->get_row($wpdb->prepare('SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(%s) AS lock_owner',$advisory),ARRAY_A);
            if ($wpdb->last_error || !is_array($after_copy) || (string)$after_copy['connection_id']!==(string)$owner_connection || (string)$after_copy['lock_owner']!==(string)$owner_connection) { return array('status'=>'copy_uncertain'); }
            $success = array( 'status' => 'copied', 'source_count' => (int) $source, 'copied_count' => (int) $copied );
        } finally {
            $unlock_ok = ! $locked || false !== $wpdb->query( 'UNLOCK TABLES' );
            $after_unlock = $wpdb->get_var('SELECT CONNECTION_ID()');
            if ($wpdb->last_error || (string)$after_unlock!==(string)$owner_connection) { $unlock_ok=false; }
            $wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', (int) $old_wait ) );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $advisory ) );
        }
        if (!$unlock_ok) { return array('status'=>'copy_uncertain'); }
        return $success;
    }
}
