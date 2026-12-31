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
	'outage-cart'     => array( $cart, "'storefront-pricing cart failed: ' . \$response->get_error_message() );\n			return \$response;", "'' );\n			return array_fill_keys( array_keys( \$units ), 1.0 );" ),
	'one-sentence'    => array( $grid, "! in_array( \$problem['id'], \$judged, true )", 'true' ),
	'shared-stock'    => array( $grid, "( isset( \$needed[ \$holder ] ) ? \$needed[ \$holder ] : 0 ) + \$units", '$units' ),
	'cart-stock'      => array( $grid, "+ ( isset( \$in_cart[ \$id ] ) ? \$in_cart[ \$id ] : 0 )", '' ),
	'quote-line-grid' => array( $grid, '! Tack_Quote_Checkout::is_quote_item( $item )', 'true' ),
	'any-size'        => array( $grid, "if ( '' === \$value && \$shown ) {\n					return null;", "if ( '' === \$value ) {\n					continue 2;" ),
	'hide-sold-out'   => array( $grid, '&& ( ! $hide_sold_out || $variation->is_in_stock() )', '' ),
	'switched-off'    => array( $grid, '$variation->variation_is_visible() && ', '' ),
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
	'no-currency'     => array( $cart, "if ( '' !== \$currency ) {\n			\$body['currency'] = \$currency;", "if ( '' !== \$currency ) {" ),
	'remember-route'  => array( $cart, '(bool) get_transient( self::CART_ROUTE_TRANSIENT )', 'false' ),
	'forget-route'    => array( $cart, 'delete_transient( self::CART_ROUTE_TRANSIENT );', '' ),
	'null-is-zero'    => array( $cart, "is_array( \$line ) && isset( \$line['sku'], \$line['unitPrice'] ) && is_numeric( \$line['unitPrice'] )", 'is_array( $line )' ),
	'failure-falls'   => array( $cart, "'storefront-pricing cart failed: ' . \$response->get_error_message() );\n			return \$response;", "'' );\n			return null;" ),
	'one-calculation' => array( $cart, "\$hook, 20, 0 );\n			\$cart->calculate_totals();\n", "\$hook, 20, 0 );\n" ),
	'hook-back'       => array( $cart, "add_action( 'woocommerce_add_to_cart', \$hook, 20, 0 );", '' ),
	// The five faults of the 31 December 2026 review.
	'visitor-asks'    => array( $grid, "'' === \$email ? \$this->judged_here( \$options, \$lines ) : \$this->ask(", '$this->ask(' ),
	'visitor-uncached' => array( $grid, "if ( Tack_Storefront_Cache::ttl( 'option-grid-layout' ) <= 0 || Tack_Storefront_Cache::must_be_fresh() ) {", 'if ( false ) {' ),
	'visitor-retry'   => array( $grid, 'set_transient( $wait, 1, Tack_Option_Grid::LAYOUT_RETRY );', '' ),
	'visitor-min'     => array( $grid, '$lines[ $id ] < $min', 'false' ),
	'visitor-max'     => array( $grid, 'null !== $max && $lines[ $id ] > $max', 'false' ),
	'visitor-step'    => array( $grid, 'abs( $times - round( $times ) ) > 0.0001', 'false' ),
	'visitor-use'     => array( $grid, '$use = min( $use, floor( $max / $step + 0.0001 ) * $step );', '' ),
	'visitor-total'   => array( $grid, "( 'minTotal' === \$rule ? \$units < \$limit : \$units > \$limit )", 'false' ),
	'priced-limit'    => array( $grid, "self::limit( 'priced', self::RATE_LIMIT_PRICED, '|' . get_current_user_id() );", '' ),
	'label-currency'  => array( $cart, "'' !== \$currency && self::prices_together( \$this->client )", 'false' ),
	'label-old'       => array( $cart, "'' !== \$currency && self::prices_together( \$this->client )", "'' !== \$currency" ),
	'keep-nothing'    => array( $cart, "'prices' => \$answer,\n				) + \$kept", "'prices' => array(),\n				) + \$kept" ),
	'keep-any-cart'   => array( $cart, "&& \$key === \$kept['cart']", '' ),
	'keep-forever'    => array( $cart, "&& time() - (int) \$kept['at'] <= self::CART_KEEP", '' ),
	'keep-any-buyer'  => array( $cart, "&& \$this->buyer_mark() === \$kept['buyer']", '' ),
	'no-stop'         => array( $cart, "isset( \$kept['shown'][ \$sku ] )", 'false' ),
	'stop-everyone'   => array( $cart, "abs( (float) \$entry - \$store ) >= 0.00005", 'true' ),
	'stop-everyone2'  => array( $cart, "( null === \$prices && isset( \$kept['shown'][ \$sku ] ) )", 'null === $prices' ),
	'stop-cart-page'  => array( $cart, "'text'  => __( 'We could not confirm your account prices. This cart shows the store\\'s prices.', 'tackquote' ),\n				'stops' => false,", "'text'  => '',\n				'stops' => true," ),
	'stop-forever'    => array( $cart, "\$this->keep( array( 'shown' => array() ) + \$this->kept() );", '' ),
	'block-cart-word' => array( $cart, "\$this->said        = \$notice['text'];", '' ),
	'block-cart-hook' => array( $cart, "add_filter( 'render_block_woocommerce/cart', array( \$this, 'say_above_cart_block' ), 20 );", '' ),
	'block-cart-once' => array( $cart, "\$this->said = '';\n		return", 'return' ),
	'block-checkout'  => array( $cart, "\$errors->add( 'tack_prices_unconfirmed', \$notice['text'] );", '' ),
	'check-first'     => array( $cart, "			// The cart page and the checkout page check the cart before they calculate it.\n			\$cart->calculate_totals();", '' ),
	'old-price-stays' => array( $cart, "if ( \$ours ) {\n					\$item['data']->set_price( \$store );", "if ( \$ours ) {" ),
	'ask-twice'       => array( $cart, 'array_key_exists( $key, $this->cart_answers )', 'false' ),
	'old-route-fails' => array( $cart, "\$this->resolve_failed = true;", '' ),
	'wait-twice'      => array( 'includes/class-tack-api-client.php', "\$waits && is_array( self::\$no_answer )", 'false' ),
	'refusal-waits'   => array( 'includes/class-tack-api-client.php', 'is_wp_error( $result ) && 0 === self::status_of( $result )', 'is_wp_error( $result )' ),
	'send-waits'      => array( 'includes/class-tack-api-client.php', "&& ( 'GET' === \$method || 0 === strpos( \$path, '/storefront-pricing/' ) )", '' ),
	'grid-tells-cart' => array( $grid, 'Tack_Wholesale_Pricing::remember_prices_together();', '' ),
	'grid-gone'       => array( $grid, 'Tack_Wholesale_Pricing::route_gone( $answer, $this->client )', 'false' ),
	'hidden-counted'  => array( $grid, "array_merge( \$options['variants'], \$hidden )", "\$options['variants']" ),
	'hidden-stock'    => array( $grid, '$variations + $hidden as', '$variations as' ),
	'layout-kept'     => array( 'includes/class-tack-storefront-cache.php', "'option-grid-layout' => 1800", "'option-grid-layout' => 60" ),
	'notes-off'       => array( $grid, '! Tack_B2B_Notices::order_limits_enabled()', 'false' ),
	'notes-kind'      => array( $grid, 'in_array( $types[ $i ], Tack_B2B_Notices::ENFORCED_LIMITS, true )', 'true' ),
	'notes-no-kind'   => array( $grid, 'isset( $types[ $i ] ) && in_array( $types[ $i ], Tack_B2B_Notices::ENFORCED_LIMITS, true )', '! isset( $types[ $i ] ) || in_array( $types[ $i ], Tack_B2B_Notices::ENFORCED_LIMITS, true )' ),
	'notes-long'      => array( $grid, 'self::cut( $note, self::MAX_NOTE )', 'trim( $note )' ),
	'notes-many'      => array( $grid, ' && count( $out ) < self::MAX_NOTES', '' ),
	'notes-lost'      => array( $grid, '$out[] = $note;', '' ),
	'limits-kinds'    => array( 'includes/class-tack-b2b-notices.php', "ENFORCED_LIMITS = array( 'product_qty', 'per_product_qty' )", "ENFORCED_LIMITS = array( 'product_qty', 'per_product_qty', 'order_total' )" ),
	'limits-alone'    => array( 'includes/class-tack-b2b-notices.php', "'' !== \$rule['group'] ? 'group ' . \$rule['group'] : 'sku '", "false ? '' : 'sku '" ),
	'limits-first'    => array( 'includes/class-tack-b2b-notices.php', "'group ' . \$rule['group'] : 'sku ' . \$sku . ' ' . \$i;", "'group ' . \$rule['group'] : 'sku ' . \$sku;\n				if ( \$i > 0 ) {\n					continue;\n				}" ),
	'limits-merged'   => array( 'includes/class-tack-b2b-notices.php', "'sku ' . \$sku . ' ' . \$i", "'sku'" ),
	'limits-old'      => array( 'includes/class-tack-b2b-notices.php', "null === \$limits ? array() : array( \$limits + array( 'group' => '' ) )", 'array()' ),
	'limits-missing'  => array( 'includes/class-tack-b2b-notices.php', "\$complete || 0 !== strpos( \$key, 'group ' )", 'true' ),
	'limits-missing2' => array( 'includes/class-tack-b2b-notices.php', "&& \$check['qty'] < \$check['min'] && \$check['complete'];", "&& \$check['qty'] < \$check['min'];" ),
	'limits-no-over'  => array( 'includes/class-tack-b2b-notices.php', "\$check['qty'] > \$check['max'];", "\$check['qty'] > \$check['max'] && \$check['complete'];" ),
	'limits-name'     => array( 'includes/class-tack-b2b-notices.php', "\$whole || count( \$skus ) > 1;", 'false;' ),
	'limits-name-one' => array( 'includes/class-tack-b2b-notices.php', '$whole || count( $skus ) > 1', 'count( $skus ) > 1' ),
	'limits-option'   => array( 'includes/class-tack-b2b-notices.php', "\$titles[0] . ' (' . \$option . ')'", '$names[0]' ),
	'limits-all'      => array( 'includes/class-tack-b2b-notices.php', '$several && $varied', 'false' ),
	'limits-all-one'  => array( 'includes/class-tack-b2b-notices.php', '$several && $varied', '$varied' ),
	'reason-stop'     => array( 'includes/class-tack-option-grid.php', "trim( str_replace( \"\\n\", ' ', (string) \$line['message'] ) );", "rtrim( trim( str_replace( \"\\n\", ' ', (string) \$line['message'] ) ), '.' );" ),
	'limits-twice'    => array( 'includes/class-tack-b2b-notices.php', 'array_values( array_unique( $messages ) )', '$messages' ),
	'limits-money'    => array( 'includes/class-tack-b2b-notices.php', "|| ! in_array( \$rule['limitType'], self::ENFORCED_LIMITS, true ) ) {\n				continue;", ") {\n				continue;" ),
	'limits-ceil'     => array( 'includes/class-tack-b2b-notices.php', "(int) ceil( (float) \$rule['min'] )", "(int) \$rule['min']" ),
	'limits-variation' => array( 'includes/class-tack-b2b-notices.php', "\$sku = (string) \$item['data']->get_sku();", "\$sku = method_exists( \$item['data'], 'is_type' ) && \$item['data']->is_type( 'variation' ) ? '' : (string) \$item['data']->get_sku();" ),
	'touch-size'      => array( 'assets/css/tack-quotes-layout.css', 'min-height: var(--tackquote-launcher-size, 44px)', 'min-height: 32px' ),
	'limits-digits'   => array( 'includes/class-tack-b2b-notices.php', "\$sku    = (string) \$sku; // PHP", '// PHP' ),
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
