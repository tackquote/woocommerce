<?php
/**
 * 1.21.0: the size and colour grid, and the cart priced as one order.
 *
 * Runs from tests/run.php after the product-type suite, whose doubles it extends. The
 * grid's own script is tested in tack (apps/web/src/widget-option-grid.spec.ts); here its
 * copy is pinned by hash. `php tests/mutation/option-grid.php` breaks the code on purpose.
 *
 * @package TackQuotes
 */

defined( 'ABSPATH' ) || exit;

/** A variable product. */
class Tack_OG_Product extends Tack_PT_Product {
	/** @return bool */
	public function is_purchasable() {
		return true;
	}
}

/** A variation with what the grid reads. */
class Tack_OG_Variation extends Tack_PT_Variation {
	/** @var bool */
	public $visible = true;
	/** @var bool */
	public $purchasable = true;
	/** @var bool */
	public $in_stock = true;
	/** @var int|null Units, or null when stock is not managed. */
	public $stock = null;
	/** @var int|null Product holding the stock. */
	public $holder = null;
	/** @var bool */
	public $backorders = false;
	/** @var int */
	public $image = 0;
	/** @return bool */
	public function variation_is_visible() {
		return $this->visible;
	}
	/** @return bool */
	public function is_purchasable() {
		return $this->purchasable;
	}
	/** @return bool */
	public function is_in_stock() {
		return $this->in_stock;
	}
	/** @return bool */
	public function managing_stock() {
		return null !== $this->stock;
	}
	/** @return int|null */
	public function get_stock_quantity() {
		return $this->stock;
	}
	/** @return int */
	public function get_stock_managed_by_id() {
		return null === $this->holder ? $this->get_id() : $this->holder;
	}
	/** @return bool */
	public function backorders_allowed() {
		return $this->backorders;
	}
	/** @param int $qty Units. @return bool */
	public function is_on_backorder( $qty = 0 ) {
		return $this->backorders && null !== $this->stock && $this->stock < $qty;
	}
	/** @return int */
	public function get_min_purchase_quantity() {
		return 1;
	}
	/** @return int */
	public function get_max_purchase_quantity() {
		return null === $this->stock || $this->backorders ? -1 : $this->stock;
	}
	/** @param string $context Context. @return int */
	public function get_image_id( $context = 'view' ) {
		unset( $context );
		return $this->image;
	}
	/** @return array<string,string> */
	public function get_attributes() {
		$out = array();
		foreach ( $this->variation_attributes as $key => $value ) {
			$out[ substr( $key, strlen( 'attribute_' ) ) ] = $value;
		}
		return $out;
	}
	/** @return bool */
	public function is_taxable() {
		return true;
	}
	/** @param string $context Context. @return string */
	public function get_tax_class( $context = 'view' ) {
		unset( $context );
		return '';
	}
}

/** The API, scripted: what was asked, and a price list that falls with the units together. */
class Tack_OG_Client extends Tack_Api_Client {
	/** @var string[] */
	public $caps = array( 'option_grid', 'cart_option_prices' );
	/** @var array */
	public $asked = array();
	/** @var array<string,mixed> Forced answer by path. */
	public $answers = array();
	/** @var bool */
	public $forgot = false;
	/** @param bool $refresh R. @param bool $observe O. @param int|null $timeout T. @return string[] */
	public function server_capabilities( $refresh = false, $observe = false, $timeout = null ) {
		return $this->caps;
	}
	/** Forget. */
	public function forget_capabilities() {
		$this->forgot = true;
	}
	/** @param int $units Units together. @return float */
	public static function price( $units ) {
		return $units >= 12 ? 8.0 : 10.0;
	}
	/** @param string $method M. @param string $path P. @param mixed $body B. @param int|null $timeout T. @param array $headers H. @return mixed */
	public function request( $method, $path, $body = null, $timeout = null, $headers = array() ) {
		$this->asked[] = array( $path, $body );
		if ( isset( $this->answers[ $path ] ) ) {
			return $this->answers[ $path ];
		}
		if ( '/storefront-pricing/cart' === $path ) {
			$all = array_sum( array_column( $body['items'], 'quantity' ) );
			$out = array();
			foreach ( $body['items'] as $item ) {
				$out[] = $item + array( 'unitPrice' => 'TEE-X' === $item['sku'] ? null : self::price( $all ) );
			}
			return array( 'items' => $out );
		}
		if ( '/storefront-pricing/option-grid' !== $path ) {
			return array( 'items' => array() );
		}
		$priced = ! empty( $body['buyerEmail'] );
		if ( empty( $body['lines'] ) ) {
			$cells = array();
			foreach ( $body['variants'] as $v ) {
				$cells[] = array(
					'id'     => $v['id'],
					'row'    => array_search( $v['values'][0], $body['options'][0]['values'], true ),
					'column' => array_search( $v['values'][1], $body['options'][1]['values'], true ),
					'group'  => null,
					'label'  => implode( ', ', $v['values'] ),
					'min'    => 1,
					'step'   => 1,
					'max'    => null,
				) + ( $priced && isset( $v['sku'] ) ? array( 'unitPrice' => 10.0, 'accountPrice' => true ) : array() );
			}
			return array(
				'status' => 'ok',
				'grid'   => array(
					'kind'    => 'grid',
					'rows'    => $body['options'][0]['values'],
					'columns' => $body['options'][1]['values'],
					'groups'  => array(),
					'cells'   => $cells,
				) + ( $priced ? array( 'breaks' => 'together' ) : array() ),
			);
		}
		$sku   = array_column( $body['variants'], 'sku', 'id' );
		$all   = array_sum( array_column( $body['lines'], 'quantity' ) ) + array_sum( array_column( $body['variants'], 'inCart' ) );
		$lines = array();
		foreach ( $body['lines'] as $line ) {
			$lines[] = $line + ( $priced && isset( $sku[ $line['id'] ] ) ? array( 'unitPrice' => self::price( $all ), 'accountPrice' => true ) : array() );
		}
		return array( 'status' => 'ok', 'answer' => array( 'lines' => $lines, 'problems' => isset( $this->answers['problems'] ) ? $this->answers['problems'] : array() ) + ( isset( $this->answers['notes'] ) ? $this->answers['notes'] : array() ) );
	}
}

/** A cart that recalculates on every add, as WC_Cart's own hook does. */
class Tack_OG_Cart {
	/** @var array */
	public $lines = array();
	/** @var int */
	public $calculated = 0;
	/** @var callable|null What WooCommerce's hook would run. */
	public $on_calculate = null;
	/** @return array */
	public function get_cart() {
		return $this->lines;
	}
	/** Recalculate. */
	public function calculate_totals() {
		++$this->calculated;
		if ( $this->on_calculate ) {
			call_user_func( $this->on_calculate, $this );
		}
	}
}

