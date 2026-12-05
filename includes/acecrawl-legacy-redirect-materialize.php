<?php
/** Preserve redirect ownership before normal WordPress metadata writes. */
defined('ABSPATH') || exit;
final class AceCrawlLegacyRedirectMaterialize {
 public static function register() {
  foreach (array('add','update','delete') as $op) add_filter($op.'_post_metadata',array(__CLASS__,'before'),999,5);
  add_filter('get_post_metadata',array('AceCrawlLegacyRedirectAuto','read'),999,4);
  foreach (array('added','updated','deleted') as $op) add_action($op.'_post_meta',array('AceCrawlLegacyRedirectAuto','clear_read_cache'),999,4);
  add_action('switch_blog',array('AceCrawlLegacyRedirectAuto','clear_read_cache'),999,0);
 }
 public static function before($check,$id,$key,$value,$extra) {
  if ($check!==null || !in_array($key,array('_acecrawl_redirect_to','_acecrawl_redirect_settings'),true)) return $check;
  global $wpdb;
  if (current_filter()==='delete_post_metadata' && $extra) {
   $legacy=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s) LIMIT 1",'_ace_seo_redirect_to','_ace_seo_redirect_settings'));
   if ($wpdb->last_error) return false;
   if ($legacy===null) return null;
   add_option('acecrawl_auto_redirect_bulk_delete_blocked_v1','1','',false);
   return false;
  }
  $old=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s) LIMIT 1",$id,'_ace_seo_redirect_to','_ace_seo_redirect_settings'));
  if ($wpdb->last_error) return false;
  if ($old===null) return null;
  AceCrawlLegacyRedirectAuto::clear_read_cache();
  $result=AceCrawlLegacyRedirectAuto::copy($id,true);
  return in_array($result,array('seen','copied','owned_current'),true) ? null : false;
 }
}
