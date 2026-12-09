<?php
/** Run: php tests/core-breadcrumbs-test.php. The core Breadcrumbs block is handed our trail. No WordPress is loaded. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['hooks'] = $GLOBALS['answers'] = $GLOBALS['vars'] = array();
$GLOBALS['admin'] = false;
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function apply_filters( $hook, $value ) { return array_key_exists( $hook, $GLOBALS['answers'] ) ? $GLOBALS['answers'][ $hook ] : $value; }
function is_admin() { return $GLOBALS['admin']; }
function in_the_loop() { return false; }
function is_front_page() { return true; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function esc_html__( $text ) { return $text; }
function esc_url_raw( $url ) { return $url; }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_url( $url ) { return $url; }
function get_bloginfo( $show = '' ) { return 'Example'; }
function get_option( $name, $default = false ) { return $default; }
function get_query_var( $name ) { return $GLOBALS['vars'][ $name ] ?? 0; }
function wp_specialchars_decode( $text, $quotes = ENT_NOQUOTES ) { return htmlspecialchars_decode( $text, $quotes ); }
require dirname( __DIR__ ) . '/includes/frontend/class-ace-seo-breadcrumbs.php';

$passed = 0;
function crumb_check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } ++$GLOBALS['passed']; }
function crumb_render( $attrs = array(), $core = null ) {
	AceCrawl_Breadcrumbs::note_core_block( array( 'postId' => 5 ), array( 'blockName' => 'core/breadcrumbs', 'attrs' => $attrs ) );
	return AceCrawl_Breadcrumbs::core_block_items( null === $core ? $GLOBALS['core'] : $core );
}
$GLOBALS['core'] = array( array( 'label' => 'Home', 'url' => 'https://example.test/' ), array( 'label' => 'Uncategorised', 'url' => 'https://example.test/u/' ), array( 'label' => 'Core title' ) );
$GLOBALS['answers']['acecrawl_breadcrumb_items'] = array(
	array( 'label' => 'Home', 'url' => 'https://example.test/', 'is_current' => false ),
	array( 'label' => 'Film &amp; TV', 'url' => 'https://example.test/film/', 'is_current' => false ),
	array( 'label' => 'Tom &#039;n&#039; Jerry', 'url' => 'https://example.test/film/tj/', 'is_current' => true ),
);

AceCrawl_Breadcrumbs::init();
crumb_check( isset( $GLOBALS['hooks']['block_core_breadcrumbs_items'], $GLOBALS['hooks']['render_block_context'] ), 'Both core hooks are registered.' );
crumb_check( $GLOBALS['core'] === AceCrawl_Breadcrumbs::core_block_items( $GLOBALS['core'] ), "Without a noted core block, core's items pass through." );

$trail = crumb_render();
crumb_check( 3 === count( $trail ) && 'Film & TV' === $trail[1]['label'] && "Tom 'n' Jerry" === $trail[2]['label'], 'Our trail replaces the core one, with labels unescaped for core to escape once.' );
crumb_check( 'https://example.test/film/' === $trail[1]['url'] && ! isset( $trail[2]['url'] ), 'Linked items carry a url and the current item does not.' );
crumb_check( $GLOBALS['core'] === AceCrawl_Breadcrumbs::core_block_items( $GLOBALS['core'] ), 'The noted block is used for one render only.' );

$trail = crumb_render( array( 'showHomeItem' => false ) );
crumb_check( 2 === count( $trail ) && 'Film & TV' === $trail[0]['label'], 'The block can hide the home item.' );
$trail = crumb_render( array( 'showCurrentItem' => false ) );
crumb_check( 2 === count( $trail ) && 'Film & TV' === $trail[1]['label'], 'The block can hide the current item.' );

$GLOBALS['vars']['page'] = 2;
$trail = crumb_render( array(), array_merge( $GLOBALS['core'], array( array( 'label' => 'Page 2' ) ) ) );
crumb_check( 4 === count( $trail ) && 'Page 2' === $trail[3]['label'] && 'https://example.test/film/tj/' === $trail[2]['url'], "A paginated view keeps core's page item and links the title." );
$GLOBALS['vars'] = array();

$GLOBALS['answers']['acecrawl_core_breadcrumbs_block'] = false;
crumb_check( $GLOBALS['core'] === crumb_render(), "A site can keep core's own trail." );
unset( $GLOBALS['answers']['acecrawl_core_breadcrumbs_block'] );

$GLOBALS['admin'] = true;
crumb_check( $GLOBALS['core'] === crumb_render(), "The editor keeps core's own trail." );
$GLOBALS['admin'] = false;

$GLOBALS['answers']['acecrawl_breadcrumb_items'] = array();
crumb_check( $GLOBALS['core'] === crumb_render(), "With no trail of ours, core's items stay." );

echo "core-breadcrumbs-test: {$passed} checks passed\n";
