<?php
/**
 * Tests for Tack_B2B_Notices — order limits and the buyer-group badge.
 *
 * The two properties that matter pull in opposite directions, so both are
 * pinned here:
 *
 *   · A limit that only WARNS is not a limit. If the store says "minimum 25"
 *     and then takes an order for 3, the rule may as well not exist.
 *   · A limit that blocks on a NETWORK FAILURE is worse than no limit. A
 *     checkout that stops working because a supplier's API is slow costs the
 *     day's revenue; an unenforced minimum costs a phone call.
 *
 * Run: php tests/run.php
 *
 * @package TackQuotes
 */

/**
 * An API client returning a scripted response per path fragment.
 */
class Tack_Test_Notices_Client extends Tack_Api_Client {

	/** @var array<string,mixed> Path fragment => response. */
	private $responses;

	/** @var int */
	public $calls = 0;

	/** @var string[] Paths requested. */
	public $paths = array();

	/**
	 * Constructor.
	 *
	 * @param array $responses Path fragment => response (or WP_Error).
	 */
	public function __construct( $responses ) {
		$this->responses = $responses;
	}

	/**
	 * Intercept the request.
	 *
	 * @param string   $method  HTTP method.
	 * @param string   $path    Path.
	 * @param mixed    $body    Body.
	 * @param int|null $timeout Timeout.
	 * @param array    $headers Headers.
	 * @return mixed
	 */
	public function request( $method, $path, $body = null, $timeout = null, $headers = array() ) {
		++$this->calls;
		$this->paths[] = $path;
		foreach ( $this->responses as $fragment => $response ) {
			if ( false !== strpos( $path, $fragment ) ) {
				return $response;
			}
		}
		return array( 'status' => 'none' );
	}
}

tack_test_set_option( 'tack_quotes_api_key', 'tk_test_key' );
tack_test_set_logged_in( true, 'buyer@trade-customer.test' );

/** A `limited` response with a minimum of 25. */
$min25 = array(
	'order-limits' => array(
		'status'          => 'limited',
		'accountSpecific' => true,
		'limits'          => array( array( 'limitType' => 'product_qty', 'min' => 25, 'max' => null ) ),
	),
);

// ── Enforcement ─────────────────────────────────────────────────────────────

$client = new Tack_Test_Notices_Client( $min25 );
$notices = new Tack_B2B_Notices( $client );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 3, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'a cart below the minimum is REFUSED, not merely warned about',
	1 === count( tack_test_notices() ) && false !== strpos( tack_test_notices()[0], '25' ),
	var_export( tack_test_notices(), true )
);

$client  = new Tack_Test_Notices_Client( $min25 );
$notices = new Tack_B2B_Notices( $client );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 25, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'a cart that meets the minimum passes',
	0 === count( tack_test_notices() ),
	var_export( tack_test_notices(), true )
);

// The same product can appear as several lines. Checking each line alone would
// refuse 10 + 20 against a minimum of 25 — a cart the buyer has in fact met.
$client  = new Tack_Test_Notices_Client( $min25 );
$notices = new Tack_B2B_Notices( $client );
tack_test_reset_notices();
tack_test_set_cart(
	array(
		array( 'sku' => 'SG-100', 'qty' => 10, 'name' => 'Safety Gloves' ),
		array( 'sku' => 'SG-100', 'qty' => 20, 'name' => 'Safety Gloves' ),
	)
);
$notices->enforce_order_limits();
check(
	'quantities are summed ACROSS lines of the same SKU before checking',
	0 === count( tack_test_notices() ),
	var_export( tack_test_notices(), true )
);

// A maximum, from the other direction.
$client  = new Tack_Test_Notices_Client(
	array(
		'order-limits' => array(
			'status'  => 'limited',
			'limits'  => array( array( 'limitType' => 'product_qty', 'min' => null, 'max' => 50 ) ),
		),
	)
);
$notices = new Tack_B2B_Notices( $client );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 80, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'a cart above the maximum is refused too',
	1 === count( tack_test_notices() ) && false !== strpos( tack_test_notices()[0], '50' ),
	var_export( tack_test_notices(), true )
);

// ── A rule on a whole product: its sizes and colors are added up ────────────

