// Just enough of jQuery for order-pay.js to start and ask for its fields.
const createJQuery = () => {
	const $ = ( target ) => {
		if ( typeof target === 'function' ) {
			target( $ );
			return undefined;
		}

		const elements = typeof target === 'string' ? [ ...document.querySelectorAll( target ) ] : [ target ];
		const collection = {
			on( type, selector, handler ) {
				elements.forEach( ( element ) =>
					element.addEventListener( type, ( event ) => {
						if ( ! handler ) {
							selector.call( element, event );
						} else if ( event.target.closest( selector ) ) {
							handler.call( event.target, event );
						}
					} )
				);
				return collection;
			},
			val: () => elements[ 0 ]?.value,
			block: () => collection,
			unblock: () => collection,
		};
		return collection;
	};
	$.ajax = jest.fn();
	return $;
};

const openOrderPay = ( readyState, selected = 'blink' ) => {
	document.body.innerHTML = `
		<form id="order_review">
			<input type="radio" name="payment_method" value="blink">
			<input type="radio" name="payment_method" value="other-gateway">
		</form>`;
	document.querySelector( `[value="${ selected }"]` ).checked = true;
	jest.spyOn( document, 'readyState', 'get' ).mockReturnValue( readyState );
	jest.isolateModules( () => require( '../assets/js/order-pay' ) );
};

const firePageLoad = () => window.dispatchEvent( new Event( 'load' ) );

beforeEach( () => {
	window.jQuery = window.$ = createJQuery();
	window.blink_pg_order_params = { ajaxurl: '/admin-ajax.php', security: 'nonce', order_id: 12 };
} );

afterEach( () => {
	jest.restoreAllMocks();
	delete window.jQuery;
	delete window.$;
	delete window.blink_pg_order_params;
} );

describe( 'order-pay payment fields', () => {
	test( 'load once when the script runs after the page has loaded', () => {
		openOrderPay( 'complete' );

		expect( window.$.ajax ).toHaveBeenCalledTimes( 1 );
		expect( window.$.ajax.mock.calls[ 0 ][ 0 ].data ).toMatchObject( {
			action: 'blink_pg_payment_fields',
			payment_method: 'blink',
			order: 12,
		} );

		firePageLoad();
		expect( window.$.ajax ).toHaveBeenCalledTimes( 1 );
	} );

	test.each( [ 'loading', 'interactive' ] )( 'load once, on page load, when the script runs while the page is %s', ( readyState ) => {
		openOrderPay( readyState );
		expect( window.$.ajax ).not.toHaveBeenCalled();

		firePageLoad();
		expect( window.$.ajax ).toHaveBeenCalledTimes( 1 );
	} );

	test.each( [ 'interactive', 'complete' ] )( 'load only after the shopper switches to Blink from another method (page %s)', ( readyState ) => {
		openOrderPay( readyState, 'other-gateway' );
		firePageLoad();
		expect( window.$.ajax ).not.toHaveBeenCalled();

		const blink = document.querySelector( '[value="blink"]' );
		blink.checked = true;
		blink.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( window.$.ajax ).toHaveBeenCalledTimes( 1 );
	} );
} );