if ( ! function_exists( 'wc_attribute_label' ) ) {
	/** @param string $name N. @param object $product P. @return string */
	function wc_attribute_label( $name, $product = null ) {
		return 'pa_color' === $name ? 'Color' : $name;
	}
}
if ( ! function_exists( 'wc_get_product_terms' ) ) {
	/** Terms in the order the merchant dragged them to. @param int $id I. @param string $tax T. @param array $args A. @return array */
	function wc_get_product_terms( $id, $tax, $args = array() ) {
		unset( $args );
		foreach ( $GLOBALS['TACK_TEST_PRODUCTS'][ $id ]->get_attributes() as $a ) {
			if ( $a->get_name() === $tax ) {
				return $a->get_terms();
			}
		}
		return array();
	}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	/** @param string $handle H. @param string $name N. @param array $data D. @return bool */
	function wp_localize_script( $handle, $name, $data ) {
		$GLOBALS['TACK_OG_LOCALIZED'] = array( $handle, $name, $data );
		return true;
	}
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	/** @param int $id I. @param string $size S. @return string */
	function wp_get_attachment_image_url( $id, $size = '' ) {
		return 'https://shop.example/' . $id . '-' . $size . '.jpg';
	}
}

/**
 * The shirt: Navy and Red in S, M, L (no Red L).
 *
 * @return array{0: Tack_OG_Product, 1: array<int, Tack_OG_Variation>}
 */
function tack_og_shirt() {
	$shirt             = new Tack_OG_Product( 7000, 'variable', 'Tee', 'TEE', 12.0 );
	$shirt->attributes = array(
		new Tack_PT_Attribute( 'pa_color', true, array( 'navy' => 'Navy', 'red' => 'Red' ) ),
		new Tack_PT_Attribute( 'Size', false, array( 'S', 'M', 'L' ) ),
	);
	$all               = array();
	foreach ( array( 7003 => array( 'navy', 'L' ), 7001 => array( 'navy', 'S' ), 7002 => array( 'navy', 'M' ), 7004 => array( 'red', 'S' ), 7005 => array( 'red', 'M' ) ) as $id => $v ) {
		$one = new Tack_OG_Variation( $id, 7000, 'Tee', 'TEE-' . $id, 12.0, array( 'attribute_pa_color' => $v[0], 'attribute_size' => $v[1] ) );
		$one->attrs                           = array( ucfirst( $v[0] ), $v[1] );
		$all[ $id ]                           = $one;
		$GLOBALS['TACK_TEST_PRODUCTS'][ $id ] = $one;
	}
	$shirt->children                       = array_keys( $all );
	$GLOBALS['TACK_TEST_PRODUCTS'][7000]   = $shirt;
	return array( $shirt, $all );
}

/** @param array $answer Answer. @param string $id Cell id. @return array|null */
function tack_og_cell( $answer, $id ) {
	foreach ( $answer['grid']['cells'] as $cell ) {
		if ( $id === $cell['id'] ) {
			return $cell;
		}
	}
	return null;
}

/** @param array $answer Evaluation. @return array<string,string> id => code */
function tack_og_codes( $answer ) {
	return array_column( $answer['problems'], 'code', 'id' );
}

$og_line = function ( $id, $qty, $more = array() ) {
	$product = $GLOBALS['TACK_TEST_PRODUCTS'][ $id ];
	return array(
		'product_id'   => 7000,
		'variation_id' => $id,
		'quantity'     => $qty,
		'data'         => new Tack_Test_Product( $product->get_sku() ),
	) + $more;
};

tack_test_clear_filter_returns();
tack_test_reset_transients();
$GLOBALS['TACK_LOGGED_IN']  = false;
$GLOBALS['TACK_CART_LINES'] = array();
tack_test_set_prices_include_tax( false );
tack_test_set_option( 'woocommerce_tax_display_shop', 'excl' );
tack_test_set_option( 'tack_quotes_api_key', 'tk_test_key' );
tack_test_set_option( Tack_Wholesale_Pricing::OPTION_ENABLED, 'yes' );
tack_test_set_option( Tack_Option_Grid::OPTION_ENABLED, 'yes' );
$GLOBALS['TACK_STORE_CURRENCY'] = 'EUR';
list( $og_shirt, $og_vars )     = tack_og_shirt();

// ── The shared script ───────────────────────────────────────────────────────
check(
	'OG: assets/js/shared/option-grid.js is TackQuote\'s own file, byte for byte (tack packages/widget/src/platforms/bigcommerce-option-grid.js)',
	'f48e556fd5da493c888830579825a0fd0bdd10774066ccad7d07488d03093517' === hash_file( 'sha256', TACK_QUOTES_DIR . 'assets/js/shared/option-grid.js' )
);
preg_match_all( '/tackquote\.widget\.[a-z_]+/', (string) file_get_contents( TACK_QUOTES_DIR . 'assets/js/shared/option-grid.js' ), $og_keys );
check( 'OG: every sentence that script asks for is sent with the grid', array() === array_diff( array_unique( $og_keys[0] ), array_keys( Tack_Option_Grid::text() ) ) && count( array_unique( $og_keys[0] ) ) > 40 );

// ── The ask ─────────────────────────────────────────────────────────────────
$og_api  = new Tack_OG_Client();
$og_grid = new Tack_Option_Grid( $og_api );
$og_got  = $og_grid->describe( $og_shirt );
$og_body = $og_api->asked[0][1];
check( 'OG: options go in the merchant\'s own order, by their names', array( array( 'name' => 'Color', 'values' => array( 'Navy', 'Red' ) ), array( 'name' => 'Size', 'values' => array( 'S', 'M', 'L' ) ) ) === $og_body['options'], var_export( $og_body['options'], true ) );
check( 'OG: a variation says its values in that order, its id as text, and its SKU', array( 'id' => '7003', 'name' => 'Navy, L', 'values' => array( 'Navy', 'L' ), 'sku' => 'TEE-7003' ) === $og_body['variants'][0], var_export( $og_body['variants'][0], true ) );
check( 'OG: a visitor is not named to TackQuote, and the store\'s currency is', ! isset( $og_body['buyerEmail'] ) && 'EUR' === $og_body['currency'] );

