<?php
/**
 * TackQuote storefront quote rules: products made quote-only, or their price
 * hidden, by a rule the seller keeps in TackQuote (by product category, by
 * company, or by buyer group).
 *
 * The rule is decided by TackQuote's ONE resolver (`GET /storefront/v1/quote-rules`):
 * company rule > buyer-group rule > category rule > the product's own setting >
 * default. This plugin asks it with its secret key (`X-Api-Key`), the product id,
 * the product's category term ids (`categories=12,15`, the merchant's own server
 * says which categories a product is in) and, for a signed-in customer, the
 * trusted account email, exactly as every other `/storefront/v1/*` read.
 *
 * Enforcement is server-side, on this store:
 *   - `woocommerce_add_to_cart_validation` refuses adding a quote-only product,
 *     whatever sent the request (a form, `?add-to-cart=`, a cached page);
 *   - `woocommerce_store_api_validate_add_to_cart` does the same for Blocks;
 *   - `woocommerce_check_cart_items` (cart AND checkout) removes a quote-only
 *     line a cart already held, so checkout cannot complete with one;
 *   - `woocommerce_store_api_cart_errors` refuses the Blocks cart and checkout
 *     while it holds a quote-only line (the Store API's own cart validation);
 *   - `woocommerce_is_purchasable` on the single product page withdraws the
 *     Add to cart button there; the TackQuote quote button stays.
 * `hide_price` replaces the price HTML on the single product page and takes the
 * price out of that page's JSON as well: the variation form's per-variation data
 * (`woocommerce_available_variation`: `display_price`, `display_regular_price`,
 * `price_html`, also served by the get_variation AJAX call) and the product's
 * JSON-LD (`woocommerce_structured_data_product`: `offers` removed). It is a
 * DISPLAY rule, not a secret: WooCommerce's public Store API
 * (`/wp-json/wc/store/v1/products`) still answers the price, and a product that
 * is not also quote-only shows its price in the cart.
 *
 * Fails safe to the CURRENT behaviour: no capability on the server's ping, no
 * key, a timeout, an error or an `unknown` answer change nothing, EXCEPT that a
 * failed call reuses the last answer TackQuote gave for the same product and
 * customer within {@see LAST_KNOWN_TTL} (so an outage does not reopen a
 * quote-only product to checkout). With no such answer the product is not
 * restricted: that window (a product never looked up while TackQuote is
 * unreachable) is documented in the readme. `allow_purchase` never lifts this
 * plugin's own quote-only settings (store mode, per-product checkbox); it only
 * means "no rule restricts this product".
 *
 * Calls are skipped entirely while the ping says the tenant keeps no live rule
 * (`quoteRulesLive: false`, re-read every ten minutes), and for
 * {@see FAIL_TTL} seconds after any failed call (a site-wide breaker, so an
 * outage costs one timeout, not one per product).
 *
 * Answers are cached in a transient for {@see CACHE_TTL} seconds per product and
 * customer (key: a salted hash, never the address; every guest shares one key).
 * Product listings never ASK (one request per card would slow every shop page):
 * a card uses only an answer already cached, so hide_price reaches a listing once
 * the product page, the cart or another shopper has looked the product up.
 * Adding to the cart does ask, so a listing's button is refused with a notice
 * that says why.
 *
 * @package TackQuote
 * @since   1.18.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storefront quote rules from TackQuote.
 */
class Tack_Quote_Rules {

	/** The ping capability a server that has the route advertises. */
	const CAPABILITY = 'quote_rules';

	/** Transient prefix (suffix: a salted hash of product, categories and customer). */
	const CACHE_PREFIX = 'tack_qr_';

	/** Seconds an answer is reused: a seller's change reaches the store within this. */
	const CACHE_TTL = 120;

	/** Seconds a failed call is remembered, so an outage does not slow every page. */
	const FAIL_TTL = 60;

