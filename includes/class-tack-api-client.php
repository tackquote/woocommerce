<?php
/**
 * Thin HTTP client for the Tack API using the WordPress HTTP API.
 *
 * @package TackQuotes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 1.14.0: storefront lookups cached for page views (loaded here so every entry point has it).
require_once __DIR__ . '/class-tack-storefront-cache.php';
// 1.17.0: the General forms list is checked with Tack_General_Forms' link rules.
require_once __DIR__ . '/class-tack-general-forms.php';

/**
 * Handles authenticated requests to the Tack API.
 */
class Tack_Api_Client {

	/**
	 * The configured API base URL.
	 *
	 * @return string API base URL without trailing slash.
	 */
	private function base_url() {
		return rtrim( (string) get_option( 'tack_quotes_api_url', 'https://api.tackquote.com/v1' ), '/' );
	}

	/**
	 * The configured API base URL, for checks that depend on it (1.17.0: which host a
	 * TackQuote General form may be framed from, Tack_General_Forms).
	 *
	 * @since 1.17.0
	 *
	 * @return string API base URL without trailing slash.
	 */
	public function api_base() {
		return $this->base_url();
	}

	/**
	 * Transient holding the seller's General forms list (1.17.0): `{key, forms, until}`.
	 *
	 * @since 1.17.0
	 */
	const GENERAL_FORMS_TRANSIENT = 'tack_quotes_general_forms';

