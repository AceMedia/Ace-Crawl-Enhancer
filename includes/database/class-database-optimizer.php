<?php
/**
 * Database Optimizer Class
 * Handles database indexing and optimization for better SEO plugin performance
 */

if (!defined('ABSPATH')) {
    exit;
}

class AceCrawl_Database_Optimizer {
    
    /**
     * Initialize database optimizer
     */
    public function __construct() {
        // Hook into plugin activation
        register_activation_hook(ACECRAWL_FILE, array($this, 'create_indexes'));
        
        // Add admin actions for manual optimization
        add_action('wp_ajax_acecrawl_optimize_database', array($this, 'ajax_optimize_database'));
        add_action('wp_ajax_acecrawl_get_optimization_progress', array($this, 'ajax_get_optimization_progress'));
    }
    
    /**
     * Create database indexes for better performance
     */
    public function create_indexes() {
        // Mark optimization as pending for activation scenario
        update_option('acecrawl_db_optimization_pending', true, false);
        
        // Use the progress-enabled version
        $results = $this->create_indexes_with_progress();
        
        // Log results
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            error_log('ACE SEO: Database indexes created - ' . print_r($results, true)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, WordPress.PHP.DevelopmentFunctions.error_log_print_r -- diagnostic output, written only when WP_DEBUG_LOG is on.
        }
        
        return $results;
    }
    
    /**
     * Get list of required indexes for SEO optimization
     */
    private function get_required_indexes() {
        global $wpdb;
        
        return array(
            $wpdb->postmeta => array(
                ACECRAWL_TABLE_PREFIX . 'meta_key_value' => array(
                    'columns' => array('meta_key', 'meta_value'),
                    'type' => 'INDEX',
                    'prefix_length' => array('meta_key' => null, 'meta_value' => 50)
                ),
                ACECRAWL_TABLE_PREFIX . 'post_meta_key' => array(
                    'columns' => array('post_id', 'meta_key'),
                    'type' => 'INDEX'
                ),
                'acecrawl_yoast_meta' => array(
                    'columns' => array('meta_key', 'post_id'),
                    'type' => 'INDEX'
                )
            ),
            $wpdb->posts => array(
                ACECRAWL_TABLE_PREFIX . 'post_status_type_modified' => array(
                    'columns' => array('post_status', 'post_type', 'post_modified'),
                    'type' => 'INDEX'
                ),
                ACECRAWL_TABLE_PREFIX . 'post_type_status' => array(
                    'columns' => array('post_type', 'post_status'),
                    'type' => 'INDEX'
                )
            )
        );
    }
    
    /**
     * Create a single index
     */
    private function create_index($table, $index_name, $index_data) {
        global $wpdb;
        
        try {
            // Check if index already exists
            $existing_indexes = $wpdb->get_results("SHOW INDEX FROM `{$table}`", ARRAY_A);
            foreach ($existing_indexes as $existing_index) {
                if ($existing_index['Key_name'] === $index_name) {
                    return array('status' => 'exists', 'message' => "Index {$index_name} already exists");
                }
            }
            
            // Build CREATE INDEX statement
            $columns = array();
            foreach ($index_data['columns'] as $col) {
                if (isset($index_data['prefix_length']) && isset($index_data['prefix_length'][$col])) {
                    $prefix = $index_data['prefix_length'][$col];
                    $columns[] = "`{$col}`" . ($prefix ? "({$prefix})" : '');
                } else {
                    $columns[] = "`{$col}`";
                }
            }
            $columns_str = implode(', ', $columns);
            
            $sql = "CREATE {$index_data['type']} `{$index_name}` ON `{$table}` ({$columns_str})";
            
            // Execute the query
            $result = $wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- index DDL cannot use placeholders; identifiers come from a fixed internal list.
            
            if ($result !== false) {
                return array('status' => 'created', 'message' => "Index {$index_name} created successfully");
            } else {
                return array('status' => 'error', 'message' => "Failed to create index {$index_name}: " . $wpdb->last_error);
            }
            
        } catch (Exception $e) {
            return array('status' => 'error', 'message' => "Exception creating index {$index_name}: " . $e->getMessage());
        }
    }
    