/**
 * What the cart says when each SKU has its own answer. The same sentences must reach the
 * Cart and Checkout blocks, which every call here checks.
 *
 * @param array $answers SKU => the rules TackQuote names for the cart, or a WP_Error, or a
 *                       whole answer (an array with `status`).
 * @param array $lines   SKU => quantity.
 * @return string[]
 */
function tack_test_limit_cart( $answers, $lines ) {
	$responses = array();
	foreach ( $answers as $sku => $rules ) {
		$responses[ 'order-limits?sku=' . $sku ] = is_wp_error( $rules ) || isset( $rules['status'] ) ? $rules : array(
			'status'    => 'none',
			'cartRules' => $rules,
		);
	}
	$cart = array();
	foreach ( $lines as $sku => $qty ) {
		$cart[] = array(
			'sku'   => (string) $sku,
			'qty'   => $qty,
			'name'  => 'Shirt - ' . $sku,
			'title' => 'CUP' === $sku ? 'Mug' : 'Shirt',
		);
	}
	tack_test_set_cart( $cart );
	$notices = new Tack_B2B_Notices( new Tack_Test_Notices_Client( $responses ) );
	tack_test_reset_notices();
	$notices->enforce_order_limits();
	$blocks = new class() {
		/** @var string[] */
		public $said = array();

		/**
		 * @param string $code    Code.
		 * @param string $message Message.
		 */
		public function add( $code, $message ) {
			$this->said[] = $message;
		}
	};
	$notices->add_store_api_cart_errors( $blocks, WC()->cart );
	$said = tack_test_notices();
	check( 'the blocks are told what the classic cart is told', $said === $blocks->said, var_export( $blocks->said, true ) );
	return $said;
}

$whole = array( 'limitType' => 'product_qty', 'min' => 3, 'max' => 10, 'currency' => null, 'message' => null, 'group' => 'abc', 'wholeProduct' => true );
$sizes = array( 'S' => array( $whole ), 'M' => array( $whole ) );

check( 'minimum 3 on the product: 2 S and 2 M are accepted', array() === tack_test_limit_cart( $sizes, array( 'S' => 2, 'M' => 2 ) ) );
check(
	'maximum 10 on the product: 6 S and 6 M are refused, once, by the product\'s name',
	array( 'Shirt has a maximum order quantity of 10. You have 12 in your cart.' ) === tack_test_limit_cart( $sizes, array( 'S' => 6, 'M' => 6 ) ),
	var_export( tack_test_notices(), true )
);
check(
	'minimum 3: 1 S and 1 M are refused, once',
	array( 'Shirt has a minimum order quantity of 3. You have 2 in your cart.' ) === tack_test_limit_cart( $sizes, array( 'S' => 1, 'M' => 1 ) )
);
check( 'exactly the minimum and exactly the maximum are accepted', array() === tack_test_limit_cart( $sizes, array( 'S' => 1, 'M' => 2 ) ) && array() === tack_test_limit_cart( $sizes, array( 'S' => 4, 'M' => 6 ) ) );
check(
	'one size alone: the rule is the product\'s, so the product is named',
	array( 'Shirt has a minimum order quantity of 3. You have 1 in your cart.' ) === tack_test_limit_cart( $sizes, array( 'S' => 1 ) )
);

$each = array( 'limitType' => 'per_product_qty', 'min' => 3, 'max' => 10, 'group' => null );
check(
	'a rule on each SKU stays on each SKU: 2 S and 2 M are refused twice, 6 S and 6 M are fine',
	2 === count( tack_test_limit_cart( array( 'S' => array( $each ), 'M' => array( $each ) ), array( 'S' => 2, 'M' => 2 ) ) )
		&& array() === tack_test_limit_cart( array( 'S' => array( $each ), 'M' => array( $each ) ), array( 'S' => 6, 'M' => 6 ) )
);

