<?php
/**
 * Order limits and the buyer-group badge, resolved by TackQuote.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHAT THESE ARE
 * ─────────────────────────────────────────────────────────────────────────────
 * Two things a trade customer needs to see BEFORE checkout, and which a B2B
 * store is expected to have:
 *
 *   · ORDER LIMITS — "minimum order 25 units". TackQuote already holds these as
 *     `order_limit_rules` and enforces them when a quote is converted, but a
 *     WooCommerce shopper never saw them: they filled a cart, went to checkout,
 *     and the order was refused (or worse, accepted and then rejected by the
 *     seller). The rule existed and the storefront could not read it.
 *   · BUYER GROUP — "You're on Tier 2 pricing". Without it, a discounted price
 *     appears with no explanation, which reads as a pricing error rather than
 *     as the negotiated rate it is.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * A LIMIT THAT ONLY WARNS IS NOT A LIMIT
 * ─────────────────────────────────────────────────────────────────────────────
 * The notice on the product page is a courtesy. The enforcement is on
 * `woocommerce_check_cart_items`, which runs on the cart AND on checkout, and
 * which is the only place that can actually stop the order. Rendering the
 * notice without that hook would produce a store that displays "minimum 25" and
 * cheerfully takes an order for 3.
 *
 * The reverse mistake is worse, so it is guarded explicitly: if TackQuote cannot
 * be reached, NOTHING is blocked. A checkout that fails closed on a network
 * timeout is a store that cannot take orders when its supplier's API is slow.
 * An unenforced minimum costs a conversation; an unavailable checkout costs the
 * day's revenue.
 *
 * @package TackQuotes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

/**
 * Renders and enforces TackQuote order limits, and shows the buyer group.
 */
class Tack_B2B_Notices {

	/** Show the minimum/maximum order notice and enforce it. */
	const OPTION_ORDER_LIMITS = 'tack_quotes_enable_order_limits';

	/** The kinds of limit the cart is checked against. Any other kind is not applied by this store. */
	const ENFORCED_LIMITS = array( 'product_qty', 'per_product_qty' );

	/** Show the buyer-group badge. */
	const OPTION_BUYER_GROUP = 'tack_quotes_enable_buyer_group';

	/**
	 * Interactive timeout, in seconds.
	 *
	 * Checkout must not hang on Tack being slow — see the fail-open note above.
	 */
	const TIMEOUT = 5;

	/**
	 * API client.
	 *
	 * @var Tack_Api_Client
	 */
	private $client;

	/**
	 * Limits per SKU for this request. `false` means "asked, no answer".
	 *
	 * @var array<string, array|false>
	 */
	private $limits = array();

	/**
	 * What the cart must enforce, per SKU answered with `cartRules`.
	 *
	 * @var array<string, array[]>
	 */
	private $rules = array();

	/**
	 * SKUs whose lookup failed in this request.
	 *
	 * @var array<string, true>
	 */
	private $unanswered = array();

	/**
	 * Product ids whose order-limit notice was already printed this request.
	 *
	 * @var int[]
	 */
	private $limit_notice_ids = array();

	/**
	 * Buyer group for this request, or false when not yet asked.
	 *
	 * @var array|false|null
	 */
	private $group = false;

	/**
	 * WHY there is no group, which is not the same question as whether there is one.
	 *
	 * `''` not asked yet · `grouped` · `none` (TackQuote answered: this buyer
	 * belongs to no group) · `anonymous` (nobody signed in, or the identity is
	 * not trusted) · `unavailable` (TackQuote could not be reached).
	 *
	 * The distinction is load-bearing for `Tack_Group_Restrictions`. Collapsing
	 * all four into `null` meant a buyer TackQuote had DEFINITIVELY placed in no
	 * group was treated exactly like an outage — and since an outage must not
	 * block checkout, that buyer was handed every restricted payment method.
	 * "We could not ask" and "we asked, and the answer is no" need opposite
	 * defaults.
	 *
	 * @var string
	 */
	private $group_status = '';

	/**
	 * Constructor.
	 *
	 * @param Tack_Api_Client|null $client Injected in tests; built here otherwise.
	 */
	public function __construct( $client = null ) {
		$this->client = $client instanceof Tack_Api_Client ? $client : new Tack_Api_Client();
	}

