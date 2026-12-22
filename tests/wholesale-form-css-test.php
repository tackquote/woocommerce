<?php
/**
 * 1.17.4: the wholesale / net-terms form stylesheet and inline field errors.
 *
 * What is pinned, and why:
 *
 *   · Every rule in assets/css/tack-storefront-forms.css sits under the plugin's
 *     root class `.tackquote-storefront-form`. A bare `label {}` or `input {}` here
 *     would restyle the whole store (the owner's "cluttered CSS" report).
 *   · `!important` appears only on the `[hidden]` rule, the one place a theme's
 *     `display` would otherwise beat the browser's hidden attribute.
 *   · No `style="` comes out of the PHP renderer: presentation lives in the file.
 *   · The stylesheet is enqueued only where a form can render (page_has_form) and
 *     carries the plugin version, so a release busts caches.
 *   · A refused submission marks the field that failed: aria-invalid on the control
 *     and an error span whose id is in its aria-describedby (WCAG 3.3.1 / 4.1.2).
 *
 * @package TackQuotes
 */

// Stubs this file needs (defined last in the run, so no earlier test sees them).
if ( ! function_exists( 'has_shortcode' ) ) {
	/** @param string $content Content. @param string $tag Tag. */
	function has_shortcode( $content, $tag ) {
		return false !== strpos( (string) $content, '[' . $tag );
	}
}
if ( ! function_exists( 'get_post' ) ) {
	/** @return object|null The test's current post. */
	function get_post() {
		return $GLOBALS['TACK_TEST_POST'] ?? null;
	}
}
if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
	/** @param string $endpoint Endpoint. */
	function is_wc_endpoint_url( $endpoint = '' ) {
		return ( $GLOBALS['TACK_TEST_ENDPOINT'] ?? '' ) === $endpoint;
	}
}
if ( ! function_exists( 'is_singular' ) ) {
	/** @param string $type Post type. */
	function is_singular( $type = '' ) {
		return ! empty( $GLOBALS['TACK_IS_SINGULAR'] );
	}
}

$tack_css_path = TACK_QUOTES_DIR . Tack_Storefront_Forms::STYLE_FILE;
$tack_css      = (string) file_get_contents( $tack_css_path );
check( 'the forms stylesheet exists and is not empty', '' !== trim( $tack_css ), $tack_css_path );

/**
 * Every selector in a stylesheet, at-rule preludes (@media, @container, @supports) skipped.
 *
 * @param string $css CSS.
 * @return string[]
 */
function tack_test_css_selectors( $css ) {
	$css       = preg_replace( '#/\*.*?\*/#s', '', $css );
	$selectors = array();
	$depth     = 0;
	$buffer    = '';
	$len       = strlen( $css );
	for ( $i = 0; $i < $len; $i++ ) {
		$c = $css[ $i ];
		if ( '{' === $c ) {
			$prelude = trim( $buffer );
			$buffer  = '';
			if ( '' !== $prelude && '@' !== $prelude[0] ) {
				foreach ( explode( ',', preg_replace( '/:where\(([^()]|\([^()]*\))*\)/', ':where()', $prelude ) ) as $s ) {
					$selectors[] = trim( $s );
				}
			}
			++$depth;
		} elseif ( '}' === $c ) {
			$buffer = '';
			--$depth;
		} elseif ( ';' === $c ) {
			$buffer = '';
		} else {
			$buffer .= $c;
		}
	}
	return $selectors;
}

$tack_selectors = tack_test_css_selectors( $tack_css );
$tack_unscoped  = array_values(
	array_filter(
		$tack_selectors,
		static function ( $s ) {
			return 0 !== strpos( $s, '.tackquote-storefront-form' );
		}
	)
);
check( 'the stylesheet has rules to check (the selector reader found them)', count( $tack_selectors ) > 20, (string) count( $tack_selectors ) );
check( 'every selector starts with the root class .tackquote-storefront-form (no rule leaks into the theme)', array() === $tack_unscoped, implode( ' | ', $tack_unscoped ) );
$tack_css_code = (string) preg_replace( '#/\*.*?\*/#s', '', $tack_css );
check( '!important appears exactly once outside comments, on the [hidden] rule', 1 === substr_count( $tack_css_code, '!important' ) && (bool) preg_match( '/\[hidden\]\s*\{\s*display:\s*none !important;/', $tack_css_code ) );
check( 'labels stack above fields and the form is a grid that goes to two columns at 600px', false !== strpos( $tack_css, 'display: grid' ) && (bool) preg_match( '/@container tackquote-form \(min-width: 600px\)/', $tack_css ) );
check( 'controls are at least 44px tall (WCAG 2.5.8 target size, with margin)', false !== strpos( $tack_css, '--tackquote-form-control-height: 2.75rem' ) );
check( 'a visible :focus-visible ring is defined', false !== strpos( $tack_css, ':focus-visible' ) && false !== strpos( $tack_css, 'outline: 2px solid' ) );

