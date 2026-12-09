<?php
/** Standalone: a title that ends in an ellipsis keeps it. No WordPress is loaded. */
$source = file_get_contents( dirname( __DIR__ ) . '/includes/plugin-runtime.php' );
if ( ! preg_match( '/public static function collapse_stranded_full_stops\(\$text\) \{.*?\n    \}\n/s', $source, $method ) ) {
    throw new RuntimeException( 'collapse_stranded_full_stops() was not found in plugin-runtime.php.' );
}
eval( 'final class AceCrawlTitleCleanupFixture { ' . $method[0] . ' }' );

// The steps replace_template_variables() runs after it, so the whole tail is covered.
$finish = static function ( $text ) {
    $text = AceCrawlTitleCleanupFixture::collapse_stranded_full_stops( $text );
    $text = preg_replace( '/\s+([.,])/', '$1', $text );
    return trim( preg_replace( '/\s{2,}/', ' ', $text ), ' |-,' );
};
$check = static function ( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } echo "PASS $message\n"; };

$check( 'Not every pitch goes to plan...' === $finish( 'Not every pitch goes to plan...' ), 'A title ending in an ellipsis keeps all three full stops.' );
$check( 'Not every pitch goes to plan... | Visual Evolution' === $finish( 'Not every pitch goes to plan... | Visual Evolution' ), 'An ellipsis before the separator is kept.' );
$check( 'Wait.... what' === $finish( 'Wait.... what' ), 'A longer run somebody wrote is kept as written.' );
$check( 'Title. Site' === $finish( 'Title. . Site' ), 'Full stops stranded by an empty placeholder still collapse.' );
$check( 'Title.' === $finish( 'Title. .' ), 'A stranded full stop at the end still collapses.' );
$check( 'Title.' === $finish( 'Title..' ), 'Two full stops together still collapse to one.' );
$check( 'Title...' === $finish( 'Title... .' ), 'An ellipsis followed by a stranded full stop keeps only the ellipsis.' );
$check( 'One. Two. Three' === $finish( 'One. Two. Three' ), 'Ordinary sentences are untouched.' );
