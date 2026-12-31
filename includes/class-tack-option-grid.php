<?php
/**
 * The size and colour grid on the product page (1.21.0): a quantity for each option,
 * then everything into the cart, or onto the quote list, at once.
 *
 * ── Who answers what ────────────────────────────────────────────────────────
 * The STORE says what only it knows: the options in the order the merchant gave them,
 * the SKUs, its own prices, stock, quantity limits and taxes, and what is in the cart.
 * TackQuote (`POST /storefront-pricing/option-grid`) says how the options lie in a grid,
 * the seller's smallest quantity, step and largest, and what a signed-in buyer pays. Its
 * price is the one `POST /storefront-pricing/cart` charges (Tack_Wholesale_Pricing), put
 * through the same filter and the same tax rules, so the grid, the cart and the checkout
 * show one number.
 *
 * ── One grid for every store ────────────────────────────────────────────────
 * `assets/js/shared/option-grid.js` is the file TackQuote's other storefronts use, byte for
 * byte, so do not edit it here. `assets/js/tack-option-grid.js` hands it this
 * store's data, cart and quote list.
 *
 * ── What it costs ───────────────────────────────────────────────────────────
 * Off by default. On, a page with a grid prints one empty element; nothing is asked and
 * the grid's own script is not loaded until the shopper is about to see it. Pages stay
 * cacheable: no price, stock or nonce is in the HTML.
 *
 * Whatever goes wrong before the grid is drawn, the page is as it was without it: the
 * theme's own form is never touched.
 *
 * @package TackQuotes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mounts the grid and answers its three requests.
 *
 * @since 1.21.0
 */
class Tack_Option_Grid {

	/** Option: show the grid on products with options. Default 'no'. */
	const OPTION_ENABLED = 'tack_quotes_enable_option_grid';

	/** Option: show the store's prices in the grid to visitors who are not signed in. Default 'yes'. */
	const OPTION_VISITOR_PRICES = 'tack_quotes_option_grid_visitor_prices';

	/** Product meta: 'yes' when the merchant switched the grid off for this product. */
	const META_OFF = '_tackquote_option_grid_off';

	/** Ping capability of a server that has the grid route. */
	const CAPABILITY = 'option_grid';

	const PATH = '/storefront-pricing/option-grid';

	const ACTION_GRID  = 'tack_option_grid';
	const ACTION_CHECK = 'tack_option_grid_check';
	const ACTION_ADD   = 'tack_option_grid_add';

	/** Fewest and most options a grid can have (the server's own bounds). */
	const MIN_VARIANTS = 2;
	const MAX_VARIANTS = 500;

	/** Most boxes one request may fill (the server's bound). */
	const MAX_LINES = 100;

	/** Largest quantity in one box (Tack_Quick_Order::MAX_QUANTITY). */
	const MAX_QUANTITY = 100000;

	/** Most order-limit sentences under the grid, and the longest (characters). */
	const MAX_NOTES = 5;
	const MAX_NOTE  = 500;

	/** Requests per client and window: typing asks once per pause, so it gets the most. */
	const RATE_LIMIT_GRID  = 60;
	const RATE_LIMIT_CHECK = 300;
	/** Checks that ask TackQuote, for each signed-in buyer. */
	const RATE_LIMIT_PRICED = 120;
	const RATE_LIMIT_ADD    = 30;
	const RATE_LIMIT_WINDOW = 300;

	/** Seconds a visitor's layout is not asked for again after TackQuote failed to give it. */
	const LAYOUT_RETRY = 60;

	const SCRIPT = 'tackquote-option-grid';

	/**
	 * API client.
	 *
	 * @var Tack_Api_Client
	 */
	private $client;

	/**
	 * Products whose grid element is already on the page.
	 *
	 * @var array<int, true>
	 */
	private $printed = array();

	/**
	 * Constructor.
	 *
	 * @param Tack_Api_Client|null $client Injected in tests.
	 */
	public function __construct( $client = null ) {
		$this->client = $client instanceof Tack_Api_Client ? $client : new Tack_Api_Client();
	}

	/**
	 * Did the merchant switch the grid on?
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return 'yes' === get_option( self::OPTION_ENABLED, 'no' );
	}

	/**
	 * The storefront hooks. Called by Tack_Widget: the grid's quote button fills that
	 * widget's quote list.
	 */
	public function init() {
		if ( ! self::is_enabled() ) {
			return;
		}
		// Classic themes: under the whole product view, above the tabs (WooCommerce's are at 10).
		add_action( 'woocommerce_after_single_product_summary', array( $this, 'render_after_summary' ), 5 );
		// Block themes: after the Add to Cart block and the quote buttons (10).
		foreach ( Tack_Block_Product::ADD_TO_CART_BLOCKS as $block_name ) {
			add_filter( 'render_block_' . $block_name, array( $this, 'append_to_add_to_cart_block' ), 20, 3 );
		}
		add_action( 'wc_ajax_' . self::ACTION_GRID, array( $this, 'handle_grid' ) );
		add_action( 'wc_ajax_' . self::ACTION_CHECK, array( $this, 'handle_check' ) );
		add_action( 'wc_ajax_' . self::ACTION_ADD, array( $this, 'handle_add' ) );
	}

