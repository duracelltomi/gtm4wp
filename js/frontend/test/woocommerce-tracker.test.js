/**
 * Targeted unit test for the classic WooCommerce tracker
 * (js/frontend/gtm4wp-woocommerce.js).
 *
 * The classic tracker is a large, DOM-driven file; this guards only the behavior
 * added for the block-editor Product Collection grid: a product rendered as
 * <li class="wc-block-product post-{ID}"> (with a server-injected
 * .gtm4wp_productdata span) must fire select_item when its product link is
 * clicked — the new selector wired into the click handler.
 *
 * Recipe (TC-9): set the bare globals the tracker reads, stub the jQuery + Google
 * Tag globals it touches, build a jsdom fixture, let the deferred process_pages()
 * run (fake timers), then dispatch a bubbling click and assert the dataLayer push.
 * gtm4wp_datalayer_max_timeout is 0 so select_item takes the no-redirect branch
 * (jsdom cannot navigate).
 */

// The bundle guards its boot with window.gtm4wp_woocommerce_inited so a re-injected
// copy cannot attach its document listeners twice (#71). That flag lives on window,
// which jsdom keeps for the whole file, so every test has to clear it before it
// boots the module again - otherwise the second and later tests silently get an
// early return and no listeners at all. Mirrors the blocks tracker's suite.
//
// TS-7/TS-14 (test-review T33): loading the module binds delegated listeners to
// the document (gtm4wp-woocommerce.js:503 click, capture:true, plus the cart-page
// click/keypress ones) and jest.isolateModules never detaches them - the wp-scripts
// jest preset shares ONE jsdom document across the whole file. Every leaked copy
// then answers the next test's dispatched event and pushes the same payload again.
//
// This used to be handled per-describe, which left the seven describes above the
// T24/T25 block leaking; the tests that came after them had to assert pushed SHAPE
// via find() instead of exact counts, and a comment said so. That is the shape of a
// defect being routed around rather than asserted (TS-14), so the capture is now
// file-wide: record here, detach in afterEach, and every test can count exactly.
let capturedDocListeners = [];
let originalDocAdd = null;

beforeEach( () => {
	delete window.gtm4wp_woocommerce_inited;

	capturedDocListeners = [];
	originalDocAdd = document.addEventListener;
	document.addEventListener = function ( type, fn, opts ) {
		capturedDocListeners.push( { type, fn, opts } );
		return originalDocAdd.call( this, type, fn, opts );
	};
} );

afterEach( () => {
	if ( originalDocAdd ) {
		document.addEventListener = originalDocAdd;
		originalDocAdd = null;
	}

	capturedDocListeners.forEach( ( { type, fn, opts } ) =>
		document.removeEventListener( type, fn, opts )
	);
	capturedDocListeners = [];
} );

// Same semantics as gtm4wp_make_sure_is_float in gtm4wp-ecommerce-generic.js
// (two decimals, non-finite is 0): a `parseFloat( v ) || 0` stand-in would hide #595.
const makeSureIsFloat = ( v ) => {
	let f = v;
	if ( 'string' === typeof f ) {
		f = parseFloat( f );
		if ( isNaN( f ) ) {
			f = 0;
		}
	} else if ( 'number' !== typeof f ) {
		f = 0;
	}
	f = parseFloat( f.toFixed( 2 ) );
	return isFinite( f ) ? f : 0;
};

const PRODUCT_DATA = {
	item_id: 42,
	item_name: 'PC Product',
	price: 5,
	productlink: 'https://shop/p42',
	internal_id: 42,
};

const FIXTURE =
	'<ul class="wc-block-product-template">' +
	'<li class="wc-block-product post-42 type-product">' +
	'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
	JSON.stringify( PRODUCT_DATA ) +
	"'></span>" +
	'<a class="wc-block-components-product-image__link" href="https://shop/p42">PC Product</a>' +
	'</li></ul>';

describe( 'gtm4wp-woocommerce Product Collection select_item', () => {
	beforeEach( () => {
		document.body.className = '';
		document.body.innerHTML = FIXTURE;

		// Bare globals the tracker reads (undeclared reads throw in strict mode).
		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0; // no-redirect select_item branch
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		// The tracker binds a few jQuery-only WooCommerce events; a chainable
		// no-op stub is enough (none of them fire in this test).
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	it( 'fires select_item when a Product Collection product link is clicked', () => {
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers(); // run the deferred process_pages(): binds the click listener

		// Drop the view_item_list impression fired for the span on load.
		global.gtm4wp_push_ecommerce.mockClear();

		document
			.querySelector( 'a' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'select_item'
		);
		expect( call ).toBeDefined();
		// The productlink is stripped before the push; the GA4 item id survives.
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42, item_name: 'PC Product' } )
		);
		expect( call[ 1 ][ 0 ] ).not.toHaveProperty( 'productlink' );
	} );
} );

describe( 'gtm4wp-woocommerce PDP add_to_cart validation guard (#274)', () => {
	const buildForm = ( requiredEmpty ) =>
		'<form class="cart" method="post" action="https://shop/p42">' +
		'<input type="text" name="addon"' +
		( requiredEmpty ? ' required' : ' value="filled"' ) +
		' />' +
		'<input type="hidden" name="gtm4wp_product_data" />' +
		'<input type="number" name="quantity" value="1" />' +
		// type=button (not submit) so jsdom does not attempt a real form
		// submission (requestSubmit is unimplemented); the tracker fires on the
		// click regardless of the button type.
		'<button type="button" class="single_add_to_cart_button">Add</button>' +
		'</form>';

	beforeEach( () => {
		document.body.className = '';

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_make_sure_is_float = makeSureIsFloat;
		global.gtm4wp_read_from_json = ( json ) => {
			const parsed = JSON.parse( json );
			delete parsed.productlink;
			delete parsed.internal_id;
			return parsed;
		};
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	const clickAddToCart = () => {
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers(); // binds the delegated click listener
		global.gtm4wp_push_ecommerce.mockClear();

		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		return global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
	};

	it( 'does not fire add_to_cart when a required field is empty', () => {
		document.body.innerHTML = buildForm( true );
		document.querySelector( '[name=gtm4wp_product_data]' ).value =
			JSON.stringify( PRODUCT_DATA );

		expect( clickAddToCart() ).toBeUndefined();
	} );

	it( 'fires add_to_cart when the form passes validation', () => {
		document.body.innerHTML = buildForm( false );
		document.querySelector( '[name=gtm4wp_product_data]' ).value =
			JSON.stringify( PRODUCT_DATA );

		const call = clickAddToCart();
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42 } )
		);
	} );

	// #595: price times quantity is rounded, and a missing price is 0.
	it.each( [
		[ 0.1, 0.3 ],
		[ undefined, 0 ],
	] )(
		'pushes value as a rounded number for price %p',
		( price, expected ) => {
			document.body.innerHTML = buildForm( false );
			document.querySelector( '[name=quantity]' ).value = '3';
			document.querySelector( '[name=gtm4wp_product_data]' ).value =
				JSON.stringify( { ...PRODUCT_DATA, price } );

			expect( clickAddToCart()[ 2 ].value ).toBe( expected );
		}
	);
} );

describe( 'gtm4wp-woocommerce shortcode add_to_cart button (#110)', () => {
	const SHORTCODE_DATA = {
		item_id: 42,
		item_name: 'Shortcode Product',
		price: 7,
	};

	beforeEach( () => {
		document.body.className = '';
		// [add_to_cart] shortcode: a .product wrapper with an add-to-cart button but
		// no .gtm4wp_productdata span; the data lives on the button (href="#" so
		// jsdom does not attempt a navigation).
		document.body.innerHTML =
			'<p class="product woocommerce add_to_cart_inline">' +
			'<a href="#" class="button add_to_cart_button ajax_add_to_cart product_type_simple">Add to cart</a>' +
			'</p>';
		document
			.querySelector( '.add_to_cart_button' )
			.setAttribute(
				'data-gtm4wp_product_data',
				JSON.stringify( SHORTCODE_DATA )
			);

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_make_sure_is_float = makeSureIsFloat;
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	it( 'fires add_to_cart from the button data when there is no list span', () => {
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();

		document
			.querySelector( '.add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42 } )
		);
		expect( call[ 1 ][ 0 ] ).toHaveProperty( 'quantity', 1 );
	} );

	// #595: the value is a number, also for a text or missing price.
	it.each( [
		[ '12.50', 12.5 ],
		[ undefined, 0 ],
	] )( 'pushes value as a number for price %p', ( price, expected ) => {
		document
			.querySelector( '.add_to_cart_button' )
			.setAttribute(
				'data-gtm4wp_product_data',
				JSON.stringify( { ...SHORTCODE_DATA, price } )
			);
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();

		document
			.querySelector( '.add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call[ 2 ].value ).toBe( expected );
	} );
} );

describe( 'gtm4wp-woocommerce variation id prefix (#383)', () => {
	// Parent product data as the server emits it: the gads id field is already
	// prefixed; item_id stays unprefixed.
	const PARENT_DATA = {
		item_id: 10,
		id: 'woocommerce_gpf_10',
		item_name: 'Parent',
		price: 5,
		internal_id: 10,
	};

	let handlers;

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	// Fires WooCommerce's found_variation handler with the given prefix and returns
	// the pushed view_item item. found_variation is bound through jQuery, so a
	// capturing jQuery stub records the handler and we invoke it directly.
	const fireFoundVariation = ( prefix, variationFields = {} ) => {
		document.body.className = '';
		document.body.innerHTML =
			'<form class="cart variations_form">' +
			'<input type="hidden" name="gtm4wp_product_data" />' +
			'</form>';
		document.querySelector( '[name=gtm4wp_product_data]' ).value =
			JSON.stringify( PARENT_DATA );

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		global.gtm4wp_remarketing_prod_id_prefix = prefix;
		global.gtm4wp_make_sure_is_float = ( v ) => parseFloat( v ) || 0;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();

		handlers = {};
		const jq = {
			on: ( ...args ) => {
				const evt = args[ 0 ];
				const fn = args[ args.length - 1 ];
				if ( typeof fn === 'function' ) {
					handlers[ evt ] = fn;
				}
				return jq;
			},
			trigger: () => jq,
			ajaxSuccess: () => jq,
		};
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers(); // binds the found_variation handler via the jQuery stub

		handlers.found_variation(
			{ target: document.querySelector( 'form' ) },
			{
				variation_id: 456,
				sku: 'VAR-SKU',
				display_price: 9.99,
				attributes: { attribute_pa_color: 'blue' },
				...variationFields,
			}
		);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'view_item'
		);
		return call && call[ 1 ][ 0 ];
	};

	it( 're-applies the id prefix to the selected variation', () => {
		const item = fireFoundVariation( 'woocommerce_gpf_' );
		expect( item ).toBeDefined();
		expect( item.id ).toBe( 'woocommerce_gpf_456' );
		expect( item.item_id ).toBe( 456 );
		expect( item.item_group_id ).toBe( 'woocommerce_gpf_10' );
		// #348: the variation view_item must carry an explicit quantity of 1.
		expect( item.quantity ).toBe( 1 );
	} );

	// #531: the purchase-basis price PHP adds wins over WooCommerce's
	// display_price; without it the display price is kept.
	it( 'prices the variation on the purchase basis when PHP supplies it', () => {
		expect( fireFoundVariation( '', { gtm4wp_price: 8.26 } ).price ).toBe(
			8.26
		);
	} );

	it( 'keeps the display price when PHP supplies no basis price', () => {
		expect( fireFoundVariation( '' ).price ).toBe( 9.99 );
	} );

	it( 'leaves the id unprefixed and numeric when no prefix is set', () => {
		const item = fireFoundVariation( '' );
		expect( item ).toBeDefined();
		expect( item.id ).toBe( 456 );
		expect( item.item_id ).toBe( 456 );
	} );
} );

describe( 'gtm4wp-woocommerce PDP span markup (#462)', () => {
	// The PDP product data ships in a hidden span, never in a form element:
	// WooCommerce's blockified Add to Cart + Options block scans the add-to-cart
	// hook output and renders a legacy full-page POST form when it finds an
	// input, which disabled the interactive add to cart on block themes. These
	// cases boot the tracker against the span-only markup; the input-based
	// fixtures elsewhere in this file stay valid on purpose, because the tracker
	// still reads [name=gtm4wp_product_data] as a cached-page fallback.
	let handlers;

	beforeEach( () => {
		document.body.className = '';

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		global.gtm4wp_remarketing_prod_id_prefix = '';
		global.gtm4wp_make_sure_is_float = ( v ) => parseFloat( v ) || 0;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_read_from_json = ( json ) => {
			const parsed = JSON.parse( json );
			delete parsed.productlink;
			delete parsed.internal_id;
			return parsed;
		};
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		handlers = {};
		const jq = {
			on: ( ...args ) => {
				const evt = args[ 0 ];
				const fn = args[ args.length - 1 ];
				if ( typeof fn === 'function' ) {
					handlers[ evt ] = fn;
				}
				return jq;
			},
			trigger: () => jq,
			ajaxSuccess: () => jq,
		};
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	const boot = () => {
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();
	};

	it( 'fires add_to_cart from the span with no plugin input in the form', () => {
		document.body.innerHTML =
			'<form class="cart" method="post" action="https://shop/p42">' +
			'<span class="gtm4wp_single_productdata" style="display:none"></span>' +
			'<input type="number" name="quantity" value="3" />' +
			'<button type="button" class="single_add_to_cart_button">Add</button>' +
			'</form>';
		document
			.querySelector( '.gtm4wp_single_productdata' )
			.setAttribute(
				'data-gtm4wp_product_data',
				JSON.stringify( PRODUCT_DATA )
			);

		boot();
		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42 } )
		);
		expect( call[ 1 ][ 0 ].quantity ).toBe( 3 );
	} );

	it( 'reads the span in the found_variation handler', () => {
		document.body.innerHTML =
			'<form class="cart variations_form">' +
			'<span class="gtm4wp_single_productdata" style="display:none"></span>' +
			'</form>';
		document.querySelector( '.gtm4wp_single_productdata' ).setAttribute(
			'data-gtm4wp_product_data',
			JSON.stringify( {
				item_id: 10,
				id: 10,
				item_name: 'Parent',
				price: 5,
				internal_id: 10,
			} )
		);

		boot();
		handlers.found_variation(
			{ target: document.querySelector( 'form' ) },
			{
				variation_id: 456,
				sku: 'VAR-SKU',
				display_price: 9.99,
				attributes: { attribute_pa_color: 'blue' },
			}
		);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'view_item'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ].item_id ).toBe( 456 );
		expect( call[ 1 ][ 0 ].item_group_id ).toBe( 10 );
	} );

	// #190: the server prints data-gtm4wp_product_data="" when wp_json_encode()
	// refuses the payload (a site filter supplying INF/NAN or over-deep nesting)
	// and "null" when such a filter returns null. Both single-product paths must
	// treat that as "no product data", exactly like the eight guarded
	// gtm4wp_read_json_from_node call sites do - not push [false]/NaN or throw.
	it( 'skips add_to_cart and returns false on an unencodable span payload (#190)', () => {
		document.body.innerHTML =
			'<form class="cart" method="post" action="https://shop/p42">' +
			'<span class="gtm4wp_single_productdata" style="display:none"></span>' +
			'<input type="number" name="quantity" value="3" />' +
			'<button type="button" class="single_add_to_cart_button">Add</button>' +
			'</form>';
		document
			.querySelector( '.gtm4wp_single_productdata' )
			.setAttribute( 'data-gtm4wp_product_data', '' );

		// The describe-level stub throws on invalid JSON; the REAL helper
		// (gtm4wp-ecommerce-generic.js) wraps JSON.parse and returns false for
		// a throw AND for a falsy parse. Model the real collaborator here, or
		// this case tests the stub instead of the tracker (TC-15 / UC-3).
		global.gtm4wp_read_from_json = ( json ) => {
			try {
				const parsed = JSON.parse( json );
				if ( parsed ) {
					delete parsed.productlink;
					return parsed;
				}
			} catch ( e ) {}
			return false;
		};

		boot();
		const tracked = window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form.cart' )
		);

		expect( tracked ).toBe( false );
		expect(
			global.gtm4wp_push_ecommerce.mock.calls.find(
				( c ) => c[ 0 ] === 'add_to_cart'
			)
		).toBeUndefined();
	} );

	it( 'ignores a "null" span payload in the found_variation handler (#190)', () => {
		document.body.innerHTML =
			'<form class="cart variations_form">' +
			'<span class="gtm4wp_single_productdata" style="display:none"></span>' +
			'</form>';
		document
			.querySelector( '.gtm4wp_single_productdata' )
			.setAttribute( 'data-gtm4wp_product_data', 'null' );

		boot();
		// Pre-#190 this threw: JSON.parse('null') passes the catch (it does not
		// throw) and the first property access on null raised a TypeError inside
		// the jQuery handler.
		expect( () =>
			handlers.found_variation(
				{ target: document.querySelector( 'form' ) },
				{
					variation_id: 456,
					sku: 'VAR-SKU',
					display_price: 9.99,
					attributes: { attribute_pa_color: 'blue' },
				}
			)
		).not.toThrow();

		expect(
			global.gtm4wp_push_ecommerce.mock.calls.find(
				( c ) => c[ 0 ] === 'view_item'
			)
		).toBeUndefined();
	} );
} );