	/**
	 * Is either half switched on?
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return self::order_limits_enabled() || self::buyer_group_enabled();
	}

	/**
	 * Is the order-limits half on? 1.13.0: TackQuote's switch when it decides; see
	 * Tack_Store_Settings::enabled().
	 *
	 * @return bool
	 */
	public static function order_limits_enabled() {
		return Tack_Store_Settings::enabled( Tack_Store_Settings::ORDER_LIMITS );
	}

	/**
	 * Is the buyer-group badge on? Same rule.
	 *
	 * @return bool
	 */
	public static function buyer_group_enabled() {
		return Tack_Store_Settings::enabled( Tack_Store_Settings::BUYER_GROUP );
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		if ( self::order_limits_enabled() ) {
			// The courtesy.
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_order_limit_notice' ), 24 );
			// Block themes: above the Add to Cart block (see Tack_Block_Product).
			foreach ( Tack_Block_Product::ADD_TO_CART_BLOCKS as $block_name ) {
				add_filter( 'render_block_' . $block_name, array( $this, 'prepend_order_limit_notice' ), 10, 3 );
			}
			// The enforcement. Runs on the cart page AND on checkout (classic templates).
			add_action( 'woocommerce_check_cart_items', array( $this, 'enforce_order_limits' ) );

			/*
			 * The same enforcement for the Cart and Checkout BLOCKS. The Store API still
			 * fires `woocommerce_check_cart_items` but marks it deprecated there, because
			 * it has to capture `wc_add_notice()` output and convert it: "prefer
			 * `woocommerce_store_api_cart_errors`, which passes a WP_Error to callbacks
			 * directly" (WooCommerce Blocks `hooks/actions.md`; fired from
			 * `src/StoreApi/Utilities/CartController.php` with `( WP_Error $errors, WC_Cart $cart )`).
			 * Both are registered so a store on either checkout is covered, and the
			 * Blocks one does not depend on the deprecated bridge surviving an update.
			 */
			add_action( 'woocommerce_store_api_cart_errors', array( $this, 'add_store_api_cart_errors' ), 10, 2 );
		}

		if ( self::buyer_group_enabled() ) {
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_buyer_group_badge' ), 4 );
		}
	}

	/**
	 * The limits for a SKU, or null when Tack has no answer.
	 *
	 * @param string $sku Product SKU.
	 * @return array|null array{min:int|null,max:int|null,accountSpecific:bool}
	 */
	public function limits_for( $sku ) {
		if ( array_key_exists( $sku, $this->limits ) ) {
			return false === $this->limits[ $sku ] ? null : $this->limits[ $sku ];
		}
		// Remembered before the call, so a failure is not retried on every line.
		$this->limits[ $sku ] = false;

		if ( ! $this->should_ask() ) {
			return null;
		}

		// `/storefront/v1/order-limits` (1.10.0), falling back to the legacy
		// `/storefront-b2b/order-limits` inside the client when v1 is absent.
		$response = $this->client->get_order_limits( $sku, $this->buyer_email() );
		if ( is_wp_error( $response ) ) {
			$this->log( 'order-limits lookup failed: ' . $response->get_error_message() );
			$this->unanswered[ $sku ] = true;
			return null;
		}
		$rules = is_array( $response ) ? self::cart_rules_of( $response ) : null;
		if ( null !== $rules ) {
			$this->rules[ $sku ] = $rules;
		}

		// Anything that is not an explicit `limited` means there is nothing to
		// show and nothing to enforce. `none` and `unlinked` are both that.
		$status = isset( $response['status'] ) ? (string) $response['status'] : '';
		if ( 'limited' !== $status || empty( $response['limits'] ) || ! is_array( $response['limits'] ) ) {
			return null;
		}

		/*
		 * Both routes answer the same order-limit shape:
		 * `{limitType, sku, min, max, currency, message}`. Up to 1.8.x this read
		 * `minQuantity` / `maxQuantity`, keys no server version has ever sent, so
		 * every limit read as "no bounds" and nothing was shown or enforced. Only a
		 * QUANTITY rule bounds a line's quantity: an `order_total` rule's `min` is
		 * money, and reading it as a quantity would refuse carts for the wrong reason.
		 */
		$first = null;
		foreach ( $response['limits'] as $limit ) {
			if ( is_array( $limit ) && isset( $limit['limitType'] ) && in_array( $limit['limitType'], self::ENFORCED_LIMITS, true ) ) {
				$first = $limit;
				break;
			}
		}
		if ( null === $first ) {
			return null;
		}
		$out = array(
			'min'             => isset( $first['min'] ) && is_numeric( $first['min'] ) ? (int) $first['min'] : null,
			'max'             => isset( $first['max'] ) && is_numeric( $first['max'] ) ? (int) $first['max'] : null,
			'accountSpecific' => ! empty( $response['accountSpecific'] ),
		);

		// A rule carrying neither bound constrains nothing, and saying
		// "minimum 0" would be noise on every product page.
		if ( null === $out['min'] && null === $out['max'] ) {
			return null;
		}

		$this->limits[ $sku ] = $out;
		return $out;
	}