$only_s = array( 'limitType' => 'product_qty', 'min' => null, 'max' => 2, 'group' => 'def' );
check(
	'every rule on a SKU is checked, not the first one only',
	array( 'Shirt - S has a maximum order quantity of 2. You have 4 in your cart.' ) === tack_test_limit_cart( array( 'S' => array( $whole, $only_s ), 'M' => array( $whole ) ), array( 'S' => 4, 'M' => 4 ) ),
	var_export( tack_test_notices(), true )
);
check( 'two rules that say the same are said once', 1 === count( tack_test_limit_cart( array( 'S' => array( $whole, array( 'group' => 'x' ) + $whole ) ), array( 'S' => 11 ) ) ) );
check(
	'another product is not added to it',
	array() === tack_test_limit_cart( $sizes + array( 'CUP' => array( array( 'group' => 'cup' ) + $whole ) ), array( 'S' => 5, 'M' => 5, 'CUP' => 3 ) )
);
check(
	'an order total is money, never a quantity',
	array() === tack_test_limit_cart( array( 'S' => array( array( 'limitType' => 'order_total', 'min' => 500, 'max' => null, 'group' => null ) ) ), array( 'S' => 1 ) )
);
check(
	'a fraction is met by the next whole piece',
	1 === count( tack_test_limit_cart( array( 'S' => array( array( 'min' => 2.5, 'max' => null ) + $whole ) ), array( 'S' => 2 ) ) )
);

// M might be a size of the same product: with its answer missing, nobody can say 2 is too few.
$gone = array( 'S' => array( $whole ), 'M' => new WP_Error( 'timeout', 'Connection timed out' ) );
check( 'a missing answer for one size refuses no minimum', array() === tack_test_limit_cart( $gone, array( 'S' => 2, 'M' => 2 ) ) );
check( 'but the sizes that are known can pass a maximum', 1 === count( tack_test_limit_cart( $gone, array( 'S' => 11, 'M' => 2 ) ) ) );

// An older TackQuote sends no `cartRules`: the first quantity rule of `limits`, per SKU, as before.
$old = array( 'status' => 'limited', 'limits' => array( array( 'min' => 3, 'max' => 10 ) + $whole, $only_s ) );
unset( $old['limits'][0]['group'], $old['limits'][1]['group'] );
check(
	'an older TackQuote is read as before: per SKU, the first rule',
	2 === count( tack_test_limit_cart( array( 'S' => $old, 'M' => $old ), array( 'S' => 2, 'M' => 2 ) ) )
		&& array() === tack_test_limit_cart( array( 'S' => $old, 'M' => $old ), array( 'S' => 6, 'M' => 6 ) )
);
check( 'no rule for the cart means none, whatever the page says', array() === tack_test_limit_cart( array( 'S' => $old + array( 'cartRules' => array() ) ), array( 'S' => 99 ) ) );
check( 'a SKU of digits only is matched and named', array( 'Shirt has a maximum order quantity of 10. You have 11 in your cart.' ) === tack_test_limit_cart( array( '1001' => array( $whole ) ), array( '1001' => 11 ) ), var_export( tack_test_notices(), true ) );

// A real variation line: `product_id` is the parent, `data` the chosen variation. The Store API
// validates the whole cart in every cart answer, the one to "add item" included.
$tack_variation = new class() {
	/** @var string[] The chosen values, read by the stub. */
	public $attrs = array( 'Black', 'S' );
	/** @return string */
	public function get_type() {
		return 'variation';
	}
	/** @param string $type Type. @return bool */
	public function is_type( $type ) {
		return in_array( 'variation', (array) $type, true );
	}
	/** @return string */
	public function get_sku() {
		return 'TEE-BK-S';
	}
	/** @return string WooCommerce leaves the options out of the name of a product with three attributes. */
	public function get_name() {
		return 'Tee';
	}
	/** @return string */
	public function get_title() {
		return 'Tee';
	}

};
require_once __DIR__ . '/formatted-variation-stub.php';
require_once TACK_QUOTES_DIR . 'includes/class-tack-block-product.php';
tack_test_set_cart( array( array( 'sku' => 'x', 'qty' => 1, 'name' => 'x' ) ) );
$tack_lines = new class( $tack_variation ) {
	/** @var object */
	private $data;
	/** @param object $data The variation. */
	public function __construct( $data ) {
		$this->data = $data;
	}
	/** @return array */
	public function get_cart() {
		return array(
			'k' => array(
				'product_id'   => 10,
				'variation_id' => 11,
				'quantity'     => 18,
				'data'         => $this->data,
			),
		);
	}
};
$tack_answer = array(
	'order-limits?sku=TEE-BK-S' => array(
		'status'    => 'limited',
		'cartRules' => array( array( 'group' => null, 'wholeProduct' => false ) + $whole ),
	),
);
$tack_errors = new class() {
	/** @var string[] */
	public $said = array();
	/** @param string $code Code. @param string $message Message. */
	public function add( $code, $message ) {
		$this->said[] = $code . ': ' . $message;
	}
};
( new Tack_B2B_Notices( new Tack_Test_Notices_Client( $tack_answer ) ) )->add_store_api_cart_errors( $tack_errors, $tack_lines );
check(
	'a variation is held to the rule on its own SKU on the Store API path',
	array( 'tackquote_order_limit: Tee (Black, S) has a maximum order quantity of 10. You have 18 in your cart.' ) === $tack_errors->said,
	var_export( $tack_errors->said, true )
);
$tack_said = array();
foreach ( array( array( 'min' => null, 'max' => 10 ), array( 'min' => 30, 'max' => null ) ) as $tack_bound ) {
	$tack_all = array(
		'order-limits?sku=TEE-BK-S' => array(
			'status'    => 'limited',
			'cartRules' => array( $tack_bound + $whole ),
		),
	);
	$tack_said = array_merge( $tack_said, ( new Tack_B2B_Notices( new Tack_Test_Notices_Client( $tack_all ) ) )->order_limit_violations( $tack_lines ) );
}
check(
	'a rule on the whole product keeps its name and says that all options count',
	array(
		'Tee has a maximum order quantity of 10 across all options. You have 18 in your cart.',
		'Tee has a minimum order quantity of 30 across all options. You have 18 in your cart.',
	) === $tack_said,
	var_export( $tack_said, true )
);

