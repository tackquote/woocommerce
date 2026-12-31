<?php
/**
 * Breaks the size grid and the whole-cart prices on purpose, one rule at a time, in a COPY
 * of the plugin, and fails when tests/run.php does not notice. Not part of CI (minutes).
 *
 * Usage: php tests/mutation/option-grid.php [name ...]
 *
 * @package TackQuotes
 */

// phpcs:disable -- a test tool, not plugin code.

$root = dirname( __DIR__, 2 );
$copy = sys_get_temp_dir() . '/tack-mutation';
$grid = 'includes/class-tack-option-grid.php';
$cart = 'includes/class-tack-wholesale-pricing.php';

$mutants = array(
	'visitor-prices'  => array( $grid, "'yes' === get_option( self::OPTION_VISITOR_PRICES, 'yes' )", 'true' ),
	'store-hides'     => array( $grid, '&& ! Tack_Quick_Order::prices_hidden()', '' ),
	'account-sign'    => array( $grid, "unset( \$cell['unitPrice'], \$cell['accountPrice'] );", '' ),
	'breaks-shown'    => array( $grid, "unset( \$grid['breaks'] );", '' ),
	'outage-price'    => array( $grid, "signed-in buyer too.\n			\$answer = array();", "signed-in buyer too.\n			return null;" ),
	'outage-cart'     => array( $cart, "'storefront-pricing cart failed: ' . \$response->get_error_message() );\n			return array();", "'' );\n			return array_fill_keys( array_keys( \$units ), 1.0 );" ),
	'one-sentence'    => array( $grid, "! in_array( \$problem['id'], \$judged, true )", 'true' ),
	'shared-stock'    => array( $grid, "( isset( \$needed[ \$holder ] ) ? \$needed[ \$holder ] : 0 ) + \$units", '$units' ),
	'cart-stock'      => array( $grid, "+ ( isset( \$in_cart[ \$id ] ) ? \$in_cart[ \$id ] : 0 )", '' ),
	'quote-line-grid' => array( $grid, '! Tack_Quote_Checkout::is_quote_item( $item )', 'true' ),
	'any-size'        => array( $grid, "if ( '' === \$value ) {\n					return null;", "if ( '' === \$value ) {\n					continue 2;" ),
	'hide-sold-out'   => array( $grid, '|| ( $hide_sold_out && ! $variation->is_in_stock() )', '' ),
	'switched-off'    => array( $grid, '|| ! $variation->variation_is_visible()', '' ),
	'wrong-picture'   => array( $grid, 'return array(); // The picture belongs to the other option.', 'continue;' ),
	'product-off'     => array( $grid, "'yes' === (string) \$product->get_meta( self::META_OFF, true ) ||", '' ),
	'hidden-product'  => array( $grid, '|| ! Tack_Widget::is_quotable( $product )', '' ),
	'sold-alone'      => array( $grid, '|| $product->is_sold_individually()', '' ),
	'old-server'      => array( $grid, '|| ! $this->client->supports( self::CAPABILITY )', '' ),
	'line-over'       => array( $grid, "if ( count( \$lines ) > self::MAX_LINES ) {\n				break;", "if ( count( \$lines ) >= self::MAX_LINES ) {\n				break;" ),
	'negative-units'  => array( $grid, 'if ( $id < 1 || $quantity < 1 ) {', 'if ( $id < 1 ) {' ),
	'default-on'      => array( $grid, "get_option( self::OPTION_ENABLED, 'no' )", "get_option( self::OPTION_ENABLED, 'yes' )" ),
	'no-nonce'        => array( $grid, "public function handle_add() {\n		if ( ! check_ajax_referer( 'tack_request_quote', 'nonce', false ) ) {\n			self::nonce_expired();\n		}", 'public function handle_add() {' ),
	'merge-sku'       => array( $cart, '( isset( $units[ $sku ] ) ? $units[ $sku ] : 0 ) + $qty', '$qty' ),
	'digit-sku'       => array( $cart, "'sku'      => (string) \$sku,", "'sku'      => \$sku," ),
	'no-currency'     => array( $cart, "\$body['currency'] = \$currency;", '' ),
	'remember-route'  => array( $cart, '(bool) get_transient( self::CART_ROUTE_TRANSIENT )', 'false' ),
	'forget-route'    => array( $cart, 'delete_transient( self::CART_ROUTE_TRANSIENT );', '' ),
	'null-is-zero'    => array( $cart, "is_array( \$line ) && isset( \$line['sku'], \$line['unitPrice'] ) && is_numeric( \$line['unitPrice'] )", 'is_array( $line )' ),
	'failure-falls'   => array( $cart, "'storefront-pricing cart failed: ' . \$response->get_error_message() );\n			return array();", "'' );\n			return null;" ),
	'one-calculation' => array( $cart, "			\$cart->calculate_totals();\n", '' ),
	'hook-back'       => array( $cart, "add_action( 'woocommerce_add_to_cart', \$hook, 20, 0 );", '' ),
	'price-filter'    => array( $cart, 'public static function charged_net( $unit, $product, $sku ) {', "public static function charged_net( \$unit, \$product, \$sku ) {\n		if ( \$unit ) {\n			return \$unit;\n		}" ),
);

$only = array_slice( $argv, 1 );
exec( 'rm -rf ' . escapeshellarg( $copy ) . ' && cp -R ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $copy ) );
$run = function () use ( $copy ) {
	exec( PHP_BINARY . ' ' . escapeshellarg( $copy . '/tests/run.php' ) . ' 2>&1', $out, $code );
	return array( $code, implode( "\n", preg_grep( '/^  FAIL|Fatal/', $out ) ) );
};
list( $code, $why ) = $run();
if ( 0 !== $code ) { // Nothing below would mean anything.
	echo "The tests fail before anything is broken:\n$why\n";
	exit( 2 );
}
$survived = 0;
foreach ( $mutants as $name => $m ) {
	if ( $only && ! in_array( $name, $only, true ) ) {
		continue;
	}
	$file   = $copy . '/' . $m[0];
	$source = file_get_contents( $file );
	if ( 1 !== substr_count( $source, $m[1] ) ) {
		echo "$name ANCHOR x" . substr_count( $source, $m[1] ) . "\n";
		++$survived;
		continue;
	}
	file_put_contents( $file, str_replace( $m[1], $m[2], $source ) );
	list( $code, $why ) = $run();
	file_put_contents( $file, $source );
	// A crash is not a test that noticed.
	$killed    = 1 === $code && false === strpos( $why, 'Fatal' );
	$survived += $killed ? 0 : 1;
	echo $name . ( $killed ? ' KILLED' : " SURVIVED (exit $code) $why" ) . "\n";
}
exit( $survived ? 1 : 0 );