describe( 'gtm4wp-woocommerce exposed add_to_cart trackers (#273)', () => {
	const PRODUCT = { item_id: 77, item_name: 'API Product', price: 12 };

	beforeEach( () => {
		document.body.className = '';
		document.body.innerHTML = '';

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_read_from_json = ( json ) => {
			const parsed = JSON.parse( json );
			delete parsed.productlink;
			delete parsed.internal_id;
			return parsed;
		};
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	it( 'exposes the add_to_cart trackers on window', () => {
		expect( typeof window.gtm4wp_track_single_add_to_cart ).toBe(
			'function'
		);
		expect( typeof window.gtm4wp_track_list_add_to_cart ).toBe(
			'function'
		);
	} );

	it( 'gtm4wp_track_single_add_to_cart tracks a form + button directly', () => {
		// What a theme with its own AJAX add to cart would call from its success
		// handler, instead of copying the tracker (#273).
		document.body.innerHTML =
			'<form class="cart">' +
			'<input type="hidden" name="gtm4wp_product_data" />' +
			'<input type="number" name="quantity" value="2" />' +
			'<button type="button" class="single_add_to_cart_button">Add</button>' +
			'</form>';
		document.querySelector( '[name=gtm4wp_product_data]' ).value =
			JSON.stringify( PRODUCT );

		const tracked = window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form.cart' )
		);

		expect( tracked ).toBe( true );
		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 77 } )
		);
		// Number, not the string the input carries: every quantity site parses
		// before reporting so the type is the same on every surface (#79).
		expect( call[ 1 ][ 0 ].quantity ).toBe( 2 );
	} );

	it( 'gtm4wp_track_list_add_to_cart tracks a list button directly', () => {
		document.body.innerHTML =
			'<div class="product">' +
			'<span class="gtm4wp_productdata"></span>' +
			'<a class="add_to_cart_button product_type_simple">Add</a>' +
			'</div>';
		document
			.querySelector( '.gtm4wp_productdata' )
			.setAttribute(
				'data-gtm4wp_product_data',
				JSON.stringify( PRODUCT )
			);

		const tracked = window.gtm4wp_track_list_add_to_cart(
			document.querySelector( '.add_to_cart_button' )
		);

		expect( tracked ).toBe( true );
		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 77 } )
		);
	} );
} );

describe( 'gtm4wp-woocommerce list attribution cookie (#405)', () => {
	const LIST_PRODUCT = {
		item_id: 42,
		item_name: 'PC Product',
		price: 5,
		productlink: 'https://shop/p42',
		internal_id: 42,
		item_list_name: 'Summer Sale',
		item_list_id: 'summer-sale',
	};

	const setCommonGlobals = () => {
		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };
		window.gtm4wp_list_attribution = 1; // opt-in ON

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_store_item_list_attribution = jest.fn();
		// A faithful merge helper so tests can assert the enriched item, not just
		// that the call happened.
		global.gtm4wp_apply_stored_item_list = ( item, id ) => {
			const stored = {
				42: {
					item_list_name: 'Summer Sale',
					item_list_id: 'summer-sale',
				},
			};
			if ( item && id && ! item.item_list_name && stored[ id ] ) {
				item.item_list_name = stored[ id ].item_list_name;
				item.item_list_id = stored[ id ].item_list_id;
			}
			return item;
		};
		// exclude-aware reads so internal_id survives when the tracker keeps it.
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};
		global.gtm4wp_read_from_json = (
			json,
			exclude = [ 'productlink', 'internal_id' ]
		) => {
			const parsed = JSON.parse( json );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
	};

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
		delete window.gtm4wp_list_attribution;
	} );

	it( 'writes the list attribution cookie on a select_item click', () => {
		document.body.className = '';
		document.body.innerHTML =
			'<ul class="products"><li class="product">' +
			'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
			JSON.stringify( LIST_PRODUCT ) +
			"'></span>" +
			'<a href="https://shop/p42">PC Product</a>' +
			'</li></ul>';
		setCommonGlobals();

		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();

		document
			.querySelector( 'a' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		expect(
			global.gtm4wp_store_item_list_attribution
		).toHaveBeenCalledWith( 42, 'Summer Sale', 'summer-sale' );
	} );

	it( 'does not write the cookie when the option is off', () => {
		document.body.className = '';
		document.body.innerHTML =
			'<ul class="products"><li class="product">' +
			'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
			JSON.stringify( LIST_PRODUCT ) +
			"'></span>" +
			'<a href="https://shop/p42">PC Product</a>' +
			'</li></ul>';
		setCommonGlobals();
		window.gtm4wp_list_attribution = 0; // opt-in OFF

		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();

		document
			.querySelector( 'a' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		expect(
			global.gtm4wp_store_item_list_attribution
		).not.toHaveBeenCalled();
	} );

	it( 'carries the stored list onto a product-page add_to_cart', () => {
		document.body.className = '';
		document.body.innerHTML =
			'<form class="cart">' +
			'<input type="hidden" name="gtm4wp_product_data" value=\'' +
			JSON.stringify( {
				item_id: 42,
				price: 5,
				internal_id: 42,
				productlink: 'https://shop/p42',
			} ) +
			"' />" +
			'<input type="number" name="quantity" value="1" />' +
			'<button type="button" class="single_add_to_cart_button">Add</button>' +
			'</form>';
		setCommonGlobals();

		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();

		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				item_id: 42,
				item_list_name: 'Summer Sale',
				item_list_id: 'summer-sale',
			} )
		);
		// internal_id must not leak into the pushed item.
		expect( call[ 1 ][ 0 ] ).not.toHaveProperty( 'internal_id' );
	} );
} );