// ── Visitors ────────────────────────────────────────────────────────────────
check( 'OG: a visitor sees the store\'s own price', 'store' === $og_got['prices'] && 12.0 === tack_og_cell( $og_got, '7001' )['unitPrice'] );
check( 'OG: ...and is sent no sign of an account price', false === strpos( wp_json_encode( $og_got['grid'] ), 'accountPrice' ) );
tack_test_set_option( Tack_Option_Grid::OPTION_VISITOR_PRICES, 'no' );
$og_got = $og_grid->describe( $og_shirt );
check( 'OG: visitor prices off: no price anywhere in the answer, and "sign in" instead', null === $og_got['prices'] && 'sign_in' === $og_got['noPrice'] && 0 === preg_match( '/unitPrice|"net"|breaks/', wp_json_encode( $og_got['grid'] ) ) );
$og_said = $og_api->request( 'POST', '/storefront-pricing/option-grid', array( 'buyerEmail' => 'x' ) + $og_body );
$og_api->answers['/storefront-pricing/option-grid'] = $og_said;
$og_got  = $og_grid->describe( $og_shirt );
check( 'OG: ...even if TackQuote sent some', isset( $og_said['grid']['breaks'], $og_said['grid']['cells'][0]['accountPrice'] ) && 0 === preg_match( '/unitPrice|accountPrice|breaks/', wp_json_encode( $og_got['grid'] ) ) );
$og_api->answers = array();
$og_eval = $og_grid->evaluate( $og_shirt, array( 7001 => 3 ) );
check( 'OG: ...nor when quantities are typed', 0 === preg_match( '/unitPrice|lineTotal|"net"|total/', wp_json_encode( $og_eval ) ), wp_json_encode( $og_eval ) );
tack_test_set_option( Tack_Option_Grid::OPTION_VISITOR_PRICES, 'yes' );
tack_test_set_option( Tack_Catalog_Mode::OPT_MODE, 'quote_only' );
tack_test_set_option( Tack_Catalog_Mode::OPT_HIDE_PRICE, 'yes' );
if ( Tack_Quick_Order::prices_hidden() ) {
	check( 'OG: a store that hides its prices hides them here too', null === $og_grid->describe( $og_shirt )['prices'] );
} else {
	check( 'OG: the store under test hides its prices (positive control)', false );
}
tack_test_set_option( Tack_Catalog_Mode::OPT_MODE, 'standard' );
tack_test_set_option( Tack_Catalog_Mode::OPT_HIDE_PRICE, 'no' );
$og_eval = $og_grid->evaluate( $og_shirt, array( 7001 => 3, 7002 => 2 ) );
check( 'OG: a visitor\'s typed boxes are totalled at the store\'s price', 60.0 === $og_eval['total'] && 0 === $og_eval['unpriced'] && 36.0 === $og_eval['lines'][0]['lineTotal'], wp_json_encode( $og_eval ) );
$og_api->answers['/storefront-pricing/option-grid'] = new WP_Error( 'http', 'down', array( 'status' => 500 ) );
check( 'OG: TackQuote away: no grid is drawn', null === $og_grid->describe( $og_shirt ) );
check( 'OG: ...an open grid still answers a visitor from the store', 60.0 === $og_grid->evaluate( $og_shirt, array( 7001 => 3, 7002 => 2 ) )['total'] );

