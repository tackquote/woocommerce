<?php
/**
 * 1.20.1: cached form definitions are forgotten when the plugin version changes.
 *
 * What is pinned, and why:
 *
 *   · An update does not run activation, so the wholesale form cache
 *     (Tack_Api_Client::FORM_CACHE_TRANSIENT), the quote form cache
 *     (Tack_Quote_Form::CACHE_TRANSIENT) and the registration questions outlived it,
 *     and a shopper briefly saw a form rendered from the old version's cached
 *     definition. The once-per-version step (Tack_Storefront_Forms::
 *     maybe_flush_rewrite_rules(), on `init`) now drops them and bumps the storefront
 *     answer cache's generation.
 *   · It reuses the one version option (OPTION_REWRITE_VERSION); no second option.
 *   · On every other request it is an option compare only: nothing is deleted, the
 *     generation is not bumped, rewrite rules are not flushed.
 *   · The General forms list is kept: the storefront only reads the kept copy, so
 *     dropping it would blank saved embeds.
 *   · Per-site transients (delete_transient), never the network-wide site transients,
 *     so each site of a multisite network clears its own on its own first request.
 *   · Activation, which stamps the version itself, clears them too, before the stamp.
 *
 * @package TackQuotes
 */

/**
 * Seed every transient the step decides about, with values a reader would accept.
 */
function tack_test_seed_definition_caches() {
	$GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::FORM_CACHE_TRANSIENT ]    = array(
		'wholesale' => array(
			'until' => time() + 300,
			'form'  => array( 'fields' => array( array( 'key' => 'company' ) ) ),
		),
	);
	$GLOBALS['TACK_TRANSIENTS'][ Tack_Quote_Form::CACHE_TRANSIENT ]         = array(
		'en-US' => array(
			'until' => time() - 5,
			'stale' => time() + 1200,
			'form'  => array( 'versionId' => 'old' ),
		),
	);
	$GLOBALS['TACK_TRANSIENTS']['tack_quotes_registration_config']           = array( 'fields' => array() );
	$GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::GENERAL_FORMS_TRANSIENT ] = array(
		'key'   => 'abc',
		'forms' => array(),
		'until' => time() + 300,
	);
	$GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::CAPABILITIES_TRANSIENT ]  = array( 'until' => time() + 300 );
}

$tack_vc_before_transients = $GLOBALS['TACK_TRANSIENTS'];
$tack_vc_before_options    = $GLOBALS['TACK_OPTIONS'];

// ── An update: the stored version is the previous release ──────────────────

tack_test_seed_definition_caches();
tack_test_set_option( Tack_Storefront_Forms::OPTION_REWRITE_VERSION, '1.20.0' );
tack_test_set_option( Tack_Storefront_Cache::GENERATION_OPTION, 7 );
$tack_vc_memo = new ReflectionProperty( 'Tack_Quote_Form', 'memo' );
if ( PHP_VERSION_ID < 80100 ) { // setAccessible() is a no-op since 8.1 and deprecated in 8.5.
	$tack_vc_memo->setAccessible( true );
}
$tack_vc_memo->setValue( null, array( 'en-US' => array( 'versionId' => 'old' ) ) );
$GLOBALS['TACK_REWRITE_FLUSHES'] = 0;

Tack_Storefront_Forms::maybe_flush_rewrite_rules();

check( 'update: the wholesale form definitions are forgotten', ! isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::FORM_CACHE_TRANSIENT ] ) );
check( 'update: the quote form definitions (every language) are forgotten', ! isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Quote_Form::CACHE_TRANSIENT ] ) );
check( "update: ...and the quote form's per-request memo with them", array() === $tack_vc_memo->getValue() );
check( 'update: the registration questions are forgotten', ! isset( $GLOBALS['TACK_TRANSIENTS']['tack_quotes_registration_config'] ) );
check( 'update: the storefront answer cache generation is bumped once', 8 === (int) get_option( Tack_Storefront_Cache::GENERATION_OPTION ) );
check( 'update: the General forms list is kept (the storefront never refetches it)', isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::GENERAL_FORMS_TRANSIENT ] ) );
check( 'update: the server capability list is kept', isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::CAPABILITIES_TRANSIENT ] ) );
check( 'update: the version option now says this version', TACK_QUOTES_VERSION === get_option( Tack_Storefront_Forms::OPTION_REWRITE_VERSION ) );
check( 'update: rewrite rules are still flushed once', 1 === $GLOBALS['TACK_REWRITE_FLUSHES'] );

// ── Every later request: an option compare, nothing else ──────────────────

tack_test_seed_definition_caches();
Tack_Storefront_Forms::maybe_flush_rewrite_rules();
check( 'same version: the wholesale form cache is left alone', isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::FORM_CACHE_TRANSIENT ] ) );
check( 'same version: the quote form cache is left alone', isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Quote_Form::CACHE_TRANSIENT ] ) );
check( 'same version: the registration questions are left alone', isset( $GLOBALS['TACK_TRANSIENTS']['tack_quotes_registration_config'] ) );
check( 'same version: the generation is not bumped again', 8 === (int) get_option( Tack_Storefront_Cache::GENERATION_OPTION ) );
check( 'same version: no second rewrite flush', 1 === $GLOBALS['TACK_REWRITE_FLUSHES'] );

// ── A fresh install (no stored version) clears too, harmlessly ─────────────

unset( $GLOBALS['TACK_OPTIONS'][ Tack_Storefront_Forms::OPTION_REWRITE_VERSION ] );
Tack_Storefront_Forms::maybe_flush_rewrite_rules();
check( 'no stored version: the definitions are forgotten', ! isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::FORM_CACHE_TRANSIENT ] ) && ! isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Quote_Form::CACHE_TRANSIENT ] ) );

// ── Source contracts: one version option, per-site transients, activation ──

$tack_vc_forms = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-storefront-forms.php' );
$tack_vc_body  = '';
if ( preg_match( '/function forget_definition_caches\(\)\s*\{(.*?)\n\t\}/s', $tack_vc_forms, $tack_vc_m ) ) {
	$tack_vc_body = $tack_vc_m[1];
}
check( 'forget_definition_caches() is found (positive control)', false !== strpos( $tack_vc_body, 'FORM_CACHE_TRANSIENT' ) );
check( 'per-site transients only: no *_site_transient call (multisite: each site clears its own)', false === strpos( $tack_vc_body, 'site_transient' ) );
check( 'no direct query: works the same with a persistent object cache', false === strpos( $tack_vc_body, '$wpdb' ) && false === strpos( $tack_vc_body, 'LIKE' ) );
check( 'one version option: the plugin still defines only OPTION_REWRITE_VERSION for this', 1 === preg_match_all( "/'tack_quotes_[a-z_]*version'/", $tack_vc_forms ) );

$tack_vc_quotes = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-quotes.php' );
$tack_vc_forget = strpos( $tack_vc_quotes, 'Tack_Storefront_Forms::forget_definition_caches();' );
$tack_vc_stamp  = strpos( $tack_vc_quotes, 'update_option( Tack_Storefront_Forms::OPTION_REWRITE_VERSION, TACK_QUOTES_VERSION' );
check( 'activation clears the definition caches before it stamps the version', false !== $tack_vc_forget && false !== $tack_vc_stamp && $tack_vc_forget < $tack_vc_stamp );

// Leave the shared state as the next suite expects it.
$GLOBALS['TACK_TRANSIENTS'] = $tack_vc_before_transients;
$GLOBALS['TACK_OPTIONS']    = $tack_vc_before_options;
$tack_vc_memo->setValue( null, array() );
