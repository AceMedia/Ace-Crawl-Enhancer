<?php
/** Offline. A deploy that deletes the release folder a long job started on must not lose the sitemap store. */
namespace AceCrawl_Store_Path_Test;
\define('ABSPATH', __DIR__ . '/');
eval('function wp_hash($data, $scheme = "auth") { return hash("sha256", "fixture|" . $data); }');
$root = \realpath(\sys_get_temp_dir()) . '/ace-sitemap-store-' . \bin2hex(\random_bytes(6));
\mkdir($root . '/shared/uploads', 0755, true); \mkdir($root . '/releases/first', 0755, true);
$checks = 0; $messages = [];
function add_action(...$args) {}
function add_filter(...$args) {}
function acecrawl_sitemap_is_enabled($setting) { return true; }
function wp_upload_dir(...$args) { global $root; return ['basedir'=>$root . '/releases/first/uploads']; }
function get_current_blog_id() { return 1; }
function trailingslashit($value) { return \rtrim($value, '/') . '/'; }
function untrailingslashit($value) { return \rtrim($value, '/'); }
function apply_filters($name, $value) { return $value; }
function wp_mkdir_p($path) { return \is_dir($path) || \mkdir($path, 0755, true); }
function wp_json_encode($value, $flags = 0) { return \json_encode($value, $flags); }
function wp_generate_password(...$args) { return \bin2hex(\random_bytes(4)); }
function wp_delete_file($path) { if (\is_file($path)) \unlink($path); }
function error_log($message) { global $messages; $messages[] = $message; return true; }
function check($ok, $label) {
    global $checks;
    if (!$ok) throw new \RuntimeException('FAIL ' . $label);
    ++$checks; echo 'PASS ', $label, "\n";
}
function remove_tree($path) {
    if (\is_link($path) || \is_file($path)) { \unlink($path); return; }
    if (\is_dir($path)) { foreach (\scandir($path) as $name) if ($name !== '.' && $name !== '..') remove_tree($path . '/' . $name); \rmdir($path); }
}
try {
    if (!@\symlink($root . '/shared/uploads', $root . '/releases/first/uploads')) {
        echo "SKIP links are not available here\n"; remove_tree($root); exit(0);
    }
    $code = \preg_replace('/^<\?php\s*/', '', \file_get_contents(\dirname(__DIR__) . '/includes/ace-sitemap-generations.php'), 1);
    require_once \dirname(__DIR__) . '/includes/ace-json.php';
    $code = \str_replace("require_once __DIR__ . '/ace-json.php';", '', $code);
    $code = \str_replace("require_once __DIR__ . '/acecrawl-noindex-safety.php';", '', $code);
    eval('namespace AceCrawl_Store_Path_Test;' . $code);

    $dir = acecrawl_sitemap_gen_dir();
    check('' !== $dir && \is_dir($dir), 'the store is made through the release folder');
    check(0 === \strpos($dir, $root . '/shared/uploads/ace-crawl-enhancer/sitemaps-'), 'the store is held by its real location, not the release folder');
    check(\is_file($root . '/shared/uploads/ace-crawl-enhancer/.htaccess') && \is_file($dir . '/.htaccess'), 'access protection is still installed');

    $committed = null;
    acecrawl_sitemap_gen_meta_update('state', function ($value) { $value['seq'] = 1; return $value; }, $committed);
    check(true === $committed, 'a record saves before the deploy');

    // The next deploy removes the release this process started on.
    \unlink($root . '/releases/first/uploads'); \rmdir($root . '/releases/first');
    $committed = null;
    $saved = acecrawl_sitemap_gen_meta_update('state', function ($value) { $value['seq'] = 2; return $value; }, $committed);
    check(true === $committed && 2 === ($saved['seq'] ?? null), 'a record still saves after the release folder is deleted');
    check(2 === (acecrawl_sitemap_gen_meta_get('state')['seq'] ?? null), 'and reads back');
    check(!$messages, 'no storage failure is logged');
    echo "OK {$checks} checks\n";
} catch (\Throwable $e) {
    echo $e->getMessage(), "\n"; remove_tree($root); exit(1);
}
remove_tree($root);
