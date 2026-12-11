<?php
/** Actual schema graph class with synthetic WordPress object cache, option and post APIs. */
if(PHP_SAPI!=='cli'||defined('ABSPATH')){exit(1);}
define('ABSPATH',__DIR__.'/');define('ACECRAWL_VERSION','fixture');define('HOUR_IN_SECONDS',3600);
$GLOBALS['blog_id']=1;$GLOBALS['options']=[];$GLOBALS['cache']=[];$GLOBALS['cache_ttl']=[];$GLOBALS['printed']=[];$GLOBALS['hooks']=[];$GLOBALS['permalinks']=[];$GLOBALS['filters']=[];$checks=0;
class WP_Post{public $post_type='post';public $post_status='publish';}
function get_current_blog_id(){return (int)$GLOBALS['blog_id'];}
function untrailingslashit($value){return rtrim($value,'/');}
function get_option($name,$default=false){return array_key_exists($name,$GLOBALS['options'])?$GLOBALS['options'][$name]:$default;}
function update_option($name,$value,$autoload=null){$GLOBALS['options'][$name]=$value;return true;}
function wp_cache_get($key,$group='',$force=false,&$found=null){$found=isset($GLOBALS['cache'][$group][$key]);return $found?$GLOBALS['cache'][$group][$key]:false;}
function wp_cache_set($key,$value,$group='',$expire=0){$GLOBALS['cache'][$group][$key]=$value;$GLOBALS['cache_ttl'][$group][$key]=$expire;return true;}
function wp_cache_delete($key,$group=''){$had=isset($GLOBALS['cache'][$group][$key]);unset($GLOBALS['cache'][$group][$key]);return $had;}
function wp_json_encode($data,$flags=0){return json_encode($data,$flags);}
function wp_print_inline_script_tag($content,$attributes=[]){$GLOBALS['printed'][]=[$content,$attributes];}
function add_action($hook,$callback,$priority=10,$accepted=1){$GLOBALS['hooks'][$hook][]=[$callback,$accepted];return true;}
function apply_filters($hook,$value,...$args){if(isset($GLOBALS['filters'][$hook]))return call_user_func($GLOBALS['filters'][$hook],$value,...$args);return $value;}
function is_user_logged_in(){return !empty($GLOBALS['logged_in']);}
function is_404(){return !empty($GLOBALS['is_404']);}
function is_search(){return !empty($GLOBALS['is_search']);}
function wp_using_ext_object_cache(){return !empty($GLOBALS['ext_cache']);}
function wp_is_post_revision($post_id){return false;}
function wp_is_post_autosave($post_id){return false;}
function get_post_type($post_id){return 'post';}
function get_post_status($post_id){return 'publish';}
function get_permalink($post_id){return $GLOBALS['permalinks'][$post_id]??'https://example.test/p'.$post_id;}
function is_post_type_viewable($post_type){return 'attachment'!==$post_type;}
function check($ok,$label){global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);++$checks;echo "PASS $label\n";}
function reset_generation_guard(){
    $property=new ReflectionProperty(AceCrawlSchemaGraph::class,'invalidated_all');
    if(PHP_VERSION_ID<80100){$property->setAccessible(true);}
    $property->setValue(null,false);
}
set_error_handler(static function($level,$message,$file,$line){throw new ErrorException($message,0,$level,$file,$line);});
try{
    require dirname(__DIR__).'/includes/frontend/class-ace-seo-schema-graph.php';

    $url='https://example.test/hello';$slash='https://example.test/hello/';
    $key=AceCrawlSchemaGraph::cache_key($url);
    check($key===AceCrawlSchemaGraph::cache_key($slash),'a trailing slash shares one key');
    $GLOBALS['blog_id']=2;
    check($key!==AceCrawlSchemaGraph::cache_key($url),'each multisite blog keeps its own key');
    $GLOBALS['blog_id']=1;

    $json=AceCrawlSchemaGraph::encode([['@type'=>'Thing','name'=>'A & B <tag>']]);
    check(0===strpos($json,'{"@context":"https:\/\/schema.org","@graph":['),'encode wraps context and graph');
    check(false===strpos($json,'<')&&false===strpos($json,'&'),'encode escapes tags and ampersands');
    check(''===AceCrawlSchemaGraph::encode([]),'an empty graph encodes to nothing');

    check(''===AceCrawlSchemaGraph::get_cached_json($url),'a miss returns an empty string');
    check(AceCrawlSchemaGraph::set_cached_json($url,$json),'a payload is stored');
    check($json===AceCrawlSchemaGraph::get_cached_json($url),'the stored payload reads back');
    check(43200===$GLOBALS['cache_ttl']['acecrawl_schema'][AceCrawlSchemaGraph::cache_key($url)],'the default ttl is twelve hours');
    $GLOBALS['filters']['acecrawl_schema_cache_ttl']=static function($ttl){return 0;};
    AceCrawlSchemaGraph::set_cached_json($url,$json);
    check(0===$GLOBALS['cache_ttl']['acecrawl_schema'][AceCrawlSchemaGraph::cache_key($url)],'a ttl filter can keep entries until invalidation');
    unset($GLOBALS['filters']['acecrawl_schema_cache_ttl']);

    $GLOBALS['ext_cache']=true;
    check(AceCrawlSchemaGraph::is_cacheable_request($url),'a persistent object cache enables caching');
    $GLOBALS['ext_cache']=false;
    check(!AceCrawlSchemaGraph::is_cacheable_request($url),'no persistent cache leaves caching off');
    $GLOBALS['filters']['acecrawl_schema_cache_enabled']=static function(){return true;};
    check(AceCrawlSchemaGraph::is_cacheable_request($url),'a filter can force caching on');
    unset($GLOBALS['filters']['acecrawl_schema_cache_enabled']);
    $GLOBALS['ext_cache']=true;
    $GLOBALS['logged_in']=true;
    check(!AceCrawlSchemaGraph::is_cacheable_request($url),'logged-in visitors bypass the cache');
    $GLOBALS['logged_in']=false;
    $GLOBALS['is_404']=true;
    check(!AceCrawlSchemaGraph::is_cacheable_request($url),'404 pages bypass the cache');
    $GLOBALS['is_404']=false;
    $GLOBALS['is_search']=true;
    check(!AceCrawlSchemaGraph::is_cacheable_request($url),'search pages bypass the cache');
    $GLOBALS['is_search']=false;
    check(!AceCrawlSchemaGraph::is_cacheable_request($url.'?utm_source=x'),'query strings bypass the cache');

    $other='https://example.test/other';
    AceCrawlSchemaGraph::set_cached_json($other,$json);
    check(AceCrawlSchemaGraph::invalidate($url),'one cached url is dropped');
    check(''===AceCrawlSchemaGraph::get_cached_json($url),'the dropped url is gone');
    check($json===AceCrawlSchemaGraph::get_cached_json($other),'other urls stay cached');

    reset_generation_guard();
    $generation=AceCrawlSchemaGraph::cache_generation();
    AceCrawlSchemaGraph::invalidate_all();
    check($generation+1===AceCrawlSchemaGraph::cache_generation(),'a site-wide invalidation bumps the generation');
    AceCrawlSchemaGraph::invalidate();
    check($generation+1===AceCrawlSchemaGraph::cache_generation(),'one request bumps at most once');
    check(''===AceCrawlSchemaGraph::get_cached_json($other),'entries from the old generation are unreachable');

    reset_generation_guard();
    $generation=AceCrawlSchemaGraph::cache_generation();
    AceCrawlSchemaGraph::invalidate_status_change('publish','publish',new WP_Post());
    check($generation===AceCrawlSchemaGraph::cache_generation(),'an unchanged publish state keeps the cache');
    AceCrawlSchemaGraph::invalidate_status_change('publish','draft',new WP_Post());
    check($generation+1===AceCrawlSchemaGraph::cache_generation(),'entering or leaving publish bumps the generation');

    reset_generation_guard();
    $draft_url='https://example.test/draft-post';
    $GLOBALS['permalinks'][77]=$draft_url;
    AceCrawlSchemaGraph::set_cached_json($draft_url,$json);
    $generation=AceCrawlSchemaGraph::cache_generation();
    $draft=new WP_Post();$draft->post_status='draft';
    AceCrawlSchemaGraph::invalidate_post(77,$draft,true);
    check(''===AceCrawlSchemaGraph::get_cached_json($draft_url),'a draft save drops its own url');
    check($generation===AceCrawlSchemaGraph::cache_generation(),'a draft save keeps the generation');

    reset_generation_guard();
    $generation=AceCrawlSchemaGraph::cache_generation();
    AceCrawlSchemaGraph::invalidate_post(78,new WP_Post(),true);
    check($generation+1===AceCrawlSchemaGraph::cache_generation(),'a published save bumps the generation');

    reset_generation_guard();
    $attachment_url='https://example.test/attachment-79';
    $GLOBALS['permalinks'][79]=$attachment_url;
    AceCrawlSchemaGraph::set_cached_json($attachment_url,$json);
    $generation=AceCrawlSchemaGraph::cache_generation();
    $attachment=new WP_Post();$attachment->post_type='attachment';$attachment->post_status='inherit';
    AceCrawlSchemaGraph::invalidate_post(79,$attachment,true);
    check($json===AceCrawlSchemaGraph::get_cached_json($attachment_url)&&$generation===AceCrawlSchemaGraph::cache_generation(),'an attachment edit leaves schema alone');

    $render_url='https://example.test/render';
    $built=[['@type'=>'Thing','name'=>'X']];
    check(AceCrawlSchemaGraph::render_cached($built,$render_url),'a miss renders and stores the graph');
    $printed=end($GLOBALS['printed']);
    check($printed[0]===AceCrawlSchemaGraph::encode($built)&&array('type'=>'application/ld+json')===$printed[1],'the rendered payload prints as json-ld');
    check($printed[0]===AceCrawlSchemaGraph::get_cached_json($render_url),'the rendered payload is cached');
    check(!AceCrawlSchemaGraph::render_cached([],$render_url),'an empty graph is not cached');

    check(isset($GLOBALS['hooks']['save_post'][0])&&[AceCrawlSchemaGraph::class,'invalidate_post']===$GLOBALS['hooks']['save_post'][0][0]&&3===$GLOBALS['hooks']['save_post'][0][1],'save_post invalidation loads on every request');
    check(isset($GLOBALS['hooks']['transition_post_status'][0])&&[AceCrawlSchemaGraph::class,'invalidate_status_change']===$GLOBALS['hooks']['transition_post_status'][0][0]&&3===$GLOBALS['hooks']['transition_post_status'][0][1],'status transitions load on every request');
    check(isset($GLOBALS['hooks']['update_option_acecrawl_options'],$GLOBALS['hooks']['update_option_permalink_structure']),'settings and permalink changes clear the cache');
    check(isset($GLOBALS['hooks']['switch_theme'],$GLOBALS['hooks']['profile_update'],$GLOBALS['hooks']['edited_term'],$GLOBALS['hooks']['updated_term_meta']),'theme, profile and term changes clear the cache');

    echo "Completed $checks schema cache checks on PHP ".PHP_VERSION."; no WordPress bootstrap, hosted data, HTTP, mail or cron\n";
}finally{restore_error_handler();}