    /**
     * AJAX handler for manual database optimization
     */
    public function ajax_optimize_database() {
        // Verify nonce and permissions - accept both dashboard and tools nonces
        $nonce_valid = wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'acecrawl_optimize_db') ||
                      wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'acecrawl_dashboard_nonce');
        
        if (!$nonce_valid || !current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        // Set progress tracking
        $this->set_optimization_progress(0, 'Starting database optimization...');
        
        $results = $this->create_indexes_with_progress();
        
        wp_send_json_success($results);
    }
    
    /**
     * Get optimization progress
     */
    public function ajax_get_optimization_progress() {
        // Verify nonce and permissions
        if (!wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'acecrawl_dashboard_nonce') || !current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $progress = get_option('acecrawl_optimization_progress', array(
            'percent' => 0,
            'message' => 'Not started',
            'completed' => false,
            'error' => false
        ));
        
        wp_send_json_success($progress);
    }
    
    /**
     * Set optimization progress
     */
    private function set_optimization_progress($percent, $message, $completed = false, $error = false) {
        $progress = array(
            'percent' => min(100, max(0, $percent)),
            'message' => $message,
            'completed' => $completed,
            'error' => $error,
            'timestamp' => current_time('timestamp')
        );
        
        update_option('acecrawl_optimization_progress', $progress, false);
    }
    
    /**
     * Create database indexes with progress tracking
     */
    public function create_indexes_with_progress() {
        global $wpdb;
        
        $indexes = $this->get_required_indexes();
        $results = array();
        $total_indexes = 0;
        $completed_indexes = 0;
        
        // Count total indexes
        foreach ($indexes as $table => $table_indexes) {
            $total_indexes += count($table_indexes);
        }
        
        $this->set_optimization_progress(10, 'Analyzing database structure...');
        
        foreach ($indexes as $table => $table_indexes) {
            foreach ($table_indexes as $index_name => $index_data) {
                $progress = 10 + (($completed_indexes / $total_indexes) * 80); // 10-90%
                $this->set_optimization_progress(
                    $progress, 
                    "Creating index '{$index_name}' on {$table} table..."
                );
                
                $result = $this->create_index($table, $index_name, $index_data);
                $results[$table][$index_name] = $result;
                
                $completed_indexes++;
                
                // Small delay to allow progress to be visible
                usleep(500000); // 0.5 seconds
            }
        }
        
        // Mark as completed
        $this->set_optimization_progress(100, 'Database optimization completed successfully!', true);
        
        // Update completion timestamp
        update_option('acecrawl_db_optimized', current_time('mysql'), false);
        delete_option('acecrawl_db_optimization_pending');
        
        // Log results
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            error_log('ACE SEO: Database indexes created with progress - ' . print_r($results, true)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, WordPress.PHP.DevelopmentFunctions.error_log_print_r -- diagnostic output, written only when WP_DEBUG_LOG is on.
        }
        
        return $results;
    }
    
    /**
     * Check database performance and suggest optimizations
     */
    public function analyze_performance() {
        global $wpdb;
        
        $analysis = array();
        
        // Check postmeta table size
        $postmeta_count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta}");
        $analysis['postmeta_records'] = $postmeta_count;
        
        // Check for SEO meta records
        $seo_meta_count = $wpdb->get_var("
            SELECT COUNT(*) FROM {$wpdb->postmeta} 
            WHERE meta_key LIKE '_yoast_wpseo_%'
        ");
        $analysis['seo_meta_records'] = $seo_meta_count;
        
        // Check existing indexes
        $indexes = $wpdb->get_results("SHOW INDEX FROM {$wpdb->postmeta}", ARRAY_A);
        $analysis['existing_indexes'] = array_column($indexes, 'Key_name');
        
        // Performance recommendations
        $analysis['recommendations'] = array();
        
        if ($postmeta_count > 10000 && !in_array(ACECRAWL_TABLE_PREFIX . 'meta_key_value', $analysis['existing_indexes'])) {
            $analysis['recommendations'][] = 'Add meta_key + meta_value index for better SEO queries';
        }
        
        if ($seo_meta_count > 1000 && !in_array('acecrawl_yoast_meta', $analysis['existing_indexes'])) {
            $analysis['recommendations'][] = 'Add specialized Yoast SEO meta index';
        }
        
        return $analysis;
    }
    
    /**
     * Remove indexes (for uninstall)
     */
    public function remove_indexes() {
        global $wpdb;
        
        $indexes = $this->get_required_indexes();
        $results = array();
        
        foreach ($indexes as $table => $table_indexes) {
            foreach ($table_indexes as $index_name => $index_data) {
                try {
                    $sql = "DROP INDEX `{$index_name}` ON `{$table}`";
                    $result = $wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- index DDL cannot use placeholders; identifiers come from a fixed internal list.
                    $results[$table][$index_name] = $result !== false ? 'removed' : 'error';
                } catch (Exception $e) {
                    $results[$table][$index_name] = 'not_found';
                }
            }
        }
        
        return $results;
    }
}

// Initialize the database optimizer
new AceCrawl_Database_Optimizer();
