<?php
/**
 * TackQuote General forms on the storefront (1.17.0).
 *
 * A General form is a form the seller builds in TackQuote (Forms) for any purpose. The
 * plugin never renders or submits one itself: it EMBEDS the form's hosted page in an
 * iframe. That page (on the TackQuote website) runs Turnstile, the submission limits and
 * the submission; TackQuote lets the CONNECTED store's own address frame it. So there is
 * no new submit path here, nothing a visitor posts reaches WordPress, and the plugin's
 * API key is never in the page.
 *
 * Three ways to place one, all rendering the same markup:
 *   · the shortcode `[tackquote_form id="<form id>" url="<embed link>" title="<name>"]`;
 *   · the block "TackQuote form" (`tackquote/general-form`), whose picker lists the forms;
 *   · TackQuote → Settings → Forms, which lists the forms with a shortcode to copy.
 *
 * The form list comes from `GET /integrations/woocommerce/general-forms` (contract:
 * `{forms: [{id, name, slug, embedUrl}]}`, checked against TackQuote's live route), asked only
 * in wp-admin and the block editor, never while a shopper's page renders, and kept for at
 * most five minutes. The storefront uses the link saved in the shortcode or block.
 *
 * Only a link of exactly the shape TackQuote issues is ever framed (see
 * validate_embed_url()): https, the TackQuote website host that belongs to the API URL set
 * under Connection, `/f/<workspace>/<form>`, and the query `embed=1`. Anything else
 * renders nothing for shoppers and a short notice for people who can edit the page.
 *
 * @package TackQuotes
 * @since   1.17.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode, block and admin list for embedded TackQuote General forms.
 */
class Tack_General_Forms {

	/** Shortcode tag. */
	const SHORTCODE = 'tackquote_form';

	/** Block name. */
	const BLOCK = 'tackquote/general-form';

	/** Editor script handle. */
	const EDITOR_SCRIPT = 'tackquote-general-form-block';

	/** REST namespace and route for the block editor's picker. */
	const REST_NAMESPACE = 'tackquote/v1';
	const REST_ROUTE     = '/general-forms';

	/** The `type` of the height message the hosted page posts to its parent. */
	const HEIGHT_MESSAGE = 'tackquote:form-height';

	/** Height before the first message, and the clamp the listener applies, in CSS pixels. */
	const INITIAL_HEIGHT = 640;
	const MIN_HEIGHT     = 100;
	const MAX_HEIGHT     = 10000;

	/** Longest link accepted. */
	const MAX_URL_LENGTH = 2048;

	/**
	 * The hosted path TackQuote issues: `/f/<workspace slug>/<form slug>`. The workspace
	 * part follows TackQuote's own rule for tenant slugs (it issues lowercase letters,
	 * digits and hyphens; an older slug may also hold an underscore or a capital), the form
	 * part is lowercase words joined by single hyphens, at most 120 characters.
	 */
	const PATH_PATTERN = '#^/f/([A-Za-z0-9][A-Za-z0-9_-]{0,99})/([a-z0-9]+(?:-[a-z0-9]+)*)$#D';

	/** A form id as TackQuote issues it (a UUID). */
	const ID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D';

	/**
	 * API client.
	 *
	 * @var Tack_Api_Client|null
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Tack_Api_Client|null $client Optional client (tests).
	 */
	public function __construct( $client = null ) {
		$this->client = $client;
	}

	/**
	 * The API client, created on first use.
	 *
	 * @return Tack_Api_Client
	 */
	private function client() {
		if ( null === $this->client ) {
			$this->client = new Tack_Api_Client();
		}
		return $this->client;
	}

	/**
	 * Hooks.
	 */
	public function init() {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_route' ) );
	}

	// ── Link checks ──────────────────────────────────────────────────────────

