<?php
if (!defined('WP_CLI') || !WP_CLI || getenv('ACECRAWL_DISPOSABLE_TEST') !== '1' || wp_get_environment_type() !== 'local' || get_option('acecrawl_disposable_fixture') !== 'YES') { throw new RuntimeException('Explicit disposable local test setup required'); }
global $wpdb; $posts = array(); $terms = array(); $had_option = get_option('wpseo_taxonomy_meta', null);
try {
  $unique = wp_generate_uuid4();
  $id = wp_insert_post(array('post_title'=>'Disposable read only post ' . $unique,'post_status'=>'publish','post_content'=>'Read only fixture'));
  if (!$id || is_wp_error($id)) { throw new RuntimeException('Cannot create post'); }
  $posts[] = $id;
  add_post_meta($id, '_yoast_wpseo_title', 'Yoast only read title');
  add_post_meta($id, '_yoast_wpseo_metadesc', 'Yoast only read description');
  add_post_meta($id, '_yoast_wpseo_focuskw', 'yoast read keyword');

  $term = wp_insert_term('Disposable read only category ' . $unique, 'category');
  if (is_wp_error($term)) { throw new RuntimeException('Cannot create term'); }
  $terms[] = $term['term_id'];
  update_option('wpseo_taxonomy_meta', array('category' => array($term['term_id'] => array('wpseo_title' => 'Yoast only term title', 'wpseo_desc' => 'Yoast only term description'))));

  $post_rows = function () use ($wpdb, $id) { return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $id, $wpdb->esc_like('_acecrawl_') . '%')); };
  $term_rows = function () use ($wpdb, $term) { return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key LIKE %s", $term['term_id'], $wpdb->esc_like('_acecrawl_') . '%')); };
  $post_before = $post_rows(); $term_before = $term_rows();

  if (AceCrawlEnhancer::get_meta_value($id, 'title') !== 'Yoast only read title') { throw new RuntimeException('Read did not return the Yoast title'); }
  if (AceCrawlEnhancer::get_meta_value($id, 'metadesc') !== 'Yoast only read description') { throw new RuntimeException('Read did not return the Yoast description'); }
  if (AceCrawlEnhancer::get_meta_value($id, 'focuskw') !== 'yoast read keyword') { throw new RuntimeException('Read did not return the Yoast focus keyword'); }
  if (AceCrawlEnhancer::get_taxonomy_meta($term['term_id'], 'category', 'desc') !== 'Yoast only term description') { throw new RuntimeException('Term read did not return the Yoast description'); }
  if (AceCrawlEnhancer::get_taxonomy_meta($term['term_id'], 'category', 'title') !== 'Yoast only term title') { throw new RuntimeException('Term read did not return the Yoast title'); }

  if ($post_rows() !== $post_before) { throw new RuntimeException('A front-end style post read wrote meta'); }
  if ($term_rows() !== $term_before) { throw new RuntimeException('A front-end style term read wrote meta'); }

  $migrated = AceCrawlEnhancer::migrate_yoast_data($id);
  if ($migrated < 3 || get_post_meta($id, ACECRAWL_META_PREFIX . 'title', true) !== 'Yoast only read title' || get_post_meta($id, ACECRAWL_META_PREFIX . 'focuskw', true) !== 'yoast read keyword') { throw new RuntimeException('Explicit post migration no longer copies the values'); }
  if (AceCrawlEnhancer::migrate_yoast_taxonomy_data($term['term_id'], 'category') < 2 || get_term_meta($term['term_id'], ACECRAWL_META_PREFIX . 'desc', true) !== 'Yoast only term description') { throw new RuntimeException('Explicit term migration no longer copies the values'); }

  $out = WP_CLI::runcommand('ace-crawl migrate-yoast --dry-run', array('return' => 'stdout'));
  $out = is_object($out) ? $out->stdout : (string) $out;
  if (false === strpos($out, 'Would migrate')) { throw new RuntimeException('The migrate-yoast command did not answer'); }

  echo "PASS front-end reads return Yoast values without writing, and explicit migration still copies them\n";
} finally {
  foreach ($posts as $post_id) { wp_delete_post($post_id, true); }
  foreach ($terms as $term_id) { wp_delete_term($term_id, 'category'); }
  if (null === $had_option) { delete_option('wpseo_taxonomy_meta'); } else { update_option('wpseo_taxonomy_meta', $had_option); }
}
