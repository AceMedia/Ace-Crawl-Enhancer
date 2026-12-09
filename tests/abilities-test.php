<?php
if ( PHP_SAPI !== 'cli' ) {
    exit;
}
define( 'ABSPATH', __DIR__ . '/' );
function add_action( ...$args ) { $GLOBALS['hooks'][] = $args[0]; }
function __( $text ) { return $text; }
function esc_url_raw( $url ) { return $url; }
function absint( $v ) { return abs( (int) $v ); }
function get_post_meta( $id, $key, $single ) { return 7 === $id ? 'A cat' : ''; }
function current_user_can( $cap, $id = 0 ) { return 'edit_post' === $cap && 5 === $id; }
// The scan reads markup with core's tag processor. This stands in for it, with the same answers:
// null for an attribute that is absent, a value (or true) for one that is present.
class WP_HTML_Tag_Processor {
    private $tags = array(); private $at = -1;
    public function __construct( $html ) { preg_match_all( '/<img\b[^>]*>/i', $html, $found ); $this->tags = $found[0]; }
    public function next_tag( $tag ) { return ++$this->at < count( $this->tags ); }
    public function get_attribute( $name ) {
        $tag  = $this->tags[ $this->at ];
        $bare = preg_replace( '/"[^"]*"|\'[^\']*\'/', '""', $tag );
        if ( ! preg_match( '/\s' . $name . '(\s*=|[\s\/>])/i', $bare ) ) { return null; }
        return preg_match( '/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ? (string) end( $m ) : true;
    }
}
require_once dirname( __DIR__ ) . '/includes/class-ace-seo-abilities.php';
$checks = 0;
function check( $ok, $message ) {
    global $checks;
    ++$checks;
    if ( ! $ok ) {
        throw new RuntimeException( $message );
    }
}

AceCrawlAbilities::init();
check( array( 'wp_abilities_api_init', 'wp_abilities_api_categories_init' ) === array_reverse( $GLOBALS['hooks'] ), 'Both Abilities hooks are added' );
AceCrawlAbilities::register_abilities();
AceCrawlAbilities::register_category();
check( true, 'Registering on WordPress without the Abilities API does nothing' );

$r = AceCrawlAbilities::scan_images( '<img src="a.jpg"><img src="b.jpg" alt=""><IMG class="wp-image-7" src="c.jpg"><img alt="x" src="d.jpg">' );
check( 4 === $r['total'], 'All four images are counted' );
check( 2 === count( $r['missing'] ), 'Only images with no alt attribute are missing; alt="" is decorative' );
check( 7 === $r['missing'][1]['attachment_id'] && 'A cat' === $r['missing'][1]['library_alt'], 'The stored attachment alt is offered' );
$r = AceCrawlAbilities::scan_images( '<img src="a.jpg" title="example alt=value"><img src="b.jpg" alt>' );
check( 1 === count( $r['missing'] ), 'Text inside another attribute is not an alt attribute; a bare alt is' );
check( array( 'total' => 0, 'missing' => array() ) === AceCrawlAbilities::scan_images( 'no images' ), 'Empty content gives an empty result' );

check( true === AceCrawlAbilities::can_edit_post( array( 'post_id' => 5 ) ), 'An editor of the post passes' );
check( false === AceCrawlAbilities::can_edit_post( array( 'post_id' => 6 ) ), 'Another post fails' );
check( false === AceCrawlAbilities::can_edit_post( null ), 'No input fails' );
check( false === AceCrawlAbilities::can_manage(), 'Site summary needs manage_options' );

echo "abilities-test: $checks checks passed\n";
