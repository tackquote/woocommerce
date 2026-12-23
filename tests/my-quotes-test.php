<?php
/**
 * Tests for Tack_My_Quotes, the My Account "Quotes" tab (1.19.0), and
 * Tack_Api_Client::get_my_quotes().
 *
 * What is pinned, and why each one matters:
 *
 *   · The request names the SIGNED-IN account (its email and WordPress user id)
 *     and nothing from the request: a customer can only ever see their own list.
 *   · Every server-provided string is escaped, and a non-https link is dropped.
 *   · Every failure (TackQuote down, a key without storefront:read, an unknown answer)
 *     shows one friendly sentence and no detail from the error.
 *   · `unlinked`, an empty list, paging forward and back to the newest page.
 *   · Nothing is cached: two renders make two requests.
 *   · The tab ships off; the endpoint is registered for the activation flush.
 *
 * Required by tests/run.php after storefront-forms-test.php (Tack_Test_Forms_Client,
 * tack_test_api_error()); uses its check().
 *
 * @package TackQuotes
 */

if ( ! function_exists( 'wp_date' ) ) {
	/**
	 * Core's wp_date(), reduced to what the tab uses.
	 *
	 * @param string            $format    Format.
	 * @param int               $timestamp Timestamp.
	 * @param DateTimeZone|null $timezone  Zone (site zone = UTC in tests).
	 * @return string
	 */
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		$d = new DateTime( '@' . (int) $timestamp );
		$d->setTimezone( $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone( 'UTC' ) );
		return $d->format( $format );
	}
}
if ( ! function_exists( 'determine_locale' ) ) {
	/** @return string */
	function determine_locale() {
		return 'de_DE';
	}
}

require_once TACK_QUOTES_DIR . 'includes/class-tack-my-quotes.php';

$tack_mq_listed = array(
	'status'     => 'listed',
	'quotes'     => array(
		array(
			'number'         => 'Q-000123',
			'state'          => 'awaiting_response',
			'total'          => '1234.50',
			'currency'       => 'EUR',
			'totalFormatted' => '1.234,50 €',
			'createdAt'      => '2026-12-20T10:00:00.000Z',
			'expiresAt'      => '2027-01-19',
			'link'           => array(
				'kind' => 'quote',
				'url'  => 'https://portal.example/p/tok1',
			),
		),
		array(
			'number'         => '<script>alert(1)</script>',
			'state'          => 'expired',
			'total'          => '10.00',
			'currency'       => 'USD',
			'totalFormatted' => '<b>$10.00</b>',
			'createdAt'      => '2026-11-01T00:00:00.000Z',
			'expiresAt'      => null,
			'link'           => array(
				'kind' => 'sign_in',
				'url'  => 'https://portal.example/login',
			),
		),
		array(
			'number'    => 'Q-000099',
			'state'     => 'some_future_state',
			'total'     => '5.00',
			'currency'  => 'USD',
			'createdAt' => '2026-10-01T00:00:00.000Z',
			'link'      => array(
				'kind' => 'quote',
				'url'  => 'javascript:alert(1)',
			),
		),
	),
	'nextCursor' => 'MjAyNi0xMC0wMVQwMDowMDowMC4wMDBafGFiYw',
);

$GLOBALS['TACK_LOGGED_IN']       = true;
$GLOBALS['TACK_USER_EMAIL']      = 'buyer@example.com';
$GLOBALS['TACK_CURRENT_USER_ID'] = 42;
delete_transient( Tack_Api_Client::V1_MISSING_TRANSIENT );