// ── Fail OPEN, which is the opposite requirement ────────────────────────────

$down    = new Tack_Test_Notices_Client( array( 'order-limits' => new WP_Error( 'timeout', 'Connection timed out' ) ) );
$notices = new Tack_B2B_Notices( $down );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 3, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'a TackQuote outage does NOT block checkout — nothing is refused',
	0 === count( tack_test_notices() ),
	var_export( tack_test_notices(), true )
);

// `none` is a real answer meaning "no limits apply", and must not block either.
$none    = new Tack_Test_Notices_Client( array( 'order-limits' => array( 'status' => 'none' ) ) );
$notices = new Tack_B2B_Notices( $none );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 1, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'a product with no limits is never refused',
	0 === count( tack_test_notices() ),
	var_export( tack_test_notices(), true )
);

// A rule carrying neither bound constrains nothing and must not say "minimum 0".
$empty   = new Tack_Test_Notices_Client(
	array( 'order-limits' => array( 'status' => 'limited', 'limits' => array( array( 'limitType' => 'product_qty', 'min' => null, 'max' => null ) ) ) )
);
$notices = new Tack_B2B_Notices( $empty );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 1, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'a limit rule with neither bound refuses nothing',
	0 === count( tack_test_notices() ),
	var_export( tack_test_notices(), true )
);

// One lookup per SKU per request, however many lines reference it.
$counted = new Tack_Test_Notices_Client( $min25 );
$notices = new Tack_B2B_Notices( $counted );
tack_test_reset_notices();
tack_test_set_cart(
	array(
		array( 'sku' => 'SG-100', 'qty' => 30, 'name' => 'Safety Gloves' ),
		array( 'sku' => 'SG-100', 'qty' => 30, 'name' => 'Safety Gloves' ),
	)
);
$notices->enforce_order_limits();
$notices->enforce_order_limits();
check(
	'the limit for a SKU is looked up once, not once per line or per call',
	1 === $counted->calls,
	'calls=' . $counted->calls
);

// ── Gating ──────────────────────────────────────────────────────────────────

tack_test_set_option( 'tack_quotes_api_key', '' );
$nokey   = new Tack_Test_Notices_Client( $min25 );
$notices = new Tack_B2B_Notices( $nokey );
tack_test_reset_notices();
tack_test_set_cart( array( array( 'sku' => 'SG-100', 'qty' => 1, 'name' => 'Safety Gloves' ) ) );
$notices->enforce_order_limits();
check(
	'no API key means no lookup and nothing refused',
	0 === count( tack_test_notices() ) && 0 === $nokey->calls,
	'calls=' . $nokey->calls
);
tack_test_set_option( 'tack_quotes_api_key', 'tk_test_key' );

check(
	'both switches are OFF by default, so an update cannot start refusing orders',
	false === Tack_B2B_Notices::is_enabled(),
	'is_enabled() was true with both options unset'
);

// ── Buyer group ─────────────────────────────────────────────────────────────

