<?php
/**
 * `showWhen` conditional logic for TackQuote form fields, as the TackQuote server decides it.
 *
 * A port of `ruleHolds()` and the group walk in TackQuote's
 * `form-conditions.ts` (in the TackQuote server), the one evaluator the server and the
 * seller's editor share. tests/show-when-parity-test.php runs this file against a fixture
 * generated FROM that TypeScript file (tests/fixtures/show-when-parity.json), so the two
 * cannot drift without a red test.
 *
 * A stored condition is `{match: 'all'|'any', rules: [...]}`; a rule is `{field, op, value?}`
 * and a rule may instead be one nested group. Operators: equals, not_equals, contains,
 * any_of, empty, not_empty, gt, lt. The caller supplies `$lookup( $key )`: the controller's
 * `array( 'type' => ..., 'value' => ... )` when it is SHOWN and ABOVE the field being
 * decided, else null, and a rule on it is then false (for every operator, "is empty" too).
 *
 * Values follow JavaScript, because the server is JavaScript: "trim" is JavaScript's
 * String.prototype.trim (Unicode spaces, not PHP's trim() set), comparisons are strict and
 * "is set" is JavaScript truthiness. Pure: no WordPress calls.
 *
 * @package TackQuote
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Evaluates a stored `showWhen`.
 */
class Tack_Show_When {

	/**
	 * The characters JavaScript's String.prototype.trim() removes: WhiteSpace (TAB, VT, FF,
	 * SP, NBSP, ZWNBSP and every Unicode Zs) and LineTerminator (LF, CR, LS, PS).
	 * Source: ECMA-262, "WhiteSpace" and "LineTerminator" in Lexical Grammar; Zs per the
	 * Unicode Character Database (U+180E left Zs in Unicode 6.3).
	 */
	const JS_SPACE = '\x{0009}\x{000A}\x{000B}\x{000C}\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	/**
	 * The "plain number" the server accepts for a number answer (form-conditions.ts
	 * NUMBER_PATTERN). `\z`, not `$`: PCRE's `$` also matches before a final newline.
	 */
	const NUMBER_PATTERN = '/^-?\d+(?:\.\d+)?\z/';

	/**
	 * Whether a field's stored `showWhen` counts as set: JavaScript truthiness, which is
	 * what `if (field.showWhen)` in form-conditions.ts tests. A set value that is not a
	 * group hides the field (group_holds() is false for it).
	 *
	 * @param mixed $show_when The stored value, as json_decode( ..., true ) gave it.
	 * @return bool
	 */
	public static function is_set( $show_when ) {
		if ( null === $show_when || false === $show_when || '' === $show_when ) {
			return false;
		}
		if ( is_int( $show_when ) ) {
			return 0 !== $show_when;
		}
		if ( is_float( $show_when ) ) {
			return 0.0 !== $show_when && ! is_nan( $show_when );
		}
		return true;
	}

	/**
	 * Whether a group holds. Anything that is not a group is false.
	 *
	 * @param mixed    $group  The stored group.
	 * @param callable $lookup `function ( string $key ): ?array` (see the class comment).
	 * @return bool
	 */
	public static function group_holds( $group, $lookup ) {
		if ( ! self::is_group( $group ) ) {
			return false;
		}
		$any = isset( $group['match'] ) && 'any' === $group['match'];
		foreach ( $group['rules'] as $node ) {
			$holds = self::node_holds( $node, $lookup );
			if ( $any && $holds ) {
				return true;
			}
			if ( ! $any && ! $holds ) {
				return false;
			}
		}
		// Array.prototype.some() of nothing is false, every() of nothing is true.
		return ! $any;
	}