	/**
	 * The seller's TackQuote General forms, for the block picker and the Forms tab.
	 *
	 * `GET /integrations/woocommerce/general-forms` → `{forms: [{id, name, slug, embedUrl}]}`
	 * Asked only in wp-admin and the block editor, never while a
	 * shopper's page renders. A success is kept for five minutes, for the same key only;
	 * a failure is not kept, so the seller's "try again" really asks again. Only entries
	 * whose link passes Tack_General_Forms::validate_embed_url() are returned.
	 *
	 * @since 1.17.0
	 *
	 * @param bool $force Ask TackQuote even when a list is kept.
	 * @return array<int,array{id:string,name:string,slug:string,embedUrl:string}>|WP_Error
	 */
	public function get_general_forms( $force = false ) {
		$fingerprint = $this->key_fingerprint();
		if ( ! $force ) {
			$cached = get_transient( self::GENERAL_FORMS_TRANSIENT );
			if ( is_array( $cached ) && isset( $cached['key'], $cached['forms'], $cached['until'] )
				&& $cached['key'] === $fingerprint && (int) $cached['until'] > time() && is_array( $cached['forms'] ) ) {
				return $cached['forms'];
			}
		}
		$result = $this->request( 'GET', '/integrations/woocommerce/general-forms', null, self::INTERACTIVE_TIMEOUT );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) || ! isset( $result['forms'] ) || ! is_array( $result['forms'] ) ) {
			return new WP_Error( 'tack_general_forms_shape', __( 'TackQuote answered the form list in a shape this plugin does not read. Update the plugin, or try again later.', 'tackquote' ), array( 'status' => 0 ) );
		}
		$forms = Tack_General_Forms::clean_list( $result, $this->api_base() );
		// The workspaces these forms live in: a saved shortcode or block renders only a link
		// into one of them (Tack_General_Forms::render_saved()).
		$workspaces = array();
		foreach ( $forms as $form ) {
			$workspace = Tack_General_Forms::workspace_of( $form['embedUrl'] );
			if ( '' !== $workspace && ! in_array( $workspace, $workspaces, true ) ) {
				$workspaces[] = $workspace;
			}
		}
		if ( array() !== $workspaces || array() === $forms ) {
			update_option( Tack_General_Forms::OPTION_WORKSPACES, $workspaces, false );
		}
		set_transient(
			self::GENERAL_FORMS_TRANSIENT,
			array(
				'key'   => $fingerprint,
				'forms' => $forms,
				'until' => time() + 5 * MINUTE_IN_SECONDS,
			),
			5 * MINUTE_IN_SECONDS
		);
		return $forms;
	}

	/**
	 * The list kept from the last successful read for the saved key, without asking
	 * TackQuote (storefront use), or null when none is kept.
	 *
	 * @since 1.17.0
	 *
	 * @return array|null
	 */
	public static function kept_general_forms() {
		$cached = get_transient( self::GENERAL_FORMS_TRANSIENT );
		if ( ! is_array( $cached ) || ! isset( $cached['key'], $cached['forms'] ) || ! is_array( $cached['forms'] ) ) {
			return null;
		}
		$key = (string) get_option( 'tack_quotes_api_key', '' );
		return substr( hash( 'sha256', $key ), 0, 16 ) === $cached['key'] ? $cached['forms'] : null;
	}

	/**
	 * The merchant-facing sentence for a failed General forms list, in the plugin's usual
	 * wording: a missing scope is named, a refused key and an unreachable TackQuote read
	 * as on the Connection tab, and a server without the route says so.
	 *
	 * @since 1.17.0
	 *
	 * @param WP_Error $error A get_general_forms() failure.
	 * @return string Translated, unescaped.
	 */
	public static function general_forms_error_message( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}
		$scope = self::missing_scope_message( $error );
		if ( '' !== $scope ) {
			return $scope;
		}
		$status = self::status_of( $error );
		if ( 404 === $status ) {
			return __( 'This TackQuote server does not list General forms yet. Try again after TackQuote is updated.', 'tackquote' );
		}
		if ( 'tack_general_forms_shape' === $error->get_error_code() ) {
			return $error->get_error_message();
		}
		return self::connection_error( $error, self::STATE_FAILED )->get_error_message();
	}

	/**
	 * The stored API key.
	 *
	 * @return string The stored API key.
	 */
	private function api_key() {
		return (string) get_option( 'tack_quotes_api_key', '' );
	}

	/**
	 * Default timeout, in seconds, for calls that are not on a visitor's critical path.
	 */
	const DEFAULT_TIMEOUT = 20;

	/**
	 * Timeout, in seconds, for calls made inside a request a visitor is waiting on.
	 *
	 * A front-end request holds a PHP-FPM worker for as long as this call takes, so the
	 * ceiling here is a capacity decision, not a patience decision: at 20s a handful of
	 * concurrent quote submissions can occupy every worker on a small host.
	 */
	const INTERACTIVE_TIMEOUT = 5;

	/**
	 * Perform a request.
	 *
	 * A STRING body is sent as-is (1.10.0, the raw bytes of an attachment upload);
	 * the caller then names its own Content-Type. An array is JSON-encoded.
	 *
	 * @param string            $method  HTTP method.
	 * @param string            $path    Path beginning with '/'.
	 * @param array|string|null $body    Optional JSON body, or raw bytes.
	 * @param int|null          $timeout Optional timeout override, in seconds.
	 * @param array             $headers Optional extra request headers.
	 * @return array|WP_Error Decoded response array, or WP_Error.
	 */
	public function request( $method, $path, $body = null, $timeout = null, $headers = array() ) {
		$key = $this->api_key();
		if ( '' === $key ) {
			return new WP_Error( 'tack_no_key', __( 'No TackQuote API key configured.', 'tackquote' ) );
		}
		// 1.12.0: the store's own facts ride on the ping, only to a server whose last
		// passing ping listed `store_profile` (read from the cache: no extra request).
		if ( self::PING_PATH === $path ) {
			$caps = $this->cached_capabilities();
			if ( is_array( $caps ) && in_array( 'store_profile', $caps, true ) ) {
				$headers = array_merge( (array) $headers, array( 'X-TackQuote-Store-Profile' => self::store_profile_header() ) );
			}
		}
		$waits = null !== $timeout && (int) $timeout <= self::INTERACTIVE_TIMEOUT
			&& ( 'GET' === $method || 0 === strpos( $path, '/storefront-pricing/' ) );
		if ( $waits && is_array( self::$no_answer ) && time() - self::$no_answer['at'] < self::NO_ANSWER_KEEP ) {
			return self::$no_answer['error'];
		}
		$result = $this->send( $method, $path, $body, $timeout, $headers, $key );
		if ( $waits ) {
			// An answer with a status, a refusal too, means TackQuote was reached.
			self::$no_answer = is_wp_error( $result ) && 0 === self::status_of( $result ) ? array(
				'at'    => time(),
				'error' => $result,
			) : null;
		}
		return $result;
	}

	/**
	 * Set when a lookup a visitor was waiting on got no answer at all: `{at, error}`. The
	 * page's other lookups then fail at once, so one page waits once and not for each of
	 * them. For this PHP request only; anything that SENDS something is always tried.
	 *
	 * @since 1.21.0
	 *
	 * @var array{at: int, error: WP_Error}|null
	 */
	public static $no_answer = null;

	/** Seconds the above holds, for a long-running process (WP-CLI, cron). */
	const NO_ANSWER_KEEP = 30;

	/** The authenticated ping route. */
	const PING_PATH = '/integrations/woocommerce/ping';

	/**
	 * The store's own facts for TackQuote (`store_profile`, 1.12.0): the site name and
	 * address, the WordPress time zone, the WooCommerce currency and the store's base
	 * address (WooCommerce > Settings > General). TackQuote keeps them on this store's
	 * connection and fills the workspace's time zone only when it has none. Public
	 * settings only; no customer data.
	 *
	 * `wp_timezone_string()` answers a city zone (`America/Chicago`) or, on a site set
	 * to a manual offset, `+05:30`; TackQuote ignores the offset form. Sent as base64url
	 * JSON so the header stays one ASCII token whatever the store's name is.
	 *
	 * @since 1.12.0
	 *
	 * @return string
	 */
	public static function store_profile_header() {
		$profile = array(
			'name'     => (string) get_bloginfo( 'name' ),
			'url'      => (string) home_url(),
			'timezone' => (string) wp_timezone_string(),
		);
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$profile['currency'] = (string) get_woocommerce_currency();
		}
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && is_object( WC()->countries ) ) {
			$countries          = WC()->countries;
			$profile['address'] = array(
				'address1' => (string) $countries->get_base_address(),
				'address2' => (string) $countries->get_base_address_2(),
				'city'     => (string) $countries->get_base_city(),
				'state'    => (string) $countries->get_base_state(),
				'postcode' => (string) $countries->get_base_postcode(),
				'country'  => (string) $countries->get_base_country(),
			);
		}
		$json = (string) wp_json_encode( $profile );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding of public store settings for one HTTP header, not obfuscation.
		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );
	}

	/**
	 * A request that carries NO API key, for the two "Connect with TackQuote" calls
	 * made before this site holds one (creating the connect request, and exchanging
	 * the one-time code for the key). Same URL, timeout, header and no-redirect
	 * handling as request(); only the key headers are absent.
	 *
	 * @since 1.11.0
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path beginning with '/'.
	 * @param array|null $body    Optional JSON body.
	 * @param int|null   $timeout Optional timeout override, in seconds.
	 * @return array|WP_Error Decoded response array, or WP_Error.
	 */
	public function public_request( $method, $path, $body = null, $timeout = null ) {
		return $this->send( $method, $path, $body, $timeout, array(), '' );
	}

	/**
	 * Send one request and decode the answer.
	 *
	 * @param string            $method  HTTP method.
	 * @param string            $path    Path beginning with '/'.
	 * @param array|string|null $body    Optional JSON body, or raw bytes.
	 * @param int|null          $timeout Optional timeout override, in seconds.
	 * @param array             $headers Optional extra request headers.
	 * @param string            $key     API key, or '' to send none.
	 * @return array|WP_Error Decoded response array, or WP_Error.
	 */
	private function send( $method, $path, $body, $timeout, $headers, $key ) {
		/*
		 * Never follow a redirect. WordPress' HTTP API (Requests::parse_response(), WP
		 * 7.1.3) re-sends the request headers, the key in `Authorization` and
		 * `X-Api-Key` included, to whatever `Location` a 3xx names: an `http://` URL in
		 * cleartext, another host, or an internal address. That would undo the
		 * https-only check on the API URL setting. The API answers JSON directly and
		 * never needs a redirect, so a 3xx is reported as an error with its status.
		 *
		 * The URL is set only by an administrator and may be a local development host,
		 * which is why this is `wp_remote_request()` and not `wp_safe_remote_request()`
		 * (the safe variant refuses loopback and private addresses, and every port
		 * except 80, 443 and 8080).
		 */
		$args = array(
			'method'      => $method,
			'timeout'     => null === $timeout ? self::DEFAULT_TIMEOUT : max( 1, (int) $timeout ),
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization'              => '' !== $key ? 'Bearer ' . $key : null,
					'X-Api-Key'                  => '' !== $key ? $key : null,
					'Content-Type'               => 'application/json',
					'Accept'                     => 'application/json',
					'User-Agent'                 => 'TackQuotes-WooCommerce/' . TACK_QUOTES_VERSION,
					// Sent on EVERY request so TackQuote can record which plugin build a store
					// runs and gate newer server features on it. A server that does not know
					// the header ignores it; the User-Agent above stays because proxies rewrite it.
					'X-TackQuote-Plugin-Version' => TACK_QUOTES_VERSION,
					// The store's address (`home_url()`), on EVERY request, so TackQuote can tell
					// which store a key is used from. Public information; a
					// server that does not know the header ignores it.
					'X-TackQuote-Site-Url'       => home_url(),
				),
				is_array( $headers ) ? $headers : array()
			),
		);

		/*
		 * A caller may REMOVE a default header by passing it as null. `/storefront/v1/*`
		 * needs this: it treats `Authorization` as a platform token (Wix) and refuses a
		 * request carrying two storefront credentials with 401 "Send exactly one
		 * storefront credential", so those reads
		 * send the key in `X-Api-Key` only. An empty string would still be a header.
		 */
		$args['headers'] = array_filter(
			$args['headers'],
			function ( $value ) {
				return null !== $value;
			}
		);
		if ( is_string( $body ) ) {
			$args['body'] = $body;
		} elseif ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = self::decode_json( wp_remote_retrieve_body( $response ) );

		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $data ) && isset( $data['message'] )
				? ( is_array( $data['message'] ) ? implode( ', ', $data['message'] ) : $data['message'] )
				: sprintf( /* translators: %d: HTTP status code */ __( 'TackQuote API returned HTTP %d.', 'tackquote' ), $code );

			/*
			 * What the API SAID, kept beside the sentence, because the caller has to decide
			 * whether trying again can ever help (see Tack_Sync_Gate). A JSON 403 naming a
			 * missing scope will be refused forever; a 403 HTML page from a firewall in front
			 * of the API will not. Only the status and the API's own machine fields are
			 * kept, never the request or the key.
			 */
			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
			$error       = new WP_Error(
				'tack_http_' . $code,
				$message,
				array(
					'status'            => $code,
					'json'              => is_array( $data ),
					// TackQuote's own errors echo the status in the body; a proxy's JSON does not.
					'statusCode'        => is_array( $data ) && isset( $data['statusCode'] ) && is_numeric( $data['statusCode'] ) ? (int) $data['statusCode'] : 0,
					'code'              => is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '',
					// The fields it refuses, by path. Then the message is for developers, not for a shopper.
					'fields'            => is_array( $data ) ? self::refused_fields( $data ) : array(),
					'requiredScopes'    => is_array( $data ) && isset( $data['requiredScopes'] ) && is_array( $data['requiredScopes'] )
						? array_values( array_filter( $data['requiredScopes'], 'is_string' ) )
						: array(),
					'retryAfterSeconds' => is_array( $data ) && isset( $data['retryAfterSeconds'] ) && is_numeric( $data['retryAfterSeconds'] )
						? (int) $data['retryAfterSeconds']
						: 0,
					'retryAfterHeader'  => is_array( $retry_after ) ? (string) reset( $retry_after ) : (string) $retry_after,
				)
			);
			return $error;
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Connection-test outcomes, carried in the `state` field of a test's WP_Error data.
	 *
	 * `rejected`   TackQuote answered 401/403: the key is wrong, revoked or not allowed.
	 * `unverified` the ping route is missing (404: an old or self-hosted server) and the
	 *              public `GET /health` answered: reachable, but the key was NOT checked.
	 * `failed`     transport error, 429, 5xx or any other answer.
	 *
	 * @since 1.10.0
	 */
	const STATE_REJECTED   = 'rejected';
	const STATE_UNVERIFIED = 'unverified';
	const STATE_FAILED     = 'failed';

	/**
	 * The scope TackQuote's WooCommerce plugin routes (store settings, the embedded
	 * dashboard, REST-key status) require, named when a refusal carries no list.
	 */
	const PLUGIN_SCOPE = 'quotes:write';

	/**
	 * The scopes a request was refused for, or null when it was not a scope refusal.
	 *
	 * TackQuote's ApiKeyGuard answers a key without the route's scope with a JSON
	 * `403 {code: "insufficient_scope", message, requiredScopes}` (a `429` with the same
	 * code once the same refusal repeats). request() keeps `code` and `requiredScopes` in
	 * the WP_Error data. Only TackQuote's own JSON counts: a proxy's 403 page is not one.
	 *
	 * @since 1.15.0
	 *
	 * @param mixed $error A request() result.
	 * @return string[]|null The required scopes (PLUGIN_SCOPE when none was listed).
	 */
	public static function refused_scopes( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return null;
		}
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || empty( $data['json'] ) || 'insufficient_scope' !== ( $data['code'] ?? '' )
			|| ! in_array( (int) ( $data['status'] ?? 0 ), array( 403, 429 ), true ) ) {
			return null;
		}
		$scopes = array();
		foreach ( (array) ( $data['requiredScopes'] ?? array() ) as $scope ) {
			// TackQuote's scope names are `resource:action`; anything else is not shown.
			if ( is_string( $scope ) && preg_match( '/^[a-z][a-z0-9_]{0,40}:[a-z][a-z0-9_]{0,40}$/', $scope ) && ! in_array( $scope, $scopes, true ) ) {
				$scopes[] = $scope;
			}
		}
		return array() !== $scopes ? $scopes : array( self::PLUGIN_SCOPE );
	}

	/**
	 * The merchant-facing sentence for a scope refusal: which scope the saved key lacks
	 * and how to get a key that has it. '' when `$error` is not a scope refusal.
	 *
	 * @since 1.15.0
	 *
	 * @param mixed $error A request() result.
	 * @return string Translated, unescaped.
	 */
	public static function missing_scope_message( $error ) {
		$scopes = self::refused_scopes( $error );
		if ( null === $scopes ) {
			return '';
		}
		return sprintf(
			/* translators: %s: one API key scope, or a list of them, e.g. "quotes:write". */
			_n(
				'The API key saved on this site does not have the %s scope this needs. Press Connect with TackQuote on the Connection tab, or create a key with that scope in TackQuote under Settings → Developer → API keys and save it here.',
				'The API key saved on this site does not have the %s scopes this needs. Press Connect with TackQuote on the Connection tab, or create a key with those scopes in TackQuote under Settings → Developer → API keys and save it here.',
				count( $scopes ),
				'tackquote'
			),
			wp_sprintf_l( '%l', $scopes )
		);
	}

	/**
	 * Check the saved key against TackQuote's authenticated ping.
	 *
	 * Only a 2xx ping passes. `GET /health` is PUBLIC (it never reads the key), so it is
	 * asked only when the ping route itself is missing (404), and even then the answer is
	 * "reachable, key not verified", never a pass. Falling back to it on ANY ping failure
	 * once reported "Connected" for a key TackQuote had just refused with 401.
	 *
	 * Capabilities are cached only from a passing ping. A 401/403 clears them, so a
	 * feature advertised earlier cannot outlive the key's refusal; any other failure
	 * leaves the cache as it was.
	 *
	 * @return true|WP_Error WP_Error data: `state` (STATE_*), `status`, `code`.
	 */
	public function test_connection() {
		$result = $this->request( 'GET', '/integrations/woocommerce/ping' );
		if ( ! is_wp_error( $result ) ) {
			$this->remember_ping( $result );
			return true;
		}
		$status = self::status_of( $result );

		if ( 401 === $status || 403 === $status ) {
			$this->forget_capabilities();
			// 1.12.0: an administrator's own connection test may stand the storefront down
			// (Tack_Standing decides: only `api_key_invalid`, confirmed by a fresh ping).
			if ( class_exists( 'Tack_Standing', false ) ) {
				Tack_Standing::observe_ping_refusal( $result->get_error_data(), $this->api_key(), $this );
			}
			return self::connection_error( $result, self::STATE_REJECTED );
		}

		if ( 404 === $status ) {
			$health = $this->request( 'GET', '/health' );
			return self::connection_error( is_wp_error( $health ) ? $health : $result, is_wp_error( $health ) ? self::STATE_FAILED : self::STATE_UNVERIFIED );
		}

		return self::connection_error( $result, self::STATE_FAILED );
	}

	/**
	 * The HTTP status a request() error carries; 0 for a transport or no-key error.
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	private static function status_of( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * The merchant-facing error for a failed connection test.
	 *
	 * Names the HTTP status and TackQuote's own error code when it sent one; never the
	 * key, and never the raw response body.
	 *
	 * @param WP_Error $error Error from request().
	 * @param string   $state One of STATE_*.
	 * @return WP_Error
	 */
	private static function connection_error( $error, $state ) {
		$status = self::status_of( $error );
		$data   = $error->get_error_data();
		$code   = is_array( $data ) && isset( $data['code'] ) ? sanitize_key( (string) $data['code'] ) : '';

		if ( 401 === $status ) {
			$message = __( 'TackQuote rejected this API key: check you pasted the whole key and that it is not revoked.', 'tackquote' );
		} elseif ( 403 === $status ) {
			$message = __( 'This key lacks permission to connect a store: check its scopes in TackQuote, or create a new key.', 'tackquote' );
		} elseif ( self::STATE_UNVERIFIED === $state ) {
			$message = __( 'Server reachable, key not verified: this TackQuote server has no connection check, so the key could not be tested.', 'tackquote' );
		} elseif ( 'tack_no_key' === $error->get_error_code() ) {
			$message = $error->get_error_message();
		} elseif ( 0 === $status ) {
			$message = __( 'Could not reach TackQuote. Check the API URL, then try again in a few minutes.', 'tackquote' );
		} elseif ( 429 === $status || $status >= 500 ) {
			$message = __( 'TackQuote is busy or unavailable right now. Try again in a few minutes.', 'tackquote' );
		} else {
			$message = __( 'TackQuote did not accept the connection test.', 'tackquote' );
		}

		if ( $status > 0 && self::STATE_UNVERIFIED !== $state ) {
			$message .= ' ' . ( '' !== $code
				/* translators: 1: HTTP status code, 2: TackQuote's error code. */
				? sprintf( __( '(HTTP %1$d, code %2$s)', 'tackquote' ), $status, $code )
				/* translators: %d: HTTP status code. */
				: sprintf( __( '(HTTP %d)', 'tackquote' ), $status ) );
		}

		return new WP_Error(
			'tack_connection_' . $state,
			$message,
			array(
				'state'  => $state,
				'status' => $status,
				'code'   => $code,
			)
		);
	}

	/**
	 * Transient caching what the TackQuote server said it supports.
	 *
	 * `{key: <16-char SHA-256 prefix of the API key>, caps: string[], until: int}`
	 * after a passing ping, re-read at most once a day. A FAILED ping writes
	 * `{key, until, failed: <STATE_*>}` for ten minutes instead: no `caps` at all, so a
	 * failure is never read as a capability answer (not even an empty one), and an
	 * outage or a refused key still costs at most one ping per ten minutes.
	 *
	 * @since 1.10.0
	 */
	const CAPABILITIES_TRANSIENT = 'tack_quotes_server_capabilities';

	/**
	 * Timeout, in seconds, for streaming one attachment (at most 5 MB) to TackQuote.
	 *
	 * Longer than INTERACTIVE_TIMEOUT because the request carries the file, still
	 * bounded because a shopper is waiting and the call holds a PHP worker.
	 *
	 * @since 1.10.0
	 */
	const UPLOAD_TIMEOUT = 15;

	/**
	 * The `capabilities` list from a ping answer: strings only.
	 *
	 * @param mixed $answer Decoded ping answer.
	 * @return string[]
	 */
	private static function capabilities_of( $answer ) {
		if ( ! is_array( $answer ) || ! isset( $answer['capabilities'] ) || ! is_array( $answer['capabilities'] ) ) {
			return array();
		}
		return array_values( array_filter( $answer['capabilities'], 'is_string' ) );
	}

	/**
	 * A short fingerprint of the saved key, so a cached answer never outlives a key change.
	 *
	 * @return string
	 */
	private function key_fingerprint() {
		return substr( hash( 'sha256', $this->api_key() ), 0, 16 );
	}

	/**
	 * Cache the server's capability list for the saved key.
	 *
	 * @param string[]  $caps   Capability names.
	 * @param int       $ttl    Seconds to keep it.
	 * @param string    $latest Newest plugin release the server named (1.12.0), or ''.
	 * @param bool|null $quote_rules_live The ping's quoteRulesLive flag, or null when it was not sent.
	 */
	private function remember_capabilities( array $caps, $ttl, $latest = '', $quote_rules_live = null ) {
		$entry = array(
			'key'    => $this->key_fingerprint(),
			'caps'   => $caps,
			'until'  => time() + (int) $ttl,
			'latest' => (string) $latest,
		);
		// 1.18.0: the ping's `quoteRulesLive` and when the ping was read (see
		// quote_rules_live()). `qrAt` is written even when the server sent no flag, so an
		// older server is not pinged again on every page view.
		$entry['qrAt'] = time();
		if ( is_bool( $quote_rules_live ) ) {
			$entry['qrLive'] = $quote_rules_live;
		}
		set_transient( self::CAPABILITIES_TRANSIENT, $entry, (int) $ttl );
	}

	/**
	 * Seconds a `quoteRulesLive` answer is trusted before the next page view pings again,
	 * so a seller's first rule reaches the store within this.
	 *
	 * @since 1.18.0
	 */
	const QUOTE_RULES_LIVE_TTL = 600;

	/**
	 * Does the tenant keep a live storefront quote rule (the ping's `quoteRulesLive`)? `false` lets Tack_Quote_Rules skip every product lookup.
	 * Never pings in the shopper's request: once the answer is older than
	 * QUOTE_RULES_LIVE_TTL, one WP-Cron event re-reads it
	 * (refresh_quote_rules_live()) and the stored answer is used meanwhile.
	 * `null` when the server did not say (an older server, a failed ping): the caller
	 * then keeps asking per product, as before.
	 *
	 * @since 1.18.0
	 *
	 * @return bool|null
	 */
	public function quote_rules_live() {
		$caps = $this->server_capabilities();
		if ( ! in_array( 'quote_rules', $caps, true ) ) {
			return null;
		}
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		$fresh  = is_array( $cached ) && isset( $cached['qrAt'] ) && ( time() - (int) $cached['qrAt'] ) < self::QUOTE_RULES_LIVE_TTL;
		if ( ! $fresh ) {
			if ( function_exists( 'wp_schedule_single_event' ) && function_exists( 'wp_next_scheduled' ) ) {
				if ( ! wp_next_scheduled( self::QUOTE_RULES_LIVE_HOOK ) ) {
					wp_schedule_single_event( time(), self::QUOTE_RULES_LIVE_HOOK );
				}
			} else {
				$this->refresh_quote_rules_live();
				$cached = get_transient( self::CAPABILITIES_TRANSIENT );
			}
		}
		return is_array( $cached ) && isset( $cached['qrLive'] ) && is_bool( $cached['qrLive'] ) ? $cached['qrLive'] : null;
	}

	/**
	 * The WP-Cron event that re-reads `quoteRulesLive` (registered by Tack_Quote_Rules::init()).
	 *
	 * @since 1.18.0
	 */
	const QUOTE_RULES_LIVE_HOOK = 'tackquote_refresh_quote_rules_live';

	/**
	 * Re-read `quoteRulesLive` with one ping. A passing ping is recorded
	 * as any other. A FAILED one never replaces the stored capability list (that is
	 * remember_failure()'s job, on the daily refresh): it only stamps `qrAt`, so the
	 * next try is QUOTE_RULES_LIVE_TTL away and the plugin keeps the capabilities,
	 * and with them the last-known quote-rule answers, through the outage.
	 *
	 * @since 1.18.0
	 */
	public function refresh_quote_rules_live() {
		if ( '' === $this->api_key() ) {
			return;
		}
		$result = $this->request( 'GET', self::PING_PATH, null, self::INTERACTIVE_TIMEOUT );
		if ( ! is_wp_error( $result ) && is_array( $result ) ) {
			$this->remember_ping( $result );
			return;
		}
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['caps'], $cached['until'] ) && (int) $cached['until'] > time() ) {
			$cached['qrAt'] = time();
			set_transient( self::CAPABILITIES_TRANSIENT, $cached, max( 1, (int) $cached['until'] - time() ) );
		}
	}

	/**
	 * Remember, for ten minutes, that the ping failed: replaces any capability list.
	 *
	 * @since 1.10.0
	 *
	 * @param string $state STATE_REJECTED or STATE_FAILED.
	 */
	private function remember_failure( $state ) {
		set_transient(
			self::CAPABILITIES_TRANSIENT,
			array(
				'key'    => $this->key_fingerprint(),
				'failed' => (string) $state,
				'until'  => time() + 10 * MINUTE_IN_SECONDS,
			),
			10 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * What the TackQuote server says it supports (`GET /integrations/woocommerce/ping`
	 * answers `capabilities`).
	 *
	 * An older server answers no list, which is "nothing new": the plugin then sends
	 * none of the fields a newer server added, because an older server's
	 * `forbidNonWhitelisted` refuses the WHOLE request over one unknown field.
	 *
	 * Cached for a day per API key. A failed ping answers "nothing" and is remembered
	 * for ten minutes as a failure (never as a capability list), so an outage does not
	 * turn every page view into a timeout. The ping
	 * uses the interactive timeout because it can run while a page renders.
	 *
	 * @since 1.10.0
	 *
	 * @param bool     $refresh Ignore the cache.
	 * @param bool     $observe 1.12.0: report a refused key to Tack_Standing. Only the
	 *                          background refresh passes true; a page view never does.
	 * @param int|null $timeout 1.12.0: ping timeout in seconds (default INTERACTIVE_TIMEOUT).
	 * @return string[]
	 */
	public function server_capabilities( $refresh = false, $observe = false, $timeout = null ) {
		if ( '' === $this->api_key() ) {
			return array();
		}
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		if ( ! $refresh && is_array( $cached ) && isset( $cached['key'], $cached['until'] )
			&& $cached['key'] === $this->key_fingerprint() && (int) $cached['until'] > time() ) {
			if ( isset( $cached['caps'] ) && is_array( $cached['caps'] ) ) {
				return array_values( array_filter( $cached['caps'], 'is_string' ) );
			}
			if ( isset( $cached['failed'] ) ) {
				return array();
			}
		}
		$result = $this->request( 'GET', '/integrations/woocommerce/ping', null, null === $timeout ? self::INTERACTIVE_TIMEOUT : (int) $timeout );
		if ( is_wp_error( $result ) ) {
			$status = self::status_of( $result );
			$this->remember_failure( 401 === $status || 403 === $status ? self::STATE_REJECTED : self::STATE_FAILED );
			// 1.12.0: only the background refresh observes (never a shopper's page view).
			if ( $observe && class_exists( 'Tack_Standing', false ) ) {
				Tack_Standing::observe_ping_refusal( $result->get_error_data(), $this->api_key(), $this );
			}
			return array();
		}
		return $this->remember_ping( $result );
	}

	/**
	 * Record a passing ping: the capability list (a day), the newest plugin release the
	 * server named (1.12.0, `plugin_release`), and the store's standing (Tack_Standing).
	 *
	 * @since 1.12.0
	 *
	 * @param array $answer Decoded ping answer.
	 * @return string[] The capabilities.
	 */
	private function remember_ping( $answer ) {
		$caps = self::capabilities_of( $answer );
		$live = is_array( $answer ) && isset( $answer['quoteRulesLive'] ) && is_bool( $answer['quoteRulesLive'] ) ? $answer['quoteRulesLive'] : null;
		$this->remember_capabilities( $caps, DAY_IN_SECONDS, self::latest_version_of( $answer, $caps ), $live );
		if ( class_exists( 'Tack_Standing', false ) ) {
			Tack_Standing::observe_ping( $answer, $caps, $this->api_key() );
		}
		// The key works: a recorded storefront failure no longer describes the store.
		if ( class_exists( 'Tack_Widget', false ) ) {
			Tack_Widget::clear_request_failure();
		}
		return $caps;
	}

	/**
	 * The newest plugin release a `plugin_release` server named, or ''.
	 *
	 * @param mixed    $answer Decoded ping answer.
	 * @param string[] $caps   Its capabilities.
	 * @return string
	 */
	private static function latest_version_of( $answer, array $caps ) {
		if ( ! in_array( 'plugin_release', $caps, true ) || ! is_array( $answer ) || ! isset( $answer['latestPluginVersion'] ) || ! is_string( $answer['latestPluginVersion'] ) ) {
			return '';
		}
		return 1 === preg_match( '/^\d{1,5}\.\d{1,5}\.\d{1,5}$/', $answer['latestPluginVersion'] ) ? $answer['latestPluginVersion'] : '';
	}

	/**
	 * The newest plugin release the server named on its last passing ping, or ''.
	 *
	 * @since 1.12.0
	 *
	 * @return string
	 */
	public function latest_plugin_version() {
		$this->server_capabilities();
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		return is_array( $cached ) && isset( $cached['latest'] ) && is_string( $cached['latest'] ) ? $cached['latest'] : '';
	}

	/**
	 * Does a fresh ping, right now, refuse the saved key with TackQuote's own
	 * `api_key_invalid` code? The confirmation Tack_Standing asks for before it hides
	 * anything. No cache is read or written.
	 *
	 * @since 1.12.0
	 *
	 * @return bool
	 */
	public function key_refused_now() {
		$result = $this->request( 'GET', '/integrations/woocommerce/ping', null, self::INTERACTIVE_TIMEOUT );
		return is_wp_error( $result ) && Tack_Standing::is_key_refusal( $result->get_error_data() );
	}

	/**
	 * Why the last ping for the saved key failed, from the cache: STATE_REJECTED (401 or
	 * 403), STATE_FAILED (anything else), or '' when the last ping passed or there is no
	 * fresh answer. No ping is made.
	 *
	 * @since 1.12.0
	 *
	 * @return string
	 */
	public function last_ping_failure() {
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['key'], $cached['until'], $cached['failed'] )
			&& $cached['key'] === $this->key_fingerprint() && (int) $cached['until'] > time() ) {
			return (string) $cached['failed'];
		}
		return '';
	}

	/**
	 * The cached capability list, or null when there is no fresh one (no ping is made).
	 *
	 * @since 1.12.0
	 *
	 * @return string[]|null
	 */
	public function cached_capabilities() {
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['key'], $cached['until'], $cached['caps'] ) && is_array( $cached['caps'] )
			&& $cached['key'] === $this->key_fingerprint() && (int) $cached['until'] > time() ) {
			return array_values( array_filter( $cached['caps'], 'is_string' ) );
		}
		return null;
	}

	/**
	 * Does the server list `$capability` on its ping (cached)?
	 *
	 * @since 1.12.0
	 *
	 * @param string $capability Capability name.
	 * @return bool
	 */
	public function supports( $capability ) {
		return in_array( (string) $capability, $this->server_capabilities(), true );
	}

	/**
	 * Does the server take quote-request attachments and wholesale-form files?
	 *
	 * @since 1.10.0
	 *
	 * @return bool
	 */
	public function supports_attachments() {
		return in_array( 'attachments', $this->server_capabilities(), true );
	}

	/**
	 * Does the server take `lineItems[].targetPrice` on the quote request?
	 *
	 * No ping capability names the field. TackQuote added it BEFORE it added the
	 * `attachments` capability, so every server that lists `attachments` takes
	 * `targetPrice`. An older server's `forbidNonWhitelisted` refuses the whole request
	 * over the field, so it gets the target prices in the note instead.
	 *
	 * @since 1.10.0
	 *
	 * @return bool
	 */
	public function supports_target_price() {
		return in_array( 'attachments', $this->server_capabilities(), true );
	}

	/**
	 * Forget the cached capability list, so the next check pings again.
	 *
	 * Called when the server refused a field the cache said it supports (a 400
	 * naming `uploadIds`): the store was pointed at an older server, or one was
	 * rolled back.
	 *
	 * @since 1.10.0
	 */
	public function forget_capabilities() {
		delete_transient( self::CAPABILITIES_TRANSIENT );
	}

	/**
	 * Stream one quote-request file to TackQuote.
	 *
	 * `POST /storefront/v1/quote-upload?name=<file name>` with the raw bytes as
	 * `application/octet-stream` and the key in `X-Api-Key` ONLY (v1 refuses a second
	 * credential). A signed-in buyer is asserted with `buyerEmail` (+ the WordPress
	 * user id); a guest sends neither, and the first upload answers an `uploadToken`
	 * that later uploads of the same request send back as `upload_token`.
	 * Answers `{uploadId, filename, size, mimeType[, uploadToken]}`.
	 *
	 * @since 1.10.0
	 *
	 * @param string $bytes        File contents.
	 * @param string $name         Sanitised file name.
	 * @param string $buyer_email  Trusted account email, or '' for a guest.
	 * @param string $upload_token Guest token from an earlier upload of this request, or ''.
	 * @return array|WP_Error
	 */
	public function upload_quote_file( $bytes, $name, $buyer_email = '', $upload_token = '' ) {
		$query = array_merge( array( 'name' => (string) $name ), $this->buyer_query( $buyer_email ) );
		if ( '' === (string) $buyer_email && '' !== (string) $upload_token ) {
			$query['upload_token'] = (string) $upload_token;
		}
		return $this->upload( '/storefront/v1/quote-upload', $query, $bytes );
	}

	/**
	 * Stream one wholesale-application file to TackQuote.
	 *
	 * `POST /storefront/v1/wholesale-upload?form=<slug>&field=<key>&name=<file name>
	 * &buyerEmail=<email>&buyerExternalId=<WP user id>`: signed-in applicants only
	 * (the server answers 401 otherwise). Answers `{uploadId, filename, size, mimeType}`;
	 * the application then sends `{uploadId}` as that field's value.
	 *
	 * @since 1.10.0
	 *
	 * @param string $bytes       File contents.
	 * @param string $name        Sanitised file name.
	 * @param string $slug        Form slug.
	 * @param string $field_key   The file field's key.
	 * @param string $buyer_email Trusted account email.
	 * @return array|WP_Error
	 */
	public function upload_wholesale_file( $bytes, $name, $slug, $field_key, $buyer_email ) {
		$query = array_merge(
			array(
				'form'  => (string) $slug,
				'field' => (string) $field_key,
				'name'  => (string) $name,
			),
			$this->buyer_query( $buyer_email )
		);
		return $this->upload( '/storefront/v1/wholesale-upload', $query, $bytes );
	}

	/**
	 * Submit a wholesale application through the shared storefront route, which
	 * CLAIMS the files its values name.
	 *
	 * `POST /storefront/v1/wholesale-signup/<slug>?buyerEmail=&buyerExternalId=`
	 * with `{values}`; a file field's value is `{uploadId}`. Used only when the
	 * application carries files: the legacy route records the same applicant but
	 * cannot claim uploads.
	 *
	 * @since 1.10.0
	 *
	 * @param string $slug        Form slug.
	 * @param array  $values      Answers keyed by field key.
	 * @param string $buyer_email Trusted account email.
	 * @return array|WP_Error `{id, status, message}`.
	 */
	public function submit_wholesale_signup( $slug, array $values, $buyer_email ) {
		$query = $this->buyer_query( $buyer_email );
		return $this->request(
			'POST',
			'/storefront/v1/wholesale-signup/' . rawurlencode( (string) $slug ) . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
			array( 'values' => (object) $values ),
			self::INTERACTIVE_TIMEOUT,
			array( 'Authorization' => null )
		);
	}

	/**
	 * POST raw bytes to an upload route.
	 *
	 * @param string $route Route path.
	 * @param array  $query Query parameters.
	 * @param string $bytes File contents.
	 * @return array|WP_Error
	 */
	private function upload( $route, array $query, $bytes ) {
		return $this->request(
			'POST',
			$route . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
			(string) $bytes,
			self::UPLOAD_TIMEOUT,
			array(
				// The key in X-Api-Key ONLY: v1 refuses a second credential.
				'Authorization' => null,
				'Content-Type'  => 'application/octet-stream',
			)
		);
	}

	/**
	 * The seller's registration policy, which decides what the storefront form must render:
	 * whether companies or individuals are allowed, which company details are mandatory, and
	 * the seller's own custom questions.
	 *
	 * Cached, because this is fetched on every front-end page view that renders the button
	 * and the answer changes only when a seller edits their settings. Two different TTLs on
	 * purpose:
	 *
	 *   success  15 minutes — long enough to be cheap, short enough that a policy change
	 *                        shows up without anyone clearing caches.
	 *   failure  60 seconds — a short NEGATIVE cache. Without it, an API that is down turns
	 *                        every page view into a blocking HTTP call with the full timeout,
	 *                        and the storefront crawls. Caching the failure briefly keeps the
	 *                        page fast while still recovering quickly.
	 *
	 * Returns null on failure rather than throwing: the caller falls back to a minimal form
	 * so a quote can still be requested when Tack is unreachable.
	 *
	 * @param bool $force Bypass the cache (used by the settings screen's test button).
	 * @return array|null
	 */
	public function get_registration_config( $force = false ) {
		$key = 'tack_quotes_registration_config';

		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			// A cached failure is stored as the string 'unavailable' so it is
			// distinguishable from "nothing cached yet" — an empty array would not be.
			if ( 'unavailable' === $cached ) {
				return null;
			}
		}

		// Fetched while rendering a storefront page, so it uses the interactive timeout: a slow
		// TackQuote must not turn every uncached page view into a 20s wait. The negative cache
		// below is the other half of that.
		$result = $this->request( 'GET', '/integrations/woocommerce/registration-config', null, self::INTERACTIVE_TIMEOUT );

		if ( is_wp_error( $result ) || ! is_array( $result ) || empty( $result ) ) {
			set_transient( $key, 'unavailable', 60 );
			return null;
		}

		set_transient( $key, $result, 15 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * The seller-designed quote request form (1.12.0).
	 *
	 * `GET /storefront/v1/quote-form?locale=<BCP 47>` with the key in `X-Api-Key` only
	 * (v1 refuses a second credential), scope `storefront:read`. Answers
	 * `{id, slug, versionId, fields, calendar?}`: `versionId` null means TackQuote's
	 * built-in default form. Interactive timeout: it can run while a page renders;
	 * the caller caches it (Tack_Quote_Form).
	 *
	 * @param string $locale BCP 47 tag, for the seller's translated labels.
	 * @return array|WP_Error
	 */
	public function get_quote_form( $locale ) {
		return $this->request(
			'GET',
			'/storefront/v1/quote-form?' . http_build_query( array( 'locale' => (string) $locale ), '', '&', PHP_QUERY_RFC3986 ),
			null,
			self::INTERACTIVE_TIMEOUT,
			array( 'Authorization' => null )
		);
	}

	/**
	 * The fields an answer refuses, by their path in the request ("lineItems.0.name").
	 *
	 * Such an answer has a list for a `message`. An older TackQuote sends only that
	 * list, where each text starts with the path.
	 *
	 * @param array $data The decoded answer.
	 * @return string[] Empty when the message is a sentence written for people.
	 */
	private static function refused_fields( array $data ) {
		$fields = array();
		foreach ( isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array() as $field ) {
			$fields[] = is_array( $field ) && isset( $field['field'] ) && is_string( $field['field'] ) ? $field['field'] : '';
		}
		if ( empty( $fields ) && isset( $data['message'] ) && is_array( $data['message'] ) ) {
			foreach ( $data['message'] as $text ) {
				$fields[] = is_string( $text ) ? explode( ' ', $text )[0] : '';
			}
		}
		return $fields;
	}

	/**
	 * Create a quote request from cart/product line items.
	 *
	 * Uses the interactive timeout: this runs inside an admin-ajax request the shopper is
	 * watching a spinner for, and every second of it is a PHP worker held open by an
	 * endpoint any visitor can call.
	 *
	 * @param array $payload {buyerEmail, note, lineItems:[{sku,name,quantity,unitPrice}]}.
	 * @return array|WP_Error Response — expected to include a portalUrl/quoteUrl.
	 */
	public function create_quote_request( $payload ) {
		return $this->request( 'POST', '/integrations/woocommerce/quote-requests', $payload, self::INTERACTIVE_TIMEOUT );
	}

	/**
	 * Push a WooCommerce order to Tack.
	 *
	 * Keeps the full timeout: this runs on a background Action Scheduler request, never
	 * inside a customer's checkout, so waiting is cheap and giving up early is not.
	 *
	 * @param array  $order_payload    Normalized order data.
	 * @param string $idempotency_key  Optional key echoed as an Idempotency-Key header.
	 * @return array|WP_Error
	 */
	public function sync_order( $order_payload, $idempotency_key = '' ) {
		$headers = '' !== (string) $idempotency_key
			? array( 'Idempotency-Key' => (string) $idempotency_key )
			: array();
		return $this->request( 'POST', '/integrations/woocommerce/order-sync', $order_payload, self::DEFAULT_TIMEOUT, $headers );
	}

	/**
	 * Exchange a single-use store checkout token for the accepted quote's cart.
	 *
	 * `GET /integrations/woocommerce/quote-checkout/<token>` (scope `quotes:write`):
	 * 200 `{quoteRef, quoteNumber, currency, buyerEmail, poNumber?, goodsTotal,
	 * lines: [{wooProductId, wooVariationId?, sku, name, quantity, unitPrice,
	 * lineTotal}]}`, 404 unknown token, 410 used, expired or no longer valid.
	 * Only the token (in the path) and the store's key are sent.
	 *
	 * Called once per token and NEVER retried: TackQuote spends the token on the
	 * first exchange that passes its checks, so a second attempt can only fail.
	 *
	 * @since 1.10.0
	 *
	 * @param string $token Token from the checkout link (shape already checked).
	 * @return array|WP_Error
	 */
	public function exchange_quote_checkout( $token ) {
		return $this->request( 'GET', '/integrations/woocommerce/quote-checkout/' . rawurlencode( (string) $token ), null, self::INTERACTIVE_TIMEOUT );
	}

	/**
	 * Transient holding the cached wholesale-form definitions, keyed by form slug.
	 *
	 * One transient for every slug (rather than one per slug) so uninstall.php can
	 * delete it by name without a LIKE query against wp_options.
	 */
	const FORM_CACHE_TRANSIENT = 'tack_quotes_wholesale_form_cache';

	/**
	 * Transient set when the server answered 404 for `/storefront/v1/*`.
	 *
	 * An older self-hosted TackQuote has no v1 storefront routes. Remembering the
	 * 404 for an hour keeps a page view at one request instead of two.
	 */
	const V1_MISSING_TRANSIENT = 'tack_quotes_storefront_v1_missing';

	/**
	 * The seller's wholesale application form: its fields, name and success copy.
	 *
	 * `GET /integrations/woocommerce/wholesale-form?slug=`. Fetched while rendering a
	 * storefront page, so it uses the interactive timeout and the same two-TTL cache
	 * as `get_registration_config()`: a success is kept for 5 minutes, a failure for
	 * 60 seconds so an outage does not turn every page view into a timeout.
	 *
	 * @param string $slug  Form slug (Forms in the left menu in TackQuote).
	 * @param bool   $force Bypass the cache.
	 * @return array|WP_Error The form definition (`fields`, `name`, `description`,
	 *                        `successMessage`), or a WP_Error naming why not.
	 */
	public function get_wholesale_form( $slug, $force = false ) {
		$slug = (string) $slug;
		if ( '' === $slug ) {
			return new WP_Error( 'tack_form_slug', __( 'No wholesale form slug is configured.', 'tackquote' ) );
		}

		$cache = get_transient( self::FORM_CACHE_TRANSIENT );
		$cache = is_array( $cache ) ? $cache : array();
		if ( ! $force && isset( $cache[ $slug ] ) && is_array( $cache[ $slug ] ) ) {
			$entry = $cache[ $slug ];
			if ( isset( $entry['until'] ) && (int) $entry['until'] > time() ) {
				if ( isset( $entry['form'] ) && is_array( $entry['form'] ) ) {
					return $entry['form'];
				}
				// A cached FAILURE: distinguishable from "nothing cached" by the entry
				// existing with no form in it. It keeps the HTTP status, so a cached 404
				// still reads as "no form has this slug".
				return new WP_Error( 'tack_form_unavailable', __( 'The application form is not available right now.', 'tackquote' ), array( 'status' => isset( $entry['status'] ) ? (int) $entry['status'] : 0 ) );
			}
		}

		$result = $this->request(
			'GET',
			'/integrations/woocommerce/wholesale-form?slug=' . rawurlencode( $slug ),
			null,
			self::INTERACTIVE_TIMEOUT
		);

		if ( is_wp_error( $result ) || ! is_array( $result ) || empty( $result['fields'] ) || ! is_array( $result['fields'] ) ) {
			$cache[ $slug ] = array(
				'until'  => time() + 60,
				'status' => is_wp_error( $result ) ? self::status_of( $result ) : 0,
			);
			set_transient( self::FORM_CACHE_TRANSIENT, $cache, 15 * MINUTE_IN_SECONDS );
			return is_wp_error( $result )
				? $result
				: new WP_Error( 'tack_form_unavailable', __( 'The application form is not available right now.', 'tackquote' ), array( 'status' => 0 ) );
		}

		$cache[ $slug ] = array(
			'until' => time() + 5 * MINUTE_IN_SECONDS,
			'form'  => $result,
		);
		set_transient( self::FORM_CACHE_TRANSIENT, $cache, 15 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Submit a wholesale application.
	 *
	 * `POST /integrations/woocommerce/wholesale-form/submit?slug=`, scope `buyers:write`.
	 * Interactive timeout: a shopper is waiting on this request. Never queued and
	 * never retried here: a 429 is reported back so the shopper can try again, since
	 * re-sending an application on their behalf later is not what they asked for.
	 *
	 * @param string $slug            Form slug.
	 * @param array  $values          Answers keyed by field key, in the shapes
	 *                                TackQuote's form schema validates.
	 * @param string $woo_customer_id WooCommerce customer id when signed in, else ''.
	 * @return array|WP_Error `{id, status, message}`.
	 */
	public function submit_wholesale_form( $slug, array $values, $woo_customer_id = '' ) {
		$body = array( 'values' => (object) $values );
		if ( '' !== (string) $woo_customer_id ) {
			$body['wooCustomerId'] = (string) $woo_customer_id;
		}
		return $this->request(
			'POST',
			'/integrations/woocommerce/wholesale-form/submit?slug=' . rawurlencode( (string) $slug ),
			$body,
			self::INTERACTIVE_TIMEOUT
		);
	}

	/**
	 * Submit a net-terms (credit) application for a signed-in customer.
	 *
	 * Scope `buyers:write` on both routes. The body is
	 * TackQuote's credit-application request; the caller has already validated it against the
	 * same bounds. Two routes, tried in this order:
	 *
	 *   1. `POST /storefront/v1/credit-application?buyerEmail=&buyerExternalId=`.
	 *      The applicant is the ASSERTED identity in the query (the account email
	 *      and the WordPress user id), never a body field: the DTO validates with
	 *      `forbidNonWhitelisted`, so an extra body key is a 400. This route also
	 *      notifies the seller's reviewers.
	 *   2. The legacy `POST /integrations/woocommerce/credit-application`, only when
	 *      route 1 answers 404 (a server without v1 routes) or 501 (the workspace has
	 *      no active WooCommerce connection, which an asserted applicant needs). It
	 *      carries no user id: an older server has nowhere to put one.
	 *
	 * Never queued and never retried: a person is waiting on the answer.
	 *
	 * @param array $payload legalBusinessName, contactEmail, contactPhone, taxId,
	 *                       billingAddress, requestedLimit, requestedTermsDays,
	 *                       tradeReferences, notes.
	 * @return array|WP_Error `{status: received|already_pending, applicationId, linkedToBuyer}`.
	 */
	public function submit_credit_application( array $payload ) {
		$email = isset( $payload['contactEmail'] ) ? (string) $payload['contactEmail'] : '';
		if ( '' !== $email && ! get_transient( self::V1_MISSING_TRANSIENT ) ) {
			$result = $this->request(
				'POST',
				'/storefront/v1/credit-application?' . http_build_query( $this->buyer_query( $email ), '', '&', PHP_QUERY_RFC3986 ),
				$payload,
				self::INTERACTIVE_TIMEOUT,
				array( 'Authorization' => null )
			);
			$status = is_wp_error( $result ) ? self::error_status( $result ) : 0;
			if ( 404 === $status ) {
				set_transient( self::V1_MISSING_TRANSIENT, 1, HOUR_IN_SECONDS );
			}
			if ( 404 !== $status && 501 !== $status ) {
				return $result;
			}
		}
		return $this->request( 'POST', '/integrations/woocommerce/credit-application', $payload, self::INTERACTIVE_TIMEOUT );
	}

	/**
	 * The signed-in buyer's own wholesale unit price for one SKU, through the
	 * shared storefront contract.
	 *
	 * `GET /storefront/v1/wholesale-price?sku=&quantity=&buyerEmail=` answers
	 * `WholesalePriceResult`: `{status: priced, unitPrice, currency, quantity,
	 * accountSpecific}`, or a status carrying no price (`anonymous`, `unlinked`,
	 * `unpriced`, a currency mismatch). null when the server has no v1 routes, so
	 * the caller keeps the legacy `/storefront-pricing/resolve` answer.
	 *
	 * @param string $sku         Product SKU.
	 * @param int    $quantity    Quantity to price.
	 * @param string $buyer_email Signed-in buyer's email.
	 * @return array|WP_Error|null
	 */
	public function get_wholesale_price( $sku, $quantity, $buyer_email ) {
		$query = array(
			'sku'      => (string) $sku,
			'quantity' => (string) max( 1, (int) $quantity ),
		);
		// Display only (the product page label): cached per customer and currency for
		// a minute; never while the cart or checkout is priced (Tack_Storefront_Cache).
		return Tack_Storefront_Cache::remember(
			'wholesale-price',
			$query,
			$buyer_email,
			function () use ( $query, $buyer_email ) {
				return $this->storefront_v1_get( 'wholesale-price', $query, $buyer_email );
			}
		);
	}

	/**
	 * Quantity-break ladder for one SKU through the shared storefront contract.
	 *
	 * `GET /storefront/v1/quantity-breaks?sku=&buyerEmail=` answers
	 * `QuantityBreakResult`: `{status: priced, currency, accountSpecific,
	 * rows: [{minQty, unitPrice, accountSpecific}]}`, or a status that carries no
	 * ladder (`anonymous`, `unlinked`, `unpriced`). Returns null when the server has
	 * no v1 routes (HTTP 404 — an older self-hosted TackQuote), so the caller can
	 * fall back to probing the legacy `/storefront-pricing/resolve` route.
	 *
	 * @param string $sku         Product SKU.
	 * @param string $buyer_email Signed-in buyer's email, or '' for anonymous.
	 * @return array|WP_Error|null The result, a WP_Error, or null when v1 is absent.
	 */
	public function get_quantity_breaks( $sku, $buyer_email = '' ) {
		$query = array( 'sku' => (string) $sku );
		return Tack_Storefront_Cache::remember(
			'quantity-breaks',
			$query,
			$buyer_email,
			function () use ( $query, $buyer_email ) {
				return $this->storefront_v1_get( 'quantity-breaks', $query, $buyer_email );
			}
		);
	}

	/**
	 * Order-limit notice for one SKU through the shared storefront contract.
	 *
	 * `GET /storefront/v1/order-limits?sku=&buyerEmail=` answers
	 * `OrderLimitsNoticeResult`: `{status: limited, accountSpecific, limits:
	 * [{limitType, sku, min, max, currency, message}]}` or `{status: none}`. A newer server adds
	 * `cartRules: [{limitType, min, max, currency, message, group, wholeProduct}]`, every rule a
	 * cart must keep; the SKUs answered with one `group` are added up.
	 * Falls back to the legacy `/storefront-b2b/order-limits` route, which answers the
	 * same shape, when v1 is absent.
	 *
	 * @param string $sku         Product SKU.
	 * @param string $buyer_email Signed-in buyer's email, or ''.
	 * @return array|WP_Error
	 */
	public function get_order_limits( $sku, $buyer_email = '' ) {
		// Cached for the product page notice; the cart check and add-to-cart
		// validation that ENFORCE a limit always ask afresh (Tack_Storefront_Cache).
		return Tack_Storefront_Cache::remember(
			'order-limits',
			array( 'sku' => (string) $sku ),
			$buyer_email,
			function () use ( $sku, $buyer_email ) {
				return $this->fetch_order_limits( $sku, $buyer_email );
			}
		);
	}

	/**
	 * `get_order_limits()` without the cache.
	 *
	 * @param string $sku         Product SKU.
	 * @param string $buyer_email Signed-in buyer's email, or ''.
	 * @return array|WP_Error
	 */
	private function fetch_order_limits( $sku, $buyer_email ) {
		$query  = array( 'sku' => (string) $sku );
		$result = $this->storefront_v1_get( 'order-limits', $query, $buyer_email );
		if ( null !== $result ) {
			return $result;
		}
		if ( '' !== (string) $buyer_email ) {
			$query['buyerEmail'] = (string) $buyer_email;
		}
		return $this->request( 'GET', '/storefront-b2b/order-limits?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), null, self::INTERACTIVE_TIMEOUT );
	}

	/**
	 * The buyer's group through the shared storefront contract.
	 *
	 * `GET /storefront/v1/buyer-group?buyerEmail=` answers `BuyerGroupResult`:
	 * `{status: grouped, name, code}`, `none`, `anonymous` or `unlinked`. Falls back
	 * to the legacy `/storefront-b2b/buyer-group` route (same shape) when v1 is absent.
	 *
	 * @param string $buyer_email Signed-in buyer's email.
	 * @return array|WP_Error
	 */
	public function get_buyer_group( $buyer_email ) {
		// Asked twice per page view before (the badge and the tax-exemption check).
		// The tax exemption is decided while the cart is priced, where the cache
		// always stands aside (Tack_Storefront_Cache).
		return Tack_Storefront_Cache::remember(
			'buyer-group',
			array(),
			$buyer_email,
			function () use ( $buyer_email ) {
				return $this->fetch_buyer_group( $buyer_email );
			}
		);
	}

	/**
	 * `get_buyer_group()` without the cache.
	 *
	 * @param string $buyer_email Signed-in buyer's email.
	 * @return array|WP_Error
	 */
	private function fetch_buyer_group( $buyer_email ) {
		$result = $this->storefront_v1_get( 'buyer-group', array(), $buyer_email );
		if ( null !== $result ) {
			return $result;
		}
		return $this->request( 'GET', '/storefront-b2b/buyer-group?buyerEmail=' . rawurlencode( (string) $buyer_email ), null, self::INTERACTIVE_TIMEOUT );
	}

	/**
	 * One `/storefront/v1/{resource}` read, with the 404 memory the fallbacks rely on.
	 *
	 * The buyer is ASSERTED by this server with its secret key (`X-Api-Key` +
	 * `buyerEmail`), which is the trust model every plugin route has: the merchant's
	 * server vouches for who is signed in. No browser credential ever reaches this.
	 *
	 * @param string $route       `quantity-breaks`, `order-limits`, `buyer-group`.
	 * @param array  $query       Query parameters (sku, ...).
	 * @param string $buyer_email Signed-in buyer's email, or '' for anonymous.
	 * @param bool   $remember_missing Whether a 404 marks EVERY v1 route missing for an
	 *                                 hour (the fallbacks rely on it). False for a route
	 *                                 newer than v1 itself (`my-quotes`, 1.19.0): a server
	 *                                 that has v1 but not that route must not switch off
	 *                                 price-access and the other v1 reads.
	 * @return array|WP_Error|null null when the server has no v1 routes.
	 */
	private function storefront_v1_get( $route, array $query, $buyer_email, $remember_missing = true ) {
		if ( get_transient( self::V1_MISSING_TRANSIENT ) ) {
			return null;
		}
		$query = array_merge( $query, $this->buyer_query( $buyer_email ) );
		$path  = '/storefront/v1/' . $route;
		if ( ! empty( $query ) ) {
			$path .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		// The key in X-Api-Key ONLY: v1 refuses a second credential (see request()).
		$result = $this->request( 'GET', $path, null, self::INTERACTIVE_TIMEOUT, array( 'Authorization' => null ) );
		if ( $remember_missing && is_wp_error( $result ) && 404 === self::error_status( $result ) ) {
			set_transient( self::V1_MISSING_TRANSIENT, 1, HOUR_IN_SECONDS );
			return null;
		}
		return $result;
	}

	/**
	 * The asserted-buyer query parameters for a `/storefront/v1/*` call.
	 *
	 * `buyerEmail` when there is one. `buyerExternalId` — the WordPress user id,
	 * digits only — only beside an email AND only while a customer is signed in,
	 * so a guest never sends one and an id never travels without the email it
	 * belongs to (the server ignores a lone id). A server older than
	 * that ignores the parameter.
	 *
	 * @param string $buyer_email Signed-in buyer's email, or ''.
	 * @return array<string,string>
	 */
	private function buyer_query( $buyer_email ) {
		$buyer_email = (string) $buyer_email;
		if ( '' === $buyer_email ) {
			return array();
		}
		$query   = array( 'buyerEmail' => $buyer_email );
		$user_id = is_user_logged_in() ? (int) get_current_user_id() : 0;
		if ( $user_id > 0 ) {
			$query['buyerExternalId'] = (string) $user_id;
		}
		return $query;
	}

	/**
	 * Has TackQuote approved the signed-in buyer's wholesale application?
	 *
	 * `GET /storefront/v1/price-access?buyerEmail=&buyerExternalId=` answers
	 * `PriceAccessResult`: `{status: anonymous}`, `{status: unlinked}` or
	 * `{status: linked, wholesaleApproved}`. There is
	 * no legacy route to fall back to, so a server without v1 routes is an error here:
	 * the price gate that calls this fails CLOSED on any error.
	 *
	 * @since 1.10.0
	 *
	 * @param string $buyer_email Signed-in buyer's (trusted) email.
	 * @return array|WP_Error
	 */
	public function get_price_access( $buyer_email ) {
		$result = $this->storefront_v1_get( 'price-access', array(), $buyer_email );
		if ( null === $result ) {
			return new WP_Error( 'tack_v1_missing', __( 'This TackQuote server has no storefront price-access route.', 'tackquote' ), array( 'status' => 404 ) );
		}
		return $result;
	}

	/**
	 * The signed-in buyer's OWN net-terms standing.
	 *
	 * `GET /storefront/v1/net-terms?buyerEmail=&buyerExternalId=` answers
	 * `NetTermsResult`:
	 * `{status: anonymous}`, `{status: unlinked, reason}` or `{status: standing,
	 * state, application, account: {status, termsDays, creditLimit, currency} | null}`
	 * There is no legacy route, so a server without v1
	 * routes is an error: the net-terms gateway that calls this fails CLOSED on any
	 * error and is hidden.
	 *
	 * @since 1.10.0
	 *
	 * @param string $buyer_email Signed-in buyer's (trusted) email.
	 * @return array|WP_Error
	 */
	public function get_net_terms( $buyer_email ) {
		$result = $this->storefront_v1_get( 'net-terms', array(), $buyer_email );
		if ( null === $result ) {
			return new WP_Error( 'tack_v1_missing', __( 'This TackQuote server has no storefront net-terms route.', 'tackquote' ), array( 'status' => 404 ) );
		}
		return $result;
	}

	/**
	 * The signed-in buyer's OWN quotes, newest first (1.19.0, the My Account "Quotes" tab).
	 *
	 * `GET /storefront/v1/my-quotes?limit=&cursor=&locale=&buyerEmail=&buyerExternalId=`
	 * (API key scope `storefront:read`, which every Connect-minted key holds) answers `{status: listed, quotes, nextCursor}`,
	 * `{status: anonymous}` or `{status: unlinked}`. Never cached: the answer belongs to
	 * one customer. A server without v1 routes is an error, and the tab fails closed.
	 *
	 * @since 1.19.0
	 *
	 * @param string $buyer_email Signed-in buyer's (trusted) email.
	 * @param string $cursor      TackQuote's opaque cursor, '' for the first page.
	 * @param int    $limit       Rows per page (TackQuote allows 1-50).
	 * @param string $locale      BCP 47 tag for the formatted totals, '' for none.
	 * @return array|WP_Error
	 */
	public function get_my_quotes( $buyer_email, $cursor = '', $limit = 20, $locale = '' ) {
		$query = array( 'limit' => (string) max( 1, min( 50, (int) $limit ) ) );
		if ( '' !== (string) $cursor ) {
			$query['cursor'] = (string) $cursor;
		}
		if ( '' !== (string) $locale ) {
			$query['locale'] = substr( (string) $locale, 0, 35 );
		}
		// A 404 here disables only this tab: it is a WP_Error (the tab fails closed) and
		// is NOT remembered in V1_MISSING_TRANSIENT, so price-access and the other v1
		// reads keep working on a server that predates `my-quotes`.
		$result = $this->storefront_v1_get( 'my-quotes', $query, $buyer_email, false );
		if ( null === $result ) {
			return new WP_Error( 'tack_v1_missing', __( 'This TackQuote server has no storefront my-quotes route.', 'tackquote' ), array( 'status' => 404 ) );
		}
		return $result;
	}

	/**
	 * The HTTP status a WP_Error from request() carries, or 0 for a transport failure.
	 *
	 * @param WP_Error $error The failure.
	 * @return int
	 */
	private static function error_status( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Decodes like json_decode( $json, true ), except that a `"rules": {}` stays an object.
	 *
	 * A form condition's group is `{match, rules: [...]}`, and the TackQuote server tests
	 * `Array.isArray(rules)`: `rules: {}` is NOT a group there, so the field it guards is
	 * hidden. json_decode( ..., true ) turns `{}` and `[]` into the same empty array, which
	 * Tack_Show_When then read as an empty group (every() of nothing: shown), and which
	 * wp_json_encode() wrote back to the page script as `[]`. Keeping that one empty object
	 * as a stdClass keeps it "not a list" on both sides. Only an EMPTY object under the key
	 * `rules` is kept; every other value decodes exactly as before (stdClass to array, at
	 * every depth), so no other reader sees a change. Not reachable through the server's own
	 * validation (it never stores `rules: {}`); a hand-edited definition can carry it.
	 *
	 * @param string $json The body.
	 * @return mixed The decoded value, or null when it is not JSON.
	 */
	public static function decode_json( $json ) {
		return self::arrays_keeping_empty_rules( json_decode( (string) $json, false ) );
	}

	/**
	 * Converts a json_decode()d object tree to arrays, keeping an empty `rules` object.
	 *
	 * @param mixed $value The decoded value.
	 * @return mixed
	 */
	private static function arrays_keeping_empty_rules( $value ) {
		if ( $value instanceof stdClass ) {
			$value = get_object_vars( $value );
			$out   = array();
			foreach ( $value as $key => $item ) {
				$out[ $key ] = 'rules' === $key && $item instanceof stdClass && array() === get_object_vars( $item )
					? new stdClass()
					: self::arrays_keeping_empty_rules( $item );
			}
			return $out;
		}
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'arrays_keeping_empty_rules' ), $value );
		}
		return $value;
	}
}
