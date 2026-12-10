<?php
/**
 * Ace Crawl Enhancer - Advanced SEO Plugin
 *
 * @package AceCrawlEnhancer
 * @version 1.0.114
 * @author AceMedia
 * @description A modern SEO plugin with seamless Yoast migration, AI-powered optimization, and advanced performance features
 * 
 * @wordpress-plugin
 * Plugin Name: Ace Crawl Enhancer
 * Plugin URI: https://github.com/AceMedia/Ace-Crawl-Enhancer
 * Description: Advanced SEO plugin with seamless Yoast migration, modern interface, AI-powered optimization, and comprehensive SEO features.
 * Version: 1.0.114
 * Author: AceMedia
 * Text Domain: ace-crawl-enhancer
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

if (version_compare(PHP_VERSION, '7.4', '<') || version_compare($GLOBALS['wp_version'], '6.0', '<')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>' . esc_html__('Ace SEO requires WordPress 6.0 and PHP 7.4 or newer.', 'ace-crawl-enhancer') . '</p></div>';
    });
    return;
}

// Define plugin constants
define('ACECRAWL_VERSION', '1.0.114');
define('ACECRAWL_FILE', __FILE__);
define('ACECRAWL_PATH', plugin_dir_path(__FILE__));
define('ACECRAWL_URL', plugin_dir_url(__FILE__));
define('ACECRAWL_BASENAME', plugin_basename(__FILE__));
require_once ACECRAWL_PATH . 'includes/acecrawl-names.php';
require_once ACECRAWL_PATH . 'includes/acecrawl-legacy-dedicated-db.php';
require_once ACECRAWL_PATH . 'includes/acecrawl-legacy-general-settings.php';
$acecrawl_general_recovery_status = acecrawl_auto_general_settings();
if ($acecrawl_general_recovery_status === 'unsupported_cache') { add_action('admin_notices', static function () { if (current_user_can('manage_options')) echo '<div class="notice notice-warning"><p>' . esc_html__('Legacy general settings need review: automatic recovery is deferred while an object-cache drop-in is active.', 'ace-crawl-enhancer') . '</p></div>'; }); }
elseif ( ! acecrawl_general_defaults_allowed( $acecrawl_general_recovery_status ) && ! in_array( $acecrawl_general_recovery_status, array( 'copied', 'owned_current' ), true ) ) { add_action( 'admin_notices', static function () { if ( current_user_can( 'manage_options' ) ) echo '<div class="notice notice-warning"><p>' . esc_html__( 'Legacy general settings could not be recovered automatically. Review the legacy data before creating new settings.', 'ace-crawl-enhancer' ) . '</p></div>'; } ); }

// The public view counter is one INSERT. Answer a plain hit here, before the rest of WordPress
// loads; anything unusual carries on to the normal REST route.
$acecrawl_request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
$acecrawl_request_uri    = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
// acecrawl-source-only:start
// Pages cached before the REST namespace was renamed still call the old one; send those calls to the new routes.
if (false !== strpos($acecrawl_request_uri, '/ace-seo/v1/')) {
    $acecrawl_request_uri   = str_replace('/ace-seo/v1/', '/' . ACECRAWL_REST_NAMESPACE . '/', $acecrawl_request_uri);
    $_SERVER['REQUEST_URI'] = $acecrawl_request_uri;
}
// acecrawl-source-only:end
if ('post' === $acecrawl_request_method && preg_match('#/' . preg_quote(rest_get_url_prefix(), '#') . '/' . preg_quote(ACECRAWL_REST_NAMESPACE, '#') . '/aggregate-view/?(\?|\z)#', $acecrawl_request_uri)) {
    require_once ACECRAWL_PATH . 'includes/class-ace-seo-view-tracker.php';
    require_once ACECRAWL_PATH . 'includes/class-ace-seo-aggregate-views.php';
    if (AceCrawlAggregateViews::fast_refuse($_SERVER)) {
        status_header(401);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo '{"code":"rest_forbidden","message":"Sorry, you are not allowed to do that.","data":{"status":401}}';
        exit;
    }
    if (AceCrawlAggregateViews::fast_hit($_SERVER, (string) file_get_contents('php://input'))) {
        status_header(204);
        header('Cache-Control: no-store');
        exit;
    }
}

require_once ACECRAWL_PATH . 'includes/plugin-runtime.php';
