<?php
/**
 * 1.20.0: TackQuote `showWhen` conditions, decided on the server side of the plugin exactly
 * as the TackQuote server decides them.
 *
 * Every case in tests/fixtures/show-when-parity.json was computed by TackQuote's own
 * apps/api/src/common/forms/form-conditions.ts (`visibilityFor()`); see
 * tests/fixtures/generate-show-when-parity.mjs. The cases go through the code the plugin
 * really runs (Tack_Storefront_Forms::is_shown(), which collect_answers(), pick_files()
 * and the quote form use), not through a test-side copy.
 *
 * Required from tests/run.php after storefront-forms-test.php.
 *
 * MUTATIONS (each turned this red, then was restored; recorded in the 1.20.0 PR):
 *   P1 `contains` compares case-sensitively            -> "every fixture case" red
 *   P2 `gt` reads as `>=`                               -> "every fixture case" red
 *   P3 `match: 'any'` read as all                      -> "every fixture case" red
 *   P4 the "only a field ABOVE" check removed           -> "every fixture case" red
 *   P5 js_trim() swapped for PHP trim()                 -> "every fixture case" red
 *   P6 collect_answers() ignores showWhen (is_shown showIf-only) -> "required" red
 */

$tack_sw_fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/show-when-parity.json' ), true );
check(
	'showWhen fixture: generated from TackQuote form-conditions.ts, and not trivially small',
	is_array( $tack_sw_fixture )
		&& 'apps/api/src/common/forms/form-conditions.ts' === $tack_sw_fixture['source']
		&& 1 === preg_match( '/^[0-9a-f]{40}$/', $tack_sw_fixture['commit'] )
		&& count( $tack_sw_fixture['cases'] ) > 400
);

$tack_sw_forms    = new Tack_Storefront_Forms();
$tack_sw_compared = 0;
$tack_sw_wrong    = array();
$tack_sw_started  = microtime( true );
foreach ( $tack_sw_fixture['cases'] as $tack_sw_case ) {
	$tack_sw_by_key = array();
	foreach ( $tack_sw_case['fields'] as $tack_sw_field ) {
		$tack_sw_by_key[ $tack_sw_field['key'] ] = $tack_sw_field;
	}
	foreach ( $tack_sw_case['fields'] as $tack_sw_field ) {
		++$tack_sw_compared;
		$tack_sw_got = $tack_sw_forms->is_shown( $tack_sw_field, $tack_sw_by_key, $tack_sw_case['values'] );
		if ( $tack_sw_got !== $tack_sw_case['expect'][ $tack_sw_field['key'] ] ) {
			$tack_sw_wrong[] = $tack_sw_case['name'] . ' :: ' . $tack_sw_field['key'] . ' expected ' . var_export( $tack_sw_case['expect'][ $tack_sw_field['key'] ], true );
		}
	}
}
check(
	'showWhen: every fixture case, is_shown() shows exactly the fields the TackQuote server shows',
	array() === $tack_sw_wrong && $tack_sw_compared > 2000,
	$tack_sw_compared . ' comparisons; ' . implode( ' | ', array_slice( $tack_sw_wrong, 0, 5 ) )
);
check(
	'showWhen: the 30-field form whose every field names the ten above it is decided in time (memoised)',
	microtime( true ) - $tack_sw_started < 10.0
);

check( 'showWhen: JavaScript trim() removes a no-break space and an em space, PHP trim() would not', 'Eagles' === Tack_Show_When::js_trim( "\u{00A0}Eagles\u{2003}" ) );
check( 'showWhen: "is set" is JavaScript truthiness ("0" is set, 0 is not)', Tack_Show_When::is_set( '0' ) && ! Tack_Show_When::is_set( 0 ) && Tack_Show_When::is_set( array() ) && ! Tack_Show_When::is_set( null ) );

