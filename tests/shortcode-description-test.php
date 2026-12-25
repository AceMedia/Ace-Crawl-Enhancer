<?php
/** Standalone: description text loses builder shortcodes; share cards fall back to the first content image. No WordPress is loaded. */
$source = file_get_contents( dirname( __DIR__ ) . '/includes/plugin-runtime.php' );
$methods = '';
foreach ( array( 'strip_shortcode_tags', 'first_content_image' ) as $name ) {
    if ( ! preg_match( '/    public static function ' . $name . '\(\$\w+\) \{.*?\n    \}\n/s', $source, $m ) ) {
        throw new RuntimeException( "$name() was not found in plugin-runtime.php." );
    }
    $methods .= $m[0];
}
eval( 'final class AceCrawlShortcodeFixture { ' . $methods . ' }' );
$GLOBALS['shortcode_tags'] = array( 'gallery' => '__return_empty_string' );
function wp_get_attachment_image_src( $id ) { return 42 === $id ? array( 'https://example.com/a-1024x768.jpg', 1024, 768 ) : false; }
function get_post_meta( $id, $key ) { return 42 === $id ? 'Attachment alt' : ''; }
function attachment_url_to_postid( $url ) { return 'https://example.com/a.jpg' === $url ? 42 : 0; }
$check = static function ( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } echo "PASS $message\n"; };
$s = array( 'AceCrawlShortcodeFixture', 'strip_shortcode_tags' );
$i = array( 'AceCrawlShortcodeFixture', 'first_content_image' );

$check( 'Hello world.' === $s( '[fusion_builder_container hundred_percent="no"][fusion_text]Hello world.[/fusion_text][/fusion_builder_container]' ), 'Unregistered Avada shortcodes go and their text stays.' );
$check( 'Before after' === $s( 'Before [gallery] after' ), 'A registered shortcode with no attributes goes.' );
$check( 'Quote [sic] kept' === $s( 'Quote [sic] kept' ), 'An ordinary bracketed word stays.' );
$check( 'Text' === $s( '[et_pb_section][vc_row]Text[/vc_row]' ), 'Divi and WPBakery tags go.' );
$check( 1024 === $i( '<p><img class="wp-image-42" src="https://example.com/x.jpg" alt="Inline"></p>' )['width'], 'A wp-image class resolves to the attachment size.' );
$check( 'Attachment alt' === $i( '<img src="https://example.com/a-300x200.jpg" alt="">' )['alt'], 'A resized URL resolves to its attachment and its alt.' );
$check( 'https://cdn.example.com/b.png' === $i( '<img src="https://cdn.example.com/b.png" alt="B">' )['url'], 'An unknown URL is used as it is.' );
$check( 1024 === $i( '[fusion_imageframe image_id="42|full"]https://example.com/a.jpg[/fusion_imageframe]' )['width'], 'An Avada image_id shortcode resolves to the attachment.' );
$check( '' === $i( '<p>No images here.</p>' ), 'Content with no image gives nothing.' );
$check( '' === $i( '<img src="data:image/gif;base64,AAA">' ), 'A data URI is not used.' );
$check( 'Cresta House, Bradford' === $s( '[fusion_imageframe image_id="42|full"]https://example.com/a.jpg[/fusion_imageframe][fusion_text]Cresta House, Bradford[/fusion_text]' ), 'An address that is the whole body of a builder element goes with it.' );
$check( 'Watch this. More text.' === trim( preg_replace( '/\s+/', ' ', $s( "Watch this.\nhttps://www.youtube.com/watch?v=abc\nMore text." ) ) ), 'An address alone on its line (an embed) goes.' );
$check( 'Visit https://example.com for details.' === $s( 'Visit https://example.com for details.' ), 'An address inside a sentence stays.' );
$check( 'See https://example.com/page today' === $s( '[fusion_text]See https://example.com/page today[/fusion_text]' ), 'An address with words around it inside an element stays.' );