	/**
	 * Whether one rule holds for a shown controller of `$type` answering `$answer`.
	 *
	 * @param array  $rule   `{field, op, value?}`.
	 * @param string $type   The controller's field type.
	 * @param mixed  $answer The controller's answer (null when unanswered).
	 * @return bool
	 */
	public static function rule_holds( array $rule, $type, $answer ) {
		$op    = isset( $rule['op'] ) ? $rule['op'] : null;
		$value = array_key_exists( 'value', $rule ) ? $rule['value'] : null;
		if ( 'empty' === $op ) {
			return self::is_empty_answer( $answer );
		}
		if ( 'not_empty' === $op ) {
			return ! self::is_empty_answer( $answer );
		}
		if ( 'checkbox' === $type ) {
			return 'equals' === $op && ( true === $answer ) === $value;
		}
		if ( 'multiselect' === $type ) {
			$picked = array();
			if ( self::is_list( $answer ) ) {
				foreach ( $answer as $choice ) {
					if ( is_string( $choice ) ) {
						$picked[] = $choice;
					}
				}
			}
			if ( 'contains' === $op ) {
				return is_string( $value ) && in_array( $value, $picked, true );
			}
			if ( 'any_of' === $op ) {
				if ( ! self::is_list( $value ) ) {
					return false;
				}
				foreach ( $picked as $choice ) {
					if ( in_array( $choice, $value, true ) ) {
						return true;
					}
				}
				return false;
			}
			return false;
		}
		if ( 'number' === $type ) {
			$n      = self::as_number( $answer );
			$target = self::as_number( $value );
			$same   = null !== $n && null !== $target && $n === $target;
			if ( 'equals' === $op ) {
				return $same;
			}
			if ( 'not_equals' === $op ) {
				return ! $same;
			}
			if ( null === $n || null === $target ) {
				return false;
			}
			if ( 'gt' === $op ) {
				return $n > $target;
			}
			if ( 'lt' === $op ) {
				return $n < $target;
			}
			return false;
		}
		$text = is_string( $answer ) ? self::js_trim( $answer ) : '';
		if ( 'equals' === $op ) {
			return '' !== $text && is_string( $value ) && $text === $value;
		}
		if ( 'not_equals' === $op ) {
			return '' === $text || ! is_string( $value ) || $text !== $value;
		}
		if ( 'contains' === $op ) {
			return is_string( $value ) && '' !== $value && false !== strpos( self::lower( $text ), self::lower( $value ) );
		}
		if ( 'any_of' === $op ) {
			return self::is_list( $value ) && '' !== $text && in_array( $text, $value, true );
		}
		return false;
	}

	/**
	 * JavaScript's String.prototype.trim().
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function js_trim( $text ) {
		$trimmed = preg_replace( '/^[' . self::JS_SPACE . ']+|[' . self::JS_SPACE . ']+\z/u', '', (string) $text );
		// Not valid UTF-8: preg_replace() refuses it; PHP's own trim() is the nearest.
		return null === $trimmed ? trim( (string) $text ) : $trimmed;
	}

	/**
	 * One node of a group: a nested group, or a rule.
	 *
	 * @param mixed    $node   The node.
	 * @param callable $lookup The controller lookup.
	 * @return bool
	 */
	private static function node_holds( $node, $lookup ) {
		if ( self::is_group( $node ) ) {
			return self::group_holds( $node, $lookup );
		}
		// A null, a scalar or a rule without a usable field (a hand-edited row) decides nothing.
		if ( ! is_array( $node ) || ! isset( $node['field'] ) || ! is_string( $node['field'] ) ) {
			return false;
		}
		$controller = call_user_func( $lookup, $node['field'] );
		if ( ! is_array( $controller ) ) {
			return false;
		}
		return self::rule_holds(
			$node,
			isset( $controller['type'] ) ? (string) $controller['type'] : '',
			array_key_exists( 'value', $controller ) ? $controller['value'] : null
		);
	}

	/**
	 * A stored group: an object whose `rules` is a list. A `rules: {}` arrives as a stdClass
	 * (Tack_Api_Client::decode_json()), so it is not a list and not a group, as in JavaScript.
	 *
	 * @param mixed $node The node.
	 * @return bool
	 */
	private static function is_group( $node ) {
		return is_array( $node ) && array_key_exists( 'rules', $node ) && self::is_list( $node['rules'] );
	}

	/**
	 * Array.isArray() for a json_decode()d value: a PHP array keyed 0..n-1 (array_is_list()
	 * is PHP 8.1+, this plugin supports 7.4).
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	private static function is_list( $value ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		$i = 0;
		foreach ( $value as $key => $unused ) {
			if ( $key !== $i ) {
				return false;
			}
			++$i;
		}
		return true;
	}

	/**
	 * Whether an answer is empty (form-conditions.ts isEmptyAnswer()).
	 *
	 * @param mixed $value The answer.
	 * @return bool
	 */
	private static function is_empty_answer( $value ) {
		return null === $value
			|| ( is_string( $value ) && '' === self::js_trim( $value ) )
			|| ( is_array( $value ) && array() === $value );
	}

	/**
	 * A number, or null (form-conditions.ts asNumber()): a JSON number, or a string that is
	 * a plain number once trimmed. A boolean is not a number.
	 *
	 * @param mixed $value The value.
	 * @return float|null
	 */
	private static function as_number( $value ) {
		if ( is_int( $value ) ) {
			return (float) $value;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value ) ? $value : null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$text = self::js_trim( $value );
		return 1 === preg_match( self::NUMBER_PATTERN, $text ) ? (float) $text : null;
	}

