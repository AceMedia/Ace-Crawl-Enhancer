<?php
/** Scoped recovery-query isolation for a dedicated WordPress database connection. */
defined('ABSPATH') || exit;
class AceCrawlLegacyHookProxy implements Iterator, ArrayAccess {
 private $target,$kind,$state;
 public function __construct($target,$kind,$state) {$this->target=$target;$this->kind=$kind;$this->state=$state;}
 public function &__get($name){return $this->target->$name;}
 public function __isset($name){return isset($this->target->$name);}
 #[\ReturnTypeWillChange]
 public function current(){return $this->target->current();}
 #[\ReturnTypeWillChange]
 public function key(){return $this->target->key();}
 #[\ReturnTypeWillChange]
 public function next(){$this->target->next();}
 #[\ReturnTypeWillChange]
 public function rewind(){$this->target->rewind();}
 #[\ReturnTypeWillChange]
 public function valid(){return $this->target->valid();}
 #[\ReturnTypeWillChange]
 public function offsetExists($offset){return $this->target->offsetExists($offset);}
 #[\ReturnTypeWillChange]
 public function offsetGet($offset){return $this->target->offsetGet($offset);}
 #[\ReturnTypeWillChange]
 public function offsetSet($offset,$value){$this->target->offsetSet($offset,$value);}
 #[\ReturnTypeWillChange]
 public function offsetUnset($offset){$this->target->offsetUnset($offset);}
 public function add_filter($hook_name,$callback,$priority,$accepted_args){return $this->target->add_filter($hook_name,$callback,$priority,$accepted_args);}
 public function remove_filter($hook_name,$callback,$priority){return $this->target->remove_filter($hook_name,$callback,$priority);}
 public function has_filter($hook_name='',$callback=false,$priority=false){return $this->target->has_filter($hook_name,$callback,$priority);}
 public function has_filters(){return $this->target->has_filters();}
 public function remove_all_filters($priority=false){return $this->target->remove_all_filters($priority);}
 public function apply_filters($value,$args){
  if($this->kind==='query'&&!$this->state->consumed){$this->state->consumed=true;return $value;}
  return $this->target->apply_filters($value,$args);
 }
 public function do_action($args){return $this->target->do_action($args);}
 public function do_all_hook(&$args){
  if($this->kind==='all'&&!$this->state->consumed&&isset($args[0])&&$args[0]==='query')return;
  if($this->target->has_filters())return $this->target->do_all_hook($args);
 }
}
class AceCrawlLegacyWpdbPeer extends wpdb {
 private $query_depth=0;
 public function __construct($dbuser,$dbpassword,$dbname,$dbhost){$this->suppress_errors(true);parent::__construct($dbuser,$dbpassword,$dbname,$dbhost);}
 public function show_errors($show=true){return parent::show_errors(false);}

 public function bail($message,$error_code='500'){$this->ready=false;return false;}
 public function db_connect($allow_bail=true){return parent::db_connect(false);}
 public function check_connection($allow_bail=true){return false;}
 public function query($query){
  global $wp_filter;
  if($this->query_depth>0 && doing_filter('log_query_custom_data')) { $this->last_error='reentrant logging query'; return false; }
  ++$this->query_depth;
  $saved_query=isset($wp_filter['query'])?$wp_filter['query']:new WP_Hook();
  $saved_all=isset($wp_filter['all'])?$wp_filter['all']:new WP_Hook();
  $state=(object)array('consumed'=>false);
  $query_proxy=new AceCrawlLegacyHookProxy($saved_query,'query',$state);
  $all_proxy=new AceCrawlLegacyHookProxy($saved_all,'all',$state);
  $wp_filter['query']=$query_proxy; $wp_filter['all']=$all_proxy;
  try{return parent::query($this->remove_placeholder_escape($query));}
  finally {
   --$this->query_depth;
   if(isset($wp_filter['query']) && $wp_filter['query']===$query_proxy){if($saved_query->has_filters())$wp_filter['query']=$saved_query;else unset($wp_filter['query']);}
   if(isset($wp_filter['all']) && $wp_filter['all']===$all_proxy){if($saved_all->has_filters())$wp_filter['all']=$saved_all;else unset($wp_filter['all']);}
  }
 }
 public function close_peer(){remove_filter('query',array($this,'remove_placeholder_escape'),0);return parent::close();}
}
