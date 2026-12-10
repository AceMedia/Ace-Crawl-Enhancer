<?php
/** WordPress-native recovery connection isolated from caller transactions. */
defined('ABSPATH') || exit;
require_once __DIR__.'/acecrawl-legacy-wpdb-peer.php';
final class AceCrawlLegacyDedicatedDB {
 public $dbname,$prefix,$options,$posts,$postmeta,$termmeta,$terms,$last_error='';
 private $original,$peer,$original_id,$peer_id,$identity,$session;
 private function __construct($original,$peer,$session,$peer_id,$identity) {
  $this->original=$original;$this->peer=$peer;$this->session=$session;$this->original_id=(string)$session['cid'];$this->peer_id=(string)$peer_id;$this->identity=$identity;
  foreach(array('dbname','prefix','options','posts','postmeta','termmeta','terms') as $key)$this->$key=$original->$key;
 }
 public static function open() {
  global $wpdb;
  if(get_class($wpdb)!=='wpdb'||(defined('WP_CONTENT_DIR')&&(file_exists(WP_CONTENT_DIR.'/db.php')||is_link(WP_CONTENT_DIR.'/db.php')))||!defined('DB_HOST')||!defined('DB_NAME')||!defined('DB_USER')||!defined('DB_PASSWORD'))return null;
  if(!isset($wpdb->dbname,$wpdb->prefix)||!is_string($wpdb->dbname)||$wpdb->dbname===''||!is_string($wpdb->prefix)||$wpdb->dbname!==DB_NAME)return null;
  foreach(array('options','posts','postmeta','termmeta','terms') as $key)if(!isset($wpdb->$key)||!preg_match('/^[A-Za-z0-9_]+$/D',$wpdb->$key))return null;
  $initial=$wpdb->get_row('SELECT DATABASE() AS db, @@hostname AS host, @@port AS port, @@server_id AS server_id, VERSION() AS version, CONNECTION_ID() AS cid, @@SESSION.sql_mode AS sql_mode, @@character_set_client AS charset_name, @@collation_connection AS collation_name',ARRAY_A);if($wpdb->last_error||!is_array($initial)||$initial['db']!==$wpdb->dbname)return null;
  try { $peer=@new AceCrawlLegacyWpdbPeer(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST); } catch (Throwable $e) { return null; }
  if(!$peer->ready){$peer->close_peer();return null;}
  try {
   if(!preg_match('/^[A-Za-z0-9_]+$/D',$initial['charset_name'])||!preg_match('/^[A-Za-z0-9_]+$/D',$initial['collation_name']))throw new RuntimeException('charset');
   $peer->set_charset($peer->dbh,$initial['charset_name'],$initial['collation_name']);
   $peer->charset=$initial['charset_name'];$peer->collate=$initial['collation_name'];
   if(false===$peer->query($peer->prepare('SET SESSION sql_mode=%s',$initial['sql_mode'])))throw new RuntimeException('mode');
   $other=$peer->get_row('SELECT DATABASE() AS db, @@hostname AS host, @@port AS port, @@server_id AS server_id, VERSION() AS version, CONNECTION_ID() AS cid, @@SESSION.sql_mode AS sql_mode, @@character_set_client AS charset_name, @@collation_connection AS collation_name',ARRAY_A);if($peer->last_error||!is_array($other))throw new RuntimeException('peer');
   foreach(array('db','host','port','server_id','version','sql_mode','charset_name','collation_name') as $key)if((string)$other[$key] !== (string)$initial[$key])throw new RuntimeException('mismatch');
   $identity='acecrawl-peer-'.bin2hex(random_bytes(16));
   if('1'!==(string)$peer->get_var($peer->prepare('SELECT GET_LOCK(%s,0)',$identity)))throw new RuntimeException('lock');
   $owner=$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$identity));$check=$wpdb->get_row('SELECT DATABASE() AS db, @@hostname AS host, @@port AS port, @@server_id AS server_id, VERSION() AS version, CONNECTION_ID() AS cid, @@SESSION.sql_mode AS sql_mode, @@character_set_client AS charset_name, @@collation_connection AS collation_name',ARRAY_A);
   if($wpdb->last_error||(string)$owner!==(string)$other['cid']||!is_array($check)||(string)$check['cid']!==(string)$initial['cid'])throw new RuntimeException('original');
   foreach(array('sql_mode','charset_name','collation_name') as $key)if($check[$key]!==$initial[$key])throw new RuntimeException('original session');
   return new self($wpdb,$peer,$initial,$other['cid'],$identity);
  }catch(Throwable $e){$peer->close_peer();return null;}
 }
 private function original_valid(){
  $r=$this->original->get_row('SELECT CONNECTION_ID() AS cid, @@SESSION.sql_mode AS sql_mode, @@character_set_client AS charset_name, @@collation_connection AS collation_name',ARRAY_A);
  if($this->original->last_error||!is_array($r)||(string)$r['cid']!==$this->original_id)return false;
  foreach(array('sql_mode','charset_name','collation_name') as $key)if($r[$key]!==$this->session[$key])return false;return true;
 }
 public function verify_peer(){
  if(!$this->original_valid())return false;
  $id=$this->peer->get_var('SELECT CONNECTION_ID()');if($this->peer->last_error||(string)$id!==$this->peer_id)return false;
  $owner=$this->original->get_var($this->original->prepare('SELECT IS_USED_LOCK(%s)',$this->identity));
  return !$this->original->last_error&&(string)$owner===$this->peer_id&&$this->original_valid();
 }
 private static function collision($value,$token,$depth=0){
  if($depth>4)return true;if(is_array($value)){foreach($value as $v)if(self::collision($v,$token,$depth+1))return true;return false;}
  if(is_string($value))return strpos($value,$token)!==false;return !is_scalar($value)&&$value!==null;
 }
 public function prepare($query,...$args){
  $token=$this->peer->placeholder_escape();if(!is_string($token)||$token===''||self::collision($query,$token)||self::collision($args,$token)){$this->last_error='placeholder collision';return false;}
  $v=$this->peer->prepare($query,...$args);return is_string($v)?$this->peer->remove_placeholder_escape($v):false;
 }
 public function query($sql){$r=$this->peer->query($sql);$this->last_error=$this->peer->last_error;return $r;}
 public function get_results($sql,$output=OBJECT){if($output!==ARRAY_A){$this->last_error='unsupported output';return null;}$r=$this->peer->get_results($sql,$output);$this->last_error=$this->peer->last_error;return $r;}
 public function get_row($sql,$output=OBJECT){$rows=$this->get_results($sql,$output);return is_array($rows)&&$rows?$rows[0]:null;}
 public function get_var($sql){$rows=$this->get_results($sql,ARRAY_A);return is_array($rows)&&$rows?reset($rows[0]):null;}
 public function close(){$this->peer->close_peer();}
}
