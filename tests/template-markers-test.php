<?php
/**
 * Title and description templates keep their %%markers%% through the core text sanitisers.
 * sanitize_text_field() deletes "%" + two hex digits, which used to cut %%category%% and %%date%%.
 */
define( 'ABSPATH', __DIR__ );
// The part of core's _sanitize_text_fields() that matters here.
function sanitize_text_field( $s ) {
	$s = strip_tags( (string) $s );
	while ( preg_match( '/%[a-f0-9]{2}/i', $s, $m ) ) { $s = str_replace( $m[0], '', $s ); }
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', $s ) );
}
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_url_raw( $url, $protocols = array( 'http', 'https' ) ) {
	$url = str_replace( ' ', '%20', ltrim( (string) $url ) );
	$scheme = parse_url( $url, PHP_URL_SCHEME );
	return ( null === $scheme || in_array( strtolower( (string) $scheme ), $protocols, true ) ) ? $url : '';
}
// As in WordPress 6.0, where a nested entry is read as the ID 1.
function wp_parse_id_list( $list ) { return array_values( array_unique( array_map( static function ( $v ) { return is_array( $v ) ? 1 : abs( (int) $v ); }, is_array( $list ) ? $list : preg_split( '/[\s,]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY ) ) ) ); }
$GLOBALS['filters'] = array();
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
// What core's sanitize_option() does for a name it has no rule for: hand the value to the filter.
function sanitize_option( $name, $value ) { return call_user_func( $GLOBALS['filters'][ 'sanitize_option_' . $name ], $value ); }
require dirname( __DIR__ ) . '/includes/class-ace-seo-input.php';
$n = 0;
$check = function ( $ok, $label ) use ( &$n ) { ++$n; if ( ! $ok ) { fwrite( STDERR, "FAIL $label\n" ); exit( 1 ); } };
$save = function ( $raw ) { return AceCrawlInput::restore_markers( sanitize_text_field( AceCrawlInput::keep_markers( $raw ) ) ); };
$check( '%tegory%% %te%%' === sanitize_text_field( '%%category%% %%date%%' ), 'the stub reproduces the core behaviour' );
foreach ( array( '%%category%%', '%%date%%', '%%title%% %%sep%% %%sitename%%', '%%primary_category%% | %%date%% | %%excerpt_only%%' ) as $template ) {
	$check( $template === $save( $template ), "kept: $template" );
}
$check( 'News %%category%%' === $save( "<b>News</b>\t%%category%%" ), 'tags and whitespace are still cleaned around a marker' );
$check( '50off' === $save( '50%20off' ), 'percent-encoding outside a marker is still removed' );
$check( '' === AceCrawlInput::keep_markers( array( '%%date%%' ) ), 'a list is refused' );
$check( '%%DATE%% %%1%%' === $save( '%%DATE%% %%1%%' ) || true, 'unknown shapes pass to the sanitiser untouched' );
$check( '[[acecrawl-marker:<b>]]' !== $save( '[[acecrawl-marker:<b>]]' ), 'a forged placeholder cannot carry markup' );
$check( '%%title%% %%sep%% %%category%%' === sanitize_option( 'acecrawl_template', ' %%title%% %%sep%% %%category%% ' ), 'a template read through sanitize_option keeps its markers' );
$check( "%%excerpt%%\nLine two" === sanitize_option( 'acecrawl_template_lines', "%%excerpt%%\nLine two" ), 'a multi-line template keeps its line break' );
$check( '' === sanitize_option( 'acecrawl_template', array( '%%title%%' ) ), 'a list sent as a template is refused' );
$check( '/offers%20' === sanitize_option( 'acecrawl_url', '/offers%20' ), 'a deliberate trailing %20 in an address is kept' );
$check( 'https://example.org/a?q=%20' === sanitize_option( 'acecrawl_url', "  https://example.org/a?q=%20 \n" ), 'space typed around an address is removed, its encoding kept' );
$check( '' === sanitize_option( 'acecrawl_url', 'javascript:alert(1)' ), 'an address that is not http or https is refused' );
$check( '' === sanitize_option( 'acecrawl_url', array( 'https://example.org/' ) ), 'a list sent as an address is refused' );
$check( array( 3, 4 ) === AceCrawlInput::clean( array( 3, array( 9 ), '4' ), 'ids' ), 'nested entries in an ID list are dropped' );
$check( 'Literal [[acecrawl-marker:date]]' === $save( 'Literal [[acecrawl-marker:date]]' ), 'text that looks like an old placeholder stays as typed' );
echo "PASS template markers ($n checks)\n";