// ── The request names the signed-in account, never a request value ──────────────
$_GET['buyerEmail']      = 'victim@example.com';
$_GET['buyerExternalId'] = '7';
$tack_mq_client          = new Tack_Test_Forms_Client( array( '/storefront/v1/my-quotes' => $tack_mq_listed ) );
$tack_mq_html            = ( new Tack_My_Quotes( $tack_mq_client ) )->render( '' );
unset( $_GET['buyerEmail'], $_GET['buyerExternalId'] );
$tack_mq_path = (string) ( $tack_mq_client->paths()[0] ?? '' );
parse_str( (string) wp_parse_url( $tack_mq_path, PHP_URL_QUERY ), $tack_mq_q );
check( 'my-quotes: one GET to /storefront/v1/my-quotes', 1 === count( $tack_mq_client->sent ) && 'GET' === $tack_mq_client->sent[0]['method'] && 0 === strpos( $tack_mq_path, '/storefront/v1/my-quotes?' ), $tack_mq_path );
check( 'my-quotes: buyerEmail is the signed-in account\'s own address', 'buyer@example.com' === ( $tack_mq_q['buyerEmail'] ?? '' ), $tack_mq_path );
check( 'my-quotes: buyerExternalId is the signed-in WordPress user id', '42' === ( $tack_mq_q['buyerExternalId'] ?? '' ), $tack_mq_path );
check( 'my-quotes: limit 20 and the shopper locale as BCP 47', '20' === ( $tack_mq_q['limit'] ?? '' ) && 'de-DE' === ( $tack_mq_q['locale'] ?? '' ), $tack_mq_path );
check( 'my-quotes: no cursor on the first page', ! isset( $tack_mq_q['cursor'] ), $tack_mq_path );
check( 'my-quotes: the key travels in X-Api-Key only (Authorization removed)', array_key_exists( 'Authorization', $tack_mq_client->sent[0]['headers'] ) && null === $tack_mq_client->sent[0]['headers']['Authorization'] );

// ── Rendering ────────────────────────────────────────────────────────────────────
check( 'my-quotes: the quote number is shown', false !== strpos( $tack_mq_html, 'Q-000123' ) );
check( 'my-quotes: the formatted total is shown', false !== strpos( $tack_mq_html, '1.234,50 €' ) );
check( 'my-quotes: the buyer-facing state label is shown', false !== strpos( $tack_mq_html, 'Awaiting your response' ) && false !== strpos( $tack_mq_html, 'Expired' ) );
check( 'my-quotes: dates in the site format (valid-until never shifted)', false !== strpos( $tack_mq_html, '2026-12-20' ) && false !== strpos( $tack_mq_html, '2027-01-19' ) );
check( 'my-quotes: server strings are escaped (no raw script or markup)', false === strpos( $tack_mq_html, '<script>' ) && false === strpos( $tack_mq_html, '<b>' ) && false !== strpos( $tack_mq_html, '&lt;script&gt;' ) );
check( 'my-quotes: the quote link opens in a new tab, noopener', false !== strpos( $tack_mq_html, 'href="https://portal.example/p/tok1" target="_blank" rel="noopener noreferrer">View quote</a>' ) );
check( 'my-quotes: an expired link reads "Sign in to view"', false !== strpos( $tack_mq_html, '>Sign in to view</a>' ) );
check( 'my-quotes: a non-https link is dropped', false === strpos( $tack_mq_html, 'javascript:' ) );
check( 'my-quotes: an unknown state shows no raw machine value', false === strpos( $tack_mq_html, 'some_future_state' ) );
check( 'my-quotes: "Older quotes" carries the next cursor', false !== strpos( $tack_mq_html, 'tq_cursor=MjAyNi0xMC0wMVQwMDowMDowMC4wMDBafGFiYw' ) && false !== strpos( $tack_mq_html, '>Older quotes</a>' ) );
check( 'my-quotes: no "Newest quotes" link on the first page', false === strpos( $tack_mq_html, 'Newest quotes' ) );
check( 'my-quotes: the output survives the tab\'s wp_kses allowlist unchanged', wp_kses( $tack_mq_html, Tack_My_Quotes::allowed_html() ) === $tack_mq_html );

// ── Paging forward ───────────────────────────────────────────────────────────────
$tack_mq_last   = array(
	'status'     => 'listed',
	'quotes'     => array( $tack_mq_listed['quotes'][0] ),
	'nextCursor' => null,
);
$tack_mq_client = new Tack_Test_Forms_Client( array( '/storefront/v1/my-quotes' => $tack_mq_last ) );
$tack_mq_html   = ( new Tack_My_Quotes( $tack_mq_client ) )->render( 'MjAyNi0xMC0wMVQwMDowMDowMC4wMDBafGFiYw' );
check( 'my-quotes: page 2 sends the cursor', false !== strpos( (string) $tack_mq_client->paths()[0], 'cursor=MjAyNi0xMC0wMVQwMDowMDowMC4wMDBafGFiYw' ) );
check( 'my-quotes: the last page has "Newest quotes" and no "Older quotes"', false !== strpos( $tack_mq_html, 'Newest quotes' ) && false === strpos( $tack_mq_html, 'Older quotes' ) );

