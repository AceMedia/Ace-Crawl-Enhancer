<?php
/**
 * Read-only abilities for the WordPress Abilities API (WordPress 6.9+).
 *
 * Lets tools and agents ask for the same SEO analysis the editor shows. Nothing here
 * writes, and nothing is registered on a WordPress without the Abilities API.
 *
 * @package AceCrawlEnhancer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawlAbilities {

    const CATEGORY = 'acecrawl';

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
                'description' => __( 'SEO analysis and site structure reports.', 'ace-crawl-enhancer' ),
            )
        );
    }

    public static function register_abilities() {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }

        $post_input = array(
            'type'                 => 'object',
            'properties'           => array(
                'post_id' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => __( 'ID of the post, page or other content to look at.', 'ace-crawl-enhancer' ),
                ),
            ),
            'required'             => array( 'post_id' ),
            'additionalProperties' => false,
        );
        $meta       = array(
            'annotations'  => array(
                'readonly'    => true,
                'destructive' => false,
                'idempotent'  => true,
            ),
            'show_in_rest' => true,
            'mcp'          => array( 'public' => true ),
        );

        wp_register_ability(
            'acecrawl/analyse-post',
            array(
                'label'               => __( 'Analyse the SEO of a post', 'ace-crawl-enhancer' ),
                'description'         => __( 'Returns the SEO score, the readability score and the recommendations the editor shows for one post.', 'ace-crawl-enhancer' ),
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
                'execute_callback'    => array( __CLASS__, 'analyse_post' ),
                'permission_callback' => array( __CLASS__, 'can_edit_post' ),
                'meta'                => $meta,
            )
        );

        wp_register_ability(
            'acecrawl/image-alt-coverage',
            array(
                'label'               => __( 'Check image alt text in a post', 'ace-crawl-enhancer' ),
                'description'         => __( 'Counts the images in a post and lists those with no alt attribute, with any alt text saved in the media library. An empty alt marks a decorative image and passes.', 'ace-crawl-enhancer' ),
                'category'            => self::CATEGORY,
                'input_schema'        => $post_input,
                'output_schema'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'total'   => array( 'type' => 'integer' ),
                        'missing' => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'src'           => array( 'type' => 'string' ),
                                    'attachment_id' => array( 'type' => 'integer' ),
                                    'library_alt'   => array( 'type' => 'string' ),
                                ),
                            ),
                        ),
                    ),
                ),
                'execute_callback'    => array( __CLASS__, 'image_alt_coverage' ),
                'permission_callback' => array( __CLASS__, 'can_edit_post' ),
                'meta'                => $meta,
            )
        );

        wp_register_ability(
            'acecrawl/orphan-report',
            array(
                'label'               => __( 'Get the orphan page report', 'ace-crawl-enhancer' ),
                'description'         => __( 'Returns the latest report of published content that nothing on the site links to. Reports whether one has been built yet.', 'ace-crawl-enhancer' ),
                'category'            => self::CATEGORY,
                'output_schema'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'available' => array( 'type' => 'boolean' ),
                        'report'    => array( 'type' => 'object' ),
                    ),
                ),
                'execute_callback'    => array( __CLASS__, 'orphan_report' ),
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

    public static function analyse_post( $input ) {
        $analysis = AceCrawlEnhancer::get_instance()->analyse_post( absint( $input['post_id'] ?? 0 ) );
        return null === $analysis ? self::not_found() : $analysis;
    }

    public static function image_alt_coverage( $input ) {
        $post = get_post( absint( $input['post_id'] ?? 0 ) );
        return $post ? self::scan_images( (string) $post->post_content ) : self::not_found();
    }

    /**
     * Count the images in some markup and list those with no alt attribute at all.
     *
     * Read with core's HTML tag processor, so attribute text such as title="alt=x" and
     * unusual quoting cannot be mistaken for an alt attribute.
     *
     * @param string $html Post content.
     * @return array{total:int,missing:array<int,array{src:string,attachment_id:int,library_alt:string}>}
     */
    public static function scan_images( $html ) {
        $total     = 0;
        $missing   = array();
        $processor = new WP_HTML_Tag_Processor( (string) $html );

        while ( $processor->next_tag( 'img' ) ) {
            ++$total;
            if ( null !== $processor->get_attribute( 'alt' ) ) {
                continue;
            }
            $id        = preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $processor->get_attribute( 'class' ), $found ) ? (int) $found[1] : 0;
            $src       = $processor->get_attribute( 'src' );
            $missing[] = array(
                'src'           => is_string( $src ) ? esc_url_raw( $src ) : '',
                'attachment_id' => $id,
                'library_alt'   => $id ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : '',
            );
        }

        return array(
            'total'   => $total,
            'missing' => $missing,
        );
    }

    public static function orphan_report( $input = null ) {
        if ( ! class_exists( 'AceCrawlOrphanReport' ) ) {
            require_once ACECRAWL_PATH . 'includes/admin/class-ace-seo-orphan-report.php';
        }
        $report = AceCrawlOrphanReport::get_report();
        return $report ? array( 'available' => true, 'report' => $report ) : array( 'available' => false );
    }

    private static function not_found() {
        return new WP_Error( 'acecrawl_post_not_found', __( 'That post does not exist.', 'ace-crawl-enhancer' ), array( 'status' => 404 ) );
    }
}