$tack_forms_src = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-storefront-forms.php' );
check( 'the renderer prints no inline style attribute', false === strpos( $tack_forms_src, 'style="' ) && false === strpos( $tack_forms_src, "style='" ) );
check( 'the source-less inline style handle is gone', false === strpos( $tack_forms_src, 'wp_add_inline_style' ) );

// Enqueue only where a form can render, versioned.
tack_test_set_option( Tack_Storefront_Forms::OPTION_WHOLESALE_TAB, 'no' );
tack_test_set_option( Tack_Storefront_Forms::OPTION_NET_TERMS_TAB, 'no' );
$GLOBALS['TACK_TEST_ENDPOINT'] = '';
$GLOBALS['TACK_IS_SINGULAR']   = true;
$GLOBALS['TACK_TEST_POST']     = (object) array( 'post_content' => '<p>Just a page.</p>' );
check( 'a page without the shortcode does not get the stylesheet', false === Tack_Storefront_Forms::page_has_form() );
$GLOBALS['TACK_TEST_POST'] = (object) array( 'post_content' => '<!-- wp:shortcode -->[tackquote_wholesale_application]<!-- /wp:shortcode -->' );
check( 'a page with [tackquote_wholesale_application] gets it', true === Tack_Storefront_Forms::page_has_form() );
$GLOBALS['TACK_TEST_POST'] = (object) array( 'post_content' => '[tackquote_net_terms_application]' );
check( 'a page with [tackquote_net_terms_application] gets it', true === Tack_Storefront_Forms::page_has_form() );
$GLOBALS['TACK_IS_SINGULAR'] = false;
check( 'an archive listing that page does not', false === Tack_Storefront_Forms::page_has_form() );
$GLOBALS['TACK_TEST_ENDPOINT'] = Tack_Storefront_Forms::ENDPOINT_WHOLESALE;
check( 'the wholesale My Account endpoint does not when its tab is off', false === Tack_Storefront_Forms::page_has_form() );
tack_test_set_option( Tack_Storefront_Forms::OPTION_WHOLESALE_TAB, 'yes' );
check( '...and does when it is on', true === Tack_Storefront_Forms::page_has_form() );
$GLOBALS['TACK_TEST_ENDPOINT'] = '';
tack_test_set_option( Tack_Storefront_Forms::OPTION_WHOLESALE_TAB, 'no' );

$GLOBALS['TACK_ENQUEUED_STYLES'] = array();
Tack_Storefront_Forms::maybe_enqueue_style();
check( 'maybe_enqueue_style() enqueues nothing off a form page', array() === $GLOBALS['TACK_ENQUEUED_STYLES'], wp_json_encode( $GLOBALS['TACK_ENQUEUED_STYLES'] ) );
$GLOBALS['TACK_IS_SINGULAR'] = true;
$GLOBALS['TACK_TEST_POST']   = (object) array( 'post_content' => '[tackquote_wholesale_application]' );
Tack_Storefront_Forms::maybe_enqueue_style();
check( '...and the file on one', ( TACK_QUOTES_URL . 'assets/css/tack-storefront-forms.css' ) === ( $GLOBALS['TACK_ENQUEUED_STYLES'][ Tack_Storefront_Forms::STYLE_HANDLE ] ?? null ), wp_json_encode( $GLOBALS['TACK_ENQUEUED_STYLES'] ) );
check( 'the enqueue passes TACK_QUOTES_VERSION as the version', (bool) preg_match( '/wp_enqueue_style\(\s*self::STYLE_HANDLE,\s*TACK_QUOTES_URL \. self::STYLE_FILE,\s*array\(\),\s*TACK_QUOTES_VERSION\s*\)/', $tack_forms_src ) );
$GLOBALS['TACK_IS_SINGULAR'] = false;
$GLOBALS['TACK_TEST_POST']   = null;

