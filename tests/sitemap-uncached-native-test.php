<?php
/** Synthetic HTTP fixture. Run only on an isolated local WordPress installation. */
if ( ! defined('WP_CLI') || ! WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || get_option('acecrawl_disposable_fixture') !== 'YES' || wp_get_environment_type() !== 'local' ) { throw new RuntimeException('Explicit disposable local test setup required.'); }
if ( ! function_exists('acecrawl_sitemap_gen_enabled') || ! function_exists('acecrawl_sitemap_cache_enabled') ) { throw new RuntimeException('Activate the candidate plugin.'); }
$original=get_option('acecrawl_sitemap_options',null);
try {
 foreach([1,0] as $v){ $options=is_array($original)?$original:[]; $options['enable_sitemap_cache']=$v; update_option('acecrawl_sitemap_options',$options); if(acecrawl_sitemap_gen_enabled() || acecrawl_sitemap_cache_enabled()) throw new RuntimeException('Sitemap cache unexpectedly active for saved setting '.$v); }
} finally { if(null===$original) delete_option('acecrawl_sitemap_options'); else update_option('acecrawl_sitemap_options',$original); }
$url=getenv('ACECRAWL_DISPOSABLE_SITEMAP_URL');
if (!$url || !preg_match('~^http://(?:127\\.0\\.0\\.1|localhost)(?::[0-9]+)?/~',$url)) throw new RuntimeException('Set ACECRAWL_DISPOSABLE_SITEMAP_URL to an isolated localhost sitemap URL.');
$r=wp_remote_get($url,['timeout'=>20,'redirection'=>0]); if(is_wp_error($r)) throw new RuntimeException($r->get_error_message());
if(wp_remote_retrieve_response_code($r)!==200 || stripos(wp_remote_retrieve_header($r,'content-type'),'xml')===false || stripos(wp_remote_retrieve_header($r,'cache-control'),'no-store')===false) throw new RuntimeException('Expected HTTP 200 XML with Cache-Control no-store.');
echo wp_json_encode(['saved_cache_enabled_and_disabled'=>true,'http_no_store'=>true]).PHP_EOL;
