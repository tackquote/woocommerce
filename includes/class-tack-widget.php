<?php
/**
 * Frontend quote buttons:
 *  - "Add to Quote" (product page) — adds the product to a separate,
 *    browser-side "quote list" (localStorage), kept deliberately apart from
 *    the WooCommerce purchase cart so quoting a product never touches stock,
 *    cart totals, or normal checkout.
 *  - "Request a Quote" (product page) — submits a quote for just that one
 *    product immediately.
 *  - "Checkout as Quote" (floating quote-list drawer, shown site-wide) —
 *    submits every item currently in the quote list as one TackQuote request.
 *  - Since 1.10.0: "Add to Quote" on product cards in the shop/category/search
 *    loops and "Request a quote for your cart" on the cart page (classic
 *    template and Cart block), both off until the store's first successful
 *    connection switches them on (1.15.0, Tack_Connect::first_connect_defaults(),
 *    never over a saved value); settings for the launcher's position, size,
 *    label, pages and mobile behaviour, and a quote PAGE rendered by the
 *    `[tackquote_quote_page]` shortcode that shares the drawer's list and adds
 *    quantity editing, an optional target price per line and a message.
 * Plus the AJAX handlers that create the quote request either way and re-price
 * the list for a signed-in buyer.
 *
 * @package TackQuotes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the quote buttons and handles quote-request submissions.
 */
class Tack_Widget {

	/**
	 * Quote requests allowed per client per RATE_LIMIT_WINDOW seconds.
	 */
	const RATE_LIMIT_MAX = 5;

	/**
	 * Length of the rate-limit window, in seconds.
	 */
	const RATE_LIMIT_WINDOW = 300;

	/**
	 * Hard ceiling on the free-text note, in characters.
	 */
	const NOTE_MAX_LENGTH = 2000;

	/**
	 * Products whose quote buttons have already been rendered this request, so
	 * the two mount points in init() cannot double-render.
	 *
	 * @var int[]
	 */
	private $rendered_product_ids = array();

	/**
	 * Hard ceiling on line items accepted from one quote-list submission.
	 */
	const ITEMS_MAX = 100;

	/**
	 * Hard ceiling on the raw `items` JSON, in bytes, checked before json_decode().
	 */
	const ITEMS_MAX_BYTES = 65536;

	/**
	 * `data-tack-scope` of the product-page buttons rendered after the Add to Cart
	 * with Options block (1.10.0); `tack-quotes.js` reads that block's form.
	 */
	const WITH_OPTIONS_SCOPE = 'add-to-cart-with-options';

	// ── 1.10.0 storefront layout options. Every default reproduces the 1.8.x storefront. ──

	/** "Add to Quote" on product cards in the shop, category and search loops. */
	const OPT_CARD_BUTTONS = 'tack_quotes_card_buttons';

	/** "Request a quote for your cart" on the cart page. */
	const OPT_CART_BUTTON = 'tack_quotes_cart_quote_button';

	/** Label of the cart-page button. */
	const OPT_CART_BUTTON_LABEL = 'tack_quotes_cart_button_label';

	/** What the launcher and the card/cart buttons open: `drawer` or `page`. */
	const OPT_OPENS = 'tack_quotes_quote_button_opens';

	/** URL of the merchant page carrying `[tackquote_quote_page]`. */
	const OPT_PAGE_URL = 'tack_quotes_quote_page_url';

	const OPT_FAB_POSITION    = 'tack_quotes_fab_position';
	const OPT_FAB_OFFSET_X    = 'tack_quotes_fab_offset_x';
	const OPT_FAB_OFFSET_Y    = 'tack_quotes_fab_offset_y';
	const OPT_FAB_PAGES       = 'tack_quotes_fab_pages';
	const OPT_FAB_LABEL       = 'tack_quotes_fab_label';
	const OPT_FAB_ICON_ONLY   = 'tack_quotes_fab_icon_only';
	const OPT_FAB_SHOW_COUNT  = 'tack_quotes_fab_show_count';
	const OPT_FAB_SIZE        = 'tack_quotes_fab_size';
	const OPT_FAB_HIDE_MOBILE = 'tack_quotes_fab_hide_mobile';

	// ── 1.10.0 styling options (Storefront tab > Styling). ──

	/** `yes`: load only the layout stylesheet; the theme paints everything else. */
	const OPT_THEME_STYLES_ONLY = 'tack_quotes_theme_styles_only';

	/** A hex colour for the plugin's buttons and accents; '' (default) means the theme's. */
	const OPT_ACCENT_COLOR = 'tack_quotes_accent_color';

	/** Style handles: layout (always) and appearance (unless theme styles only). */
	const STYLE_LAYOUT = 'tackquote-layout';
	const STYLE_MAIN   = 'tackquote';

	/** Largest launcher offset accepted, in px (the shared widget's bound). */
	const FAB_OFFSET_MAX = 200;

	/**
	 * Set once the classic cart template rendered the cart-page button, so the
	 * `wp_footer` fallback for the Cart block does not render a second one.
	 *
	 * @var bool
	 */
	private $cart_button_rendered = false;

	/**
	 * Cards whose control the Product Button block filter printed, product id => count.
	 *
	 * On a shop or category archive built with blocks, WooCommerce's compatibility layer
	 * renders a card's blocks first and THEN fires `woocommerce_after_shop_loop_item` for
	 * that card from inside its own `render_block` filter
	 * (ArchiveProductTemplatesCompatibility::inject_hooks(), WooCommerce 11.2.1). The
	 * classic callback skips a card counted here only in that situation, so a classic
	 * product loop elsewhere on the page still gets its controls.
	 *
	 * @var array<int, int>
	 */
	private $block_cards = array();

	/**
	 * Target prices collected while building the quote-list line items: sent per line
	 * as `targetPrice`, or in the request note to an older server (`with_target_prices()`).
	 *
	 * @var array<int, array{index:int,name:string,sku:string,quantity:int,target:float}>
	 */
	private $target_prices = array();

	/**
	 * Hook registration.
	 */
	public function init() {
		add_action( 'woocommerce_after_add_to_cart_button', array( $this, 'render_product_button' ) );

		/*
		 * Fallback mount point for quote-only mode.
		 *
		 * `woocommerce_after_add_to_cart_button` fires INSIDE WooCommerce's
		 * add-to-cart templates (templates/single-product/add-to-cart/*.php). In
		 * quote-only mode `Tack_Catalog_Mode` withdraws those templates, so that
		 * hook never fires and the quote button would vanish with the cart button
		 * — leaving a storefront with NO way to transact at all. This re-mounts it
		 * at the position the add-to-cart form used to occupy (priority 30 on
		 * `woocommerce_single_product_summary`).
		 *
		 * `render_product_button()` is idempotent per product, so on a normal
		 * store — where both hooks fire — the button still renders exactly once.
		 */
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_product_button_fallback' ), 30 );

		/*
		 * Block themes (1.10.0). The single-product template is blocks, and neither
		 * hook above is a reliable mount there: see `Tack_Block_Product`. The Add to
		 * Cart blocks' own render filter puts the buttons after the form; when the
		 * form was rendered (a purchasable product) the buttons are already inside it
		 * from `woocommerce_after_add_to_cart_button`, and the once-per-product flag
		 * makes this a no-op.
		 */
		foreach ( Tack_Block_Product::ADD_TO_CART_BLOCKS as $block_name ) {
			add_filter( 'render_block_' . $block_name, array( $this, 'append_to_add_to_cart_block' ), 10, 3 );
		}

		/*
		 * The Add to Cart with Options block in its blockified mode fires
		 * `woocommerce_after_add_to_cart_button` from inside its own form, and a
		 * button there turns that form into a plain posted form. These two filters
		 * tell `render_product_button()` when that is happening, so it leaves the
		 * buttons to the filter above, after the block. See `Tack_Block_Product`.
		 */
		add_filter( 'render_block_data', array( 'Tack_Block_Product', 'enter_block' ) );
		add_filter( 'render_block_' . Tack_Block_Product::WITH_OPTIONS, array( 'Tack_Block_Product', 'leave_with_options' ), 1 );

		/*
		 * Variable product on quote (1.10.0): `Tack_Catalog_Mode` replaces the
		 * variation form's cart controls and fires this where the buttons go, inside
		 * the form, beside the quantity, so the JS reads the chosen variation.
		 */
		add_action( 'tackquote_variation_quote_controls', array( $this, 'render_product_button' ) );
		add_action( 'wp_footer', array( $this, 'render_quote_list_drawer' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// 1.12.0: the seller-designed quote request form's fields, as a template the
		// modal clones (only when TackQuote serves one; see Tack_Quote_Form).
		( new Tack_Quote_Form() )->init();

		// 1.12.0: quick order (`[tackquote_quick_order]` and its block). Part of the
		// storefront widget: its quote-list half is this script's list.
		( new Tack_Quick_Order() )->init();

		// 1.21.0: the size and colour grid. Its quote button fills this script's list.
		( new Tack_Option_Grid() )->init();

		/*
		 * Product cards (1.10.0; on after the first connection since 1.15.0). `woocommerce_after_shop_loop_item`
		 * is the hook WooCommerce's own loop button uses, at priority 10
		 * (templates/content-product.php: "@hooked woocommerce_template_loop_add_to_cart
		 * - 10"); 11 puts the quote control directly after it. The callback checks the
		 * option itself, so a cached decision cannot outlive a settings change.
		 */
		add_action( 'woocommerce_after_shop_loop_item', array( $this, 'render_card_button' ), 11 );

		/*
		 * Product grids built with blocks (1.12.0): the Product Collection block on a home
		 * or landing page, related products, any custom query. WooCommerce fires
		 * `woocommerce_after_shop_loop_item` there ONLY on a shop or category archive
		 * whose collection inherits the template's query (ArchiveProductTemplatesCompatibility,
		 * WooCommerce 11.2.1), so the card control also follows the card's own Product
		 * Button block (`woocommerce/product-button`). On an archive both fire for one
		 * card; `render_card_button()` then stands down (see `$block_cards`).
		 */
		add_filter( 'render_block_woocommerce/product-button', array( $this, 'append_card_to_product_button' ), 10, 3 );

		/*
		 * Cart page (1.10.0; on after the first connection since 1.15.0). The classic cart fires
		 * `woocommerce_proceed_to_checkout` inside `.wc-proceed-to-checkout`
		 * (templates/cart/cart-totals.php) with the Proceed button at priority 20
		 * (includes/wc-template-hooks.php); 25 places the quote control under it. The
		 * Cart BLOCK renders no PHP hook at that spot; since 1.12.0 its control comes from
		 * Tack_Cart_Quote_Block (the ExperimentalOrderMeta slot, above Proceed to
		 * Checkout), and the `wp_footer` fixed control below is used only when no Cart
		 * block carrying that integration was rendered on the page.
		 */
		add_action( 'woocommerce_proceed_to_checkout', array( $this, 'render_cart_quote_button' ), 25 );
		add_action( 'wp_footer', array( $this, 'render_cart_quote_button_footer' ), 5 );

		// The quote page (1.10.0): a shortcode the merchant places on a page of their own.
		add_shortcode( 'tackquote_quote_page', array( $this, 'render_quote_page' ) );

		// AJAX (logged-in and guest).
		add_action( 'wp_ajax_tack_request_quote', array( $this, 'handle_request' ) );
		add_action( 'wp_ajax_nopriv_tack_request_quote', array( $this, 'handle_request' ) );

		// Re-pricing the list at the line quantity: signed-in buyers only, so no nopriv route.
		add_action( 'wp_ajax_tack_quote_reprice', array( $this, 'handle_reprice' ) );

		/*
		 * Nonce refresh, on WooCommerce's own `?wc-ajax=` endpoint rather than
		 * admin-ajax.php.
		 *
		 * This is the actual cure for the cached-nonce failure. The submit nonce is printed
		 * into the page by wp_localize_script(), so on a full-page-cached store it is baked
		 * into cached HTML and stops verifying once it ages past the nonce lifetime — after
		 * which every quote request from that cached page failed identically and forever.
		 *
		 * `WC_AJAX::do_wc_ajax()` sends `wc_nocache_headers()` before firing
		 * `wc_ajax_{action}` (woocommerce/includes/class-wc-ajax.php), which is why the
		 * refresh itself cannot be served from the same cache that staled the nonce.
		 * admin-ajax.php would usually work too, but page caches are configured to bypass
		 * wc-ajax specifically, and this plugin already requires WooCommerce.
		 */
		add_action( 'wc_ajax_tack_quote_nonce', array( $this, 'handle_nonce_refresh' ) );
		// Same handler on admin-ajax, so the fallback URL below is a real route rather
		// than a 400 waiting to happen.
		add_action( 'wp_ajax_tack_quote_nonce', array( $this, 'handle_nonce_refresh' ) );
		add_action( 'wp_ajax_nopriv_tack_quote_nonce', array( $this, 'handle_nonce_refresh' ) );
	}

	/**
	 * The three merchant-renamable button labels: option => English default.
	 *
	 * @since 1.10.0
	 *
	 * @return array<string, string>
	 */
	public static function label_defaults() {
		return array(
			'tack_quotes_button_label'          => 'Add to Quote',
			'tack_quotes_request_button_label'  => 'Request a Quote',
			'tack_quotes_checkout_button_label' => 'Checkout as Quote',
		);
	}

	/**
	 * The default label in the visitor's language.
	 *
	 * Literal __() calls per option so the strings are extractable.
	 *
	 * @since 1.10.0
	 *
	 * @param string $option One of label_defaults()'s keys.
	 * @return string
	 */
	public static function default_label( $option ) {
		switch ( $option ) {
			case 'tack_quotes_request_button_label':
				return __( 'Request a Quote', 'tackquote' );
			case 'tack_quotes_checkout_button_label':
				return __( 'Checkout as Quote', 'tackquote' );
			default:
				return __( 'Add to Quote', 'tackquote' );
		}
	}

	/**
	 * A button label: the merchant's own wording, or the translated default.
	 *
	 * Before 1.10.0 activation STORED the default (`add_option( …, __( 'Add to Quote' ) )`),
	 * so every store held the English text in the database and no translation could
	 * ever reach the button. A blank value, or one equal to the English default, now
	 * means "the default" and follows the visitor's language; only a label the merchant
	 * actually changed is shown verbatim.
	 *
	 * @since 1.10.0
	 *
	 * @param string $option One of label_defaults()'s keys.
	 * @return string
	 */
	public static function button_label( $option ) {
		$defaults = self::label_defaults();
		$stored   = trim( (string) get_option( $option, '' ) );
		$label    = ( '' === $stored || ( isset( $defaults[ $option ] ) && $defaults[ $option ] === $stored ) )
			? self::default_label( $option )
			: $stored;

		/**
		 * Filters a storefront button label after the merchant's setting is applied.
		 *
		 * @since 1.10.0
		 *
		 * @param string $label  The label: the merchant's wording, or the translated default.
		 * @param string $option Which button: `tack_quotes_button_label` (Add to Quote),
		 *                       `tack_quotes_request_button_label` (Request a Quote) or
		 *                       `tack_quotes_checkout_button_label` (Checkout as Quote).
		 */
		$filtered = apply_filters( 'tackquote_button_label', $label, $option );
		return is_string( $filtered ) && '' !== trim( $filtered ) ? $filtered : $label;
	}

	/**
	 * URL that issues a fresh submit nonce.
	 *
	 * Prefers WooCommerce's `?wc-ajax=` endpoint because page caches are configured to
	 * bypass it. Falls back to admin-ajax.php if `WC_AJAX` is somehow unavailable — the
	 * plugin already refuses to load without WooCommerce, so that is defence in depth
	 * rather than a supported configuration.
	 *
	 * @return string
	 */
	private function nonce_endpoint() {
		if ( class_exists( 'WC_AJAX' ) ) {
			return WC_AJAX::get_endpoint( 'tack_quote_nonce' );
		}
		return add_query_arg( 'action', 'tack_quote_nonce', admin_url( 'admin-ajax.php' ) );
	}

	/**
	 * Issue a fresh `tack_request_quote` nonce.
	 *
	 * Deliberately NOT nonce-protected: this endpoint exists to hand out a nonce, so
	 * requiring one would be circular. It is safe because a nonce is bound to the
	 * requester's own session and user id, so a token fetched here is only usable by
	 * whoever asked for it — handing one to an attacker gains them nothing they could not
	 * mint by loading the page.
	 *
	 * @return void
	 */
	public function handle_nonce_refresh() {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::set_nocache_constants();
		}
		nocache_headers();

		wp_send_json_success( array( 'nonce' => wp_create_nonce( 'tack_request_quote' ) ) );
	}

	/**
	 * Enqueue the small JS/CSS the buttons need — loaded on every front-end
	 * page (not just product/cart) so the floating quote-list button/drawer
	 * is always reachable, the same way a theme's mini-cart usually is.
	 */
	public function enqueue_assets() {
		if ( is_admin() ) {
			return;
		}
		// Asset version: the plugin version in production, the file's mtime when WP_DEBUG is
		// on. TACK_QUOTES_VERSION is a hardcoded constant, so during development every edit
		// to these files kept the SAME ?ver= and browsers served the cached copy — a fix
		// applied to the JS looked like a fix that did not work, which cost real debugging
		// time. Production behaviour is unchanged: released versions still bust the cache
		// through the version bump.
		$js     = TACK_QUOTES_DIR . 'assets/js/tack-quotes.js';
		$js_ver = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( $js ) )
			? (string) filemtime( $js )
			: TACK_QUOTES_VERSION;

		self::enqueue_styles();
		// The Add to Cart with Options block's variation state (1.10.0); a plain
		// script with no dependencies, kept apart so it can be tested in Node.
		$wo     = TACK_QUOTES_DIR . 'assets/js/tack-with-options.js';
		$wo_ver = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( $wo ) )
			? (string) filemtime( $wo )
			: TACK_QUOTES_VERSION;
		wp_register_script( 'tackquote-with-options', TACK_QUOTES_URL . 'assets/js/tack-with-options.js', array(), $wo_ver, true );
		// 1.12.0: the seller-designed form's conditional fields and seller calendar run on
		// the same script as the application forms (`window.TackQuoteForms.bind`).
		$quote_form = ( new Tack_Quote_Form() )->script_config();
		$deps       = array( 'jquery', 'wp-i18n', 'tackquote-with-options' );
		if ( null !== $quote_form ) {
			wp_register_script( 'tackquote-storefront-forms', TACK_QUOTES_URL . 'assets/js/tack-storefront-forms.js', array(), self::asset_version( 'assets/js/tack-storefront-forms.js' ), true );
			$deps[] = 'tackquote-storefront-forms';
		}
		wp_enqueue_script( 'tackquote', TACK_QUOTES_URL . 'assets/js/tack-quotes.js', $deps, $js_ver, true );

