<?php
/**
 * Regression tests for the plugin's admin entry point.
 *
 * Run: php tests/run.php   (no PHPUnit, no WordPress required)
 */

require __DIR__ . '/wp-stubs.php';
// The application-form and checkout-link limits (1.10.0 standards audit) are switched off
// for every suite that is not about them; standards-audit-test.php switches them back on.
tack_test_without_rate_limits();
// The 1.14.0 storefront cache is switched off for every suite but its own
// (storefront-cache-test.php), so their request counts keep meaning what they say.
$GLOBALS['TACK_PERSISTENT_FILTERS']['tackquote_storefront_cache_ttl'] = array(
	function () {
		return 0;
	},
);

define( 'ABSPATH', '/' );
define( 'TACK_QUOTES_FILE', dirname( __DIR__ ) . '/tackquote.php' );
define( 'TACK_QUOTES_DIR', dirname( __DIR__ ) . '/' );
define( 'TACK_QUOTES_URL', 'https://shop.example/wp-content/plugins/tackquote/' );
define( 'TACK_QUOTES_VERSION', 'test' );

require TACK_QUOTES_DIR . 'includes/class-tack-settings.php';
require TACK_QUOTES_DIR . 'includes/class-tack-connect.php';
require TACK_QUOTES_DIR . 'includes/class-tack-quotes.php';

$failures = 0;
function check( $label, $condition, $detail = '' ) {
	global $failures;
	// Each check stands for its own page request; "TackQuote gave no answer" lasts one.
	Tack_Api_Client::$no_answer = null;
	if ( $condition ) {
		echo "  PASS  $label\n";
		return;
	}
	$failures++;
	echo "  FAIL  $label" . ( $detail ? "\n        $detail" : '' ) . "\n";
}

// Register the menu exactly as WordPress would on `admin_menu`.
$settings = new Tack_Settings();
$settings->add_menu();
$registered = $GLOBALS['TACK_REGISTERED_PAGES'];

check( 'the plugin registers exactly one admin page', 1 === count( $registered ),
	'registered: ' . implode( ', ', array_keys( $registered ) ) );

// Build the Plugins-screen "Settings" link exactly as WordPress would.
$reflection = new ReflectionClass( 'Tack_Quotes' );
$plugin     = $reflection->newInstanceWithoutConstructor();
$links      = $plugin->action_links( array() );

check( 'action_links returns a link', ! empty( $links ) && is_string( $links[0] ) );

preg_match( '/[?&]page=([^"\'&]+)/', $links[0], $m );
$linked = isset( $m[1] ) ? urldecode( $m[1] ) : '(none)';

/*
 * THE REGRESSION. The Settings link once carried a hardcoded 'tack-quotes'
 * while the menu registered 'tackquote-for-woocommerce'. Clicking Settings
 * landed on an unregistered page, and WordPress reported
 * "Sorry, you are not allowed to access this page." — which reads as a
 * capability bug and is not one. Derive the slug from the constant instead.
 */
check(
	'the Settings link points at a REGISTERED admin page',
	array_key_exists( $linked, $registered ),
	"link slug '$linked' is not among registered: " . implode( ', ', array_keys( $registered ) )
);

check(
	'the Settings link slug equals Tack_Settings::PAGE_SLUG',
	$linked === Tack_Settings::PAGE_SLUG,
	"link '$linked' vs constant '" . Tack_Settings::PAGE_SLUG . "'"
);

