<?php
/** Run only against a disposable WordPress install with --skip-plugins. */
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES' || !function_exists('posix_geteuid')) {
    throw new RuntimeException('Explicit disposable local POSIX test setup required.');
}
$command = getenv('ACE_BATCH_COMMAND') ?: dirname(__DIR__) . '/compat/recovery/acecrawl-legacy-batch-command.php';
require $command;
$base = rtrim(sys_get_temp_dir(), '/') . '/acecrawl-docroot-' . wp_generate_uuid4();
$webroot = $base . "/web'root";
$inside = $webroot . '/private';
$outside = $base . '/private';
$document_root = $_SERVER['DOCUMENT_ROOT'] ?? null;
try {
    foreach (array($base, $webroot, $inside, $outside) as $dir) {
        if (!mkdir($dir, 0700)) { throw new RuntimeException('Fixture directory creation failed'); }
    }
    $_SERVER['DOCUMENT_ROOT'] = wp_slash($webroot);
    if (acecrawl_legacy_batch_private_path($inside . '/plan.json')) { throw new RuntimeException('Slashed web root accepted'); }
    if (!acecrawl_legacy_batch_private_path($outside . '/plan.json')) { throw new RuntimeException('Private directory outside web root refused'); }
    $_SERVER['DOCUMENT_ROOT'] = wp_slash($base . '/missing');
    if (acecrawl_legacy_batch_private_path($outside . '/plan.json')) { throw new RuntimeException('Unresolvable web root accepted'); }
    $_SERVER['DOCUMENT_ROOT'] = array('invalid');
    if (acecrawl_legacy_batch_private_path($outside . '/plan.json')) { throw new RuntimeException('Non-string web root accepted'); }
    $_SERVER['DOCUMENT_ROOT'] = 'invalid' . chr(0) . 'root';
    if (acecrawl_legacy_batch_private_path($outside . '/plan.json')) { throw new RuntimeException('NUL web root accepted'); }
    $_SERVER['DOCUMENT_ROOT'] = '';
    if (!acecrawl_legacy_batch_private_path($outside . '/plan.json')) { throw new RuntimeException('Empty CLI document root refused'); }
    unset($_SERVER['DOCUMENT_ROOT']);
    if (!acecrawl_legacy_batch_private_path($outside . '/plan.json')) { throw new RuntimeException('Absent CLI document root refused'); }
    echo wp_json_encode(array('slashed_root_rejected'=>true,'invalid_root_rejected'=>true,'outside_accepted'=>true,'empty_and_absent_cli_accepted'=>true,'wp'=>$GLOBALS['wp_version'],'php'=>PHP_VERSION)) . PHP_EOL;
} finally {
    if ($document_root === null) { unset($_SERVER['DOCUMENT_ROOT']); } else { $_SERVER['DOCUMENT_ROOT'] = $document_root; }
    foreach (array($inside, $webroot, $outside, $base) as $dir) { if (is_dir($dir)) { rmdir($dir); } }
}
