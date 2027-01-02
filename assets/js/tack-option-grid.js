/**
 * The size and colour grid on a WooCommerce product page (1.21.0).
 *
 * The grid itself is assets/js/shared/option-grid.js, the same file TackQuote's other
 * storefronts use. This one gives it the store's side: what to show (Tack_Option_Grid),
 * the cart, the quote list and the theme's colours. Nothing is asked before the shopper is
 * about to see the grid; if anything is missing, the page stays as it was.
 */
/* global jQuery, TackOptionGrid, TackQuotes */
( function ( $ ) {
	'use strict';

	const config =
		typeof window.TackOptionGrid === 'object' && window.TackOptionGrid
			? window.TackOptionGrid
			: {};

	// ── Asking the store ────────────────────────────────────────────────────

	/**
	 * POST with the storefront nonce; a cached page's old one is refreshed ONCE.
	 *
	 * @param {string}  url   wc-ajax address.
	 * @param {Object}  data  Fields.
	 * @param {boolean} again Whether the nonce may still be refreshed.
	 * @return {Promise<Object>} The data; rejects with the server's `{code}`, or null.
	 */
	function post( url, data, again ) {
		return new Promise( function ( resolve, reject ) {
			$.post( url, Object.assign( { nonce: TackQuotes.nonce }, data ) )
				.done( function ( res ) {
					if ( res && res.success ) {
						resolve( res.data );
					} else {
						reject( ( res && res.data ) || null );
					}
				} )
				.fail( function ( xhr ) {
					const body =
						( xhr && xhr.responseJSON && xhr.responseJSON.data ) ||
						null;
					if (
						! again ||
						! body ||
						body.code !== 'tack_nonce_expired' ||
						! TackQuotes.nonceUrl
					) {
						reject( body );
						return;
					}
					$.get( TackQuotes.nonceUrl )
						.done( function ( fresh ) {
							if ( ! fresh || ! fresh.data || ! fresh.data.nonce ) {
								reject( body );
								return;
							}
							TackQuotes.nonce = fresh.data.nonce;
							post( url, data, false ).then( resolve, reject );
						} )
						.fail( function () {
							reject( body );
						} );
				} );
		} );
	}

	/**
	 * The store's cart, as the grid uses it.
	 *
	 * @param {string}   productId Variable product id.
	 * @param {Function} ask       `post`.
	 * @return {Object} `{url, read, add}`.
	 */
	function cartOf( productId, ask ) {
		return {
			url: config.cartUrl || '',
			read() {
				return ask(
					config.checkUrl,
					{ product: productId, lines: '[]' },
					true
				).then(
					function ( got ) {
						return ( got && got.cart ) || null;
					},
					function () {
						return null;
					}
				);
			},
			add( lines ) {
				return ask(
					config.addUrl,
					{ product: productId, lines: JSON.stringify( lines ) },
					true
				).then(
					function ( got ) {
						if ( got.added.length ) {
							cartChanged();
						}
						return Object.assign( { unsure: false }, got );
					},
					function ( error ) {
						const none = { added: [], reasons: {}, cart: null };
						// The store said why it did not even try: nothing went in.
						if ( error && error.code ) {
							none.refused = lines.map( function ( l ) {
								return l.id;
							} );
							none.unsure = false;
							return none;
						}
						// No answer: some may be in the cart. Only the cart can tell.
						cartChanged();
						none.refused = [];
						none.unsure = true;
						return none;
					}
				);
			},
		};
	}

	/**
	 * Classic themes refresh the mini cart from fragments; the Mini-Cart and Cart blocks
	 * listen for this event and read the cart again.
	 */
	function cartChanged() {
		$( document.body ).trigger( 'wc_fragment_refresh' );
		if ( typeof window.CustomEvent === 'function' ) {
			document.body.dispatchEvent(
				new window.CustomEvent( 'wc-blocks_added_to_cart', {
					bubbles: true,
					cancelable: true,
					detail: { preserveCartData: false },
				} )
			);
		}
	}

	// ── Text ────────────────────────────────────────────────────────────────

	/**
	 * The grid's `t(key, params)` over the text the store sent.
	 *
	 * @param {Object} text Key to sentence with `{name}` places.
	 * @return {Function} Translator.
	 */
	function translator( text ) {
		return function ( key, params ) {
			return String( text[ key ] || '' ).replace(
				/\{(\w+)\}/g,
				function ( whole, name ) {
					return params &&
						params[ name ] !== undefined &&
						params[ name ] !== null
						? String( params[ name ] )
						: whole;
				}
			);
		};
	}

	// ── The quote list ──────────────────────────────────────────────────────

	/**
	 * Quote-list rows for the grid's lines. A row's price is net, like every row's.
	 *
	 * @param {string} productId Variable product id.
	 * @param {Array}  lines     `[{cell, quantity}]`.
	 * @param {Object} netOf     Newest net unit price by variation id.
	 * @return {Array} Rows for `TackQuoteList.add`.
	 */
	function quoteRows( productId, lines, netOf ) {
		return lines.map( function ( line ) {
			const id = String( line.cell.id );
			const net = netOf[ id ] === undefined ? line.cell.net : netOf[ id ];
			return {
				productId: Number( productId ),
				variationId: Number( id ),
				name: line.cell.name,
				sku: line.cell.sku || '',
				price: typeof net === 'number' ? net : 0,
				quantity: line.quantity,
			};
		} );
	}

	// ── The theme's colours ─────────────────────────────────────────────────

	let pixel = null;

	/**
	 * A CSS colour as [r, g, b, alpha 0..1], or null. A canvas reads every notation the
	 * browser does (hex, oklch, color-mix), which getComputedStyle may hand over as is.
	 *
	 * @param {string} value CSS colour.
	 * @return {?number[]} Channels.
	 */
	function colour( value ) {
		const m =
			/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+))?\s*\)$/.exec(
				value || ''
			);
		if ( m ) {
			return [ +m[ 1 ], +m[ 2 ], +m[ 3 ], m[ 4 ] === undefined ? 1 : +m[ 4 ] ];
		}
		if (
			! value ||
			! window.CSS ||
			! window.CSS.supports( 'color', value )
		) {
			return null;
		}
		if ( ! pixel ) {
			const canvas = document.createElement( 'canvas' );
			canvas.width = 1;
			canvas.height = 1;
			pixel = canvas.getContext( '2d', { willReadFrequently: true } );
		}
		if ( ! pixel ) {
			return null;
		}
		pixel.clearRect( 0, 0, 1, 1 );
		pixel.fillStyle = value;
		pixel.fillRect( 0, 0, 1, 1 );
		const d = pixel.getImageData( 0, 0, 1, 1 ).data;
		return [ d[ 0 ], d[ 1 ], d[ 2 ], d[ 3 ] / 255 ];
	}

	function luminance( c ) {
		const v = [ c[ 0 ], c[ 1 ], c[ 2 ] ].map( function ( n ) {
			const s = n / 255;
			return s <= 0.04045
				? s / 12.92
				: Math.pow( ( s + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * v[ 0 ] + 0.7152 * v[ 1 ] + 0.0722 * v[ 2 ];
	}

	/**
	 * WCAG contrast of two opaque colours; 0 when either cannot be told.
	 *
	 * @param {?number[]} a Colour.
	 * @param {?number[]} b Colour.
	 * @return {number} 1 to 21, or 0.
	 */
	function contrast( a, b ) {
		if ( ! a || ! b || a[ 3 ] < 1 || b[ 3 ] < 1 ) {
			return 0;
		}
		const x = luminance( a );
		const y = luminance( b );
		return ( Math.max( x, y ) + 0.05 ) / ( Math.min( x, y ) + 0.05 );
	}

	/** The shared grid's message colours, on a light and on a dark page. */
	const MESSAGES = {
		good: [ [ 27, 110, 60, 1 ], [ 143, 216, 168, 1 ] ],
		bad: [ [ 179, 38, 30, 1 ], [ 255, 180, 171, 1 ] ],
		warn: [ [ 138, 75, 0, 1 ], [ 255, 204, 128, 1 ] ],
	};

	/**
	 * The line around the boxes. The shared grid's own, gray at 40%, is 1.6:1 on a white page and
	 * vanishes on a mid-gray one. Under 1.3:1 it is the text's color, as light as 3:1 allows
	 * (WCAG 1.4.11); anywhere else null, and the grid's own line stays.
	 *
	 * @param {number[]} text Text color.
	 * @param {number[]} page Page color.
	 * @return {?number[]} Color, or null.
	 */
	function border( text, page ) {
		const over = function ( c, strength ) {
			return [ 0, 1, 2 ]
				.map( function ( i ) {
					return Math.round(
						c[ i ] * strength + page[ i ] * ( 1 - strength )
					);
				} )
				.concat( 1 );
		};
		if ( contrast( over( [ 127, 127, 127 ], 0.4 ), page ) >= 1.3 ) {
			return null;
		}
		let twentieths = 8;
		while (
			twentieths < 20 &&
			contrast( over( text, twentieths / 20 ), page ) < 3
		) {
			twentieths += 1;
		}
		return over( text, twentieths / 20 );
	}

	/**
	 * The grid's colours: the theme's where they can be read, black or white where not.
	 *
	 * @param {Object} theme `{page, text, fill, words}` as colour channels or null.
	 * @return {Object} `{page, good, bad, warn, line, text, accent, onAccent, dark}`.
	 */
	function palette( theme ) {
		const page = theme.page || [ 255, 255, 255, 1 ];
		const black = [ 0, 0, 0, 1 ];
		const white = [ 255, 255, 255, 1 ];
		const ink =
			contrast( white, page ) > contrast( black, page ) ? white : black;
		const text = contrast( theme.text, page ) >= 4.5 ? theme.text : ink;
		const usable =
			contrast( theme.words, theme.fill ) >= 4.5 &&
			contrast( theme.fill, page ) >= 3;
		// On a mid-gray page green, red and amber cannot be read: the message is in the text's colour.
		const message = function ( name ) {
			const own = MESSAGES[ name ][ ink === white ? 1 : 0 ];
			return contrast( own, page ) >= 4.5 ? own : ink;
		};
		return {
			page,
			good: message( 'good' ),
			bad: message( 'bad' ),
			warn: message( 'warn' ),
			line: border( text, page ),
			text,
			accent: usable ? theme.fill : ink,
			onAccent: usable ? theme.words : page,
			dark: ink === white,
		};
	}

	function css( c ) {
		return 'rgb(' + c[ 0 ] + ', ' + c[ 1 ] + ', ' + c[ 2 ] + ')';
	}

	/**
	 * Put the theme's colours, corners and font on the grid's element.
	 *
	 * @param {HTMLElement} host Grid element.
	 * @return {boolean} Whether the page behind it is dark.
	 */
	function dress( host ) {
		let page = null;
		for ( let n = host; n && ! page; n = n.parentElement ) {
			const c = colour( window.getComputedStyle( n ).backgroundColor );
			page = c && c[ 3 ] === 1 ? c : null;
		}
		const button =
			document.querySelector( '.single_add_to_cart_button' ) ||
			document.querySelector( '.tack-add-to-quote' );
		const own = window.getComputedStyle( host );
		const look = button ? window.getComputedStyle( button ) : null;
		const p = palette( {
			page,
			text: colour( own.color ),
			fill: look ? colour( look.backgroundColor ) : null,
			words: look ? colour( look.color ) : null,
		} );
		const vars = {
			'--tq-bg': css( p.page ),
			'--tq-color': css( p.text ),
			'--tq-good': css( p.good ),
			'--tq-bad': css( p.bad ),
			'--tq-warn': css( p.warn ),
			// A theme that sets its own keeps it.
			'--tq-input-border':
				p.line && ! own.getPropertyValue( '--tq-input-border' ).trim()
					? css( p.line )
					: '',
			'--tq-accent': css( p.accent ),
			'--tq-accent-text': css( p.onAccent ),
			'--tq-btn-radius': look ? look.borderTopLeftRadius : '',
			'--tq-btn-font': look ? look.fontFamily : '',
		};
		Object.keys( vars ).forEach( function ( name ) {
			if ( vars[ name ] ) {
				host.style.setProperty( name, vars[ name ] );
			}
		} );
		return p.dark;
	}

	// ── Drawing ─────────────────────────────────────────────────────────────

	let library = null;

	/**
	 * The shared grid script, loaded once.
	 *
	 * @return {Promise<?Object>} The library, or null.
	 */
	function loadLibrary() {
		if ( window.TackQuoteOptionGrid ) {
			return Promise.resolve( window.TackQuoteOptionGrid );
		}
		if ( ! library ) {
			library = new Promise( function ( resolve ) {
				const script = document.createElement( 'script' );
				script.src = config.scriptUrl;
				script.async = true;
				script.onload = function () {
					resolve( window.TackQuoteOptionGrid || null );
				};
				script.onerror = function () {
					resolve( null );
				};
				document.head.appendChild( script );
			} );
		}
		return library;
	}

	function draw( host ) {
		const productId = host.getAttribute( 'data-tack-option-grid' );
		return Promise.all( [
			post( config.gridUrl, { product: productId }, true ),
			loadLibrary(),
		] )
			.then( function ( got ) {
				const answer = got[ 0 ];
				const lib = got[ 1 ];
				if ( ! lib || ! answer || answer.status !== 'ok' ) {
					host.remove();
					return;
				}
				let netOf = {};
				lib.mount( host, {
					answer,
					productId,
					productName: answer.grid.name,
					t: translator( answer.text ),
					money: window.TackQuoteList.money,
					dark: dress( host ),
					inColumn: true,
					launcher: '#tack-quote-list-widget',
					canCart() {
						return answer.cart === true;
					},
					cart: cartOf( productId, post ),
					themeButton( button, second ) {
						( TackQuotes.buttonClass || 'button' )
							.split( /\s+/ )
							.filter( Boolean )
							.forEach( function ( name ) {
								button.classList.add( name );
							} );
						// WooCommerce's own class for a main button.
						if ( ! second ) {
							button.classList.add( 'alt' );
						}
					},
					price( lines ) {
						return post(
							config.checkUrl,
							{
								product: productId,
								lines: JSON.stringify( lines ),
							},
							true
						).then(
							function ( next ) {
								netOf = {};
								next.lines.forEach( function ( line ) {
									if ( typeof line.net === 'number' ) {
										netOf[ line.id ] = line.net;
									}
								} );
								return next;
							},
							function () {
								return null;
							}
						);
					},
					quote( lines ) {
						quoteRows( productId, lines, netOf ).forEach(
							window.TackQuoteList.add
						);
					},
					openQuote() {
						window.TackQuoteList.open();
					},
				} );
			} )
			.catch( function () {
				host.remove();
			} );
	}

	function start() {
		if ( ! window.TackQuoteList || ! config.gridUrl ) {
			return;
		}
		const hosts = document.querySelectorAll( '[data-tack-option-grid]' );
		if ( typeof window.IntersectionObserver !== 'function' ) {
			hosts.forEach( draw );
			return;
		}
		const near = new window.IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						near.unobserve( entry.target );
						draw( entry.target );
					}
				} );
			},
			{ rootMargin: '400px' }
		);
		hosts.forEach( function ( host ) {
			near.observe( host );
		} );
	}

	// Node tests (tests/js/) load this file with a stand-in jQuery; browsers have no `module`.
	if ( typeof module === 'object' && module && module.exports ) {
		module.exports = { cartOf, colour, dress, palette, post, quoteRows, translator };
		return;
	}
	$( start );
} )( jQuery );