// 1.13.0 (owner decision): TackQuote is its own top-level menu again, as in 1.12.0, with
// Dashboard first and Settings (the tabs inside). Everything needs manage_woocommerce; the
// API key itself stays behind manage_options (Tack_Settings::tab_capability()).
$tack_menu = $GLOBALS['TACK_MENUS'][ Tack_Settings::PAGE_SLUG ] ?? array();
check( 'top-level TackQuote menu, for manage_woocommerce', 'manage_woocommerce' === ( $tack_menu['cap'] ?? null ) && 'manage_woocommerce' === ( $registered[ Tack_Settings::PAGE_SLUG ] ?? null ) );
check( '...with the 1.12.0 icon and position, and a page title (D2: admin-header.php never gets null)', Tack_Settings::MENU_ICON === ( $tack_menu['icon'] ?? null ) && 56 === ( $tack_menu['position'] ?? null ) && '' !== trim( (string) ( $tack_menu['page_title'] ?? '' ) ) );
$tack_sub = array();
foreach ( $GLOBALS['TACK_SUBMENUS'] as $tack_item ) {
	$tack_sub[ $tack_item['slug'] ] = $tack_item;
}
check( '...its own item is "Settings" (same slug, the tabs inside), with a page title', Tack_Settings::PAGE_SLUG === ( $tack_sub[ Tack_Settings::PAGE_SLUG ]['parent'] ?? null ) && 'Settings' === ( $tack_sub[ Tack_Settings::PAGE_SLUG ]['menu_title'] ?? null ) && '' !== trim( (string) ( $tack_sub[ Tack_Settings::PAGE_SLUG ]['page_title'] ?? '' ) ) && 'manage_woocommerce' === ( $tack_sub[ Tack_Settings::PAGE_SLUG ]['cap'] ?? null ) );
check( '...and nothing under WooCommerce any more', ! in_array( 'woocommerce', array_column( $GLOBALS['TACK_SUBMENUS'], 'parent' ), true ) );
$GLOBALS['TACK_HOOKS'] = array();
$settings->init();
// Fable 💭: the dashboard's tab bar is styled (tack-admin.css, stylesheet only) and the
// settings page refuses with a real 403.
// The dashboard's hook suffix is what add_submenu_page() answered (core prefixes it with
// sanitize_title() of the translated menu title), never a literal.
$GLOBALS['TACK_SUBMENU_HOOK'][ Tack_Embed_Admin::PAGE_SLUG ] = 'tackquote-de_page_tackquote-dashboard';
( new Tack_Embed_Admin() )->add_menu();
unset( $GLOBALS['TACK_SUBMENU_HOOK'] );
$GLOBALS['TACK_ENQUEUED_STYLES'] = array();
$settings->add_menu();
$settings->enqueue_assets( 'tackquote-de_page_tackquote-dashboard' );
check( 'Dashboard: tack-admin.css is enqueued on the hook add_submenu_page() returned (here a translated prefix)', 'tackquote-de_page_tackquote-dashboard' === Tack_Embed_Admin::hook_suffix() && isset( $GLOBALS['TACK_ENQUEUED_STYLES']['tackquote-admin'] ) && ! isset( $GLOBALS['TACK_ENQUEUED_STYLES']['wp-color-picker'] ) );
$GLOBALS['TACK_ENQUEUED_STYLES'] = array();
$settings->enqueue_assets( 'tackquote_page_tackquote-dashboard' );
check( '...not on a guessed literal hook name', array() === $GLOBALS['TACK_ENQUEUED_STYLES'] );
$admin_css = (string) file_get_contents( TACK_QUOTES_DIR . 'assets/css/tack-admin.css' );
check( 'the settings width cap does not apply to the Dashboard (the frame spans the content column)', 1 === preg_match( '/\.tack-admin:not\(\.tackquote-embed\)\s*\{\s*max-width:\s*1180px;\s*\}/', $admin_css ) && 0 === preg_match( '/\.tack-admin\s*\{[^}]*max-width/', $admin_css ) );
check( '...and the dashboard wrap carries the .tack-admin scope its tab rules need', false !== strpos( (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-embed-admin.php' ), '<div class="wrap tackquote-embed tack-admin">' ) );
$GLOBALS['TACK_ENQUEUED_STYLES'] = array();
$settings->enqueue_assets( 'edit.php' );
check( '...and nothing on other screens', array() === $GLOBALS['TACK_ENQUEUED_STYLES'] );
check( 'the settings page dies with response 403', false !== strpos( (string) file_get_contents( TACK_QUOTES_DIR . 'includes/class-tack-settings.php' ), "wp_die( esc_html__( 'You do not have permission to access this page.', 'tackquote' ), '', array( 'response' => 403 ) );" ) );
check( 'D3: no parent_file/submenu_file override and no admin_head removal (WordPress opens the TackQuote menu and marks the item itself)', array() === array_values( array_intersect( array( 'parent_file', 'submenu_file', 'admin_head' ), array_column( $GLOBALS['TACK_HOOKS'], 'hook' ) ) ) );

echo "\n-- quote-only (B2B catalog) mode --\n";
require __DIR__ . '/catalog-mode-test.php';

echo "\n-- order-sync payload contract --\n";
require __DIR__ . '/order-payload-test.php';

// B2B pricing resolved by Tack. Requires the API client, which the pricing class
// takes by injection so no HTTP is ever attempted here.
require_once TACK_QUOTES_DIR . 'includes/class-tack-api-client.php';
require_once TACK_QUOTES_DIR . 'includes/class-tack-tax-basis.php';
require_once TACK_QUOTES_DIR . 'includes/class-tack-wholesale-pricing.php';
// Pricing reads the shared email-trust rule from the notices class.
require_once TACK_QUOTES_DIR . 'includes/class-tack-b2b-notices.php';
require __DIR__ . '/wholesale-pricing-test.php';

// Order limits and the buyer-group badge.
require_once TACK_QUOTES_DIR . 'includes/class-tack-b2b-notices.php';
require __DIR__ . '/b2b-notices-test.php';

// Payment/shipping methods gated by buyer group.
require_once TACK_QUOTES_DIR . 'includes/class-tack-group-restrictions.php';
require __DIR__ . '/group-restrictions-test.php';

// 1.10.0: catalogue visibility, shipping discounts per group, role mirror.
require __DIR__ . '/group-catalog-test.php';

// Wholesale + net-terms application forms, the storefront v1 reads and the
// plugin-version header every request carries.
echo "\n-- storefront forms: wholesale application, net terms, v1 reads, version header --\n";
require_once TACK_QUOTES_DIR . 'includes/class-tack-storefront-forms.php';
require_once TACK_QUOTES_DIR . 'includes/class-tack-tax-exempt.php';
require __DIR__ . '/storefront-forms-test.php';

// 1.19.0: the My Account "Quotes" tab (GET /storefront/v1/my-quotes).
echo "\n-- my quotes: My Account tab --\n";
require __DIR__ . '/my-quotes-test.php';

// The admin surface: how the settings page is grouped, and what a save does to
// rules the merchant already had.
echo "\n-- settings page structure + rule editing --\n";
require __DIR__ . '/settings-page-test.php';

// 1.10.0: one form and one option group per tab; a save never resets another tab.
echo "\n-- settings tabs: per-tab option groups, overview --\n";
require __DIR__ . '/settings-tabs-test.php';

// Order sync stops on a TERMINAL refusal (401/403 from TackQuote) and backs off on 429.
echo "\n-- order-sync gate: terminal 401/403, 429 back-off, admin notice --\n";
require __DIR__ . '/sync-gate-test.php';

// 1.10.0 storefront parity: card/cart buttons, launcher settings, quote page,
// per-product quote-only + Store API hooks, approved-wholesale price gate.
echo "\n-- 1.10.0 storefront parity --\n";
require __DIR__ . '/storefront-parity-test.php';

// Block themes: product-page buttons and order-limit notice on the Add to Cart blocks.
echo "\n-- block-theme product page (render_block_woocommerce/add-to-cart-*) --\n";
require __DIR__ . '/block-theme-buttons-test.php';

// 1.10.0 net-terms payment gateway, its Checkout block integration, the PO field.
echo "\n-- net-terms gateway + Blocks + PO number --\n";
require __DIR__ . '/net-terms-gateway-test.php';

// Bundled translations: generated .mo/.po/JED, the mapping, and the wp.i18n wiring.
echo "\n-- translations (languages/) --\n";
require __DIR__ . '/i18n-test.php';

// 1.10.0 accepted quote -> store checkout link (parity row 10).
echo "\n-- quote checkout link --\n";
require __DIR__ . '/quote-checkout-test.php';

// Tack_Tax_Basis: net TackQuote prices on inclusive / exclusive stores.
require __DIR__ . '/tax-basis-test.php';

// 1.10.0 follow-ups: quote-only variable products keep their variation form; volume table on block themes.
echo "\n-- storefront follow-ups (variation form on quote, volume table on blocks) --\n";
require __DIR__ . '/storefront-followups-test.php';

// 1.10.0 attachments: quote-request files and wholesale-form file fields.
echo "\n-- attachments (quote uploads, wholesale files) --\n";
require __DIR__ . '/attachments-test.php';

// 1.10.0 Add to Cart with Options block, blockified mode: buttons after its form.
echo "\n-- add-to-cart-with-options (blockified) --\n";
require __DIR__ . '/with-options-block-test.php';

// 1.10.0 connection test: only an authenticated ping is "Connected" (defect D1).
echo "\n-- connection test (401/403 rejected, 404 unverified, ping only) --\n";
require __DIR__ . '/connection-test-test.php';

// 1.11.0 Connect with TackQuote: PKCE, signed single-use state, exchange, revoke on remove.
echo "\n-- connect with TackQuote --\n";
require __DIR__ . '/connect-test.php';

// IMPROVEMENTS 1440: the quote buttons switch on after the first successful Connect.
echo "\n-- first-connect defaults --\n";
require __DIR__ . '/first-connect-defaults-test.php';

// 1.10.0 standards audit: email trust on every path, rate limits, quotable products,
// no redirects with the key, uninstall completeness, privacy exporter/eraser.
echo "\n-- standards audit (W7) --\n";
require __DIR__ . '/standards-audit-test.php';

// 1.10.0 theme blend: theme-derived CSS, styling settings, overridable templates, filters.
echo "\n-- theme blend and customisation --\n";
require __DIR__ . '/theme-blend-test.php';

// 1.10.0 final polish: version floors, application refill minimisation, order privacy export.
echo "\n-- final polish (W9) --\n";
require __DIR__ . '/final-polish-test.php';

// E2E attempt 2 defects (lane W11): success message, variation rows, target prices,
// name prefill, missing wholesale form, site URL header.
echo "\n-- E2E attempt 2 fixes (W11) --\n";
require __DIR__ . '/e2e-fixes-test.php';

// 1.10.2 My Account tabs: Net terms shows active terms or a pending application
// instead of the form; Wholesale account prefills names, company and phone.
echo "\n-- My Account tabs: net terms standing, wholesale prefill --\n";
require __DIR__ . '/account-tabs-test.php';

// 1.12.0 storefront: seller-designed quote form, quick order, block grids, Cart block, net terms.
echo "\n-- 1.12.0 storefront (quote form, quick order, block grids, Cart block, net terms) --\n";
require __DIR__ . '/storefront-1120-test.php';

// 1.12.0 catalogue and order sync (WooCommerce REST keys), disconnect stand-down,
// deactivation notice, update notice, GitHub-release updater of the zip build.
echo "\n-- catalogue and order sync, stand-down, lifecycle, updates --\n";
require __DIR__ . '/rest-keys-test.php';

// 1.12.0 TackQuote dashboard (WooCommerce → TackQuote in 1.12.0, TackQuote → Dashboard since 1.13.0).
echo "\n-- embedded dashboard (TackQuote → Dashboard) --\n";
require __DIR__ . '/embed-admin-test.php';

// 1.13.0 "Link my TackQuote account" in one place, started in WordPress (one-click link).
echo "\n-- one-click link (TackQuote → Dashboard, started in WordPress) --\n";
require __DIR__ . '/oneclick-link-test.php';

// 1.12.0 live QA fixes (D1, D2, D4, D7, D8, D10; D3 is in rest-keys-test.php).
echo "\n-- 1.12.0 live QA fixes --\n";
require __DIR__ . '/live-qa-1120-test.php';

// 1.12.0 back office: store profile on the ping, variation keys on quote lines.
echo "\n-- 1.12.0 back office (store profile, variation keys) --\n";
require __DIR__ . '/backoffice-1120-test.php';

// 1.12.0 coding-standards pass: eval-free i18n scan, escaping where markup is echoed,
// the claim handler's own capability and nonce check. Last: it reuses earlier fixtures.
echo "\n-- coding-standards pass (escape late, nonce in scope, no eval) --\n";
require __DIR__ . '/standards-1120-test.php';

echo "\n-- product types: grouped children, Any attributes, own quantity --\n";
require __DIR__ . '/product-types-test.php';

echo "\n-- live QA re-run fixes (address, embed claim, wording, sync on http) --\n";
require __DIR__ . '/live-qa-2-test.php';

echo "\n-- 1.13.0 one place: store settings from TackQuote, one menu, registration questions --\n";
require __DIR__ . '/store-settings-test.php';

// IMPROVEMENTS 1450/1406: a key without the needed scope is named; translated list separators.
echo "\n-- scope refusals --\n";
require __DIR__ . '/scope-refusal-test.php';

// 1.13.1: the signed-in requester's WordPress user id, to a `requester_identity` server.
require __DIR__ . '/requester-identity-1131-test.php';

// 1.18.0: storefront quote rules from TackQuote (category, company, buyer group).
echo "\n-- quote rules --\n";
require __DIR__ . '/quote-rules-test.php';

// 1.14.0: storefront lookups cached per customer and currency, never at checkout.
require __DIR__ . '/storefront-cache-test.php';

// 1.16.0: the optional "Why are you deactivating?" question, carried by the deactivation
// notice to a `lifecycle_feedback` server. Last, because it signs in user 7.
echo "\n-- deactivation question (lifecycle_feedback) --\n";
require_once TACK_QUOTES_DIR . 'includes/class-tack-lifecycle.php';
require __DIR__ . '/lifecycle-feedback-test.php';

// 1.17.0: TackQuote General forms embedded in an iframe (shortcode, block, list).
echo "\n-- General forms embed (link checks, iframe, listener, list) --\n";
require __DIR__ . '/general-forms-test.php';

// 1.17.2: WordPress 7.2 (jQuery Migrate 3.6.0) and PHP 8.6 (finfo_close deprecation).
echo "\n-- WordPress 7.2 / PHP 8.6 readiness --\n";
require __DIR__ . '/wp72-php86-test.php';

// 1.17.4: the wholesale / net-terms form stylesheet (scoped, versioned, only on form pages) and inline field errors.
echo "\n-- Wholesale form stylesheet + inline field errors --\n";
require __DIR__ . '/wholesale-form-css-test.php';

// 1.20.0: TackQuote `showWhen` conditions, against a fixture generated from TackQuote's evaluator.
echo "\n-- showWhen conditions (parity with TackQuote form-conditions.ts) --\n";
require __DIR__ . '/show-when-parity-test.php';

// 1.21.0: the size and colour grid, and the cart priced as one order.
echo "\n-- size and colour grid + whole-cart prices --\n";
require __DIR__ . '/option-grid-test.php';

// 1.20.1: cached form definitions are forgotten when the plugin version changes.
echo "\n-- Form definition caches cleared on update --\n";
require __DIR__ . '/version-cache-clear-test.php';

echo $failures ? "\n$failures failure(s)\n" : "\nAll checks passed\n";
exit( $failures ? 1 : 0 );