	/**
	 * The courtesy notice on the product page.
	 *
	 * Printed once per product: on a block theme the Add to Cart block filter and
	 * the classic summary hook can both reach it.
	 *
	 * @param WC_Product|string|null $for_product The product; anything else (a hook's
	 *                                            empty argument) means the page's global
	 *                                            product.
	 */
	public function render_order_limit_notice( $for_product = null ) {
		$explicit = is_object( $for_product );
		if ( ! $explicit && class_exists( 'Tack_Block_Product' ) && Tack_Block_Product::is_compat_hook() ) {
			// WooCommerce's block-template compatibility layer fires this above the
			// excerpt; the Add to Cart block filter renders the notice by the form.
			return;
		}
		$product = $explicit ? $for_product : ( $GLOBALS['product'] ?? null );
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_sku' ) ) {
			return;
		}
		$product_id = method_exists( $product, 'get_id' ) ? (int) $product->get_id() : 0;
		if ( $product_id && in_array( $product_id, $this->limit_notice_ids, true ) ) {
			return;
		}
		if ( $product_id ) {
			$this->limit_notice_ids[] = $product_id;
		}
		$sku = (string) $product->get_sku();
		if ( '' === $sku ) {
			return;
		}

		$limits = $this->limits_for( $sku );
		if ( null === $limits ) {
			return;
		}