// ── A malformed cursor is dropped before it leaves the store ─────────────────────
check( 'my-quotes: a cursor with other characters is dropped', '' === Tack_My_Quotes::clean_cursor( 'abc&limit=50' ) && '' === Tack_My_Quotes::clean_cursor( str_repeat( 'a', 201 ) ) && 'ab-_9' === Tack_My_Quotes::clean_cursor( 'ab-_9' ) );
$_GET['tq_cursor'] = '../../x?y=1';
check( 'my-quotes: the request cursor is shape-checked', '' === Tack_My_Quotes::cursor_from_request() );
unset( $_GET['tq_cursor'] );

// ── Empty, unlinked and every failure ────────────────────────────────────────────
$tack_mq_cases = array(
	'empty list'          => array(
		array(
			'status'     => 'listed',
			'quotes'     => array(),
			'nextCursor' => null,
		),
		'You have no quotes yet.',
	),
	'unlinked'            => array(
		array(
			'status' => 'unlinked',
			'reason' => 'customer_not_linked',
		),
		'once your account is linked',
	),
	'TackQuote down'      => array( new WP_Error( 'tack_unreachable', 'cURL error 28: secret-host timed out' ), 'Quotes are unavailable right now.' ),
	'scope missing (403)' => array( tack_test_api_error( 403, 'API key lacks required scope: storefront:read', true, array( 'storefront:read' ) ), 'Quotes are unavailable right now.' ),
	'server 500'          => array( tack_test_api_error( 500, 'Internal server error stack trace' ), 'Quotes are unavailable right now.' ),
	'anonymous'           => array( array( 'status' => 'anonymous' ), 'Quotes are unavailable right now.' ),
	'unknown shape'       => array( array( 'quotes' => 'nope' ), 'Quotes are unavailable right now.' ),
);
foreach ( $tack_mq_cases as $tack_mq_name => $tack_mq_case ) {
	delete_transient( Tack_Api_Client::V1_MISSING_TRANSIENT );
	$tack_mq_html = ( new Tack_My_Quotes( new Tack_Test_Forms_Client( array( '/storefront/v1/my-quotes' => $tack_mq_case[0] ) ) ) )->render( '' );
	check( 'my-quotes: ' . $tack_mq_name . ' shows "' . $tack_mq_case[1] . '"', false !== strpos( $tack_mq_html, $tack_mq_case[1] ), $tack_mq_html );
	check( 'my-quotes: ' . $tack_mq_name . ' shows no table and no error detail', false === strpos( $tack_mq_html, '<table' ) && false === strpos( $tack_mq_html, 'secret-host' ) && false === strpos( $tack_mq_html, 'storefront:read' ) && false === strpos( $tack_mq_html, 'stack trace' ) );
}

// A server with no v1 routes (404) fails closed too.
delete_transient( Tack_Api_Client::V1_MISSING_TRANSIENT );
$tack_mq_html = ( new Tack_My_Quotes( new Tack_Test_Forms_Client( array() ) ) )->render( '' );
check( 'my-quotes: a server without the route shows the friendly sentence', false !== strpos( $tack_mq_html, 'Quotes are unavailable right now.' ) );
// 1.19.0: a 404 on my-quotes switches off only the tab, never every v1 read.
check( 'my-quotes: a 404 does not mark the v1 routes missing (price-access keeps working)', false === get_transient( Tack_Api_Client::V1_MISSING_TRANSIENT ) );
$tack_mq_client = new Tack_Test_Forms_Client( array() );
( new Tack_My_Quotes( $tack_mq_client ) )->render( '' );
( new Tack_My_Quotes( $tack_mq_client ) )->render( '' );
check( 'my-quotes: after a 404 the next render asks TackQuote again (nothing remembered)', 2 === count( $tack_mq_client->sent ), $tack_mq_client->sent );
delete_transient( Tack_Api_Client::V1_MISSING_TRANSIENT );

// ── Signed out: no request at all ────────────────────────────────────────────────
$GLOBALS['TACK_LOGGED_IN'] = false;
$tack_mq_client            = new Tack_Test_Forms_Client( array( '/storefront/v1/my-quotes' => $tack_mq_listed ) );
$tack_mq_html              = ( new Tack_My_Quotes( $tack_mq_client ) )->render( '' );
check( 'my-quotes: a signed-out visitor triggers no request', array() === $tack_mq_client->sent && false !== strpos( $tack_mq_html, 'Quotes are unavailable right now.' ) );
$GLOBALS['TACK_LOGGED_IN'] = true;