describe( 'gtm4wp-woocommerce CheckoutWC compatibility (#385)', () => {
	// CheckoutWC replaces the checkout template (no body.woocommerce-checkout),
	// so the tracker must bind add_shipping_info / add_payment_info to
	// CheckoutWC's own cfw_step_changed event when the option is on.
	const setGlobals = () => {
		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		// Checkout products/value the step handlers read (server-populated on the
		// real checkout page).
		window.gtm4wp_checkout_products = [ { item_id: 1, price: 25 } ];
		window.gtm4wp_checkout_value = 50;

		// Each test here simulates a fresh page load, and a fresh page load means a
		// fresh window - so the "already reported" state the bundle now preserves
		// across a re-injection (#82) starts empty. jsdom keeps one window for the
		// whole file, so it has to be cleared explicitly; before #82 the module body
		// wiped it on every load, which is precisely the bug.
		delete window.gtm4wp_checkout_step_fired;
		delete window.gtm4wp_view_item_fired_during_pageload;
		delete window.gtm4wp_first_container_id;

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		// CheckoutWC fires its events with jQuery, so the stand-in records every
		// handler together with its target. It is no more permissive than jQuery:
		// a handler only runs through jQuery's own call shape (event, extra args),
		// and a native addEventListener() listener is never reached by it.
		jqBound = [];
		const make = ( selector ) => {
			const target =
				'string' === typeof selector
					? document.querySelector( selector )
					: selector;
			const jq = {
				on: ( events, fn ) => {
					String( events )
						.split( ' ' )
						.forEach( ( evt ) =>
							jqBound.push( [ target, evt, fn ] )
						);
					return jq;
				},
				trigger: () => jq,
				ajaxSuccess: () => jq,
			};
			return jq;
		};
		global.jQuery = jest.fn( make );

		jest.useFakeTimers();
	};

	// A CheckoutWC checkout page: no body.woocommerce-checkout, but the standard
	// WooCommerce shipping/payment method inputs (which CheckoutWC keeps) and its
	// form.checkout.
	const CHECKOUT_DOM =
		'<form class="checkout">' +
		'<input type="radio" name="shipping_method[0]" value="flat_rate:1" checked />' +
		'<div class="payment_methods">' +
		'<input type="radio" name="payment_method" value="cod" checked />' +
		'</div>' +
		'</form>';

	let jqBound = [];

	const boot = () => {
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers(); // binds the CheckoutWC handlers in process_pages()
	};

	const bound = ( target, evt ) =>
		jqBound.filter( ( b ) => b[ 0 ] === target && b[ 1 ] === evt );

	// What CheckoutWC does on a step change (checkout.js):
	//   jQuery( document.body ).trigger( 'cfw_step_changed', 'payment-method' )
	// i.e. the step is the second handler argument, never event.detail.
	const dispatchStep = ( step ) =>
		bound( document.body, 'cfw_step_changed' ).forEach( ( b ) =>
			b[ 2 ].call( document.body, { type: 'cfw_step_changed' }, step )
		);

	// What CheckoutWC does on submit: triggerHandler( 'checkout_place_order' ) on
	// the form, which reaches only handlers bound on the form itself (#328).
	const placeOrder = () =>
		bound(
			document.querySelector( 'form.checkout' ),
			'checkout_place_order'
		)
			.slice( 0 )
			.forEach( ( b ) => b[ 2 ]() );

	const calls = ( event ) =>
		global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === event
		);

	afterEach( () => {
		jqBound = [];

		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
		delete window.gtm4wp_checkoutwc;
		delete window.gtm4wp_checkout_products;
		delete window.gtm4wp_checkout_value;
	} );

	it( 'fires add_shipping_info and add_payment_info on the payment step', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1; // opt-in ON

		boot();
		dispatchStep( 'payment-method' );

		const shipping = calls( 'add_shipping_info' );
		const payment = calls( 'add_payment_info' );
		expect( shipping ).toHaveLength( 1 );
		expect( payment ).toHaveLength( 1 );
		// The selected method reaches the event (assert the effect, not just the call).
		expect( shipping[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( {
				shipping_tier: 'flat_rate:1',
				value: 50,
			} )
		);
		expect( payment[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( { payment_type: 'cod', value: 50 } )
		);
	} );

	it( 'listens to the jQuery cfw_step_changed event on body, not a native event', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1;

		const addEventListener = jest.spyOn( document, 'addEventListener' );
		boot();
		const nativeBinds = addEventListener.mock.calls.filter(
			( c ) => 'cfw_step_changed' === c[ 0 ]
		);
		addEventListener.mockRestore();

		// CheckoutWC fires it with jQuery, which never reaches a native listener.
		expect( nativeBinds ).toHaveLength( 0 );
		expect( bound( document.body, 'cfw_step_changed' ) ).toHaveLength( 1 );
	} );

	it( 'fires only add_shipping_info when the shipping step opens', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1;

		boot();
		dispatchStep( 'shipping-method' );

		expect( calls( 'add_shipping_info' ) ).toHaveLength( 1 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 0 );
	} );

	it( 'ignores a step change with an unknown or missing step', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1;

		boot();
		dispatchStep( 'customer-info' );
		dispatchStep( undefined );
		dispatchStep( { step: 'payment-method' } );

		expect( calls( 'add_shipping_info' ) ).toHaveLength( 0 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 0 );
	} );

	it( 'does not fire the same step twice across repeated step changes', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1;

		boot();
		dispatchStep( 'shipping-method' ); // add_shipping_info
		dispatchStep( 'payment-method' ); // add_payment_info (shipping already fired)
		dispatchStep( 'payment-method' ); // nothing new

		expect( calls( 'add_shipping_info' ) ).toHaveLength( 1 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 1 );
	} );

	it( 'reports the missing steps once when the order is submitted', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1;

		boot();
		// CheckoutWC calls triggerHandler( 'checkout_place_order' ) on the form, so
		// the fallback has to be bound on the form (CheckoutWC has no
		// cfw_before_submit event).
		expect(
			bound(
				document.querySelector( 'form.checkout' ),
				'checkout_place_order'
			).length
		).toBeGreaterThan( 0 );
		expect( bound( document.body, 'cfw_before_submit' ) ).toHaveLength( 0 );

		placeOrder();
		placeOrder();

		expect( calls( 'add_shipping_info' ) ).toHaveLength( 1 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 1 );
	} );

	it( 'never throws into CheckoutWC when reporting a step fails', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 1;
		global.gtm4wp_push_ecommerce = jest.fn( () => {
			throw new Error( 'push failed' );
		} );

		boot();

		// CheckoutWC triggers the event inside the try block that then selects the
		// next tab, so a throw here would keep the shopper on the current step.
		expect( () => dispatchStep( 'payment-method' ) ).not.toThrow();
		expect( () => placeOrder() ).not.toThrow();
		// Not swallowed: the error surfaces on a timer instead (gtm4wp_run_isolated).
		expect( () => jest.runOnlyPendingTimers() ).toThrow( 'push failed' );
	} );

	it( 'does not bind the CheckoutWC handlers when the option is off', () => {
		document.body.className = '';
		document.body.innerHTML = CHECKOUT_DOM;
		setGlobals();
		window.gtm4wp_checkoutwc = 0; // opt-in OFF

		boot();
		dispatchStep( 'payment-method' );
		placeOrder();

		expect( bound( document.body, 'cfw_step_changed' ) ).toHaveLength( 0 );
		expect( calls( 'add_shipping_info' ) ).toHaveLength( 0 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 0 );
	} );
} );

describe( 'gtm4wp-woocommerce checkout submit handlers never throw (#472)', () => {
	// WooCommerce's classic submit handler calls checkout_place_order with no
	// try/catch; a throw there posts the form natively and skips gateway JS.
	let jqHandlers;
	let jqBound;

	const setGlobals = () => {
		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.gtm4wp_checkout_products = [ { item_id: 1, price: 25 } ];
		window.gtm4wp_checkout_value = 50;
		delete window.gtm4wp_checkout_step_fired;

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_read_json_from_node = () => false;

		// Records the target too (#328): a stand-in keyed by event name alone
		// cannot tell a body listener from a form listener.
		jqHandlers = {};
		jqBound = [];
		const make = ( target ) => {
			const jq = {
				on: ( events, fn ) => {
					String( events )
						.split( ' ' )
						.forEach( ( evt ) => {
							jqHandlers[ evt ] = fn;
							jqBound.push( [ target, evt ] );
						} );
					return jq;
				},
				trigger: () => jq,
				ajaxSuccess: () => jq,
			};
			return jq;
		};
		global.jQuery = jest.fn( make );

		jest.useFakeTimers();
	};

	const bound = ( target, evt ) =>
		jqBound.filter( ( b ) => b[ 0 ] === target && b[ 1 ] === evt );

	const CHECKOUT_DOM =
		'<form class="checkout">' +
		'<input type="radio" name="shipping_method[0]" value="flat_rate:1" checked />' +
		'<div class="payment_methods">' +
		'<input type="radio" name="payment_method" value="stripe" checked />' +
		'</div></form>';

	const boot = ( bodyClass ) => {
		document.body.className = bodyClass;
		document.body.innerHTML = CHECKOUT_DOM;
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers(); // process_pages() binds the jQuery handlers
	};

	const calls = ( event ) =>
		global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === event
		);

	afterEach( () => {
		jest.useRealTimers();
		global.gtm4wp_currency = 'EUR';
		delete window.gtm4wp_checkoutwc;
		delete window.gtm4wp_datalayer_max_timeout;
		delete window.gtm4wp_checkout_products;
		delete window.gtm4wp_checkout_value;
	} );

	it( 'still reports both steps on a classic checkout submit', () => {
		setGlobals();
		boot( 'woocommerce-checkout' );

		expect( jqHandlers.checkout_place_order() ).toBeUndefined();
		expect( calls( 'add_shipping_info' ) ).toHaveLength( 1 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 1 );
	} );

	it( 'does not throw into WooCommerce when a head-block global is missing', () => {
		setGlobals();
		boot( 'woocommerce-checkout' );
		delete global.gtm4wp_currency;

		let result;
		expect( () => {
			result = jqHandlers.checkout_place_order();
		} ).not.toThrow();
		expect( result ).not.toBe( false );
		expect( global.gtm4wp_push_ecommerce ).not.toHaveBeenCalled();

		// The error is not swallowed: it surfaces on a timer instead.
		expect( () => jest.runOnlyPendingTimers() ).toThrow( ReferenceError );
	} );

	it( 'reports both steps from the CheckoutWC submit fallback', () => {
		// The presence half of the missing-global case below.
		setGlobals();
		window.gtm4wp_checkoutwc = 1;
		boot( '' );

		jqHandlers.checkout_place_order();

		expect( calls( 'add_shipping_info' ) ).toHaveLength( 1 );
		expect( calls( 'add_payment_info' ) ).toHaveLength( 1 );
	} );

	it( 'does not throw from the CheckoutWC submit fallback either', () => {
		setGlobals();
		window.gtm4wp_checkoutwc = 1;
		boot( '' );
		delete global.gtm4wp_currency;

		expect( () => jqHandlers.checkout_place_order() ).not.toThrow();
		// The handler did run and fail: nothing pushed, the error deferred.
		expect( global.gtm4wp_push_ecommerce ).not.toHaveBeenCalled();
		expect( () => jest.runOnlyPendingTimers() ).toThrow( ReferenceError );
	} );

	it( 'binds checkout_place_order only where WooCommerce dispatches it (#328)', () => {
		// WooCommerce fires it with triggerHandler() on the form: no bubbling.
		setGlobals();
		window.gtm4wp_checkoutwc = 1;
		boot( 'woocommerce-checkout' );

		expect( bound( 'form.checkout', 'checkout_place_order' ) ).toHaveLength(
			1
		);
		expect( bound( document.body, 'checkout_place_order' ) ).toHaveLength(
			0
		);
		// CheckoutWC has no cfw_before_submit event; nothing may wait for it.
		expect( bound( document.body, 'cfw_before_submit' ) ).toHaveLength( 0 );
	} );

	it( 'binds the CheckoutWC submit fallback on the form when the body class is missing', () => {
		setGlobals();
		window.gtm4wp_checkoutwc = 1;
		boot( '' );

		expect( bound( 'form.checkout', 'checkout_place_order' ) ).toHaveLength(
			1
		);
		expect( bound( document.body, 'cfw_before_submit' ) ).toHaveLength( 0 );
	} );
} );