	/**
	 * JavaScript's toLowerCase(): the full Unicode lower case.
	 *
	 * Uses mbstring first (mb_strtolower(), the Unicode default mapping), then intl (IntlChar,
	 * one code point at a time). A host with neither used to fall back to strtolower(),
	 * which lowers ASCII only, so a "contains" on "Ärger" against "ärger" read as not
	 * contained. That last fallback now also maps the scripts a store most likely types
	 * (Latin-1, Latin Extended-A, Greek, Cyrillic, plus Romanian Ș Ț, Ukrainian Ґ and
	 * Azerbaijani Ə) with the Unicode simple lower-case pairs.
	 * Not mapped there: U+0130 (JavaScript gives "i" + U+0307), and Greek final sigma
	 * (JavaScript writes "ς" at a word end; mb_strtolower() before PHP 8.3 does not either).
	 * Both sides of a comparison go through this same function, so a pair this table does
	 * not know stays as typed on both sides.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function lower( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $text, 'UTF-8' );
		}
		return self::lower_without_mbstring( $text, class_exists( 'IntlChar' ) );
	}

	/**
	 * The lower() of a host without mbstring: ASCII by strtr(), every other character through
	 * IntlChar when $intl is true, else through lower_char(). A separate method so the
	 * parity test can run both branches on a host that does have mbstring.
	 *
	 * @param string $text Text.
	 * @param bool   $intl Whether IntlChar is available.
	 * @return string
	 */
	private static function lower_without_mbstring( $text, $intl ) {
		// strtr(), not strtolower(): PHP 7.4's strtolower() follows the locale and could
		// rewrite UTF-8 bytes under a single-byte one.
		$ascii  = strtr( (string) $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
		$result = preg_replace_callback(
			'/[^\x00-\x7F]/u',
			function ( $m ) use ( $intl ) {
				return $intl ? (string) IntlChar::tolower( $m[0] ) : self::lower_char( $m[0] );
			},
			$ascii
		);
		// Not valid UTF-8: preg_replace_callback() refuses it; ASCII lower case is the nearest.
		return null === $result ? $ascii : $result;
	}

	/**
	 * The Unicode simple lower case of one UTF-8 character, for the ranges listed in
	 * lower(); any other character is returned unchanged.
	 *
	 * @param string $char One UTF-8 character.
	 * @return string
	 */
	private static function lower_char( $char ) {
		$cp = self::code_point( $char );
		$lc = $cp;
		if ( ( $cp >= 0xC0 && $cp <= 0xDE && 0xD7 !== $cp ) || ( $cp >= 0x391 && $cp <= 0x3AB && 0x3A2 !== $cp ) || ( $cp >= 0x410 && $cp <= 0x42F ) ) {
			$lc = $cp + 0x20;
		} elseif ( $cp >= 0x400 && $cp <= 0x40F ) {
			$lc = $cp + 0x50;
		} elseif ( ( $cp >= 0x100 && $cp <= 0x12F ) || ( $cp >= 0x132 && $cp <= 0x137 ) || ( $cp >= 0x14A && $cp <= 0x177 ) ) {
			$lc = 0 === $cp % 2 ? $cp + 1 : $cp;
		} elseif ( ( $cp >= 0x139 && $cp <= 0x148 ) || ( $cp >= 0x179 && $cp <= 0x17E ) ) {
			$lc = 1 === $cp % 2 ? $cp + 1 : $cp;
		} elseif ( 0x178 === $cp ) {
			$lc = 0xFF;
		} elseif ( 0x218 === $cp || 0x21A === $cp || 0x490 === $cp ) {
			// Romanian comma-below Ș and Ț, Ukrainian Ґ: each lower case is the next code point.
			$lc = $cp + 1;
		} elseif ( 0x18F === $cp ) {
			// Azerbaijani Ə (schwa): its lower case is U+0259, not the next code point.
			$lc = 0x259;
		} elseif ( 0x386 === $cp ) {
			$lc = 0x3AC;
		} elseif ( $cp >= 0x388 && $cp <= 0x38A ) {
			$lc = $cp + 0x25;
		} elseif ( 0x38C === $cp ) {
			$lc = 0x3CC;
		} elseif ( 0x38E === $cp || 0x38F === $cp ) {
			$lc = $cp + 0x3F;
		}
		return $lc === $cp ? $char : self::utf8( $lc );
	}

	/**
	 * The code point of one UTF-8 character.
	 *
	 * @param string $char One UTF-8 character.
	 * @return int
	 */
	private static function code_point( $char ) {
		$b = array_values( unpack( 'C*', $char ) );
		$n = count( $b );
		if ( 1 === $n ) {
			return $b[0];
		}
		if ( 2 === $n ) {
			return ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
		}
		if ( 3 === $n ) {
			return ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
		}
		return ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
	}

	/**
	 * UTF-8 bytes of a code point below U+0800 (every target of lower_char()).
	 *
	 * @param int $cp Code point.
	 * @return string
	 */
	private static function utf8( $cp ) {
		return $cp < 0x80 ? chr( $cp ) : chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}
}
