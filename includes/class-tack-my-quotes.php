<?php
/**
 * My Account "Quotes" tab: the signed-in customer's own TackQuote quotes (1.19.0).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHERE THE LIST COMES FROM
 * ─────────────────────────────────────────────────────────────────────────────
 * `GET /storefront/v1/my-quotes` (API key scope `storefront:read`), server to server
 * with the store's secret key. TackQuote answers `{status: listed, quotes,
 * nextCursor}`, `{status: anonymous}` or `{status: unlinked}`. Each quote carries
 * its number, a buyer-facing state, the total (already formatted for the
 * shopper's locale), the dates and the link to open it in the buyer portal.
 * Rows are keyset-paged: 20 a page, and `nextCursor` opens the next (older) page.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHO IS ASKING
 * ─────────────────────────────────────────────────────────────────────────────
 * The same asserted identity every storefront read uses
 * (Tack_Api_Client::buyer_query()): the signed-in account's own email and its
 * WordPress user id, never a value from the request. TackQuote lists quotes only
 * for a buyer LINKED to that WordPress user (approved wholesale application, or
 * the seller linked them); an email match alone lists nothing (`unlinked`), so
 * typing someone's address can never show their quotes.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * FAILING CLOSED, AND CACHING NOTHING
 * ─────────────────────────────────────────────────────────────────────────────
 * Any failure (TackQuote down, a key without `storefront:read`, an answer in a shape
 * this plugin does not know) shows one friendly sentence and no error detail.
 * Nothing is cached: no transient, no object cache, no Tack_Storefront_Cache. The
 * answer belongs to one customer, and WooCommerce already sends no-cache headers
 * for the My Account page (WC_Cache_Helper::prevent_caching()).
 *
 * The page is a read: the only input is the `tq_cursor` query argument, an opaque
 * TackQuote cursor that is validated by shape here and again by TackQuote, and
 * that can only move through the signed-in customer's own list. No nonce is
 * needed because nothing changes state.
 *
 * @package TackQuotes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

/**
 * The "Quotes" tab on My Account.
 */
class Tack_My_Quotes {

	/** Option: show the "Quotes" tab on My Account. Ships off. */
	const OPTION_ENABLED = 'tack_quotes_enable_my_quotes_tab';

	/** My Account endpoint slug. */
	const ENDPOINT = 'my-quotes';

	/** Query argument carrying TackQuote's opaque page cursor. */
	const CURSOR_ARG = 'tq_cursor';

	/** Rows per page (TackQuote's default; it allows 1-50). */
	const PAGE_SIZE = 20;

	/**
	 * API client.
	 *
	 * @var Tack_Api_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Tack_Api_Client|null $client Injected in tests; built here otherwise.
	 */
	public function __construct( $client = null ) {
		$this->client = $client instanceof Tack_Api_Client ? $client : new Tack_Api_Client();
	}

	/**
	 * Is the tab switched on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === get_option( self::OPTION_ENABLED, 'no' );
	}

	/**
	 * Register hooks.
	 *
	 * The endpoint is registered whatever the switch says, so its rewrite rule exists
	 * before a merchant turns the tab on; the switch decides the menu item and the
	 * content. Rewrite rules are flushed on activation and once per plugin version
	 * (Tack_Storefront_Forms::maybe_flush_rewrite_rules()), never per request.
	 */
	public function init() {
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'add_query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'account_menu_items' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'endpoint' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( $this, 'title' ) );
	}