// A visitor's typing never reaches TackQuote.
tack_test_reset_transients();
$og_api->answers = array();
$og_api->asked   = array();
$og_grid->evaluate( $og_shirt, array( 7001 => 3 ) );
check( 'OG: a visitor\'s check asks TackQuote nothing when nothing may be kept', array() === $og_api->asked );
$og_ttl = $GLOBALS['TACK_PERSISTENT_FILTERS']['tackquote_storefront_cache_ttl'];
unset( $GLOBALS['TACK_PERSISTENT_FILTERS']['tackquote_storefront_cache_ttl'] );
$og_ruled                 = $og_api->request( 'POST', '/storefront-pricing/option-grid', $og_body );
$og_ruled['grid']['cells'] = array_map( function ( $c ) {
	return array( 'min' => 6, 'step' => 6, 'max' => 20 ) + $c;
}, $og_ruled['grid']['cells'] );
$og_ruled['grid'] += array( 'minTotal' => 12, 'maxTotal' => 30 );
$og_api->answers['/storefront-pricing/option-grid'] = $og_ruled;
$og_api->asked = array();
$og_said_of    = function ( array $lines ) use ( $og_grid, $og_shirt ) {
	return array_map( function ( $p ) {
		return array( $p['id'], $p['code'], $p['limit'], isset( $p['use'] ) ? $p['use'] : ( isset( $p['actual'] ) ? $p['actual'] : null ), $p['blocks'] );
	}, $og_grid->evaluate( $og_shirt, $lines )['problems'] );
};
check( 'OG: a visitor\'s boxes are judged by the seller\'s rules: minimum, step, maximum', array( array( '7001', 'MIN_ORDER_QTY', 6.0, 6, 'all' ), array( '7002', 'ORDER_MULTIPLE', 6.0, 12, 'all' ) ) == $og_said_of( array( 7001 => 5, 7002 => 8 ) ) && array( array( '7001', 'MAX_ORDER_QTY', 20.0, 18, 'all' ) ) == $og_said_of( array( 7001 => 24 ) ), wp_json_encode( $og_said_of( array( 7001 => 5, 7002 => 8 ) ) ) . wp_json_encode( $og_said_of( array( 7001 => 24 ) ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 6 is 6.0.
check( 'OG: ...and the whole product\'s smallest and largest', array( array( null, 'MIN_PARENT_QTY', 12.0, 6, 'all' ) ) == $og_said_of( array( 7001 => 6 ) ) && array( array( null, 'MAX_PARENT_QTY', 30.0, 36, 'all' ) ) == $og_said_of( array( 7001 => 18, 7002 => 18 ) ) && array() === $og_said_of( array( 7001 => 6, 7002 => 6 ) ), wp_json_encode( $og_said_of( array( 7001 => 6 ) ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 6 is 6.0.
check( 'OG: a layout is kept for half an hour', 1800 === Tack_Storefront_Cache::ttl( 'option-grid-layout' ) );
check( 'OG: ...from one question for all of it, without what was typed', 1 === count( $og_api->asked ) && ! isset( $og_api->asked[0][1]['lines'] ), (string) count( $og_api->asked ) );
tack_test_reset_transients();
$og_api->answers['/storefront-pricing/option-grid'] = new WP_Error( 'http', 'down' );
$og_api->asked = array();
$og_grid->evaluate( $og_shirt, array( 7001 => 3 ) );
$og_grid->evaluate( $og_shirt, array( 7001 => 4 ) );
check( 'OG: ...a failure is not asked again at each key press', 1 === count( $og_api->asked ) );
tack_test_reset_transients();
$GLOBALS['TACK_PERSISTENT_FILTERS']['tackquote_storefront_cache_ttl'] = $og_ttl;

// ── Signed-in buyers: the grid's number is the cart's ───────────────────────
tack_test_set_logged_in( true, 'buyer@trade-customer.test' );
$og_api->answers['/storefront-pricing/cart'] = $og_api->answers['/storefront-pricing/option-grid'];
$og_eval  = $og_grid->evaluate( $og_shirt, array( 7001 => 3 ) );
$og_after = new Tack_OG_Cart();
$og_after->lines = array( 'a' => $og_line( 7001, 3 ) );
$og_after->lines['a']['data']->price = 12.0;
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_after );
check( 'OG: ...and a signed-in buyer: the cart keeps the store\'s price, and the grid shows that same price', 12.0 === $og_after->lines['a']['data']->get_price() && 12.0 === $og_eval['lines'][0]['unitPrice'] && 36.0 === $og_eval['total'], wp_json_encode( $og_eval ) );
check( 'OG: ...while no grid is drawn for them either', null === $og_grid->describe( $og_shirt ) );
$og_api->answers = array();
$og_got          = $og_grid->describe( $og_shirt );
check( 'OG: a signed-in buyer sees their own price', 'account' === $og_got['prices'] && 10.0 === tack_og_cell( $og_got, '7001' )['unitPrice'] );

tack_test_set_option( Tack_Wholesale_Pricing::OPTION_ENABLED, 'no' );
$og_api->asked = array();
$og_got        = $og_grid->describe( $og_shirt );
check( 'OG: B2B pricing off: a signed-in customer sees the price the cart charges, the store\'s, and is not named', 'store' === $og_got['prices'] && 12.0 === tack_og_cell( $og_got, '7001' )['unitPrice'] && ! isset( $og_api->asked[0][1]['buyerEmail'] ) );
tack_test_set_option( Tack_Wholesale_Pricing::OPTION_ENABLED, 'yes' );

// The seller's order limits: said while typing, only where this store's cart applies them.
$og_notes = function ( $lines = array( 7001 => 2 ) ) use ( $og_grid, $og_shirt ) {
	return $og_grid->evaluate( $og_shirt, $lines )['notes'];
};
$og_min   = 'Quantity for TEE-7001 must be at least 3.';
tack_test_set_option( Tack_B2B_Notices::OPTION_ORDER_LIMITS, 'yes' );
check( 'OG: a TackQuote that sends no notes: none', array() === $og_notes() );
$og_api->answers['notes'] = array( 'notes' => array( $og_min, 'Order total must be at least 50.', 'Order must contain at least 6 items.', 'Each at least 3.' ), 'noteTypes' => array( 'product_qty', 'order_total', 'order_item_count', 'per_product_qty' ) );
check( 'OG: a limit the cart refuses is said in the grid; one it does not check is not', array( $og_min, 'Each at least 3.' ) === $og_notes(), wp_json_encode( $og_notes() ) );
tack_test_set_option( Tack_B2B_Notices::OPTION_ORDER_LIMITS, 'no' );
check( 'OG: ...nothing when the store does not apply order limits', array() === $og_notes() );
tack_test_set_option( Tack_B2B_Notices::OPTION_ORDER_LIMITS, 'yes' );
$og_api->answers['notes'] = array( 'notes' => array( $og_min ) );
check( 'OG: ...nor a note of no known kind', array() === $og_notes() );
$og_api->answers['notes'] = array( 'notes' => array( array( 'x' ), ' ', str_repeat( 'é', 600 ), 'b', 'c', 'd', 'e', 'f' ), 'noteTypes' => array_fill( 0, 8, 'product_qty' ) );
check( 'OG: ...at most five, none longer than 500 characters, and only text', array( str_repeat( 'é', 500 ), 'b', 'c', 'd', 'e' ) === $og_notes(), wp_json_encode( $og_notes() ) );
$og_api->answers['notes'] = array( 'notes' => 'x', 'noteTypes' => 'y' );
check( 'OG: ...and an answer of another shape is no note', array() === $og_notes() );
unset( $og_api->answers['notes'] );
tack_test_set_option( Tack_B2B_Notices::OPTION_ORDER_LIMITS, 'no' );

$GLOBALS['TACK_CART_LINES'] = array( 'a' => $og_line( 7002, 5 ), 'q' => $og_line( 7003, 40, array( Tack_Quote_Checkout::ITEM_REF => 'tqco_x', Tack_Quote_Checkout::ITEM_PRICE => '3.00' ) ) );
$og_quote_line              = Tack_Quote_Checkout::is_quote_item( $GLOBALS['TACK_CART_LINES']['q'] );
check( 'OG: the cart under test holds a line of an accepted quote (positive control)', $og_quote_line );
$og_eval = $og_grid->evaluate( $og_shirt, array( 7001 => 7 ) );
check( 'OG: 7 typed beside 5 in the cart are priced as 12', 8.0 === $og_eval['lines'][0]['unitPrice'], wp_json_encode( $og_eval ) );
$og_vars[7002]->visible = false;
$og_api->asked          = array();
$og_eval                = $og_grid->evaluate( $og_shirt, array( 7001 => 7 ) );
check( 'OG: ...also when that option is no longer shown, and it is not offered for it', 8.0 === $og_eval['lines'][0]['unitPrice'] && array( 'NOT_AVAILABLE' ) === array_column( $og_grid->evaluate( $og_shirt, array( 7002 => 1 ) )['problems'], 'code' ) && ! in_array( '7002', array_column( $og_grid->describe( $og_shirt )['grid']['cells'], 'id' ), true ), wp_json_encode( $og_eval ) );
$og_vars[7001]->stock  = 11;
$og_vars[7001]->holder = 7000;
$og_vars[7002]->stock  = 11;
$og_vars[7002]->holder = 7000;
check( 'OG: ...and it uses the stock they share', array( '7001' => 'INSUFFICIENT_STOCK' ) === array_map( 'strval', tack_og_codes( $og_grid->evaluate( $og_shirt, array( 7001 => 7 ) ) ) ) );
$og_vars[7001]->stock   = null;
$og_vars[7002]->stock   = null;
$og_vars[7001]->holder  = null;
$og_vars[7002]->holder  = null;
$og_vars[7002]->visible = true;
check( 'OG: ...a quote\'s own line is not counted', array( '7002' => 5 ) === (array) json_decode( wp_json_encode( $og_eval['cart']['units'] ), true ) && 5 === $og_eval['cart']['count'] );

$og_after = new Tack_OG_Cart();
$og_after->lines = array( 'a' => $GLOBALS['TACK_CART_LINES']['a'], 'b' => $og_line( 7001, 7 ), 'q' => $GLOBALS['TACK_CART_LINES']['q'] );
$og_quoted_price = $og_after->lines['q']['data']->price = 3.0;
$og_api->asked   = array();
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_after );
check( 'OG: the cart asks once, for the whole order, in the store\'s currency', 1 === count( $og_api->asked ) && '/storefront-pricing/cart' === $og_api->asked[0][0] && 'EUR' === $og_api->asked[0][1]['currency'] && array( array( 'sku' => 'TEE-7002', 'quantity' => 5 ), array( 'sku' => 'TEE-7001', 'quantity' => 7 ) ) === $og_api->asked[0][1]['items'], wp_json_encode( $og_api->asked ) );
check( 'OG: the cart charges the very number the grid showed', $og_eval['lines'][0]['unitPrice'] === $og_after->lines['b']['data']->get_price() && 8.0 === $og_after->lines['a']['data']->get_price() );
check( 'OG: a quoted line keeps its quoted price', $og_quoted_price === $og_after->lines['q']['data']->get_price() );

// The list of what TackQuote can do is empty (its ping failed): one decision for both.
delete_transient( Tack_Wholesale_Pricing::CART_ROUTE_TRANSIENT );
$og_api->caps  = array();
$og_eval       = $og_grid->evaluate( $og_shirt, array( 7001 => 7 ) );
$og_api->asked = array();
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_after );
check( 'OG: the grid priced the options together, so the cart does, whatever the ping said', 8.0 === $og_eval['lines'][0]['unitPrice'] && array( '/storefront-pricing/cart' ) === array_column( $og_api->asked, 0 ) && 8.0 === $og_after->lines['b']['data']->get_price() );
$og_api->answers['/storefront-pricing/option-grid'] = new WP_Error( 'http', 'gone', array( 'status' => 404 ) );
check( 'OG: ...and when that route is gone, neither does', null === $og_grid->evaluate( $og_shirt, array( 7001 => 7 ) ) && ! Tack_Wholesale_Pricing::prices_together( $og_api ) );
$og_api->answers = array();
$og_api->caps    = array( 'option_grid', 'cart_option_prices' );
$og_api->forgot  = false;

// The same with prices entered and shown with tax, and the merchant's own filter.
tack_test_set_prices_include_tax( true );
tack_test_set_option( 'woocommerce_tax_display_shop', 'incl' );
$GLOBALS['TACK_FILTERS']['tackquote_wholesale_price'][] = function ( $unit ) {
	return $unit + 0.05;
};
$og_eval = $og_grid->evaluate( $og_shirt, array( 7001 => 7 ) );
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_after );
$og_paid = 7 * $og_after->lines['b']['data']->get_price();
check( 'OG: with tax and a price filter, the box\'s total is the cart line\'s', abs( $og_paid - $og_eval['lines'][0]['lineTotal'] ) < 0.0001 && $og_eval['lines'][0]['lineTotal'] > 7 * 8.05, $og_paid . ' vs ' . wp_json_encode( $og_eval['lines'][0] ) );
check( 'OG: a quote row still gets the net price', abs( 8.05 - $og_eval['lines'][0]['net'] ) < 0.0001 );
tack_test_clear_filter_returns();
$GLOBALS['TACK_FILTERS'] = array();
tack_test_set_prices_include_tax( false );
tack_test_set_option( 'woocommerce_tax_display_shop', 'excl' );

// ── The cart: what goes wrong ───────────────────────────────────────────────
$og_two = function ( $sku_a, $qty_a, $sku_b, $qty_b ) {
	$cart        = new Tack_OG_Cart();
	$cart->lines = array(
		'a' => array( 'data' => new Tack_Test_Product( $sku_a ), 'quantity' => $qty_a ),
		'b' => array( 'data' => new Tack_Test_Product( $sku_b ), 'quantity' => $qty_b ),
	);
	$cart->lines['a']['data']->price = 12.0;
	$cart->lines['b']['data']->price = 12.0;
	return $cart;
};
$og_c = $og_two( 'TEE-S', 6, 'TEE-S', 6 );
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_c );
check( 'cart: two lines of one SKU are asked about once, together', 1 === count( end( $og_api->asked )[1]['items'] ) && 8.0 === $og_c->lines['a']['data']->get_price() && 8.0 === $og_c->lines['b']['data']->get_price() );
$og_c = $og_two( 'TEE-X', 1, 'TEE-S', 1 );
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_c );
check( 'cart: a product TackQuote has no price for keeps the store\'s, never 0', 12.0 === $og_c->lines['a']['data']->get_price() && 10.0 === $og_c->lines['b']['data']->get_price() );
$og_c = $og_two( '1001', 1, 'TEE-S', 1 );
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_c );
check( 'cart: a SKU of digits goes as text and is priced', '1001' === end( $og_api->asked )[1]['items'][0]['sku'] && 10.0 === $og_c->lines['a']['data']->get_price() );

