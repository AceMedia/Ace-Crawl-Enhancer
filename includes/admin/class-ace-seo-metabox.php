<?php
/**
 * Ace SEO Metabox Handler
 * Handles the SEO metabox display and functionality
 * 
 * @package AceCrawlEnhancer
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawlMetabox {
    
    /**
     * Initialize metabox functionality
     */
    public function __construct() {
        add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
        add_action( 'save_post', array( $this, 'save_meta_fields' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
        
        // Add taxonomy form fields
        $this->init_taxonomy_fields();
    }
    
    /**
     * Initialize taxonomy form fields for all public taxonomies
     */
    public function init_taxonomy_fields() {
        $taxonomies = get_taxonomies( array( 'public' => true ), 'names' );
        
        foreach ( $taxonomies as $taxonomy ) {
            // Add fields to "Add New" form
            add_action( $taxonomy . '_add_form_fields', array( $this, 'render_taxonomy_add_fields' ) );
            
            // Add fields to "Edit" form  
            add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_taxonomy_edit_fields' ) );
            
            // Save taxonomy fields
            add_action( 'created_' . $taxonomy, array( $this, 'save_taxonomy_fields' ) );
            add_action( 'edited_' . $taxonomy, array( $this, 'save_taxonomy_fields' ) );
        }
    }
    
    /**
     * Add meta boxes to post types
     */
    public function add_meta_boxes() {
        $post_types = get_post_types( array( 'public' => true ), 'names' );
        
        foreach ( $post_types as $post_type ) {
            if ( in_array( $post_type, array( 'attachment' ) ) ) {
                continue;
            }
            
            add_meta_box(
                'acecrawl-metabox',
                'Ace SEO',
                array( $this, 'render_metabox' ),
                $post_type,
                'normal',
                'high'
            );
            
            // Add AI Analysis sidebar metabox
            if ( AceCrawlApiHelper::is_ai_enabled() ) {
                add_meta_box(
                    'acecrawl-ai-analysis',
                    'AI Content Analysis',
                    array( $this, 'render_ai_analysis_metabox' ),
                    $post_type,
                    'side',
                    'default'
                );
            }

            // Search performance sidebar (Site Kit-gated, additive). Registered only when a
            // connected Search Console property is available; the render callback fetches the
            // data lazily over REST so nothing calls Google on the page-load render path.
            if ( class_exists( 'AceCrawlSearchConsole' ) && AceCrawlSearchConsole::is_ready() ) {
                add_meta_box(
                    'acecrawl-search-performance',
                    'Search performance',
                    array( $this, 'render_search_performance_metabox' ),
                    $post_type,
                    'side',
                    'default'
                );
            }
        }
    }
    
    /**
     * Render the metabox
     */
    public function render_metabox( $post ) {
        // Security token for the save
        wp_nonce_field( 'acecrawl_save_meta', 'acecrawl_meta_nonce' );
        
        // Include the metabox template
        include ACECRAWL_PATH . 'includes/admin/views/metabox.php';
    }
    
    /**
     * Render the AI Analysis sidebar metabox
     */
    public function render_ai_analysis_metabox( $post ) {
        // Security token for AI requests
        wp_nonce_field( 'acecrawl_ai_nonce', 'acecrawl_ai_nonce_field' );
        ?>
        <div id="ace-ai-analysis-sidebar">
            <div class="ace-ai-analysis-actions">
                <button type="button" class="button button-primary button-large" id="ace-analyze-all-content" style="width: 100%; margin-bottom: 10px;">
                    <span class="dashicons dashicons-analytics" style="margin-top: 3px;"></span>
                    Analyze Content with AI
                </button>
                <p class="description">Get comprehensive AI analysis including SEO insights, topic ideas, and content improvements.</p>
            </div>
            
            <!-- Loading State -->
            <div class="ace-analysis-loading" id="ace-analysis-loading" style="display: none;">
                <div class="ace-spinner" style="margin: 20px auto; display: block;"></div>
                <p style="text-align: center; margin: 10px 0;">Analyzing content with AI...</p>
            </div>
            
            <!-- Analysis Results -->
            <div class="ace-analysis-results" id="ace-analysis-results" style="display: none;">
                
                <!-- SEO Hat Analysis Bar -->
                <div class="ace-seo-hat-analysis" id="ace-seo-hat-analysis" style="display: none;">
                    <h4 style="margin: 15px 0 10px 0; border-bottom: 1px solid #ddd; padding-bottom: 5px;">
                        <span class="dashicons dashicons-shield-alt"></span>
                        SEO Practice Analysis
                    </h4>
                    <div class="ace-seo-hat-container">
                        <div class="ace-seo-hat-bar">
                            <div class="ace-seo-hat-indicator" id="ace-seo-hat-indicator"></div>
                        </div>
                        <div class="ace-seo-hat-labels">
                            <span class="ace-hat-label black-hat">Black Hat</span>
                            <span class="ace-hat-label gray-hat">Gray Hat</span>
                            <span class="ace-hat-label white-hat">White Hat</span>
                        </div>
                        <div class="ace-seo-hat-score" id="ace-seo-hat-score">
                            <span class="ace-hat-score-text">Analyzing...</span>
                        </div>
                    </div>
                </div>
                
                <!-- Content Analysis Section -->
                <div class="ace-analysis-section" id="ace-content-analysis-section">
                    <h4 style="margin: 15px 0 10px 0; border-bottom: 1px solid #ddd; padding-bottom: 5px;">
                        <span class="dashicons dashicons-analytics"></span>
                        Content Analysis
                    </h4>
                    <div id="ace-content-analysis-content"></div>
                </div>
                
                <!-- Topic Ideas Section -->
                <div class="ace-analysis-section" id="ace-topic-ideas-section" style="display: none;">
                    <h4 style="margin: 15px 0 10px 0; border-bottom: 1px solid #ddd; padding-bottom: 5px;">
                        <span class="dashicons dashicons-lightbulb"></span>
                        Topic Ideas
                    </h4>
                    <div id="ace-topic-ideas-content"></div>
                </div>
                
                <!-- Content Improvements Section -->
                <div class="ace-analysis-section" id="ace-content-improvements-section" style="display: none;">
                    <h4 style="margin: 15px 0 10px 0; border-bottom: 1px solid #ddd; padding-bottom: 5px;">
                        <span class="dashicons dashicons-edit"></span>
                        Improvements
                    </h4>
                    <div id="ace-content-improvements-content"></div>
                </div>
                
            </div>
            
            <!-- Error State -->
            <div class="ace-analysis-error" id="ace-analysis-error" style="display: none;">
                <div style="background: #fff2f2; border: 1px solid #f5c6cb; border-radius: 4px; padding: 10px; margin: 10px 0;">
                    <span class="dashicons dashicons-warning" style="color: #721c24;"></span>
                    <span id="ace-analysis-error-message" style="color: #721c24;">Analysis failed</span>
                </div>
            </div>
        </div>
        
        <!-- Security token for AI requests -->
        <input type="hidden" id="acecrawl_ai_nonce" value="<?php echo esc_attr( wp_create_nonce('acecrawl_ai_nonce') ); ?>">
        <?php
    }

    /**
     * Render the Search performance sidebar metabox.
     *
     * Additive, Site Kit-gated block. Shows real Search Console impressions,
     * clicks, average position and the top queries this exact page already
     * ranks for, plus a generic one-line hint. Data is fetched lazily over the
     * REST route (never on the render path) and never blocks the rest of the UI.
     */
    public function render_search_performance_metabox( $post ) {
        if ( 'publish' !== $post->post_status ) {
            echo '<p class="description">Search performance appears here once this content is published and Google has search data for it.</p>';
            return;
        }

        $permalink = get_permalink( $post );
        if ( ! $permalink ) {
            echo '<p class="description">No permalink is available for this content yet.</p>';
            return;
        }
        ?>
        <div id="ace-gsc-perf" data-url="<?php echo esc_url( $permalink ); ?>">
            <div class="ace-gsc-perf-loading">
                <span class="dashicons dashicons-update" style="animation: ace-spin 1s linear infinite;"></span>
                Loading search performance...
            </div>
        </div>
        <?php if ( current_user_can( 'manage_options' ) ) : // The inspection route is administrator only, and each check spends Google quota, so it runs when asked. ?>
        <div id="ace-gsc-index" data-url="<?php echo esc_url( $permalink ); ?>" style="margin-top:10px;">
            <button type="button" class="button button-small"><?php esc_html_e( 'Check index status', 'ace-crawl-enhancer' ); ?></button>
            <div class="ace-gsc-index-result" aria-live="polite"></div>
        </div>
        <?php endif; ?>
        <?php AceCrawlAssets::script( 'acecrawl-metabox-script-1', 'assets/js/ace-seo-metabox-script-1.js', array( 'acecrawl-admin' ) ); ?>
        <?php AceCrawlAssets::style( 'acecrawl-metabox-style-1', 'assets/css/ace-seo-metabox-style-1.css' ); ?>
        <?php
    }

    /**
     * Save meta fields
     */
    public function save_meta_fields( $post_id ) {
        // Security checks
        if ( ! isset( $_POST['acecrawl_meta_nonce'] ) ||
             ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['acecrawl_meta_nonce'] ?? '' ) ), 'acecrawl_save_meta' ) ) {
            return;
        }
        
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        
        // Get meta fields from main class
        $meta_fields = AceCrawlEnhancer::get_meta_fields();
        
        // Save each meta field using plugin-specific keys
        foreach ( $meta_fields as $group => $fields ) {
            foreach ( $fields as $field_key => $field_config ) {
                // Redirects are managed only (manage_options in the Advanced tab); never save
                // them through this generic loop, which only requires edit_post. The presence
                // marker is client-controlled, so it cannot gate this.
                if ( 'redirect_to' === $field_key ) { continue; }
                $input_name = 'yoast_wpseo_' . $field_key;
                
                if ( isset( $_POST[ $input_name ] ) ) {
                    // Only the multiselect may arrive as a list; an unexpected one must not overwrite a saved value.
                    if ( 'multiselect' !== $field_config['type'] && ! is_string( $_POST[ $input_name ] ) ) {
                        continue;
                    }

                    // Sanitise for the field type, then check fixed choices against the offered options.
                    switch ( $field_config['type'] ) {
                        case 'url':
                        case 'image':
                            $value = sanitize_option( 'acecrawl_url', wp_unslash( $_POST[ $input_name ] ) );
                            break;
                        case 'textarea':
                            $value = sanitize_option( 'acecrawl_template_lines', wp_unslash( $_POST[ $input_name ] ) );
                            break;
                        case 'checkbox':
                            $value = in_array( sanitize_key( wp_unslash( $_POST[ $input_name ] ) ), array( 'on', '1', 'true' ), true ) ? '1' : '0';
                            break;
                        case 'select':
                            $value = sanitize_text_field( wp_unslash( $_POST[ $input_name ] ) );
                            if ( ! isset( $field_config['options'][ $value ] ) ) {
                                continue 2;
                            }
                            break;
                        case 'multiselect':
                            $value = is_array( $_POST[ $input_name ] )
                                ? array_map( 'sanitize_key', wp_unslash( $_POST[ $input_name ] ) )
                                : array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_POST[ $input_name ] ) ) ) );
                            $value = implode( ',', array_intersect( array_keys( $field_config['options'] ), $value ) );
                            break;
                        default:
                            $value = sanitize_option( 'acecrawl_template', wp_unslash( $_POST[ $input_name ] ) );
                            break;
                    }
                    
                    // Save to plugin-specific meta key
                    update_post_meta( $post_id, ACECRAWL_META_PREFIX . $field_key, $value );
                } else {
                    // Handle unchecked checkboxes
                    if ( $field_config['type'] === 'checkbox' ) {
                        update_post_meta( $post_id, ACECRAWL_META_PREFIX . $field_key, '0' );
                    }
                }
            }
        }
        
        // Handle special cases
        $this->handle_special_fields( $post_id );
        if ( isset( $_POST['acecrawl_redirect_present'] ) && current_user_can( 'manage_options' ) && class_exists( 'AceCrawlRedirects' ) ) {
            // An unexpected list is refused as a whole, so it can never be read as "clear this redirect".
            $valid = true;
            foreach ( array( 'target', 'code', 'expires', 'trash', 'paused' ) as $key ) {
                if ( isset( $_POST[ 'acecrawl_redirect_' . $key ] ) && ! is_string( $_POST[ 'acecrawl_redirect_' . $key ] ) ) {
                    $valid = false;
                }
            }
            $input = $valid ? array(
                'target'  => isset( $_POST['acecrawl_redirect_target'] ) ? AceCrawlInput::pick_target( sanitize_text_field( wp_unslash( $_POST['acecrawl_redirect_target'] ) ), sanitize_option( 'acecrawl_url', wp_unslash( $_POST['acecrawl_redirect_target'] ) ) ) : '',
                'code'    => absint( wp_unslash( $_POST['acecrawl_redirect_code'] ?? 0 ) ),
                'expires' => sanitize_text_field( wp_unslash( $_POST['acecrawl_redirect_expires'] ?? '' ) ),
                'trash'   => empty( $_POST['acecrawl_redirect_trash'] ) ? 0 : 1,
                'paused'  => empty( $_POST['acecrawl_redirect_paused'] ) ? 0 : 1,
            ) : array();
            $result = $valid ? AceCrawlRedirects::save( $post_id, $input ) : new WP_Error( 'input', 'Invalid redirect form data.' );
            if ( is_wp_error( $result ) ) {
                set_transient( 'acecrawl_redirect_notice_' . get_current_user_id(), array( 'error' => true, 'text' => 'Post saved, but redirect unchanged: ' . $result->get_error_message() ), 120 );
            }
        }
    }
    
    /**
     * Handle special field cases
     */
    private function handle_special_fields( $post_id ) {
        // Handle cornerstone content
        if ( isset( $_POST['yoast_wpseo_is_cornerstone'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_meta_fields() verified the security token before calling this.
            update_post_meta( $post_id, ACECRAWL_META_PREFIX . 'is_cornerstone', '1' );
        } else {
            update_post_meta( $post_id, ACECRAWL_META_PREFIX . 'is_cornerstone', '0' );
        }
    }
    
    /**
     * Enqueue scripts and styles for metabox
     */
    public function enqueue_scripts( $hook ) {
        // Load on post edit screens and taxonomy pages
        if ( ! in_array( $hook, array( 'post.php', 'post-new.php', 'edit-tags.php', 'term.php' ) ) ) {
            return;
        }
        
        // For post screens, check post type
        if ( in_array( $hook, array( 'post.php', 'post-new.php' ) ) ) {
            global $post_type;
            $public_post_types = get_post_types( array( 'public' => true ), 'names' );
            
            if ( ! in_array( $post_type, $public_post_types ) || $post_type === 'attachment' ) {
                return;
            }
        }
        
        // For taxonomy screens, check if it's a public taxonomy
        if ( in_array( $hook, array( 'edit-tags.php', 'term.php' ) ) ) {
            $taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
            $public_taxonomies = get_taxonomies( array( 'public' => true ), 'names' );
            
            if ( ! in_array( $taxonomy, $public_taxonomies ) ) {
                return;
            }
        }
        
        // Enqueue styles
        wp_enqueue_style(
            'acecrawl-admin',
            ACECRAWL_URL . 'assets/css/admin.css',
            array(),
            ACECRAWL_VERSION
        );
        
        // Enqueue scripts
        wp_enqueue_script(
            'acecrawl-admin',
            ACECRAWL_URL . 'assets/js/admin.js',
            array( 'jquery', 'wp-api' ),
            ACECRAWL_VERSION,
            true
        );
        
        // Add inline script for template variable insertion
        wp_add_inline_script( 'acecrawl-admin', '
            jQuery(document).ready(function($) {
                // Handle clicking on template variables
                $(document).on("click", ".ace-variable-tag", function(e) {
                    e.preventDefault();
                    
                    var variable = $(this).data("variable");
                    var targetId = $(this).data("target");
                    var $target = $("#" + targetId);
                    
                    if ($target.length) {
                        var currentValue = $target.val();
                        var cursorPos = $target[0].selectionStart;
                        
                        // If cursor position is available and field is focused
                        if (typeof cursorPos !== "undefined" && $target.is(":focus")) {
                            var before = currentValue.substring(0, cursorPos);
                            var after = currentValue.substring(cursorPos);
                            
                            // Add spaces around variable if needed
                            var spaceBefore = (before.length > 0 && !before.endsWith(" ")) ? " " : "";
                            var spaceAfter = (after.length > 0 && !after.startsWith(" ")) ? " " : "";
                            
                            var newValue = before + spaceBefore + variable + spaceAfter + after;
                            $target.val(newValue);
                            
                            // Set cursor position after inserted variable
                            var newPos = cursorPos + spaceBefore.length + variable.length + spaceAfter.length;
                            $target[0].setSelectionRange(newPos, newPos);
                        } else {
                            // Insert at end with space if needed
                            var spacePrefix = (currentValue.length > 0 && !currentValue.endsWith(" ")) ? " " : "";
                            $target.val(currentValue + spacePrefix + variable);
                        }
                        
                        // Focus the field and trigger any change events
                        $target.focus().trigger("input").trigger("change");
                    }
                });
            });
        ' );
        
        // Enqueue media scripts for image selection
        wp_enqueue_media();
        
        // Localize script with data
        global $post;
        $options = get_option('acecrawl_options', []);
        $templates = $options['templates'] ?? [];
        $general = $options['general'] ?? [];
        
        // Get data for posts or taxonomy terms
        $featured_image_url = '';
        $current_id = 0;
        $current_title = '';
        $current_content = '';
        $current_type = '';
        $current_url = '';
        $is_taxonomy = false;
        
        if ( $post ) {
            // Post data
            $current_id = $post->ID;
            $current_title = $post->post_title;
            $current_content = wp_trim_words( wp_strip_all_tags( $post->post_content ), 25 );
            $current_type = $post->post_type;
            $current_url = get_permalink( $post );
            
            $featured_image_id = get_post_thumbnail_id( $post->ID );
            $featured_image_url = $featured_image_id ? wp_get_attachment_image_url( $featured_image_id, 'large' ) : '';
        } elseif ( isset( $_GET['tag_ID'] ) && isset( $_GET['taxonomy'] ) ) {
            // Taxonomy term data
            $term_id = absint( wp_unslash( $_GET['tag_ID'] ) );
            $taxonomy = sanitize_key( wp_unslash( $_GET['taxonomy'] ) );
            $term = get_term( $term_id, $taxonomy );
            
            if ( $term && ! is_wp_error( $term ) ) {
                $current_id = $term_id;
                $current_title = $term->name;
                $current_content = wp_trim_words( wp_strip_all_tags( $term->description ), 25 );
                $current_type = 'taxonomy_' . $taxonomy;
                $is_taxonomy = true;
            }
        }
        
        wp_localize_script( 'acecrawl-admin', 'acecrawlAdmin', array(
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'restUrl' => rest_url( ACECRAWL_REST_NAMESPACE . '/' ),
            'nonce' => wp_create_nonce( 'wp_rest' ),
            'performanceNonce' => wp_create_nonce( 'acecrawl_performance_test' ),
            'postId' => $current_id,
            'postUrl' => $current_url,
            'postTitle' => $current_title,
            'postContent' => $current_content,
            'postType' => $current_type,
            'featuredImage' => $featured_image_url,
            'isTaxonomy' => $is_taxonomy,
            'titleTemplate' => $post ? ($templates['title_template_' . $post->post_type] ?? '{title} {sep} {site_name}') : '{title} {sep} {site_name}',
            'metaTemplate' => $post ? ($templates['meta_template_' . $post->post_type] ?? '{excerpt}') : '{excerpt}',
            'siteName' => $general['site_name'] ?? get_bloginfo('name'),
            'separator' => $general['separator'] ?? '|',
            'strings' => array(
                'analyzing' => __( 'Analyzing...', 'ace-crawl-enhancer' ),
                'excellent' => __( 'Excellent', 'ace-crawl-enhancer' ),
                'good' => __( 'Good', 'ace-crawl-enhancer' ),
                'ok' => __( 'OK', 'ace-crawl-enhancer' ),
                'poor' => __( 'Poor', 'ace-crawl-enhancer' ),
                'bad' => __( 'Bad', 'ace-crawl-enhancer' ),
            )
        ) );
    }
    
    /**
     * Render SEO fields for taxonomy "Add New" form
     */
    public function render_taxonomy_add_fields( $taxonomy ) {
        wp_nonce_field( 'acecrawl_taxonomy_save', 'acecrawl_taxonomy_nonce' );
        ?>
        <div class="form-field ace-seo-taxonomy-fields">
            <h3><?php esc_html_e( 'SEO Settings', 'ace-crawl-enhancer' ); ?></h3>
            
            <div class="ace-seo-taxonomy-field">
                <label for="acecrawl_title"><?php esc_html_e( 'SEO Title', 'ace-crawl-enhancer' ); ?></label>
                <input type="text" name="acecrawl_title" id="acecrawl_title" value="" size="40" />
                <p class="description">
                    <?php esc_html_e( 'Custom title for this term. Leave blank to use template.', 'ace-crawl-enhancer' ); ?>
                    <br>
                    <strong><?php esc_html_e( 'Available variables (click to insert):', 'ace-crawl-enhancer' ); ?></strong>
                    <span class="ace-template-variables">
                        <code class="ace-variable-tag" data-variable="{category_name}" data-target="acecrawl_title" title="Click to insert">{category_name}</code>
                        <code class="ace-variable-tag" data-variable="{tag_name}" data-target="acecrawl_title" title="Click to insert">{tag_name}</code>
                        <code class="ace-variable-tag" data-variable="{archive_title}" data-target="acecrawl_title" title="Click to insert">{archive_title}</code>
                        <code class="ace-variable-tag" data-variable="{site_name}" data-target="acecrawl_title" title="Click to insert">{site_name}</code>
                        <code class="ace-variable-tag" data-variable="{sep}" data-target="acecrawl_title" title="Click to insert">{sep}</code>
                    </span>
                </p>
                <div class="ace-title-counter">
                    <span class="ace-counter-text">0 characters</span>
                    <div class="ace-counter-bar">
                        <div class="ace-counter-progress"></div>
                    </div>
                </div>
            </div>
            
            <div class="ace-seo-taxonomy-field">
                <label for="acecrawl_desc"><?php esc_html_e( 'Meta Description', 'ace-crawl-enhancer' ); ?></label>
                <textarea name="acecrawl_desc" id="acecrawl_desc" rows="3" cols="40"></textarea>
                <p class="description">
                    <?php esc_html_e( 'Custom meta description for this term. Leave blank to use term description.', 'ace-crawl-enhancer' ); ?>
                    <br>
                    <strong><?php esc_html_e( 'Available variables (click to insert):', 'ace-crawl-enhancer' ); ?></strong>
                    <span class="ace-template-variables">
                        <code class="ace-variable-tag" data-variable="{category_name}" data-target="acecrawl_desc" title="Click to insert">{category_name}</code>
                        <code class="ace-variable-tag" data-variable="{tag_name}" data-target="acecrawl_desc" title="Click to insert">{tag_name}</code>
                        <code class="ace-variable-tag" data-variable="{archive_title}" data-target="acecrawl_desc" title="Click to insert">{archive_title}</code>
                        <code class="ace-variable-tag" data-variable="{site_name}" data-target="acecrawl_desc" title="Click to insert">{site_name}</code>
                    </span>
                </p>
                <div class="ace-desc-counter">
                    <span class="ace-counter-text">0 characters</span>
                    <div class="ace-counter-bar">
                        <div class="ace-counter-progress"></div>
                    </div>
                </div>
            </div>
            
            <div class="ace-seo-taxonomy-field">
                <label for="acecrawl_canonical"><?php esc_html_e( 'Canonical URL', 'ace-crawl-enhancer' ); ?></label>
                <input type="url" name="acecrawl_canonical" id="acecrawl_canonical" value="" size="40" />
                <p class="description"><?php esc_html_e( 'Custom canonical URL for this term. Leave blank to use default.', 'ace-crawl-enhancer' ); ?></p>
            </div>
            
            <div class="ace-seo-taxonomy-field">
                <label for="acecrawl_focuskw"><?php esc_html_e( 'Focus Keyword', 'ace-crawl-enhancer' ); ?></label>
                <input type="text" name="acecrawl_focuskw" id="acecrawl_focuskw" value="" size="40" />
                <p class="description"><?php esc_html_e( 'Primary keyword to optimize this term for.', 'ace-crawl-enhancer' ); ?></p>
            </div>
            
            <div class="ace-seo-taxonomy-field">
                <label for="acecrawl_noindex"><?php esc_html_e( 'Search Engine Visibility', 'ace-crawl-enhancer' ); ?></label>
                <select name="acecrawl_noindex" id="acecrawl_noindex">
                    <option value="default"><?php esc_html_e( 'Default (follow site settings)', 'ace-crawl-enhancer' ); ?></option>
                    <option value="index"><?php esc_html_e( 'Index (visible in search results)', 'ace-crawl-enhancer' ); ?></option>
                    <option value="noindex"><?php esc_html_e( 'No Index (hidden from search results)', 'ace-crawl-enhancer' ); ?></option>
                </select>
                <p class="description"><?php esc_html_e( 'Control how search engines handle this term.', 'ace-crawl-enhancer' ); ?></p>
            </div>
        </div>
        <?php
    }
    
    /**
     * Render SEO fields for taxonomy "Edit" form
     */
    public function render_taxonomy_edit_fields( $term ) {
        $term_id = $term->term_id;
        $taxonomy = $term->taxonomy;
        
        // Get existing values with Yoast fallback
        $title = AceCrawlEnhancer::get_taxonomy_meta( $term_id, $taxonomy, 'title' );
        $desc = AceCrawlEnhancer::get_taxonomy_meta( $term_id, $taxonomy, 'desc' );
        $canonical = AceCrawlEnhancer::get_taxonomy_meta( $term_id, $taxonomy, 'canonical' );
        $focuskw = AceCrawlEnhancer::get_taxonomy_meta( $term_id, $taxonomy, 'focuskw' );
        $noindex = AceCrawlEnhancer::get_taxonomy_meta( $term_id, $taxonomy, 'noindex' );
        $redirect = get_term_meta( $term_id, ACECRAWL_META_PREFIX . 'redirect', true );
        
        // Check if values come from Yoast and haven't been migrated yet
        $yoast_tax_meta = get_option( 'wpseo_taxonomy_meta', [] );
        $has_yoast_data = isset( $yoast_tax_meta[$taxonomy][$term_id] );
        
        // Check if ACE data already exists (indicating migration has happened)
        $has_ace_data = false;
        if ( $has_yoast_data ) {
            // Check if migration check meta exists (more reliable than counting all meta)
            $migration_check = get_term_meta( $term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', true );
            
            // Also check if any actual ACE SEO data exists
            global $wpdb;
            $ace_meta_count = $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key LIKE %s AND meta_value != ''",
                $term_id,
                $wpdb->esc_like( ACECRAWL_META_PREFIX ) . '%'
            ));
            
            // Consider migrated if either migration check exists OR actual ACE data exists
            $has_ace_data = ( !empty( $migration_check ) || $ace_meta_count > 0 );
        }
        
        // Only show Yoast notice if Yoast data exists but ACE data doesn't (not migrated yet)
        $show_yoast_notice = $has_yoast_data && !$has_ace_data;
        
        wp_nonce_field( 'acecrawl_taxonomy_save', 'acecrawl_taxonomy_nonce' );
        ?>
        <tr class="form-field ace-seo-taxonomy-section">
            <th colspan="2">
                <h3><?php esc_html_e( 'SEO Settings', 'ace-crawl-enhancer' ); ?></h3>
                <?php if ( $show_yoast_notice ): ?>
                    <p class="description" style="color: #0073aa;">
                        <strong><?php esc_html_e( 'Yoast Data Detected:', 'ace-crawl-enhancer' ); ?></strong> 
                        <?php esc_html_e( 'Values below are inherited from Yoast SEO and will be migrated when saved.', 'ace-crawl-enhancer' ); ?>
                    </p>
                <?php endif; ?>
            </th>
        </tr>
        
        <tr class="form-field ace-seo-taxonomy-row">
            <th scope="row">
                <label for="acecrawl_title"><?php esc_html_e( 'SEO Title', 'ace-crawl-enhancer' ); ?></label>
            </th>
            <td>
                <input type="text" name="acecrawl_title" id="acecrawl_title" value="<?php echo esc_attr( $title ); ?>" class="regular-text" />
                <p class="description">
                    <?php esc_html_e( 'Custom title for this term. Leave blank to use template.', 'ace-crawl-enhancer' ); ?>
                    <br>
                    <strong><?php esc_html_e( 'Available variables (click to insert):', 'ace-crawl-enhancer' ); ?></strong>
                    <span class="ace-template-variables">
                        <code class="ace-variable-tag" data-variable="{category_name}" data-target="acecrawl_title" title="Click to insert">{category_name}</code>
                        <code class="ace-variable-tag" data-variable="{tag_name}" data-target="acecrawl_title" title="Click to insert">{tag_name}</code>
                        <code class="ace-variable-tag" data-variable="{archive_title}" data-target="acecrawl_title" title="Click to insert">{archive_title}</code>
                        <code class="ace-variable-tag" data-variable="{site_name}" data-target="acecrawl_title" title="Click to insert">{site_name}</code>
                        <code class="ace-variable-tag" data-variable="{sep}" data-target="acecrawl_title" title="Click to insert">{sep}</code>
                    </span>
                </p>
                <div class="ace-title-counter">
                    <span class="ace-counter-text"><?php echo absint( strlen( $title ) ); ?> characters</span>
                    <div class="ace-counter-bar">
                        <div class="ace-counter-progress"></div>
                    </div>
                </div>
            </td>
        </tr>
        
        <tr class="form-field ace-seo-taxonomy-row">
            <th scope="row">
                <label for="acecrawl_desc"><?php esc_html_e( 'Meta Description', 'ace-crawl-enhancer' ); ?></label>
            </th>
            <td>
                <textarea name="acecrawl_desc" id="acecrawl_desc" rows="3" class="large-text"><?php echo esc_textarea( $desc ); ?></textarea>
                <p class="description">
                    <?php esc_html_e( 'Custom meta description for this term. Leave blank to use term description.', 'ace-crawl-enhancer' ); ?>
                    <br>
                    <strong><?php esc_html_e( 'Available variables (click to insert):', 'ace-crawl-enhancer' ); ?></strong>
                    <span class="ace-template-variables">
                        <code class="ace-variable-tag" data-variable="{category_name}" data-target="acecrawl_desc" title="Click to insert">{category_name}</code>
                        <code class="ace-variable-tag" data-variable="{tag_name}" data-target="acecrawl_desc" title="Click to insert">{tag_name}</code>
                        <code class="ace-variable-tag" data-variable="{archive_title}" data-target="acecrawl_desc" title="Click to insert">{archive_title}</code>
                        <code class="ace-variable-tag" data-variable="{site_name}" data-target="acecrawl_desc" title="Click to insert">{site_name}</code>
                    </span>
                </p>
                <div class="ace-desc-counter">
                    <span class="ace-counter-text"><?php echo absint( strlen( $desc ) ); ?> characters</span>
                    <div class="ace-counter-bar">
                        <div class="ace-counter-progress"></div>
                    </div>
                </div>
            </td>
        </tr>
        
        <tr class="form-field ace-seo-taxonomy-row">
            <th scope="row">
                <label for="acecrawl_canonical"><?php esc_html_e( 'Canonical URL', 'ace-crawl-enhancer' ); ?></label>
            </th>
            <td>
                <input type="url" name="acecrawl_canonical" id="acecrawl_canonical" value="<?php echo esc_attr( $canonical ); ?>" class="regular-text" />
                <p class="description"><?php esc_html_e( 'Custom canonical URL for this term. Leave blank to use default.', 'ace-crawl-enhancer' ); ?></p>
            </td>
        </tr>
        
        <tr class="form-field ace-seo-taxonomy-row">
            <th scope="row">
                <label for="acecrawl_focuskw"><?php esc_html_e( 'Focus Keyword', 'ace-crawl-enhancer' ); ?></label>
            </th>
            <td>
                <input type="text" name="acecrawl_focuskw" id="acecrawl_focuskw" value="<?php echo esc_attr( $focuskw ); ?>" class="regular-text" />
                <p class="description"><?php esc_html_e( 'Primary keyword to optimize this term for.', 'ace-crawl-enhancer' ); ?></p>
            </td>
        </tr>
        
        <tr class="form-field ace-seo-taxonomy-row">
            <th scope="row">
                <label for="acecrawl_noindex"><?php esc_html_e( 'Search Engine Visibility', 'ace-crawl-enhancer' ); ?></label>
            </th>
            <td>
                <select name="acecrawl_noindex" id="acecrawl_noindex">
                    <option value="default" <?php selected( $noindex, 'default' ); ?>><?php esc_html_e( 'Default (follow site settings)', 'ace-crawl-enhancer' ); ?></option>
                    <option value="index" <?php selected( $noindex, 'index' ); ?>><?php esc_html_e( 'Index (visible in search results)', 'ace-crawl-enhancer' ); ?></option>
                    <option value="noindex" <?php selected( $noindex, 'noindex' ); ?>><?php esc_html_e( 'No Index (hidden from search results)', 'ace-crawl-enhancer' ); ?></option>
                </select>
                <p class="description"><?php esc_html_e( 'Control how search engines handle this term.', 'ace-crawl-enhancer' ); ?></p>
            </td>
        </tr>

        <tr class="form-field ace-seo-taxonomy-row">
            <th scope="row">
                <label for="acecrawl_redirect"><?php esc_html_e( 'Redirect Archive To', 'ace-crawl-enhancer' ); ?></label>
            </th>
            <td>
                <input type="text" name="acecrawl_redirect" id="acecrawl_redirect" value="<?php echo esc_attr( $redirect ); ?>" class="regular-text" />
                <p class="description"><?php esc_html_e( '301 this term\'s archive to another term ID in the same taxonomy, or to an absolute URL. Pagination and feeds are carried across. Posts filed under this term keep their own URLs. Leave blank for no redirect.', 'ace-crawl-enhancer' ); ?></p>
            </td>
        </tr>
        <?php AceCrawlAssets::script( 'acecrawl-metabox-script-2', 'assets/js/ace-seo-metabox-script-2.js' ); ?>
        <?php
    }
    
    /**
     * Save taxonomy SEO fields
     */
    public function save_taxonomy_fields( $term_id ) {
        // Verify the security token
        if ( ! isset( $_POST['acecrawl_taxonomy_nonce'] ) ||
             ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['acecrawl_taxonomy_nonce'] ?? '' ) ), 'acecrawl_taxonomy_save' ) ) {
            return;
        }
        
        // Check user permissions
        if ( ! current_user_can( 'edit_term', $term_id ) ) {
            return;
        }
        
        $fields = array( 'title', 'desc', 'canonical', 'focuskw', 'noindex', 'redirect' );
        $fields_saved = 0;
        
        foreach ( $fields as $field ) {
            $key = 'acecrawl_' . $field;
            
            // An unexpected list is ignored rather than clearing the saved value.
            if ( isset( $_POST[$key] ) && is_string( $_POST[$key] ) ) {
                if ( $field === 'desc' ) {
                    $value = sanitize_option( 'acecrawl_template_lines', wp_unslash( $_POST[$key] ) );
                } elseif ( $field === 'canonical' ) {
                    $value = sanitize_option( 'acecrawl_url', wp_unslash( $_POST[$key] ) );
                } elseif ( $field === 'noindex' ) {
                    $value = sanitize_key( wp_unslash( $_POST[$key] ) );
                    if ( ! in_array( $value, array( 'default', 'index', 'noindex' ), true ) ) {
                        $value = '';
                    }
                } elseif ( $field === 'redirect' ) {
                    // A term ID, a path on this site or an absolute URL; anything else is dropped.
                    $value = AceCrawlInput::pick_target( sanitize_text_field( wp_unslash( $_POST[$key] ) ), sanitize_option( 'acecrawl_url', wp_unslash( $_POST[$key] ) ) );
                    if ( is_numeric( $value ) ) {
                        $value = (string) absint( $value );
                    } elseif ( ! preg_match( '#^(/|https?://)#i', $value ) ) {
                        $value = '';
                    }
                    if ( '0' === $value ) {
                        $value = '';
                    }
                } else {
                    $value = sanitize_option( 'acecrawl_template', wp_unslash( $_POST[$key] ) );
                }
                
                if ( ! empty( $value ) ) {
                    update_term_meta( $term_id, ACECRAWL_META_PREFIX . $field, $value );
                    $fields_saved++;
                } else {
                    delete_term_meta( $term_id, ACECRAWL_META_PREFIX . $field );
                }
            }
        }
        
        // Always mark as migrated when form is saved (even if all fields are empty)
        // This prevents the Yoast notice from showing again
        update_term_meta( $term_id, ACECRAWL_META_PREFIX . 'taxonomy_migration_check', time() );
    }
}

// Initialize the metabox class
new AceCrawlMetabox();