// Inline field errors.
$tack_err_fields = array(
	array( 'key' => 'company', 'label' => 'Company name', 'type' => 'text', 'required' => true, 'help' => 'Registered name.' ),
	array( 'key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true ),
	array( 'key' => 'address', 'label' => 'Business address', 'type' => 'address', 'required' => true ),
);
$tack_err_client = new Tack_Test_Forms_Client( array( 'wholesale-form?slug=' => array( 'id' => 'f-err', 'name' => 'Trade', 'fields' => $tack_err_fields ) ) );
$tack_err_forms  = new Tack_Storefront_Forms( $tack_err_client );
$tack_err_res    = $tack_err_forms->collect_answers( $tack_err_fields, array( 'company' => '', 'email' => 'a@b.test' ) );
check( 'collect_answers names the field that failed', 'company' === ( $tack_err_res['field'] ?? null ), wp_json_encode( $tack_err_res ) );
$tack_err_res = $tack_err_forms->collect_answers( $tack_err_fields, array( 'company' => 'Acme', 'email' => 'a@b.test', 'address' => array( 'line1' => '1 High St' ) ) );
check( '...an address missing a part names the address field', 'address' === ( $tack_err_res['field'] ?? null ), wp_json_encode( $tack_err_res ) );

tack_test_set_logged_in( false, '' );
$tack_err_post = array(
	'_tack_nonce'   => wp_create_nonce( Tack_Storefront_Forms::ACTION_WHOLESALE ),
	'tack_slug'     => 'default',
	'tack_redirect' => 'https://shop.example/apply/',
	'tack_sf'       => array( 'company' => '', 'email' => 'a@b.test' ),
);
$tack_err_outcome = $tack_err_forms->process_wholesale_submission( $tack_err_post );
check( 'a refused submission carries the failing field in its outcome', 'error' === $tack_err_outcome['kind'] && 'company' === ( $tack_err_outcome['field'] ?? null ), wp_json_encode( $tack_err_outcome ) );

$tack_err_token = 'csserrtoken0000000001';
set_transient( Tack_Storefront_Forms::RESULT_PREFIX . $tack_err_token, $tack_err_outcome + array( 'form' => 'wholesale' ), 300 );
$_GET = array( 'tack_form' => $tack_err_token );
$tack_err_html = $tack_err_forms->render_wholesale_form( 'default', 'https://shop.example/apply/' );
$_GET = array();
check( 'the failing control is aria-invalid and described by its error span', (bool) preg_match( '/<input type="text"[^>]*name="tack_sf\[company\]"[^>]*aria-describedby="[^"]*tack_sf_company_error[^"]*"[^>]*aria-invalid="true"/', $tack_err_html ) || (bool) preg_match( '/<input type="text"[^>]*name="tack_sf\[company\]"[^>]*aria-invalid="true"[^>]*aria-describedby="[^"]*tack_sf_company_error/', $tack_err_html ), $tack_err_html );
check( '...the help text stays in its aria-describedby too', (bool) preg_match( '/name="tack_sf\[company\]"[^>]*aria-describedby="tack_sf_company_help tack_sf_company_error"/', $tack_err_html ), $tack_err_html );
check( '...the error span carries that id and the message', (bool) preg_match( '/<span class="tackquote-field-error" id="tack_sf_company_error">[^<]*is required/', $tack_err_html ), $tack_err_html );
check( '...its row is marked for the error style', false !== strpos( $tack_err_html, 'tackquote-field-has-error' ) );
check( '...and no other control is marked invalid', 1 === substr_count( $tack_err_html, 'aria-invalid="true"' ), (string) substr_count( $tack_err_html, 'aria-invalid="true"' ) );
$tack_err_clean = $tack_err_forms->render_wholesale_form( 'default', 'https://shop.example/apply/' );
check( 'a fresh render (no outcome) marks nothing invalid', false === strpos( $tack_err_clean, 'aria-invalid' ) && false === strpos( $tack_err_clean, 'tackquote-field-error' ) );
check( 'the kses allowlist keeps aria-invalid on controls and aria-describedby on a fieldset', ! empty( Tack_Storefront_Forms::allowed_html()['input']['aria-invalid'] ) && ! empty( Tack_Storefront_Forms::allowed_html()['fieldset']['aria-describedby'] ) );
