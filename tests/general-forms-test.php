<?php
/**
 * Tests for Tack_General_Forms (1.17.0): TackQuote General forms embedded in an iframe.
 *
 * What is pinned, and why:
 *   · Only a link of exactly TackQuote's shape is ever framed: https, the website host that
 *     belongs to the API URL, `/f/<workspace>/<form>`, query exactly `embed=1`. A shortcode
 *     can be written by anyone who can edit a post, so the link is checked at render time.
 *   · A refused link renders nothing for shoppers and one line for editors.
 *   · The iframe carries the sandbox, referrer policy and lazy loading the contract names,
 *     and the form name is escaped.
 *   · The height listener checks origin, source, message type and a finite number, and clamps.
 *   · The list is asked from `/integrations/woocommerce/general-forms`, kept five minutes,
 *     entries with a bad link are dropped, and a refusal is worded like the other calls.
 *
 * Run: php tests/run.php
 *
 * @package TackQuotes
 */

require_once TACK_QUOTES_DIR . 'includes/class-tack-general-forms.php';

$gf_api = 'https://api.tackquote.com/v1';

// ── validate_embed_url(): accept / refuse table ─────────────────────────────
$gf_cases = array(
	// [ url, api base, expected ('' = refused) ]
	array( 'https://tackquote.com/f/acme/contact-us?embed=1', $gf_api, 'https://tackquote.com/f/acme/contact-us?embed=1' ),
	array( 'https://TackQuote.com/f/acme/contact-us?embed=1', $gf_api, 'https://tackquote.com/f/acme/contact-us?embed=1' ),
	array( 'https://tackquote.com/f/Old_Slug-2/form1?embed=1', $gf_api, 'https://tackquote.com/f/Old_Slug-2/form1?embed=1' ),
	array( 'http://tackquote.com/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://evil.example/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com.evil.example/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://app.tackquote.com/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com:8443/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://user:pw@tackquote.com/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/contact-us?embed=1#x', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/contact-us?embed=1&x=2', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/contact-us?embed=0', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/contact-us', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/contact-us/?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/Contact?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/a--b?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/x/y?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/../admin?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/g/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/contact%2Dus?embed=1', $gf_api, '' ),
	array( "https://tackquote.com/f/acme/contact-us?embed=1\n", $gf_api, '' ),
	array( ' https://tackquote.com/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com\\@evil.example/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'https:/tackquote.com/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( '//tackquote.com/f/acme/contact-us?embed=1', $gf_api, '' ),
	array( 'javascript:alert(1)//tackquote.com/f/a/b?embed=1', $gf_api, '' ),
	array( 'https://tackquote.com/f/acme/' . str_repeat( 'a', 121 ) . '?embed=1', $gf_api, '' ),
	array( '', $gf_api, '' ),
	// A self-hosted API: its own website host, not tackquote.com.
	array( 'https://example.org/f/acme/contact-us?embed=1', 'https://api.example.org/v1', 'https://example.org/f/acme/contact-us?embed=1' ),
	array( 'https://tackquote.com/f/acme/contact-us?embed=1', 'https://api.example.org/v1', '' ),
	// No `api.` host: tackquote.com and its subdomains only.
	array( 'https://tackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', 'https://tackquote.com/f/acme/contact-us?embed=1' ),
	array( 'https://staging.tackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', 'https://staging.tackquote.com/f/acme/contact-us?embed=1' ),
	array( 'https://nottackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', '' ),
	array( 'https://localhost/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', '' ),
);
foreach ( $gf_cases as $gf_case ) {
	$gf_got = Tack_General_Forms::validate_embed_url( $gf_case[0], $gf_case[1] );
	check( 'embed link ' . ( '' === $gf_case[2] ? 'refused: ' : 'accepted: ' ) . json_encode( $gf_case[0] ) . ' (API ' . $gf_case[1] . ')', $gf_got === $gf_case[2], 'got ' . json_encode( $gf_got ) );
}
check( 'a non-string link is refused', '' === Tack_General_Forms::validate_embed_url( array( 'https://tackquote.com/f/a/b?embed=1' ), $gf_api ) );
check( 'the website host is the API host without api.', 'tackquote.com' === Tack_General_Forms::embed_host_for_api( $gf_api ) );
check( 'no website host is derived from a host without api.', '' === Tack_General_Forms::embed_host_for_api( 'https://tackquote.com/api/v1' ) );

// ── iframe_html(): attributes, escaping, listener ───────────────────────────
$gf_html = Tack_General_Forms::iframe_html( 'https://tackquote.com/f/acme/contact-us?embed=1', 'Trade <script>alert(1)</script> "enquiry"' );
check( 'the iframe frames the checked link', false !== strpos( $gf_html, 'src="https://tackquote.com/f/acme/contact-us?embed=1"' ), $gf_html );
check( 'the iframe id is tackquote-form-<slug>-<8 hex>', 1 === preg_match( '/id="tackquote-form-contact-us-[0-9a-f]{8}"/', $gf_html ) );
add_filter( 'wp_inline_script_attributes', $gf_nonce_cb = function ( $attrs ) { $attrs['nonce'] = 'n0nce'; return $attrs; } );
$gf_nonce_html = Tack_General_Forms::iframe_html( 'https://tackquote.com/f/acme/contact-us?embed=1', 'Contact' );
remove_filter( 'wp_inline_script_attributes', $gf_nonce_cb );
check( 'the height listener goes out through wp_get_inline_script_tag(), so a CSP plugin can add its nonce', 1 === preg_match( '/<script nonce="n0nce">[^<]*tackquote:form-height/', $gf_nonce_html ), $gf_nonce_html );
check( 'the iframe is sandboxed exactly as the contract says', false !== strpos( $gf_html, 'sandbox="allow-scripts allow-forms allow-same-origin allow-popups"' ) );
check( 'the iframe sends only the origin as referrer', false !== strpos( $gf_html, 'referrerpolicy="strict-origin-when-cross-origin"' ) );
check( 'the iframe loads lazily', false !== strpos( $gf_html, 'loading="lazy"' ) );
check( 'the iframe starts at 640px, full width, no border', false !== strpos( $gf_html, 'style="width:100%;border:0;min-height:640px"' ) );
check( 'the form name is escaped in the title', false !== strpos( $gf_html, 'title="Trade &lt;script&gt;alert(1)&lt;/script&gt; &quot;enquiry&quot;"' ) && false === strpos( $gf_html, '<script>alert' ), $gf_html );
check( 'the listener checks the origin of the link', false !== strpos( $gf_html, 'o="https:\/\/tackquote.com"' ) && false !== strpos( $gf_html, 'e.origin!==o' ) );
check( 'the listener checks the message came from this iframe', false !== strpos( $gf_html, 'e.source!==f.contentWindow' ) );
check( 'the listener checks the message type', false !== strpos( $gf_html, 'd.type!=="tackquote:form-height"' ) );
check( 'the listener accepts only a finite number', false !== strpos( $gf_html, 'typeof h!=="number"||!isFinite(h)' ) );
check( 'the listener clamps to 100..10000', false !== strpos( $gf_html, 'Math.min(10000,Math.max(100,' ) );
$gf_reset = strpos( $gf_html, 'f.style.minHeight="0";f.style.height=Math.min(10000,Math.max(100,' );
check( 'the first valid height message lifts the 640 px starting min-height, after every check', false !== $gf_reset && $gf_reset > strpos( $gf_html, 'typeof h!=="number"||!isFinite(h)' ) && $gf_reset > strpos( $gf_html, 'e.source!==f.contentWindow' ) );
check( 'two embeds of one form get different ids', Tack_General_Forms::iframe_html( 'https://tackquote.com/f/a/b?embed=1', 'x' ) !== Tack_General_Forms::iframe_html( 'https://tackquote.com/f/a/b?embed=1', 'x' ) );

// ── shortcode and block ─────────────────────────────────────────────────────
class Tack_Test_General_Forms_Client extends Tack_Api_Client {
	/** @var string */
	public $base = 'https://api.tackquote.com/v1';
	/** @var int */
	public $requests = 0;
	/** @var mixed */
	public $answer = array( 'forms' => array() );
	/** @var array */
	public $paths = array();
	/** @return string */
	public function api_base() {
		return $this->base;
	}
	/**
	 * @param string $method  Method.
	 * @param string $path    Path.
	 * @param mixed  $body    Body.
	 * @param mixed  $timeout Timeout.
	 * @param array  $headers Headers.
	 * @return mixed
	 */
	public function request( $method, $path, $body = null, $timeout = null, $headers = array() ) {
		$this->requests++;
		$this->paths[] = $method . ' ' . $path;
		return $this->answer;
	}
}

$gf_client = new Tack_Test_General_Forms_Client();
$gf        = new Tack_General_Forms( $gf_client );

tack_test_reset_transients();
tack_test_set_option( Tack_General_Forms::OPTION_WORKSPACES, array( 'acme' ) );
$GLOBALS['TACK_CAPS'] = array();
$gf_out               = $gf->shortcode( array( 'id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'url' => 'https://tackquote.com/f/acme/contact-us?embed=1', 'title' => 'Contact' ) );
check( 'the shortcode frames a valid link', false !== strpos( $gf_out, '<iframe src="https://tackquote.com/f/acme/contact-us?embed=1"' ) );
check( 'rendering the shortcode never asks TackQuote', 0 === $gf_client->requests );
check( 'a refused link renders nothing for a shopper', '' === $gf->shortcode( array( 'url' => 'https://evil.example/f/acme/contact-us?embed=1' ) ) );
check( 'a shortcode with no link renders nothing for a shopper', '' === $gf->shortcode( array() ) );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts' );
$gf_note              = $gf->shortcode( array( 'url' => 'https://evil.example/f/acme/contact-us?embed=1' ) );
check( 'a refused link shows editors why, without framing it', false !== strpos( $gf_note, 'is not shown' ) && false === strpos( $gf_note, '<iframe' ) && false === strpos( $gf_note, 'evil.example' ) );
$GLOBALS['TACK_CAPS'] = array();
$gf_block             = $gf->render_block( array( 'formId' => 'x', 'formName' => 'Quote <b>', 'embedUrl' => 'https://tackquote.com/f/acme/contact-us?embed=1' ) );
check( 'the block frames its saved link with the escaped name', false !== strpos( $gf_block, '<iframe' ) && 1 === preg_match( '/title="Quote[^"<>]*"/', $gf_block ) && false === strpos( $gf_block, '<b>' ), $gf_block );
check( 'the block refuses a saved link of the wrong shape', '' === $gf->render_block( array( 'embedUrl' => 'https://tackquote.com/f/acme/contact-us?embed=1&next=evil' ) ) );
check( 'the shortcode is registered as tackquote_form', 'tackquote_form' === Tack_General_Forms::SHORTCODE );
// W1: only this store's workspace, as named by the last list read.
check( 'a link into another TackQuote workspace renders nothing', '' === $gf->shortcode( array( 'url' => 'https://tackquote.com/f/other/contact-us?embed=1' ) ) );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts', 'manage_woocommerce' );
$gf_other             = $gf->shortcode( array( 'url' => 'https://tackquote.com/f/other/contact-us?embed=1' ) );
check( 'a well-formed link into a workspace absent from a non-empty known list gets the "not one TackQuote issued" line, never the Settings hint', false !== strpos( $gf_other, 'not one TackQuote issued' ) && false === strpos( $gf_other, 'Forms once' ) && false === strpos( $gf_other, '<iframe' ), $gf_other );
$GLOBALS['TACK_CAPS'] = array();
tack_test_set_option( Tack_General_Forms::OPTION_WORKSPACES, array() );
check( 'with no workspace known yet, a saved link renders nothing', '' === $gf->shortcode( array( 'url' => 'https://tackquote.com/f/acme/contact-us?embed=1' ) ) );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts' );
$gf_first = $gf->shortcode( array( 'url' => 'https://tackquote.com/f/acme/contact-us?embed=1' ) );
check( 'with no workspace known yet, an editor without store settings is not sent to a page they cannot open', false === strpos( $gf_first, 'open TackQuote → Settings → Forms once, so' ) && false !== strpos( $gf_first, 'ask a store manager' ) && false === strpos( $gf_first, '<iframe' ), $gf_first );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts', 'manage_woocommerce' );
$gf_first = $gf->shortcode( array( 'url' => 'https://tackquote.com/f/acme/contact-us?embed=1' ) );
check( 'with no workspace known yet, a store manager is told to open Settings → Forms once', false !== strpos( $gf_first, 'open TackQuote → Settings → Forms once' ) && false === strpos( $gf_first, '<iframe' ), $gf_first );
$gf_bad = $gf->shortcode( array( 'url' => 'https://evil.example/f/acme/contact-us?embed=1' ) );
check( 'with no workspace known yet, a malformed link still gets the "not one TackQuote issued" line, not the Settings hint', false !== strpos( $gf_bad, 'not one TackQuote issued' ) && false === strpos( $gf_bad, 'Settings → Forms once' ), $gf_bad );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts' );
$gf_bad = $gf->shortcode( array( 'url' => 'https://tackquote.com/f/acme/contact-us?embed=1&next=x' ) );
check( 'with no workspace known yet, a malformed link for an editor gets the "not one TackQuote issued" line', false !== strpos( $gf_bad, 'not one TackQuote issued' ) && false === strpos( $gf_bad, 'Forms once' ), $gf_bad );
$GLOBALS['TACK_CAPS'] = array();
tack_test_set_option( Tack_General_Forms::OPTION_WORKSPACES, array( 'acme' ) );

// ── the list: route, cleaning, cache, errors ────────────────────────────────
tack_test_reset_transients();
$gf_client->answer = array(
	'forms' => array(
		array( 'id' => '0F8FAD5B-D9CB-469F-A165-70867728950E', 'name' => 'Contact <b>us</b>', 'slug' => 'contact-us', 'embedUrl' => 'https://tackquote.com/f/acme/contact-us?embed=1' ),
		array( 'id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'name' => 'Bad host', 'slug' => 'x', 'embedUrl' => 'https://evil.example/f/acme/x?embed=1' ),
		array( 'id' => 'not-a-uuid', 'name' => 'Bad id', 'slug' => 'y', 'embedUrl' => 'https://tackquote.com/f/acme/y?embed=1' ),
		'junk',
	),
);
$gf_list = $gf_client->get_general_forms();
check( 'the list is asked from /integrations/woocommerce/general-forms', array( 'GET /integrations/woocommerce/general-forms' ) === $gf_client->paths, implode( ',', $gf_client->paths ) );
check( 'only entries with a valid id and link are kept', is_array( $gf_list ) && 1 === count( $gf_list ) && '0f8fad5b-d9cb-469f-a165-70867728950e' === $gf_list[0]['id'], json_encode( $gf_list ) );
check( 'a kept entry carries the rebuilt link, slug and a tag-free name', is_array( $gf_list ) && 'https://tackquote.com/f/acme/contact-us?embed=1' === $gf_list[0]['embedUrl'] && 'contact-us' === $gf_list[0]['slug'] && 'Contact us' === $gf_list[0]['name'] );
$gf_client->get_general_forms();
check( 'a second read within five minutes does not ask again', 1 === $gf_client->requests );
check( 'the list read records this store\'s workspace', array( 'acme' ) === get_option( Tack_General_Forms::OPTION_WORKSPACES ) );
// W1: with the list kept, a shortcode resolves by id and ignores its url.
tack_test_set_option( 'tack_quotes_api_key', (string) get_option( 'tack_quotes_api_key', '' ) );
$gf_by_id = $gf->shortcode( array( 'id' => '0F8FAD5B-D9CB-469F-A165-70867728950E', 'url' => 'https://evil.example/f/acme/contact-us?embed=1' ) );
check( 'with the list kept, the id decides the link and the url is ignored', false !== strpos( $gf_by_id, 'src="https://tackquote.com/f/acme/contact-us?embed=1"' ), $gf_by_id );
$gf_requests_before = $gf_client->requests;
$gf->shortcode( array( 'id' => '0f8fad5b-d9cb-469f-a165-70867728950e' ) );
check( 'resolving by id never asks TackQuote', $gf_requests_before === $gf_client->requests );
$gf_client->get_general_forms( true );
check( 'a forced read asks again', 2 === $gf_client->requests );
check( 'the shortcode for a listed form carries id, link and name', '[tackquote_form id="0f8fad5b-d9cb-469f-a165-70867728950e" url="https://tackquote.com/f/acme/contact-us?embed=1" title="Contact us"]' === Tack_General_Forms::shortcode_for( $gf_list[0] ) );

tack_test_reset_transients();
$gf_client->answer = new WP_Error( 'tack_http_401', 'Unauthorized', array( 'status' => 401, 'json' => true, 'code' => '' ) );
$gf_err            = $gf_client->get_general_forms();
check( 'a 401 is returned as an error, not an empty list', is_wp_error( $gf_err ) );
check( 'a 401 reads like the connection test', false !== strpos( Tack_Api_Client::general_forms_error_message( $gf_err ), 'TackQuote rejected this API key' ) );
check( 'a failure is not kept', 2 === ( function () use ( $gf_client ) {
	$gf_client->requests = 0;
	$gf_client->get_general_forms();
	$gf_client->get_general_forms();
	return $gf_client->requests;
} )() );
$gf_scope = new WP_Error( 'tack_http_403', 'Forbidden', array( 'status' => 403, 'json' => true, 'code' => 'insufficient_scope', 'requiredScopes' => array( 'forms:read' ) ) );
check( 'a missing scope is named', false !== strpos( Tack_Api_Client::general_forms_error_message( $gf_scope ), 'forms:read' ) );
check( 'a server without the route says so', false !== strpos( Tack_Api_Client::general_forms_error_message( new WP_Error( 'tack_http_404', 'x', array( 'status' => 404 ) ) ), 'does not list General forms yet' ) );
$gf_client->answer = array( 'unexpected' => true );
check( 'an answer without a forms list is an error', is_wp_error( $gf_client->get_general_forms( true ) ) );

// The REST route answers editors only.
if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * @param string $ns    Namespace.
	 * @param string $route Route.
	 * @param array  $args  Args.
	 */
	function register_rest_route( $ns, $route, $args ) {
		$GLOBALS['TACK_REST_ROUTES'][ $ns . $route ] = $args;
	}
}
$gf->register_rest_route();
$gf_route = $GLOBALS['TACK_REST_ROUTES']['tackquote/v1/general-forms'] ?? null;
$GLOBALS['TACK_CAPS'] = array();
check( 'the REST list refuses a visitor who cannot edit posts', is_array( $gf_route ) && false === call_user_func( $gf_route['permission_callback'] ) );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts' );
check( 'the REST list answers an editor', is_array( $gf_route ) && true === call_user_func( $gf_route['permission_callback'] ) );
// W2: a forced read by a non-manager at most once in 30 seconds; a manager always.
tack_test_reset_transients();
$GLOBALS['TACK_CAPS'] = array( 'edit_posts' );
check( 'a non-manager may force one read', true === Tack_General_Forms::may_force_read() );
check( 'a second forced read within 30 s is refused for a non-manager', false === Tack_General_Forms::may_force_read() );
$GLOBALS['TACK_CAPS'] = array( 'edit_posts', 'manage_woocommerce' );
check( 'a store manager may always force a read', true === Tack_General_Forms::may_force_read() && true === Tack_General_Forms::may_force_read() );
$GLOBALS['TACK_CAPS'] = array();
$gf_rest              = $gf_client;
$gf_rest->answer      = array( 'forms' => array() );
$gf_rest_answer       = $gf->rest_list( array() );
check( 'the REST list answers {forms: []}', array( 'forms' => array() ) === $gf_rest_answer, json_encode( $gf_rest_answer ) );
$GLOBALS['TACK_CAPS'] = array();