	/**
	 * The TackQuote website host that belongs to an API base URL: the API host without its
	 * leading `api.` label (`https://api.tackquote.com/v1` → `tackquote.com`). '' when the
	 * API host does not start with `api.` followed by a dotted host name; the caller then
	 * falls back to tackquote.com and its subdomains.
	 *
	 * @param string $api_base API base URL.
	 * @return string Lowercase host, or ''.
	 */
	public static function embed_host_for_api( $api_base ) {
		$host = strtolower( (string) wp_parse_url( (string) $api_base, PHP_URL_HOST ) );
		if ( preg_match( '/^api\.((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9])$/', $host, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Is `$host` a host this store may frame a form from?
	 *
	 * Exactly the host derived from the API URL. When none can be derived (an API URL
	 * that is not `api.<host>`), tackquote.com or one of its subdomains.
	 *
	 * @param string $host     Lowercase host of the link.
	 * @param string $api_base API base URL.
	 * @return bool
	 */
	public static function is_allowed_host( $host, $api_base ) {
		$expected = self::embed_host_for_api( $api_base );
		if ( '' !== $expected ) {
			return $host === $expected;
		}
		return 'tackquote.com' === $host || ( strlen( $host ) > 14 && '.tackquote.com' === substr( $host, -14 ) );
	}

	/**
	 * The link to frame, rebuilt from its checked parts, or '' when it is not one
	 * TackQuote issues: https only; no user, password, port or fragment; the host
	 * is_allowed_host() accepts; the path `/f/<workspace>/<form>`; the query exactly
	 * `embed=1`. No whitespace, control character or backslash anywhere.
	 *
	 * @param mixed  $url      Link from TackQuote, a shortcode or a block.
	 * @param string $api_base API base URL.
	 * @return string
	 */
	public static function validate_embed_url( $url, $api_base ) {
		if ( ! is_string( $url ) ) {
			return '';
		}
		if ( '' === $url || strlen( $url ) > self::MAX_URL_LENGTH || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'], $parts['path'], $parts['query'] ) ) {
			return '';
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		// The raw link must start exactly so: this refuses `https:/host`, `https:///host` and
		// any other shape the parser might read generously.
		$host = strtolower( (string) $parts['host'] );
		if ( 0 !== stripos( $url, 'https://' . $host . '/' ) || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return '';
		}
		if ( ! self::is_allowed_host( $host, $api_base ) ) {
			return '';
		}
		if ( ! preg_match( self::PATH_PATTERN, (string) $parts['path'], $m ) || strlen( $m[2] ) > 120 ) {
			return '';
		}
		if ( 'embed=1' !== (string) $parts['query'] ) {
			return '';
		}
		return 'https://' . $host . $parts['path'] . '?embed=1';
	}

	/**
	 * The form part of a checked link (`/f/<workspace>/<form>`), or ''.
	 *
	 * @param string $checked_url A link validate_embed_url() returned.
	 * @return string
	 */
	public static function slug_of( $checked_url ) {
		$path = (string) wp_parse_url( (string) $checked_url, PHP_URL_PATH );
		return preg_match( self::PATH_PATTERN, $path, $m ) ? $m[2] : '';
	}

	/**
	 * The list as TackQuote answered it, keeping only well-formed entries whose link passes
	 * validate_embed_url(). The link kept is the rebuilt one.
	 *
	 * @param mixed  $answer   Decoded answer.
	 * @param string $api_base API base URL.
	 * @return array<int,array{id:string,name:string,slug:string,embedUrl:string}>
	 */
	public static function clean_list( $answer, $api_base ) {
		$out = array();
		if ( ! is_array( $answer ) || ! isset( $answer['forms'] ) || ! is_array( $answer['forms'] ) ) {
			return $out;
		}
		foreach ( $answer['forms'] as $form ) {
			if ( ! is_array( $form ) || ! isset( $form['id'], $form['embedUrl'] ) || ! is_string( $form['id'] ) || ! preg_match( self::ID_PATTERN, $form['id'] ) ) {
				continue;
			}
			$url = self::validate_embed_url( $form['embedUrl'], $api_base );
			if ( '' === $url ) {
				continue;
			}
			$name  = isset( $form['name'] ) && is_string( $form['name'] ) ? wp_strip_all_tags( $form['name'] ) : '';
			$out[] = array(
				'id'       => strtolower( $form['id'] ),
				'name'     => '' !== $name ? $name : self::slug_of( $url ),
				'slug'     => self::slug_of( $url ),
				'embedUrl' => $url,
			);
		}
		return $out;
	}

	// ── Rendering ────────────────────────────────────────────────────────────

	/**
	 * The iframe and its height listener for one checked link.
	 *
	 * The listener accepts a message only from that iframe's own window
	 * (`event.source === iframe.contentWindow`) AND the link's origin, only of type
	 * `tackquote:form-height` with a finite number, and clamps it to 100–10000 px.
	 *
	 * @param string $checked_url A link validate_embed_url() returned.
	 * @param string $name        Form name, for the iframe's title.
	 * @return string
	 */
	public static function iframe_html( $checked_url, $name ) {
		$slug   = self::slug_of( $checked_url );
		$id     = 'tackquote-form-' . $slug . '-' . bin2hex( random_bytes( 4 ) );
		$origin = 'https://' . strtolower( (string) wp_parse_url( $checked_url, PHP_URL_HOST ) );
		$title  = '' !== trim( (string) $name ) ? (string) $name : __( 'TackQuote form', 'tackquote' );

		$iframe = sprintf(
			'<iframe src="%1$s" id="%2$s" title="%3$s" class="tackquote-general-form" style="width:100%%;border:0;min-height:%4$dpx" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" sandbox="allow-scripts allow-forms allow-same-origin allow-popups"></iframe>',
			esc_url( $checked_url ),
			esc_attr( $id ),
			esc_attr( $title ),
			(int) self::INITIAL_HEIGHT
		);

		$json   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$script = sprintf(
			'(function(){var f=document.getElementById(%1$s),o=%2$s;if(!f||!window.addEventListener){return;}window.addEventListener("message",function(e){if(e.origin!==o||e.source!==f.contentWindow){return;}var d=e.data;if(!d||typeof d!=="object"||d.type!==%3$s){return;}var h=d.height;if(typeof h!=="number"||!isFinite(h)){return;}f.style.minHeight="0";f.style.height=Math.min(%5$d,Math.max(%4$d,Math.ceil(h)))+"px";});})();',
			wp_json_encode( $id, $json ),
			wp_json_encode( $origin, $json ),
			wp_json_encode( self::HEIGHT_MESSAGE, $json ),
			(int) self::MIN_HEIGHT,
			(int) self::MAX_HEIGHT
		);

		// wp_get_inline_script_tag() (WordPress 5.7+; this plugin requires 6.4) runs the
		// `wp_inline_script_attributes` filter, which is where a Content-Security-Policy
		// plugin adds its nonce.
		$tag = wp_get_inline_script_tag( $script );

		return '<div class="tackquote-general-form-wrap">' . $iframe . $tag . '</div>';
	}

	/**
	 * What a refused link renders: nothing for shoppers, one line for people who can edit
	 * the page, worded for why it was refused and for what this editor can do about it.
	 *
	 * @param bool $workspace_unknown True only for a well-formed link refused because no
	 *                                list read has named this store's workspace yet.
	 * @return string
	 */
	private static function refused_html( $workspace_unknown = false ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		if ( $workspace_unknown && array() === self::known_workspaces() ) {
			// TackQuote → Settings → Forms is behind Tack_Settings::CAPABILITY (the menu's own
			// capability, loaded before this class by class-tack-quotes.php); an editor without it
			// can still load the list by picking the form in the block.
			if ( current_user_can( Tack_Settings::CAPABILITY ) ) {
				return '<p class="tackquote-general-form-refused"><em>' . esc_html__( 'This TackQuote form is not shown yet: open TackQuote → Settings → Forms once, so this store learns which TackQuote forms are yours.', 'tackquote' ) . '</em></p>';
			}
			return '<p class="tackquote-general-form-refused"><em>' . esc_html__( 'This TackQuote form is not shown yet: this store has not loaded its TackQuote form list. Pick the form again in the TackQuote form block, or ask a store manager to open TackQuote → Settings → Forms once.', 'tackquote' ) . '</em></p>';
		}
		return '<p class="tackquote-general-form-refused"><em>' . esc_html__( 'This TackQuote form is not shown: its link is not one TackQuote issued for this store. Pick the form again in the TackQuote form block, or copy its shortcode from TackQuote → Settings → Forms.', 'tackquote' ) . '</em></p>';
	}

	/**
	 * Render one form from saved values (shortcode attributes or block attributes).
	 *
	 * @param string $url  Saved embed link.
	 * @param string $name Saved form name.
	 * @param string $id   Saved form id (preferred while the form list is kept).
	 * @return string
	 */
	public function render_saved( $url, $name, $id = '' ) {
		$api = $this->client()->api_base();

		// The list kept from the last admin read (no request): resolve by id, ignore the url.
		$listed = Tack_Api_Client::kept_general_forms();
		$wanted = is_string( $id ) ? strtolower( $id ) : '';
		if ( is_array( $listed ) && '' !== $wanted ) {
			foreach ( $listed as $form ) {
				if ( isset( $form['id'], $form['embedUrl'] ) && in_array( $form['id'], array( $wanted ), true ) ) {
					$checked = self::validate_embed_url( $form['embedUrl'], $api );
					$title   = sanitize_text_field( (string) $name );
					if ( '' === trim( $title ) ) {
						$title = (string) $form['name'];
					}
					if ( '' !== $checked ) {
						return self::iframe_html( $checked, $title );
					}
				}
			}
		}

		// Otherwise the saved link, and only from THIS store's TackQuote workspace: the
		// workspace slugs the last successful list read named.
		$checked = self::validate_embed_url( is_string( $url ) ? trim( $url ) : $url, $api );
		if ( '' === $checked ) {
			return self::refused_html();
		}
		if ( ! in_array( self::workspace_of( $checked ), self::known_workspaces(), true ) ) {
			return self::refused_html( true );
		}
		return self::iframe_html( $checked, sanitize_text_field( (string) $name ) );
	}

	/** Option holding the workspace slugs the last successful list read named. */
	const OPTION_WORKSPACES = 'tack_quotes_general_forms_workspaces';

	/**
	 * The workspace part of a checked link (`/f/<workspace>/<form>`), or ''.
	 *
	 * @param string $checked_url A link validate_embed_url() returned.
	 * @return string
	 */
	public static function workspace_of( $checked_url ) {
		$path = (string) wp_parse_url( (string) $checked_url, PHP_URL_PATH );
		return preg_match( self::PATH_PATTERN, $path, $m ) ? $m[1] : '';
	}

	/**
	 * The workspace slugs this store's forms live in, from the last successful list read.
	 *
	 * @return string[]
	 */
	public static function known_workspaces() {
		$value = get_option( self::OPTION_WORKSPACES, array() );
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * `[tackquote_form id="…" url="…" title="…"]`. `id` is kept for the seller's reference;
	 * the storefront never asks TackQuote anything to render it.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'    => '',
				'url'   => '',
				'title' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		return $this->render_saved( (string) $atts['url'], (string) $atts['title'], (string) $atts['id'] );
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public function render_block( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		if ( empty( $attributes['embedUrl'] ) ) {
			return current_user_can( 'edit_posts' ) && function_exists( 'is_admin' ) && ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) )
				? '<p>' . esc_html__( 'Choose a TackQuote form in the block settings.', 'tackquote' ) . '</p>'
				: '';
		}
		return $this->render_saved(
			isset( $attributes['embedUrl'] ) ? (string) $attributes['embedUrl'] : '',
			isset( $attributes['formName'] ) ? (string) $attributes['formName'] : '',
			isset( $attributes['formId'] ) ? (string) $attributes['formId'] : ''
		);
	}

	/**
	 * The block. Dynamic, no build step (same as the quick-order block).
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			self::EDITOR_SCRIPT,
			TACK_QUOTES_URL . 'assets/js/tack-general-form-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-api-fetch', 'wp-i18n' ),
			TACK_QUOTES_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( self::EDITOR_SCRIPT, 'tackquote' );
		}
		register_block_type( self::BLOCK, $this->block_args() );
	}

	/**
	 * The block's registration arguments.
	 *
	 * WP_Block_Type declares `$api_version` as an int (default 1) and block.json's
	 * `apiVersion` reaches it as a number, so 3 stays an int. The constructor's docblock,
	 * which the static-analysis stubs follow, says string; returning a plain array keeps
	 * the value core stores rather than the docblock's type.
	 *
	 * @return array<string, mixed>
	 */
	private function block_args() {
		return array(
			'api_version'     => 3,
			'title'           => __( 'TackQuote form', 'tackquote' ),
			'description'     => __( 'Shows one of your TackQuote forms. TackQuote checks and receives every submission.', 'tackquote' ),
			'icon'            => 'feedback',
			'category'        => 'widgets',
			'editor_script'   => self::EDITOR_SCRIPT,
			'render_callback' => array( $this, 'render_block' ),
			'attributes'      => array(
				'formId'   => array(
					'type'    => 'string',
					'default' => '',
				),
				'formName' => array(
					'type'    => 'string',
					'default' => '',
				),
				'embedUrl' => array(
					'type'    => 'string',
					'default' => '',
				),
			),
			'supports'        => array(
				'html'  => false,
				'align' => array( 'wide', 'full' ),
			),
		);
	}

	// ── The form list (wp-admin and the block editor only) ───────────────────

	/**
	 * The block editor's picker reads the list here; anyone who can edit posts.
	 */
	public function register_rest_route() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_list' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * REST callback: `{forms: [...]}`, or `{forms: [], error: "<sentence>"}`.
	 *
	 * @param WP_REST_Request|array $request Request.
	 * @return array
	 */
	public function rest_list( $request ) {
		$refresh = false;
		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			$refresh = (bool) $request->get_param( 'refresh' );
		}
		$refresh = $refresh && self::may_force_read();
		$forms   = $this->client()->get_general_forms( $refresh );
		if ( is_wp_error( $forms ) ) {
			return array(
				'forms' => array(),
				'error' => Tack_Api_Client::general_forms_error_message( $forms ),
			);
		}
		return array( 'forms' => $forms );
	}

	/** Transient remembering the last forced read by someone who cannot manage the store. */
	const FORCED_READ_TRANSIENT = 'tack_quotes_general_forms_forced';

	/** Seconds between forced reads for people who cannot manage the store. */
	const FORCED_READ_INTERVAL = 30;

	/**
	 * May this request skip the kept list? Always for a store manager or administrator;
	 * for anyone else who can edit posts, at most once in FORCED_READ_INTERVAL seconds.
	 *
	 * @return bool
	 */
	public static function may_force_read() {
		if ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) {
			return true;
		}
		$last = (int) get_transient( self::FORCED_READ_TRANSIENT );
		if ( $last > 0 && time() - $last < self::FORCED_READ_INTERVAL ) {
			return false;
		}
		set_transient( self::FORCED_READ_TRANSIENT, time(), self::FORCED_READ_INTERVAL );
		return true;
	}

	/**
	 * The shortcode for one listed form.
	 *
	 * @param array $form One entry of clean_list().
	 * @return string
	 */
	public static function shortcode_for( array $form ) {
		return sprintf(
			'[%1$s id="%2$s" url="%3$s" title="%4$s"]',
			self::SHORTCODE,
			$form['id'],
			$form['embedUrl'],
			str_replace( array( '"', '[', ']' ), '', (string) $form['name'] )
		);
	}

	/**
	 * TackQuote → Settings → Forms: the seller's General forms with a shortcode each.
	 * Echoes escaped markup.
	 */
	public function render_admin_list() {
		echo '<p>' . esc_html__( 'Show any form you built in TackQuote (Forms) on a page: add the "TackQuote form" block, or paste a shortcode from this list. The form opens from TackQuote inside the page, and TackQuote checks and receives every submission.', 'tackquote' ) . '</p>';
		$forms = $this->client()->get_general_forms( false );
		if ( is_wp_error( $forms ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Tack_Api_Client::general_forms_error_message( $forms ) ) . '</p></div>';
			return;
		}
		if ( array() === $forms ) {
			echo '<p><em>' . esc_html__( 'TackQuote lists no General forms for this store yet. Build one in TackQuote under Forms, then reload this page.', 'tackquote' ) . '</em></p>';
			return;
		}
		echo '<table class="widefat striped tackquote-general-forms"><thead><tr><th scope="col">' . esc_html__( 'Form', 'tackquote' ) . '</th><th scope="col">' . esc_html__( 'Shortcode', 'tackquote' ) . '</th></tr></thead><tbody>';
		foreach ( $forms as $form ) {
			printf(
				'<tr><td>%1$s</td><td><input type="text" class="large-text code" readonly="readonly" value="%2$s" aria-label="%3$s" /></td></tr>',
				esc_html( $form['name'] ),
				esc_attr( self::shortcode_for( $form ) ),
				/* translators: %s: form name. */
				esc_attr( sprintf( __( 'Shortcode for %s', 'tackquote' ), $form['name'] ) )
			);
		}
		echo '</tbody></table>';
	}
}
