<?php
/** Run with wp eval-file against a disposable site with --skip-plugins. */
$package = getenv('ACE_BREADCRUMB_PACKAGE');
if (!$package || !is_file($package . '/accelerated-crawl-enhancer.php')) { throw new RuntimeException('Package missing'); }
require $package . '/accelerated-crawl-enhancer.php';
$registry = WP_Block_Type_Registry::get_instance();
$existing = getenv('ACE_BREADCRUMB_EXISTING');
if ($existing) {
    register_block_type('ace-seo/breadcrumbs', array('render_callback' => static function () { return 'existing legacy block'; }));
}
$plugin = AceCrawlEnhancer::get_instance();
$method = new ReflectionMethod('AceCrawlEnhancer', 'register_blocks');
$method->setAccessible(true);
$method->invoke($plugin);
$legacy = $registry->get_registered('ace-seo/breadcrumbs');
$current = $registry->get_registered('acecrawl/breadcrumbs');
if (!$legacy || !$current) { throw new RuntimeException('Missing block'); }
$out = do_blocks('<!-- wp:ace-seo/breadcrumbs {"ariaLabel":"Legacy test"} /-->');
if ($existing) {
    if ('existing legacy block' !== $out) { throw new RuntimeException('Existing block was replaced'); }
} else {
    if (false === strpos($out, '<nav') || false === strpos($out, 'Legacy test') || !empty($legacy->supports['inserter'])) { throw new RuntimeException('Legacy block did not render or was not hidden: '.$out); }
    if ($legacy->attributes !== $current->attributes || $legacy->uses_context !== $current->uses_context) { throw new RuntimeException('Legacy block metadata differs'); }
}
$modern = do_blocks('<!-- wp:acecrawl/breadcrumbs {"ariaLabel":"Modern test"} /-->');
if (false === strpos($modern, '<nav') || false === strpos($modern, 'Modern test')) { throw new RuntimeException('Current block did not render'); }
echo wp_json_encode(array('legacy_rendered'=>true,'existing_preserved'=>(bool)$existing,'current_rendered'=>true,'php'=>PHP_VERSION,'wp'=>$GLOBALS['wp_version'])).PHP_EOL;
