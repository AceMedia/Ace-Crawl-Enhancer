<?php
/** Synthetic fixture: only use an explicitly marked disposable local WordPress site. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ACECRAWL_DISPOSABLE_TEST' ) !== '1' || get_option( 'acecrawl_disposable_fixture' ) !== 'YES' || wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Explicit disposable local test setup required.' ); }
if(!is_multisite())throw new Exception('network required');
require __DIR__ . '/experimental-legacy-api-bridge.php';
update_option('acecrawl_experimental_metadata_mode','legacy');
$a=wp_insert_post(['post_title'=>'site1 bridge','post_status'=>'publish']); update_post_meta($a,'_ace_seo_title','one old');
switch_to_blog(2); update_option('acecrawl_experimental_metadata_mode','current');
$b=wp_insert_post(['post_title'=>'site2 bridge','post_status'=>'publish']); update_post_meta($b,'_acecrawl_title','two new'); restore_current_blog();
AceCrawlExperimentalLegacyApiBridge::register();
if(get_post_meta($a,'_acecrawl_title',true)!=='one old')throw new Exception('site1 mapping');
switch_to_blog(2); if(get_post_meta($b,'_ace_seo_title',true)!=='two new')throw new Exception('site2 mapping'); update_post_meta($b,'_ace_seo_title','two edited'); restore_current_blog();
if(get_post_meta($a,'_acecrawl_title',true)!=='one old')throw new Exception('site2 mode leaked');
switch_to_blog(2); if(get_post_meta($b,'_acecrawl_title',true)!=='two edited')throw new Exception('site2 write lost'); restore_current_blog();
echo 'PASS per-site modes survive switch_to_blog'.PHP_EOL;