$og_old              = new Tack_OG_Client();
$og_old->caps        = array();
$og_old->answers['/storefront-pricing/resolve'] = array( 'items' => array( array( 'sku' => 'TEE-S', 'quantity' => 6, 'unitPrice' => 9.0 ) ) );
delete_transient( Tack_Wholesale_Pricing::CART_ROUTE_TRANSIENT );
$og_c = $og_two( 'TEE-S', 6, 'TEE-M', 6 );
( new Tack_Wholesale_Pricing( $og_old ) )->apply_cart_prices( $og_c );
check( 'cart: an older TackQuote is asked as before, without the new field', array( '/storefront-pricing/resolve' ) === array_column( $og_old->asked, 0 ) && ! isset( $og_old->asked[0][1]['currency'] ) && 9.0 === $og_c->lines['a']['data']->get_price() );
set_transient( Tack_Wholesale_Pricing::CART_ROUTE_TRANSIENT, 1, 60 );
$og_old->asked = array();
( new Tack_Wholesale_Pricing( $og_old ) )->apply_cart_prices( $og_two( 'TEE-S', 6, 'TEE-M', 6 ) );
check( 'cart: a ping that failed today does not switch a cart back to dearer single prices', '/storefront-pricing/cart' === $og_old->asked[0][0] );
$og_old->answers['/storefront-pricing/cart'] = new WP_Error( 'http', 'gone', array( 'status' => 404 ) );
$og_c = $og_two( 'TEE-S', 6, 'TEE-M', 6 );
( new Tack_Wholesale_Pricing( $og_old ) )->apply_cart_prices( $og_c );
check( 'cart: the route is gone (404): forgotten, and asked the old way at once', $og_old->forgot && false === get_transient( Tack_Wholesale_Pricing::CART_ROUTE_TRANSIENT ) && 9.0 === $og_c->lines['a']['data']->get_price() );
$og_api->answers['/storefront-pricing/cart'] = new WP_Error( 'http', 'down', array( 'status' => 500 ) );
$og_c = $og_two( 'TEE-S', 6, 'TEE-M', 6 );
$og_api->asked = array();
( new Tack_Wholesale_Pricing( $og_api ) )->apply_cart_prices( $og_c );
check( 'cart: TackQuote failed: every line keeps the store\'s price and nothing else is asked', 12.0 === $og_c->lines['a']['data']->get_price() && 1 === count( $og_api->asked ) );
$og_api->answers = array();

