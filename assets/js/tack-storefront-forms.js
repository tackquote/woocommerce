/**
 * Conditional fields for the TackQuote storefront application forms.
 *
 * A field carrying data-tack-show-if-field / data-tack-show-if-equals is shown only
 * while the named controller field holds that value — the same rule the server
 * applies (a checkbox compares true/false, everything else its trimmed value), so
 * what the shopper sees is what the server will keep. 1.20.0: a field carrying
 * data-tack-show-when (TackQuote's `showWhen` rules, as JSON) is shown while those
 * rules hold, decided exactly as the TackQuote server decides them; every row says
 * its type in data-tack-field-type, which a rule naming it needs. Without this script
 * every field shows and the server simply drops the answers to hidden ones.
 *
 * A "No dates in the past" date field carries the SELLER's calendar
 * (data-tack-seller-zone / data-tack-seller-today), because the server refuses a
 * date before the seller's today. The earliest selectable day follows the seller's
 * zone live (a page left open past the seller's midnight moves with it), and the
 * hint under the field shows only when the shopper's own date differs.
 */
( function () {
	'use strict';

	/*
	 * `showWhen` (1.20.0): a hand port of TackQuote's form-conditions.ts `ruleHolds()` and
	 * group walk, the evaluator the TackQuote server decides with.
	 * tests/js/show-when-parity.test.js runs this file against a fixture generated FROM that
	 * TypeScript file, so the two cannot drift without a red test.
	 */
	function showWhenNumber( v ) {
		if ( typeof v === 'number' ) {
			return isFinite( v ) ? v : null;
		}
		if ( typeof v !== 'string' ) {
			return null;
		}
		const t = v.trim();
		return /^-?\d+(?:\.\d+)?$/.test( t ) ? Number( t ) : null;
	}

	function showWhenEmpty( v ) {
		return (
			v === undefined ||
			v === null ||
			( typeof v === 'string' && v.trim() === '' ) ||
			( Array.isArray( v ) && v.length === 0 )
		);
	}

	function showWhenRule( rule, type, answer ) {
		const op = rule.op;
		const value = rule.value;
		if ( op === 'empty' ) {
			return showWhenEmpty( answer );
		}
		if ( op === 'not_empty' ) {
			return ! showWhenEmpty( answer );
		}
		if ( type === 'checkbox' ) {
			return op === 'equals' && ( answer === true ) === value;
		}
		if ( type === 'multiselect' ) {
			const picked = Array.isArray( answer )
				? answer.filter( function ( p ) {
						return typeof p === 'string';
				  } )
				: [];
			if ( op === 'contains' ) {
				return typeof value === 'string' && picked.indexOf( value ) >= 0;
			}
			if ( op === 'any_of' ) {
				return (
					Array.isArray( value ) &&
					picked.some( function ( p ) {
						return value.indexOf( p ) >= 0;
					} )
				);
			}
			return false;
		}
		if ( type === 'number' ) {
			const n = showWhenNumber( answer );
			const target = showWhenNumber( value );
			const same = n !== null && target !== null && n === target;
			if ( op === 'equals' ) {
				return same;
			}
			if ( op === 'not_equals' ) {
				return ! same;
			}
			if ( n === null || target === null ) {
				return false;
			}
			if ( op === 'gt' ) {
				return n > target;
			}
			if ( op === 'lt' ) {
				return n < target;
			}
			return false;
		}
		const text = typeof answer === 'string' ? answer.trim() : '';
		if ( op === 'equals' ) {
			return text !== '' && text === value;
		}
		if ( op === 'not_equals' ) {
			return text === '' || text !== value;
		}
		if ( op === 'contains' ) {
			return (
				typeof value === 'string' &&
				value !== '' &&
				text.toLowerCase().indexOf( value.toLowerCase() ) >= 0
			);
		}
		if ( op === 'any_of' ) {
			return (
				Array.isArray( value ) && text !== '' && value.indexOf( text ) >= 0
			);
		}
		return false;
	}

	function isShowWhenGroup( node ) {
		return (
			typeof node === 'object' && node !== null && Array.isArray( node.rules )
		);
	}

	/**
	 * Whether a stored group holds. `lookup( key )` is `{ type, value }` for a field that
	 * is shown and ABOVE the one being decided, else null (a rule on it is then false).
	 *
	 * @param {*}        group  The stored group.
	 * @param {Function} lookup The controller lookup.
	 * @return {boolean} Whether it holds.
	 */
	function showWhenGroup( group, lookup ) {
		if ( ! isShowWhenGroup( group ) ) {
			return false;
		}
		const test = function ( node ) {
			if ( isShowWhenGroup( node ) ) {
				return showWhenGroup( node, lookup );
			}
			// A null or scalar where a rule belongs (a hand-edited row) decides nothing.
			if ( typeof node !== 'object' || node === null ) {
				return false;
			}
			const c = typeof node.field === 'string' ? lookup( node.field ) : null;
			return c !== null && showWhenRule( node, c.type, c.value );
		};
		return group.match === 'any'
			? group.rules.some( test )
			: group.rules.every( test );
	}

	/**
	 * Which fields are shown. `fields` is in form order: `{ key, type, showWhen, showIf }`
	 * where `showWhen` is the parsed rules (undefined when the field has none) and
	 * `showIf` is `{ field, equals }` with `equals` as the page writes it ('true' /
	 * 'false' for a checkbox). `valueOf( field )` is the field's current answer
	 * (a boolean for a checkbox, the ticked values for a multi-select, else the text) and
	 * `showIfValue( field )` the text the showIf rule compares.
	 *
	 * showWhen decides as TackQuote's `visibilityFor()` does: only a shown field ABOVE may
	 * decide. A field with only showIf is decided exactly as before 1.20.0.
	 *
	 * @param {Array}    fields      The fields, in form order.
	 * @param {Function} valueOf     The answer of a field.
	 * @param {Function} showIfValue The showIf text of a field.
	 * @return {Function} `shown( field )`.
	 */
	function visibility( fields, valueOf, showIfValue ) {
		const position = {};
		const byKey = {};
		fields.forEach( function ( f, i ) {
			if ( ! Object.prototype.hasOwnProperty.call( position, f.key ) ) {
				position[ f.key ] = i;
				byKey[ f.key ] = f;
			}
		} );
		const memo = {};

		function shown( field, depth ) {
			if ( field.showWhen ) {
				if ( Object.prototype.hasOwnProperty.call( memo, field.key ) ) {
					return memo[ field.key ];
				}
				// Written first, so a hand-edited self-reference reads as hidden, never loops.
				memo[ field.key ] = false;
				const at = Object.prototype.hasOwnProperty.call(
					position,
					field.key
				)
					? position[ field.key ]
					: -1;
				const result = showWhenGroup( field.showWhen, function ( key ) {
					if (
						! Object.prototype.hasOwnProperty.call( position, key ) ||
						position[ key ] >= at
					) {
						return null;
					}
					const controller = byKey[ key ];
					return shown( controller, depth + 1 )
						? { type: controller.type, value: valueOf( controller ) }
						: null;
				} );
				memo[ field.key ] = result;
				return result;
			}
			// showIf, as before 1.20.0.
			if ( ! field.showIf || ! field.showIf.field || depth > 25 ) {
				return true;
			}
			const controller = Object.prototype.hasOwnProperty.call(
				byKey,
				field.showIf.field
			)
				? byKey[ field.showIf.field ]
				: null;
			if ( ! controller || ! shown( controller, depth + 1 ) ) {
				return false;
			}
			return showIfValue( controller ) === field.showIf.equals;
		}

		return function ( field ) {
			return shown( field, 0 );
		};
	}

	function holderOf( form, key ) {
		const holders = form.querySelectorAll( '[data-tack-field]' );
		for ( let i = 0; i < holders.length; i++ ) {
			if ( holders[ i ].getAttribute( 'data-tack-field' ) === key ) {
				return holders[ i ];
			}
		}
		return null;
	}

	function controllerValue( form, key ) {
		const holder = holderOf( form, key );
		if ( ! holder ) {
			return null;
		}
		const box = holder.querySelector( 'input[type="checkbox"]' );
		if (
			box &&
			! holder.classList.contains( 'tackquote-field-multiselect' )
		) {
			return box.checked ? 'true' : 'false';
		}
		const input = holder.querySelector( 'input, select, textarea' );
		return input ? String( input.value ).trim() : null;
	}

	/**
	 * A field's answer the way the server reads it, for a showWhen rule.
	 *
	 * @param {Element} holder The field's row.
	 * @param {string}  type   The field's type.
	 * @return {*} A boolean (checkbox), the ticked values (multi-select) or the text.
	 */
	function answerOf( holder, type ) {
		if ( type === 'checkbox' ) {
			const box = holder.querySelector( 'input[type="checkbox"]' );
			return box ? box.checked === true : undefined;
		}
		if ( type === 'multiselect' ) {
			const picked = [];
			Array.prototype.forEach.call(
				holder.querySelectorAll( 'input[type="checkbox"]' ),
				function ( box ) {
					if ( box.checked ) {
						picked.push( String( box.value ) );
					}
				}
			);
			return picked;
		}
		// A row of several inputs (an address) or a file has no single text answer, and
		// TackQuote never saves a rule naming one; only a hand-edited row could.
		if ( type === 'address' || type === 'file' ) {
			return undefined;
		}
		const input = holder.querySelector( 'input, select, textarea' );
		return input ? String( input.value ) : undefined;
	}

	/**
	 * The rules a row carries. Unreadable JSON is kept as `true`: a set condition that is
	 * not a group, which hides the field (as the server would for a malformed one).
	 *
	 * @param {Element} holder The field's row.
	 * @return {*} The parsed rules, or undefined when the row has none.
	 */
	function showWhenOf( holder ) {
		const raw = holder.getAttribute( 'data-tack-show-when' );
		if ( raw === null ) {
			return undefined;
		}
		try {
			const parsed = JSON.parse( raw );
			return parsed ? parsed : undefined;
		} catch ( e ) {
			return true;
		}
	}

	function fieldsOf( form ) {
		return Array.prototype.map.call(
			form.querySelectorAll( '[data-tack-field]' ),
			function ( holder ) {
				const showIfField = holder.getAttribute( 'data-tack-show-if-field' );
				return {
					key: holder.getAttribute( 'data-tack-field' ),
					type: holder.getAttribute( 'data-tack-field-type' ) || '',
					holder,
					showWhen: showWhenOf( holder ),
					showIf: showIfField
						? {
								field: showIfField,
								equals: holder.getAttribute(
									'data-tack-show-if-equals'
								),
						  }
						: null,
				};
			}
		);
	}

	function apply( form ) {
		const fields = fieldsOf( form );
		const shown = visibility(
			fields,
			function ( f ) {
				return answerOf( f.holder, f.type );
			},
			function ( f ) {
				return controllerValue( form, f.key );
			}
		);
		fields.forEach( function ( f ) {
			if ( ! f.showWhen && ! f.showIf ) {
				return;
			}
			const holder = f.holder;
			const off = ! shown( f );
			holder.hidden = off;
			Array.prototype.forEach.call(
				holder.querySelectorAll( 'input, select, textarea' ),
				function ( control ) {
					// A hidden required field must not block the browser's own validation.
					if ( off ) {
						if ( control.required ) {
							control.setAttribute(
								'data-tack-was-required',
								'1'
							);
							control.required = false;
						}
					} else if (
						control.getAttribute( 'data-tack-was-required' ) === '1'
					) {
						control.required = true;
					}
				}
			);
		} );
	}

	const DAY = /^\d{4}-\d{2}-\d{2}$/;

	/**
	 * `YYYY-MM-DD` of `now` in `zone`, or null for a zone this browser does not know.
	 *
	 * @param {string} zone IANA time zone, e.g. `America/Chicago`.
	 * @param {Date}   now  The instant.
	 * @return {string|null} The day, or null.
	 */
	function dayIn( zone, now ) {
		try {
			const parts = new Intl.DateTimeFormat( 'en-US', {
				timeZone: zone,
				year: 'numeric',
				month: '2-digit',
				day: '2-digit',
			} ).formatToParts( now );
			const get = function ( type ) {
				for ( let i = 0; i < parts.length; i++ ) {
					if ( parts[ i ].type === type ) {
						return parts[ i ].value;
					}
				}
				return '';
			};
			const day =
				get( 'year' ) + '-' + get( 'month' ) + '-' + get( 'day' );
			return DAY.test( day ) ? day : null;
		} catch ( e ) {
			return null;
		}
	}

	/**
	 * The shopper's own local day.
	 *
	 * @param {Date} now The instant.
	 * @return {string} `YYYY-MM-DD`.
	 */
	function localDay( now ) {
		const pad = function ( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		};
		return (
			now.getFullYear() +
			'-' +
			pad( now.getMonth() + 1 ) +
			'-' +
			pad( now.getDate() )
		);
	}

	/**
	 * "Oct 17, 2026" in the page's language; the ISO day when the browser cannot format.
	 *
	 * @param {string} day `YYYY-MM-DD`.
	 * @return {string} The label.
	 */
	function dayLabel( day ) {
		const p = day.split( '-' );
		try {
			return new Date(
				Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] )
			).toLocaleDateString( document.documentElement.lang || undefined, {
				month: 'short',
				day: 'numeric',
				year: 'numeric',
				timeZone: 'UTC',
			} );
		} catch ( e ) {
			return day;
		}
	}

	/**
	 * The ISO day after `day`.
	 *
	 * @param {string} day `YYYY-MM-DD`.
	 * @return {string} `YYYY-MM-DD`.
	 */
	function nextDay( day ) {
		const p = day.split( '-' );
		const d = new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] + 1 ) );
		const pad = function ( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		};
		return (
			d.getUTCFullYear() +
			'-' +
			pad( d.getUTCMonth() + 1 ) +
			'-' +
			pad( d.getUTCDate() )
		);
	}

	/**
	 * The seller's today by this device's clock, kept between the day the server sent and
	 * the day after it. A device clock set wrong must not move the earliest day: earlier
	 * would let the shopper pick a day TackQuote refuses, later would refuse a valid one.
	 * The day after covers a page left open past the seller's midnight.
	 *
	 * @param {string} zone The seller's IANA time zone.
	 * @param {string} sent The seller's today as the server sent it (`YYYY-MM-DD`).
	 * @param {Date}   now  The instant.
	 * @return {string} `YYYY-MM-DD`.
	 */
	function sellerToday( zone, sent, now ) {
		const valid = DAY.test( sent ) ? sent : null;
		const live = dayIn( zone, now );
		if ( ! valid ) {
			return live;
		}
		if ( ! live || live < valid ) {
			return valid;
		}
		const next = nextDay( valid );
		return live > next ? next : live;
	}

	function sellerCalendar( form, now ) {
		const inputs = form.querySelectorAll( 'input[data-tack-seller-today]' );
		Array.prototype.forEach.call( inputs, function ( input ) {
			const sent = input.getAttribute( 'data-tack-seller-today' );
			const today = sellerToday(
				input.getAttribute( 'data-tack-seller-zone' ),
				sent,
				now
			);
			if ( ! today ) {
				return;
			}
			input.min = today;
			const hint = document.getElementById( input.id + '_calendar' );
			if ( ! hint ) {
				return;
			}
			const differs = today !== localDay( now );
			hint.hidden = ! differs;
			// A theme's `.description{display:block}` outranks `[hidden]`; the inline style does not lose.
			if ( hint.style ) {
				hint.style.display = differs ? '' : 'none';
			}
			if ( differs ) {
				const label = hint.querySelector( '.tackquote-seller-day' );
				if ( label ) {
					label.textContent = dayLabel( today );
				}
			}
			// A hidden node named by aria-describedby is still announced: link it only while shown.
			const described = ( input.getAttribute( 'aria-describedby' ) || '' )
				.split( ' ' )
				.filter( function ( id ) {
					return id && id !== hint.id;
				} );
			if ( differs ) {
				described.push( hint.id );
			}
			if ( described.length ) {
				input.setAttribute( 'aria-describedby', described.join( ' ' ) );
			} else {
				input.removeAttribute( 'aria-describedby' );
			}
		} );
	}

	/**
	 * Wire one form: the seller calendar and the conditional fields. Exposed as
	 * `window.TackQuoteForms.bind` (1.12.0) for the quote modal, which builds its
	 * seller-designed form after this script has run. Binding a form twice is a no-op.
	 *
	 * @param {HTMLFormElement} form The form.
	 */
	function bind( form ) {
		if ( ! form || form.getAttribute( 'data-tack-bound' ) === '1' ) {
			if ( form ) {
				apply( form );
			}
			return;
		}
		form.setAttribute( 'data-tack-bound', '1' );
		sellerCalendar( form, new Date() );
		form.addEventListener( 'focusin', function ( event ) {
			// Re-read on the way into a date field: the seller's day may have turned.
			if (
				event.target &&
				event.target.hasAttribute &&
				event.target.hasAttribute( 'data-tack-seller-today' )
			) {
				sellerCalendar( form, new Date() );
			}
		} );
		apply( form );
		form.addEventListener( 'change', function () {
			apply( form );
		} );
		form.addEventListener( 'input', function () {
			apply( form );
		} );
	}

	if ( typeof window !== 'undefined' ) {
		// `showWhen` and `visibility` are exposed for tests/js/show-when-parity.test.js.
		window.TackQuoteForms = {
			bind,
			apply,
			showWhen: showWhenGroup,
			visibility,
		};
	}

	function init() {
		Array.prototype.forEach.call(
			document.querySelectorAll( 'form[data-tack-form]' ),
			bind
		);
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