	/**
	 * The product editor's hooks. Registered whether the grid is on or not, so saving a
	 * product while it is off keeps the merchant's choice.
	 */
	public static function init_product_field() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'render_product_field' ), 11 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_field' ) );
	}

	// ── The product editor ──────────────────────────────────────────────────

	/**
	 * "No size grid" on the General tab of a variable product.
	 */
	public static function render_product_field() {
		global $product_object;
		if ( ! self::is_enabled() || ! function_exists( 'woocommerce_wp_checkbox' ) ) {
			return;
		}
		$off = is_object( $product_object ) && method_exists( $product_object, 'get_meta' )
			&& 'yes' === (string) $product_object->get_meta( self::META_OFF, true );
		echo '<div class="options_group show_if_variable tack-option-grid-field">';
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_OFF,
				'label'       => __( 'No size grid', 'tackquote' ),
				'description' => __( 'Do not show the TackQuote size and color grid for this product.', 'tackquote' ),
				'value'       => $off ? 'yes' : 'no',
				'cbvalue'     => 'yes',
			)
		);
		// Says the box was on the form: an unticked box posts nothing.
		echo '<input type="hidden" name="' . esc_attr( self::META_OFF . '_shown' ) . '" value="1" />';
		echo '</div>';
	}

	/**
	 * Save the box, from the product edit screen only.
	 *
	 * @param WC_Product $product The product being saved.
	 */
	public static function save_product_field( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'update_meta_data' ) ) {
			return;
		}
		if ( ! isset( $_POST['woocommerce_meta_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', (int) $product->get_id() ) || ! isset( $_POST[ self::META_OFF . '_shown' ] ) ) {
			return;
		}
		if ( isset( $_POST[ self::META_OFF ] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST[ self::META_OFF ] ) ) ) {
			$product->update_meta_data( self::META_OFF, 'yes' );
		} else {
			$product->delete_meta_data( self::META_OFF );
		}
	}

	// ── The product page ────────────────────────────────────────────────────

	/**
	 * Can this product have a grid, as far as one can tell without reading its variations?
	 *
	 * @param mixed $product The product.
	 * @return bool
	 */
	public static function possible( $product ) {
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) || $product->is_sold_individually() ) {
			return false;
		}
		if ( 'yes' === (string) $product->get_meta( self::META_OFF, true ) || ! Tack_Widget::is_quotable( $product ) ) {
			return false;
		}
		$count    = count( (array) $product->get_children() );
		$possible = $count >= self::MIN_VARIANTS && $count <= self::MAX_VARIANTS;

		/**
		 * Filters whether a product may show the size and colour grid. Answer false for a
		 * product whose cart line needs more than its variation (an engraving text).
		 *
		 * @since 1.21.0
		 *
		 * @param bool       $possible Whether it may.
		 * @param WC_Product $product  The product.
		 */
		return (bool) apply_filters( 'tackquote_option_grid_possible', $possible, $product );
	}

	/**
	 * `woocommerce_after_single_product_summary` (classic themes).
	 */
	public function render_after_summary() {
		if ( Tack_Block_Product::is_compat_hook() ) {
			return;
		}
		echo wp_kses_post( $this->mount( isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null ) );
	}

	/**
	 * After an Add to Cart block (block themes).
	 *
	 * @param string               $block_content Rendered block.
	 * @param array                $parsed_block  Parsed block (unused).
	 * @param WP_Block|object|null $instance      Block instance; its `postId` context names the product.
	 * @return string
	 */
	public function append_to_add_to_cart_block( $block_content, $parsed_block = array(), $instance = null ) {
		return (string) $block_content . $this->mount( Tack_Block_Product::from_block( $instance ) );
	}

	/**
	 * The empty element the script fills, once per product; '' when there is no grid here.
	 *
	 * @param mixed $product The product.
	 * @return string
	 */
	private function mount( $product ) {
		if ( ! self::possible( $product ) || isset( $this->printed[ $product->get_id() ] ) || ! $this->client->supports( self::CAPABILITY ) ) {
			return '';
		}
		$this->printed[ $product->get_id() ] = true;
		$this->enqueue();
		return '<div class="tack-option-grid" data-tack-option-grid="' . esc_attr( (string) $product->get_id() ) . '"></div>';
	}

	/**
	 * The adapter script and its addresses.
	 */
	private function enqueue() {
		$shared = 'assets/js/shared/option-grid.js';
		wp_enqueue_script( self::SCRIPT, TACK_QUOTES_URL . 'assets/js/tack-option-grid.js', array( 'jquery', 'tackquote' ), TACK_QUOTES_VERSION, true );
		wp_localize_script(
			self::SCRIPT,
			'TackOptionGrid',
			array(
				'gridUrl'   => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( self::ACTION_GRID ) : '',
				'checkUrl'  => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( self::ACTION_CHECK ) : '',
				'addUrl'    => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( self::ACTION_ADD ) : '',
				'cartUrl'   => function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : '',
				'scriptUrl' => add_query_arg( 'ver', TACK_QUOTES_VERSION, TACK_QUOTES_URL . $shared ),
			)
		);
	}

	// ── Requests ────────────────────────────────────────────────────────────

	/**
	 * The grid of one product, for this shopper.
	 */
	public function handle_grid() {
		if ( ! check_ajax_referer( 'tack_request_quote', 'nonce', false ) ) {
			self::nonce_expired();
		}
		self::limit( 'grid', self::RATE_LIMIT_GRID );
		$product = self::requested_product( isset( $_POST['product'] ) ? absint( wp_unslash( $_POST['product'] ) ) : 0 );
		$answer  = null !== $product ? $this->describe( $product ) : null;
		wp_send_json_success( null === $answer ? array( 'status' => 'none' ) : $answer );
	}

	/**
	 * Prices and checks what is typed. It adds nothing anywhere.
	 */
	public function handle_check() {
		if ( ! check_ajax_referer( 'tack_request_quote', 'nonce', false ) ) {
			self::nonce_expired();
		}
		self::limit( 'check', self::RATE_LIMIT_CHECK );
		$product = self::requested_product( isset( $_POST['product'] ) ? absint( wp_unslash( $_POST['product'] ) ) : 0 );
		$lines   = self::parse_lines( isset( $_POST['lines'] ) ? sanitize_textarea_field( wp_unslash( $_POST['lines'] ) ) : '' );
		if ( null !== $product && $lines && '' !== self::buyer_for( $product ) ) {
			self::limit( 'priced', self::RATE_LIMIT_PRICED, '|' . get_current_user_id() );
		}
		$answer = null !== $product ? $this->evaluate( $product, $lines ) : null;
		if ( null === $answer ) {
			wp_send_json_error( array( 'code' => 'tack_grid_unavailable' ), 503 );
		}
		wp_send_json_success( $answer );
	}

	/**
	 * Adds the typed quantities to the cart.
	 */
	public function handle_add() {
		if ( ! check_ajax_referer( 'tack_request_quote', 'nonce', false ) ) {
			self::nonce_expired();
		}
		self::limit( 'add', self::RATE_LIMIT_ADD );
		$product = self::requested_product( isset( $_POST['product'] ) ? absint( wp_unslash( $_POST['product'] ) ) : 0 );
		$lines   = self::parse_lines( isset( $_POST['lines'] ) ? sanitize_textarea_field( wp_unslash( $_POST['lines'] ) ) : '' );
		if ( null === $product || ! $lines || count( $lines ) > self::MAX_LINES || ! is_object( self::cart() ) ) {
			wp_send_json_error( array( 'code' => 'tack_grid_unavailable' ), 503 );
		}
		wp_send_json_success( self::add( $product, $lines ) );
	}

	/**
	 * The same answer as the quote modal's: the page's nonce is too old, get a new one.
	 */
	private static function nonce_expired() {
		wp_send_json_error( array( 'code' => 'tack_nonce_expired' ), 403 );
	}

	/**
	 * Refuse a client that asks too often.
	 *
	 * @param string $what `grid`, `check`, `priced` or `add`.
	 * @param int    $max  Requests per window.
	 * @param string $who  Tells apart clients behind one address, or ''.
	 */
	private static function limit( $what, $max, $who = '' ) {
		$prefix = 'tack_og_' . $what . '_';
		$salt   = 'option-grid' . $who;
		if ( Tack_Rate_Limit::exceeded( $prefix, $salt, $max ) ) {
			wp_send_json_error( array( 'code' => 'tack_rate_limited' ), 429 );
		}
		Tack_Rate_Limit::hit( $prefix, $salt, $max, self::RATE_LIMIT_WINDOW );
	}

	/**
	 * The product asked about, when this visitor may have a grid for it.
	 *
	 * @param int $id Product id.
	 * @return WC_Product|null
	 */
	private static function requested_product( $id ) {
		$product = $id > 0 ? wc_get_product( $id ) : null;
		return self::possible( $product ) ? $product : null;
	}

	/**
	 * The posted `[{id, quantity}]` JSON as variation id => units.
	 *
	 * One line more than allowed is kept, so the caller can tell the shopper instead of
	 * leaving some of what was typed out without a word.
	 *
	 * @param string $json Raw JSON.
	 * @return array<int, int>
	 */
	public static function parse_lines( $json ) {
		$decoded = strlen( (string) $json ) <= 65536 ? json_decode( (string) $json, true ) : null;
		$lines   = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $row ) {
			$id       = is_array( $row ) && isset( $row['id'] ) && is_scalar( $row['id'] ) ? absint( $row['id'] ) : 0;
			$quantity = is_array( $row ) && isset( $row['quantity'] ) && is_numeric( $row['quantity'] ) ? (int) $row['quantity'] : 0;
			if ( $id < 1 || $quantity < 1 ) {
				continue;
			}
			$lines[ $id ] = min( self::MAX_QUANTITY, ( isset( $lines[ $id ] ) ? $lines[ $id ] : 0 ) + $quantity );
			if ( count( $lines ) > self::MAX_LINES ) {
				break;
			}
		}
		return $lines;
	}

	// ── The grid ────────────────────────────────────────────────────────────

	/**
	 * Everything the script needs to draw the grid, or null for no grid.
	 *
	 * @param WC_Product $product The variable product.
	 * @return array|null
	 */
	public function describe( $product ) {
		$options = self::options_of( $product );
		if ( null === $options ) {
			return null;
		}
		$shown  = self::prices_shown( $product );
		$email  = self::buyer_for( $product );
		$answer = $this->ask( $options, $email, null );
		if ( is_wp_error( $answer ) ) {
			self::log( 'option grid failed: ' . $answer->get_error_message() );
			return null;
		}
		if ( empty( $answer['grid']['cells'] ) || ! is_array( $answer['grid']['cells'] ) ) {
			return null;
		}

		$grid    = $answer['grid'];
		$account = false;
		$can_buy = false;
		foreach ( $grid['cells'] as $i => $cell ) {
			$variation = isset( $options['variations'][ (int) $cell['id'] ] ) ? $options['variations'][ (int) $cell['id'] ] : null;
			if ( null === $variation ) {
				return null;
			}
			$account = $account || ! empty( $cell['accountPrice'] );
			$can_buy = $can_buy || $variation->is_purchasable();
			$net     = isset( $cell['unitPrice'] ) && is_numeric( $cell['unitPrice'] ) ? (float) $cell['unitPrice'] : null;
			unset( $cell['unitPrice'], $cell['accountPrice'] );
			$cell['sku']  = (string) $variation->get_sku();
			$cell['name'] = Tack_Block_Product::line_name( $product, $variation );
			$price        = $shown ? self::price_of( $variation, $net, 1 ) : null;
			if ( null !== $price ) {
				$cell['unitPrice'] = $price['unit'];
				$cell['net']       = $price['net'];
			}
			$grid['cells'][ $i ] = array_merge( $cell, self::stock_shown( $variation ) );
		}
		if ( ! $shown ) {
			unset( $grid['breaks'] );
		}
		$grid['currency'] = Tack_Wholesale_Pricing::store_currency();
		$grid['name']     = (string) $product->get_name();
		$images           = self::images_of( $grid, $options['variations'] );
		if ( $images ) {
			$grid['images'] = $images;
		}

		return array(
			'status'  => 'ok',
			'grid'    => $grid,
			'prices'  => $shown ? ( $account ? 'account' : 'store' ) : null,
			'noPrice' => is_user_logged_in() ? 'quote' : 'sign_in',
			'cart'    => $can_buy,
			'text'    => self::text(),
		);
	}

	/**
	 * The typed boxes priced and checked, or null when that cannot be done now.
	 *
	 * A signed-in buyer's price needs TackQuote. A visitor's is the store's own, so for them
	 * nothing is asked: the seller's rules came with the grid. So no visitor's typing makes
	 * the store wait for TackQuote, or send it a request for each key press.
	 *
	 * @param WC_Product      $product The variable product.
	 * @param array<int, int> $lines   Variation id => units.
	 * @return array|null
	 */
	public function evaluate( $product, array $lines ) {
		$in_cart = self::cart_units( $product );
		$out     = array(
			'lines'    => array(),
			'problems' => array(),
			'notes'    => array(),
			'cart'     => self::cart_answer( $in_cart['priced'] ),
		);
		if ( ! $lines ) {
			return $out;
		}
		if ( count( $lines ) > self::MAX_LINES ) {
			$out['problems'][] = array(
				'id'      => null,
				'code'    => 'TOO_MANY_LINES',
				/* translators: %d: how many options one request may hold. */
				'message' => sprintf( __( 'Fill in at most %d options at a time.', 'tackquote' ), self::MAX_LINES ),
				'blocks'  => 'all',
			);
			foreach ( $lines as $id => $quantity ) {
				$out['lines'][] = array(
					'id'       => (string) $id,
					'quantity' => $quantity,
				);
			}
			return $out;
		}
		$options = self::options_of( $product, $in_cart['all'] );
		if ( null === $options ) {
			return null;
		}
		$shown  = self::prices_shown( $product );
		$email  = self::buyer_for( $product );
		$answer = '' === $email ? $this->judged_here( $options, $lines ) : $this->ask( $options, $email, $lines, $in_cart['priced'] );
		if ( is_wp_error( $answer ) ) {
			if ( Tack_Wholesale_Pricing::route_gone( $answer, $this->client ) ) {
				return null; // The cart prices line by line now, which this cannot answer.
			}
			self::log( 'option grid check failed: ' . $answer->get_error_message() );
			// The cart keeps the store's price while TackQuote cannot be asked
			// (Tack_Wholesale_Pricing::cart_prices()), so that is the price shown, to a
			// signed-in buyer too.
			$answer = array();
		} elseif ( isset( $answer['answer'] ) && '' !== $email ) {
			// This price counts the options together, so the cart must too, also when the
			// ping that says it can has failed.
			Tack_Wholesale_Pricing::remember_prices_together();
		}
		if ( isset( $answer['status'] ) && 'none' === $answer['status'] ) {
			return null;
		}

		$net = array();
		foreach ( isset( $answer['answer']['lines'] ) && is_array( $answer['answer']['lines'] ) ? $answer['answer']['lines'] : array() as $line ) {
			if ( isset( $line['id'], $line['unitPrice'] ) && is_numeric( $line['unitPrice'] ) ) {
				$net[ (int) $line['id'] ] = (float) $line['unitPrice'];
			}
		}
		$problems = isset( $answer['answer']['problems'] ) && is_array( $answer['answer']['problems'] ) ? $answer['answer']['problems'] : array();
		$judged   = array_filter( array_column( $problems, 'id' ) );
		$total    = 0.0;
		$unpriced = 0;
		foreach ( $lines as $id => $quantity ) {
			$line = array(
				'id'       => (string) $id,
				'quantity' => $quantity,
			);
			if ( isset( $options['variations'][ $id ] ) ) {
				$price = $shown ? self::price_of( $options['variations'][ $id ], isset( $net[ $id ] ) ? $net[ $id ] : null, $quantity ) : null;
				if ( null !== $price ) {
					$line['unitPrice'] = $price['unit'];
					$line['lineTotal'] = $price['total'];
					$line['net']       = $price['net'];
					$total            += $price['total'];
				}
			}
			$unpriced      += isset( $line['unitPrice'] ) ? 0 : 1;
			$out['lines'][] = $line;
		}
		foreach ( self::store_problems( $lines, $options['variations'], $in_cart['all'], $options['hidden'] ) as $problem ) {
			// One sentence for a box: the seller's rule first.
			if ( ! in_array( $problem['id'], $judged, true ) ) {
				$problems[] = $problem;
			}
		}
		$out['problems'] = array_values( $problems );
		$out['notes']    = self::notes_of( isset( $answer['answer'] ) && is_array( $answer['answer'] ) ? $answer['answer'] : array() );
		if ( $shown ) {
			$out['unpriced'] = $unpriced;
			if ( 0 === $unpriced ) {
				$out['total'] = $total;
			}
		}
		return $out;
	}

	/**
	 * The seller's order limits this cart would break, told while the shopper types.
	 *
	 * Only what the cart really refuses: the switch and the kinds of limit are the ones
	 * Tack_B2B_Notices enforces with. The script writes them as text, never as markup.
	 *
	 * @param array $answer TackQuote's `answer`; an older server sends no notes.
	 * @return string[]
	 */
	private static function notes_of( array $answer ) {
		if ( ! Tack_B2B_Notices::order_limits_enabled() ) {
			return array();
		}
		$notes = isset( $answer['notes'] ) && is_array( $answer['notes'] ) ? $answer['notes'] : array();
		$types = isset( $answer['noteTypes'] ) && is_array( $answer['noteTypes'] ) ? $answer['noteTypes'] : array();
		$out   = array();
		foreach ( $notes as $i => $note ) {
			$applies = isset( $types[ $i ] ) && in_array( $types[ $i ], Tack_B2B_Notices::ENFORCED_LIMITS, true );
			$note    = $applies && is_string( $note ) ? self::cut( $note, self::MAX_NOTE ) : '';
			if ( '' !== $note && count( $out ) < self::MAX_NOTES ) {
				$out[] = $note;
			}
		}
		return $out;
	}

	/**
	 * Put the lines in the cart through the quick order's one path, which applies
	 * WooCommerce's own validation to each.
	 *
	 * @param WC_Product      $product The variable product.
	 * @param array<int, int> $lines   Variation id => units.
	 * @return array{added: string[], refused: string[], reasons: array<string,string>, warnings: string[], cart: array}
	 */
	public static function add( $product, array $lines ) {
		$rows = array();
		foreach ( $lines as $id => $quantity ) {
			$rows[] = array(
				'product_id'   => (int) $product->get_id(),
				'variation_id' => (int) $id,
				'quantity'     => (int) $quantity,
			);
		}
		$done = ( new Tack_Quick_Order() )->add_to_cart( $rows );
		$out  = array(
			'added'    => array(),
			'refused'  => array(),
			'reasons'  => array(),
			'warnings' => $done['warnings'],
		);
		foreach ( $done['lines'] as $line ) {
			$id = (string) $line['variationId'];
			if ( $line['added'] ) {
				$out['added'][] = $id;
				continue;
			}
			$out['refused'][]      = $id;
			$out['reasons'][ $id ] = rtrim( trim( str_replace( "\n", ' ', (string) $line['message'] ) ), '.' );
		}
		$units       = self::cart_units( $product );
		$out['cart'] = self::cart_answer( $units['priced'] );
		return $out;
	}

	/**
	 * Ask TackQuote. With `$lines` it prices and checks them; without, it lays the grid out.
	 *
	 * @param array                $options options_of().
	 * @param string               $email   The buyer to price for, or ''.
	 * @param array<int, int>|null $lines   Typed units, or null.
	 * @param array<int, int>      $in_cart Units already in the cart.
	 * @return array|WP_Error
	 */
	private function ask( array $options, $email, $lines, array $in_cart = array() ) {
		$body = array(
			'options'  => $options['options'],
			'variants' => array(),
		);
		// Options that are no longer shown count toward the price while they are in the cart.
		$hidden = null === $lines ? array() : array_slice( $options['beside'], 0, max( 0, self::MAX_VARIANTS - count( $options['variants'] ) ) );
		foreach ( array_merge( $options['variants'], $hidden ) as $variant ) {
			$id = (int) $variant['id'];
			if ( null !== $lines && ! empty( $in_cart[ $id ] ) ) {
				$variant['inCart'] = (int) $in_cart[ $id ];
			}
			$body['variants'][] = $variant;
		}
		$currency = Tack_Wholesale_Pricing::store_currency();
		if ( '' !== $currency ) {
			$body['currency'] = $currency;
		}
		if ( '' !== $email ) {
			$body['buyerEmail'] = $email;
		}
		if ( null !== $lines ) {
			$body['lines'] = array();
			foreach ( $lines as $id => $quantity ) {
				$body['lines'][] = array(
					'id'       => (string) $id,
					'quantity' => $quantity,
				);
			}
			return $this->client->request( 'POST', self::PATH, $body, Tack_Wholesale_Pricing::TIMEOUT );
		}
		$client = $this->client;
		$route  = '' === $email ? 'option-grid-layout' : 'option-grid';
		$wait   = 'tack_og_wait_' . md5( Tack_Storefront_Cache::key( $route, $body, $email ) );
		// Shown only: the cart and a buyer's check always ask afresh. A visitor's answer has
		// no price in it, so it is kept longer.
		return Tack_Storefront_Cache::remember(
			$route,
			$body,
			$email,
			static function () use ( $client, $body, $email, $wait ) {
				if ( '' === $email && get_transient( $wait ) ) {
					return new WP_Error( 'tack_grid_wait', 'TackQuote did not answer a moment ago.' );
				}
				$answer = $client->request( 'POST', Tack_Option_Grid::PATH, $body, Tack_Wholesale_Pricing::TIMEOUT );
				if ( '' === $email && is_wp_error( $answer ) ) {
					set_transient( $wait, 1, Tack_Option_Grid::LAYOUT_RETRY );
				}
				return $answer;
			}
		);
	}

	/**
	 * A visitor's boxes judged by the seller's rules that came with the grid, in the shape
	 * TackQuote answers. Nothing is sent for it but the layout itself, once for all visitors;
	 * without a layout to hand, only the store's own rules are left.
	 *
	 * @param array           $options options_of().
	 * @param array<int, int> $lines   Typed units.
	 * @return array
	 */
	private function judged_here( array $options, array $lines ) {
		if ( Tack_Storefront_Cache::ttl( 'option-grid-layout' ) <= 0 || Tack_Storefront_Cache::must_be_fresh() ) {
			return array();
		}
		$layout = $this->ask( $options, '', null );
		if ( is_wp_error( $layout ) || ! isset( $layout['grid']['cells'] ) || ! is_array( $layout['grid']['cells'] ) ) {
			return is_array( $layout ) && isset( $layout['status'] ) && 'none' === $layout['status'] ? $layout : array();
		}

		$problems = array();
		$units    = 0;
		foreach ( $layout['grid']['cells'] as $cell ) {
			$id = (int) $cell['id'];
			if ( ! isset( $lines[ $id ] ) ) {
				continue;
			}
			$units += $lines[ $id ];
			$min    = isset( $cell['min'] ) ? (float) $cell['min'] : 1.0;
			$step   = isset( $cell['step'] ) && $cell['step'] > 0 ? (float) $cell['step'] : 1.0;
			$max    = isset( $cell['max'] ) ? (float) $cell['max'] : null;
			$times  = $lines[ $id ] / $step;
			if ( $lines[ $id ] < $min ) {
				$code  = 'MIN_ORDER_QTY';
				$limit = $min;
			} elseif ( null !== $max && $lines[ $id ] > $max ) {
				$code  = 'MAX_ORDER_QTY';
				$limit = $max;
			} elseif ( abs( $times - round( $times ) ) > 0.0001 ) {
				$code  = 'ORDER_MULTIPLE';
				$limit = $step;
			} else {
				continue;
			}
			// The nearest quantity the rule takes, when there is a whole one.
			$use = max( $min, ceil( $times - 0.0001 ) * $step );
			if ( null !== $max ) {
				$use = min( $use, floor( $max / $step + 0.0001 ) * $step );
			}
			$fits       = $use >= $min && abs( $use - round( $use ) ) < 0.0001;
			$problems[] = self::problem( $id, $code, 'all', array( 'limit' => $limit ) + ( $fits ? array( 'use' => (int) round( $use ) ) : array() ) );
		}
		foreach ( array(
			'minTotal' => 'MIN_PARENT_QTY',
			'maxTotal' => 'MAX_PARENT_QTY',
		) as $rule => $code ) {
			$limit = isset( $layout['grid'][ $rule ] ) ? (float) $layout['grid'][ $rule ] : 0.0;
			if ( $limit > 0 && $units > 0 && ( 'minTotal' === $rule ? $units < $limit : $units > $limit ) ) {
				$problems[] = array( 'id' => null ) + self::problem(
					0,
					$code,
					'all',
					array(
						'limit'  => $limit,
						'actual' => $units,
					)
				);
			}
		}
		return array( 'answer' => array( 'problems' => $problems ) );
	}

	// ── What the store knows ────────────────────────────────────────────────

	/**
	 * The product's options and variations as TackQuote takes them, or null when they
	 * cannot be one grid: a variation for "Any size" names no box, and the merchant's
	 * shoppers choose that value in the theme's own form.
	 *
	 * @param WC_Product      $product The variable product.
	 * @param array<int, int> $in_cart Units in the cart by variation. One that is no longer
	 *                                 shown but is in the cart comes back beside the grid's
	 *                                 own: it uses stock and counts toward the price.
	 * @return array{options: array, variants: array, variations: array<int, WC_Product_Variation>, beside: array, hidden: array<int, WC_Product_Variation>}|null
	 */
	private static function options_of( $product, array $in_cart = array() ) {
		$options = array();
		$labels  = array();
		foreach ( (array) $product->get_attributes() as $attribute ) {
			if ( ! is_object( $attribute ) || ! method_exists( $attribute, 'get_variation' ) || ! $attribute->get_variation() ) {
				continue;
			}
			$name = (string) $attribute->get_name();
			$key  = sanitize_title( $name );
			// Value as a variation stores it => what the shopper reads, in the merchant's order.
			$labels[ $key ] = array();
			if ( $attribute->is_taxonomy() ) {
				foreach ( (array) wc_get_product_terms( $product->get_id(), $name, array( 'fields' => 'all' ) ) as $term ) {
					$labels[ $key ][ (string) $term->slug ] = (string) $term->name;
				}
			} else {
				foreach ( (array) $attribute->get_options() as $value ) {
					$labels[ $key ][ (string) $value ] = (string) $value;
				}
			}
			$options[ $key ] = array(
				'name'   => self::cut( wc_attribute_label( $name, $product ), 255 ),
				'values' => array_values( array_unique( array_map( array( __CLASS__, 'value_text' ), $labels[ $key ] ) ) ),
			);
		}
		if ( ! $options ) {
			return null;
		}

		$ids = array_map( 'intval', (array) $product->get_children() );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids );
		}
		$hide_sold_out = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items', 'no' );
		$variants      = array();
		$variations    = array();
		$beside        = array();
		$hidden        = array();
		foreach ( $ids as $id ) {
			$variation = wc_get_product( $id );
			if ( ! $variation instanceof WC_Product_Variation ) {
				continue;
			}
			// The theme's own form leaves these out too.
			$shown = $variation->variation_is_visible() && ( ! $hide_sold_out || $variation->is_in_stock() ) && Tack_Widget::is_quotable( $variation, $product );
			if ( ! $shown && empty( $in_cart[ $id ] ) ) {
				continue;
			}
			$chosen = (array) $variation->get_attributes();
			$values = array();
			foreach ( array_keys( $options ) as $key ) {
				$value = isset( $chosen[ $key ] ) ? (string) $chosen[ $key ] : '';
				if ( '' === $value && $shown ) {
					return null;
				}
				$values[] = self::value_text( isset( $labels[ $key ][ $value ] ) ? $labels[ $key ][ $value ] : $value );
			}
			$variant = array(
				'id'     => (string) $id,
				'name'   => self::cut( Tack_Block_Product::variation_label( $variation ), 500 ),
				'values' => $values,
			);
			$sku     = (string) $variation->get_sku();
			if ( '' !== $sku && strlen( $sku ) <= 128 ) {
				$variant['sku'] = $sku;
			}
			if ( ! $shown ) {
				$beside[]      = $variant;
				$hidden[ $id ] = $variation;
				continue;
			}
			$variants[]        = $variant;
			$variations[ $id ] = $variation;
		}
		if ( count( $variants ) < self::MIN_VARIANTS ) {
			return null;
		}
		return array(
			'options'    => array_values( $options ),
			'variants'   => $variants,
			'variations' => $variations,
			'beside'     => $beside,
			'hidden'     => $hidden,
		);
	}

	/**
	 * An option value as plain text.
	 *
	 * @param string $value Value or term name.
	 * @return string
	 */
	private static function value_text( $value ) {
		return self::cut( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ), 255 );
	}

	/**
	 * At most `$max` characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function cut( $text, $max ) {
		$text = trim( (string) $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * The buyer to price for, or '' when they get the store's own prices or none.
	 *
	 * @param WC_Product $product The product.
	 * @return string
	 */
	private static function buyer_for( $product ) {
		return self::prices_shown( $product ) ? Tack_Wholesale_Pricing::buyer_to_price() : '';
	}

	/**
	 * May this visitor see prices in the grid?
	 *
	 * @param WC_Product $product The product.
	 * @return bool
	 */
	private static function prices_shown( $product ) {
		$shown = ( is_user_logged_in() || 'yes' === get_option( self::OPTION_VISITOR_PRICES, 'yes' ) )
			&& ! Tack_Quick_Order::prices_hidden()
			&& ! ( new Tack_Quote_Rules() )->hides_price( $product );

		/**
		 * Filters whether this visitor sees prices in the size and colour grid. A plugin
		 * that hides the store's prices with its own rule should answer false here.
		 *
		 * @since 1.21.0
		 *
		 * @param bool       $shown   Whether prices are shown.
		 * @param WC_Product $product The product.
		 */
		return (bool) apply_filters( 'tackquote_option_grid_prices_shown', $shown, $product );
	}

	/**
	 * What one unit and the whole box cost as this store shows prices, or null without a
	 * price. The box's total is worked out like the cart line it becomes.
	 *
	 * @param WC_Product $variation The variation.
	 * @param float|null $net       TackQuote's net unit price, or null for the store's own.
	 * @param int        $quantity  Units.
	 * @return array{unit: float, total: float, net: float}|null
	 */
	private static function price_of( $variation, $net, $quantity ) {
		if ( null === $net && '' === (string) $variation->get_price() ) {
			return null;
		}
		if ( null !== $net ) {
			$net   = (float) Tack_Wholesale_Pricing::charged_net( $net, $variation, (string) $variation->get_sku() );
			$unit  = Tack_Tax_Basis::display_price( $net, $variation );
			$entry = Tack_Tax_Basis::entry_price( $net, $variation, $quantity );
		} else {
			$entry = (float) $variation->get_price();
			$unit  = Tack_Tax_Basis::display_store_price( $entry, $variation );
			$net   = (float) wc_get_price_excluding_tax( $variation );
		}
		return array(
			'unit'  => $unit,
			'total' => (float) wc_get_price_to_display(
				$variation,
				array(
					'qty'   => $quantity,
					'price' => $entry,
				)
			),
			'net'   => $net,
		);
	}

	/**
	 * The box's stock line, saying only what WooCommerce's "Stock display format" says.
	 *
	 * @param WC_Product $variation The variation.
	 * @return array
	 */
	private static function stock_shown( $variation ) {
		if ( ! $variation->is_in_stock() ) {
			return array( 'stock' => 'sold_out' );
		}
		if ( $variation->is_on_backorder( 1 ) ) {
			return array( 'stock' => 'backorder' );
		}
		$left   = $variation->managing_stock() ? $variation->get_stock_quantity() : null;
		$format = (string) get_option( 'woocommerce_stock_format', '' );
		if ( null === $left || $left <= 0 || 'no_amount' === $format ) {
			return array();
		}
		$low = function_exists( 'wc_get_low_stock_amount' ) && $left <= wc_get_low_stock_amount( $variation );
		if ( ! $low && 'low_amount' === $format ) {
			return array();
		}
		return array( 'left' => (int) $left ) + ( $low ? array( 'stock' => 'low_stock' ) : array() );
	}

	/**
	 * What the store's own cart would refuse. None of it stops a quote request.
	 *
	 * @param array<int, int>        $lines      Typed units.
	 * @param array<int, WC_Product> $variations Variations of the product.
	 * @param array<int, int>        $in_cart    Units already in the cart.
	 * @param array<int, WC_Product> $hidden     Variations in the cart that are no longer shown.
	 * @return array
	 */
	private static function store_problems( array $lines, array $variations, array $in_cart, array $hidden ) {
		// Variations may share the parent's stock: every unit of it counts.
		$needed = array();
		foreach ( $variations + $hidden as $id => $variation ) {
			$holder            = (int) $variation->get_stock_managed_by_id();
			$units             = ( isset( $lines[ $id ] ) ? $lines[ $id ] : 0 ) + ( isset( $in_cart[ $id ] ) ? $in_cart[ $id ] : 0 );
			$needed[ $holder ] = ( isset( $needed[ $holder ] ) ? $needed[ $holder ] : 0 ) + $units;
		}

		$problems = array();
		foreach ( $lines as $id => $quantity ) {
			if ( ! isset( $variations[ $id ] ) ) {
				$problems[] = self::problem( $id, 'NOT_AVAILABLE', 'all' );
				continue;
			}
			$variation = $variations[ $id ];
			if ( ! $variation->is_purchasable() ) {
				$problems[] = self::problem( $id, 'CART_NOT_AVAILABLE' );
				continue;
			}
			if ( ! $variation->is_in_stock() ) {
				$problems[] = self::problem( $id, 'SOLD_OUT' );
				continue;
			}
			if ( $variation->managing_stock() && ! $variation->backorders_allowed() ) {
				$over = $needed[ (int) $variation->get_stock_managed_by_id() ] - (int) $variation->get_stock_quantity();
				if ( $over > 0 ) {
					$fits       = $quantity - $over;
					$problems[] = self::problem(
						$id,
						'INSUFFICIENT_STOCK',
						'cart',
						$fits > 0 ? array(
							'limit' => $fits,
							'use'   => $fits,
						) : array()
					);
					continue;
				}
			}
			$rule = self::store_rule( $variation );
			if ( $quantity < $rule['min'] ) {
				$problems[] = self::problem(
					$id,
					'MIN_ORDER_QTY',
					'cart',
					array(
						'limit' => $rule['min'],
						'use'   => $rule['min'],
					)
				);
			} elseif ( null !== $rule['max'] && $quantity > $rule['max'] ) {
				$problems[] = self::problem(
					$id,
					'MAX_ORDER_QTY',
					'cart',
					array(
						'limit' => $rule['max'],
						'use'   => $rule['max'],
					)
				);
			} elseif ( $quantity % $rule['step'] ) {
				$use        = (int) ceil( $quantity / $rule['step'] ) * $rule['step'];
				$problems[] = self::problem(
					$id,
					'ORDER_MULTIPLE',
					'cart',
					array(
						'limit' => $rule['step'],
						'use'   => null !== $rule['max'] && $use > $rule['max'] ? $use - $rule['step'] : $use,
					)
				);
			}
		}
		return $problems;
	}

	/**
	 * One problem in the shape the grid reads. The sentence is the grid's own.
	 *
	 * @param int    $id     Variation id.
	 * @param string $code   Code the grid knows.
	 * @param string $blocks `cart`, or `all` when it cannot be quoted either.
	 * @param array  $more   `limit`, `use`.
	 * @return array
	 */
	private static function problem( $id, $code, $blocks = 'cart', array $more = array() ) {
		return array(
			'id'      => (string) $id,
			'code'    => $code,
			'message' => __( 'The store did not accept this quantity.', 'tackquote' ),
			'blocks'  => $blocks,
		) + $more;
	}

	/**
	 * The store's smallest, largest and step for one variation: WooCommerce's quantity
	 * input settings, which minimum and maximum quantity plugins filter. The largest is
	 * left out when it is only the stock, which is judged on its own.
	 *
	 * @param WC_Product $variation The variation.
	 * @return array{min: int, max: int|null, step: int}
	 */
	private static function store_rule( $variation ) {
		$most = (int) $variation->get_max_purchase_quantity();
		$args = array(
			'input_name'  => 'quantity',
			'input_value' => 1,
			'min_value'   => $variation->get_min_purchase_quantity(),
			'max_value'   => $most,
			'step'        => 1,
		);
		/**
		 * Filters the quantity input: WooCommerce's own filter
		 * (woocommerce/includes/wc-template-functions.php), applied to learn its limits.
		 *
		 * @since 1.21.0
		 *
		 * @param array      $args      Input arguments.
		 * @param WC_Product $variation The variation.
		 */
		$args = (array) apply_filters( 'woocommerce_quantity_input_args', $args, $variation ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		$min  = isset( $args['min_value'] ) ? max( 1, (int) $args['min_value'] ) : 1;
		$max  = isset( $args['max_value'] ) ? (int) $args['max_value'] : -1;
		$step = isset( $args['step'] ) ? max( 1, (int) $args['step'] ) : 1;
		return array(
			'min'  => $min,
			'max'  => $max > 0 && $max !== $most ? $max : null,
			// A step counted from an odd smallest quantity is no "multiple of".
			'step' => 0 === $min % $step || 1 === $min ? $step : 1,
		);
	}

	/**
	 * One small picture for each row, when the rows have different ones.
	 *
	 * @param array                  $grid       Laid-out grid.
	 * @param array<int, WC_Product> $variations Variations.
	 * @return array Row (or list entry) => URL or null; empty without pictures.
	 */
	private static function images_of( array $grid, array $variations ) {
		$ids = array();
		foreach ( array_values( $grid['cells'] ) as $i => $cell ) {
			// Its own picture, not the parent's.
			$image = (int) $variations[ (int) $cell['id'] ]->get_image_id( 'edit' );
			$row   = isset( $cell['row'] ) ? (int) $cell['row'] : $i;
			if ( ! isset( $ids[ $row ] ) ) {
				$ids[ $row ] = $image;
			} elseif ( $ids[ $row ] !== $image ) {
				return array(); // The picture belongs to the other option.
			}
		}
		if ( count( array_unique( array_filter( $ids ) ) ) < 2 ) {
			return array();
		}
		ksort( $ids );
		$urls = array();
		foreach ( $ids as $image ) {
			$url    = $image > 0 ? wp_get_attachment_image_url( $image, 'woocommerce_gallery_thumbnail' ) : false;
			$urls[] = $url ? (string) $url : null;
		}
		return $urls;
	}

	/**
	 * WooCommerce's cart, or null.
	 *
	 * @return object|null
	 */
	private static function cart() {
		return function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->cart ) && is_object( WC()->cart ) ? WC()->cart : null;
	}

	/**
	 * Units of this product in the cart, by variation: all of them (they use stock), and
	 * those priced as an order (a line of an accepted quote keeps its quoted price and
	 * counts toward no discount, as in Tack_Wholesale_Pricing).
	 *
	 * @param WC_Product $product The variable product.
	 * @return array{all: array<int, int>, priced: array<int, int>}
	 */
	private static function cart_units( $product ) {
		$out  = array(
			'all'    => array(),
			'priced' => array(),
		);
		$cart = self::cart();
		foreach ( null !== $cart ? (array) $cart->get_cart() : array() as $item ) {
			$id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			if ( $id < 1 || ! isset( $item['product_id'], $item['quantity'] ) || (int) $item['product_id'] !== (int) $product->get_id() ) {
				continue;
			}
			$quantity          = (int) $item['quantity'];
			$out['all'][ $id ] = ( isset( $out['all'][ $id ] ) ? $out['all'][ $id ] : 0 ) + $quantity;
			if ( ! Tack_Quote_Checkout::is_quote_item( $item ) ) {
				$out['priced'][ $id ] = ( isset( $out['priced'][ $id ] ) ? $out['priced'][ $id ] : 0 ) + $quantity;
			}
		}
		return $out;
	}

	/**
	 * The cart as the grid reads it.
	 *
	 * @param array<int, int> $units Units by variation.
	 * @return array{units: object, count: int}
	 */
	private static function cart_answer( array $units ) {
		return array(
			'units' => (object) $units,
			'count' => array_sum( $units ),
		);
	}

	/**
	 * Write to WooCommerce's log.
	 *
	 * @param string $message Message.
	 */
	private static function log( $message ) {
		$logger = function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;
		if ( $logger ) {
			$logger->warning( $message, array( 'source' => 'tackquote' ) );
		}
	}

	/**
	 * The grid's text in the shopper's language, by the shared catalogue's key. Sent with
	 * the grid, so no other page carries it. `{name}` is filled in by the script.
	 *
	 * @return array<string, string>
	 */
	public static function text() {
		return array(
			'tackquote.widget.grid_add_all'               => __( 'Add all to cart', 'tackquote' ),
			'tackquote.widget.grid_added'                 => __( 'Added to your cart: {options}.', 'tackquote' ),
			'tackquote.widget.grid_adding'                => __( 'Adding', 'tackquote' ),
			'tackquote.widget.grid_ask_price'             => __( 'Request a quote to get your price.', 'tackquote' ),
			'tackquote.widget.grid_backorder'             => __( 'Back order', 'tackquote' ),
			'tackquote.widget.grid_box_name'              => __( '{option}, quantity', 'tackquote' ),
			'tackquote.widget.grid_breaks_axes'           => __( 'Price breaks count per {row} and {column}.', 'tackquote' ),
			'tackquote.widget.grid_breaks_each'           => __( 'Price breaks count for each option on its own.', 'tackquote' ),
			'tackquote.widget.grid_breaks_together'       => __( 'All options count together toward a price break.', 'tackquote' ),
			'tackquote.widget.grid_cart_unsure'           => __( 'We could not confirm your cart. Check it before you add these again.', 'tackquote' ),
			'tackquote.widget.grid_clear'                 => __( 'Clear', 'tackquote' ),
			'tackquote.widget.grid_cleared'               => __( 'All quantities cleared.', 'tackquote' ),
			'tackquote.widget.grid_empty'                 => __( 'No quantities yet', 'tackquote' ),
			'tackquote.widget.grid_estimated'             => __( 'Estimated total', 'tackquote' ),
			'tackquote.widget.grid_find'                  => __( 'Find an option', 'tackquote' ),
			'tackquote.widget.grid_intro_between'         => __( 'Order between {min} and {max} in total, in any mix.', 'tackquote' ),
			'tackquote.widget.grid_intro_max'             => __( 'Order {max} at most in total, in any mix.', 'tackquote' ),
			'tackquote.widget.grid_intro_min'             => __( 'Order at least {min} in total, in any mix.', 'tackquote' ),
			'tackquote.widget.grid_intro_quote_price'     => __( 'Prices are quote prices for one unit.', 'tackquote' ),
			'tackquote.widget.grid_intro_store_price'     => __( 'The price of one unit is shown.', 'tackquote' ),
			'tackquote.widget.grid_intro_your_price'      => __( 'Your price is shown for one unit.', 'tackquote' ),
			'tackquote.widget.grid_left'                  => __( '{count} left', 'tackquote' ),
			'tackquote.widget.grid_low_stock'             => __( 'Low stock', 'tackquote' ),
			'tackquote.widget.grid_more'                  => __( 'Show more', 'tackquote' ),
			'tackquote.widget.grid_more_to_check'         => __( '{count} more to check.', 'tackquote' ),
			'tackquote.widget.grid_not_accepted'          => __( 'The store did not accept: {refused}.', 'tackquote' ),
			'tackquote.widget.grid_not_made'              => __( 'Not made', 'tackquote' ),
			'tackquote.widget.grid_nothing_added'         => __( 'Nothing was added yet. {reason}', 'tackquote' ),
			'tackquote.widget.grid_options_many'          => __( '{count} options', 'tackquote' ),
			'tackquote.widget.grid_options_one'           => __( '{count} option', 'tackquote' ),
			'tackquote.widget.grid_paste_ignored'         => __( 'Left out: {count}. These were not whole numbers, or were outside the grid.', 'tackquote' ),
			'tackquote.widget.grid_pasted'                => __( 'Quantities pasted: {count}.', 'tackquote' ),
			'tackquote.widget.grid_preorder'              => __( 'Pre-order', 'tackquote' ),
			'tackquote.widget.grid_price_failed'          => __( 'Prices could not be updated. Please try again.', 'tackquote' ),
			'tackquote.widget.grid_problem_gone'          => __( 'This option is no longer available.', 'tackquote' ),
			'tackquote.widget.grid_problem_max'           => __( 'Order {limit} at most.', 'tackquote' ),
			'tackquote.widget.grid_problem_max_total'     => __( 'Order {limit} at most in total across all options. You have {count}.', 'tackquote' ),
			'tackquote.widget.grid_problem_min'           => __( 'Order at least {limit}.', 'tackquote' ),
			'tackquote.widget.grid_problem_min_total'     => __( 'Order at least {limit} in total across all options. You have {count}.', 'tackquote' ),
			'tackquote.widget.grid_problem_multiple'      => __( 'Order in multiples of {limit}.', 'tackquote' ),
			'tackquote.widget.grid_problem_only_left'     => __( 'Only {limit} left.', 'tackquote' ),
			'tackquote.widget.grid_problem_pack'          => __( 'Sold in packs of {limit}.', 'tackquote' ),
			'tackquote.widget.grid_problem_quote_only'    => __( 'This option can be quoted, but not added to the cart.', 'tackquote' ),
			'tackquote.widget.grid_problem_stock'         => __( 'Not enough in stock for this quantity.', 'tackquote' ),
			'tackquote.widget.grid_problem_store_refused' => __( 'The store did not accept this quantity.', 'tackquote' ),
			'tackquote.widget.grid_quote'                 => __( 'Request a quote', 'tackquote' ),
			'tackquote.widget.grid_quote_total'           => __( 'Quote total', 'tackquote' ),
			'tackquote.widget.grid_quoted'                => __( 'Added to your quote: {options}.', 'tackquote' ),
			'tackquote.widget.grid_refused_all'           => __( 'The store did not accept: {refused}. Nothing was added.', 'tackquote' ),
			'tackquote.widget.grid_remove'                => __( 'Remove', 'tackquote' ),
			'tackquote.widget.grid_row_total'             => __( 'Units and total', 'tackquote' ),
			'tackquote.widget.grid_sign_in'               => __( 'Sign in to see your price, or request a quote.', 'tackquote' ),
			'tackquote.widget.grid_sold_out'              => __( 'Sold out', 'tackquote' ),
			'tackquote.widget.grid_still_quote'           => __( 'You can still request a quote.', 'tackquote' ),
			'tackquote.widget.grid_title'                 => __( 'Order by {row} and {column}', 'tackquote' ),
			'tackquote.widget.grid_title_list'            => __( 'Order several at once', 'tackquote' ),
			'tackquote.widget.grid_total_includes'        => __( 'including {options} to check', 'tackquote' ),
			'tackquote.widget.grid_type_first'            => __( 'Type a quantity in at least one box first.', 'tackquote' ),
			'tackquote.widget.grid_undo'                  => __( 'Undo', 'tackquote' ),
			'tackquote.widget.grid_units'                 => __( 'Units', 'tackquote' ),
			'tackquote.widget.grid_units_many'            => __( '{count} units', 'tackquote' ),
			'tackquote.widget.grid_units_one'             => __( '{count} unit', 'tackquote' ),
			'tackquote.widget.grid_unpriced'              => __( 'Some options have no price yet. Request a quote to get one.', 'tackquote' ),
			'tackquote.widget.grid_use'                   => __( 'Use {count}', 'tackquote' ),
			'tackquote.widget.grid_view_cart'             => __( 'View cart', 'tackquote' ),
			'tackquote.widget.price_on_request'           => __( 'Price on request', 'tackquote' ),
			'tackquote.widget.view_quote_cart'            => __( 'View quote cart', 'tackquote' ),
		);
	}
}