	/** Seconds the last answer per product and customer is kept, for use when a call fails. */
	const LAST_KNOWN_TTL = DAY_IN_SECONDS;

	/** Last-known-good transient prefix (same suffix as CACHE_PREFIX). */
	const LAST_KNOWN_PREFIX = 'tack_qrl_';

	/** The site-wide breaker: set for FAIL_TTL after any failed call. */
	const DOWN_TRANSIENT = 'tack_qr_down';

	/** The call's timeout, in seconds: a page waits at most this long. */
	const TIMEOUT = 2;

	/** Most category ids sent (the server reads at most 50). */
	const MAX_CATEGORIES = 50;

	/**
	 * API client.
	 *
	 * @var Tack_Api_Client|null
	 */
	private $client;

	/**
	 * Answers already read in this request, by cache key.
	 *
	 * @var array<string,array|null>
	 */
	private $memo = array();

	/**
	 * Constructor.
	 *
	 * @param Tack_Api_Client|null $client API client (tests pass a stub).
	 */
	public function __construct( $client = null ) {
		$this->client = $client;
	}

	/**
	 * Register the hooks.
	 */
	public function init() {
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 20, 3 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( $this, 'validate_store_api_add_to_cart' ), 20, 1 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart' ), 20 );
		add_action( 'woocommerce_store_api_cart_errors', array( $this, 'store_api_cart_errors' ), 20, 2 );
		add_filter( 'woocommerce_is_purchasable', array( $this, 'is_purchasable' ), 30, 2 );
		add_filter( 'woocommerce_get_price_html', array( $this, 'price_html' ), 30, 2 );
		add_filter( 'woocommerce_available_variation', array( $this, 'variation_data' ), 30, 3 );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'structured_data' ), 30, 2 );
		add_action( Tack_Api_Client::QUOTE_RULES_LIVE_HOOK, array( $this, 'refresh_live' ) );
	}

	/**
	 * WP-Cron: re-read the ping's `quoteRulesLive` outside any shopper's request.
	 */
	public function refresh_live() {
		$client = $this->client();
		if ( method_exists( $client, 'refresh_quote_rules_live' ) ) {
			$client->refresh_quote_rules_live();
		}
	}

	/**
	 * The API client, built on first use.
	 *
	 * @return Tack_Api_Client
	 */
	private function client() {
		if ( ! $this->client ) {
			$this->client = new Tack_Api_Client();
		}
		return $this->client;
	}

	/**
	 * The parent product id for a variation, else the product's own id.
	 *
	 * @param WC_Product $product Product.
	 * @return int
	 */
	private static function rule_product_id( $product ) {
		$parent = (int) $product->get_parent_id();
		return $parent > 0 ? $parent : (int) $product->get_id();
	}

	/**
	 * The product's category term ids (the parent's, for a variation) WITH every
	 * ancestor category, sorted: a rule on "Tools" covers a product filed under
	 * "Tools > Saws". Null when there are more than MAX_CATEGORIES, so no
	 * list is sent and TackQuote reads category membership as unknown (a cut list
	 * could drop the one category a rule names).
	 *
	 * @param int $product_id Product id.
	 * @return int[]|null
	 */
	public static function category_ids( $product_id ) {
		$terms = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_filter( array_map( 'intval', $terms ) ) as $id ) {
			$ids[] = $id;
			foreach ( (array) get_ancestors( $id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				$ids[] = (int) $ancestor;
			}
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( count( $ids ) > self::MAX_CATEGORIES ) {
			return null;
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * The rule TackQuote resolves for a product and the current customer.
	 *
	 * @param WC_Product|null $product Product.
	 * @param bool            $ask     False: answer only from the caches, never call
	 *                                 TackQuote (a shop-loop card).
	 * @return array|null `{action, minQuantity, minValue}` when a rule applies; null for
	 *                    no rule, unknown, or a failure with no last-known answer.
	 */
	public function rule_for( $product, $ask = true ) {
		if ( ! $product || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return null;
		}
		$product_id = self::rule_product_id( $product );
		if ( $product_id <= 0 ) {
			return null;
		}
		$client = $this->client();
		$email  = (string) Tack_B2B_Notices::trusted_buyer_email();
		// A guest, or a signed-in customer TackQuote is told nothing about, is asked as a
		// guest, so every such shopper shares one cache key.
		$user_id    = ( '' !== $email && is_user_logged_in() ) ? (int) get_current_user_id() : 0;
		$categories = self::category_ids( $product_id );
		$suffix     = substr( wp_hash( 'quote-rules|' . $product_id . '|' . ( null === $categories ? '-' : implode( ',', $categories ) ) . '|' . strtolower( $email ) . '|' . $user_id ), 0, 20 );
		$key        = self::CACHE_PREFIX . $suffix;
		$last_key   = self::LAST_KNOWN_PREFIX . $suffix;

		if ( array_key_exists( $key, $this->memo ) ) {
			return $this->memo[ $key ];
		}
		if ( ! $client->supports( self::CAPABILITY ) ) {
			// A failed ping wipes the capability list for ten minutes:
			// the last answer still stands then, so an outage does not reopen a
			// quote-only product. Otherwise (an older server, no key) nothing applies.
			$down               = method_exists( $client, 'last_ping_failure' ) && '' !== (string) $client->last_ping_failure();
			$this->memo[ $key ] = $down ? $this->last_known( $last_key ) : null;
			return $this->memo[ $key ];
		}
		// The ping says the tenant keeps no live rule: nothing to ask.
		if ( method_exists( $client, 'quote_rules_live' ) && false === $client->quote_rules_live() ) {
			return null;
		}
		$cached = get_transient( $key );
		if ( is_array( $cached ) && array_key_exists( 'rule', $cached ) ) {
			$this->memo[ $key ] = is_array( $cached['rule'] ) ? $cached['rule'] : null;
			return $this->memo[ $key ];
		}
		if ( ! $ask && 'unavailable' !== $cached ) {
			// A listing card: the last answer, NOT memoised, so the product page's own
			// lookup later in this request still asks.
			return $this->last_known( $last_key );
		}
		if ( 'unavailable' === $cached || false !== get_transient( self::DOWN_TRANSIENT ) ) {
			// No call now (a recent failure, or the breaker): the last answer.
			$this->memo[ $key ] = $this->last_known( $last_key );
			return $this->memo[ $key ];
		}

		$query = array( 'product' => (string) $product_id );
		if ( null !== $categories ) {
			$query['categories'] = implode( ',', $categories );
		}
		if ( '' !== $email ) {
			$query['buyerEmail'] = $email;
			if ( $user_id > 0 ) {
				$query['buyerExternalId'] = (string) $user_id;
			}
		}
		$path = '/storefront/v1/quote-rules?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		// The key in X-Api-Key ONLY: v1 refuses a second credential (Tack_Api_Client::request()).
		$answer = $client->request( 'GET', $path, null, self::TIMEOUT, array( 'Authorization' => null ) );

		if ( is_wp_error( $answer ) || ! is_array( $answer ) || ! isset( $answer['status'] ) ) {
			set_transient( $key, 'unavailable', self::FAIL_TTL );
			set_transient( self::DOWN_TRANSIENT, 1, self::FAIL_TTL );
			$this->memo[ $key ] = $this->last_known( $last_key );
			return $this->memo[ $key ];
		}
		$rule = self::rule_of( $answer );
		set_transient( $key, array( 'rule' => $rule ), self::CACHE_TTL );
		// `unknown` is not an answer to keep: it says TackQuote could not tell.
		if ( 'ok' === $answer['status'] ) {
			set_transient( $last_key, array( 'rule' => $rule ), self::LAST_KNOWN_TTL );
		}
		$this->memo[ $key ] = $rule;
		return $rule;
	}

	/**
	 * The last answer TackQuote gave for this product and customer (at most a day old),
	 * used when a call cannot be made or fails. Null when there is none.
	 *
	 * @param string $last_key Last-known transient key.
	 * @return array|null
	 */
	private function last_known( $last_key ) {
		$last = get_transient( $last_key );
		return is_array( $last ) && isset( $last['rule'] ) && is_array( $last['rule'] ) ? $last['rule'] : null;
	}

	/**
	 * Pure: the server's answer to a rule, or null.
	 *
	 * @param array $answer Decoded `QuoteRulesResult`.
	 * @return array|null
	 */
	public static function rule_of( $answer ) {
		if ( ! is_array( $answer ) || ! isset( $answer['status'], $answer['action'] ) || 'ok' !== $answer['status'] ) {
			return null;
		}
		$action = $answer['action'];
		if ( ! in_array( $action, array( 'quote_only', 'hide_price', 'allow_purchase', 'quote_minimum' ), true ) ) {
			return null;
		}
		$min_qty = isset( $answer['minQuantity'] ) && is_int( $answer['minQuantity'] ) && $answer['minQuantity'] > 0 ? $answer['minQuantity'] : null;
		$min_val = isset( $answer['minValue'] ) && is_numeric( $answer['minValue'] ) && (float) $answer['minValue'] > 0 ? (float) $answer['minValue'] : null;
		return array(
			'action'      => $action,
			'minQuantity' => $min_qty,
			'minValue'    => $min_val,
		);
	}

	/**
	 * Is the product quote-only for the current customer under TackQuote's rules?
	 *
	 * @param WC_Product|null $product Product.
	 * @return bool
	 */
	public function is_quote_only( $product ) {
		$rule = $this->rule_for( $product );
		return is_array( $rule ) && 'quote_only' === $rule['action'];
	}

	/**
	 * The sentence a shopper reads when a quote-only product is refused.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	private static function refusal( $product ) {
		/* translators: %s: product name. */
		return sprintf( __( '"%s" is available by quote only. Use the quote button to request pricing.', 'tackquote' ), wp_strip_all_tags( $product->get_name() ) );
	}

	/**
	 * `woocommerce_add_to_cart_validation`: refuse a quote-only product.
	 *
	 * @param bool $passed     Validation so far.
	 * @param int  $product_id Product id.
	 * @param int  $quantity   Quantity.
	 * @return bool
	 */
	public function validate_add_to_cart( $passed, $product_id, $quantity = 1 ) {
		unset( $quantity );
		if ( ! $passed ) {
			return $passed;
		}
		$product = wc_get_product( (int) $product_id );
		if ( $product && $this->is_quote_only( $product ) ) {
			wc_add_notice( self::refusal( $product ), 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * `woocommerce_store_api_validate_add_to_cart`: the Blocks cart's twin ("Functions
	 * hooking into this should throw an \Exception to prevent add to cart").
	 *
	 * @param WC_Product $product Product.
	 * @throws Exception When the product is quote-only.
	 */
	public function validate_store_api_add_to_cart( $product ) {
		if ( $product && $this->is_quote_only( $product ) ) {
			throw new Exception( esc_html( self::refusal( $product ) ) );
		}
	}

	/**
	 * `woocommerce_check_cart_items` (cart and checkout): drop quote-only lines a cart
	 * already held, with a notice, so checkout cannot complete with one.
	 */
	public function check_cart() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $cart_key => $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			if ( $product && $this->is_quote_only( $product ) ) {
				WC()->cart->remove_cart_item( $cart_key );
				wc_add_notice( self::refusal( $product ), 'error' );
			}
		}
	}

	/**
	 * `woocommerce_store_api_cart_errors` (Blocks cart and checkout): an error per
	 * quote-only line, so the Store API refuses checkout while the cart holds one.
	 *
	 * @param WP_Error $errors Errors collected so far.
	 * @param WC_Cart  $cart   The cart.
	 */
	public function store_api_cart_errors( $errors, $cart ) {
		if ( ! is_object( $errors ) || ! method_exists( $errors, 'add' ) || ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			if ( $product && $this->is_quote_only( $product ) ) {
				$errors->add( 'tackquote_quote_only', self::refusal( $product ) );
			}
		}
	}

	/**
	 * Is this the single product page's own product (not a related-products card)?
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private static function is_page_product( $product ) {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return false;
		}
		$page = (int) get_queried_object_id();
		return $page > 0 && self::rule_product_id( $product ) === $page;
	}

	/**
	 * `woocommerce_is_purchasable` on the single product page: withdraw Add to cart.
	 *
	 * @param bool       $purchasable Purchasable so far.
	 * @param WC_Product $product     Product.
	 * @return bool
	 */
	public function is_purchasable( $purchasable, $product ) {
		if ( ! $purchasable || ! $product || ! self::is_page_product( $product ) ) {
			return $purchasable;
		}
		return $this->is_quote_only( $product ) ? false : $purchasable;
	}

	/**
	 * Does TackQuote hide this product's price from the current customer?
	 *
	 * @param WC_Product|null $product Product (a variation is read through its parent).
	 * @param bool            $ask     False reads only the cache and never calls TackQuote.
	 * @return bool
	 */
	public function hides_price( $product, $ask = true ) {
		$rule = $this->rule_for( $product, $ask );
		return is_array( $rule ) && 'hide_price' === $rule['action'];
	}

	/**
	 * The markup a hidden price is replaced with.
	 *
	 * @return string
	 */
	private static function price_on_request_html() {
		return '<span class="tack-price-on-request">' . esc_html__( 'Price on request', 'tackquote' ) . '</span>';
	}

	/**
	 * `woocommerce_available_variation` (the variation form's JSON and the get_variation
	 * AJAX answer): no price under hide_price. Not limited to the product page, because
	 * the AJAX call is not a product page request.
	 *
	 * @param array      $data      Variation data.
	 * @param WC_Product $variable  The variable product.
	 * @param WC_Product $variation The variation.
	 * @return array
	 */
	public function variation_data( $data, $variable = null, $variation = null ) {
		$product = $variable ? $variable : $variation;
		if ( ! is_array( $data ) || ! $product || ! $this->hides_price( $product ) ) {
			return $data;
		}
		$data['display_price']         = '';
		$data['display_regular_price'] = '';
		$data['price_html']            = self::price_on_request_html();
		return $data;
	}

	/**
	 * `woocommerce_structured_data_product`: no `offers` (they carry the price) under
	 * hide_price. The second argument is the product, per WC_Structured_Data; when a
	 * caller omits it the markup is left as it is (UNVERIFIED that every WooCommerce
	 * version passes it; checked against trunk's documented filter only).
	 *
	 * @param array           $markup  Product JSON-LD.
	 * @param WC_Product|null $product Product.
	 * @return array
	 */
	public function structured_data( $markup, $product = null ) {
		// The product page only, like price_html: WooCommerce also emits this in the shop
		// loop, and a listing must not cost one request per card.
		if ( ! is_array( $markup ) || ! $product || ! self::is_page_product( $product ) || ! $this->hides_price( $product ) ) {
			return $markup;
		}
		unset( $markup['offers'] );
		return $markup;
	}

	/**
	 * `woocommerce_get_price_html` on the single product page: hide_price.
	 *
	 * @param string     $html    Price HTML.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function price_html( $html, $product ) {
		if ( ! $product ) {
			return $html;
		}
		// The product page asks; a shop or category card only reads what is cached
		// (no request per card).
		return $this->hides_price( $product, self::is_page_product( $product ) ) ? self::price_on_request_html() : $html;
	}
}
