<?php
/**
 * 1.18.0: storefront quote rules from TackQuote.
 *
 * What the plugin asks (key, product, categories, asserted buyer), what each
 * answer enforces (add to cart, Blocks, cart/checkout, product page), and that
 * every failure keeps the current behaviour.
 *
 * Mutations (each went red, then was restored):
 *   W11 rule_for: ignore `quoteRulesLive: false`            -> "no live rule: nothing is asked" red
 *   W12 rule_for: no breaker after a failure                -> "the breaker holds every product" red
 *   W13 rule_for: no last-known answer on a failure         -> "an outage keeps a quote-only product closed" red
 *   W14 rule_for: keep the user id for an unasserted buyer  -> "every guest shares one key" red
 *   W15 category_ids: no ancestors                          -> "ancestors are sent" red
 *   W16 category_ids: cut at 50 instead of sending none     -> "more than 50: no list" red
 *   W17 store_api_cart_errors: add no error                 -> "the Blocks checkout is refused" red
 *   W18 price_html: ask from a listing card                 -> "a listing card never asks" red
 *   W20 rule_for: no last-known answer while the ping is failed -> "a failed ping keeps a quote-only product closed" red
 *   W21 refresh_quote_rules_live: wipe caps on failure     -> "a failed re-read keeps the capability list" red
 *   W22 quote_rules_live: ping inline in the request       -> "a stale flag is re-read by WP-Cron" red
 *   W19 rule_for: memoise a listing card's cache-only read  -> "once looked up, a listing card hides the price" red
 *
 * Included by tests/run.php. Uses check() from there.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_get_post_terms' ) ) {
	/** @param int $id Id. @param string $tax Taxonomy. @param array $args Args. @return array */
	function wp_get_post_terms( $id, $tax, $args = array() ) {
		return isset( $GLOBALS['TACK_QR_TERMS'][ (int) $id ] ) ? $GLOBALS['TACK_QR_TERMS'][ (int) $id ] : array();
	}
}
if ( ! function_exists( 'get_ancestors' ) ) {
	/** @param int $id Id. @param string $type Object type. @param string $rt Resource type. @return int[] */
	function get_ancestors( $id, $type = '', $rt = '' ) {
		return isset( $GLOBALS['TACK_QR_ANCESTORS'][ (int) $id ] ) ? $GLOBALS['TACK_QR_ANCESTORS'][ (int) $id ] : array();
	}
}
if ( ! function_exists( 'wc_get_product' ) ) {
	/** @param int $id Id. @return object|false */
	function wc_get_product( $id ) {
		return isset( $GLOBALS['TACK_TEST_PRODUCTS'][ (int) $id ] ) ? $GLOBALS['TACK_TEST_PRODUCTS'][ (int) $id ] : false;
	}
}