		/*
		 * The storefront text lives in the script as wp.i18n __() calls. No path is
		 * passed ON PURPOSE: with an explicit path WordPress reads that folder's JSON
		 * BEFORE the translate.wordpress.org language pack (load_script_textdomain()),
		 * the opposite of the PHP side. Without one it asks the textdomain registry,
		 * which prefers wp-content/languages/plugins/ and falls back to this plugin's
		 * languages/ folder registered by Tack_Quotes::load_textdomain(). Same order
		 * for PHP and JS: a language pack, when one exists, replaces the bundled file.
		 */
		wp_set_script_translations( 'tackquote', 'tackquote' );
		wp_localize_script(
			'tackquote',
			'TackQuotes',
			array(
				'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
				'nonce'               => wp_create_nonce( 'tack_request_quote' ),
				// Where to get a FRESH nonce when the one above has been cached past its
				// lifetime. Only the URL is baked into the page, never a token, so this
				// stays valid no matter how long the HTML sits in a cache.
				'nonceUrl'            => $this->nonce_endpoint(),
				'customerEmail'       => $this->current_customer_email(),
				// Signed-in visitors only, like the email: '' for guests.
				'customerFirstName'   => $this->current_customer_name( 'first' ),
				'customerLastName'    => $this->current_customer_name( 'last' ),
				'checkoutButtonLabel' => self::button_label( 'tack_quotes_checkout_button_label' ),
				// 1.10.0: the theme's button classes, for the buttons the script builds (the modal).
				'buttonClass'         => self::button_class(),
				// The seller's registration policy drives which fields the form renders. Null
				// when Tack is unreachable, in which case the JS falls back to a minimal
				// name+email form rather than rendering nothing — a shopper must still be able
				// to ask for a quote when our own API is having a bad day.
				'registration'        => $this->registration_config(),
				// 1.10.0 storefront layout. Defaults reproduce the 1.8.x launcher exactly.
				'fab'                 => self::fab_settings(),
				'opens'               => self::opens(),
				'pageUrl'             => self::quote_page_url(),
				// The list is re-priced at the line quantity only for a signed-in buyer whose
				// store uses TackQuote prices; guests keep the store price (nothing to resolve).
				'repriceEnabled'      => $this->reprice_enabled(),
				// The Cart block changes the cart client-side without a page load, so the
				// cart-page button re-reads the live cart from WooCommerce's Store API before
				// falling back to the server-rendered snapshot. Same site, shopper's own
				// session cookie: nothing leaves the store.
				'storeCartUrl'        => function_exists( 'rest_url' ) ? rest_url( 'wc/store/v1/cart' ) : '',
				'price'               => $this->price_format(),
				// 1.10.0: the optional "Attach files" control. Null (no control, no
				// upload calls, no fields on the request) unless the merchant switched
				// attachments on AND the TackQuote server advertises `attachments`.
				'attachments'         => ( new Tack_Attachments() )->script_config(),
				// 1.12.0: the seller-designed quote request form, or null for the built-in one.
				'quoteForm'           => $quote_form,
			)
		);
	}

	/**
	 * The storefront stylesheets, and the accent colour when the merchant set one.
	 *
	 * `tackquote-layout` is always loaded: positioning, `hidden`, and an opaque
	 * surface for the floating panels, without which the controls do not work.
	 * `tackquote` (appearance) is skipped when the merchant chose "Use the theme's
	 * styles only". The accent is inlined on whichever handle is last, and only
	 * when set, so a store that never touched it gets no inline CSS at all.
	 *
	 * @since 1.10.0
	 *
	 * @return void
	 */
	public static function enqueue_styles() {
		$layout = 'assets/css/tack-quotes-layout.css';
		wp_enqueue_style( self::STYLE_LAYOUT, TACK_QUOTES_URL . $layout, array(), self::asset_version( $layout ) );
		$handle = self::STYLE_LAYOUT;
		if ( ! self::theme_styles_only() ) {
			$main = 'assets/css/tack-quotes.css';
			wp_enqueue_style( self::STYLE_MAIN, TACK_QUOTES_URL . $main, array( self::STYLE_LAYOUT ), self::asset_version( $main ) );
			$handle = self::STYLE_MAIN;
		}
		$css = self::accent_css( self::accent_color() );
		if ( '' !== $css ) {
			wp_add_inline_style( $handle, $css );
		}
	}

	/**
	 * Asset version: the plugin version in production, the file's mtime with WP_DEBUG
	 * on (TACK_QUOTES_VERSION is a constant, so during development every edit kept
	 * the same ?ver= and browsers served the cached copy).
	 *
	 * @param string $relative Path under the plugin folder.
	 * @return string
	 */
	private static function asset_version( $relative ) {
		$file = TACK_QUOTES_DIR . $relative;
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( $file ) ) ? (string) filemtime( $file ) : TACK_QUOTES_VERSION;
	}

	/**
	 * Does the merchant want the theme to style everything ("Use the theme's styles only")?
	 *
	 * @since 1.10.0
	 *
	 * @return bool
	 */
	public static function theme_styles_only() {
		$only = 'yes' === get_option( self::OPT_THEME_STYLES_ONLY, 'no' );

		/**
		 * Filters whether only the layout stylesheet is loaded, leaving all colour,
		 * type, borders and spacing to the theme. A theme can force it on.
		 *
		 * @since 1.10.0
		 *
		 * @param bool $only The merchant's setting.
		 */
		return (bool) apply_filters( 'tackquote_theme_styles_only', $only );
	}

	/**
	 * The merchant's accent colour as `#rrggbb` (or `#rgb`), or '' for the theme's.
	 *
	 * Read through `sanitize_hex_color()`, so a value that is not a hex colour —
	 * whatever put it in the database — is never printed into a stylesheet.
	 *
	 * @since 1.10.0
	 *
	 * @return string
	 */
	public static function accent_color() {
		$raw = trim( (string) get_option( self::OPT_ACCENT_COLOR, '' ) );
		if ( '' === $raw || ! function_exists( 'sanitize_hex_color' ) ) {
			return '';
		}
		return (string) sanitize_hex_color( $raw );
	}

	/**
	 * Inline CSS for an accent colour: the custom property, a readable text colour on
	 * it, and the rules that repaint the plugin's own buttons with it. '' for none.
	 *
	 * The selectors carry `html:root body` and a doubled class so they outrank the
	 * theme's and WooCommerce's button rules (`.woocommerce button.button.alt:hover`
	 * is 0,4,1) without `!important`, which would also beat a merchant's own CSS.
	 *
	 * @since 1.10.0
	 *
	 * @param string $hex A value already through sanitize_hex_color().
	 * @return string
	 */
	public static function accent_css( $hex ) {
		if ( ! is_string( $hex ) || ! preg_match( '/^#(?:[0-9a-fA-F]{3}){1,2}$/', $hex ) ) {
			return '';
		}
		$text    = self::readable_text_on( $hex );
		$primary = array( 'tack-quote-btn', 'tack-quote-list-checkout', 'tack-quote-page-submit', 'tack-quote-modal-submit', 'tack-quote-list-toggle', 'tack-quote-cart-btn', 'tack-card-quote-btn' );
		$second  = array( 'tack-add-to-quote-btn', 'tack-quote-modal-cancel', 'tack-quote-page-continue', 'tack-card-quote-link' );
		$sel     = function ( array $classes, $state ) {
			$out = array();
			foreach ( $classes as $c ) {
				// `.wp-element-button` too: a card control in a block grid wears the Button
				// block's classes without the classic `button` (1.12.0). Same specificity.
				$out[] = 'html:root body :is(.button,.wp-element-button).' . $c . '.' . $c . $state;
			}
			return implode( ',', $out );
		};
		return ':root{--tackquote-accent:' . $hex . ';--tackquote-accent-text:' . $text . '}'
			. $sel( $primary, '' ) . '{background-color:var(--tackquote-accent);border-color:var(--tackquote-accent);color:var(--tackquote-accent-text)}'
			. $sel( $primary, ':hover' ) . '{background-color:color-mix(in srgb,var(--tackquote-accent) 85%,var(--tackquote-accent-text));color:var(--tackquote-accent-text)}'
			. $sel( $second, '' ) . '{background-color:transparent;border:1px solid var(--tackquote-accent);color:var(--tackquote-accent)}'
			. $sel( $second, ':hover' ) . '{background-color:color-mix(in srgb,var(--tackquote-accent) 10%,transparent);color:var(--tackquote-accent)}';
	}

	/**
	 * Black or white, whichever has the higher WCAG 2 contrast ratio on `$hex`.
	 *
	 * @since 1.10.0
	 *
	 * @param string $hex `#rgb` or `#rrggbb`.
	 * @return string `#000` or `#fff`.
	 */
	public static function readable_text_on( $hex ) {
		$h = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $h ) ) {
			$h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
		}
		$lin = function ( $c ) {
			$c = $c / 255;
			return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		};
		$l   = 0.2126 * $lin( hexdec( substr( $h, 0, 2 ) ) ) + 0.7152 * $lin( hexdec( substr( $h, 2, 2 ) ) ) + 0.0722 * $lin( hexdec( substr( $h, 4, 2 ) ) );
		// Contrast with white is 1.05 / (L + 0.05); with black (L + 0.05) / 0.05.
		return ( 1.05 / ( $l + 0.05 ) ) >= ( ( $l + 0.05 ) / 0.05 ) ? '#fff' : '#000';
	}

	/**
	 * Email for pre-filling the modal, for a signed-in visitor only: their
	 * WooCommerce billing email first, then their account email. '' for guests.
	 *
	 * @return string
	 */
	private function current_customer_email() {
		/*
		 * Signed-in visitors only (since 1.10.0). This value is printed into every
		 * page's inline script; a guest's WooCommerce-session billing email would end up
		 * in pages that a full-page cache not varying on the session cookie serves to
		 * other visitors. Signed-in visitors bypass page caches.
		 */
		if ( ! is_user_logged_in() ) {
			return '';
		}
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$billing_email = WC()->customer->get_billing_email();
			if ( $billing_email ) {
				return $billing_email;
			}
		}
		$user = wp_get_current_user();
		return ( $user && $user->user_email ) ? (string) $user->user_email : '';
	}

	/**
	 * First or last name for pre-filling the modal, for a signed-in visitor only:
	 * their WooCommerce billing name first, then the WordPress profile name. '' for guests, for the same page-cache reason as the email.
	 *
	 * @since 1.10.0
	 *
	 * @param string $part `first` or `last`.
	 * @return string
	 */
	public function current_customer_name( $part ) {
		return self::customer_name( $part );
	}

	/**
	 * The signed-in customer's first or last name: WooCommerce billing first, then
	 * the WordPress profile. '' for guests. Shared by the quote modal and the
	 * wholesale application form, so both prefill the same name.
	 *
	 * @since 1.10.2
	 *
	 * @param string $part `first` or `last`.
	 * @return string
	 */
	public static function customer_name( $part ) {
		if ( ! is_user_logged_in() || ! in_array( $part, array( 'first', 'last' ), true ) ) {
			return '';
		}
		$getter = 'get_billing_' . $part . '_name';
		if ( function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->customer ) && is_object( WC()->customer ) && method_exists( WC()->customer, $getter ) ) {
			$name = trim( (string) WC()->customer->$getter() );
			if ( '' !== $name ) {
				return $name;
			}
		}
		$user = wp_get_current_user();
		$prop = $part . '_name';
		return ( $user && isset( $user->$prop ) ) ? trim( (string) $user->$prop ) : '';
	}

	/**
	 * Fetch the seller's registration policy for the storefront form.
	 *
	 * Deliberately tolerant: a null return means "render the minimal form", never "render
	 * nothing". The alternative — hiding the button when Tack is unreachable — loses a lead
	 * for a reason the shopper cannot see or fix.
	 *
	 * @return array|null
	 */
	private function registration_config() {
		if ( ! class_exists( 'Tack_Api_Client' ) ) {
			return null;
		}
		$client = new Tack_Api_Client();
		return $client->get_registration_config();
	}

	/**
	 * The answers to the seller's registration questions, checked against the policy
	 * TackQuote answered (`registration-config` `customFields`).
	 *
	 * Only questions the policy lists, with a key TackQuote itself accepts
	 * (`/^[a-zA-Z][a-zA-Z0-9_]{0,48}$/`, registration-policy.ts), and only those that
	 * apply to this kind of request (`appliesTo` company, buyer or both, the server's own
	 * rule: a company request is one with a company name, unless the policy takes
	 * individuals only). A checkbox answers 'true' or ''. TackQuote stays the authority
	 * and checks everything again; this only spares the shopper a round trip and keeps
	 * unknown keys off the wire.
	 *
	 * @since 1.13.0
	 *
	 * @param array      $raw        Posted `customFields`, sanitised.
	 * @param array|null $config     The registration config, or null when unavailable.
	 * @param bool       $is_company Whether the request names a company.
	 * @return array{values: array<string,string>, missing: string}
	 */
	public static function registration_answers( array $raw, $config, $is_company ) {
		$result = array(
			'values'  => array(),
			'missing' => '',
		);
		if ( ! is_array( $config ) || ! isset( $config['customFields'] ) || ! is_array( $config['customFields'] ) ) {
			return $result;
		}
		$company = $is_company && ! empty( $config['allowCompany'] );
		foreach ( $config['customFields'] as $question ) {
			if ( ! is_array( $question ) || ! isset( $question['key'] ) || ! is_string( $question['key'] )
				|| ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]{0,48}$/', $question['key'] ) ) {
				continue;
			}
			$applies = isset( $question['appliesTo'] ) ? (string) $question['appliesTo'] : 'both';
			if ( ( 'company' === $applies && ! $company ) || ( 'buyer' === $applies && $company ) ) {
				continue;
			}
			$key   = $question['key'];
			$type  = isset( $question['type'] ) ? (string) $question['type'] : 'text';
			$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? trim( (string) $raw[ $key ] ) : '';
			if ( 'checkbox' === $type ) {
				$value = in_array( strtolower( $value ), array( 'true', 'on', '1', 'yes' ), true ) ? 'true' : '';
			} else {
				$value = mb_substr( $value, 0, 'textarea' === $type ? 5000 : 500 );
			}
			if ( '' === $value && ! empty( $question['required'] ) && '' === $result['missing'] ) {
				$result['missing'] = isset( $question['label'] ) && is_string( $question['label'] ) ? sanitize_text_field( $question['label'] ) : $key;
			}
			$result['values'][ $key ] = $value;
		}
		return $result;
	}

	/**
	 * Product-page buttons — merchant-configurable: "Add to Quote" (adds the
	 * product to the browser-side quote list — never the WooCommerce cart),
	 * "Request a Quote" (submits a quote for just this product immediately),
	 * both, or neither.
	 *
	 * @param WC_Product|string|null $for_product The product to render for; anything else
	 *                                            (a hook's empty argument) means the page's
	 *                                            global product.
	 * @param string                 $scope       `add-to-cart-with-options` when rendered after
	 *                                            that block (1.10.0): the container then names
	 *                                            the block and, for a variable product, carries
	 *                                            the variation states the JS reads.
	 */
	public function render_product_button( $for_product = null, $scope = '' ) {
		// Hooks fire this with no argument (WordPress passes ''), so the page's
		// product is the fallback; the block filter passes the block's product.
		$product = $for_product instanceof WC_Product ? $for_product : ( $GLOBALS['product'] ?? null );
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		/*
		 * Fired by a hook from inside a blockified Add to Cart with Options form:
		 * print nothing, and leave the once-flag unset so the block's render filter
		 * puts the buttons after the block. A button inside that form would switch
		 * WooCommerce to its plain posted form (`has_form_elements()`), and the
		 * buttons could not read the block's variation from there anyway.
		 */
		if ( ! $for_product instanceof WC_Product && Tack_Block_Product::in_blockified_with_options( $product ) ) {
			return;
		}

		/*
		 * An external product's form is a GET to the other store (`external.php`): every
		 * field inside it, the quote quantity included, would ride along on the shopper's
		 * way out. Its buttons are left to the mounts after the form (the summary
		 * fallback, or the Add to Cart blocks' render filter), once-flag unset.
		 */
		if ( ! $for_product instanceof WC_Product && $product->is_type( 'external' ) && doing_action( 'woocommerce_after_add_to_cart_button' ) ) {
			return;
		}

		/*
		 * Rendered once per product, whichever mount point fires first. Both are
		 * registered (see init()) because only one of them exists in any given
		 * mode, and on a normal store both fire.
		 */
		$product_id = $product->get_id();
		if ( in_array( $product_id, $this->rendered_product_ids, true ) ) {
			return;
		}
		$this->rendered_product_ids[] = $product_id;

		$show_add_to_quote  = 'yes' === get_option( 'tack_quotes_show_add_to_quote', 'yes' );
		$show_request_quote = 'yes' === get_option( 'tack_quotes_show_request_quote', 'yes' );
		if ( ! $show_add_to_quote && ! $show_request_quote ) {
			return;
		}

		echo '<div class="tack-quote-buttons"';
		if ( $show_add_to_quote && $product->is_type( 'variable' ) ) {
			// The chosen variation's own SKU and price for the quote-list row.
			$variation_lines = Tack_Block_Product::variation_lines( $product );
			echo ' data-tack-variation-lines="' . esc_attr( (string) wp_json_encode( (object) $variation_lines ) ) . '"';
			// How to name an "Any …" attribute's chosen value in the quote list (1.12.0).
			foreach ( $variation_lines as $variation_line ) {
				if ( ! empty( $variation_line['a'] ) ) {
					echo ' data-tack-attribute-terms="' . esc_attr( (string) wp_json_encode( (object) Tack_Block_Product::attribute_terms( $product ) ) ) . '"';
					break;
				}
			}
		}
		if ( $product->is_type( 'grouped' ) ) {
			/*
			 * A grouped product is quoted as its children (1.12.0): one line per child
			 * the shopper gave a quantity, never the group itself. The quantities are
			 * WooCommerce's own `quantity[<child id>]` inputs; this map says which
			 * children can be quoted and what the quote list shows for each.
			 */
			echo ' data-tack-group="' . esc_attr( (string) wp_json_encode( (object) Tack_Block_Product::grouped_children( $product ) ) ) . '"';
		}
		if ( self::WITH_OPTIONS_SCOPE === $scope ) {
			echo ' data-tack-scope="' . esc_attr( self::WITH_OPTIONS_SCOPE ) . '"';
			if ( $product->is_type( 'variable' ) ) {
				echo ' data-tack-variations="' . esc_attr( (string) wp_json_encode( (object) Tack_Block_Product::variation_states( $product ) ) ) . '"';
			}
		}
		echo '>';

		/*
		 * The quantity to quote, where WooCommerce shows none (read by tack-quotes.js):
		 * the Add to Cart with Options block for a quote-only or external product, and the
		 * classic form (or Add to Cart Form block) for a simple product that is quote only,
		 * unpriced or out of stock, or an external one. Not when the buttons are rendered
		 * inside a form that already has WooCommerce's input.
		 */
		$own_quantity = self::WITH_OPTIONS_SCOPE === $scope
			? Tack_Block_Product::with_options_omits_quantity( $product )
			: Tack_Block_Product::form_omits_quantity( $product ) && ! doing_action( 'woocommerce_after_add_to_cart_button' );
		if ( $own_quantity && function_exists( 'woocommerce_quantity_input' ) ) {
			woocommerce_quantity_input( Tack_Block_Product::quote_quantity_args( $product ), $product );
		}

		if ( $show_add_to_quote ) {
			$label = self::button_label( 'tack_quotes_button_label' );
			$data  = array(
				'product-id'    => $product->get_id(),
				'product-name'  => $product->get_name(),
				'product-sku'   => $product->get_sku(),
				'product-price' => wc_get_price_excluding_tax( $product ),
			);
			// Sold individually: the quote list keeps it at one, as the quote line does.
			if ( $product->is_sold_individually() ) {
				$data['product-max'] = 1;
			}
			$this->button( $data, 'tack-add-to-quote-btn', $label );
		}

		if ( $show_request_quote ) {
			$label = self::button_label( 'tack_quotes_request_button_label' );
			// The final action is `alt` (the theme's primary button) when it is the
			// product's only action: not purchasable means quote-only or unpriced.
			$primary = ! $product->is_purchasable();
			$this->button( array( 'product-id' => $product->get_id() ), $primary ? 'alt tack-quote-btn' : 'tack-quote-btn', $label );
		}

		echo '</div>';
	}

	/**
	 * The quote-only mount (`woocommerce_single_product_summary`), except when
	 * WooCommerce's block-template compatibility layer is the one firing it: that
	 * happens before the post excerpt, outside the add-to-cart form the JS reads
	 * quantity and variation from, and the Add to Cart block filter renders the
	 * buttons in the right place instead.
	 *
	 * @since 1.10.0
	 */
	public function render_product_button_fallback() {
		if ( Tack_Block_Product::is_compat_hook() ) {
			return;
		}
		$this->render_product_button();
	}

	/**
	 * `render_block_woocommerce/add-to-cart-form` and `.../add-to-cart-with-options`:
	 * append the product-page buttons after the block when they were not already
	 * rendered inside it.
	 *
	 * The block returns an empty string for a product that is not purchasable
	 * (quote-only, or no price), which is the case this exists for. The Add to
	 * Cart with Options block in its blockified mode is the other: the buttons are
	 * kept out of its form (see `render_product_button()`) and land here, marked
	 * with the block so `tack-quotes.js` reads that form's variation and quantity.
	 *
	 * @since 1.10.0
	 *
	 * @param string               $block_content Rendered block.
	 * @param array                $parsed_block  Parsed block; its `blockName` says which block.
	 * @param WP_Block|object|null $instance      Block instance; its `postId` context names the product.
	 * @return string
	 */
	public function append_to_add_to_cart_block( $block_content, $parsed_block = array(), $instance = null ) {
		$product = Tack_Block_Product::from_block( $instance );
		if ( null === $product ) {
			return $block_content;
		}
		$name = is_array( $parsed_block ) && isset( $parsed_block['blockName'] ) ? (string) $parsed_block['blockName'] : '';
		ob_start();
		$this->render_product_button( $product, Tack_Block_Product::WITH_OPTIONS === $name ? self::WITH_OPTIONS_SCOPE : '' );
		return (string) $block_content . (string) ob_get_clean();
	}

	/**
	 * Floating "quote list" launcher + drawer, printed once in the footer of
	 * every front-end page the merchant chose. Empty/hidden by JS until at least
	 * one product has been added. This — not the WooCommerce cart page — is where
	 * shoppers review what they've added and submit "Checkout as Quote".
	 *
	 * Since 1.10.0 the launcher's side, offsets, label, size, pages and mobile
	 * behaviour are settings (see `fab_settings()`); every default reproduces the
	 * 1.8.x launcher. The markup carries the choices as classes, data attributes
	 * and two CSS custom properties; nothing is positioned inline.
	 */
	public function render_quote_list_drawer() {
		if ( is_admin() ) {
			return;
		}
		$fab = self::fab_settings();
		if ( ! $this->fab_shows_here( $fab['pages'] ) ) {
			return;
		}

		$classes = array( 'tack-quote-list-widget' );
		if ( 'bottom-left' === $fab['position'] ) {
			$classes[] = 'tack-fab-left';
		}
		if ( 'compact' === $fab['size'] ) {
			$classes[] = 'tack-fab-compact';
		}
		if ( $fab['iconOnly'] ) {
			$classes[] = 'tack-fab-icon-only';
		}
		if ( ! $fab['showCount'] ) {
			$classes[] = 'tack-fab-no-count';
		}
		if ( $fab['hideMobile'] ) {
			$classes[] = 'tack-fab-hide-mobile';
		}
		$style = sprintf( '--tack-fab-x:%dpx;--tack-fab-y:%dpx', $fab['offsetX'], $fab['offsetY'] );
		$opens = self::opens();

		$args = array(
			'classes'        => $classes,
			'fab'            => $fab,
			'opens'          => $opens,
			'page_url'       => 'page' === $opens ? self::quote_page_url() : '',
			'style'          => $style,
			'toggle_class'   => self::button_class( 'tack-quote-list-toggle' ),
			'checkout_class' => self::button_class( 'alt tack-quote-btn tack-quote-list-checkout' ),
			'checkout_label' => self::button_label( 'tack_quotes_checkout_button_label' ),
		);

		/**
		 * Filters what the quote-list launcher and drawer template receives.
		 *
		 * @since 1.10.0
		 *
		 * @param array $args See templates/tackquote/quote-list-drawer.php.
		 */
		$args = array_merge( $args, (array) apply_filters( 'tackquote_quote_list_drawer_args', $args ) );

		Tack_Templates::render( 'quote-list-drawer.php', $args );
	}

	/**
	 * Can a quote control open the quote modal on this page? (1.12.0.)
	 *
	 * Decides whether the seller-designed form is read and printed here: a page with
	 * no launcher, no product-page buttons, no card buttons, no cart control and no
	 * quote page cannot open the modal, so it costs no form read.
	 *
	 * @return bool
	 */
	public static function quote_controls_possible() {
		if ( 'yes' === get_option( self::OPT_CARD_BUTTONS, 'no' ) ) {
			return true; // Card controls can sit in any block grid, on any page.
		}
		$fab = self::fab_settings();
		if ( 'all' === $fab['pages'] ) {
			return true;
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			return true;
		}
		if ( function_exists( 'is_cart' ) && is_cart() && ( 'cart' === $fab['pages'] || 'yes' === get_option( self::OPT_CART_BUTTON, 'no' ) ) ) {
			return true;
		}
		// The quote page and quick order: their own shortcodes or block in this page's
		// content. has_shortcode() reads post_content only, so a shortcode placed in a
		// widget, a template part or a block template is not seen here; the
		// `tackquote_quote_controls_possible` filter below lets a site say so.
		$post = function_exists( 'get_post' ) ? get_post() : null;
		if ( $post instanceof WP_Post && function_exists( 'has_shortcode' ) ) {
			$content = (string) $post->post_content;
			if ( has_shortcode( $content, 'tackquote_quote_page' ) || has_shortcode( $content, Tack_Quick_Order::SHORTCODE ) || false !== strpos( $content, 'wp:' . Tack_Quick_Order::BLOCK ) ) {
				return true;
			}
		}
		/**
		 * Filters whether a quote control can open the quote modal on this page, which
		 * decides whether the seller-designed quote form is read and printed here.
		 *
		 * @since 1.12.0
		 *
		 * @param bool $possible False: nothing on this page opens the modal.
		 */
		return (bool) apply_filters( 'tackquote_quote_controls_possible', false );
	}

	/**
	 * Does the launcher belong on THIS page, per the "Show on" setting?
	 *
	 * @param string $pages One of all|product|cart|none.
	 * @return bool
	 */
	private function fab_shows_here( $pages ) {
		switch ( $pages ) {
			case 'none':
				return false;
			case 'product':
				return function_exists( 'is_product' ) && is_product();
			case 'cart':
				return function_exists( 'is_cart' ) && is_cart();
			default:
				return true;
		}
	}

	/**
	 * The launcher defaults — the 1.8.x launcher, exactly: bottom right, 20 px in
	 * from each edge, "Quote list (n)", regular size, every page, shown on mobile.
	 *
	 * @since 1.10.0
	 *
	 * @return array
	 */
	public static function fab_defaults() {
		return array(
			'position'   => 'bottom-right',
			'offsetX'    => 20,
			'offsetY'    => 20,
			'pages'      => 'all',
			'label'      => __( 'Quote list', 'tackquote' ),
			'iconOnly'   => false,
			'showCount'  => true,
			'size'       => 'regular',
			'hideMobile' => false,
		);
	}

	/**
	 * The launcher settings as saved, each checked against its allowed values;
	 * anything unrecognised is the default. The ids mirror the Shopify quote
	 * launcher block (`quote-fab.liquid`: position, offset_x, offset_y, pages,
	 * label, icon_only, show_count, size, hide_on_mobile) so a merchant moving
	 * between platforms meets the same choices.
	 *
	 * @since 1.10.0
	 *
	 * @return array{position:string,offsetX:int,offsetY:int,pages:string,label:string,iconOnly:bool,showCount:bool,size:string,hideMobile:bool}
	 */
	public static function fab_settings() {
		$d        = self::fab_defaults();
		$position = (string) get_option( self::OPT_FAB_POSITION, $d['position'] );
		$pages    = (string) get_option( self::OPT_FAB_PAGES, $d['pages'] );
		$size     = (string) get_option( self::OPT_FAB_SIZE, $d['size'] );
		$label    = trim( (string) get_option( self::OPT_FAB_LABEL, '' ) );

		return array(
			'position'   => in_array( $position, array( 'bottom-right', 'bottom-left' ), true ) ? $position : $d['position'],
			'offsetX'    => self::offset_px( get_option( self::OPT_FAB_OFFSET_X, $d['offsetX'] ), $d['offsetX'] ),
			'offsetY'    => self::offset_px( get_option( self::OPT_FAB_OFFSET_Y, $d['offsetY'] ), $d['offsetY'] ),
			'pages'      => in_array( $pages, array( 'all', 'product', 'cart', 'none' ), true ) ? $pages : $d['pages'],
			'label'      => '' === $label ? $d['label'] : $label,
			'iconOnly'   => 'yes' === get_option( self::OPT_FAB_ICON_ONLY, 'no' ),
			'showCount'  => 'yes' === get_option( self::OPT_FAB_SHOW_COUNT, 'yes' ),
			'size'       => in_array( $size, array( 'compact', 'regular' ), true ) ? $size : $d['size'],
			'hideMobile' => 'yes' === get_option( self::OPT_FAB_HIDE_MOBILE, 'no' ),
		);
	}

	/**
	 * A launcher offset in whole pixels within [0, FAB_OFFSET_MAX], else the default.
	 *
	 * @param mixed $value    Stored value.
	 * @param int   $fallback Default.
	 * @return int
	 */
	private static function offset_px( $value, $fallback ) {
		if ( ! is_numeric( $value ) ) {
			return (int) $fallback;
		}
		$n = (int) $value;
		return ( $n >= 0 && $n <= self::FAB_OFFSET_MAX ) ? $n : (int) $fallback;
	}

	/**
	 * What the launcher and the card/cart buttons open: `drawer` (default) or
	 * `page`. `page` needs a URL; without one the drawer is used so a saved
	 * setting with a blank URL cannot make the launcher do nothing.
	 *
	 * @since 1.10.0
	 *
	 * @return string
	 */
	public static function opens() {
		return 'page' === get_option( self::OPT_OPENS, 'drawer' ) && '' !== self::quote_page_url() ? 'page' : 'drawer';
	}

	/**
	 * URL of the merchant page carrying `[tackquote_quote_page]`, or ''.
	 *
	 * @since 1.10.0
	 *
	 * @return string
	 */
	public static function quote_page_url() {
		return trim( (string) get_option( self::OPT_PAGE_URL, '' ) );
	}

	/**
	 * Is the quote list re-priced at the line quantity for this visitor?
	 *
	 * Only a signed-in buyer on a store that uses TackQuote prices: the resolve
	 * call needs a buyer email and the merchant's switch, and a guest's list keeps
	 * the store price it was added at (there is nothing to resolve for them).
	 *
	 * @since 1.10.0
	 *
	 * @return bool
	 */
	public function reprice_enabled() {
		return class_exists( 'Tack_Wholesale_Pricing' )
			&& Tack_Wholesale_Pricing::is_enabled()
			&& is_user_logged_in()
			&& '' !== (string) get_option( 'tack_quotes_api_key', '' );
	}

	/**
	 * The store's price format, so the storefront script can print a unit price
	 * the way the store does (symbol, decimals, separators, position). Read from
	 * WooCommerce's own settings helpers; nothing here is invented.
	 *
	 * @since 1.10.0
	 *
	 * @return array{symbol:string,decimals:int,decimalSep:string,thousandSep:string,position:string}
	 */
	private function price_format() {
		return array(
			'symbol'      => function_exists( 'get_woocommerce_currency_symbol' )
				? html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' )
				: '',
			'decimals'    => function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
			'decimalSep'  => function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : '.',
			'thousandSep' => function_exists( 'wc_get_price_thousand_separator' ) ? (string) wc_get_price_thousand_separator() : ',',
			'position'    => (string) get_option( 'woocommerce_currency_pos', 'left' ),
		);
	}

	/**
	 * The class list for an injected control: WooCommerce's own button classes,
	 * so the theme paints it like its own buttons.
	 *
	 * Block themes style `.wp-element-button` (the class WooCommerce adds to its
	 * own loop and cart buttons through `wc_wp_theme_get_element_class_name( 'button' )`,
	 * includes/wc-conditional-functions.php); classic themes style `.button`.
	 * No colour is set by the plugin for the 1.10.0 controls.
	 *
	 * @since 1.10.0
	 *
	 * @param string $extra Plugin classes to append (space-separated).
	 * @return string
	 */
	public static function button_class( $extra = '' ) {
		$classes = array( 'button' );
		$element = '';
		if ( function_exists( 'wc_wp_theme_get_element_class_name' ) ) {
			$element = (string) wc_wp_theme_get_element_class_name( 'button' );
		} elseif ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			$element = 'wp-element-button';
		}
		if ( '' !== $element ) {
			$classes[] = $element;
		}
		if ( '' !== (string) $extra ) {
			$classes[] = (string) $extra;
		}
		$list = implode( ' ', $classes );

		/**
		 * Filters the class list of a storefront button or button-styled link.
		 *
		 * The default is WooCommerce's own button classes, so the theme paints the
		 * control like its other buttons. Keep the `tack-*` classes in `$extra`: the
		 * storefront script binds to them.
		 *
		 * @since 1.10.0
		 *
		 * @param string $list  Space-separated classes.
		 * @param string $extra The plugin classes that were appended.
		 */
		$filtered = apply_filters( 'tackquote_button_classes', $list, (string) $extra );
		return is_string( $filtered ) && '' !== trim( $filtered ) ? $filtered : $list;
	}

	/**
	 * "Add to Quote" on a product card in the shop, category and search loops
	 * (`OPT_CARD_BUTTONS`; unset reads as off, and the first connection sets it on).
	 *
	 * A simple product is added to the quote list directly, quantity 1. A product
	 * whose card cannot name what would be quoted — variable (which size?),
	 * grouped (which child?), external (not sold here) — links to its page
	 * instead, where the product-page buttons take over. That is what the
	 * BigCommerce widget does on its cards too, and the alternative — quoting a
	 * variable parent — records the wrong SKU at the cheapest variation's price.
	 *
	 * @since 1.10.0
	 */
	public function render_card_button() {
		if ( 'yes' !== get_option( self::OPT_CARD_BUTTONS, 'no' ) ) {
			return;
		}
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		// The card's Product Button block already carries the control (block archive).
		$id = (int) $product->get_id();
		if ( ! empty( $this->block_cards[ $id ] ) && Tack_Block_Product::is_compat_hook() ) {
			--$this->block_cards[ $id ];
			return;
		}
		echo wp_kses( $this->card_button_html( $product ), self::card_button_allowed_html() );
	}

	/**
	 * `render_block_woocommerce/product-button`: the card control after a Product Button
	 * block, in a grid built with blocks (1.12.0, off with the card setting).
	 *
	 * Not on the product page: the Add to Cart with Options block renders a Product Button
	 * inside its own form (context `woocommerce/isDescendantOfAddToCartWithOptions`), and
	 * the product-page buttons are rendered there already.
	 *
	 * @since 1.12.0
	 *
	 * @param string               $block_content Rendered block.
	 * @param array                $parsed_block  Parsed block.
	 * @param WP_Block|object|null $instance      Block instance; `postId` context names the product.
	 * @return string
	 */
	public function append_card_to_product_button( $block_content, $parsed_block = array(), $instance = null ) {
		if ( 'yes' !== get_option( self::OPT_CARD_BUTTONS, 'no' ) ) {
			return $block_content;
		}
		if ( is_object( $instance ) && isset( $instance->context ) && is_array( $instance->context )
			&& ! empty( $instance->context['woocommerce/isDescendantOfAddToCartWithOptions'] ) ) {
			return $block_content;
		}
		$product = Tack_Block_Product::from_block( $instance );
		if ( null === $product ) {
			return $block_content;
		}
		$html = $this->card_button_html( $product );
		if ( '' === $html ) {
			return $block_content;
		}
		$id                       = (int) $product->get_id();
		$this->block_cards[ $id ] = ( isset( $this->block_cards[ $id ] ) ? $this->block_cards[ $id ] : 0 ) + 1;
		// In a wrapper that wears the Product Button block's own alignment and font-size
		// classes, so the control is aligned and sized like the card's Add to cart,
		// whatever the theme or the block settings chose (no size is set here).
		$wrapper = self::card_wrapper_class( (string) $block_content );

		/*
		 * In a block grid the card's own Add to cart is a Button block link
		 * (`wp-block-button__link wp-element-button`) with no classic `button` class,
		 * which themes and WooCommerce's classic stylesheet pad differently: the
		 * control drops it too, so it takes exactly the padding and font of the button
		 * beside it (it was 13px wider on Twenty Twenty-Five at 390px, browser check of
		 * 1.12.0). Only the first class attribute (this class's own markup) is touched.
		 */
		$html = (string) preg_replace_callback(
			'/class="([^"]*)"/',
			static function ( $m ) {
				$kept = array_diff( preg_split( '/\s+/', trim( $m[1] ) ), array( 'button' ) );
				// The Button block classes the card's Add to cart always wears, on every
				// theme (WooCommerce's ProductButton.php, 11.2.1, adds both itself). On a
				// classic theme button_class() adds neither, so without them the control
				// would be a bare browser-default button the accent CSS also misses.
				$kept = array_unique( array_merge( array( 'wp-block-button__link', 'wp-element-button' ), $kept ) );
				return 'class="' . esc_attr( implode( ' ', $kept ) ) . '"';
			},
			$html,
			1
		);
		// The block puts its preset font-size class on the button too (a theme's button
		// element style would otherwise win over the inherited size): so does the control.
		if ( preg_match_all( '/\bhas-[a-z0-9-]+-font-size\b/', $wrapper, $sizes ) > 0 ) {
			// $html is this class's own markup, whose first attribute is `class="…"`.
			$html = preg_replace( '/class="/', 'class="' . esc_attr( implode( ' ', $sizes[0] ) ) . ' ', $html, 1 );
		}
		return (string) $block_content . '<div class="' . esc_attr( $wrapper ) . '">' . $html . '</div>';
	}

	/**
	 * Classes for the card control's wrapper: `wp-block-button tack-card-quote`, plus the
	 * Product Button block's own layout and typography classes (alignment, text
	 * alignment, preset font size, block font size) read from its rendered wrapper.
	 *
	 * @since 1.12.0
	 *
	 * @param string $block_content The rendered Product Button block.
	 * @return string
	 */
	public static function card_wrapper_class( $block_content ) {
		$classes = array( 'wp-block-button', 'tack-card-quote' );
		// The class attribute of the block's first tag (its wrapper).
		if ( 1 === preg_match( '/^\s*<[a-z][a-z0-9]*\b[^>]*?\sclass="([^"]*)"/i', $block_content, $first ) ) {
			foreach ( preg_split( '/\s+/', html_entity_decode( $first[1], ENT_QUOTES, 'UTF-8' ) ) as $class ) {
				if ( 1 === preg_match( '/^(?:align(?:left|center|right|wide|full)|align-(?:left|center|right)|has-text-align-(?:left|center|right)|has-[a-z0-9-]+-font-size|has-custom-font-size)$/', $class ) ) {
					$classes[] = $class;
				}
			}
		}
		return implode( ' ', array_unique( $classes ) );
	}

	/**
	 * Exactly the markup card_button_html() builds, for escaping it where it is echoed.
	 *
	 * @since 1.12.0
	 *
	 * @return array
	 */
	private static function card_button_allowed_html() {
		return array(
			'button' => array(
				'type'               => true,
				'class'              => true,
				'data-product-id'    => true,
				'data-product-name'  => true,
				'data-product-sku'   => true,
				'data-product-price' => true,
				'data-product-max'   => true,
				'aria-label'         => true,
			),
			'a'      => array(
				'href'            => true,
				'class'           => true,
				'data-product-id' => true,
				'aria-label'      => true,
			),
		);
	}

	/**
	 * The card control for one product: an "Add to Quote" button for a simple product,
	 * a link to choose options otherwise.
	 *
	 * @since 1.12.0 (was the body of render_card_button())
	 *
	 * @param WC_Product $product The card's product.
	 * @return string
	 */
	private function card_button_html( $product ) {
		$name = (string) $product->get_name();

		/*
		 * Block themes list products with the Product Collection block, whose own
		 * button is a Button block link (`wp-block-button__link`): the card control
		 * wears that class too, so it takes the same shape as the theme's card button.
		 */
		$card = ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) ? 'wp-block-button__link ' : '';

		if ( $product->is_type( 'simple' ) ) {
			return sprintf(
				'<button type="button" class="%1$s" data-product-id="%2$d" data-product-name="%3$s" data-product-sku="%4$s" data-product-price="%5$s"%8$s aria-label="%6$s">%7$s</button>',
				esc_attr( self::button_class( $card . 'tack-card-quote-btn' ) ),
				(int) $product->get_id(),
				esc_attr( $name ),
				esc_attr( (string) $product->get_sku() ),
				esc_attr( (string) wc_get_price_excluding_tax( $product ) ),
				esc_attr(
					sprintf(
						/* translators: %s: product name. */
						__( 'Add %s to quote', 'tackquote' ),
						$name
					)
				),
				esc_html( self::button_label( 'tack_quotes_button_label' ) ),
				// Sold individually: the quote list keeps it at one (1.12.0).
				$product->is_sold_individually() ? ' data-product-max="1"' : ''
			);
		}

		$url = get_permalink( $product->get_id() );
		if ( ! $url ) {
			return '';
		}
		/**
		 * Filters the card label for a product that must be configured before quoting.
		 *
		 * @since 1.10.0
		 *
		 * @param string     $label   Default "Choose options to quote".
		 * @param WC_Product $product The product.
		 */
		$label = (string) apply_filters( 'tack_quotes_card_options_label', __( 'Choose options to quote', 'tackquote' ), $product );
		return sprintf(
			'<a href="%1$s" class="%2$s" data-product-id="%3$d" aria-label="%4$s">%5$s</a>',
			esc_url( $url ),
			esc_attr( self::button_class( $card . 'tack-card-quote-link' ) ),
			(int) $product->get_id(),
			esc_attr(
				sprintf(
					/* translators: %s: product name. */
					__( 'Choose options for %s to quote', 'tackquote' ),
					$name
				)
			),
			esc_html( $label )
		);
	}

	/**
	 * The shopper's cart as quote-list lines: product and variation ids, SKU,
	 * name, quantity and the unit price excluding tax. Read from `WC()->cart`
	 * (`get_cart()` rows carry `product_id`, `variation_id`, `quantity` and the
	 * product under `data`; includes/class-wc-cart.php).
	 *
	 * @since 1.10.0
	 *
	 * @return array<int, array{product_id:int,variation_id:int,quantity:int,sku:string,name:string,price:float,attributes?:array<string,string>}>
	 */
	public function cart_lines() {
		if ( ! function_exists( 'WC' ) || ! is_object( WC()->cart ) || ! method_exists( WC()->cart, 'get_cart' ) ) {
			return array();
		}
		$lines = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$data = isset( $item['data'] ) ? $item['data'] : null;
			if ( ! is_object( $data ) || empty( $item['product_id'] ) ) {
				continue;
			}
			$lines[] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0,
				'quantity'     => isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1,
				'sku'          => method_exists( $data, 'get_sku' ) ? (string) $data->get_sku() : '',
				'name'         => ! empty( $item['variation_id'] )
					? Tack_Block_Product::cart_line_name( $item, $data )
					: ( method_exists( $data, 'get_name' ) ? (string) $data->get_name() : '' ),
				'price'        => function_exists( 'wc_get_price_excluding_tax' ) ? (float) wc_get_price_excluding_tax( $data ) : 0.0,
			);
			// The cart line's values for its variation's "Any …" attributes (1.12.0).
			$any = self::cart_any_attributes( $item, $data );
			if ( ! empty( $any ) ) {
				$lines[ count( $lines ) - 1 ]['attributes'] = $any;
			}
		}
		return $lines;
	}

	/**
	 * A cart line's values for its variation's "Any …" attributes, as the quote list
	 * carries them (`attribute_pa_color => blue`): the cart line stores what the shopper
	 * chose (`$cart_item['variation']`), the variation stores ''.
	 *
	 * @since 1.12.0
	 *
	 * @param array             $cart_item WooCommerce cart item.
	 * @param WC_Product|object $variation The line's product.
	 * @return array<string, string>
	 */
	public static function cart_any_attributes( array $cart_item, $variation ) {
		$out = array();
		if ( empty( $cart_item['variation_id'] ) || ! isset( $cart_item['variation'] ) || ! is_array( $cart_item['variation'] ) ) {
			return $out;
		}
		foreach ( Tack_Block_Product::any_attribute_keys( $variation ) as $key ) {
			if ( isset( $cart_item['variation'][ $key ] ) && '' !== (string) $cart_item['variation'][ $key ] ) {
				$out[ $key ] = (string) $cart_item['variation'][ $key ];
			}
		}
		return $out;
	}

	/**
	 * "Request a quote for your cart" under the classic cart's Proceed button
	 * (`OPT_CART_BUTTON`; unset reads as off, and the first connection sets it on).
	 *
	 * @since 1.10.0
	 */
	public function render_cart_quote_button() {
		if ( 'yes' !== get_option( self::OPT_CART_BUTTON, 'no' ) ) {
			return;
		}
		$lines = $this->cart_lines();
		if ( empty( $lines ) ) {
			return;
		}
		$this->cart_button_rendered = true;
		$this->print_cart_quote_button( $lines );
	}

	/**
	 * The same control for the Cart BLOCK, which renders no PHP hook beside its
	 * Proceed button: a fixed control printed in the footer of the cart page when
	 * the classic hook did not fire and the cart has lines. Since 1.12.0 only a
	 * fallback: on WooCommerce with the Blocks Integration API the control sits
	 * inside the Cart block, above Proceed to Checkout (Tack_Cart_Quote_Block).
	 *
	 * @since 1.10.0
	 */
	public function render_cart_quote_button_footer() {
		if ( is_admin() || $this->cart_button_rendered || 'yes' !== get_option( self::OPT_CART_BUTTON, 'no' ) ) {
			return;
		}
		// 1.12.0: the Cart block carries the control itself (Tack_Cart_Quote_Block).
		if ( class_exists( 'Tack_Cart_Quote_Block', false ) && Tack_Cart_Quote_Block::active() ) {
			return;
		}
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}
		$lines = $this->cart_lines();
		if ( empty( $lines ) ) {
			return;
		}
		$this->cart_button_rendered = true;
		echo '<div class="tack-quote-cart-fixed">';
		$this->print_cart_quote_button( $lines );
		echo '</div>';
	}

	/**
	 * The cart-page control. The lines travel on the element as JSON; the
	 * server re-derives every value from the ids on submit, as it does for the
	 * drawer, so the snapshot is only what the shopper sees added.
	 *
	 * @param array $lines Cart lines from `cart_lines()`.
	 */
	private function print_cart_quote_button( $lines ) {
		$label = trim( (string) get_option( self::OPT_CART_BUTTON_LABEL, '' ) );
		if ( '' === $label ) {
			$label = __( 'Request a quote for your cart', 'tackquote' );
		}
		printf(
			'<button type="button" class="%1$s" data-lines="%2$s">%3$s</button>',
			esc_attr( self::button_class( 'tack-quote-cart-btn' ) ),
			esc_attr( (string) wp_json_encode( $lines ) ),
			esc_html( $label )
		);
	}

	/**
	 * `[tackquote_quote_page target_price="yes" message="yes"]` — the quote page.
	 *
	 * Renders the shell; the storefront script fills it from the same
	 * `localStorage` list the drawer uses, so a product added anywhere on the
	 * store is on this page too. Quantities are editable, a target price per line
	 * is optional, and the message becomes the request note. Submit goes through
	 * the same `tack_request_quote` handler as the drawer.
	 *
	 * @since 1.10.0
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_quote_page( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'target_price' => 'yes',
				'message'      => 'yes',
			),
			is_array( $atts ) ? $atts : array(),
			'tackquote_quote_page'
		);
		$shop = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '';

		$args = array(
			'target_price'   => 'no' !== strtolower( (string) $atts['target_price'] ),
			'message'        => 'no' !== strtolower( (string) $atts['message'] ),
			'message_max'    => (int) self::NOTE_MAX_LENGTH,
			'shop_url'       => $shop,
			'continue_class' => self::button_class( 'tack-quote-page-continue' ),
			'submit_class'   => self::button_class( 'alt tack-quote-page-submit' ),
			'submit_label'   => self::button_label( 'tack_quotes_checkout_button_label' ),
		);

		/**
		 * Filters what the quote page template receives.
		 *
		 * @since 1.10.0
		 *
		 * @param array $args See templates/tackquote/quote-page.php.
		 * @param array $atts The shortcode attributes, after defaults.
		 */
		$args = array_merge( $args, (array) apply_filters( 'tackquote_quote_page_args', $args, $atts ) );

		return Tack_Templates::html( 'quote-page.php', $args );
	}

	/**
	 * Output button markup with data attributes.
	 *
	 * @param array  $data      Data attributes (key is used verbatim as data-{key}).
	 * @param string $css_class CSS class selector the JS binds its click handler to.
	 * @param string $label     Visible button text.
	 */
	private function button( $data, $css_class, $label ) {
		echo '<button type="button" class="' . esc_attr( self::button_class( $css_class ) ) . '"';
		foreach ( $data as $k => $v ) {
			echo ' data-' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
		echo '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * Count this caller's recent quote requests and say whether they are over the limit.
	 *
	 * Deliberately coarse. It exists to make flooding expensive, not to be an authorization
	 * boundary: the client address is only ever a hint (behind a CDN or load balancer it is
	 * whatever the proxy chain reports, and that chain is forgeable unless the host is
	 * configured to trust it), so a determined attacker rotates addresses. Until 1.10.0 the
	 * only counter was keyed on that forgeable address, so one script sending a new
	 * `X-Real-IP` per request was never limited. Tack_Rate_Limit now also charges the socket
	 * peer, which the client cannot choose; see that class.
	 *
	 * @return bool True when the caller is over the limit.
	 */
	private function rate_limit_exceeded() {
		return Tack_Rate_Limit::exceeded( 'tack_qr_', 'quote-request', $this->rate_limit_max() );
	}

	/**
	 * Count one quote request against this caller's allowance.
	 *
	 * Called immediately before the outbound API call, not at the top of the handler, and
	 * deliberately so. The expensive and abusable thing here is the request to TackQuote —
	 * it is what holds a worker open and what creates a lead — while a submission that fails
	 * validation returns in milliseconds with no outbound call at all. Charging quota for
	 * those would mean a shopper who mistypes their email address a few times locks
	 * themselves out of a form they are actively trying to use.
	 */
	private function record_rate_limit_hit() {
		Tack_Rate_Limit::hit( 'tack_qr_', 'quote-request', $this->rate_limit_max(), self::RATE_LIMIT_WINDOW );
	}

	/**
	 * The configured allowance.
	 *
	 * @return int Maximum requests per window. Zero or less disables the limit.
	 */
	private function rate_limit_max() {
		/**
		 * Filter the number of quote requests allowed per client per window.
		 *
		 * @since 1.3.1
		 *
		 * @param int $max Maximum requests. Zero or less disables the limit.
		 */
		return (int) apply_filters( 'tack_quotes_rate_limit_max', self::RATE_LIMIT_MAX );
	}

	/**
	 * AJAX handler: build line items from a single product or the submitted
	 * quote list, then call the Tack API.
	 */
	public function handle_request() {
		/*
		 * `$die` is passed as false deliberately.
		 *
		 * At its default of true, `check_ajax_referer()` answers a failed check with
		 * `wp_die( -1, 403 )` — HTTP 403 and a body of literally `-1`, no JSON. The storefront
		 * JS has nothing to read there, so it fell back to its generic "Could not create the
		 * quote. Please try again." — advice that can never work, for the one failure the
		 * shopper could actually fix.
		 *
		 * And this is not an edge case. The nonce is printed into the page by
		 * wp_localize_script(), so on any store with full-page caching it is baked into cached
		 * HTML and stops verifying once it ages past the nonce lifetime (24h by default). From
		 * then on every quote request from that cached page fails identically and permanently,
		 * with no signal to the shopper or the merchant that a cache purge is the fix.
		 *
		 * A distinguishable, actionable answer does not make the cached-nonce problem go away
		 * — the real cure is to stop baking the nonce into cacheable HTML — but it turns
		 * "silently broken forever" into "reload the page".
		 */
		if ( ! check_ajax_referer( 'tack_request_quote', 'nonce', false ) ) {
			wp_send_json_error(
				array(
					'code'    => 'tack_nonce_expired',
					'message' => __( 'This page has been open too long, or was served from a cache. Reload it and request the quote again.', 'tackquote' ),
					'reload'  => true,
				),
				403
			);
		}

		/*
		 * A nonce prevents CSRF. It does not prevent abuse.
		 *
		 * This handler is registered for `wp_ajax_nopriv_tack_request_quote` and the nonce it
		 * checks is printed into every page a logged-out visitor can load, so anybody can
		 * obtain one and replay this endpoint as fast as they like. Each hit holds a PHP-FPM
		 * worker open for the length of an outbound HTTP call — which is a store-wide denial
		 * of service on a small host, and an open channel for flooding the seller's TackQuote
		 * account with fake leads. Neither is a CSRF problem, so no nonce could have stopped
		 * either.
		 */
		if ( $this->rate_limit_exceeded() ) {
			wp_send_json_error(
				array(
					'code'    => 'tack_rate_limited',
					'message' => __( 'Too many quote requests from this connection. Please wait a few minutes and try again.', 'tackquote' ),
				),
				429
			);
		}

		$email        = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$note         = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$first_name   = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last_name    = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		$phone        = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$company_name = isset( $_POST['company_name'] ) ? sanitize_text_field( wp_unslash( $_POST['company_name'] ) ) : '';

		/*
		 * Company details arrive as company[key]=value.
		 *
		 * Values are sanitised as the array is read — `map_deep()` applies
		 * `sanitize_text_field()` to every leaf — rather than one at a time inside the loop.
		 * Same result, but the raw superglobal is never the thing being iterated, which is
		 * what the coding standards are asking for and what makes it obvious by inspection
		 * that no unsanitised value can escape this block.
		 *
		 * Keys are then restricted to a safe charset. That allowlist is mirrored in the
		 * storefront JS, which renders these same names into HTML attributes.
		 */
		$company = array();
		if ( isset( $_POST['company'] ) && is_array( $_POST['company'] ) ) {
			$raw_company = map_deep( wp_unslash( (array) $_POST['company'] ), 'sanitize_text_field' );
			foreach ( $raw_company as $key => $value ) {
				if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', $key ) ) {
					continue;
				}
				if ( is_scalar( $value ) ) {
					$company[ $key ] = (string) $value;
				}
			}
		}

		/*
		 * 1.12.0: the seller-designed form. Its answers replace the built-in fields: the
		 * role answers (email, name, company, phone, message) also travel as the request's
		 * own buyer fields, so TackQuote registers the buyer exactly as before, and the
		 * complete answers travel as `answers` for TackQuote to check against the version
		 * the shopper saw.
		 */
		$form_answers = null;
		$form_labels  = array();
		if ( isset( $_POST[ Tack_Quote_Form::VERSION_FIELD ] ) ) {
			$collected = ( new Tack_Quote_Form() )->collect(
				isset( $_POST[ Tack_Quote_Form::ANSWERS_FIELD ] ) && is_array( $_POST[ Tack_Quote_Form::ANSWERS_FIELD ] )
					? map_deep( wp_unslash( (array) $_POST[ Tack_Quote_Form::ANSWERS_FIELD ] ), 'sanitize_textarea_field' )
					: array(),
				isset( $_POST[ Tack_Quote_Form::FILES_FIELD ] ) && is_array( $_POST[ Tack_Quote_Form::FILES_FIELD ] )
					? map_deep( wp_unslash( (array) $_POST[ Tack_Quote_Form::FILES_FIELD ] ), 'sanitize_text_field' )
					: array(),
				sanitize_text_field( wp_unslash( $_POST[ Tack_Quote_Form::VERSION_FIELD ] ) ),
				isset( $_POST['upload_ids'] ) && is_array( $_POST['upload_ids'] ) ? map_deep( wp_unslash( (array) $_POST['upload_ids'] ), 'sanitize_text_field' ) : array(),
				isset( $_POST[ Tack_Quote_Form::LOCALE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ Tack_Quote_Form::LOCALE_FIELD ] ) ) : null
			);
			if ( is_wp_error( $collected ) ) {
				$data = $collected->get_error_data();
				wp_send_json_error(
					array(
						'code'    => $collected->get_error_code(),
						'message' => $collected->get_error_message(),
						'reload'  => is_array( $data ) && ! empty( $data['reload'] ),
					),
					400
				);
			}
			$email      = sanitize_email( $collected['buyer']['email'] );
			$first_name = sanitize_text_field( $collected['buyer']['firstName'] );
			$last_name  = sanitize_text_field( $collected['buyer']['lastName'] );
			$phone      = sanitize_text_field( $collected['buyer']['phone'] );

			// The company name: the form's buyer_company answer when it has one, else the
			// registration policy's own company-name field shown beneath the form.
			// `company[...]` (the policy's required company details) is kept as posted.
			$role_company = sanitize_text_field( $collected['buyer']['company'] );
			$company_name = '' !== $role_company ? $role_company : $company_name;
			$note         = sanitize_textarea_field( $collected['buyer']['message'] );
			$form_labels  = $collected['labels'];
			$form_answers = array(
				'answers'       => (object) $collected['answers'],
				'formVersionId' => $collected['formVersionId'],
			);
		}

		// The quote list, as JSON. sanitize_textarea_field() is safe to apply to it — the
		// payload is a flat array of integers keyed by product_id/variation_id/quantity, so
		// there is nothing in a well-formed body for it to strip — and a body that it does
		// alter would not have decoded into usable rows anyway.
		$items_json = isset( $_POST['items'] ) ? sanitize_textarea_field( wp_unslash( $_POST['items'] ) ) : '';
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$quantity   = isset( $_POST['quantity'] ) ? max( 1, absint( wp_unslash( $_POST['quantity'] ) ) ) : 1;
		// Which VARIATION the shopper chose. A variable product's button carries the parent
		// id, so without this a quote for "X-Large" was recorded against the parent — wrong
		// SKU and the parent's (cheapest) price. Validated against the parent below, so it
		// cannot be used to quote some unrelated product.
		$variation_id = isset( $_POST['variation_id'] ) ? absint( wp_unslash( $_POST['variation_id'] ) ) : 0;
		// The shopper's values for the variation's "Any …" attributes (1.12.0), a JSON
		// object; validated against the variation and its parent in line_item().
		$attributes = isset( $_POST['attributes'] ) ? self::posted_attributes( json_decode( sanitize_textarea_field( wp_unslash( $_POST['attributes'] ) ), true ) ) : array();

		// Free text from an unauthenticated endpoint needs a ceiling, or a single request can
		// post megabytes that we then forward to TackQuote and it stores. `mb_substr()` is
		// safe to call unconditionally: WordPress polyfills it in wp-includes/compat.php when
		// the mbstring extension is missing.
		$note = mb_substr( $note, 0, self::NOTE_MAX_LENGTH );

		if ( '' === $email || ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'A valid email address is required.', 'tackquote' ) ), 400 );
		}

		if ( $items_json ) {
			$line_items = $this->quote_list_line_items( $items_json );
		} else {
			$line_items = $this->product_line_items( $product_id, $quantity, $variation_id, $attributes );
		}

		if ( empty( $line_items ) ) {
			// Distinguish "you have not chosen options yet" from "there is nothing here".
			// Both produce no line items, but only one is the shopper's to fix, and the
			// generic message left them re-clicking a button that could never succeed.
			$parent          = $product_id ? wc_get_product( $product_id ) : null;
			$needs_variation = ! $items_json
				&& $parent instanceof WC_Product_Variable;
			$needs_children  = ! $items_json
				&& $parent instanceof WC_Product
				&& $parent->is_type( 'grouped' );

			if ( $needs_children ) {
				$message = __( 'Please choose the quantity of each product you want quoted.', 'tackquote' );
			} elseif ( $needs_variation ) {
				$message = __( 'Please choose the product options before requesting a quote.', 'tackquote' );
			} else {
				$message = __( 'No products to quote.', 'tackquote' );
			}
			wp_send_json_error(
				array(
					'message' => $message,
				),
				400
			);
		}

		$payload = array(
			'buyerEmail' => $email,
			'note'       => $note,
			'source'     => 'woocommerce',
			'lineItems'  => $line_items,
		);

		// Buyer identity. Sent only when non-empty so an older storefront cache that still
		// posts email-only does not overwrite a stored name with blanks.
		if ( '' !== $first_name ) {
			$payload['firstName'] = $first_name;
		}
		if ( '' !== $last_name ) {
			$payload['lastName'] = $last_name;
		}
		if ( '' !== $phone ) {
			$payload['phone'] = $phone;
		}
		if ( '' !== $company_name ) {
			$payload['companyName'] = $company_name;
		}
		if ( ! empty( $company ) ) {
			$payload['company'] = $company;
		}

		/*
		 * 1.13.0: the seller's own registration questions (`customFields`). TackQuote
		 * refuses a request that leaves a required one empty, and the plugin never sent
		 * them, so every quote request to such a seller failed with a 400. Only the
		 * questions the seller's policy lists, for this kind of request, are sent.
		 */
		$questions = self::registration_answers(
			isset( $_POST['customFields'] ) && is_array( $_POST['customFields'] ) ? map_deep( wp_unslash( (array) $_POST['customFields'] ), 'sanitize_textarea_field' ) : array(),
			$this->registration_config(),
			'' !== $company_name
		);
		if ( '' !== $questions['missing'] ) {
			wp_send_json_error(
				array(
					/* translators: %s: the seller's question, e.g. "How did you hear about us?". */
					'message' => sprintf( __( 'Please answer: %s', 'tackquote' ), $questions['missing'] ),
				),
				400
			);
		}
		if ( ! empty( $questions['values'] ) ) {
			$payload['customFields'] = $questions['values'];
		}

		if ( null !== $form_answers ) {
			$payload = array_merge( $payload, $form_answers );
		}

		/*
		 * The prices in $line_items are in the store's currency, so the quote has to say
		 * which currency that is. Without this Tack fell back to a hardcoded 'USD' and a
		 * store selling in EUR produced USD quotes with no error anywhere.
		 *
		 * `get_woocommerce_currency()` returns the currently selected currency code (per
		 * WooCommerce's multi-currency developer docs), which is the one the prices above
		 * were rendered in. Guarded with function_exists because this file is also
		 * reachable when WooCommerce is inactive. Sent only when it looks like an ISO 4217
		 * alpha-3 code — otherwise omitted, so Tack applies the tenant's configured
		 * currency instead of receiving junk.
		 */
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$currency = strtoupper( trim( (string) get_woocommerce_currency() ) );

			if ( preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				$payload['currency'] = $currency;
			}
		}

		$client = new Tack_Api_Client();

		// 1.12.0: a chosen variation named the way TackQuote's catalogue sync keys it,
		// to a server that advertises `variation_keys` (no stray row at the bare id).
		$payload['lineItems'] = self::with_variation_keys( $payload['lineItems'], $client->supports( 'variation_keys' ) );

		// 1.13.1: the signed-in shopper's WordPress user id, to a server that lists
		// `requester_identity`. TackQuote treats the request as coming from the buyer
		// only when the seller linked this user to the buyer the typed email names; a
		// guest sends nothing, and an older server never sees the field.
		$payload = self::with_requester_identity( $payload, $client->supports( 'requester_identity' ), get_current_user_id() );

		/*
		 * Target prices (1.10.0, quote page): `lineItems[].targetPrice`, which TackQuote
		 * shows the seller as "Buyer asked for", on a server that
		 * takes the field; inside the request note, one line per product, on an older one.
		 */
		if ( ! empty( $this->target_prices ) ) {
			$payload = $this->with_target_prices( $payload, $client->supports_target_price() );
		}

		/*
		 * Attachments (1.10.0): upload ids the browser got from `tack_quote_upload`,
		 * and a guest's upload token. Checked before any outbound call, and only ever
		 * forwarded to a server that advertises `attachments`.
		 */
		$payload = $this->attach_uploads(
			$payload,
			isset( $_POST['upload_ids'] ) ? map_deep( wp_unslash( $_POST['upload_ids'] ), 'sanitize_text_field' ) : array(),
			isset( $_POST['upload_token'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_token'] ) ) : '',
			new Tack_Attachments( $client )
		);
		if ( is_wp_error( $payload ) ) {
			wp_send_json_error(
				array(
					'code'    => $payload->get_error_code(),
					'message' => $payload->get_error_message(),
				),
				400
			);
		}

		$this->record_rate_limit_hit();

		$result = $client->create_quote_request( $payload );

		if ( is_wp_error( $result ) ) {
			if ( null !== $form_answers && Tack_Quote_Form::refused_as_changed( $result ) ) {
				// The seller changed the form after this page was built: read it again.
				Tack_Quote_Form::forget();
				wp_send_json_error(
					array(
						'code'    => 'tack_form_changed',
						'message' => __( 'This form has just been updated. Please check your answers and send it again.', 'tackquote' ),
						'reload'  => true,
					),
					409
				);
			}
			if ( null !== $form_answers && self::refused_form_fields( $result ) ) {
				// The capability cache said `quote-form`, the server refused the fields: it is
				// an older server now. Next page: the built-in form.
				$client->forget_capabilities();
				Tack_Quote_Form::forget();
			}
			if ( self::refused_attachment_fields( $result ) || self::refused_target_price( $result ) ) {
				// The cache said "attachments" but the server refused the fields: it is
				// an older server now. Ask it again next time instead of failing every request.
				$client->forget_capabilities();
			}
			// The shopper gets a calm message; the reason goes to the shop's administrators.
			self::record_request_failure( $result );
			wp_send_json_error( array( 'message' => self::shopper_error( $result, $form_labels ) ), 502 );
		}

		// TackQuote took this request: an older failure no longer describes the store.
		self::clear_request_failure();
		wp_send_json_success(
			array(
				'quoteId'          => isset( $result['id'] ) ? $result['id'] : null,
				'quoteNumber'      => isset( $result['quoteNumber'] ) ? sanitize_text_field( (string) $result['quoteNumber'] ) : null,
				'portalUrl'        => isset( $result['portalUrl'] ) ? esc_url_raw( $result['portalUrl'] ) : ( isset( $result['quoteUrl'] ) ? esc_url_raw( $result['quoteUrl'] ) : '' ),
				// Forwarded so the storefront can say "awaiting approval" instead of implying
				// the buyer portal is ready to use. Without this the shopper is redirected to a
				// login they cannot pass yet.
				'awaitingApproval' => ! empty( $result['awaitingApproval'] ),
				// How many attached files TackQuote claimed onto the quote (1.10.0).
				'attachmentCount'  => isset( $result['attachmentCount'] ) ? absint( $result['attachmentCount'] ) : 0,
				'company'          => isset( $result['company'] ) && is_array( $result['company'] )
					? array(
						'name'   => isset( $result['company']['name'] ) ? sanitize_text_field( (string) $result['company']['name'] ) : '',
						'status' => isset( $result['company']['status'] ) ? sanitize_text_field( (string) $result['company']['status'] ) : '',
					)
					: null,
			)
		);
	}

	/**
	 * Add the attachment fields to a quote-request payload, or say why not.
	 *
	 * `uploadIds` (and a guest's `uploadToken`) are added only when the browser
	 * sent ids AND attachments are on AND the server advertised them; with no ids
	 * the payload is returned unchanged, so a request without files is byte-for-byte
	 * what it was before 1.10.0.
	 *
	 * @since 1.10.0
	 *
	 * @param array            $payload     The request payload (buyerEmail already set).
	 * @param mixed            $ids         Posted upload ids.
	 * @param string           $token       Posted guest upload token.
	 * @param Tack_Attachments $attachments The attachment service.
	 * @return array|WP_Error
	 */
	public function attach_uploads( array $payload, $ids, $token, $attachments ) {
		$fields = $attachments->quote_request_fields( $ids, $token, isset( $payload['buyerEmail'] ) ? (string) $payload['buyerEmail'] : '' );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		return array_merge( $payload, $fields );
	}

	/**
	 * Did TackQuote refuse the request BECAUSE of the attachment fields (a 400 naming them)?
	 *
	 * @since 1.10.0
	 *
	 * @param WP_Error $error From Tack_Api_Client.
	 * @return bool
	 */
	public static function refused_attachment_fields( $error ) {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) || 400 !== (int) $data['status'] ) {
			return false;
		}
		$message = (string) $error->get_error_message();
		return false !== strpos( $message, 'uploadIds' ) || false !== strpos( $message, 'uploadToken' );
	}

	/** Transient: the last quote request TackQuote refused for a reason the shopper cannot fix. */
	const FAILURE_TRANSIENT = 'tack_quotes_storefront_failure';

	/**
	 * What a shopper is told when TackQuote did not take their quote request.
	 *
	 * TackQuote's text is never shown as it is, except a sentence about one of the
	 * seller's own questions ("Industry is required."). What a 400 or 422 refuses is
	 * said in the store's words: the email, or the names of the fields. Anything else
	 * (raw validator text, an API key, a missing scope, an outage, a proxy's page) is
	 * not the shopper's to fix: they get one calm sentence, and the original is in the
	 * log (record_request_failure()).
	 *
	 * @since 1.12.0
	 *
	 * @param WP_Error $error  From Tack_Api_Client.
	 * @param string[] $labels The seller's names for the questions of the quote form that was sent.
	 * @return string
	 */
	public static function shopper_error( $error, array $labels = array() ) {
		$general = __( 'We could not send your quote request right now. Please try again in a few minutes.', 'tackquote' );
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$own     = is_array( $data ) && ! empty( $data['json'] ) && isset( $data['statusCode'] ) && (int) $data['statusCode'] === $status;
		if ( 429 === $status ) {
			return __( 'Too many quote requests from this connection. Please wait a few minutes and try again.', 'tackquote' );
		}
		$message = trim( wp_strip_all_tags( (string) $error->get_error_message() ) );
		// A field the plugin itself sent and an older server does not know ("property
		// targetPrice should not exist") is never the shopper's to fix.
		if ( ! $own || ! in_array( $status, array( 400, 422 ), true ) || strlen( $message ) > 1000 || false !== strpos( $message, ' should not exist' )
			|| self::refused_form_fields( $error ) || self::refused_attachment_fields( $error ) || self::refused_target_price( $error ) ) {
			return $general;
		}

		$fields = isset( $data['fields'] ) ? (array) $data['fields'] : array();
		if ( ! empty( $fields ) ) {
			if ( in_array( 'buyerEmail', $fields, true ) ) {
				return __( 'A valid email address is required.', 'tackquote' );
			}
			$names = self::field_names( $fields );
			/* translators: %s: the names of the fields, comma-separated. */
			return empty( $names ) ? $general : sprintf( __( 'Please check these details. They may be missing, too long or not valid: %s.', 'tackquote' ), implode( ', ', $names ) );
		}

		if ( 0 === strpos( $message, 'A company name is required to register' ) ) {
			return __( 'This store sells to businesses only. Please enter your company name.', 'tackquote' );
		}
		if ( 0 === strpos( $message, 'Please register with your company email address.' ) ) {
			return __( 'Please use your company email address. Personal and temporary email addresses are not accepted here.', 'tackquote' );
		}
		if ( 0 === strpos( $message, 'An attached file has expired' ) ) {
			return __( 'Your attached files have expired. Please attach them again.', 'tackquote' );
		}
		// The quote form: "<the seller's name for the question> is required", without a period.
		foreach ( $labels as $label ) {
			if ( 0 === strpos( $message, $label . ' ' ) || 0 === strpos( $message, $label . ':' ) ) {
				return $message;
			}
		}
		// The registration questions: the same, with a period.
		$about_a_question = '/ (?:is required|must be (?:accepted|a number|a valid date|an email address|a phone number|255 characters or fewer|one of: [^\r\n]+))\.$/';
		return 1 === preg_match( $about_a_question, $message ) ? $message : $general;
	}

	/**
	 * The storefront's own names of the refused fields, each once.
	 *
	 * @param string[] $fields Paths, such as `company.city`.
	 * @return string[]
	 */
	private static function field_names( array $fields ) {
		$labels = array(
			'firstName'                     => __( 'First name', 'tackquote' ),
			'lastName'                      => __( 'Last name', 'tackquote' ),
			'phone'                         => __( 'Phone', 'tackquote' ),
			'companyName'                   => __( 'Company name', 'tackquote' ),
			'note'                          => __( 'Note', 'tackquote' ),
			'company.phone'                 => __( 'Company phone', 'tackquote' ),
			'company.website'               => __( 'Website', 'tackquote' ),
			'company.taxRegistrationNumber' => __( 'Tax / VAT ID', 'tackquote' ),
			'company.addressLine1'          => __( 'Address', 'tackquote' ),
			'company.addressLine2'          => __( 'Address line 2', 'tackquote' ),
			'company.city'                  => __( 'City', 'tackquote' ),
			'company.state'                 => __( 'State / Province', 'tackquote' ),
			'company.postalCode'            => __( 'Postal code', 'tackquote' ),
			'company.country'               => __( 'Country', 'tackquote' ),
			'company'                       => __( 'Company', 'tackquote' ),
			'customFields'                  => __( 'Details the store asks for', 'tackquote' ),
		);
		$names  = array();
		foreach ( $fields as $path ) {
			$path = (string) $path;
			$top  = explode( '.', $path )[0];
			if ( isset( $labels[ $path ] ) || isset( $labels[ $top ] ) ) {
				$names[] = isset( $labels[ $path ] ) ? $labels[ $path ] : $labels[ $top ];
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Remember, for the administrators, why TackQuote did not take a quote request, and
	 * log it (WooCommerce > Status > Logs, source `tackquote`). Only failures that are
	 * the store's to fix are kept: a 400/422 about the request itself and a 429 are the
	 * shopper's and are not. What TackQuote wrote in a 400/422 is logged, because the
	 * shopper reads other words (shopper_error()).
	 *
	 * @since 1.12.0
	 *
	 * @param WP_Error $error From Tack_Api_Client.
	 */
	public static function record_request_failure( $error ) {
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$code    = is_array( $data ) && isset( $data['code'] ) ? sanitize_key( (string) $data['code'] ) : '';
		$message = trim( wp_strip_all_tags( (string) $error->get_error_message() ) );
		if ( in_array( $status, array( 400, 409, 422, 429 ), true ) ) {
			$logger = in_array( $status, array( 400, 422 ), true ) && function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;
			if ( $logger ) {
				$logger->warning( sprintf( 'quote request refused by TackQuote: HTTP %d %s %s', $status, $code, $message ), array( 'source' => 'tackquote' ) );
			}
			return;
		}
		set_transient(
			self::FAILURE_TRANSIENT,
			array(
				'key'     => substr( hash( 'sha256', (string) get_option( 'tack_quotes_api_key', '' ) ), 0, 16 ),
				'status'  => $status,
				'code'    => $code,
				'message' => function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 200 ) : substr( $message, 0, 200 ),
				'at'      => time(),
			),
			DAY_IN_SECONDS
		);
		if ( function_exists( 'wc_get_logger' ) ) {
			$logger = wc_get_logger();
			if ( $logger ) {
				$logger->error( sprintf( 'quote request refused by TackQuote: HTTP %d %s %s', $status, $code, $message ), array( 'source' => 'tackquote' ) );
			}
		}
	}

	/**
	 * Forget the recorded failure: a quote request or a connection check succeeded.
	 *
	 * @since 1.12.0
	 */
	public static function clear_request_failure() {
		delete_transient( self::FAILURE_TRANSIENT );
	}

	/**
	 * The last recorded failure for the key saved now, or null.
	 *
	 * @since 1.12.0
	 *
	 * @return array{status:int,code:string,message:string,at:int}|null
	 */
	public static function last_request_failure() {
		$failure = get_transient( self::FAILURE_TRANSIENT );
		$key     = (string) get_option( 'tack_quotes_api_key', '' );
		if ( ! is_array( $failure ) || '' === $key || ( $failure['key'] ?? '' ) !== substr( hash( 'sha256', $key ), 0, 16 ) ) {
			return null;
		}
		return $failure;
	}

	/**
	 * Admin notice: shoppers' quote requests are failing for a reason the store must fix.
	 *
	 * @since 1.12.0
	 */
	public static function failure_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$failure = self::last_request_failure();
		if ( null === $failure ) {
			return;
		}
		$reason = 401 === (int) $failure['status']
			? __( 'TackQuote refused this store\'s API key.', 'tackquote' )
			: sprintf(
				/* translators: 1: HTTP status code (0 when TackQuote could not be reached), 2: TackQuote's message. */
				__( 'TackQuote answered HTTP %1$d: %2$s', 'tackquote' ),
				(int) $failure['status'],
				'' !== $failure['message'] ? $failure['message'] : '-'
			);
		printf(
			'<div class="notice notice-error"><p>%1$s %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'A shopper\'s quote request could not be sent to TackQuote.', 'tackquote' ),
			esc_html( $reason ),
			esc_url( Tack_Settings::tab_url( 'connection' ) ),
			esc_html__( 'Check the connection', 'tackquote' )
		);
	}

	/**
	 * Did TackQuote refuse the request BECAUSE of the form fields (a 400 naming
	 * `answers` or `formVersionId`, an older server's `forbidNonWhitelisted`)?
	 *
	 * @since 1.12.0
	 *
	 * @param WP_Error $error From Tack_Api_Client.
	 * @return bool
	 */
	public static function refused_form_fields( $error ) {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) || 400 !== (int) $data['status'] ) {
			return false;
		}
		$message = (string) $error->get_error_message();
		return false !== strpos( $message, 'answers' ) || false !== strpos( $message, 'formVersionId' );
	}

	/**
	 * Did TackQuote refuse the request BECAUSE of `targetPrice` (a 400 naming it)?
	 *
	 * The capability cache said the server takes it (see
	 * `Tack_Api_Client::supports_target_price()`); a refusal means the store now talks
	 * to an older server, so the cache is dropped and the next request folds the target
	 * prices into the note again.
	 *
	 * @since 1.10.0
	 *
	 * @param WP_Error $error From Tack_Api_Client.
	 * @return bool
	 */
	public static function refused_target_price( $error ) {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) || 400 !== (int) $data['status'] ) {
			return false;
		}
		return false !== strpos( (string) $error->get_error_message(), 'targetPrice' );
	}

	/**
	 * The quote-request payload with the shopper's target prices added.
	 *
	 * Per line as `lineItems[].targetPrice` when `$per_line` (the server takes the
	 * field: TackQuote stores it as the line's requested price and shows it as
	 * "Buyer asked for"); the note is then left as
	 * the shopper wrote it. Otherwise folded into the note, because an older server's
	 * `forbidNonWhitelisted` refuses the WHOLE request over one unknown field.
	 *
	 * @since 1.10.0
	 *
	 * @param array $payload  The request payload (`lineItems`, `note`, maybe `currency`).
	 * @param bool  $per_line Whether the server takes `lineItems[].targetPrice`.
	 * @return array
	 */
	public function with_target_prices( array $payload, $per_line ) {
		if ( empty( $this->target_prices ) ) {
			return $payload;
		}
		if ( ! $per_line ) {
			$payload['note'] = $this->note_with_target_prices( isset( $payload['note'] ) ? (string) $payload['note'] : '', isset( $payload['currency'] ) ? $payload['currency'] : '' );
			return $payload;
		}
		foreach ( $this->target_prices as $t ) {
			if ( isset( $t['index'], $payload['lineItems'][ $t['index'] ] ) ) {
				$payload['lineItems'][ $t['index'] ]['targetPrice'] = (float) $t['target'];
			}
		}
		return $payload;
	}

	/**
	 * Narrow a product to the thing actually being quoted, or reject it.
	 *
	 * Shared by both entry points — the single-product button and the quote list — because
	 * they had drifted: the single-product path was fixed to honour the chosen variation
	 * while the quote list still resolved the parent, so the same product quoted correctly
	 * one way and incorrectly the other.
	 *
	 * Returns the variation when one was chosen and it really belongs to this product, the
	 * product itself when it is not variable, or NULL when it is variable and no valid
	 * variation was supplied.
	 *
	 * Rejecting rather than falling back to the parent is deliberate. A variable parent's
	 * SKU is not something the store can fulfil, and its price is the cheapest variation's,
	 * so quoting it is both the wrong item and an underquote. WooCommerce takes the same
	 * position in its own UI: variation-add-to-cart-button.php ships
	 * `<input type="hidden" name="variation_id" value="0">` and core's frontend JS holds the
	 * add-to-cart button in `disabled wc-variation-selection-needed` until a purchasable
	 * variation is found.
	 *
	 * The variation id is caller-supplied, so it is only honoured after confirming its
	 * parent — otherwise any product's id could be passed as a "variation" of another and
	 * have its price quoted under that product's name.
	 *
	 * @param WC_Product $product      The product (a parent, for a variable product).
	 * @param int        $variation_id Caller-supplied variation id, or 0.
	 * @return WC_Product|null
	 */
	private function resolve_purchasable( $product, $variation_id ) {
		/*
		 * A grouped product is never a quote line (1.12.0): it is quoted as its children,
		 * one line each, as WooCommerce adds them to the cart. Before, "Request a Quote"
		 * on a grouped page quoted the group itself at its cheapest child's price.
		 */
		if ( $product->is_type( 'grouped' ) ) {
			return null;
		}
		// A variation posted as the product (a cart line read by an older page): checked
		// against its own parent, like any other variation.
		if ( ! $variation_id && $product instanceof WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent instanceof WC_Product && self::is_quotable( $product, $parent ) ? $product : null;
		}
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation instanceof WC_Product_Variation
				&& (int) $variation->get_parent_id() === (int) $product->get_id() ) {
				// get_name() on a variation already carries the attribute summary
				// ("Cut-Resistant Gloves - X-Large"), which is what a salesperson needs on
				// the quote line.
				return self::is_quotable( $variation, $product ) ? $variation : null;
			}
		}

		if ( $product instanceof WC_Product_Variable ) {
			return null;
		}

		return self::is_quotable( $product ) ? $product : null;
	}

	/**
	 * May the current visitor quote this product?
	 *
	 * The ids come from the browser, and `wc_get_product()` loads a product whatever its
	 * status. Before 1.10.0 a guest could therefore quote a draft, pending, private,
	 * password-protected or trashed product, or one in a category hidden from their
	 * buyer group. Its name, SKU and price went to TackQuote and came back on the
	 * quote, and the re-pricing call answered its price.
	 *
	 * Quotable means the product (and, for a variation, its parent too) is published and
	 * not password-protected, unless the visitor can edit it. It must also stay visible
	 * through `woocommerce_product_is_visible`, the filter WooCommerce's own
	 * `WC_Product::is_visible()` ends with. Tack_Catalog_Visibility hides group-restricted
	 * categories there, so one rule serves both. The filter starts from true, so
	 * WooCommerce's own catalogue visibility and stock settings do not apply: a product
	 * hidden from the shop grid, or out of stock, can still be asked about.
	 *
	 * @since 1.10.0
	 *
	 * @param WC_Product      $product The product to quote (a variation, or a simple product).
	 * @param WC_Product|null $parent_product The variation's parent, when $product is a variation.
	 * @return bool
	 */
	public static function is_quotable( $product, $parent_product = null ) {
		$chain = array( $product );
		if ( is_object( $parent_product ) ) {
			$chain[] = $parent_product;
		}
		foreach ( $chain as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_id' ) ) {
				return false;
			}
			$id = (int) $item->get_id();
			if ( current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$status   = method_exists( $item, 'get_status' ) ? (string) $item->get_status() : '';
			$password = method_exists( $item, 'get_post_password' ) ? (string) $item->get_post_password() : '';
			if ( 'publish' !== $status || '' !== $password ) {
				return false;
			}
		}
		$visible_id = is_object( $parent_product ) ? (int) $parent_product->get_id() : (int) $product->get_id();
		/**
		 * Filters whether a product is visible: WooCommerce's own filter, which
		 * WC_Product::is_visible() ends with. Applied here so a product hidden there
		 * (for example by Tack_Catalog_Visibility) cannot be quoted.
		 *
		 * @since 1.10.0
		 *
		 * @param bool $visible    Visible so far (true: WooCommerce's own catalogue rules do not apply).
		 * @param int  $product_id Product id (the parent, for a variation).
		 */
		return (bool) apply_filters( 'woocommerce_product_is_visible', true, $visible_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied on purpose so the plugin honours every visibility rule hooked there.
	}

	/**
	 * Build a single-product line item.
	 *
	 * When the shopper picked a variation, THAT is what gets quoted: a variation carries
	 * its own SKU and its own price, and the button on a variable product page can only
	 * carry the parent id. Quoting the parent recorded the wrong SKU at the parent's
	 * price, which for a variable product is the cheapest variation's: the wrong item,
	 * and for a dearer variation an underpriced one.
	 *
	 * The variation id is caller-supplied, so it is only honoured after confirming it is
	 * really a variation OF THIS PRODUCT. Otherwise anyone could post any product's id as
	 * a "variation" and have its price quoted under another product's page.
	 *
	 * @param int   $product_id   Product ID (the parent, for a variable product).
	 * @param int   $quantity     Quantity.
	 * @param int   $variation_id Selected variation ID, or 0.
	 * @param array $attributes   The shopper's values for the variation's "Any …" attributes.
	 * @return array
	 */
	private function product_line_items( $product_id, $quantity, $variation_id = 0, $attributes = array() ) {
		$product = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof WC_Product ) {
			return array();
		}

		$product = $this->resolve_purchasable( $product, $variation_id );
		if ( ! $product ) {
			return array();
		}

		return array( self::line_item( $product, $quantity, $attributes ) );
	}

	/**
	 * One quote line for a resolved product (1.12.0: shared by "Request a Quote" and the
	 * quote list, which each built their own).
	 *
	 * - The name is the one formatter's (`Tack_Block_Product::quote_line_name()`): a
	 *   variation reads "Parent - Large, Blue" with the shopper's "Any …" choices kept,
	 *   where `get_name()` drops the attributes of a variation with three or more and
	 *   never knew an "Any" choice.
	 * - The unit price excludes tax and is the product's own `get_price()`, so a sale
	 *   price, or a signed-in buyer's wholesale price, is the one quoted.
	 * - A product sold individually is one per order in WooCommerce
	 *   (`WC_Cart::add_to_cart()`), so it is quoted as one.
	 *
	 * @since 1.12.0
	 *
	 * @param WC_Product $product    The product quoted (a variation, simple, external …).
	 * @param int        $quantity   Quantity asked for (at least 1).
	 * @param mixed      $attributes Posted `attribute_* => value` pairs for "Any …" attributes.
	 * @return array{sku:string,name:string,quantity:int,unitPrice:float,externalProductId:string}
	 */
	public static function line_item( $product, $quantity, $attributes = array() ) {
		$parent = null;
		$chosen = array();
		if ( $product instanceof WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$parent = $parent instanceof WC_Product ? $parent : null;
			$chosen = Tack_Block_Product::chosen_any_attributes( $product, $parent, $attributes );
		}
		$quantity = max( 1, (int) $quantity );
		if ( method_exists( $product, 'is_sold_individually' ) && $product->is_sold_individually() ) {
			$quantity = 1;
		}
		return array(
			'sku'               => (string) $product->get_sku(),
			'name'              => Tack_Block_Product::quote_line_name( $product, $parent, $chosen ),
			'quantity'          => $quantity,
			'unitPrice'         => (float) wc_get_price_excluding_tax( $product ),
			'externalProductId' => (string) $product->get_id(),
		);
	}

	/**
	 * Name each variation line `{parent id}_{variation id}`, the key TackQuote's
	 * catalogue sync gives a variation's row, when the server takes it
	 * (`variation_keys`, 1.12.0). A store connected without catalogue sync then has its
	 * quoted variation recorded under the same key the first sync will use, instead of a
	 * second row at the bare variation id. Every other line, and every line to an older
	 * server, is sent unchanged.
	 *
	 * @since 1.12.0
	 *
	 * @param array $lines     Quote line items.
	 * @param bool  $supported The server lists `variation_keys`.
	 * @return array
	 */
	public static function with_variation_keys( array $lines, $supported ) {
		if ( ! $supported ) {
			return $lines;
		}
		foreach ( $lines as $i => $line ) {
			$id = isset( $line['externalProductId'] ) ? absint( $line['externalProductId'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$product = wc_get_product( $id );
			if ( $product instanceof WC_Product_Variation && $product->get_parent_id() > 0 ) {
				$lines[ $i ]['externalProductId'] = $product->get_parent_id() . '_' . $product->get_id();
			}
		}
		return $lines;
	}

	/**
	 * Add `buyerExternalId`, the signed-in shopper's WordPress user id, to a quote
	 * request for a server that lists `requester_identity` (1.13.1). TackQuote
	 * compares it with the WordPress user the seller linked to the buyer the email
	 * names, and only then treats the request as the buyer's own rather than as
	 * "Requester not verified". A guest (user id 0), or an older server whose
	 * whitelist would refuse an unknown field, gets the request unchanged.
	 *
	 * @since 1.13.1
	 *
	 * @param array      $payload   The quote request body.
	 * @param bool       $supported The server lists `requester_identity`.
	 * @param int|string $user_id   `get_current_user_id()`.
	 * @return array
	 */
	public static function with_requester_identity( array $payload, $supported, $user_id ) {
		$id = is_numeric( $user_id ) ? (int) $user_id : 0;
		if ( ! $supported || $id <= 0 ) {
			return $payload;
		}
		$payload['buyerExternalId'] = (string) $id;
		return $payload;
	}

	/**
	 * Build line items from the browser-submitted quote list. Only
	 * `product_id` + `quantity` (and, since 1.10.0, an optional `target_price`)
	 * are trusted from the client — name/SKU/price are always re-derived from the
	 * live product record here, the same way `product_line_items()` already does,
	 * so a tampered client payload can't misstate what's actually being quoted.
	 *
	 * @param string $items_json JSON-encoded array of {product_id, quantity, variation_id, target_price}.
	 * @return array
	 */
	private function quote_list_line_items( $items_json ) {
		$this->target_prices = array();

		$items = array();
		foreach ( $this->decode_rows( $items_json ) as $row ) {
			$product = wc_get_product( $row['product_id'] );
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			// Same rule as the single-product path: quote the chosen variation, and skip a
			// variable product whose variation is missing or does not belong to it rather
			// than silently quoting the parent.
			$product = $this->resolve_purchasable( $product, $row['variation_id'] );
			if ( ! $product ) {
				continue;
			}
			$line    = self::line_item( $product, $row['quantity'], $row['attributes'] );
			$items[] = $line;
			if ( null !== $row['target_price'] ) {
				$this->target_prices[] = array(
					'index'    => count( $items ) - 1,
					'name'     => $line['name'],
					'sku'      => $line['sku'],
					'quantity' => $line['quantity'],
					'target'   => (float) $row['target_price'],
				);
			}
		}
		return $items;
	}

	/**
	 * Decode and bound the browser-submitted rows. Shared by the quote-list
	 * submission and the re-pricing call so the two accept exactly the same shape.
	 *
	 * Bounded before decoding, because json_decode() on an unbounded string from an
	 * unauthenticated endpoint is the cheap half of the attack; the expensive half is
	 * the wc_get_product() call the callers do per row.
	 *
	 * @since 1.10.0
	 *
	 * @param string $items_json Raw JSON.
	 * @return array<int, array{product_id:int,quantity:int,variation_id:int,target_price:float|null,attributes:array<string,string>}>
	 */
	private function decode_rows( $items_json ) {
		if ( strlen( (string) $items_json ) > self::ITEMS_MAX_BYTES ) {
			return array();
		}
		$decoded = json_decode( (string) $items_json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$rows = array();
		foreach ( $decoded as $row ) {
			if ( count( $rows ) >= self::ITEMS_MAX ) {
				break;
			}
			if ( ! is_array( $row ) || empty( $row['product_id'] ) ) {
				continue;
			}
			$target = null;
			// At most tack's MAX_PLUGIN_AMOUNT (1e12): a larger value would make the server
			// refuse the whole request once it travels as `targetPrice`.
			if ( isset( $row['target_price'] ) && is_numeric( $row['target_price'] ) && (float) $row['target_price'] >= 0 && (float) $row['target_price'] <= 1e12 ) {
				$target = round( (float) $row['target_price'], 4 );
			}
			$rows[] = array(
				'product_id'   => absint( $row['product_id'] ),
				'quantity'     => isset( $row['quantity'] ) ? max( 1, absint( $row['quantity'] ) ) : 1,
				'variation_id' => isset( $row['variation_id'] ) ? absint( $row['variation_id'] ) : 0,
				'target_price' => $target,
				'attributes'   => self::posted_attributes( $row['attributes'] ?? array() ),
			);
		}
		return $rows;
	}

	/**
	 * One decoded quote-list row as the quote request would see it: the product quoted,
	 * or, when the request would quote no line for it, the row as the re-price answer's
	 * `dropped` names it, with the reason:
	 *
	 * - `gone`: the product (or the chosen variation, or a variation's parent) no longer
	 *   exists;
	 * - `grouped`: a grouped product, which is quoted as its children, never itself (a
	 *   row saved before 1.12.0);
	 * - `no_variation`: a variable product with no variation chosen;
	 * - `hidden`: it exists but this visitor may not quote it right now (a draft,
	 *   pending, private or password-protected product, or one hidden from the buyer's
	 *   group). It may come back, so the list keeps it; the request still leaves it out.
	 *
	 * @since 1.12.0
	 *
	 * @param array $row A row from decode_rows().
	 * @return array{0:WC_Product|null,1:array{product_id:int,variation_id:int,reason:string}|null}
	 */
	private function resolve_row( array $row ) {
		$product = wc_get_product( $row['product_id'] );
		$quoted  = $product instanceof WC_Product ? $this->resolve_purchasable( $product, $row['variation_id'] ) : null;
		if ( $quoted ) {
			return array( $quoted, null );
		}
		return array(
			null,
			array(
				'product_id'   => (int) $row['product_id'],
				'variation_id' => (int) $row['variation_id'],
				'reason'       => self::dropped_reason( $product, (int) $row['variation_id'] ),
			),
		);
	}

	/**
	 * Why a row resolve_purchasable() refused will quote no line: see resolve_row().
	 *
	 * @since 1.12.0
	 *
	 * @param WC_Product|false|null $product      The row's product, as wc_get_product() found it.
	 * @param int                   $variation_id The row's variation id, or 0.
	 * @return string `gone`, `grouped`, `no_variation` or `hidden`.
	 */
	private static function dropped_reason( $product, $variation_id ) {
		if ( ! $product instanceof WC_Product ) {
			return 'gone';
		}
		if ( $product->is_type( 'grouped' ) ) {
			return 'grouped';
		}
		if ( $product->is_type( 'variable' ) ) {
			if ( ! $variation_id ) {
				return 'no_variation';
			}
			$variation = wc_get_product( $variation_id );
			return $variation instanceof WC_Product_Variation && (int) $variation->get_parent_id() === (int) $product->get_id() ? 'hidden' : 'gone';
		}
		if ( $product instanceof WC_Product_Variation && ! wc_get_product( $product->get_parent_id() ) instanceof WC_Product ) {
			return 'gone';
		}
		return 'hidden';
	}

	/**
	 * The `attribute_* => value` pairs a quote row or request carries for a variation's
	 * "Any …" attributes (1.12.0), bounded and reduced to strings. Which of them count is
	 * decided against the variation and its parent (`chosen_any_attributes()`).
	 *
	 * @since 1.12.0
	 *
	 * @param mixed $raw Decoded JSON object.
	 * @return array<string, string>
	 */
	public static function posted_attributes( $raw ) {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $key => $value ) {
			if ( count( $out ) >= 20 ) {
				break;
			}
			$key = sanitize_title( (string) $key );
			if ( 0 !== strpos( $key, 'attribute_' ) || ! is_scalar( $value ) ) {
				continue;
			}
			$out[ $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 200 );
		}
		return $out;
	}

	/**
	 * The request note with the shopper's target prices appended, one line per
	 * product, bounded so the whole note stays under the API's 10,000-character limit.
	 *
	 * @since 1.10.0
	 *
	 * @param string $note     The shopper's note (already capped at NOTE_MAX_LENGTH).
	 * @param string $currency ISO 4217 code, or ''.
	 * @return string
	 */
	public function note_with_target_prices( $note, $currency ) {
		if ( empty( $this->target_prices ) ) {
			return $note;
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$lines    = array( __( 'Target prices:', 'tackquote' ) );
		foreach ( $this->target_prices as $t ) {
			$lines[] = sprintf(
				/* translators: 1: product name, 2: SKU, 3: quantity, 4: target unit price, 5: currency code. */
				__( '- %1$s (%2$s) x%3$d: %4$s %5$s', 'tackquote' ),
				$t['name'],
				'' === $t['sku'] ? '-' : $t['sku'],
				$t['quantity'],
				number_format( $t['target'], $decimals, '.', '' ),
				$currency
			);
		}
		$appendix = implode( "\n", $lines );
		$out      = '' === trim( $note ) ? $appendix : $note . "\n\n" . $appendix;
		// 2000 (note) + 100 lines of ~70 characters stays well inside the API's 10,000; the
		// cap below is a guard for a hostile payload, never a path a real shopper reaches.
		return mb_substr( $out, 0, 9000 );
	}

	/**
	 * Price a batch the way the cart is priced: TackQuote's answer now, never the
	 * display cache (Tack_Storefront_Cache). The drawer is re-priced because the
	 * buyer changed a quantity, so it must show what the cart will charge.
	 *
	 * The `tackquote_storefront_cache_bypass` filter is added for this one call only
	 * and removed again, also when the call throws.
	 *
	 * @since 1.14.0
	 *
	 * @param Tack_Wholesale_Pricing $pricing Pricing reader.
	 * @param array                  $asks    Array of array{sku:string,quantity:int}.
	 * @return array<string, float|null> Keyed `sku|quantity`.
	 */
	public static function resolve_fresh( Tack_Wholesale_Pricing $pricing, array $asks ) {
		$bypass = array( __CLASS__, 'bypass_storefront_cache' );
		add_filter( 'tackquote_storefront_cache_bypass', $bypass );
		try {
			return $pricing->resolve( $asks );
		} finally {
			remove_filter( 'tackquote_storefront_cache_bypass', $bypass );
		}
	}

	/**
	 * `tackquote_storefront_cache_bypass` callback for resolve_fresh(). A method of its
	 * own, so removing it never removes another plugin's `__return_true`.
	 *
	 * @since 1.14.0
	 * @return bool
	 */
	public static function bypass_storefront_cache() {
		return true;
	}

	/**
	 * AJAX: re-price the quote list for a signed-in buyer at the line quantities.
	 *
	 * One batched `POST /storefront-pricing/resolve` through `Tack_Wholesale_Pricing`
	 * — the same read that prices the cart, and asked fresh like it (resolve_fresh()
	 * skips the 1.14.0 display cache), so the drawer and the cart cannot disagree.
	 * Signed-in only (no `nopriv` route), and a no-op when the merchant
	 * has not switched TackQuote prices on. A line TackQuote does not price answers
	 * `null`, which the script shows as the store price it already had.
	 *
	 * @since 1.10.0
	 */
	public function handle_reprice() {
		if ( ! check_ajax_referer( 'tack_request_quote', 'nonce', false ) ) {
			wp_send_json_error(
				array(
					'code'    => 'tack_nonce_expired',
					'message' => __( 'This page has been open too long, or was served from a cache. Reload it and try again.', 'tackquote' ),
				),
				403
			);
		}
		if ( ! $this->reprice_enabled() ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$items_json = isset( $_POST['items'] ) ? sanitize_textarea_field( wp_unslash( $_POST['items'] ) ) : '';
		$asks       = array();
		$resolved   = array();

		/*
		 * Rows the quote request would quote no line for (1.12.0 follow-up), each with its
		 * reason (resolve_row()). The list drops the ones that cannot come back (`gone`,
		 * `grouped`, `no_variation`) and keeps a `hidden` one, which may be quotable again
		 * (a product being edited, or hidden from the buyer's group for now).
		 */
		$dropped = array();
		foreach ( $this->decode_rows( $items_json ) as $row ) {
			list( $product, $gone ) = $this->resolve_row( $row );
			if ( null !== $gone ) {
				$dropped[] = $gone;
				continue;
			}
			$sku = (string) $product->get_sku();
			if ( '' === $sku ) {
				continue;
			}
			$asks[]     = array(
				'sku'      => $sku,
				'quantity' => $row['quantity'],
			);
			$resolved[] = array(
				'product_id'   => $row['product_id'],
				'variation_id' => $row['variation_id'],
				'quantity'     => $row['quantity'],
				'sku'          => $sku,
				'product'      => $product,
			);
		}
		if ( empty( $asks ) ) {
			wp_send_json_success(
				array(
					'items'   => array(),
					'dropped' => $dropped,
				)
			);
		}

		$prices = self::resolve_fresh( new Tack_Wholesale_Pricing(), $asks );

		$out = array();
		foreach ( $resolved as $line ) {
			$key   = $line['sku'] . '|' . (int) $line['quantity'];
			$unit  = array_key_exists( $key, $prices ) ? $prices[ $key ] : null;
			$out[] = array(
				'product_id'   => $line['product_id'],
				'variation_id' => $line['variation_id'],
				'quantity'     => $line['quantity'],
				'unitPrice'    => $unit,
				'formatted'    => null === $unit || ! function_exists( 'wc_price' )
					? ''
					: html_entity_decode( wp_strip_all_tags( wc_price( Tack_Tax_Basis::display_price( $unit, $line['product'] ) ) ), ENT_QUOTES, 'UTF-8' ),
			);
		}

		wp_send_json_success(
			array(
				'items'   => $out,
				'dropped' => $dropped,
			)
		);
	}
}