// collect_answers(): a hidden showWhen field is never required and its answer is not sent;
// a shown one is required like any other field.
$tack_sw_form = array(
	array( 'key' => 'trade', 'label' => 'Trade account', 'type' => 'checkbox' ),
	array( 'key' => 'staff', 'label' => 'Staff', 'type' => 'number' ),
	array(
		'key'      => 'licence',
		'label'    => 'Licence',
		'type'     => 'text',
		'required' => true,
		'showWhen' => array(
			'match' => 'all',
			'rules' => array(
				array( 'field' => 'trade', 'op' => 'equals', 'value' => true ),
				array( 'field' => 'staff', 'op' => 'gt', 'value' => 50 ),
			),
		),
	),
	array( 'key' => 'notes', 'label' => 'Notes', 'type' => 'textarea', 'showIf' => array( 'field' => 'trade', 'equals' => true ) ),
);
$tack_sw_hidden = $tack_sw_forms->collect_answers( $tack_sw_form, array( 'trade' => '1', 'staff' => '20', 'licence' => 'L-1', 'notes' => 'n' ) );
check(
	'collect_answers: a required showWhen field whose rules fail is not required, and its answer is not sent',
	null === $tack_sw_hidden['error'] && ! array_key_exists( 'licence', $tack_sw_hidden['values'] ) && 'n' === $tack_sw_hidden['values']['notes'],
	wp_json_encode( $tack_sw_hidden )
);
$tack_sw_missing = $tack_sw_forms->collect_answers( $tack_sw_form, array( 'trade' => '1', 'staff' => '51' ) );
check(
	'collect_answers: the same field, its rules holding, is required',
	'licence' === ( $tack_sw_missing['field'] ?? null ) && 'Licence is required.' === $tack_sw_missing['error'],
	wp_json_encode( $tack_sw_missing )
);
$tack_sw_sent = $tack_sw_forms->collect_answers( $tack_sw_form, array( 'trade' => '1', 'staff' => '51', 'licence' => 'L-1' ) );
check( 'collect_answers: ...and answered, it is sent', null === $tack_sw_sent['error'] && 'L-1' === $tack_sw_sent['values']['licence'] );
$tack_sw_plain = $tack_sw_forms->collect_answers( $tack_sw_form, array( 'staff' => '51' ) );
check(
	'collect_answers: an unticked box hides both its showWhen and its showIf field; nothing is demanded or sent for them',
	null === $tack_sw_plain['error'] && array( 'trade' => false, 'staff' => '51' ) === $tack_sw_plain['values'],
	wp_json_encode( $tack_sw_plain )
);

// An older TackQuote (no showWhen anywhere) renders and validates exactly as before.
$tack_sw_old_html = $tack_sw_forms->render_field( $tack_sw_form[3], 'tack_sf', null );
check(
	'render: a showIf field keeps its two data attributes, side by side',
	false !== strpos( $tack_sw_old_html, 'data-tack-show-if-field="trade" data-tack-show-if-equals="true"' ) && false === strpos( $tack_sw_old_html, 'data-tack-show-when' )
);