describe( 'gtm4wp-woocommerce found_variation never throws into WooCommerce (#327)', () => {
	// WooCommerce triggers found_variation mid-way through its variation form
	// code (reset link, has_changed event, the AJAX path's unblock).
	afterEach( () => {
		jest.useRealTimers();
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	it( 'contains a throw and still surfaces it on a timer', () => {
		document.body.className = '';
		document.body.innerHTML =
			'<form class="cart variations_form">' +
			'<input type="hidden" name="gtm4wp_product_data" />' +
			'</form>';
		document.querySelector( '[name=gtm4wp_product_data]' ).value =
			JSON.stringify( {
				item_id: 10,
				id: 10,
				price: 5,
				internal_id: 10,
			} );

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		global.gtm4wp_remarketing_prod_id_prefix = '';
		global.gtm4wp_make_sure_is_float = ( v ) => parseFloat( v ) || 0;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;

		// A third-party push wrapper that throws.
		global.gtm4wp_push_ecommerce = jest.fn( () => {
			throw new TypeError( 'push wrapper failed' );
		} );

		const handlers = {};
		const jq = {
			on: ( ...args ) => {
				const fn = args[ args.length - 1 ];
				if ( typeof fn === 'function' ) {
					handlers[ args[ 0 ] ] = fn;
				}
				return jq;
			},
			trigger: () => jq,
			ajaxSuccess: () => jq,
		};
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();

		expect( () =>
			handlers.found_variation(
				{ target: document.querySelector( 'form' ) },
				{ variation_id: 456, sku: '', display_price: 9, attributes: {} }
			)
		).not.toThrow();
		expect( global.gtm4wp_push_ecommerce ).toHaveBeenCalledWith(
			'view_item',
			expect.any( Array ),
			expect.any( Object )
		);
		expect( () => jest.runOnlyPendingTimers() ).toThrow( TypeError );
	} );
} );

// ---------------------------------------------------------------------------
// Branch/isolation coverage for the classic tracker's cart-page quantity change,
// remove-from-cart links, grouped/variable/disabled add_to_cart, view_item_list
// chunking and the QuickView / found_variation JSON.parse guards (test-review
// gaps T24/T25).
//
// TS-7 (T26, widened to the whole file by T33): the document-listener capture and
// detach now live in the file-level beforeEach/afterEach at the top, so no describe
// can leak a listener into the next one and every click-driven test below asserts
// EXACT counts.
// ---------------------------------------------------------------------------

// The bare globals every classic-tracker test needs (undeclared reads throw in
// strict mode); factored out because the new describes below all share them.
const applyWooGlobals = () => {
	global.gtm4wp_datalayer_name = 'dataLayer';
	global.gtm4wp_currency = 'EUR';
	global.gtm4wp_product_per_impression = 0;
	global.gtm4wp_clear_ecommerce = false;
	global.gtm4wp_console_log = false;
	global.gtm4wp_use_sku_instead = false;
	window.dataLayer = [];
	window.gtm4wp_datalayer_max_timeout = 0;
	window.google_tag_manager = { 'GTM-TEST': {} };

	global.gtm4wp_push_ecommerce = jest.fn();
	global.gtm4wp_make_sure_is_float = makeSureIsFloat;
	global.gtm4wp_read_from_json = (
		json,
		exclude = [ 'productlink', 'internal_id' ]
	) => {
		const parsed = JSON.parse( json );
		exclude.forEach( ( k ) => delete parsed[ k ] );
		return parsed;
	};
	global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
		const raw = el && el.dataset && el.dataset[ key ];
		if ( ! raw ) {
			return false;
		}
		const parsed = JSON.parse( raw );
		exclude.forEach( ( k ) => delete parsed[ k ] );
		return parsed;
	};
};

const cleanupWooGlobals = () => {
	jest.useRealTimers();
	delete window.google_tag_manager;
	delete window.gtm4wp_datalayer_max_timeout;
};

// Loads the bundle and runs the deferred process_pages() that binds its listeners.
// The file-level beforeEach/afterEach above record and detach them, so the count of
// listeners a load added is readable from capturedDocListeners.
const bootWithCapture = () => {
	jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
	jest.runAllTimers(); // run the deferred process_pages(): binds the listeners
};

describe( 'gtm4wp-woocommerce cart page quantity change (T25)', () => {
	const CART_PRODUCT = { item_id: 42, item_name: 'Cart Product', price: 10 };

	// A classic cart row: the qty input's HTML value attribute is the baseline
	// (defaultValue) the handler compares against; the .remove cell carries the
	// product JSON.
	const cartFixture = ( defaultQty, product = CART_PRODUCT ) =>
		'<form class="woocommerce-cart-form"><table><tbody>' +
		'<tr class="cart_item">' +
		'<td class="product-remove">' +
		'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
		JSON.stringify( product ) +
		"'>x</a></td>" +
		'<td class="product-quantity">' +
		'<input type="number" class="qty" value="' +
		defaultQty +
		'" /></td>' +
		'</tr>' +
		'</tbody></table>' +
		// type=button (not submit) so jsdom does not attempt a real form
		// submission (requestSubmit is unimplemented); the cart handler fires on
		// the click regardless of the button type.
		'<button type="button" name="update_cart">Update cart</button>' +
		'</form>';

	beforeEach( () => {
		document.body.className = 'woocommerce-cart'; // binds the cart listeners
		applyWooGlobals();
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	afterEach( cleanupWooGlobals );

	// Boot, change the visible quantity, then click "Update cart".
	const clickUpdateCart = ( newQty ) => {
		bootWithCapture();
		global.gtm4wp_push_ecommerce.mockClear();

		document.querySelector( 'input.qty' ).value = String( newQty );
		document
			.querySelector( '[name=update_cart]' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		return global.gtm4wp_push_ecommerce.mock.calls;
	};

	it( 'fires a single add_to_cart with the net delta on a quantity increase', () => {
		document.body.innerHTML = cartFixture( 2 ); // baseline qty 2
		const calls = clickUpdateCart( 5 ); // raise to 5 => +3

		const adds = calls.filter( ( c ) => c[ 0 ] === 'add_to_cart' );
		expect( adds ).toHaveLength( 1 );
		expect( adds[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42, quantity: 3 } )
		);
		// value = price (10) * net delta (3).
		expect( adds[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( { currency: 'EUR', value: 30 } )
		);
		expect(
			calls.filter( ( c ) => c[ 0 ] === 'remove_from_cart' )
		).toHaveLength( 0 );
	} );

	it( 'fires a single remove_from_cart with the net delta on a quantity decrease', () => {
		document.body.innerHTML = cartFixture( 5 ); // baseline qty 5
		const calls = clickUpdateCart( 2 ); // lower to 2 => -3

		const removes = calls.filter( ( c ) => c[ 0 ] === 'remove_from_cart' );
		expect( removes ).toHaveLength( 1 );
		expect( removes[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42, quantity: 3 } )
		);
		// value = price (10) * net delta (3).
		expect( removes[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( { value: 30 } )
		);
		expect(
			calls.filter( ( c ) => c[ 0 ] === 'add_to_cart' )
		).toHaveLength( 0 );
	} );

	// #595: the delta value is rounded in both directions.
	it.each( [
		[ 1, 4, 'add_to_cart' ],
		[ 4, 1, 'remove_from_cart' ],
	] )( 'pushes a rounded value for %p -> %p (%s)', ( from, to, event ) => {
		document.body.innerHTML = cartFixture( from, {
			...CART_PRODUCT,
			price: 0.1,
		} );
		const calls = clickUpdateCart( to ).filter( ( c ) => c[ 0 ] === event );
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 2 ].value ).toBe( 0.3 );
	} );
} );

describe( 'gtm4wp-woocommerce remove-from-cart links (T25)', () => {
	const REMOVE_PRODUCT = { item_id: 55, item_name: 'Removed', price: 8 };

	beforeEach( () => {
		document.body.className = '';
		applyWooGlobals();
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	afterEach( cleanupWooGlobals );

	// The remove-link path lives inside the always-bound delegated click listener.
	// With the file-level detach in place there is exactly one live copy of it, so
	// these assert the exact number of pushes - a leaked second copy would double
	// every count and fail here rather than pass quietly (T33).
	const clickRemove = () => {
		bootWithCapture();
		global.gtm4wp_push_ecommerce.mockClear();
		document
			.querySelector( 'a.remove' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		return global.gtm4wp_push_ecommerce.mock.calls;
	};

	it( 'reads the removed quantity from the cart-row qty input', () => {
		document.body.innerHTML =
			'<table><tbody><tr class="cart_item">' +
			'<td class="product-remove">' +
			'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( REMOVE_PRODUCT ) +
			"'>x</a></td>" +
			'<td class="product-quantity">' +
			'<input type="number" class="qty" value="3" /></td>' +
			'</tr></tbody></table>';

		const removes = clickRemove().filter(
			( c ) => c[ 0 ] === 'remove_from_cart'
		);
		expect( removes ).toHaveLength( 1 );
		const call = removes[ 0 ];
		// qty parsed from the input value (3, as a number - #79); value = price (8) * 3.
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 55, quantity: 3 } )
		);
		expect( call[ 2 ] ).toEqual(
			expect.objectContaining( { currency: 'EUR', value: 24 } )
		);
	} );

	// #595: a line without a price is removed with value 0, not NaN.
	it( 'pushes value 0 for a line without a price', () => {
		document.body.innerHTML =
			'<table><tbody><tr class="cart_item">' +
			'<td class="product-remove">' +
			'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( { item_id: 55, item_name: 'Removed' } ) +
			"'>x</a></td>" +
			'<td class="product-quantity">' +
			'<input type="number" class="qty" value="3" /></td>' +
			'</tr></tbody></table>';

		const removes = clickRemove().filter(
			( c ) => c[ 0 ] === 'remove_from_cart'
		);
		expect( removes ).toHaveLength( 1 );
		expect( removes[ 0 ][ 2 ].value ).toBe( 0 );
	} );

	it( 'reads the removed quantity from the mini-cart .quantity text', () => {
		document.body.innerHTML =
			'<ul><li class="mini_cart_item">' +
			'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( REMOVE_PRODUCT ) +
			"'>x</a>" +
			'<span class="quantity">2 &times; $8.00</span>' +
			'</li></ul>';

		const removes = clickRemove().filter(
			( c ) => c[ 0 ] === 'remove_from_cart'
		);
		expect( removes ).toHaveLength( 1 );
		const call = removes[ 0 ];
		// parseInt( '2 × $8.00' ) === 2; value = price (8) * 2.
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 55, quantity: 2 } )
		);
		expect( call[ 2 ] ).toEqual( expect.objectContaining( { value: 16 } ) );
	} );

	it( 'does not fire remove_from_cart when the resolved quantity is zero', () => {
		document.body.innerHTML =
			'<ul><li class="mini_cart_item">' +
			'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( REMOVE_PRODUCT ) +
			"'>x</a>" +
			'<span class="quantity">0</span>' +
			'</li></ul>';

		expect(
			clickRemove().filter( ( c ) => c[ 0 ] === 'remove_from_cart' )
		).toHaveLength( 0 );
	} );

	it( 'does not fire remove_from_cart when a cart-row qty input is zero', () => {
		// The mini-cart case above always passed: parseInt gave a real 0 and the
		// strict `0 === qty` guard matched. The cart page handed that guard the
		// input's string '0', which never matched, so a zero-quantity line fired
		// an event there while the mini-cart suppressed it - the two surfaces
		// disagreed on whether this is an event at all (#79). The sibling test
		// existed for the working surface only, which is why nothing caught it.
		document.body.innerHTML =
			'<table><tbody><tr class="cart_item">' +
			'<td class="product-remove">' +
			'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( REMOVE_PRODUCT ) +
			"'>x</a></td>" +
			'<td class="product-quantity">' +
			'<input type="number" class="qty" value="0" /></td>' +
			'</tr></tbody></table>';

		expect(
			clickRemove().filter( ( c ) => c[ 0 ] === 'remove_from_cart' )
		).toHaveLength( 0 );
	} );

	it( 'binds no further listeners when the bundle is loaded twice (#71)', () => {
		// A re-injected bundle (AJAX navigation, a page builder duplicating the
		// handle) used to attach every document listener a second time and
		// double-push each ecommerce event.
		//
		// Both halves are asserted now (T33): the second load adds no listener,
		// AND one click still produces exactly one push. The push half used to be
		// impossible in this file because leaked listeners from earlier describes
		// made counts meaningless - which is precisely the symptom #71 names,
		// recorded as a harness quirk instead of being asserted.
		document.body.innerHTML =
			'<table><tbody><tr class="cart_item">' +
			'<td class="product-remove">' +
			'<a href="#" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( REMOVE_PRODUCT ) +
			"'>x</a></td>" +
			'<td class="product-quantity">' +
			'<input type="number" class="qty" value="1" /></td>' +
			'</tr></tbody></table>';

		const before = capturedDocListeners.length;
		bootWithCapture();
		const afterFirst = capturedDocListeners.length;
		expect( afterFirst ).toBeGreaterThan( before );

		// Second load with the guard flag left in place, exactly as the second copy
		// of the bundle would find it.
		bootWithCapture();
		expect( capturedDocListeners ).toHaveLength( afterFirst );

		global.gtm4wp_push_ecommerce.mockClear();
		document
			.querySelector( 'a.remove' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		expect(
			global.gtm4wp_push_ecommerce.mock.calls.filter(
				( c ) => c[ 0 ] === 'remove_from_cart'
			)
		).toHaveLength( 1 );
	} );

	it( 'keeps the de-dupe state a second copy of the bundle would have reset (#82)', () => {
		// #71's guard lives INSIDE process_pages(), so it protects nothing written
		// above it. The module body's state initializers used to run unconditionally
		// on every re-injection, and the first copy's still-attached listeners then
		// read a freshly emptied gtm4wp_checkout_step_fired - re-firing
		// add_payment_info / add_shipping_info and resetting the page-load view_item
		// suppression, which is the double-push #71 exists to prevent, by another
		// route. Asserting the state directly rather than the pushes: the listener
		// leak documented above makes push counts unreliable in this file.
		document.body.innerHTML = '';
		delete window.gtm4wp_checkout_step_fired;
		delete window.gtm4wp_view_item_fired_during_pageload;
		delete window.gtm4wp_first_container_id;

		bootWithCapture();
		expect( window.gtm4wp_checkout_step_fired ).toEqual( [] );

		// State the first copy's listeners have accumulated by now.
		window.gtm4wp_checkout_step_fired.push( 'payment_method' );
		window.gtm4wp_view_item_fired_during_pageload = true;
		window.gtm4wp_first_container_id = 0;

		// The re-injected copy: its module body re-runs in full.
		bootWithCapture();

		expect( window.gtm4wp_checkout_step_fired ).toEqual( [
			'payment_method',
		] );
		expect( window.gtm4wp_view_item_fired_during_pageload ).toBe( true );
		// 0 is a legitimate container index (it is a loop counter), so a
		// `x = x || ''` initializer would wrongly reset it - hence the typeof test.
		expect( window.gtm4wp_first_container_id ).toBe( 0 );
	} );
} );

