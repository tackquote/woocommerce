<?php
/**
 * WordPress 7.2 / PHP 8.6 readiness (1.17.2). Source scans, because the failures they guard
 * against only show at runtime on the new versions:
 *
 * - jQuery: WordPress 7.2 ships jQuery Migrate 3.6.0 to prepare for jQuery 4
 *   (make.wordpress.org/core/2026/11/17/preparing-for-jquery-4-with-wordpress-7-2/).
 *   REMOVED in jQuery 4.0 (jquery.com/upgrade-guide/4.0/, "Deprecated APIs removed"):
 *   jQuery.camelCase, cssProps, isArray, isFunction, isNumeric, isWindow, fx.interval,
 *   nodeName, now, parseJSON, trim, type, unique; .size() and .andSelf() went in 3.0.
 *   DEPRECATED but still present: .bind/.unbind/.delegate/.undelegate (3.0), jQuery.proxy
 *   (3.3), jQuery.holdReady (3.2) and jQuery.cssNumber. The plugin uses none of either list;
 *   the deprecated ones are refused too, because jQuery Migrate warns on them and the next
 *   major may drop them.
 * - PHP 8.5 deprecated finfo_close() (php.net: "finfo objects are freed automatically");
 *   it may only run on PHP < 8.1, where it still releases a resource.
 *
 * @package TackQuotes
 */

$tack_w72_js = glob( TACK_QUOTES_DIR . 'assets/js/*.js' );
check( 'W72: the plugin ships JavaScript to scan', is_array( $tack_w72_js ) && count( $tack_w72_js ) > 0 );
// Our own methods that share a jQuery name. `window.TackQuoteForms.bind( formEl )` is the
// storefront-forms module (assets/js/tack-storefront-forms.js), not jQuery's .bind().
$tack_w72_allow = array( 'TackQuoteForms.bind(' );
$tack_w72_removed    = array();
$tack_w72_deprecated = array();
foreach ( (array) $tack_w72_js as $tack_w72_file ) {
	$tack_w72_src = (string) file_get_contents( $tack_w72_file );
	// Line comments and block comments may name the old APIs; strip them first.
	$tack_w72_code = (string) preg_replace( '~/\*.*?\*/~s', '', $tack_w72_src );
	$tack_w72_code = (string) preg_replace( '~^\s*//.*$~m', '', $tack_w72_code );
	foreach ( $tack_w72_allow as $tack_w72_ok ) {
		$tack_w72_code = str_replace( $tack_w72_ok, 'ALLOWED(', $tack_w72_code );
	}
	$tack_w72_name = basename( $tack_w72_file ) . ': ';
	if ( preg_match_all( '~(?:\$|jQuery)\.(?:camelCase|cssProps|isArray|isFunction|isNumeric|isWindow|nodeName|now|parseJSON|trim|type|unique)\b|(?:\$|jQuery)\.fx\.interval\b|\.(?:size|andSelf)\s*\(\s*\)~', $tack_w72_code, $tack_w72_m ) ) {
		foreach ( $tack_w72_m[0] as $tack_w72_one ) {
			$tack_w72_removed[] = $tack_w72_name . trim( $tack_w72_one );
		}
	}
	if ( preg_match_all( '~(?:\$|jQuery)\.(?:proxy|holdReady|cssNumber)\b|\.(?:bind|unbind|delegate|undelegate)\s*\(~', $tack_w72_code, $tack_w72_m ) ) {
		foreach ( $tack_w72_m[0] as $tack_w72_one ) {
			$tack_w72_deprecated[] = $tack_w72_name . trim( $tack_w72_one );
		}
	}
}
check( 'W72: no jQuery API that jQuery 4 removes', array() === $tack_w72_removed, implode( '; ', $tack_w72_removed ) );
check( 'W72: no jQuery API that jQuery deprecates (bind/delegate/proxy/holdReady/cssNumber)', array() === $tack_w72_deprecated, implode( '; ', $tack_w72_deprecated ) );

$tack_w72_att = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-attachments.php' );
check(
	'W72: finfo_close() runs only on PHP < 8.1 (deprecated in 8.5)',
	1 === preg_match( '~if \( PHP_VERSION_ID < 80100 \) \{\s*finfo_close\(~', $tack_w72_att )
		&& 1 === substr_count( $tack_w72_att, 'finfo_close( $' )
);