	/**
	 * Add the endpoint to WooCommerce's query-var list (WC_Query::add_endpoints() turns
	 * every entry into a rewrite endpoint on `init`).
	 *
	 * @param array $vars WooCommerce query vars (key => endpoint slug).
	 * @return array
	 */
	public static function add_query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * Register the endpoint directly, for activation (WooCommerce's init already ran).
	 */
	public static function register_endpoints() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	/**
	 * Insert "Quotes" after "Orders" (or before "Log out" when there is no Orders item).
	 *
	 * @param array $items Menu items (endpoint => label).
	 * @return array
	 */
	public function account_menu_items( $items ) {
		if ( ! self::enabled() || ! is_array( $items ) ) {
			return $items;
		}
		$label = __( 'Quotes', 'tackquote' );
		$out   = array();
		$added = false;
		foreach ( $items as $key => $value ) {
			if ( ! $added && 'customer-logout' === $key ) {
				$out[ self::ENDPOINT ] = $label;
				$added                 = true;
			}
			$out[ $key ] = $value;
			if ( ! $added && 'orders' === $key ) {
				$out[ self::ENDPOINT ] = $label;
				$added                 = true;
			}
		}
		if ( ! $added ) {
			$out[ self::ENDPOINT ] = $label;
		}
		return $out;
	}

	/**
	 * Page title for the endpoint.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Quotes', 'tackquote' );
	}

	/**
	 * My Account tab content.
	 */
	public function endpoint() {
		if ( ! self::enabled() ) {
			return;
		}
		// Escaped as it is built (render()); the allowlist is a second guard.
		echo wp_kses( $this->render( self::cursor_from_request() ), self::allowed_html() );
	}

	/**
	 * The cursor from the query string, or '' for the first page.
	 *
	 * TackQuote's cursor is base64url text, at most 200 characters. Anything else is
	 * dropped here (and would be read as "first page" by TackQuote anyway).
	 *
	 * @return string
	 */
	public static function cursor_from_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only page cursor; nothing changes state (see the file header).
		$raw = isset( $_GET[ self::CURSOR_ARG ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::CURSOR_ARG ] ) ) : '';
		return self::clean_cursor( $raw );
	}

	/**
	 * Keep a cursor only when it has TackQuote's shape.
	 *
	 * @param mixed $raw Raw cursor.
	 * @return string
	 */
	public static function clean_cursor( $raw ) {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		return ( '' !== $raw && strlen( $raw ) <= 200 && 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $raw ) ) ? $raw : '';
	}

	/**
	 * The tab's HTML for the signed-in customer.
	 *
	 * @param string $cursor Page cursor, '' for the first page.
	 * @return string
	 */
	public function render( $cursor = '' ) {
		$out = '<div class="tackquote-my-quotes">';
		if ( ! is_user_logged_in() ) {
			// WooCommerce shows the login form on My Account; this is defence in depth.
			return $out . $this->notice( __( 'Quotes are unavailable right now.', 'tackquote' ) ) . '</div>';
		}
		$user  = wp_get_current_user();
		$email = ( $user && isset( $user->user_email ) ) ? (string) $user->user_email : '';
		if ( '' === $email ) {
			return $out . $this->notice( __( 'Quotes are unavailable right now.', 'tackquote' ) ) . '</div>';
		}

		$result = $this->client->get_my_quotes( $email, self::clean_cursor( $cursor ), self::PAGE_SIZE, self::locale() );
		$status = ( is_array( $result ) && isset( $result['status'] ) ) ? (string) $result['status'] : '';

		if ( 'unlinked' === $status ) {
			return $out . $this->notice( __( 'Your quotes will appear here once your account is linked to our quoting system. Contact us if you expected to see quotes.', 'tackquote' ) ) . '</div>';
		}
		if ( 'listed' !== $status || ! isset( $result['quotes'] ) || ! is_array( $result['quotes'] ) ) {
			// WP_Error (down, 403 scope missing, 404), `anonymous`, or an unknown shape.
			return $out . $this->notice( __( 'Quotes are unavailable right now.', 'tackquote' ) ) . '</div>';
		}

		$rows = array();
		foreach ( $result['quotes'] as $quote ) {
			$row = $this->row( $quote );
			if ( '' !== $row ) {
				$rows[] = $row;
			}
		}
		$next = isset( $result['nextCursor'] ) ? self::clean_cursor( $result['nextCursor'] ) : '';

		if ( empty( $rows ) ) {
			$out .= $this->notice( __( 'You have no quotes yet.', 'tackquote' ) );
			$out .= $this->pager( $cursor, '' );
			return $out . '</div>';
		}

		$out .= '<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders tackquote-my-quotes__table">';
		$out .= '<thead><tr>';
		foreach ( self::columns() as $key => $label ) {
			$out .= '<th scope="col" class="tackquote-my-quotes__col-' . esc_attr( $key ) . '"><span class="nobr">' . esc_html( $label ) . '</span></th>';
		}
		$out .= '</tr></thead><tbody>' . implode( '', $rows ) . '</tbody></table>';
		$out .= $this->pager( $cursor, $next );
		return $out . '</div>';
	}

	/**
	 * Column keys and their translated headings.
	 *
	 * @return array<string,string>
	 */
	private static function columns() {
		return array(
			'number'  => __( 'Quote', 'tackquote' ),
			'date'    => __( 'Date', 'tackquote' ),
			'status'  => __( 'Status', 'tackquote' ),
			'total'   => __( 'Total', 'tackquote' ),
			'expires' => __( 'Valid until', 'tackquote' ),
			'actions' => '',
		);
	}

	/**
	 * One table row, or '' for an entry without a number.
	 *
	 * @param mixed $quote One entry of `quotes`.
	 * @return string
	 */
	private function row( $quote ) {
		if ( ! is_array( $quote ) || empty( $quote['number'] ) || ! is_string( $quote['number'] ) ) {
			return '';
		}
		$cols  = self::columns();
		$cells = array(
			'number'  => esc_html( $quote['number'] ),
			'date'    => esc_html( self::format_instant( isset( $quote['createdAt'] ) ? $quote['createdAt'] : null ) ),
			'status'  => esc_html( self::state_label( isset( $quote['state'] ) ? $quote['state'] : '' ) ),
			'total'   => esc_html( self::total( $quote ) ),
			'expires' => esc_html( self::format_date( isset( $quote['expiresAt'] ) ? $quote['expiresAt'] : null ) ),
			'actions' => $this->action( isset( $quote['link'] ) ? $quote['link'] : null ),
		);
		$html  = '<tr class="woocommerce-orders-table__row tackquote-my-quotes__row">';
		foreach ( $cells as $key => $cell ) {
			$tag   = 'number' === $key ? 'th scope="row"' : 'td';
			$close = 'number' === $key ? 'th' : 'td';
			$html .= '<' . $tag . ' class="tackquote-my-quotes__cell-' . esc_attr( $key ) . '" data-title="' . esc_attr( $cols[ $key ] ) . '">' . $cell . '</' . $close . '>';
		}
		return $html . '</tr>';
	}

	/**
	 * The "View quote" / "Sign in to view" button, or '' when the link is unusable.
	 *
	 * Only an https link is shown: TackQuote's buyer portal is always https, so any
	 * other scheme is an answer this plugin does not trust.
	 *
	 * @param mixed $link `{kind, url}`.
	 * @return string
	 */
	private function action( $link ) {
		if ( ! is_array( $link ) || empty( $link['url'] ) || ! is_string( $link['url'] ) ) {
			return '';
		}
		$url = $link['url'];
		if ( 0 !== strpos( strtolower( $url ), 'https://' ) ) {
			return '';
		}
		$label = ( isset( $link['kind'] ) && 'sign_in' === $link['kind'] )
			? __( 'Sign in to view', 'tackquote' )
			: __( 'View quote', 'tackquote' );
		return '<a class="woocommerce-button button view" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Newer/older page links. Keyset paging only moves forward, so "back" is the first page.
	 *
	 * @param string $cursor Current cursor ('' on the first page).
	 * @param string $next   Next cursor ('' on the last page).
	 * @return string
	 */
	private function pager( $cursor, $next ) {
		if ( '' === self::clean_cursor( $cursor ) && '' === $next ) {
			return '';
		}
		$base = wc_get_account_endpoint_url( self::ENDPOINT );
		$html = '<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination tackquote-my-quotes__pager">';
		if ( '' !== self::clean_cursor( $cursor ) ) {
			$html .= '<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button" href="' . esc_url( $base ) . '">' . esc_html__( 'Newest quotes', 'tackquote' ) . '</a>';
		}
		if ( '' !== $next ) {
			$html .= '<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button" href="' . esc_url( add_query_arg( self::CURSOR_ARG, rawurlencode( $next ), $base ) ) . '">' . esc_html__( 'Older quotes', 'tackquote' ) . '</a>';
		}
		return $html . '</div>';
	}

	/**
	 * A WooCommerce info notice.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	private function notice( $text ) {
		return '<div class="woocommerce-info tackquote-my-quotes__notice" role="status">' . esc_html( $text ) . '</div>';
	}

	/**
	 * The buyer-facing label of a TackQuote state. An unknown state shows no label
	 * rather than a raw machine value.
	 *
	 * @param mixed $state `awaiting_response`, `in_discussion`, ...
	 * @return string
	 */
	public static function state_label( $state ) {
		switch ( $state ) {
			case 'awaiting_response':
				return __( 'Awaiting your response', 'tackquote' );
			case 'in_discussion':
				return __( 'In discussion', 'tackquote' );
			case 'accepted':
				return __( 'Accepted', 'tackquote' );
			case 'ordered':
				return __( 'Ordered', 'tackquote' );
			case 'declined':
				return __( 'Declined', 'tackquote' );
			case 'expired':
				return __( 'Expired', 'tackquote' );
			case 'withdrawn':
				return __( 'Withdrawn', 'tackquote' );
			default:
				return '';
		}
	}

	/**
	 * The total as TackQuote formatted it, else "<total> <currency>".
	 *
	 * @param array $quote One quote.
	 * @return string
	 */
	private static function total( array $quote ) {
		if ( ! empty( $quote['totalFormatted'] ) && is_string( $quote['totalFormatted'] ) ) {
			return $quote['totalFormatted'];
		}
		$total    = ( isset( $quote['total'] ) && is_string( $quote['total'] ) ) ? $quote['total'] : '';
		$currency = ( isset( $quote['currency'] ) && is_string( $quote['currency'] ) ) ? $quote['currency'] : '';
		return trim( $total . ' ' . $currency );
	}

	/**
	 * An ISO-8601 instant in the site's date format and time zone, or '' when absent.
	 *
	 * @param mixed $iso ISO-8601 instant.
	 * @return string
	 */
	public static function format_instant( $iso ) {
		$ts = is_string( $iso ) && '' !== $iso ? strtotime( $iso ) : false;
		return false === $ts ? '' : (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $ts );
	}

	/**
	 * A calendar date (`YYYY-MM-DD`, no time zone) in the site's date format.
	 * Formatted in UTC so the day never shifts.
	 *
	 * @param mixed $date Date.
	 * @return string
	 */
	public static function format_date( $date ) {
		if ( ! is_string( $date ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}
		$ts = strtotime( $date . 'T00:00:00Z' );
		return false === $ts ? '' : (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $ts, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The shopper's locale as a BCP 47 tag for TackQuote's money formatting.
	 *
	 * @return string
	 */
	private static function locale() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return str_replace( '_', '-', (string) $locale );
	}

	/**
	 * Tags and attributes the tab emits.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		$cell = array(
			'class'      => true,
			'data-title' => true,
			'scope'      => true,
		);
		return array(
			'div'   => array(
				'class' => true,
				'role'  => true,
			),
			'table' => array( 'class' => true ),
			'thead' => array(),
			'tbody' => array(),
			'tr'    => array( 'class' => true ),
			'th'    => $cell,
			'td'    => $cell,
			'span'  => array( 'class' => true ),
			'a'     => array(
				'class'  => true,
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
	}
}
