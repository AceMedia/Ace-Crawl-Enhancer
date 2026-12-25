<?php
/**
 * Ace SEO AI Assistant Class
 * Handles AI-powered content suggestions and generation
 * 
 * @package AceCrawlEnhancer
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawlAiAssistant {
    
    /**
     * Initialize AI assistant functionality
     */
    public function __construct() {
        add_action( 'wp_ajax_acecrawl_generate_titles', array( $this, 'ajax_generate_titles' ) );
        add_action( 'wp_ajax_acecrawl_generate_descriptions', array( $this, 'ajax_generate_descriptions' ) );
        add_action( 'wp_ajax_acecrawl_analyze_content', array( $this, 'ajax_analyze_content' ) );
        add_action( 'wp_ajax_acecrawl_suggest_topics', array( $this, 'ajax_suggest_topics' ) );
        add_action( 'wp_ajax_acecrawl_improve_content', array( $this, 'ajax_improve_content' ) );
        add_action( 'wp_ajax_acecrawl_generate_keywords', array( $this, 'ajax_generate_keywords' ) );
        
        // Social media AI handlers
        add_action( 'wp_ajax_acecrawl_generate_facebook_titles', array( $this, 'ajax_generate_facebook_titles' ) );
        add_action( 'wp_ajax_acecrawl_generate_facebook_descriptions', array( $this, 'ajax_generate_facebook_descriptions' ) );
        add_action( 'wp_ajax_acecrawl_generate_twitter_titles', array( $this, 'ajax_generate_twitter_titles' ) );
        add_action( 'wp_ajax_acecrawl_generate_twitter_descriptions', array( $this, 'ajax_generate_twitter_descriptions' ) );
        add_action( 'wp_ajax_acecrawl_generate_facebook_image', array( $this, 'ajax_generate_facebook_image' ) );
        add_action( 'wp_ajax_acecrawl_generate_twitter_image', array( $this, 'ajax_generate_twitter_image' ) );
        add_action( 'wp_ajax_acecrawl_regenerate_image', array( $this, 'ajax_regenerate_image' ) );
        add_action( 'wp_ajax_acecrawl_generate_more_images', array( $this, 'ajax_generate_more_images' ) );
        add_action( 'wp_ajax_acecrawl_save_image_to_library', array( $this, 'ajax_save_image_to_library' ) );
    }

    /**
     * Shared guard for all AI endpoints: security token, capability, and a per-user
     * rate limit so lower roles can't burn paid OpenAI/DALL·E credit.
     */
    private function guard() {
        check_ajax_referer( 'acecrawl_ai_nonce', 'nonce' );

        $capability = apply_filters( 'acecrawl_ai_capability', 'edit_posts' );
        if ( ! current_user_can( $capability ) ) {
            wp_send_json_error( 'Insufficient permissions' );
        }

        $post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
        if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( 'Insufficient permissions for this post', 403 );
        }

        // Only the checked request handler supplies post context to provider/cache helpers.
        global $post;
        $post = $post_id ? get_post( $post_id ) : null;

        // Hourly per-user cap on AI requests (0 disables the limit).
        $limit = (int) apply_filters( 'acecrawl_ai_rate_limit', 60 );
        if ( $limit > 0 && ! current_user_can( 'manage_options' ) ) {
            $key   = 'acecrawl_ai_rl_' . get_current_user_id();
            $count = (int) get_transient( $key );
            if ( $count >= $limit ) {
                wp_send_json_error( 'AI request limit reached. Try again in an hour.' );
            }
            set_transient( $key, $count + 1, HOUR_IN_SECONDS );
        }
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- every ajax_* handler below calls $this->guard() (check_ajax_referer plus a capability check) before reading any input.
    /**
     * AJAX handler for generating SEO titles
     */
    public function ajax_generate_titles() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI suggestions' );
        }
        
        // Set global post context for caching
        if ( $post_id ) {
            global $post;
            $post = get_post( $post_id );
        }
        
        // Debug logging
        $titles = AceCrawlApiHelper::generate_seo_titles( $post_content, $focus_keyword, $current_title );
        
        if ( is_wp_error( $titles ) ) {
            wp_send_json_error( $titles->get_error_message() );
        }
        
        wp_send_json_success( array( 'titles' => $titles ) );
    }
    
    /**
     * AJAX handler for generating meta descriptions
     */
    public function ajax_generate_descriptions() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI suggestions' );
        }
        
        // Set global post context for caching
        if ( $post_id ) {
            global $post;
            $post = get_post( $post_id );
        }
        
        // Debug logging
        
        $descriptions = AceCrawlApiHelper::generate_meta_descriptions( $post_content, $focus_keyword, $current_title );        if ( is_wp_error( $descriptions ) ) {
            wp_send_json_error( $descriptions->get_error_message() );
        }
        
        wp_send_json_success( array( 'descriptions' => $descriptions ) );
    }
    
    /**
     * AJAX handler for AI content analysis
     */
    public function ajax_analyze_content() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI analysis' );
        }
        
        $analysis = AceCrawlApiHelper::analyze_content_with_ai( $post_content, $focus_keyword, $current_title );
        
        if ( is_wp_error( $analysis ) ) {
            wp_send_json_error( $analysis->get_error_message() );
        }
        
        wp_send_json_success( array( 'analysis' => $analysis ) );
    }
    
    /**
     * AJAX handler for topic suggestions
     */
    public function ajax_suggest_topics() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for topic suggestions' );
        }
        
        $suggestions = AceCrawlApiHelper::generate_topic_suggestions( $post_content, $focus_keyword, $current_title );
        
        if ( is_wp_error( $suggestions ) ) {
            wp_send_json_error( $suggestions->get_error_message() );
        }
        
        wp_send_json_success( array( 'suggestions' => $suggestions ) );
    }
    
    /**
     * AJAX handler for content improvement suggestions
     */
    public function ajax_improve_content() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for improvement suggestions' );
        }
        
        $improvements = AceCrawlApiHelper::generate_content_improvements( $post_content, $focus_keyword );
        
        if ( is_wp_error( $improvements ) ) {
            wp_send_json_error( $improvements->get_error_message() );
        }
        
        wp_send_json_success( array( 'improvements' => $improvements ) );
    }
    
    /**
     * AJAX handler for generating keyword suggestions
     */
    public function ajax_generate_keywords() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for keyword suggestions' );
        }
        
        // Set global post context for caching
        if ( $post_id ) {
            global $post;
            $post = get_post( $post_id );
        }
        
        // Debug logging
        
        $keywords = AceCrawlApiHelper::generate_keyword_suggestions( $post_content, $current_title );        if ( is_wp_error( $keywords ) ) {
            wp_send_json_error( $keywords->get_error_message() );
        }
        
        wp_send_json_success( array( 'keywords' => $keywords ) );
    }
    
    /**
     * AJAX handler for generating Facebook titles
     */
    public function ajax_generate_facebook_titles() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $seo_title = sanitize_text_field( wp_unslash( $_POST['seo_title'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI suggestions' );
        }
        
        // Use SEO title as base if available, otherwise current title
        $base_title = $seo_title ?: $current_title;
        
        $titles = AceCrawlApiHelper::generate_facebook_titles( $post_content, $focus_keyword, $base_title );
        
        if ( is_wp_error( $titles ) ) {
            wp_send_json_error( $titles->get_error_message() );
        }
        
        wp_send_json_success( array( 'titles' => $titles ) );
    }
    
    /**
     * AJAX handler for generating Facebook descriptions
     */
    public function ajax_generate_facebook_descriptions() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $meta_description = sanitize_text_field( wp_unslash( $_POST['meta_description'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI suggestions' );
        }
        
        $descriptions = AceCrawlApiHelper::generate_facebook_descriptions( $post_content, $focus_keyword, $current_title, $meta_description );
        
        if ( is_wp_error( $descriptions ) ) {
            wp_send_json_error( $descriptions->get_error_message() );
        }
        
        wp_send_json_success( array( 'descriptions' => $descriptions ) );
    }
    
    /**
     * AJAX handler for generating Twitter titles
     */
    public function ajax_generate_twitter_titles() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $seo_title = sanitize_text_field( wp_unslash( $_POST['seo_title'] ?? '' ) );
        $facebook_title = sanitize_text_field( wp_unslash( $_POST['facebook_title'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI suggestions' );
        }
        
        // Use Facebook title as base if available, otherwise SEO title, otherwise current title
        $base_title = $facebook_title ?: $seo_title ?: $current_title;
        
        $titles = AceCrawlApiHelper::generate_twitter_titles( $post_content, $focus_keyword, $base_title );
        
        if ( is_wp_error( $titles ) ) {
            wp_send_json_error( $titles->get_error_message() );
        }
        
        wp_send_json_success( array( 'titles' => $titles ) );
    }
    
    /**
     * AJAX handler for generating Twitter descriptions
     */
    public function ajax_generate_twitter_descriptions() {
        $this->guard();
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $meta_description = sanitize_text_field( wp_unslash( $_POST['meta_description'] ?? '' ) );
        $facebook_description = sanitize_text_field( wp_unslash( $_POST['facebook_description'] ?? '' ) );
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI suggestions' );
        }
        
        // Use Facebook description as base if available, otherwise meta description
        $base_description = $facebook_description ?: $meta_description;
        
        $descriptions = AceCrawlApiHelper::generate_twitter_descriptions( $post_content, $focus_keyword, $current_title, $base_description );
        
        if ( is_wp_error( $descriptions ) ) {
            wp_send_json_error( $descriptions->get_error_message() );
        }
        
        wp_send_json_success( array( 'descriptions' => $descriptions ) );
    }
    
    /**
     * AJAX handler for generating Facebook image
     */
    public function ajax_generate_facebook_image() {
        $this->guard();
        
        // Check if image generation is enabled
        if ( ! AceCrawlApiHelper::is_ai_image_generation_enabled() ) {
            wp_send_json_error( 'AI image generation is not enabled' );
        }
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $facebook_title = sanitize_text_field( wp_unslash( $_POST['facebook_title'] ?? '' ) );
        $facebook_description = sanitize_text_field( wp_unslash( $_POST['facebook_description'] ?? '' ) );
        $featured_image_url = isset( $_POST['featured_image_url'] ) && is_string( $_POST['featured_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['featured_image_url'] ), array( 'http', 'https' ) ) : '';
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI image generation' );
        }
        
        $image_suggestions = AceCrawlApiHelper::generate_facebook_image( 
            $post_content, 
            $focus_keyword, 
            $facebook_title ?: $current_title,
            $facebook_description,
            $featured_image_url
        );
        
        if ( is_wp_error( $image_suggestions ) ) {
            wp_send_json_error( $image_suggestions->get_error_message() );
        }
        
        wp_send_json_success( array( 'image_suggestions' => $image_suggestions ) );
    }
    
    /**
     * AJAX handler for generating Twitter image
     */
    public function ajax_generate_twitter_image() {
        $this->guard();
        
        // Check if image generation is enabled
        if ( ! AceCrawlApiHelper::is_ai_image_generation_enabled() ) {
            wp_send_json_error( 'AI image generation is not enabled' );
        }
        
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $twitter_title = sanitize_text_field( wp_unslash( $_POST['twitter_title'] ?? '' ) );
        $twitter_description = sanitize_text_field( wp_unslash( $_POST['twitter_description'] ?? '' ) );
        $featured_image_url = isset( $_POST['featured_image_url'] ) && is_string( $_POST['featured_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['featured_image_url'] ), array( 'http', 'https' ) ) : '';
        
        if ( empty( $post_content ) ) {
            wp_send_json_error( 'Content is required for AI image generation' );
        }
        
        $image_suggestions = AceCrawlApiHelper::generate_twitter_image( 
            $post_content, 
            $focus_keyword, 
            $twitter_title ?: $current_title,
            $twitter_description,
            $featured_image_url
        );
        
        if ( is_wp_error( $image_suggestions ) ) {
            wp_send_json_error( $image_suggestions->get_error_message() );
        }
        
        wp_send_json_success( array( 'image_suggestions' => $image_suggestions ) );
    }
    
    /**
     * AJAX handler for regenerating a single image with custom prompt
     */
    public function ajax_regenerate_image() {
        $this->guard();
        
        // Check if image generation is enabled
        if ( ! AceCrawlApiHelper::is_ai_image_generation_enabled() ) {
            wp_send_json_error( 'AI image generation is not enabled' );
        }
        
        $custom_prompt = sanitize_textarea_field( wp_unslash( $_POST['prompt'] ?? '' ) );
        $platform = sanitize_key( wp_unslash( $_POST['platform'] ?? 'facebook' ) );
        if ( ! in_array( $platform, array( 'facebook', 'twitter' ), true ) ) {
            wp_send_json_error( 'Unknown image platform' );
        }
        
        if ( empty( $custom_prompt ) ) {
            wp_send_json_error( 'Image prompt is required' );
        }
        
        // Determine image size based on platform
        $size = ( $platform === 'twitter' ) ? '1024x1024' : '1792x1024';
        
        $image_url = AceCrawlApiHelper::generate_dalle_image( $custom_prompt, $size );
        
        if ( is_wp_error( $image_url ) ) {
            wp_send_json_error( $image_url->get_error_message() );
        }
        
        wp_send_json_success( array( 'image_url' => $image_url ) );
    }
    
    /**
     * AJAX handler for generating additional images
     */
    public function ajax_generate_more_images() {
        $this->guard();
        
        // Check if image generation is enabled
        if ( ! AceCrawlApiHelper::is_ai_image_generation_enabled() ) {
            wp_send_json_error( 'AI image generation is not enabled' );
        }
        
        $platform = sanitize_key( wp_unslash( $_POST['platform'] ?? 'facebook' ) );
        if ( ! in_array( $platform, array( 'facebook', 'twitter' ), true ) ) {
            wp_send_json_error( 'Unknown image platform' );
        }
        $custom_prompt = sanitize_textarea_field( wp_unslash( $_POST['custom_prompt'] ?? '' ) );
        $post_content = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
        $focus_keyword = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );
        $current_title = sanitize_text_field( wp_unslash( $_POST['current_title'] ?? '' ) );
        $featured_image_url = isset( $_POST['featured_image_url'] ) && is_string( $_POST['featured_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['featured_image_url'] ), array( 'http', 'https' ) ) : '';
        
        if ( ! empty( $custom_prompt ) ) {
            // Generate from custom prompt
            $size = ( $platform === 'twitter' ) ? '1024x1024' : '1792x1024';
            $image_url = AceCrawlApiHelper::generate_dalle_image( $custom_prompt, $size );
            
            if ( is_wp_error( $image_url ) ) {
                wp_send_json_error( $image_url->get_error_message() );
            }
            
            wp_send_json_success( array( 
                'image_suggestions' => array( array(
                    'concept' => 'Custom Generated Image',
                    'text_overlay' => 'Custom prompt',
                    'colors' => 'Varies',
                    'reason' => 'Generated from your custom prompt',
                    'image_prompt' => $custom_prompt,
                    'generated_image' => $image_url
                ) )
            ) );
        } else {
            // Generate additional AI concepts
            if ( empty( $post_content ) ) {
                wp_send_json_error( 'Content is required for AI image generation' );
            }
            
            if ( $platform === 'facebook' ) {
                $facebook_title = sanitize_text_field( wp_unslash( $_POST['facebook_title'] ?? '' ) );
                $facebook_description = sanitize_text_field( wp_unslash( $_POST['facebook_description'] ?? '' ) );
                
                $image_suggestions = AceCrawlApiHelper::generate_facebook_image( 
                    $post_content, 
                    $focus_keyword, 
                    $facebook_title ?: $current_title,
                    $facebook_description,
                    $featured_image_url
                );
            } else {
                $twitter_title = sanitize_text_field( wp_unslash( $_POST['twitter_title'] ?? '' ) );
                $twitter_description = sanitize_text_field( wp_unslash( $_POST['twitter_description'] ?? '' ) );
                
                $image_suggestions = AceCrawlApiHelper::generate_twitter_image( 
                    $post_content, 
                    $focus_keyword, 
                    $twitter_title ?: $current_title,
                    $twitter_description,
                    $featured_image_url
                );
            }
            
            if ( is_wp_error( $image_suggestions ) ) {
                wp_send_json_error( $image_suggestions->get_error_message() );
            }
            
            wp_send_json_success( array( 'image_suggestions' => $image_suggestions ) );
        }
    }
    
    /**
     * AJAX handler for saving image to media library
     */
    public function ajax_save_image_to_library() {
        check_ajax_referer( 'acecrawl_ai_nonce', 'nonce' );
        
        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( 'Insufficient permissions to upload files' );
        }
        
        $image_url = isset( $_POST['image_url'] ) && is_string( $_POST['image_url'] ) ? esc_url_raw( wp_unslash( $_POST['image_url'] ), array( 'http', 'https' ) ) : '';
        $post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
        $filename = isset( $_POST['filename'] ) && is_string( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
        
        if ( empty( $image_url ) ) {
            wp_send_json_error( 'Image URL is required' );
        }
        
        if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( 'Insufficient permissions for this post', 403 );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // download_url uses the safe HTTP API, including redirect and private-host validation.
        $temporary = download_url( $image_url, 30 );
        if ( is_wp_error( $temporary ) ) {
            wp_send_json_error( 'Failed to download image: ' . $temporary->get_error_message() );
        }
        $mime = wp_get_image_mime( $temporary );
        $extensions = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' );
        if ( ! isset( $extensions[ $mime ] ) ) {
            wp_delete_file( $temporary );
            wp_send_json_error( 'The downloaded file is not a supported image.' );
        }
        // Derive the extension from the actual image, never from a browser-supplied filename.
        $stem = $filename ? pathinfo( $filename, PATHINFO_FILENAME ) : 'ai-generated-image-' . time();
        $file = array( 'name' => sanitize_file_name( $stem . '.' . $extensions[ $mime ] ), 'tmp_name' => $temporary );
        $attach_id = media_handle_sideload( $file, $post_id, 'AI Generated Image' );
        if ( is_wp_error( $attach_id ) ) {
            wp_delete_file( $temporary );
            wp_send_json_error( 'Failed to save image: ' . $attach_id->get_error_message() );
        }

        wp_send_json_success( array( 
            'attachment_id' => $attach_id,
            'url' => wp_get_attachment_url( $attach_id )
        ) );
    }
    
    /**
     * Get AI assistance status for current user
     */
    public static function is_ai_available() {
        return class_exists( 'AceCrawlApiHelper' ) && AceCrawlApiHelper::is_ai_enabled();
    }
    
    /**
     * Render AI assistant buttons for metabox
     */
    public static function render_ai_buttons( $field_type = 'title' ) {
        if ( ! self::is_ai_available() ) {
            return '';
        }
        
        $button_configs = array(
            'title' => array(
                'action' => 'generate_titles',
                'text' => 'AI Titles',
                'icon' => 'lightbulb',
                'tooltip' => 'Generate AI-powered SEO titles'
            ),
            'description' => array(
                'action' => 'generate_descriptions',
                'text' => 'AI Descriptions',
                'icon' => 'edit',
                'tooltip' => 'Generate compelling meta descriptions'
            ),
            'keyword' => array(
                'action' => 'generate_keywords',
                'text' => 'AI Keywords',
                'icon' => 'search',
                'tooltip' => 'Suggest focus keywords using AI'
            ),
            'facebook_title' => array(
                'action' => 'generate_facebook_titles',
                'text' => 'AI Titles',
                'icon' => 'facebook',
                'tooltip' => 'Generate AI-powered Facebook titles'
            ),
            'facebook_description' => array(
                'action' => 'generate_facebook_descriptions',
                'text' => 'AI Descriptions',
                'icon' => 'facebook-alt',
                'tooltip' => 'Generate compelling Facebook descriptions'
            ),
            'twitter_title' => array(
                'action' => 'generate_twitter_titles',
                'text' => 'AI Titles',
                'icon' => 'twitter',
                'tooltip' => 'Generate AI-powered Twitter titles'
            ),
            'twitter_description' => array(
                'action' => 'generate_twitter_descriptions',
                'text' => 'AI Descriptions',
                'icon' => 'twitter-alt',
                'tooltip' => 'Generate compelling Twitter descriptions'
            ),
            'facebook_image' => array(
                'action' => 'generate_facebook_image',
                'text' => 'AI Image',
                'icon' => 'facebook-image',
                'tooltip' => 'Generate AI-powered Facebook image suggestions',
                'requires_image_generation' => true
            ),
            'twitter_image' => array(
                'action' => 'generate_twitter_image',
                'text' => 'AI Image',
                'icon' => 'twitter-image',
                'tooltip' => 'Generate AI-powered Twitter image suggestions',
                'requires_image_generation' => true
            ),
            'analysis' => array(
                'action' => 'analyze_content',
                'text' => 'AI Analysis',
                'icon' => 'analytics',
                'tooltip' => 'Get detailed AI content analysis'
            ),
            'improve' => array(
                'action' => 'improve_content',
                'text' => 'AI Improve',
                'icon' => 'upload',
                'tooltip' => 'Get AI improvement suggestions'
            ),
            'topics' => array(
                'action' => 'suggest_topics',
                'text' => 'AI Topics',
                'icon' => 'list-view',
                'tooltip' => 'Generate related topics and questions'
            )
        );
        
        if ( ! isset( $button_configs[ $field_type ] ) ) {
            return '';
        }
        
        $config = $button_configs[ $field_type ];
        
        // Check if image generation is required and enabled
        if ( isset( $config['requires_image_generation'] ) && $config['requires_image_generation'] ) {
            if ( ! AceCrawlApiHelper::is_ai_image_generation_enabled() ) {
                return '';
            }
        }
        
        return sprintf(
            '<button type="button" class="ace-ai-button" data-action="%s" title="%s">
                <span class="dashicons dashicons-%s"></span>
                <span class="ace-ai-button-text">%s</span>
                <span class="ace-ai-loading" style="display: none;">
                    <span class="ace-seo-spinner"></span>
                </span>
            </button>',
            esc_attr( $config['action'] ),
            esc_attr( $config['tooltip'] ),
            esc_attr( $config['icon'] ),
            esc_html( $config['text'] )
        );
    }
    
    /**
     * Render AI suggestions modal
     */
    public static function render_suggestions_modal() {
        if ( ! self::is_ai_available() ) {
            return;
        }
        
        ?>
        <div id="ace-ai-suggestions-modal" class="ace-modal" style="display: none;">
            <div class="ace-modal-overlay"></div>
            <div class="ace-modal-content">
                <div class="ace-modal-header">
                    <h3 id="ace-ai-modal-title">AI Suggestions</h3>
                    <button type="button" class="ace-modal-close">&times;</button>
                </div>
                <div class="ace-modal-body">
                    <div id="ace-ai-suggestions-content">
                        <div class="ace-ai-loading-state">
                            <div class="ace-seo-spinner"></div>
                            <p>Generating AI suggestions...</p>
                        </div>
                    </div>
                </div>
                <div class="ace-modal-footer">
                    <button type="button" class="button ace-modal-close">Cancel</button>
                </div>
            </div>
        </div>
        <?php
    }
}

// phpcs:enable WordPress.Security.NonceVerification.Missing

// Initialize the AI assistant
new AceCrawlAiAssistant();
