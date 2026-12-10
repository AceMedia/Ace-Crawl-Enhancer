<?php
/** Schedule bounded legacy redirect recovery. */
defined('ABSPATH') || exit;
function acecrawl_auto_redirect_running($set=null) {
 static $running=false;
 if ($set!==null) $running=(bool)$set;
 return $running;
}
function acecrawl_auto_redirect_maybe_schedule() {
 global $wpdb;
 if (acecrawl_auto_redirect_running()) return 'running';
 if (get_transient('acecrawl_auto_redirect_schedule_check_v1')) return 'recent';
 $latest=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key=%s ORDER BY meta_id DESC LIMIT 1",'_ace_seo_redirect_to'));
 if ($wpdb->last_error) { return 'error'; } if (null===$latest) { return 'no_legacy'; }
 $cursor=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acecrawl_auto_redirect_cursor_v1'));
 if ($wpdb->last_error || (null!==$cursor && (!ctype_digit((string)$cursor) || (string)(int)$cursor!==(string)$cursor)) || !ctype_digit((string)$latest) || (string)(int)$latest!==(string)$latest) { return 'error'; }
 if ((int)$latest <= (int)$cursor) { set_transient('acecrawl_auto_redirect_schedule_check_v1',1,5*MINUTE_IN_SECONDS); return 'complete'; }
 if (wp_next_scheduled('acecrawl_auto_redirect_batch')) { set_transient('acecrawl_auto_redirect_schedule_check_v1',1,5*MINUTE_IN_SECONDS); return 'already_scheduled'; }
 $result=wp_schedule_single_event(time()+30,'acecrawl_auto_redirect_batch',array(),true);
 if (is_wp_error($result) || !$result) return 'schedule_failed';
 set_transient('acecrawl_auto_redirect_schedule_check_v1',1,5*MINUTE_IN_SECONDS); return 'scheduled';
}
function acecrawl_auto_redirect_run_scheduled() {

 if (acecrawl_auto_redirect_running()) return array('status'=>'busy');
 acecrawl_auto_redirect_running(true);
 try { $result=acecrawl_auto_redirect_worker(25); }
 finally { acecrawl_auto_redirect_running(false); }
 if (in_array($result['status']??'',array('more','busy'),true)) {
  $delay='busy'===($result['status']??'') ? 120 : 30;
  if (!wp_next_scheduled('acecrawl_auto_redirect_batch')) { wp_schedule_single_event(time()+$delay,'acecrawl_auto_redirect_batch'); }
 } elseif (in_array($result['status']??'',array('stopped','failed','query_failed','cursor_write_failed','lost_scan_lock','invalid_cursor','unsupported','unsupported_id','review_flag_failed'),true)) {
  if (!wp_next_scheduled('acecrawl_auto_redirect_batch')) { wp_schedule_single_event(time()+HOUR_IN_SECONDS,'acecrawl_auto_redirect_batch'); }
 }
 return $result;
}

/** Administrative review notice; legacy rows are preserved for explicit inspection. */
function acecrawl_auto_redirect_review_notice() {
 if (!current_user_can('manage_options')) return;
 if (get_option('acecrawl_auto_redirect_needs_review_v1')==='1') echo '<div class="notice notice-warning"><p>' . esc_html__('Some legacy redirects were not restored because they conflict, are incomplete, have an unsupported expiry, or have a Trash action. Review them before relying on redirects.', 'ace-crawl-enhancer') . '</p></div>';
 if (get_option('acecrawl_auto_redirect_bulk_delete_blocked_v1')==='1') echo '<div class="notice notice-warning"><p>' . esc_html__('A bulk deletion of redirect metadata was blocked while legacy redirects exist. Review the legacy data before trying again.', 'ace-crawl-enhancer') . '</p></div>';
}

add_action('acecrawl_auto_redirect_batch','acecrawl_auto_redirect_run_scheduled');
add_action('admin_notices','acecrawl_auto_redirect_review_notice');
add_action('admin_init',static function() { if (current_user_can('manage_options')) acecrawl_auto_redirect_maybe_schedule(); });