// render_field(): the rules travel as escaped JSON, and tenant text cannot leave the attribute.
$tack_sw_evil = array(
	'key'      => 'evil',
	'label'    => 'Evil',
	'type'     => 'text',
	'showWhen' => array(
		'match' => 'any',
		'rules' => array( array( 'field' => 'staff', 'op' => 'equals', 'value' => '"><script>alert(1)</script>\'&' ) ),
	),
);
$tack_sw_html = $tack_sw_forms->render_field( $tack_sw_evil, 'tack_sf', null );
preg_match( '/data-tack-show-when="([^"]*)"/', $tack_sw_html, $tack_sw_attr );
check(
	'render: the rules are one escaped attribute (no raw quote, angle bracket or script), and decode back to the same rules',
	false === strpos( $tack_sw_html, '<script>' )
		&& isset( $tack_sw_attr[1] )
		&& false === strpbrk( $tack_sw_attr[1], '<>"\'' )
		&& $tack_sw_evil['showWhen'] === json_decode( html_entity_decode( $tack_sw_attr[1], ENT_QUOTES, 'UTF-8' ), true ),
	$tack_sw_html
);
check( 'render: every row says its key and type (a text row too, which had no data-tack-field before 1.20.0)', false !== strpos( $tack_sw_html, 'data-tack-field="evil" data-tack-field-type="text"' ), $tack_sw_html );
foreach ( array( 'number', 'email', 'select', 'address', 'checkbox', 'multiselect', 'textarea' ) as $tack_sw_type ) {
	$tack_sw_row = $tack_sw_forms->render_field( array( 'key' => 'k', 'label' => 'K', 'type' => $tack_sw_type, 'options' => array( 'A', 'B' ) ), 'tack_sf', null );
	check( "render: a $tack_sw_type row carries data-tack-field exactly once, beside its type", 1 === substr_count( $tack_sw_row, 'data-tack-field="k"' ) && false !== strpos( $tack_sw_row, 'data-tack-field-type="' . $tack_sw_type . '"' ), $tack_sw_row );
}
check(
	'render: the condition and type attributes are on allowed_html() for every row element',
	! empty( Tack_Storefront_Forms::allowed_html()['p']['data-tack-show-when'] )
		&& ! empty( Tack_Storefront_Forms::allowed_html()['fieldset']['data-tack-show-when'] )
		&& ! empty( Tack_Storefront_Forms::allowed_html()['div']['data-tack-show-when'] )
		&& ! empty( Tack_Storefront_Forms::allowed_html()['p']['data-tack-field-type'] )
		&& ! empty( Tack_Storefront_Forms::allowed_html()['fieldset']['data-tack-field-type'] )
		&& ! empty( Tack_Storefront_Forms::allowed_html()['div']['data-tack-field-type'] )
);
$tack_sw_none = $tack_sw_forms->render_field( array( 'key' => 'plain', 'label' => 'Plain', 'type' => 'text', 'showWhen' => null ), 'tack_sf', null );
check( 'render: a field with neither condition carries none', false === strpos( $tack_sw_none, 'data-tack-show-' ) );

/*
 * 12-25 (lane datanits): `rules: {}` is not a group in JavaScript (Array.isArray), so the
 * server hides the field; json_decode( ..., true ) made it an empty list (an empty group:
 * shown). Tack_Api_Client::decode_json() keeps that one empty object a stdClass.
 *
 * MUTATIONS (scripts/mutation/datanits.py in the tack repo):
 *   W1 decode_json() goes back to json_decode( ..., true )      -> "rules: {} hides" red
 *   W2 the lower-case table drops Latin-1 (U+00C0..U+00DE)       -> "fallback lower case" red
 *   W3 the no-mbstring path stops mapping non-ASCII characters    -> "no-mbstring path" red
 *   W4 the table drops Ș Ț Ґ                                     -> "fallback lower case" red
 */
