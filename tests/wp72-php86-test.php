<?php
/**
 * WordPress 7.2 / PHP 8.6 readiness (1.17.2). Source scans, because the failures they guard
 * against only show at runtime on the new versions:
 *
 * - jQuery: WordPress 7.2 ships jQuery Migrate 3.6.0 to prepare for jQuery 4
 *   (make.wordpress.org/core/2026/11/17/preparing-for-jquery-4-with-wordpress-7-2/), and
 *   jQuery 4 removes the static helpers jQuery 3.x deprecated ($.trim, $.isArray,
 *   $.parseJSON, $.isFunction, $.type, $.now, $.proxy, $.isNumeric, $.isWindow,
 *   $.camelCase, $.unique) and the event shorthands (.bind/.unbind/.delegate/.size).
 * - PHP 8.5 deprecated finfo_close() (php.net: "finfo objects are freed automatically");
 *   it may only run on PHP < 8.1, where it still releases a resource.
 *
 * @package TackQuotes
 */

$tack_w72_js = glob( TACK_QUOTES_DIR . 'assets/js/*.js' );
check( 'W72: the plugin ships JavaScript to scan', is_array( $tack_w72_js ) && count( $tack_w72_js ) > 0 );
$tack_w72_hits = array();
foreach ( (array) $tack_w72_js as $tack_w72_file ) {
	$tack_w72_src = (string) file_get_contents( $tack_w72_file );
	// Line comments and block comments may name the old APIs; strip them first.
	$tack_w72_code = (string) preg_replace( '~/\*.*?\*/~s', '', $tack_w72_src );
	$tack_w72_code = (string) preg_replace( '~^\s*//.*$~m', '', $tack_w72_code );
	if ( preg_match_all( '~(?:\$|jQuery)\.(trim|isArray|parseJSON|isFunction|type|now|proxy|isNumeric|isWindow|camelCase|unique)\s*\(|\)\s*\.(bind|unbind|delegate|undelegate|size|andSelf)\s*\(~', $tack_w72_code, $tack_w72_m ) ) {
		foreach ( $tack_w72_m[0] as $tack_w72_one ) {
			$tack_w72_hits[] = basename( $tack_w72_file ) . ': ' . trim( $tack_w72_one );
		}
	}
}
check( 'W72: no jQuery API that jQuery 4 removes', array() === $tack_w72_hits, implode( '; ', $tack_w72_hits ) );

$tack_w72_att = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-attachments.php' );
check(
	'W72: finfo_close() runs only on PHP < 8.1 (deprecated in 8.5)',
	1 === preg_match( '~if \( PHP_VERSION_ID < 80100 \) \{\s*finfo_close\(~', $tack_w72_att )
		&& 1 === substr_count( $tack_w72_att, 'finfo_close( $' )
);
