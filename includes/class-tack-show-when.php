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
	 * A stored group: an object whose `rules` is a list.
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
	 * UNVERIFIED on a host without mbstring: strtolower() lowers ASCII only there, so a
	 * "contains" on non-ASCII letters in a different case reads as not contained.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}
}