/** A product with the three methods the class reads. */
class Tack_QR_Product {
	public $id;
	public $parent;
	public function __construct( $id, $parent = 0 ) {
		$this->id     = $id;
		$this->parent = $parent;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_parent_id() {
		return $this->parent;
	}
	public function get_name() {
		return 'Bolt ' . $this->id;
	}
}

/** Records the requests and answers what the test says. */
class Tack_QR_Client {
	public $caps    = array( 'quote_rules' );
	public $answer  = array( 'status' => 'ok', 'action' => null, 'source' => 'default' );
	public $calls   = array();
	public $live    = null;
	public $failed  = '';
	public function last_ping_failure() {
		return $this->failed;
	}
	public function supports( $cap ) {
		return in_array( $cap, $this->caps, true );
	}
	public function quote_rules_live() {
		return $this->live;
	}
	public function request( $method, $path, $body = null, $timeout = null, $headers = array() ) {
		$this->calls[] = compact( 'method', 'path', 'timeout', 'headers' );
		return $this->answer;
	}
}

/** A fresh class + client, nothing cached. */
function tack_qr_fresh( $answer = null ) {
	$GLOBALS['TACK_TRANSIENTS'] = array();
	$GLOBALS['TACK_NOTICES']    = array();
	$client                     = new Tack_QR_Client();
	if ( null !== $answer ) {
		$client->answer = $answer;
	}
	return array( new Tack_Quote_Rules( $client ), $client );
}

$GLOBALS['TACK_LOGGED_IN']   = false;
$GLOBALS['TACK_QR_TERMS']    = array( 41 => array( 15, 12, 12 ) );
$product                     = new Tack_QR_Product( 41 );
$variation                   = new Tack_QR_Product( 42, 41 );
$GLOBALS['TACK_TEST_PRODUCTS'][41] = $product;
$GLOBALS['TACK_TEST_PRODUCTS'][42] = $variation;
$quote_only                  = array( 'status' => 'ok', 'action' => 'quote_only', 'source' => 'collection', 'minQuantity' => null, 'minValue' => null );

// ── The request ─────────────────────────────────────────────────────────────
list( $rules, $client ) = tack_qr_fresh( $quote_only );
$rules->rule_for( $variation );
$call = isset( $client->calls[0] ) ? $client->calls[0] : array( 'path' => '', 'headers' => array(), 'timeout' => 0 );
check( 'asks the parent product with its sorted, unique categories', '/storefront/v1/quote-rules?product=41&categories=12%2C15' === $call['path'], $call['path'] );
check( 'a guest sends no buyer', false === strpos( $call['path'], 'buyerEmail' ) );
check( 'the key goes in X-Api-Key only', array_key_exists( 'Authorization', $call['headers'] ) && null === $call['headers']['Authorization'] );
check( 'a short timeout', Tack_Quote_Rules::TIMEOUT === $call['timeout'] );
$rules->rule_for( $variation );
check( 'a second read in the same request is not asked again', 1 === count( $client->calls ) );

list( $rules, $client ) = tack_qr_fresh();
$client->caps = array();
check( 'a server without the capability is never asked', null === $rules->rule_for( $product ) && 0 === count( $client->calls ) );

// ── Enforcement ─────────────────────────────────────────────────────────────
list( $rules ) = tack_qr_fresh( $quote_only );
check( 'add to cart refuses a quote-only product', false === $rules->validate_add_to_cart( true, 41, 1 ) );
check( 'with a notice that names it', isset( $GLOBALS['TACK_NOTICES'][0] ) && false !== strpos( $GLOBALS['TACK_NOTICES'][0], 'Bolt 41' ) );
check( 'an earlier refusal is left alone', false === $rules->validate_add_to_cart( false, 41, 1 ) );
$threw = false;
try {
	$rules->validate_store_api_add_to_cart( $product );
} catch ( Exception $e ) {
	$threw = true;
}
check( 'the Blocks add to cart throws', $threw );

// check_cart: a quote-only line a cart already held is removed, with a notice.
$GLOBALS['TACK_CART_LINES']   = array( 'qo' => array( 'data' => $product ) );
$GLOBALS['TACK_CART_REMOVED'] = array();
$GLOBALS['TACK_NOTICES']      = array();
$rules->check_cart();
check( 'checkout drops a quote-only line the cart already held', array( 'qo' ) === $GLOBALS['TACK_CART_REMOVED'] && ! isset( $GLOBALS['TACK_CART_LINES']['qo'] ) );
check( 'and says why, naming it', isset( $GLOBALS['TACK_NOTICES'][0] ) && false !== strpos( $GLOBALS['TACK_NOTICES'][0], 'Bolt 41' ) );
list( $hp_rules )             = tack_qr_fresh( array( 'status' => 'ok', 'action' => 'hide_price' ) );
$GLOBALS['TACK_CART_LINES']   = array( 'hp' => array( 'data' => $product ) );
$GLOBALS['TACK_CART_REMOVED'] = array();
$hp_rules->check_cart();
check( 'a hide_price line stays in the cart (it stays purchasable)', array() === $GLOBALS['TACK_CART_REMOVED'] && isset( $GLOBALS['TACK_CART_LINES']['hp'] ) );
$GLOBALS['TACK_CART_LINES']   = array();
$GLOBALS['TACK_CART_REMOVED'] = array();

$GLOBALS['TACK_IS_PRODUCT']      = true;
$GLOBALS['TACK_QUERIED_OBJECT']  = 41;
check( 'the product page withdraws Add to cart', false === $rules->is_purchasable( true, $product ) );
$GLOBALS['TACK_QUERIED_OBJECT']  = 99;
check( 'a related-products card on another page is not asked', true === $rules->is_purchasable( true, $product ) );
$GLOBALS['TACK_IS_PRODUCT']      = false;

list( $rules ) = tack_qr_fresh( array( 'status' => 'ok', 'action' => 'hide_price' ) );
$GLOBALS['TACK_IS_PRODUCT']     = true;
$GLOBALS['TACK_QUERIED_OBJECT'] = 41;
check( 'hide_price replaces the price on the product page', false !== strpos( $rules->price_html( '<span>$10</span>', $product ), 'Price on request' ) );
check( 'hide_price does not refuse add to cart', true === $rules->validate_add_to_cart( true, 41, 1 ) );
$vdata = $rules->variation_data( array( 'display_price' => 10.0, 'display_regular_price' => 12.0, 'price_html' => '<span>$10</span>', 'sku' => 'B-42' ), $product, $variation );
check( 'hide_price: no price in the variation JSON', '' === $vdata['display_price'] && '' === $vdata['display_regular_price'] && false === strpos( $vdata['price_html'], '$10' ) && 'B-42' === $vdata['sku'] );
$ld = $rules->structured_data( array( 'name' => 'Bolt 41', 'offers' => array( array( 'price' => '10.00' ) ) ), $product );
check( 'hide_price: no offers (price) in the product JSON-LD', ! isset( $ld['offers'] ) && 'Bolt 41' === $ld['name'] );
$GLOBALS['TACK_QUERIED_OBJECT'] = 99;
$ld = $rules->structured_data( array( 'offers' => array() ), $product );
check( 'a listing\'s JSON-LD is not asked', isset( $ld['offers'] ) );
$GLOBALS['TACK_IS_PRODUCT'] = false;
$vdata = $rules->variation_data( array( 'display_price' => 10.0 ), $product, $variation );
check( 'the variation JSON is filtered off the product page too (get_variation AJAX)', '' === $vdata['display_price'] );

list( $rules ) = tack_qr_fresh( array( 'status' => 'ok', 'action' => null, 'source' => 'default' ) );
$vdata = $rules->variation_data( array( 'display_price' => 10.0 ), $product, $variation );
check( 'no rule: the variation JSON keeps its price', 10.0 === $vdata['display_price'] );

// ── Fail safe ───────────────────────────────────────────────────────────────
foreach ( array(
	'no rule'                   => array( 'status' => 'ok', 'action' => null, 'source' => 'default' ),
	'unknown'                   => array( 'status' => 'unknown' ),
	'unlinked'                  => array( 'status' => 'unlinked', 'reason' => 'shop_not_installed' ),
	'a non-ok status'           => array( 'status' => 'unknown', 'action' => 'quote_only' ),
	'an unknown action'         => array( 'status' => 'ok', 'action' => 'block_everything' ),
	'an error'                  => new WP_Error( 'http', 'timeout' ),
	'allow_purchase'            => array( 'status' => 'ok', 'action' => 'allow_purchase' ),
) as $label => $answer ) {
	list( $rules ) = tack_qr_fresh( $answer );
	check( "$label: add to cart unchanged", true === $rules->validate_add_to_cart( true, 41, 1 ) );
}
list( $rules, $client ) = tack_qr_fresh( new WP_Error( 'http', 'timeout' ) );
$rules->rule_for( $product );
$keys = array_keys( $GLOBALS['TACK_TRANSIENTS'] );
check( 'a failure is remembered briefly', 2 === count( $keys ) && 'unavailable' === $GLOBALS['TACK_TRANSIENTS'][ $keys[0] ] && isset( $GLOBALS['TACK_TRANSIENTS'][ Tack_Quote_Rules::DOWN_TRANSIENT ] ) );
check( 'the cache key carries no address', 0 === strpos( $keys[0], Tack_Quote_Rules::CACHE_PREFIX ) && false === strpos( $keys[0], '@' ) );

// ── Review S2: the ping flag, the breaker, one guest key ───────────────────
list( $rules, $client ) = tack_qr_fresh( $quote_only );
$client->live           = false;
check( 'no live rule: nothing is asked (W11)', null === $rules->rule_for( $product ) && 0 === count( $client->calls ) );
$client->live = true;
check( 'a live rule: asked as before', null !== $rules->rule_for( $product ) && 1 === count( $client->calls ) );

list( $rules, $client ) = tack_qr_fresh( new WP_Error( 'http', 'timeout' ) );
$rules->rule_for( $product );
$rules->rule_for( $variation );
$other = new Tack_QR_Product( 77 );
$rules->rule_for( $other );
check( 'the breaker holds every product after one failure (W12)', 1 === count( $client->calls ) );

$GLOBALS['TACK_LOGGED_IN'] = true;
$GLOBALS['TACK_USER_EMAIL'] = ''; // signed in, but no email TackQuote is told
list( $rules, $client )    = tack_qr_fresh( $quote_only );
$rules->rule_for( $product );
$signed_in_keys = array_keys( $GLOBALS['TACK_TRANSIENTS'] );
$GLOBALS['TACK_LOGGED_IN'] = false;
list( $rules, $client )    = tack_qr_fresh( $quote_only );
$rules->rule_for( $product );
check( 'every guest shares one key, signed in or not, while no buyer is asserted (W14)', array_keys( $GLOBALS['TACK_TRANSIENTS'] ) === $signed_in_keys );

// ── Review S1: the last-known answer ────────────────────────────────────────
list( $rules, $client ) = tack_qr_fresh( $quote_only );
$rules->rule_for( $product );
$last = array_filter( array_keys( $GLOBALS['TACK_TRANSIENTS'] ), function ( $k ) {
	return 0 === strpos( $k, Tack_Quote_Rules::LAST_KNOWN_PREFIX );
} );
check( 'an ok answer is kept as the last-known one', 1 === count( $last ) );
foreach ( array_keys( $GLOBALS['TACK_TRANSIENTS'] ) as $k ) {
	if ( 0 === strpos( $k, Tack_Quote_Rules::CACHE_PREFIX ) ) {
		unset( $GLOBALS['TACK_TRANSIENTS'][ $k ] ); // the short cache expired
	}
}
$down           = new Tack_Quote_Rules( $client );
$client->answer = new WP_Error( 'http', 'timeout' );
check( 'an outage keeps a quote-only product closed at add to cart (W13)', false === $down->validate_add_to_cart( true, 41, 1 ) );
$GLOBALS['TACK_CART_LINES']   = array( 'qo' => array( 'data' => $product ) );
$GLOBALS['TACK_CART_REMOVED'] = array();
$down->check_cart();
check( 'and at checkout (W13)', array( 'qo' ) === $GLOBALS['TACK_CART_REMOVED'] );
$GLOBALS['TACK_CART_LINES']   = array();
$GLOBALS['TACK_CART_REMOVED'] = array();
list( $rules, $client ) = tack_qr_fresh( new WP_Error( 'http', 'timeout' ) );
check( 'with no last-known answer an outage changes nothing', true === $rules->validate_add_to_cart( true, 41, 1 ) );
list( $rules, $client ) = tack_qr_fresh( array( 'status' => 'unknown' ) );
$rules->rule_for( $product );
$last = array_filter( array_keys( $GLOBALS['TACK_TRANSIENTS'] ), function ( $k ) {
	return 0 === strpos( $k, Tack_Quote_Rules::LAST_KNOWN_PREFIX );
} );
check( 'an unknown answer is never kept as the last-known one', 0 === count( $last ) );

// ── Review S6: ancestors, and no list over 50 ──────────────────────────────
$GLOBALS['TACK_QR_ANCESTORS'] = array( 15 => array( 7, 3 ) );
list( $rules, $client )       = tack_qr_fresh( $quote_only );
$rules->rule_for( $product );
check( 'ancestors are sent (W15)', '/storefront/v1/quote-rules?product=41&categories=3%2C7%2C12%2C15' === $client->calls[0]['path'], $client->calls[0]['path'] );
$GLOBALS['TACK_QR_ANCESTORS'] = array();
$GLOBALS['TACK_QR_TERMS'][90] = range( 1, Tack_Quote_Rules::MAX_CATEGORIES + 1 );
list( $rules, $client )       = tack_qr_fresh( $quote_only );
$rules->rule_for( new Tack_QR_Product( 90 ) );
check( 'more than 50: no list, so TackQuote reads it as unknown (W16)', '/storefront/v1/quote-rules?product=90' === $client->calls[0]['path'], $client->calls[0]['path'] );
check( 'a short list is still sent as a list', array( 12, 15 ) === Tack_Quote_Rules::category_ids( 41 ) );

// ── Review S7: the Store API cart ──────────────────────────────────────────
/** A WP_Error stand-in that records add(). */
class Tack_QR_Errors {
	public $codes = array();
	public function add( $code, $message ) {
		$this->codes[] = $code;
	}
}
/** A cart with get_cart(). */
class Tack_QR_Cart {
	public $lines;
	public function __construct( $lines ) {
		$this->lines = $lines;
	}
	public function get_cart() {
		return $this->lines;
	}
}
list( $rules ) = tack_qr_fresh( $quote_only );
$errors        = new Tack_QR_Errors();
$rules->store_api_cart_errors( $errors, new Tack_QR_Cart( array( 'qo' => array( 'data' => $product ) ) ) );
check( 'the Blocks checkout is refused while a quote-only line is held (W17)', array( 'tackquote_quote_only' ) === $errors->codes );
list( $rules ) = tack_qr_fresh( array( 'status' => 'ok', 'action' => 'hide_price' ) );
$errors        = new Tack_QR_Errors();
$rules->store_api_cart_errors( $errors, new Tack_QR_Cart( array( 'hp' => array( 'data' => $product ) ) ) );
check( 'a hide_price line does not refuse the Blocks checkout', array() === $errors->codes );

// ── Review S4: listing cards read the cache only ────────────────────────────
list( $rules, $client )         = tack_qr_fresh( array( 'status' => 'ok', 'action' => 'hide_price' ) );
$GLOBALS['TACK_IS_PRODUCT']     = false;
check( 'a listing card never asks (W18)', '<span>$10</span>' === $rules->price_html( '<span>$10</span>', $product ) && 0 === count( $client->calls ) );
$GLOBALS['TACK_IS_PRODUCT']     = true;
$GLOBALS['TACK_QUERIED_OBJECT'] = 41;
$rules->price_html( '<span>$10</span>', $product );
$GLOBALS['TACK_IS_PRODUCT']     = false;
$fresh_request                  = new Tack_Quote_Rules( $client );
check( 'once looked up, a listing card hides the price from the cache', false !== strpos( $fresh_request->price_html( '<span>$10</span>', $product ), 'Price on request' ) && 1 === count( $client->calls ) );

// ── Review W-S1: an outage that also fails the ping ────────────────────────
list( $rules, $client ) = tack_qr_fresh( $quote_only );
$rules->rule_for( $product ); // a last-known quote_only answer
foreach ( array_keys( $GLOBALS['TACK_TRANSIENTS'] ) as $k ) {
	if ( 0 === strpos( $k, Tack_Quote_Rules::CACHE_PREFIX ) ) {
		unset( $GLOBALS['TACK_TRANSIENTS'][ $k ] ); // the short cache expired, long after the 10-minute ping window
	}
}
$client->caps   = array(); // the failed ping wiped the capability list
$client->failed = 'failed';
$client->answer = new WP_Error( 'http', 'timeout' );
$calls_before   = count( $client->calls );
$down           = new Tack_Quote_Rules( $client );
check( 'a failed ping keeps a quote-only product closed at add to cart (W20)', false === $down->validate_add_to_cart( true, 41, 1 ) );
$GLOBALS['TACK_CART_LINES']   = array( 'qo' => array( 'data' => $product ) );
$GLOBALS['TACK_CART_REMOVED'] = array();
$down->check_cart();
check( 'and at checkout (W20)', array( 'qo' ) === $GLOBALS['TACK_CART_REMOVED'] );
check( 'and nothing is asked while the ping is failed', count( $client->calls ) === $calls_before );
$GLOBALS['TACK_CART_LINES']   = array();
$GLOBALS['TACK_CART_REMOVED'] = array();
$client->failed               = '';
$older                        = new Tack_Quote_Rules( $client );
check( 'a server that never listed the capability: nothing applies', true === $older->validate_add_to_cart( true, 41, 1 ) );

// The real client: a failed re-read never replaces the stored capability list.
tack_test_reset_transients();
tack_test_set_option( 'tack_quotes_api_key', 'tq_live_qr_refresh_key_1' );
$qr_fp = substr( hash( 'sha256', 'tq_live_qr_refresh_key_1' ), 0, 16 );
$GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::CAPABILITIES_TRANSIENT ] = array(
	'key'    => $qr_fp,
	'caps'   => array( 'quote_rules' ),
	'until'  => time() + DAY_IN_SECONDS,
	'latest' => '',
	'qrAt'   => time() - 3600,
	'qrLive' => true,
);
tack_test_attach_routes( array( '/ping' => array( 503, array( 'statusCode' => 503, 'message' => 'down' ) ) ) );
$GLOBALS['TACK_CRON'] = array();
$http_before          = $GLOBALS['TACK_HTTP_CALLS'];
$real                 = new Tack_Api_Client();
check( 'a stale flag is re-read by WP-Cron, not in the request (W22)', true === $real->quote_rules_live() && isset( $GLOBALS['TACK_CRON'][ Tack_Api_Client::QUOTE_RULES_LIVE_HOOK ] ) && $http_before === $GLOBALS['TACK_HTTP_CALLS'] );
$real->refresh_quote_rules_live();
$after = $GLOBALS['TACK_TRANSIENTS'][ Tack_Api_Client::CAPABILITIES_TRANSIENT ];
check( 'a failed re-read keeps the capability list (W21)', isset( $after['caps'] ) && array( 'quote_rules' ) === $after['caps'] && $real->supports( 'quote_rules' ) );
check( 'and stamps the read time, so the next try is ten minutes away', isset( $after['qrAt'] ) && ( time() - (int) $after['qrAt'] ) < 5 );
$GLOBALS['TACK_HTTP_RESPONDER'] = null;
delete_option( 'tack_quotes_api_key' );