$grouped = new Tack_Test_Notices_Client(
	array( 'buyer-group' => array( 'status' => 'grouped', 'name' => 'Tier 2 — Distributor', 'code' => 'TIER2' ) )
);
$notices = new Tack_B2B_Notices( $grouped );
$group   = $notices->buyer_group();
check(
	'a grouped buyer gets their group name',
	is_array( $group ) && 'Tier 2 — Distributor' === $group['name'],
	var_export( $group, true )
);

$ungrouped = new Tack_Test_Notices_Client( array( 'buyer-group' => array( 'status' => 'none' ) ) );
$notices   = new Tack_B2B_Notices( $ungrouped );
check(
	'a buyer in no group gets no badge rather than an empty one',
	null === $notices->buyer_group(),
	'expected null'
);

tack_test_set_logged_in( false, '' );
$anon    = new Tack_Test_Notices_Client( array( 'buyer-group' => array( 'status' => 'grouped', 'name' => 'Tier 2' ) ) );
$notices = new Tack_B2B_Notices( $anon );
check(
	'an anonymous visitor is never asked about, and gets no badge',
	null === $notices->buyer_group() && 0 === $anon->calls,
	'calls=' . $anon->calls
);
tack_test_set_logged_in( true, 'buyer@trade-customer.test' );

// ── The privilege-escalation path, and the guard that closes it ─────────────
//
// TackQuote resolves a buyer — price book, group, and through the group their
// PAYMENT TERMS — from the email this plugin sends. WooCommerce lets a customer
// change their own email on My Account with no verification at all:
// `WC_Form_Handler::save_account_details()` demands the current password only
// when the PASSWORD changes, and otherwise calls `wp_update_user()` directly
// (read from the installed WooCommerce 11.1 source).
//
// Its only protection is `email_exists()`, which refuses an address already
// held by another WORDPRESS user. That is the gap: a TackQuote buyer approved
// for Net-30 who never registered on this store is not a WordPress user, so
// their address is free to take. Register, retype their email, reload.

tack_test_reset_user_meta();
tack_test_set_logged_in( true, 'attacker@example.test' );

// First sight of an account records the address without flagging it — otherwise
// upgrading the plugin would strip entitlements from every existing customer.
Tack_B2B_Notices::flag_email_change( 1 );
$c = new Tack_Test_Notices_Client( array( 'buyer-group' => array( 'status' => 'grouped', 'name' => 'Tier 3', 'code' => 'TIER3' ) ) );
$n = new Tack_B2B_Notices( $c );
check(
	'an account seen for the first time is NOT flagged, so an upgrade strips nobody',
	is_array( $n->buyer_group() ),
	'expected the group to resolve'
);

// Now the customer changes their own email to an approved buyer's address.
tack_test_set_logged_in( true, 'approved-net30-buyer@example.test' );
Tack_B2B_Notices::flag_email_change( 1 );

$c2 = new Tack_Test_Notices_Client( array( 'buyer-group' => array( 'status' => 'grouped', 'name' => 'Tier 3', 'code' => 'TIER3' ) ) );
$n2 = new Tack_B2B_Notices( $c2 );
check(
	'a SELF-CHANGED email no longer resolves a buyer, so the group cannot be inherited',
	null === $n2->buyer_group(),
	'group was still resolved after an unverified email change'
);
check(
	'...and it is not even asked about, so nothing leaks to TackQuote either',
	0 === $c2->calls,
	'calls=' . $c2->calls
);
check(
	'...and it reads as ANONYMOUS, not as an outage — so a restricted method is refused, not granted',
	'anonymous' === $n2->buyer_group_status(),
	'status=' . $n2->buyer_group_status()
);

// A store with its own verification can opt back in, explicitly.
tack_test_add_filter_return( 'tackquote_trust_unverified_email', true );
$c3 = new Tack_Test_Notices_Client( array( 'buyer-group' => array( 'status' => 'grouped', 'name' => 'Tier 3', 'code' => 'TIER3' ) ) );
$n3 = new Tack_B2B_Notices( $c3 );
check(
	'a store that verifies email another way can opt back in through the filter',
	is_array( $n3->buyer_group() ),
	'filter did not restore trust'
);
tack_test_clear_filter_returns();
tack_test_reset_user_meta();

// Clean up for later test files.
tack_test_set_logged_in( false, '' );
tack_test_set_cart( array() );
tack_test_reset_notices();
