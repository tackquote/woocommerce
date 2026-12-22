<?php
/**
 * 1.18.0: storefront quote rules from TackQuote.
 *
 * What the plugin asks (key, product, categories, asserted buyer), what each
 * answer enforces (add to cart, Blocks, cart/checkout, product page), and that
 * every failure keeps the current behaviour.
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
	public function supports( $cap ) {
		return in_array( $cap, $this->caps, true );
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
check( 'a failure is remembered briefly', 1 === count( $keys ) && 'unavailable' === $GLOBALS['TACK_TRANSIENTS'][ $keys[0] ] );
check( 'the cache key carries no address', 0 === strpos( $keys[0], Tack_Quote_Rules::CACHE_PREFIX ) && false === strpos( $keys[0], '@' ) );
