<?php
/** EXPERIMENTAL automatic title-worker scheduling. */
defined('ABSPATH') || exit;
function acecrawl_auto_title_maybe_schedule() {
 global $wpdb;
 if (get_transient('acecrawl_auto_title_schedule_check_v1')) { return 'recent'; }
 $global=$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s",'acecrawl_title_global_delete_v1'));
 if ($wpdb->last_error) { return 'error'; } if (null!==$global) { return 'globally_disabled'; }
 $latest=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key=%s ORDER BY meta_id DESC LIMIT 1",'_ace_seo_title'));
 if ($wpdb->last_error) { return 'error'; } if (null===$latest) { return 'no_legacy'; }
 $cursor=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'acecrawl_auto_title_cursor_v1'));
 if ($wpdb->last_error || (null!==$cursor && (!ctype_digit((string)$cursor) || (string)(int)$cursor!==(string)$cursor)) || !ctype_digit((string)$latest) || (string)(int)$latest!==(string)$latest) { return 'error'; }
 if ((int)$latest <= (int)$cursor) { set_transient('acecrawl_auto_title_schedule_check_v1',1,5*MINUTE_IN_SECONDS); return 'complete'; }
 if (wp_next_scheduled('acecrawl_auto_title_batch')) { set_transient('acecrawl_auto_title_schedule_check_v1',1,5*MINUTE_IN_SECONDS); return 'already_scheduled'; }
 $result=wp_schedule_single_event(time()+30,'acecrawl_auto_title_batch',array(),true);
 if (is_wp_error($result) || !$result) { return 'schedule_failed'; }
 set_transient('acecrawl_auto_title_schedule_check_v1',1,5*MINUTE_IN_SECONDS); return 'scheduled';
}
function acecrawl_auto_title_run_scheduled() {
 $result=acecrawl_auto_title_worker(25);
 if (in_array($result['status']??'',array('more','busy'),true)) {
  $delay='busy'===($result['status']??'') ? 120 : 30;
  if (!wp_next_scheduled('acecrawl_auto_title_batch')) { wp_schedule_single_event(time()+$delay,'acecrawl_auto_title_batch'); }
 } elseif (in_array($result['status']??'',array('stopped','failed','query_failed','cursor_write_failed','lost_scan_lock','invalid_cursor','unsupported','unsupported_id'),true)) {
  if (!wp_next_scheduled('acecrawl_auto_title_batch')) { wp_schedule_single_event(time()+HOUR_IN_SECONDS,'acecrawl_auto_title_batch'); }
 }
 return $result;
}

add_action('acecrawl_auto_title_batch','acecrawl_auto_title_run_scheduled');
add_action('admin_init',static function() { if (current_user_can('manage_options')) { acecrawl_auto_title_maybe_schedule(); } });