$tack_sw_lookup = function () {
	return null;
};
$tack_sw_obj    = Tack_Api_Client::decode_json( '{"showWhen":{"match":"all","rules":{}},"settings":{},"list":[{}]}' );
$tack_sw_arr    = Tack_Api_Client::decode_json( '{"showWhen":{"match":"all","rules":[]}}' );
check(
	'showWhen: rules: {} hides the field (not a group), rules: [] is an empty group that holds, as on the server',
	$tack_sw_obj['showWhen']['rules'] instanceof stdClass
		&& false === Tack_Show_When::group_holds( $tack_sw_obj['showWhen'], $tack_sw_lookup )
		&& true === Tack_Show_When::group_holds( $tack_sw_arr['showWhen'], $tack_sw_lookup )
);
check(
	'showWhen: rules: {} is written back to the page script as {} (not []); every other empty object still decodes to an array',
	'{"match":"all","rules":{}}' === json_encode( $tack_sw_obj['showWhen'] )
		&& array() === $tack_sw_obj['settings']
		&& array( array() ) === $tack_sw_obj['list']
		&& null === Tack_Api_Client::decode_json( 'not json' )
);
$tack_sw_lower_char = new ReflectionMethod( 'Tack_Show_When', 'lower_char' );
if ( PHP_VERSION_ID < 80100 ) {
	$tack_sw_lower_char->setAccessible( true );
}
$tack_sw_lowered = '';
foreach ( array( 'Ä', 'Þ', '×', 'Ł', 'Ÿ', 'Ź', 'Ω', 'Ά', 'Ώ', 'Ж', 'Ё', 'ß', 'İ', 'Ș', 'Ț', 'Ґ', 'Ə' ) as $tack_sw_char ) {
	$tack_sw_lowered .= $tack_sw_lower_char->invoke( null, $tack_sw_char );
}
check(
	'showWhen: fallback lower case (no mbstring, no intl) maps Latin-1, Latin Extended-A, Greek and Cyrillic, and leaves the rest',
	'äþ×łÿźωάώжёßİșțґə' === $tack_sw_lowered,
	$tack_sw_lowered
);
check(
	'showWhen: "contains" folds non-ASCII case like JavaScript ("ÄRGER" contains "ärg")',
	Tack_Show_When::rule_holds( array( 'op' => 'contains', 'value' => 'ärg' ), 'text', 'ÄRGER' )
		&& 'ärger' === Tack_Show_When::lower( 'ÄRGER' )
);

/*
 * The no-mbstring path itself (strtr() for ASCII, the per-character callback, and
 * IntlChar when present), forced on any host by calling it directly. Where mbstring is
 * present its answer must equal mb_strtolower() for every character the table maps.
 */
$tack_sw_no_mb = new ReflectionMethod( 'Tack_Show_When', 'lower_without_mbstring' );
if ( PHP_VERSION_ID < 80100 ) {
	$tack_sw_no_mb->setAccessible( true );
}
$tack_sw_sample   = 'ÄRGER Ölweg ÞÉ ŁÓDŹ ŸES ΩΜΕΓΑ ΆΈΉΊΌΎΏ ЖЁЛТЫЙ ЄЇ ȘȚ ҐАНОК ƏLİ123 ×÷ß';
$tack_sw_expected = 'ärger ölweg þé łódź ÿes ωμεγα άέήίόύώ жёлтый єї șț ґанок əlİ123 ×÷ß';
$tack_sw_table    = $tack_sw_no_mb->invoke( null, $tack_sw_sample, false );
check(
	'showWhen: no-mbstring path (strtr + table) lowers ASCII and the mapped scripts, and leaves İ, × and ß',
	$tack_sw_expected === $tack_sw_table,
	$tack_sw_table
);
check(
	'showWhen: no-mbstring path keeps ASCII lower case when the text is not valid UTF-8',
	"abc\xC3" === $tack_sw_no_mb->invoke( null, "ABC\xC3", false )
);
if ( function_exists( 'mb_strtolower' ) ) {
	// İ is left out: JavaScript and mb_strtolower() give "i" + U+0307, the table keeps it.
	$tack_sw_mb_sample = str_replace( 'İ', 'I', $tack_sw_sample );
	check(
		'showWhen: no-mbstring table agrees with mb_strtolower() on every mapped character',
		mb_strtolower( $tack_sw_mb_sample, 'UTF-8' ) === $tack_sw_no_mb->invoke( null, $tack_sw_mb_sample, false )
	);
}
if ( class_exists( 'IntlChar' ) ) {
	$tack_sw_intl = $tack_sw_no_mb->invoke( null, str_replace( 'İ', 'I', $tack_sw_sample ), true );
	check(
		'showWhen: no-mbstring path through IntlChar lowers the same sample',
		str_replace( 'İ', 'i', $tack_sw_expected ) === $tack_sw_intl,
		$tack_sw_intl
	);
} else {
	echo "SKIP showWhen: IntlChar branch (ext-intl is not loaded on this PHP)\n";
}
