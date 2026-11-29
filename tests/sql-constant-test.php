<?php
/**
 * A constant named inside the text of a double-quoted string is never evaluated: the 1.0.108 rename left
 * "... meta_key IN (ACECRAWL_META_PREFIX . 'title', ...)" in SQL, which MySQL rejected. This fails on any
 * interpolated string whose text still holds an ACECRAWL_ constant name.
 *
 * Run: php tests/sql-constant-test.php
 */
$root = dirname( __DIR__ );
$bad  = array();
$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	$path = $file->getPathname();
	if ( '.php' !== substr( $path, -4 ) || preg_match( '#/(node_modules|vendor|tests|build|dist)/#', $path ) ) {
		continue;
	}
	foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
		if ( is_array( $token ) && T_ENCAPSED_AND_WHITESPACE === $token[0] && preg_match( '/\bACECRAWL_[A-Z_]+\b/', $token[1] ) ) {
			$bad[] = str_replace( $root . '/', '', $path ) . ':' . $token[2];
		}
	}
}
if ( $bad ) {
	echo "FAIL constant name inside string text:\n  " . implode( "\n  ", $bad ) . "\n";
	exit( 1 );
}
echo "PASS no ACECRAWL_ constant name is left inside interpolated string text.\n";
