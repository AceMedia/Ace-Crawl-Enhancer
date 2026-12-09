<?php
/**
 * Abilities API registration, so AI agents and the MCP adapter can read SEO data.
 *
 * Needs WordPress 6.9+ (wp_register_ability). On older versions nothing is registered.
 *
 * @package AceCrawlEnhancer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawlAbilities {

    const CATEGORY = 'ace-crawl';

    public static function init() {
        add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
    }

    public static function register_category() {
        if ( ! function_exists( 'wp_register_ability_category' ) ) {
            return;
        }

        wp_register_ability_category(
            self::CATEGORY,
            array(
                'label'       => __( 'Ace Crawl Enhancer', 'ace-crawl-enhancer' ),
                'description' => __( 'SEO analysis and crawl data.', 'ace-crawl-enhancer' ),
            )
        );
    }

    public static function register_abilities() {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }

        $post_input = array(
            'type'       => 'object',
            'properties' => array(
                'post_id' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => __( 'Post to inspect.', 'ace-crawl-enhancer' ),
                ),
            ),
            'required'   => array( 'post_id' ),
        );

        // "public" is the WP 7.1 flag; before 7.1 REST needs show_in_rest, and older MCP adapters read mcp.public.
        $meta = array(
            'annotations'  => array( 'readonly' => true ),
            'public'       => true,
            'show_in_rest' => true,
            'mcp'          => array( 'public' => true, 'type' => 'tool' ),
        );

        wp_register_ability(
            'ace-crawl/analyze-content',
            array(
                'label'               => __( 'Analyze post SEO', 'ace-crawl-enhancer' ),
                'description'         => __( 'Returns the SEO score, readability score and recommendations for a post.', 'ace-crawl-enhancer' ),
                'category'            => self::CATEGORY,
                'input_schema'        => $post_input,
                'output_schema'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'seo_score'         => array( 'type' => 'number' ),
                        'readability_score' => array( 'type' => 'number' ),
                        'recommendations'   => array( 'type' => 'array' ),
                    ),
                ),
                'execute_callback'    => array( __CLASS__, 'analyze_content' ),
                'permission_callback' => array( __CLASS__, 'can_edit_post' ),
                'meta'                => $meta,
            )
        );

        wp_register_ability(
            'ace-crawl/check-image-alt-coverage',
            array(
                'label'               => __( 'Check image alt coverage', 'ace-crawl-enhancer' ),
                'description'         => __( 'Lists images in a post that have no alt attribute, with the attachment alt text when one is stored.', 'ace-crawl-enhancer' ),
                'category'            => self::CATEGORY,
                'input_schema'        => $post_input,
                'output_schema'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'total'   => array( 'type' => 'integer' ),
                        'missing' => array( 'type' => 'array' ),
                    ),
                ),
                'execute_callback'    => array( __CLASS__, 'image_alt_coverage' ),
                'permission_callback' => array( __CLASS__, 'can_edit_post' ),
                'meta'                => $meta,
            )
        );

        wp_register_ability(
            'ace-crawl/get-crawl-summary',
            array(
                'label'               => __( 'Get crawl summary', 'ace-crawl-enhancer' ),
                'description'         => __( 'Returns the latest site-wide orphan page report, if one has been built.', 'ace-crawl-enhancer' ),
                'category'            => self::CATEGORY,
                'output_schema'       => array( 'type' => 'object' ),
                'execute_callback'    => array( __CLASS__, 'crawl_summary' ),
                'permission_callback' => array( __CLASS__, 'can_manage' ),
                'meta'                => $meta,
            )
        );
    }

    public static function can_edit_post( $input = null ) {
        $post_id = is_array( $input ) ? absint( $input['post_id'] ?? 0 ) : 0;

        return $post_id > 0 && current_user_can( 'edit_post', $post_id );
    }

    public static function can_manage( $input = null ) {
        return current_user_can( 'manage_options' );
    }

    public static function analyze_content( $input ) {
        $analysis = AceCrawlEnhancer::get_instance()->analyze_post( absint( $input['post_id'] ) );

        return $analysis ? $analysis : new WP_Error( 'ace_crawl_invalid_post', __( 'Post not found.', 'ace-crawl-enhancer' ) );
    }

    public static function image_alt_coverage( $input ) {
        $post = get_post( absint( $input['post_id'] ) );
        if ( ! $post ) {
            return new WP_Error( 'ace_crawl_invalid_post', __( 'Post not found.', 'ace-crawl-enhancer' ) );
        }

        return self::scan_images( (string) $post->post_content );
    }

    /**
     * Find <img> tags with no alt attribute. An empty alt="" is a deliberate "decorative" mark, so it passes.
     *
     * @param string $html Post content.
     * @return array{total:int,missing:array}
     */
    public static function scan_images( $html ) {
        $total   = preg_match_all( '/<img\b[^>]*>/i', $html, $tags );
        $missing = array();

        foreach ( $tags[0] as $tag ) {
            // Blank out quoted values first so text like title="x alt=y" is not read as an attribute.
            $bare = preg_replace( '/"[^"]*"|\'[^\']*\'/', '""', $tag );
            if ( preg_match( '/\salt(\s*=|[\s\/>])/i', $bare ) ) {
                continue;
            }

            $src = preg_match( '/\ssrc\s*=\s*["\']([^"\']*)["\']/i', $tag, $m ) ? esc_url_raw( $m[1] ) : '';
            $id  = preg_match( '/wp-image-(\d+)/', $tag, $m ) ? (int) $m[1] : 0;
            $alt = $id ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : '';

            $missing[] = array(
                'src'           => $src,
                'attachment_id' => $id,
                'stored_alt'    => $alt,
            );
        }

        return array( 'total' => (int) $total, 'missing' => $missing );
    }

    public static function crawl_summary( $input = null ) {
        if ( ! class_exists( 'AceCrawlOrphanReport' ) ) {
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-orphan-report.php';
        }

        $report = AceCrawlOrphanReport::get_report();

        return $report ? $report : array( 'available' => false );
    }
}