// ── Account prices that cannot be confirmed ─────────────────────────────────
// One request: a new pricing object, the store's prices on the lines again.
$og_down = new WP_Error( 'http', 'timed out' );
$og_buy  = function ( $qty, $place = 'checkout', $sku = 'TEE-S' ) use ( $og_two, $og_api ) {
	$GLOBALS['TACK_IS_CART']     = 'cart' === $place;
	$GLOBALS['TACK_NOTICES']     = array();
	$GLOBALS['TACK_NOTICE_TYPE'] = '';
	$pricing             = new Tack_Wholesale_Pricing( $og_api );
	$cart                = $og_two( $sku, $qty, 'TEE-X', 1 );
	$cart->on_calculate  = array( $pricing, 'apply_cart_prices' );
	$GLOBALS['TACK_WC_CART'] = $cart;
	if ( 'page' !== $place && 'cart' !== $place ) {
		$cart->calculate_totals();
	}
	$pricing->check_cart();
	$errors = new WP_Error();
	$pricing->store_api_cart_errors( $errors );
	$GLOBALS['TACK_IS_CART']  = false;
	$GLOBALS['TACK_OG_BLOCK'] = array( $pricing->say_above_cart_block( '<cart>' ), $pricing->say_above_cart_block( '<cart>' ) );
	return array(
		'price' => $cart->lines['a']['data']->get_price(),
		'said'  => $GLOBALS['TACK_NOTICE_TYPE'],
		'api'   => $errors->get_error_code(),
		'times' => $cart->calculated,
	);
};
$GLOBALS['TACK_WC_SESSION'] = new Tack_Stub_Session();
$og_first = $og_buy( 2 );
$og_api->answers['/storefront-pricing/cart'] = $og_down;
$og_again = $og_buy( 2 );
check( 'cart: TackQuote away at Place order: the very cart priced a moment ago keeps its price, and nothing is said', 10.0 === $og_first['price'] && 10.0 === $og_again['price'] && '' === $og_again['said'] && '' === (string) $og_again['api'], wp_json_encode( $og_again ) );
$og_got = $og_buy( 3 );
check( 'cart: ...another quantity has no such answer: the store\'s price, and the order is stopped on both checkouts', 12.0 === $og_got['price'] && 'error' === $og_got['said'] && 'tack_prices_unconfirmed' === $og_got['api'], wp_json_encode( $og_got ) );
check( 'cart: ...still so when the page checks the cart before it calculates it', array( 'price' => 12.0, 'said' => 'error', 'api' => 'tack_prices_unconfirmed', 'times' => 1 ) === $og_buy( 3, 'page' ) );
tack_test_set_logged_in( true, 'someone@else.test' );
$og_got = $og_buy( 2 );
check( 'cart: ...another buyer is never given those prices', 12.0 === $og_got['price'] && '' === $og_got['said'], wp_json_encode( $og_got ) );
tack_test_set_logged_in( true, 'buyer@trade-customer.test' );
$GLOBALS['TACK_STORE_CURRENCY'] = 'GBP';
check( 'cart: ...nor is another currency', 12.0 === $og_buy( 2 )['price'] );
$GLOBALS['TACK_STORE_CURRENCY'] = 'EUR';
$og_kept       = $GLOBALS['TACK_WC_SESSION']->get( Tack_Wholesale_Pricing::CART_SESSION_KEY );
$og_kept['at'] = time() - Tack_Wholesale_Pricing::CART_KEEP - 1;
$GLOBALS['TACK_WC_SESSION']->set( Tack_Wholesale_Pricing::CART_SESSION_KEY, $og_kept );
$og_got = $og_buy( 2 );
check( 'cart: ...and not after five minutes: stopped', 12.0 === $og_got['price'] && 'error' === $og_got['said'] );
check( 'cart block: the sentence that stops an order is not printed above it as well', array( '<cart>', '<cart>' ) === $GLOBALS['TACK_OG_BLOCK'] );
$og_got = $og_buy( 2, 'cart' );
check( 'cart: the cart page says that it shows the store\'s prices, and stops nothing', 'notice' === $og_got['said'] && '' === (string) $og_got['api'], wp_json_encode( $og_got ) );
check( 'cart block: it says the same above the block, once', 1 === preg_match( '~^<notice>We could not confirm.+store.s prices\.</notice><cart>$~', $GLOBALS['TACK_OG_BLOCK'][0] ) && '<cart>' === $GLOBALS['TACK_OG_BLOCK'][1], wp_json_encode( $GLOBALS['TACK_OG_BLOCK'] ) );
( new Tack_Wholesale_Pricing( $og_api ) )->init();
check( 'cart block: the sentence is hooked to the Cart block', tack_parity_hooked( 'render_block_woocommerce/cart', 20 ) );
check( 'cart: ...and then the order goes through at the prices the buyer saw', array( 'price' => 12.0, 'said' => '', 'api' => '', 'times' => 1 ) == $og_buy( 2 ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- no code is null or ''.
$GLOBALS['TACK_WC_SESSION'] = new Tack_Stub_Session();
unset( $og_api->answers['/storefront-pricing/cart'] );
$og_buy( 2, 'checkout', 'TEE-X' );
$og_api->answers['/storefront-pricing/cart'] = $og_down;
$og_got = $og_buy( 5, 'checkout', 'TEE-X' );
check( 'cart: a buyer who only ever saw the store\'s prices is not stopped', 12.0 === $og_got['price'] && '' === $og_got['said'] && '' === (string) $og_got['api'], wp_json_encode( $og_got ) );
$og_api->answers = array();
$og_buy( 2 );
$og_api->answers['/storefront-pricing/cart'] = $og_down;
$og_got = $og_buy( 5, 'checkout', 'TEE-X' );
check( 'cart: ...nor for a cart that no longer holds the product with an account price', '' === $og_got['said'], wp_json_encode( $og_got ) );
$og_api->answers            = array();
$GLOBALS['TACK_WC_SESSION'] = new Tack_Stub_Session();
$og_same                    = array( 'items' => array( array( 'sku' => 'TEE-S', 'quantity' => 2, 'unitPrice' => 12.0 ) ) );
$og_api->answers['/storefront-pricing/cart'] = $og_same;
$og_buy( 2 );
$og_api->answers['/storefront-pricing/cart'] = $og_down;
check( 'cart: ...nor one whose account price is the store\'s price', '' === $og_buy( 5 )['said'] );
$og_api->answers = array();

// The older route keeps its answers too.
delete_transient( Tack_Wholesale_Pricing::CART_ROUTE_TRANSIENT );
$og_api->caps = array();
$og_api->answers['/storefront-pricing/resolve'] = array( 'items' => array( array( 'sku' => 'TEE-S', 'quantity' => 2, 'unitPrice' => 9.0 ) ) );
$og_first = $og_buy( 2 );
$og_api->answers['/storefront-pricing/resolve'] = $og_down;
check( 'cart: the same on a TackQuote that prices line by line', 9.0 === $og_first['price'] && 9.0 === $og_buy( 2 )['price'] && 'error' === $og_buy( 3 )['said'] );
$og_api->caps               = array( 'option_grid', 'cart_option_prices' );
$og_api->answers            = array();
$GLOBALS['TACK_WC_SESSION'] = null;
unset( $GLOBALS['TACK_WC_CART'] );

// Calculated twice in one request: asked once, and the store's price is not lost.
$og_pricing    = new Tack_Wholesale_Pricing( $og_api );
$og_c          = $og_two( 'TEE-S', 6, 'TEE-M', 6 );
$og_api->asked = array();
$og_pricing->apply_cart_prices( $og_c );
$og_pricing->apply_cart_prices( $og_c );
check( 'cart: one cart is asked about once a request', 1 === count( $og_api->asked ) && 8.0 === $og_c->lines['a']['data']->get_price() );
$og_api->answers['/storefront-pricing/cart'] = $og_down;
$og_c->lines['a']['quantity']                = 7;
$og_pricing->apply_cart_prices( $og_c );
check( 'cart: ...a changed one that cannot be priced goes back to the store\'s price, not the last one', 12.0 === $og_c->lines['a']['data']->get_price(), (string) $og_c->lines['a']['data']->get_price() );
$og_api->answers = array();

// One wait for each request, whatever asks.
$og_real   = new Tack_Api_Client();
$og_sent   = 0;
$og_status = 0;
$GLOBALS['TACK_HTTP_RESPONDER'] = function () use ( &$og_sent, &$og_status, $og_down ) {
	++$og_sent;
	return $og_status ? array(
		'response' => array( 'code' => $og_status ),
		'body'     => '{}',
		'headers'  => array(),
	) : $og_down;
};
$og_real->request( 'GET', '/integrations/woocommerce/ping', null, 5 );
$og_real->request( 'POST', '/storefront-pricing/cart', array(), 5 );
$og_got = $og_sent;
$og_real->request( 'POST', '/integrations/woocommerce/quote-requests', array(), 5 );
check( 'client: one page waits once for a TackQuote that does not answer, and still tries to send a quote request', 1 === $og_got && 2 === $og_sent, $og_got . ', ' . $og_sent );
$og_sent   = 0;
$og_status = 500;
$og_real->request( 'GET', '/integrations/woocommerce/ping', null, 5 );
$og_real->request( 'POST', '/storefront-pricing/cart', array(), 5 );
check( 'client: ...a refusal is an answer, so the next question is asked', 2 === $og_sent );
unset( $GLOBALS['TACK_HTTP_RESPONDER'] );

// Labels are in the store's currency, as the cart is.
$og_api->asked = array();
( new Tack_Wholesale_Pricing( $og_api ) )->resolve( array( array( 'sku' => 'TEE-S', 'quantity' => 1 ) ) );
check( 'labels: the store\'s currency is sent', 'EUR' === $og_api->asked[0][1]['currency'] );

$og_c = new Tack_OG_Cart();
$og_n = Tack_Wholesale_Pricing::with_one_calculation( $og_c, function () use ( $og_c ) {
	return 'done' . $og_c->calculated;
} );
check( 'cart: many adds are calculated once, after the last', 'done0' === $og_n && 1 === $og_c->calculated );
$og_hook = end( $GLOBALS['TACK_HOOKS'] );
check( 'cart: ...and WooCommerce\'s own recalculation is back as it registers it', array( 'hook' => 'woocommerce_add_to_cart', 'priority' => 20, 'args' => 0 ) === $og_hook, var_export( $og_hook, true ) );

// ── What the store itself would refuse ──────────────────────────────────────
$GLOBALS['TACK_CART_LINES'] = array( 'a' => $og_line( 7002, 5 ) );
$og_vars[7001]->in_stock    = false;
$og_vars[7002]->stock       = 8;
$og_vars[7003]->purchasable = false;
$og_eval = $og_grid->evaluate( $og_shirt, array( 7001 => 1, 7002 => 4, 7003 => 1, 7004 => 2, 9999 => 1 ) );
check( 'OG: sold out, too many beside the cart, not for sale, unknown', array( '7001' => 'SOLD_OUT', '7002' => 'INSUFFICIENT_STOCK', '7003' => 'CART_NOT_AVAILABLE', '9999' => 'NOT_AVAILABLE' ) == tack_og_codes( $og_eval ), wp_json_encode( $og_eval['problems'] ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- order is not the point.
$og_p = array_column( $og_eval['problems'], null, 'id' );
check( 'OG: it names what still fits, and none of the store\'s rules stops a quote', 3 === $og_p['7002']['use'] && 'cart' === $og_p['7001']['blocks'] && 'cart' === $og_p['7002']['blocks'] && 'cart' === $og_p['7003']['blocks'] && 'all' === $og_p['9999']['blocks'] );
$og_api->answers['problems'] = array( array( 'id' => '7002', 'code' => 'PACK_SIZE', 'message' => 'Sold in packs of 6.', 'limit' => 6, 'blocks' => 'all' ) );
check( 'OG: a box says one thing: the seller\'s rule first', array( '7002' => 'PACK_SIZE' ) === tack_og_codes( $og_grid->evaluate( $og_shirt, array( 7002 => 4 ) ) ) );
$og_api->answers = array();
$og_vars[7002]->backorders = true;
check( 'OG: backorders allowed: more than the stock is fine', array() === $og_grid->evaluate( $og_shirt, array( 7002 => 40 ) )['problems'] );
$og_vars[7002]->backorders = false;
$GLOBALS['TACK_CART_LINES'] = array();
$og_vars[7002]->holder      = 7000;
$og_vars[7004]->holder      = 7000;
$og_vars[7004]->stock       = 8;
check( 'OG: stock shared on the parent is counted across the boxes', array( '7002' => 'INSUFFICIENT_STOCK', '7004' => 'INSUFFICIENT_STOCK' ) == tack_og_codes( $og_grid->evaluate( $og_shirt, array( 7002 => 5, 7004 => 5 ) ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- order is not the point.
$og_vars[7002]->stock = null;
$og_vars[7004]->stock = null;
$GLOBALS['TACK_FILTERS']['woocommerce_quantity_input_args'][] = function ( $args ) {
	return array( 'min_value' => 6, 'max_value' => 24, 'step' => 6 ) + $args;
};
$og_rule = function ( $qty ) use ( $og_grid, $og_shirt ) {
	$p = $og_grid->evaluate( $og_shirt, array( 7002 => $qty ) )['problems'];
	return $p ? array( $p[0]['code'], $p[0]['use'] ) : array();
};
check( 'OG: a minimum, step and maximum set by a quantity plugin are kept', array( 'MIN_ORDER_QTY', 6 ) === $og_rule( 2 ) && array( 'ORDER_MULTIPLE', 12 ) === $og_rule( 8 ) && array( 'MAX_ORDER_QTY', 24 ) === $og_rule( 30 ) && array() === $og_rule( 12 ) );
$GLOBALS['TACK_FILTERS'] = array();
$og_many = array();
for ( $i = 1; $i <= 101; $i++ ) {
	$og_many[ $i ] = 1;
}
$og_api->asked = array();
$og_eval       = $og_grid->evaluate( $og_shirt, $og_many );
check( 'OG: more boxes than one request takes: said, not cut short, and nobody is asked', array( 'TOO_MANY_LINES' ) === array_column( $og_eval['problems'], 'code' ) && 101 === count( $og_eval['lines'] ) && array() === $og_api->asked );

// ── The boxes ───────────────────────────────────────────────────────────────
$og_vars[7004]->stock  = 2;
$og_vars[7004]->holder = null;
$og_vars[7005]->stock  = 40;
$og_vars[7001]->image  = 51;
$og_vars[7002]->image  = 51;
$og_vars[7003]->image  = 51;
$og_vars[7004]->image  = 52;
$og_vars[7005]->image  = 52;
$og_got = $og_grid->describe( $og_shirt );
check( 'OG: a sold-out box says so, and a counted one says how many', 'sold_out' === tack_og_cell( $og_got, '7001' )['stock'] && 2 === tack_og_cell( $og_got, '7004' )['left'] && 40 === tack_og_cell( $og_got, '7005' )['left'] );
tack_test_set_option( 'woocommerce_stock_format', 'no_amount' );
check( 'OG: ...unless the store never shows amounts', ! isset( tack_og_cell( $og_grid->describe( $og_shirt ), '7004' )['left'] ) );
tack_test_set_option( 'woocommerce_stock_format', '' );
check( 'OG: one picture for each color', array( 'https://shop.example/51-woocommerce_gallery_thumbnail.jpg', 'https://shop.example/52-woocommerce_gallery_thumbnail.jpg' ) === $og_got['grid']['images'] );
$og_vars[7002]->image = 53;
check( 'OG: ...none when the pictures do not follow the rows', ! isset( $og_grid->describe( $og_shirt )['grid']['images'] ) );
tack_test_set_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
check( 'OG: sold-out options are left out when the store hides them', null === tack_og_cell( $og_grid->describe( $og_shirt ), '7001' ) );
tack_test_set_option( 'woocommerce_hide_out_of_stock_items', 'no' );
$og_vars[7005]->visible = false;
check( 'OG: a switched-off variation is left out', null === tack_og_cell( $og_grid->describe( $og_shirt ), '7005' ) );
$og_vars[7005]->visible = true;
$og_was                 = $og_vars[7005]->variation_attributes;
$og_vars[7005]->variation_attributes['attribute_size'] = '';
check( 'OG: a variation for "Any size": no grid, the theme\'s form asks', null === $og_grid->describe( $og_shirt ) );
$og_vars[7005]->variation_attributes = $og_was;

// ── Adding ──────────────────────────────────────────────────────────────────
$GLOBALS['TACK_CART_LINES']            = array( 'a' => $og_line( 7002, 5 ) );
$GLOBALS['TACK_CART_REFUSE']           = array( 7004 => "Only 2 left\nin stock." );
$GLOBALS['TACK_TEST_PRODUCTS'][ 8001 ] = new Tack_OG_Variation( 8001, 8000, 'Cap', 'CAP-1', 5.0, array() );
$og_done = Tack_Option_Grid::add( $og_shirt, array( 7005 => 3, 7004 => 9, 8001 => 1 ) );
check( 'OG: add: what went in, what did not and why, and never another product\'s option', array( '7005' ) === $og_done['added'] && array( '7004', '8001' ) === $og_done['refused'] && 'Only 2 left in stock.' === $og_done['reasons']['7004'], wp_json_encode( $og_done ) );
check( 'OG: ...and what the cart now holds', array( '7002' => 5, '7005' => 3 ) == (array) $og_done['cart']['units'] && 8 === $og_done['cart']['count'], wp_json_encode( $og_done['cart'] ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- order is not the point.
$GLOBALS['TACK_CART_LINES']  = array();
$GLOBALS['TACK_CART_REFUSE'] = array();

// ── Where there is a grid ───────────────────────────────────────────────────
check( 'OG: a variable product may have one', Tack_Option_Grid::possible( $og_shirt ) );
$og_shirt->sold_individually = true;
check( 'OG: not one sold individually', ! Tack_Option_Grid::possible( $og_shirt ) );
$og_shirt->sold_individually = false;
$og_shirt->update_meta_data( Tack_Option_Grid::META_OFF, 'yes' );
check( 'OG: not one switched off by the merchant', ! Tack_Option_Grid::possible( $og_shirt ) );
$og_shirt->meta = array();
check( 'OG: not a simple product, nor nothing', ! Tack_Option_Grid::possible( new Tack_OG_Product( 7100, 'simple', 'Mug', 'MUG', 5.0 ) ) && ! Tack_Option_Grid::possible( null ) && ! Tack_Option_Grid::possible( false ) );
$GLOBALS['TACK_FILTERS']['woocommerce_product_is_visible'][] = function () {
	return false;
};
check( 'OG: not one this visitor may not see', ! Tack_Option_Grid::possible( $og_shirt ) );
$GLOBALS['TACK_FILTERS'] = array();

$GLOBALS['product'] = $og_shirt;
$og_api->asked      = array();
$og_page            = tack_parity_capture( array( $og_grid, 'render_after_summary' ) );
check( 'OG: the page gets one empty element, with no price or nonce, and TackQuote is not asked', '<div class="tack-option-grid" data-tack-option-grid="7000"></div>' === $og_page && array() === $og_api->asked, $og_page );
check( 'OG: ...the script gets addresses, and nothing of the shopper', array( 'gridUrl', 'checkUrl', 'addUrl', 'cartUrl', 'scriptUrl' ) === array_keys( $GLOBALS['TACK_OG_LOCALIZED'][2] ) );
check( 'OG: ...once, whichever hook comes next', '' === tack_parity_capture( array( $og_grid, 'render_after_summary' ) ) );
$og_api->caps = array();
check( 'OG: nothing on a TackQuote server without the grid', '' === tack_parity_capture( array( new Tack_Option_Grid( $og_api ), 'render_after_summary' ) ) );
unset( $GLOBALS['product'] );
$GLOBALS['TACK_HOOKS'] = array();
tack_test_set_option( Tack_Option_Grid::OPTION_ENABLED, 'no' );
$og_grid->init();
check( 'OG: switched off, no hook and no endpoint', array() === $GLOBALS['TACK_HOOKS'] );
delete_option( Tack_Option_Grid::OPTION_ENABLED );
$og_grid->init();
check( 'OG: off is the default', array() === $GLOBALS['TACK_HOOKS'] );

// ── The posted lines ────────────────────────────────────────────────────────
check( 'OG: posted lines: whole units, one line for each id, junk dropped', array( 5 => 3, 6 => Tack_Option_Grid::MAX_QUANTITY ) === Tack_Option_Grid::parse_lines( '[{"id":"5","quantity":2},{"id":5,"quantity":"1"},{"id":"6","quantity":1e9},{"id":"x","quantity":1},{"id":"7","quantity":-2},{"id":[1],"quantity":1},7]' ) );
check( 'OG: ...one line over the limit is kept, so it is said', 101 === count( Tack_Option_Grid::parse_lines( wp_json_encode( array_map( function ( $i ) {
	return array( 'id' => $i, 'quantity' => 1 );
}, range( 1, 300 ) ) ) ) ) );
check( 'OG: ...and anything else is nothing', array() === Tack_Option_Grid::parse_lines( 'hello' ) && array() === Tack_Option_Grid::parse_lines( '' ) );

// Every request checks the nonce before it does anything.
check( 'OG: a check that asks TackQuote has its own, lower limit, for each buyer', Tack_Option_Grid::RATE_LIMIT_PRICED < Tack_Option_Grid::RATE_LIMIT_CHECK && 1 === preg_match( "/if \\( null !== \\\$product && \\\$lines && '' !== self::buyer_for\\( \\\$product \\) \\) \\{\\s+self::limit\\( 'priced', self::RATE_LIMIT_PRICED, '\\|' \\. get_current_user_id\\(\\) \\);\\s+\\}\\s+\\\$answer = .*evaluate/", (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-option-grid.php' ) ) );
$og_src = (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-option-grid.php' );
foreach ( array( 'handle_grid', 'handle_check', 'handle_add' ) as $og_fn ) {
	check( "OG: $og_fn() starts with the nonce check and the rate limit", 1 === preg_match( '/function ' . $og_fn . '\(\) \{\s+if \( ! check_ajax_referer\( \'tack_request_quote\', \'nonce\', false \) \) \{\s+self::nonce_expired\(\);\s+\}\s+self::limit\(/', $og_src ) );
}

tack_test_set_logged_in( false, '' );
$GLOBALS['TACK_CART_LINES'] = array();
$GLOBALS['TACK_HOOKS']      = array();