/**
 * The classic cart's Undo restores a removed line over AJAX and keeps only the
 * cart form from the response, so the server-side add_to_cart never reached the
 * page. The tracker replays the line it saw removed when that request succeeds.
 */
describe( 'gtm4wp-woocommerce classic cart Undo', () => {
	const LINE = { item_id: 55, item_name: 'Removed', price: 8 };
	let ajaxSuccessCb;

	beforeEach( () => {
		document.body.className = '';
		applyWooGlobals();
		ajaxSuccessCb = undefined;
		const jq = {
			on: () => jq,
			trigger: () => jq,
			ajaxSuccess: ( fn ) => {
				ajaxSuccessCb = fn;
				return jq;
			},
		};
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();

		document.body.innerHTML =
			'<table><tbody><tr class="cart_item">' +
			'<td class="product-remove">' +
			'<a href="/cart/?remove_item=key-1&amp;_wpnonce=n" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( LINE ) +
			"'>x</a></td>" +
			'<td class="product-quantity">' +
			'<input type="number" class="qty" value="2" /></td>' +
			'</tr></tbody></table>';
	} );

	afterEach( cleanupWooGlobals );

	const removeThenUndo = ( undoUrl ) => {
		bootWithCapture();
		global.gtm4wp_push_ecommerce.mockClear();
		document
			.querySelector( 'a.remove' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		ajaxSuccessCb( {}, {}, { url: undoUrl } );
		return global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
	};

	it( 'pushes add_to_cart for the removed line when its Undo succeeds', () => {
		const adds = removeThenUndo( '/cart/?undo_item=key-1&_wpnonce=n' );

		expect( adds ).toHaveLength( 1 );
		expect( adds[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 55, quantity: 2 } )
		);
		expect( adds[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( { currency: 'EUR', value: 16 } )
		);

		// The same Undo answered twice is still one re-add.
		ajaxSuccessCb( {}, {}, { url: '/cart/?undo_item=key-1&_wpnonce=n' } );
		expect(
			global.gtm4wp_push_ecommerce.mock.calls.filter(
				( c ) => c[ 0 ] === 'add_to_cart'
			)
		).toHaveLength( 1 );
	} );

	// #595: the re-add value is rounded like every other push.
	it( 'pushes a rounded value for the re-added line', () => {
		document.body.innerHTML =
			'<table><tbody><tr class="cart_item">' +
			'<td class="product-remove">' +
			'<a href="/cart/?remove_item=key-1&amp;_wpnonce=n" class="remove" data-gtm4wp_product_data=\'' +
			JSON.stringify( { ...LINE, price: 0.1 } ) +
			"'>x</a></td>" +
			'<td class="product-quantity">' +
			'<input type="number" class="qty" value="3" /></td>' +
			'</tr></tbody></table>';

		const adds = removeThenUndo( '/cart/?undo_item=key-1&_wpnonce=n' );
		expect( adds ).toHaveLength( 1 );
		expect( adds[ 0 ][ 2 ].value ).toBe( 0.3 );
	} );

	it( 'ignores an Undo for a line this page did not see removed', () => {
		expect(
			removeThenUndo( '/cart/?undo_item=other-key&_wpnonce=n' )
		).toHaveLength( 0 );
	} );

	it( 'does not throw into the Undo request when the push throws (RI-35)', () => {
		bootWithCapture();
		document
			.querySelector( 'a.remove' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		jest.runOnlyPendingTimers();
		global.gtm4wp_push_ecommerce.mockImplementation( () => {
			throw new Error( 'push failed' );
		} );

		// A throw here would skip WooCommerce's complete callback, which
		// unblocks the cart form.
		expect( () =>
			ajaxSuccessCb(
				{},
				{},
				{ url: '/cart/?undo_item=key-1&_wpnonce=n' }
			)
		).not.toThrow();
		// The error still reaches the console, from a timer.
		expect( () => jest.runOnlyPendingTimers() ).toThrow( 'push failed' );
	} );
} );

describe( 'gtm4wp-woocommerce single add_to_cart branches (T24)', () => {
	beforeEach( () => {
		document.body.className = '';
		applyWooGlobals();
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	afterEach( cleanupWooGlobals );

	it( 'sums the grouped-product quantities into one add_to_cart', () => {
		document.body.innerHTML =
			'<form class="cart grouped_form" action="https://shop/grouped">' +
			'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
			JSON.stringify( {
				item_id: 1,
				price: 10,
				internal_id: 1,
				productlink: 'https://shop/p1',
			} ) +
			"'></span>" +
			'<input type="number" name="quantity[1]" value="2" />' +
			'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
			JSON.stringify( {
				item_id: 2,
				price: 5,
				internal_id: 2,
				productlink: 'https://shop/p2',
			} ) +
			"'></span>" +
			'<input type="number" name="quantity[2]" value="3" />' +
			'<button type="button" class="single_add_to_cart_button">Add</button>' +
			'</form>';

		bootWithCapture();
		global.gtm4wp_push_ecommerce.mockClear();

		// Call the exposed tracker directly (no click) so exactly one push happens,
		// independent of any leaked delegated listener.
		const tracked = window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form.cart' )
		);

		expect( tracked ).toBe( true );
		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ] ).toHaveLength( 2 );
		// 2 * 10 + 3 * 5 = 35, a number like every other push (#582).
		expect( call[ 2 ].value ).toBe( 35 );
		// internal_id is stripped from every grouped item before the push.
		expect( call[ 1 ][ 0 ] ).not.toHaveProperty( 'internal_id' );
		expect( call[ 1 ][ 1 ] ).not.toHaveProperty( 'internal_id' );
	} );

	it( 'falls back to quantity 1 when the product form has no quantity field', () => {
		// #69: the guard was `isNaN( quantity )` applied AFTER a lookup that
		// short-circuits to null when the field is absent - and isNaN( null ) is
		// false, because Number( null ) is 0. So the fallback never ran and the
		// event carried quantity: null with value: 0. Some themes and product
		// add-on plugins render no quantity input at all.
		document.body.innerHTML =
			'<form class="cart" action="https://shop/p">' +
			'<input type="hidden" name="gtm4wp_product_data" value=\'' +
			JSON.stringify( { item_id: 9, price: 3 } ) +
			"' />" +
			'<button type="submit" class="single_add_to_cart_button">Add</button>' +
			'</form>';

		bootWithCapture();
		global.gtm4wp_push_ecommerce.mockClear();

		window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form.cart' )
		);

		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		expect( call[ 1 ][ 0 ].quantity ).toBe( 1 );
		expect( call[ 1 ][ 0 ].quantity ).not.toBeNull();
		// value must follow the quantity, not collapse to 0.
		expect( call[ 2 ] ).toEqual( expect.objectContaining( { value: 3 } ) );
	} );

	it( 'does not fire add_to_cart on a disabled add-to-cart button', () => {
		document.body.innerHTML =
			'<form class="cart" action="https://shop/p">' +
			'<input type="hidden" name="gtm4wp_product_data" value=\'' +
			JSON.stringify( { item_id: 9, price: 3 } ) +
			"' />" +
			'<input type="number" name="quantity" value="1" />' +
			'<button type="button" class="single_add_to_cart_button disabled">Add</button>' +
			'</form>';

		bootWithCapture();
		global.gtm4wp_push_ecommerce.mockClear();

		const tracked = window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form.cart' )
		);

		expect( tracked ).toBe( false );
		expect(
			global.gtm4wp_push_ecommerce.mock.calls.find(
				( c ) => c[ 0 ] === 'add_to_cart'
			)
		).toBeUndefined();
	} );

	it( 'fires add_to_cart for the last selected variation (variable product)', () => {
		global.gtm4wp_make_sure_is_float = ( v ) => parseFloat( v ) || 0;
		global.gtm4wp_remarketing_prod_id_prefix = '';

		// Capture found_variation, which sets the module-scoped last-selected
		// variation the variable add_to_cart branch reads.
		const handlers = {};
		const jq = {
			on: ( ...args ) => {
				const evt = args[ 0 ];
				const fn = args[ args.length - 1 ];
				if ( typeof fn === 'function' ) {
					handlers[ evt ] = fn;
				}
				return jq;
			},
			trigger: () => jq,
			ajaxSuccess: () => jq,
		};
		global.jQuery = jest.fn( () => jq );

		document.body.innerHTML =
			'<form class="cart variations_form" action="https://shop/var">' +
			'<input type="hidden" name="gtm4wp_product_data" value=\'' +
			JSON.stringify( {
				item_id: 10,
				id: 10,
				item_name: 'Var',
				price: 5,
				internal_id: 10,
			} ) +
			"' />" +
			'<input type="hidden" name="variation_id" value="456" />' +
			'<input type="number" name="quantity" value="2" />' +
			'<button type="button" class="single_add_to_cart_button">Add</button>' +
			'</form>';

		bootWithCapture();

		handlers.found_variation(
			{ target: document.querySelector( 'form' ) },
			{
				variation_id: 456,
				sku: 'VAR-1',
				display_price: 9.99,
				attributes: { attribute_pa_color: 'blue' },
			}
		);
		global.gtm4wp_push_ecommerce.mockClear();

		const tracked = window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form.cart' )
		);

		expect( tracked ).toBe( true );
		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'add_to_cart'
		);
		expect( call ).toBeDefined();
		// The variation object (item_id = variation id) is added with the chosen
		// quantity from the form.
		expect( call[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 456, quantity: 2 } )
		);
		// value = variation price (9.99) * quantity (2), as a number (#582).
		expect( call[ 2 ].value ).toBe( 19.98 );
	} );
} );