		echo '<p class="tackquote-order-limit">' . esc_html( $this->limit_sentence( $limits ) ) . '</p>';
	}

	/**
	 * `render_block_woocommerce/add-to-cart-form` and `.../add-to-cart-with-options`:
	 * the courtesy notice directly above the block, where the classic template
	 * puts it (summary priority 24, just before the add-to-cart form at 30).
	 *
	 * @since 1.10.0
	 *
	 * @param string               $block_content Rendered block.
	 * @param array                $parsed_block  Parsed block (unused).
	 * @param WP_Block|object|null $instance      Block instance; its `postId` context names the product.
	 * @return string
	 */
	public function prepend_order_limit_notice( $block_content, $parsed_block = array(), $instance = null ) {
		$product = Tack_Block_Product::from_block( $instance );
		if ( null === $product ) {
			return $block_content;
		}
		ob_start();
		$this->render_order_limit_notice( $product );
		return (string) ob_get_clean() . (string) $block_content;
	}

	/**
	 * Stop a cart that breaks a limit, on the cart page and at checkout.
	 *
	 * Adds a WooCommerce error notice, which is what blocks the order — this is
	 * the hook WooCommerce itself uses for stock validation.
	 */
	public function enforce_order_limits() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		foreach ( $this->order_limit_violations( WC()->cart ) as $message ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * The same check for the Cart and Checkout blocks.
	 *
	 * Fired by the Store API with its own error collector. Every violation is
	 * added under ONE code, `tackquote_order_limit`, so a block or a theme can
	 * recognise the plugin's refusals without parsing the sentence.
	 *
	 * @since 1.10.0
	 *
	 * @param WP_Error $errors Error collector the Store API passes.
	 * @param WC_Cart  $cart   The cart being validated.
	 */
	public function add_store_api_cart_errors( $errors, $cart ) {
		if ( ! is_object( $errors ) || ! method_exists( $errors, 'add' ) ) {
			return;
		}
		foreach ( $this->order_limit_violations( $cart ) as $message ) {
			$errors->add( 'tackquote_order_limit', $message );
		}
	}

	/**
	 * Every order-limit violation in a cart, as the sentence the shopper reads.
	 *
	 * Shared by the classic and the Store API enforcement so the two cannot drift:
	 * a limit the classic cart refuses is refused by the blocks too, in the same
	 * words. Returns an empty array when nothing is wrong, when TackQuote has no
	 * answer (fail open; see the file header), or when there is no cart to check.
	 *
	 * @since 1.10.0
	 *
	 * @param object|null $cart WC_Cart, or anything exposing `get_cart()`.
	 * @return string[]
	 */
	public function order_limit_violations( $cart ) {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return array();
		}

		/*
		 * Quantities are summed per SKU across cart lines before checking. The
		 * same SKU can appear as several lines (a line added twice with different
		 * meta), and checking each line alone would refuse a cart of 10 + 20 against
		 * a minimum of 25 — which the buyer has in fact met. The sizes and colors of
		 * one product are then added up where the rule covers all of them (checks_of()).
		 */
		$totals = array();
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! method_exists( $item['data'], 'get_sku' ) ) {
				continue;
			}
			$sku = (string) $item['data']->get_sku();
			if ( '' === $sku ) {
				continue;
			}
			$qty            = isset( $item['quantity'] ) ? (int) $item['quantity'] : 0;
			$totals[ $sku ] = ( isset( $totals[ $sku ] ) ? $totals[ $sku ] : 0 ) + $qty;
		}

		$messages = array();
		foreach ( $this->checks_of( $totals ) as $check ) {
			$short = null !== $check['min'] && $check['qty'] < $check['min'] && $check['complete'];
			$over  = null !== $check['max'] && $check['qty'] > $check['max'];
			if ( ! $short && ! $over ) {
				continue;
			}

			list( $name, $all ) = $this->subject_of( $cart, $check['skus'], $check['whole'] );

			if ( $short ) {
				$messages[] = sprintf(
					$all
						/* translators: 1: product name, 2: minimum quantity, 3: quantity currently in the cart. */
						? __( '%1$s has a minimum order quantity of %2$d across all options. You have %3$d in your cart.', 'tackquote' )
						/* translators: 1: product name, 2: minimum quantity, 3: quantity currently in the cart. */
						: __( '%1$s has a minimum order quantity of %2$d. You have %3$d in your cart.', 'tackquote' ),
					$name,
					$check['min'],
					$check['qty']
				);
			}

			if ( $over ) {
				$messages[] = sprintf(
					$all
						/* translators: 1: product name, 2: maximum quantity, 3: quantity currently in the cart. */
						? __( '%1$s has a maximum order quantity of %2$d across all options. You have %3$d in your cart.', 'tackquote' )
						/* translators: 1: product name, 2: maximum quantity, 3: quantity currently in the cart. */
						: __( '%1$s has a maximum order quantity of %2$d. You have %3$d in your cart.', 'tackquote' ),
					$name,
					$check['max'],
					$check['qty']
				);
			}
		}

		return array_values( array_unique( $messages ) );
	}

	/**
	 * What to compare, for the quantities in a cart: each rule once.
	 *
	 * A rule on a whole product is answered for each of its sizes and colors with the same
	 * `group`, and their quantities are added up, as TackQuote does on a quote. A rule
	 * without a group holds one SKU. An older TackQuote names no rules for the cart
	 * (`cartRules`): then the product page's first quantity rule holds each SKU, as before.
	 *
	 * `complete` is false when a SKU got no answer: it might belong to the same product, so a
	 * minimum that looks unmet refuses nothing (fail open; a maximum passed is still passed).
	 *
	 * @param array<int|string, int> $totals SKU => quantity.
	 * @return array[] Each {min:int|null, max:int|null, qty:int, whole:bool, skus:string[], complete:bool}
	 */
	private function checks_of( array $totals ) {
		$checks   = array();
		$complete = true;
		foreach ( $totals as $sku => $qty ) {
			$sku    = (string) $sku; // PHP turns a numeric SKU into an integer key.
			$limits = $this->limits_for( $sku );
			$rules  = isset( $this->rules[ $sku ] ) ? $this->rules[ $sku ] : null;
			if ( null === $rules ) {
				$complete = $complete && empty( $this->unanswered[ $sku ] );
				$rules    = null === $limits ? array() : array( $limits + array( 'group' => '' ) );
			}
			foreach ( $rules as $i => $rule ) {
				$key = '' !== $rule['group'] ? 'group ' . $rule['group'] : 'sku ' . $sku . ' ' . $i;
				if ( ! isset( $checks[ $key ] ) ) {
					$checks[ $key ] = array(
						'min'   => $rule['min'],
						'max'   => $rule['max'],
						'whole' => ! empty( $rule['whole'] ),
						'qty'   => 0,
						'skus'  => array(),
					);
				}
				$checks[ $key ]['qty']   += $qty;
				$checks[ $key ]['skus'][] = $sku;
			}
		}
		foreach ( $checks as $key => $check ) {
			$checks[ $key ]['complete'] = $complete || 0 !== strpos( $key, 'group ' );
		}
		return array_values( $checks );
	}

	/**
	 * The quantity rules TackQuote tells a cart to enforce, or null from an older TackQuote.
	 *
	 * @param array $response `OrderLimitsNoticeResult`.
	 * @return array[]|null Each {min:int|null, max:int|null, group:string, whole:bool}
	 */
	private static function cart_rules_of( array $response ) {
		if ( ! isset( $response['cartRules'] ) || ! is_array( $response['cartRules'] ) ) {
			return null;
		}
		$rules = array();
		foreach ( $response['cartRules'] as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['limitType'] ) || ! in_array( $rule['limitType'], self::ENFORCED_LIMITS, true ) ) {
				continue;
			}
			$rules[] = array(
				'min'   => isset( $rule['min'] ) && is_numeric( $rule['min'] ) ? (int) ceil( (float) $rule['min'] ) : null,
				'max'   => isset( $rule['max'] ) && is_numeric( $rule['max'] ) ? (int) floor( (float) $rule['max'] ) : null,
				'group' => isset( $rule['group'] ) && is_string( $rule['group'] ) ? $rule['group'] : '',
				// The rule is set on the product this SKU is a size or color of.
				'whole' => isset( $rule['wholeProduct'] ) && true === $rule['wholeProduct'],
			);
		}
		return $rules;
	}

	/**
	 * "You're on Tier 2 pricing", when the buyer belongs to a group.
	 */
	public function render_buyer_group_badge() {
		$group = $this->buyer_group();
		if ( null === $group ) {
			return;
		}

		echo '<p class="tackquote-buyer-group"><span class="tackquote-buyer-group-name">'
			. esc_html( $group['name'] )
			. '</span></p>';
	}

	/**
	 * The buyer's group, or null.
	 *
	 * @return array|null array{name:string,code:string}
	 */
	public function buyer_group() {
		if ( false !== $this->group ) {
			return $this->group;
		}
		$this->group = null;

		if ( ! $this->should_ask() ) {
			$this->group_status = 'unavailable';
			return null;
		}
		$email = $this->buyer_email();
		if ( '' === $email ) {
			$this->group_status = 'anonymous';
			// Anonymous: there is no group to belong to, and asking would leak
			// nothing useful anyway.
			return null;
		}

		// `/storefront/v1/buyer-group`, legacy fallback inside the client (1.10.0).
		$response = $this->client->get_buyer_group( $email );
		if ( is_wp_error( $response ) ) {
			$this->log( 'buyer-group lookup failed: ' . $response->get_error_message() );
			$this->group_status = 'unavailable';
			return null;
		}

		$status = isset( $response['status'] ) ? (string) $response['status'] : '';
		if ( 'grouped' !== $status || empty( $response['name'] ) ) {
			// A real answer: TackQuote knows this buyer and places them in no
			// group (or does not know them at all). NOT an outage.
			$this->group_status = ( 'anonymous' === $status ) ? 'anonymous' : 'none';
			return null;
		}
		$this->group_status = 'grouped';

		$this->group = array(
			'name' => (string) $response['name'],
			'code' => isset( $response['code'] ) ? (string) $response['code'] : '',
		);
		return $this->group;
	}

	/**
	 * Why the last `buyer_group()` answered as it did.
	 *
	 * Calls `buyer_group()` first so the answer is resolved; it is cached per
	 * request, so this costs nothing extra.
	 *
	 * @return string One of grouped|none|anonymous|unavailable.
	 */
	public function buyer_group_status() {
		$this->buyer_group();
		return '' === $this->group_status ? 'unavailable' : $this->group_status;
	}

	/**
	 * A sentence describing the limits, whichever bounds are present.
	 *
	 * @param array $limits Resolved limits.
	 * @return string
	 */
	private function limit_sentence( $limits ) {
		if ( null !== $limits['min'] && null !== $limits['max'] ) {
			return sprintf(
				/* translators: 1: minimum quantity, 2: maximum quantity. */
				__( 'Order between %1$d and %2$d units of this product.', 'tackquote' ),
				$limits['min'],
				$limits['max']
			);
		}
		if ( null !== $limits['min'] ) {
			return sprintf(
				/* translators: %d: minimum order quantity. */
				__( 'Minimum order quantity: %d units.', 'tackquote' ),
				$limits['min']
			);
		}
		return sprintf(
			/* translators: %d: maximum order quantity. */
			__( 'Maximum order quantity: %d units.', 'tackquote' ),
			$limits['max']
		);
	}

	/**
	 * What a broken rule is about: the name to say, and whether it counts every option.
	 *
	 * A rule on one size or color names it, "Tee (Black, S)": several of them can be in the cart,
	 * and WooCommerce leaves the options out of some variation names (three attributes, long terms).
	 *
	 * @param object   $cart WC_Cart.
	 * @param string[] $skus SKUs, at least one.
	 * @param bool     $whole The rule is set on the whole product.
	 * @return array{0: string, 1: bool}
	 */
	private function subject_of( $cart, array $skus, $whole ) {
		$names  = array();
		$titles = array();
		$option = '';
		$varied = false;
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! method_exists( $item['data'], 'get_sku' ) ) {
				continue;
			}
			$product = $item['data'];
			if ( ! in_array( (string) $product->get_sku(), $skus, true ) ) {
				continue;
			}
			if ( method_exists( $product, 'get_name' ) ) {
				$names[] = (string) $product->get_name();
			}
			// For a variation, WooCommerce answers the parent product's name here.
			$titles[] = method_exists( $product, 'get_title' ) ? (string) $product->get_title() : '';
			if ( ! $varied && method_exists( $product, 'is_type' ) && $product->is_type( 'variation' ) ) {
				$varied = true;
				$option = Tack_Block_Product::variation_label( $product );
			}
		}
		$several   = $whole || count( $skus ) > 1;
		$one_title = 1 === count( array_unique( $titles ) ) && '' !== $titles[0];
		if ( $one_title && ( $several || '' !== $option ) ) {
			return array( $several ? $titles[0] : $titles[0] . ' (' . $option . ')', $several && $varied );
		}
		// Falls back to the SKU rather than an empty string: "has a minimum
		// order quantity of 25" with no subject names nothing.
		return array( $names ? $names[0] : $skus[0], false );
	}

	/**
	 * Is there any point asking TackQuote?
	 *
	 * @return bool
	 */
	private function should_ask() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		return '' !== (string) get_option( 'tack_quotes_api_key', '' );
	}

	/** Set when a customer changes their own email; cleared only by the merchant. */
	const META_EMAIL_UNVERIFIED = '_tack_email_unverified';

	/**
	 * Register the guard that notices a self-service email change.
	 *
	 * Static and idempotent, because the entitlement it protects is read by two
	 * classes and must be armed even when only one of them is switched on.
	 */
	public static function register_email_trust_guard() {
		add_action( 'woocommerce_save_account_details', array( __CLASS__, 'flag_email_change' ), 10, 1 );
		// Every other way a customer can change their own address. My Account is not the
		// only one: `POST /wp-json/wp/v2/users/me` sets `user_email` with no confirmation
		// (WP 7.1.3 WP_REST_Users_Controller::update_item(), and map_meta_cap() lets any
		// user `edit_user` themselves). Both paths end in wp_update_user(), which fires
		// `profile_update` with the user as stored BEFORE the change.
		add_action( 'profile_update', array( __CLASS__, 'flag_profile_email_change' ), 10, 2 );
	}

	/**
	 * `profile_update`: mark an account untrusted when its owner changed its email.
	 *
	 * Self-service only. A change made by someone who may manage users (an
	 * administrator or shop manager holding `edit_users`) is the store vouching for the
	 * address, and so is a change made for someone else (WP-CLI, an import, an admin
	 * editing a customer); those only move the recorded address on.
	 *
	 * @since 1.10.0
	 *
	 * @param int          $user_id       The user whose details were saved.
	 * @param WP_User|null $old_user_data The user as stored before the update.
	 */
	public static function flag_profile_email_change( $user_id, $old_user_data = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! is_object( $old_user_data ) || ! isset( $old_user_data->user_email ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || ! isset( $user->user_email ) ) {
			return;
		}
		$before = strtolower( trim( (string) $old_user_data->user_email ) );
		$now    = (string) $user->user_email;
		if ( strtolower( trim( $now ) ) === $before ) {
			return;
		}
		if ( get_current_user_id() === $user_id && ! current_user_can( 'edit_users' ) ) {
			update_user_meta( $user_id, self::META_EMAIL_UNVERIFIED, '1' );
		}
		update_user_meta( $user_id, '_tack_known_email', $now );
	}

	/**
	 * Mark an account untrusted when the customer changes their own email.
	 *
	 * ── WHY THIS IS NEEDED ──────────────────────────────────────────────────
	 *
	 * TackQuote resolves a buyer — their price book, their group, and through
	 * that their payment terms — from the EMAIL this plugin sends. WooCommerce
	 * lets a customer change their own email on My Account with no verification
	 * whatever: `WC_Form_Handler::save_account_details()` requires the current
	 * password only when the PASSWORD is being changed, and otherwise calls
	 * `wp_update_user()` directly. Read from the installed WooCommerce 11.1
	 * source, not assumed.
	 *
	 * Its one protection is `email_exists()`, which refuses an address already
	 * held by another WordPress user. That is the whole gap: a TackQuote buyer
	 * approved for Net-30 who has never registered on this store is not a
	 * WordPress user, so their address is free to take. Register, retype their
	 * email, reload — wholesale pricing and their payment terms.
	 *
	 * So a self-changed address stops being trusted until the merchant says
	 * otherwise. Not blocked, not reverted — WooCommerce's own account page
	 * still works exactly as before, and the customer still shops. They are
	 * simply treated as anonymous by TackQuote until the link is re-confirmed,
	 * which is the same state a brand-new shopper is in.
	 *
	 * @param int $user_id The user whose details were saved.
	 */
	public static function flag_email_change( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$known = (string) get_user_meta( $user_id, '_tack_known_email', true );
		$now   = (string) $user->user_email;

		if ( '' === $known ) {
			// First time we have seen this account. Record the address as it
			// stands rather than flagging it: the customer has not changed
			// anything yet, and flagging every existing buyer on upgrade would
			// silently strip entitlements from the whole customer base.
			update_user_meta( $user_id, '_tack_known_email', $now );
			return;
		}

		if ( $known !== $now ) {
			update_user_meta( $user_id, self::META_EMAIL_UNVERIFIED, '1' );
			update_user_meta( $user_id, '_tack_known_email', $now );
		}
	}

	/**
	 * Email of the signed-in customer, or '' when there is nobody to trust.
	 *
	 * Returns '' for an account whose address was self-changed and not
	 * re-confirmed. Downstream that reads as `anonymous`, which is a real
	 * answer rather than an outage — so a restricted payment method is refused
	 * rather than granted. See `Tack_Group_Restrictions::permitted()`.
	 *
	 * @return string
	 */
	private function buyer_email() {
		return self::trusted_buyer_email();
	}

	/**
	 * Email of the signed-in customer that TackQuote may be told about, or ''.
	 *
	 * Public and static since 1.10.0 so the price gate in `Tack_Catalog_Mode` applies
	 * the SAME trust rule as pricing, limits and restrictions: one definition of
	 * "whose email is this", not a second one that forgets the self-changed case.
	 *
	 * @since 1.10.0
	 *
	 * @return string
	 */
	public static function trusted_buyer_email() {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$user = wp_get_current_user();
		if ( ! $user || ! isset( $user->user_email ) ) {
			return '';
		}

		if ( '1' === (string) get_user_meta( $user->ID, self::META_EMAIL_UNVERIFIED, true ) ) {
			/**
			 * Filters whether a self-changed, unconfirmed email may still
			 * resolve a TackQuote buyer.
			 *
			 * Default false. A store that verifies email another way (an
			 * identity plugin, SSO) can return true — but only if that
			 * verification actually happened.
			 *
			 * @since 1.7.1
			 *
			 * @param bool $trust   Whether to trust it anyway.
			 * @param int  $user_id The customer.
			 */
			if ( ! apply_filters( 'tackquote_trust_unverified_email', false, $user->ID ) ) {
				return '';
			}
		}

		return (string) $user->user_email;
	}

	/**
	 * Write to WooCommerce's log under the plugin's own source.
	 *
	 * @param string $message Message.
	 */
	private function log( $message ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$logger = wc_get_logger();
		if ( $logger ) {
			$logger->warning( $message, array( 'source' => 'tackquote' ) );
		}
	}
}