// ── Nothing cached ───────────────────────────────────────────────────────────────
$tack_mq_client = new Tack_Test_Forms_Client( array( '/storefront/v1/my-quotes' => $tack_mq_listed ) );
$tack_mq_tab    = new Tack_My_Quotes( $tack_mq_client );
$tack_mq_tab->render( '' );
$tack_mq_tab->render( '' );
check( 'my-quotes: two renders make two requests (no per-user cache)', 2 === count( $tack_mq_client->sent ) );
/**
 * PHP source with every comment removed (token_get_all), so a scan reads code only.
 *
 * @param string $file Path.
 * @return string
 */
function tack_mq_code_only( $file ) {
	$out = '';
	foreach ( token_get_all( (string) file_get_contents( $file ) ) as $t ) {
		if ( is_array( $t ) && ( T_COMMENT === $t[0] || T_DOC_COMMENT === $t[0] ) ) {
			continue;
		}
		$out .= is_array( $t ) ? $t[1] : $t;
	}
	return $out;
}
$tack_mq_code = tack_mq_code_only( TACK_QUOTES_DIR . 'includes/class-tack-my-quotes.php' );
check( 'my-quotes: the class code never touches a cache API (positive control: it calls get_my_quotes)', 0 === preg_match( '/transient|wp_cache_|Tack_Storefront_Cache/', $tack_mq_code ) && false !== strpos( $tack_mq_code, '->get_my_quotes(' ) );

// ── Menu, switch, endpoint ───────────────────────────────────────────────────────
$tack_mq_items = array(
	'dashboard'       => 'Dashboard',
	'orders'          => 'Orders',
	'edit-account'    => 'Account details',
	'customer-logout' => 'Log out',
);
update_option( Tack_My_Quotes::OPTION_ENABLED, 'no' );
check( 'my-quotes: tab off by default leaves the menu unchanged', $tack_mq_items === ( new Tack_My_Quotes( $tack_mq_client ) )->account_menu_items( $tack_mq_items ) );
ob_start();
( new Tack_My_Quotes( $tack_mq_client ) )->endpoint();
check( 'my-quotes: the endpoint prints nothing while the tab is off', '' === ob_get_clean() );
update_option( Tack_My_Quotes::OPTION_ENABLED, 'yes' );
check( 'my-quotes: switched on, "Quotes" sits right after "Orders"', array( 'dashboard', 'orders', 'my-quotes', 'edit-account', 'customer-logout' ) === array_keys( ( new Tack_My_Quotes( $tack_mq_client ) )->account_menu_items( $tack_mq_items ) ) );
check( 'my-quotes: with no Orders item it goes before "Log out"', array( 'dashboard', 'my-quotes', 'customer-logout' ) === array_keys( ( new Tack_My_Quotes( $tack_mq_client ) )->account_menu_items( array( 'dashboard' => 'Dashboard', 'customer-logout' => 'Log out' ) ) ) );
update_option( Tack_My_Quotes::OPTION_ENABLED, 'no' );
check( 'my-quotes: the query var is added for WooCommerce', 'my-quotes' === ( Tack_My_Quotes::add_query_vars( array() )['my-quotes'] ?? '' ) );
$GLOBALS['TACK_REWRITE_ENDPOINTS'] = array();
Tack_My_Quotes::register_endpoints();
check( 'my-quotes: the endpoint is registered for EP_ROOT | EP_PAGES', ( EP_ROOT | EP_PAGES ) === ( $GLOBALS['TACK_REWRITE_ENDPOINTS']['my-quotes'] ?? null ) );
$tack_mq_quotes_src = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-quotes.php' );
check( 'my-quotes: activation registers the endpoint before the flush and ships the tab off', false !== strpos( $tack_mq_quotes_src, "Tack_My_Quotes::register_endpoints();\n\t\tflush_rewrite_rules();" ) && false !== strpos( $tack_mq_quotes_src, "add_option( Tack_My_Quotes::OPTION_ENABLED, 'no' );" ) );
check( 'my-quotes: the class code never flushes rewrite rules (activation does)', false === strpos( $tack_mq_code, 'flush_rewrite_rules' ) );
check( 'my-quotes: uninstall deletes the switch', false !== strpos( (string) file_get_contents( TACK_QUOTES_DIR . 'uninstall.php' ), "'tack_quotes_enable_my_quotes_tab'" ) );

$GLOBALS['TACK_LOGGED_IN']  = false;
$GLOBALS['TACK_USER_EMAIL'] = '';
unset( $GLOBALS['TACK_CURRENT_USER_ID'] );