describe( 'gtm4wp-woocommerce view_item_list impression chunking (T24)', () => {
	beforeEach( () => {
		document.body.className = '';
		applyWooGlobals();
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	afterEach( cleanupWooGlobals );

	it( 'splits impressions into chunks of gtm4wp_product_per_impression', () => {
		global.gtm4wp_product_per_impression = 2;

		let spans = '';
		for ( let id = 1; id <= 5; id++ ) {
			spans +=
				'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
				JSON.stringify( { item_id: id, price: id } ) +
				"'></span>";
		}
		document.body.innerHTML = '<div class="products">' + spans + '</div>';

		bootWithCapture(); // process_pages() fires the impressions on load

		const lists = global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === 'view_item_list'
		);
		// 5 products, chunk size 2 => 3 events of sizes 2, 2, 1.
		expect( lists ).toHaveLength( 3 );
		expect( lists.map( ( c ) => c[ 1 ].length ) ).toEqual( [ 2, 2, 1 ] );
	} );
} );

describe( 'gtm4wp-woocommerce QuickView & found_variation JSON.parse guards (T24)', () => {
	let handlers;
	let ajaxSuccessCb;
	let errorSpy;

	beforeEach( () => {
		document.body.className = '';
		document.body.innerHTML = '';
		applyWooGlobals();
		global.gtm4wp_make_sure_is_float = ( v ) => parseFloat( v ) || 0;

		handlers = {};
		ajaxSuccessCb = undefined;
		const jq = {
			on: ( ...args ) => {
				const evt = args[ 0 ];
				const fn = args[ args.length - 1 ];
				if ( typeof fn === 'function' ) {
					handlers[ evt ] = fn;
				}
				return jq;
			},
			trigger: () => jq,
			ajaxSuccess: ( fn ) => {
				ajaxSuccessCb = fn;
				return jq;
			},
		};
		global.jQuery = jest.fn( () => jq );

		errorSpy = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );

		jest.useFakeTimers();
	} );

	afterEach( () => {
		errorSpy.mockRestore();
		cleanupWooGlobals();
	} );

	it( 'pushes the QuickView dataLayer object on a valid response', () => {
		bootWithCapture();

		const el = document.createElement( 'div' );
		el.id = 'gtm4wp_quickview_data';
		el.dataset.gtm4wp_datalayer = JSON.stringify( {
			event: 'gtm4wp.quickview',
		} );
		document.body.appendChild( el );

		ajaxSuccessCb( {}, {}, { url: '/?wc-api=WC_Quick_View' } );
		jest.advanceTimersByTime( 500 ); // the handler reads the node after 500ms

		expect( window.dataLayer ).toContainEqual( {
			event: 'gtm4wp.quickview',
		} );
	} );

	it( 'clears the ecommerce object before the Quick View push only when enabled', () => {
		for ( const clear of [ true, false ] ) {
			global.gtm4wp_clear_ecommerce = clear;
			bootWithCapture();
			window.dataLayer = [];

			const el = document.createElement( 'div' );
			el.id = 'gtm4wp_quickview_data';
			el.dataset.gtm4wp_datalayer = JSON.stringify( {
				event: 'view_item',
				ecommerce: { items: [ { item_id: 7 } ] },
			} );
			document.body.appendChild( el );

			ajaxSuccessCb( {}, {}, { url: '/?wc-api=WC_Quick_View' } );
			jest.advanceTimersByTime( 500 );
			el.remove();

			const at = window.dataLayer.findIndex(
				( entry ) => entry.event === 'view_item'
			);
			expect( at ).toBeGreaterThan( -1 );
			expect( window.dataLayer[ at - 1 ] || null ).toEqual(
				clear ? { ecommerce: null } : null
			);
		}
		global.gtm4wp_clear_ecommerce = false;
	} );

	describe( 'list attribution (#405)', () => {
		// Quick View builds its view_item on the server exactly like a product page
		// does, so it arrives with no idea which list the visitor clicked. Unlike the
		// product page this payload still carries internal_id, so the lookup key is
		// in the item itself and no wrapper argument is needed.
		beforeEach( () => {
			// TS-16: stubbed here rather than inherited, so these cases cannot pass
			// because some other file defined the helper first.
			global.gtm4wp_apply_stored_item_list = jest.fn( ( item, id ) => {
				if ( item && id === 42 && ! item.item_list_name ) {
					item.item_list_name = 'Summer Sale';
					item.item_list_id = 'summer-sale';
				}
				return item;
			} );
		} );

		afterEach( () => {
			delete window.gtm4wp_list_attribution;
			delete global.gtm4wp_apply_stored_item_list;
		} );

		const pushQuickView = ( payload ) => {
			bootWithCapture();

			const el = document.createElement( 'div' );
			el.id = 'gtm4wp_quickview_data';
			el.dataset.gtm4wp_datalayer = JSON.stringify( payload );
			document.body.appendChild( el );

			ajaxSuccessCb( {}, {}, { url: '/?wc-api=WC_Quick_View' } );
			jest.advanceTimersByTime( 500 );
		};

		const quickViewPayload = () => ( {
			event: 'view_item',
			ecommerce: {
				currency: 'EUR',
				value: 5,
				item: { item_id: 'SKU-42', internal_id: 42 },
			},
		} );

		it( 'enriches the Quick View item from the stored list', () => {
			window.gtm4wp_list_attribution = 1; // opt-in ON

			pushQuickView( quickViewPayload() );

			const pushed = window.dataLayer.find(
				( e ) => e.event === 'view_item'
			);
			expect( pushed.ecommerce.item ).toMatchObject( {
				item_list_name: 'Summer Sale',
				item_list_id: 'summer-sale',
			} );
		} );

		it( 'leaves the Quick View item alone with the option off', () => {
			window.gtm4wp_list_attribution = 0; // opt-in OFF

			pushQuickView( quickViewPayload() );

			const pushed = window.dataLayer.find(
				( e ) => e.event === 'view_item'
			);
			expect( pushed.ecommerce.item.item_list_name ).toBeUndefined();
			expect(
				global.gtm4wp_apply_stored_item_list
			).not.toHaveBeenCalled();
		} );

		it( 'still pushes a Quick View payload that carries no item', () => {
			// A variable or grouped product gets no ecommerce block at all here, and
			// the enrichment must not stand between that payload and the data layer.
			window.gtm4wp_list_attribution = 1;

			pushQuickView( { event: 'view_item', productType: 'variable' } );

			expect( window.dataLayer ).toContainEqual( {
				event: 'view_item',
				productType: 'variable',
			} );
		} );
	} );

	it( 'swallows a malformed QuickView payload without throwing or pushing', () => {
		bootWithCapture();

		const el = document.createElement( 'div' );
		el.id = 'gtm4wp_quickview_data';
		el.dataset.gtm4wp_datalayer = '{ not valid json';
		document.body.appendChild( el );

		expect( () => {
			ajaxSuccessCb( {}, {}, { url: '/?wc-api=WC_Quick_View' } );
			jest.advanceTimersByTime( 500 );
		} ).not.toThrow();

		expect( window.dataLayer ).toHaveLength( 0 );
		expect( errorSpy ).toHaveBeenCalled();
	} );

	it( 'swallows a malformed found_variation product payload', () => {
		document.body.innerHTML =
			'<form class="cart variations_form">' +
			'<input type="hidden" name="gtm4wp_product_data" value="{ not valid json" />' +
			'</form>';

		bootWithCapture();

		expect( () =>
			handlers.found_variation(
				{ target: document.querySelector( 'form' ) },
				{ variation_id: 1, attributes: {} }
			)
		).not.toThrow();

		expect(
			global.gtm4wp_push_ecommerce.mock.calls.find(
				( c ) => c[ 0 ] === 'view_item'
			)
		).toBeUndefined();
		expect( errorSpy ).toHaveBeenCalled();
	} );
} );

// ---------------------------------------------------------------------------
// Legacy WooCommerce product grid blocks (Handpicked Products, Newest Products,
// Products by Tag, ...).
//
// WooCommerce fires woocommerce_blocks_product_grid_item_html with no block
// context, so ListTracking::add_productdata_to_wc_block() cannot tell one grid
// from another and writes a generic placeholder pair. The real list identity
// lives in the wp-block-{block_name} class on the grid container and is resolved
// in the browser - which is why BOTH halves of the pair have to be written back:
// an item_list_name that no longer matches its item_list_id collapses every grid
// on the page onto one id in GA4.
//
// The rewrite loop had no test at all, which is how the missing item_list_id
// shipped (test-review TS-6).
// ---------------------------------------------------------------------------
describe( 'gtm4wp-woocommerce legacy product grid block list identity', () => {
	// Exactly what the server emits for a legacy grid item: the empty list type
	// falls back to "General Product List" and ProductData derives the id from it.
	// Seeding the REAL placeholder pair is what makes a stale id observable - a
	// fixture without it would pass whether or not the id is rewritten (TS-1).
	const serverItem = ( id, name ) => ( {
		item_id: id,
		item_name: name,
		price: 5,
		productlink: 'https://shop/p' + id,
		internal_id: id,
		item_list_name: 'General Product List',
		item_list_id: 'general-product-list',
	} );

	// Mirrors WC's AbstractProductGrid markup. Three structural details the
	// rewrite loop depends on: the product item is a descendant of .wc-block-grid,
	// the wp-block-{name} class sits on the SAME element as wc-block-grid (the
	// loop reads the classList of the .wc-block-grid ancestor), and the data span
	// is inside the <li>.
	const gridBlock = ( blockClass, items ) =>
		'<div class="wc-block-grid ' +
		blockClass +
		' has-3-columns">' +
		'<ul class="wc-block-grid__products">' +
		items
			.map(
				( item ) =>
					'<li class="wc-block-grid__product">' +
					'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
					JSON.stringify( item ) +
					"'></span>" +
					'<a class="wc-block-grid__product-link" href="' +
					item.productlink +
					'">' +
					item.item_name +
					'</a></li>'
			)
			.join( '' ) +
		'</ul></div>';

	const pushedItems = () => {
		const call = global.gtm4wp_push_ecommerce.mock.calls.find(
			( c ) => c[ 0 ] === 'view_item_list'
		);
		expect( call ).toBeDefined();
		return call[ 1 ];
	};

	beforeEach( () => {
		document.body.className = '';
		applyWooGlobals();

		// TS-13/UC-3: the double has to round-trip through the SAME dataset
		// attribute the impression loop reads back twenty lines later, exactly as
		// the real helper in gtm4wp-ecommerce-generic.js does. A jest.fn()
		// recorder here would leave the suite green while nothing is ever written
		// to the DOM - i.e. green *because* the behavior under test is untested.
		// Deliberately less capable in one respect: the real helper also floats
		// parsed_json.price, which is not the dimension under test.
		global.gtm4wp_update_json_in_node = ( el, key, new_key, new_value ) => {
			if ( ! el || ! el.dataset || ! el.dataset[ key ] ) {
				return false;
			}
			const parsed = JSON.parse( el.dataset[ key ] );
			parsed[ new_key ] = new_value;
			el.dataset[ key ] = JSON.stringify( parsed );
			return true;
		};

		// The shared helper above defaults its exclude list to [], which is more
		// permissive than the real signature; use the faithful default here so
		// productlink / internal_id do not reach the pushed items (TS-13).
		global.gtm4wp_read_json_from_node = (
			el,
			key,
			exclude = [ 'productlink', 'internal_id' ]
		) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		global.gtm4wp_store_item_list_attribution = jest.fn();

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	afterEach( () => {
		delete window.gtm4wp_list_attribution;
		cleanupWooGlobals();
	} );

	it( 'gives every grid block on the page its own item_list_id', () => {
		document.body.innerHTML =
			gridBlock( 'wp-block-product-new', [ serverItem( 1, 'Newest' ) ] ) +
			gridBlock( 'wp-block-handpicked-products', [
				serverItem( 2, 'Picked' ),
			] );

		bootWithCapture();

		const byId = Object.fromEntries(
			pushedItems().map( ( item ) => [ item.item_id, item ] )
		);

		expect( byId[ 1 ] ).toEqual(
			expect.objectContaining( {
				item_list_name: 'New Products',
				item_list_id: 'new-products',
			} )
		);
		expect( byId[ 2 ] ).toEqual(
			expect.objectContaining( {
				item_list_name: 'Handpicked Products',
				item_list_id: 'handpicked-products',
			} )
		);

		// The reported symptom: two grids must not collapse onto one id.
		expect( byId[ 1 ].item_list_id ).not.toBe( byId[ 2 ].item_list_id );
		// TS-2, the other direction: the server placeholder has to be GONE, not
		// merely accompanied by a corrected name.
		expect( byId[ 1 ].item_list_id ).not.toBe( 'general-product-list' );
		expect( byId[ 2 ].item_list_id ).not.toBe( 'general-product-list' );
	} );

	// The whole map, pinned as a literal table. This is what breaks when
	// WooCommerce renames a container class or when someone edits one half of a
	// name/id pair (upstream registry U99, UD-2: a comment is not a control).
	// Do not derive the id from the name here - a test that recomputes the
	// production formula asserts nothing.
	it.each( [
		[
			'wp-block-handpicked-products',
			'Handpicked Products',
			'handpicked-products',
		],
		[
			'wp-block-product-best-sellers',
			'Best Selling Products',
			'best-selling-products',
		],
		[
			'wp-block-product-category',
			'Product Category List',
			'product-category-list',
		],
		[ 'wp-block-product-new', 'New Products', 'new-products' ],
		[ 'wp-block-product-on-sale', 'Sale Products', 'sale-products' ],
		[
			'wp-block-products-by-attribute',
			'Products By Attribute',
			'products-by-attribute',
		],
		[ 'wp-block-product-tag', 'Products By Tag', 'products-by-tag' ],
		[
			'wp-block-product-top-rated',
			'Top Rated Products',
			'top-rated-products',
		],
	] )( 'reports %s as its own list name and id', ( blockClass, name, id ) => {
		document.body.innerHTML = gridBlock( blockClass, [
			serverItem( 7, 'Product' ),
		] );

		bootWithCapture();

		expect( pushedItems()[ 0 ] ).toEqual(
			expect.objectContaining( {
				item_list_name: name,
				item_list_id: id,
			} )
		);
	} );

	it( 'numbers the items inside one grid without splitting the list id', () => {
		document.body.innerHTML = gridBlock( 'wp-block-product-on-sale', [
			serverItem( 1, 'First' ),
			serverItem( 2, 'Second' ),
		] );

		bootWithCapture();

		const items = pushedItems();
		expect( items.map( ( item ) => item.index ) ).toEqual( [ 1, 2 ] );
		expect( items.map( ( item ) => item.item_list_id ) ).toEqual( [
			'sale-products',
			'sale-products',
		] );
	} );

	it( 'leaves an unknown grid block on the consistent server pair', () => {
		document.body.innerHTML = gridBlock( 'wp-block-product-brand-new', [
			serverItem( 1, 'Unknown' ),
		] );

		bootWithCapture();

		// Degrades to the generic list rather than to a name/id mismatch.
		expect( pushedItems()[ 0 ] ).toEqual(
			expect.objectContaining( {
				item_list_name: 'General Product List',
				item_list_id: 'general-product-list',
			} )
		);
	} );

	it( 'carries the grid list id into the list attribution cookie', () => {
		document.body.innerHTML = gridBlock( 'wp-block-product-new', [
			serverItem( 1, 'Newest' ),
		] );
		window.gtm4wp_list_attribution = 1; // opt-in ON

		bootWithCapture();

		document
			.querySelector( '.wc-block-grid__product-link' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

		// Without the id rewrite this is called with 'general-product-list', and
		// the wrong id then rides the cookie into add_to_cart / checkout /
		// purchase - the part the store owner actually sees in GA4.
		expect(
			global.gtm4wp_store_item_list_attribution
		).toHaveBeenCalledWith( 1, 'New Products', 'new-products' );
	} );
} );

/**
 * Interactivity API product page: WooCommerce renders the Add to Cart + Options
 * block without the `cart` class on the form and adds the item over the Store
 * API, so the classic path found no form and reported nothing at all. The event
 * is now built on the click and released only when WooCommerce confirms the add
 * with wc-blocks_added_to_cart, so a refused add stays unreported.
 */
describe( 'gtm4wp-woocommerce Interactivity API add_to_cart', () => {
	const INTERACTIVE_FORM =
		// No `cart` class: this is what WooCommerce renders when the block runs
		// its Interactivity API flow rather than the classic POST form.
		'<form class="wp-block-woocommerce-add-to-cart-with-options wc-block-add-to-cart-with-options">' +
		'<span class="gtm4wp_single_productdata" data-gtm4wp_product_data=\'' +
		JSON.stringify( PRODUCT_DATA ) +
		"'></span>" +
		'<input type="number" name="quantity" value="2" />' +
		'<button type="button" class="single_add_to_cart_button wc-interactive">Add</button>' +
		'</form>';

	const CLASSIC_FORM =
		'<form class="cart" method="post" action="https://shop/p42">' +
		'<span class="gtm4wp_single_productdata" data-gtm4wp_product_data=\'' +
		JSON.stringify( PRODUCT_DATA ) +
		"'></span>" +
		'<input type="number" name="quantity" value="2" />' +
		'<button type="button" class="single_add_to_cart_button">Add</button>' +
		'</form>';

	beforeEach( () => {
		document.body.className = '';

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_read_from_json = ( json ) => {
			const parsed = JSON.parse( json );
			delete parsed.productlink;
			return parsed;
		};
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	const boot = ( markup ) => {
		document.body.innerHTML = markup;
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers(); // binds the delegated listeners
		global.gtm4wp_push_ecommerce.mockClear();
	};

	const clickAdd = () =>
		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

	const confirmAdd = () =>
		document.body.dispatchEvent(
			new window.CustomEvent( 'wc-blocks_added_to_cart', {
				bubbles: true,
				detail: { preserveCartData: true },
			} )
		);

	const addToCartCalls = () =>
		global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === 'add_to_cart'
		);

	it( 'fires add_to_cart once WooCommerce confirms the add', () => {
		boot( INTERACTIVE_FORM );

		clickAdd();
		// Both directions: nothing may be reported on the click itself, because
		// the item is not in the cart yet.
		expect( addToCartCalls() ).toHaveLength( 0 );

		confirmAdd();

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 42, quantity: 2 } )
		);
		expect( calls[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( { currency: 'EUR' } )
		);
	} );

	it( 'reports nothing when the add is never confirmed', () => {
		boot( INTERACTIVE_FORM );

		clickAdd();
		jest.advanceTimersByTime( 60000 );
		confirmAdd(); // a later, unrelated confirmation must not release it

		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	it( 'reports the newest click only, so a refused add is not reported later', () => {
		boot( INTERACTIVE_FORM );

		clickAdd();
		document.querySelector( '[name=quantity]' ).value = '5';
		clickAdd();
		confirmAdd();

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { quantity: 5 } )
		);
	} );

	/**
	 * The confirmation carries no product, so any producer's confirmation
	 * inside the window releases whatever is held. The timeout case above is
	 * only half the pin: a refused product-form add followed, within the
	 * window, by a related-products add would be confirmed by THAT add and
	 * reported twice - once for the grid product, once for the stale form.
	 */
	it( 'does not release a held-back form add when a list add is confirmed instead', () => {
		const GRID_DATA = {
			item_id: 77,
			item_name: 'Related Product',
			price: 9,
		};

		boot(
			INTERACTIVE_FORM +
				'<ul class="products"><li class="product">' +
				'<a href="#" class="button add_to_cart_button ajax_add_to_cart product_type_simple">Add to cart</a>' +
				'</li></ul>'
		);
		document
			.querySelector( '.add_to_cart_button' )
			.setAttribute(
				'data-gtm4wp_product_data',
				JSON.stringify( GRID_DATA )
			);

		clickAdd(); // the product form; suppose the store refuses this one
		document
			.querySelector( '.add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		confirmAdd(); // WooCommerce confirming the grid add

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 77 } )
		);
	} );

	it( 'still reports the classic form on the click, with no confirmation', () => {
		boot( CLASSIC_FORM );

		clickAdd();

		// The classic form posts the page away, so the click is the last moment
		// to report it and the behavior must not have changed.
		expect( addToCartCalls() ).toHaveLength( 1 );
	} );
} );

/**
 * A variable product on an Interactivity API product page. The variation data
 * reaches the classic page through WooCommerce's jQuery found_variation event,
 * which these blocks do not dispatch, so the event is completed from the cart
 * line the add creates: that line carries the finished GA4 item for the
 * variation, built by the same server code as every other item.
 */
describe( 'gtm4wp-woocommerce Interactivity API variable product', () => {
	const CART_URL = 'https://shop.example/wp-json/wc/store/v1/cart';

	const VARIATION_ITEM = {
		internal_id: 71,
		item_id: '71',
		item_name: 'Cap - Blue',
		price: 16,
		item_group_id: 29,
		item_category: 'Accessories',
	};

	const VARIABLE_FORM =
		'<form class="wp-block-woocommerce-add-to-cart-with-options">' +
		// The parent's product data is on the page, but the variation branch
		// takes over as soon as the form carries a variation_id field.
		'<span class="gtm4wp_single_productdata" data-gtm4wp_product_data=\'' +
		JSON.stringify( PRODUCT_DATA ) +
		"'></span>" +
		'<input type="hidden" name="variation_id" value="71" />' +
		'<input type="number" name="quantity" value="3" />' +
		'<button type="button" class="single_add_to_cart_button">Add</button>' +
		'</form>';

	const settle = async () => {
		for ( let i = 0; i < 5; i++ ) {
			await Promise.resolve();
		}
	};

	beforeEach( () => {
		document.body.className = '';
		document.body.innerHTML = VARIABLE_FORM;

		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };
		window.gtm4wp_store_api_cart_url = CART_URL;

		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_make_sure_is_float = ( v ) => parseFloat( v ) || 0;
		global.gtm4wp_read_from_json = ( json ) => JSON.parse( json );
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};

		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );

		// The cart-item extension value is a JSON string, which is how the Store
		// API carries a cart-item extension (verified against a live store).
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				json: () =>
					Promise.resolve( {
						items: [
							{
								key: 'abc',
								id: 71,
								quantity: 5, // already in the cart plus this add
								extensions: {
									gtm4wp: {
										item: JSON.stringify( VARIATION_ITEM ),
									},
								},
							},
						],
					} ),
			} )
		);
	} );

	afterEach( () => {
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
		delete window.gtm4wp_store_api_cart_url;
		delete window.fetch;
		jest.useRealTimers();
	} );

	const boot = () => {
		jest.useFakeTimers();
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		jest.useRealTimers();
		global.gtm4wp_push_ecommerce.mockClear();
	};

	const clickAdd = () =>
		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);

	const confirmAdd = () =>
		document.body.dispatchEvent(
			new window.CustomEvent( 'wc-blocks_added_to_cart', {
				bubbles: true,
				detail: { preserveCartData: true },
			} )
		);

	const addToCartCalls = () =>
		global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === 'add_to_cart'
		);

	it( 'reports the variation, not the parent, once the add is confirmed', async () => {
		boot();

		clickAdd();
		expect( window.fetch ).not.toHaveBeenCalled();

		confirmAdd();
		await settle();

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		// The variation's own id and price, and the quantity from the form
		// rather than the cart line's running total.
		expect( calls[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				item_id: '71',
				item_name: 'Cap - Blue',
				item_group_id: 29,
				quantity: 3,
			} )
		);
		expect( calls[ 0 ][ 1 ][ 0 ] ).not.toHaveProperty( 'internal_id' );
		expect( calls[ 0 ][ 1 ][ 0 ].item_id ).not.toBe( PRODUCT_DATA.item_id );
		expect( calls[ 0 ][ 2 ] ).toEqual(
			expect.objectContaining( { currency: 'EUR', value: 48 } )
		);
	} );

	it( 'reports a text cart-line price as a number (#583)', async () => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				json: () =>
					Promise.resolve( {
						items: [
							{
								key: 'abc',
								id: 71,
								quantity: 3,
								extensions: {
									gtm4wp: {
										item: JSON.stringify( {
											...VARIATION_ITEM,
											price: '16.50',
										} ),
									},
								},
							},
						],
					} ),
			} )
		);
		boot();

		clickAdd();
		confirmAdd();
		await settle();

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ][ 0 ].price ).toBe( 16.5 );
		expect( calls[ 0 ][ 2 ].value ).toBe( 49.5 );
	} );

	it( 'reports nothing when the variation has no cart line', async () => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				json: () => Promise.resolve( { items: [] } ),
			} )
		);
		boot();

		clickAdd();
		confirmAdd();
		await settle();

		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	it( 'reads no cart when the add is never confirmed', async () => {
		boot();

		clickAdd();
		await settle();

		expect( window.fetch ).not.toHaveBeenCalled();
		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	/**
	 * The error legs of the cart read, each asserted as the ABSENCE of a push
	 * (TS-17 v3: this bundle is strict now, so "does not throw" would measure
	 * the harness) - a lost or refused read costs the event, never invents one
	 * (T95e / T55 parse-bail lesson).
	 */
	it.each( [
		[ 'a rejected fetch', () => Promise.reject( new Error( 'offline' ) ) ],
		[
			'a refused response',
			() =>
				Promise.resolve( {
					ok: false,
					json: () => Promise.resolve( { items: [] } ),
				} ),
		],
		[
			'a body whose items are not a list',
			() =>
				Promise.resolve( {
					ok: true,
					json: () => Promise.resolve( { items: 'nope' } ),
				} ),
		],
		[
			'a cart line whose item does not parse',
			() =>
				Promise.resolve( {
					ok: true,
					json: () =>
						Promise.resolve( {
							items: [
								{
									key: 'abc',
									id: 71,
									quantity: 5,
									extensions: {
										gtm4wp: { item: '{ not json' },
									},
								},
							],
						} ),
				} ),
		],
	] )( 'reports nothing on %s', async ( _label, fetchImpl ) => {
		window.fetch = jest.fn( fetchImpl );
		boot();

		clickAdd();
		confirmAdd();
		await settle();

		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	it( 'queues nothing for an interactive form whose variation is not chosen yet', async () => {
		document.querySelector( '[name=variation_id]' ).value = '';
		boot();

		clickAdd();
		confirmAdd();
		await settle();

		expect( window.fetch ).not.toHaveBeenCalled();
		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	it( 'reads nothing when the page was never told where the cart is', async () => {
		delete window.gtm4wp_store_api_cart_url;
		boot();

		clickAdd();
		confirmAdd();
		await settle();

		expect( window.fetch ).not.toHaveBeenCalled();
		expect( addToCartCalls() ).toHaveLength( 0 );
	} );
} );

/**
 * D58: grouped products rendered by WooCommerce's Add to Cart + Options block
 * (block themes). Legacy mode keeps `cart grouped_form` on the form, interactive
 * mode has neither class; in both the server now prints a child span next to
 * each row's quantity[<id>] field.
 */
describe( 'gtm4wp-woocommerce grouped products in the Add to Cart + Options block (D58)', () => {
	const span = ( data ) =>
		'<span class="gtm4wp_productdata" data-gtm4wp_product_data=\'' +
		JSON.stringify( data ) +
		"'></span>";

	const child = ( id, price, field ) =>
		'<div class="wp-block-woocommerce-add-to-cart-with-options-grouped-product-item" role="listitem">' +
		'<div class="wc-block-add-to-cart-with-options-grouped-product-item-selector">' +
		( field ||
			'<input type="number" name="quantity[' + id + ']" value="0" />' ) +
		'</div>' +
		span( {
			item_id: id,
			price,
			internal_id: id,
			productlink: 'https://shop/p' + id,
		} ) +
		'</div>';

	// The parent's own span, as on a real product page: must never be reported.
	const PARENT_SPAN =
		'<span class="gtm4wp_single_productdata" data-gtm4wp_product_data=\'' +
		JSON.stringify( { item_id: 60, price: 18, internal_id: 60 } ) +
		"'></span>";

	const blockForm = ( classes, rows ) =>
		'<form class="wp-block-add-to-cart-with-options wc-block-add-to-cart-with-options' +
		classes +
		'">' +
		rows +
		PARENT_SPAN +
		'<input type="hidden" name="add-to-cart" value="60" />' +
		// type="button": jsdom cannot submit a form (requestSubmit is not implemented).
		'<button type="button" class="single_add_to_cart_button wc-interactive">Add</button>' +
		'</form>';

	const ROWS = child( 37, 18 ) + child( 38, 18 ) + child( 31, 45 );

	beforeEach( () => {
		document.body.className = '';
		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };
		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_make_sure_is_float = makeSureIsFloat;
		global.gtm4wp_read_from_json = ( json ) => JSON.parse( json );
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	const boot = ( markup ) => {
		document.body.innerHTML = markup;
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();
	};

	const setQty = ( id, qty ) => {
		document.querySelector( 'input[name="quantity[' + id + ']"]' ).value =
			String( qty );
	};

	const addToCartCalls = () =>
		global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === 'add_to_cart'
		);

	const track = () =>
		window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form' )
		);

	it( 'reports the chosen child of a legacy-mode block form', () => {
		boot( blockForm( ' cart grouped_form', ROWS ) );
		setQty( 31, 1 );

		expect( track() ).toBe( true );

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ] ).toEqual( [
			expect.objectContaining( { item_id: 31, quantity: 1 } ),
		] );
		expect( calls[ 0 ][ 2 ].value ).toBe( 45 );
	} );

	it( 'reports the chosen children of an interactive form once WooCommerce confirms, never the parent', () => {
		boot( blockForm( '', ROWS ) );
		setQty( 31, 1 );
		setQty( 37, 2 );

		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		expect( addToCartCalls() ).toHaveLength( 0 );

		document.body.dispatchEvent(
			new window.CustomEvent( 'wc-blocks_added_to_cart', {
				bubbles: true,
				detail: { preserveCartData: true },
			} )
		);

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		const ids = calls[ 0 ][ 1 ].map( ( item ) => item.item_id );
		expect( ids ).toEqual( [ 37, 31 ] );
		expect( ids ).not.toContain( 60 );
		expect( calls[ 0 ][ 2 ].value ).toBe( 2 * 18 + 45 );
		calls[ 0 ][ 1 ].forEach( ( item ) =>
			expect( item ).not.toHaveProperty( 'internal_id' )
		);
	} );

	it( 'counts a ticked sold-individually checkbox as one and skips an unticked one', () => {
		boot(
			blockForm(
				' cart grouped_form',
				child(
					40,
					10,
					'<input type="checkbox" name="quantity[40]" value="1" />'
				) +
					child(
						41,
						20,
						'<input type="checkbox" name="quantity[41]" value="1" checked />'
					)
			)
		);

		track();

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ] ).toEqual( [
			expect.objectContaining( { item_id: 41, quantity: 1 } ),
		] );
		expect( calls[ 0 ][ 2 ].value ).toBe( 20 );
	} );

	it( 'reads only its own form and counts a child printed twice once', () => {
		boot(
			blockForm(
				' cart grouped_form',
				child( 31, 45 ) + child( 31, 45 )
			) +
				'<form class="cart grouped_form">' +
				child( 99, 7 ) +
				'</form>'
		);
		document
			.querySelectorAll( 'input[name="quantity[31]"]' )
			.forEach( ( input ) => ( input.value = '2' ) );
		setQty( 99, 5 );

		track();

		const calls = addToCartCalls();
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ] ).toHaveLength( 1 );
		expect( calls[ 0 ][ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( { item_id: 31, quantity: 2 } )
		);
	} );

	it( 'keeps a simple product form that wraps a product list on the simple branch', () => {
		boot(
			'<form class="cart">' +
				'<span class="gtm4wp_single_productdata" data-gtm4wp_product_data=\'' +
				JSON.stringify( { item_id: 5, price: 3, internal_id: 5 } ) +
				"'></span>" +
				'<input type="number" name="quantity" value="1" />' +
				'<ul><li class="product">' +
				span( { item_id: 6, price: 9, internal_id: 6 } ) +
				'</li></ul>' +
				'<button type="submit" class="single_add_to_cart_button">Add</button>' +
				'</form>'
		);

		expect( track() ).toBe( true );
		expect( addToCartCalls()[ 0 ][ 1 ] ).toEqual( [
			expect.objectContaining( { item_id: 5, quantity: 1 } ),
		] );
	} );

	it( 'does not throw on a filtered internal_id that is not a plain id', () => {
		boot(
			blockForm(
				' cart grouped_form',
				'<div><input type="number" name="quantity[1]" value="1" />' +
					span( { item_id: 7, price: 1, internal_id: 'a"]' } ) +
					'</div>'
			)
		);

		expect( () => track() ).not.toThrow();
	} );
} );

/**
 * #494: a cancelable gtm4wp:before-add-to-cart event on the product form lets a
 * plugin that changes the cart on the server correct the product page
 * add_to_cart, or cancel it and push its own.
 */
describe( 'gtm4wp-woocommerce gtm4wp:before-add-to-cart (#494)', () => {
	const SIMPLE_FORM = ( classes = 'cart' ) =>
		'<form class="' +
		classes +
		'">' +
		'<span class="gtm4wp_single_productdata" data-gtm4wp_product_data=\'' +
		JSON.stringify( { item_id: 5, price: 100, internal_id: 5 } ) +
		"'></span>" +
		'<input type="number" name="quantity" value="1" />' +
		'<button type="button" class="single_add_to_cart_button">Add</button>' +
		'</form>';

	beforeEach( () => {
		document.body.className = '';
		global.gtm4wp_datalayer_name = 'dataLayer';
		global.gtm4wp_currency = 'EUR';
		global.gtm4wp_product_per_impression = 0;
		global.gtm4wp_clear_ecommerce = false;
		global.gtm4wp_console_log = false;
		global.gtm4wp_use_sku_instead = false;
		window.dataLayer = [];
		window.gtm4wp_datalayer_max_timeout = 0;
		window.google_tag_manager = { 'GTM-TEST': {} };
		global.gtm4wp_push_ecommerce = jest.fn();
		global.gtm4wp_make_sure_is_float = makeSureIsFloat;
		global.gtm4wp_read_from_json = ( json, exclude = [] ) => {
			const parsed = JSON.parse( json );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};
		global.gtm4wp_read_json_from_node = ( el, key, exclude = [] ) => {
			const raw = el && el.dataset && el.dataset[ key ];
			if ( ! raw ) {
				return false;
			}
			const parsed = JSON.parse( raw );
			exclude.forEach( ( k ) => delete parsed[ k ] );
			return parsed;
		};
		const jq = { on: () => jq, trigger: () => jq, ajaxSuccess: () => jq };
		global.jQuery = jest.fn( () => jq );
		jest.useFakeTimers();
	} );

	let listeners = [];

	afterEach( () => {
		listeners.forEach( ( l ) =>
			document.removeEventListener( 'gtm4wp:before-add-to-cart', l )
		);
		listeners = [];
		jest.useRealTimers();
		delete window.google_tag_manager;
		delete window.gtm4wp_datalayer_max_timeout;
	} );

	const listen = ( fn ) => {
		listeners.push( fn );
		document.addEventListener( 'gtm4wp:before-add-to-cart', fn );
	};

	const boot = ( markup ) => {
		document.body.innerHTML = markup;
		jest.isolateModules( () => require( '../gtm4wp-woocommerce' ) );
		jest.runAllTimers();
		global.gtm4wp_push_ecommerce.mockClear();
	};

	const track = () =>
		window.gtm4wp_track_single_add_to_cart(
			document.querySelector( '.single_add_to_cart_button' ),
			document.querySelector( 'form' )
		);

	const addToCartCalls = () =>
		global.gtm4wp_push_ecommerce.mock.calls.filter(
			( c ) => c[ 0 ] === 'add_to_cart'
		);

	it( 'dispatches a cancelable, bubbling event with the items, value, form and button', () => {
		boot( SIMPLE_FORM() );
		let seen;
		listen( ( e ) => {
			seen = e;
		} );

		expect( track() ).toBe( true );

		expect( seen ).toBeDefined();
		expect( seen.cancelable ).toBe( true );
		expect( seen.target ).toBe( document.querySelector( 'form' ) );
		expect( seen.detail ).toEqual(
			expect.objectContaining( {
				value: 100,
				currency: 'EUR',
				form: document.querySelector( 'form' ),
				button: document.querySelector( '.single_add_to_cart_button' ),
			} )
		);
		expect( seen.detail.items ).toEqual( [
			expect.objectContaining( { item_id: 5, quantity: 1 } ),
		] );
		// Unchanged by the listener: the page-built event is pushed as before.
		expect( addToCartCalls()[ 0 ][ 1 ] ).toEqual( [
			expect.objectContaining( { item_id: 5, price: 100 } ),
		] );
		expect( addToCartCalls()[ 0 ][ 2 ] ).toEqual( {
			currency: 'EUR',
			value: 100,
		} );
	} );

	it( 'pushes the items and value a listener put in the detail', () => {
		boot( SIMPLE_FORM() );
		listen( ( e ) => {
			e.detail.items[ 0 ].price = 112;
			e.detail.items.push( { item_id: 9, price: 29.95, quantity: 1 } );
			e.detail.value = 141.95;
		} );

		track();

		const call = addToCartCalls()[ 0 ];
		expect( call[ 1 ].map( ( i ) => i.item_id ) ).toEqual( [ 5, 9 ] );
		expect( call[ 1 ][ 0 ].price ).toBe( 112 );
		expect( call[ 2 ] ).toEqual( { currency: 'EUR', value: 141.95 } );
	} );

	it( 'pushes nothing when a listener cancels the event', () => {
		boot( SIMPLE_FORM() );
		listen( ( e ) => e.preventDefault() );

		expect( track() ).toBe( false );
		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	it( 'pushes nothing when a listener leaves no valid item', () => {
		boot( SIMPLE_FORM() );
		listen( ( e ) => {
			e.detail.items = [ null, 'x' ];
		} );

		expect( track() ).toBe( false );
		expect( addToCartCalls() ).toHaveLength( 0 );
	} );

	it( 'still pushes when a listener throws', () => {
		boot( SIMPLE_FORM() );
		listen( () => {
			throw new Error( 'listener failed' );
		} );
		// A browser reports a listener's exception to window, not to the
		// dispatcher; handle that report so the test sees the same thing.
		const reported = [];
		const onError = ( e ) => {
			reported.push( e.message );
			e.preventDefault();
		};
		window.addEventListener( 'error', onError );

		try {
			expect( track() ).toBe( true );
		} finally {
			window.removeEventListener( 'error', onError );
		}

		expect( addToCartCalls() ).toHaveLength( 1 );
		expect( reported ).toEqual( [ 'listener failed' ] );
	} );

	it( 'queues nothing on a block product page when a listener cancels', () => {
		boot( SIMPLE_FORM( 'wc-block-add-to-cart-with-options' ) );
		listen( ( e ) => e.preventDefault() );

		document
			.querySelector( '.single_add_to_cart_button' )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		document.body.dispatchEvent(
			new window.CustomEvent( 'wc-blocks_added_to_cart', {
				bubbles: true,
				detail: { preserveCartData: true },
			} )
		);

		expect( addToCartCalls() ).toHaveLength( 0 );
	} );
} );
