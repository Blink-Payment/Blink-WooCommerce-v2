const walletButtons = require( '../assets/js/wallet-buttons' );

const HOST = 'https://blink.test';
const GOOGLE_ARGS = [ 'TEST', '123', 'BCR2DN', 'shop.test', "Joe's Fish & Chips", 'jwt', 'GBP', '12.50' ];
const APPLE_ARGS = [ '123', '12.50', 'WC-1', 'GBP', "Joe's Fish & Chips", '77', 'shop.test', 'https://blink.test/' ];

const render = ( googleArgs = GOOGLE_ARGS, appleArgs = APPLE_ARGS ) => {
	document.querySelector( 'form' )?.remove();
	const form = document.createElement( 'form' );
	form.innerHTML = `
		<div id="blinkGooglePay"><input id="googlePayToken"></div><div id="container"></div>
		<div id="blinkApplePay"><apple-pay-button id="apple-pay-btn"><span></span></apple-pay-button></div>`;
	form.querySelector( '#blinkGooglePay' ).setAttribute( 'data-blink-wallet-args', JSON.stringify( googleArgs ) );
	form.querySelector( '#apple-pay-btn' ).setAttribute( 'data-blink-wallet-args', JSON.stringify( appleArgs ) );
	document.body.appendChild( form );
	return form;
};

const scripts = ( key ) => Array.from( document.querySelectorAll( `script[data-blink-wallet-script="${ key }"]` ) );
const finish = ( key, type = 'load' ) => scripts( key ).forEach( ( script ) => script.dispatchEvent( new Event( type ) ) );
const click = ( element ) => element.dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true } ) );

describe( 'wallet buttons', () => {
	let consoleError;

	beforeEach( () => {
		consoleError = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		window.onGooglePayLoaded = jest.fn();
		window.onApplePayButtonClicked = jest.fn();
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		delete window.onGooglePayLoaded;
		delete window.onApplePayButtonClicked;
		delete window.blinkApplePaySdkLoaded;
		consoleError.mockRestore();
	} );

	test( 'starts Google Pay with the settings once both scripts have loaded', async () => {
		const started = walletButtons.startGooglePay( render(), HOST );
		expect( scripts( 'blink-google-pay-api' )[ 0 ].src ).toBe( `${ HOST }/assets/js/google-pay-api.js` );
		expect( scripts( 'google-pay-sdk' )[ 0 ].src ).toBe( 'https://pay.google.com/gp/p/js/pay.js' );

		finish( 'blink-google-pay-api' );
		await Promise.resolve();
		expect( window.onGooglePayLoaded ).not.toHaveBeenCalled();

		finish( 'google-pay-sdk' );
		expect( await started ).toBe( true );
		expect( window.onGooglePayLoaded.mock.calls ).toEqual( [ GOOGLE_ARGS ] );
	} );

	test( 'a checkout refresh runs Blink\'s script again but not Google\'s', async () => {
		const first = walletButtons.startGooglePay( render(), HOST );
		finish( 'blink-google-pay-api' );
		finish( 'google-pay-sdk' );
		await first;
		const [ blinkScript ] = scripts( 'blink-google-pay-api' );
		const [ googleScript ] = scripts( 'google-pay-sdk' );

		const updated = [ ...GOOGLE_ARGS.slice( 0, 7 ), '20.00' ];
		const second = walletButtons.startGooglePay( render( updated ), HOST );
		expect( scripts( 'blink-google-pay-api' ) ).toHaveLength( 1 );
		expect( scripts( 'blink-google-pay-api' )[ 0 ] ).not.toBe( blinkScript );
		expect( scripts( 'google-pay-sdk' ) ).toEqual( [ googleScript ] );

		finish( 'blink-google-pay-api' );
		await second;
		expect( window.onGooglePayLoaded ).toHaveBeenCalledTimes( 2 );
		expect( window.onGooglePayLoaded ).toHaveBeenLastCalledWith( ...updated );
	} );

	test( 'a refresh while the scripts load starts Google Pay once, for the new fields', async () => {
		const first = walletButtons.startGooglePay( render(), HOST );
		const [ firstScript ] = scripts( 'blink-google-pay-api' );
		const updated = [ ...GOOGLE_ARGS.slice( 0, 7 ), '20.00' ];
		const second = walletButtons.startGooglePay( render( updated ), HOST );

		firstScript.dispatchEvent( new Event( 'load' ) );
		finish( 'blink-google-pay-api' );
		finish( 'google-pay-sdk' );
		expect( await Promise.all( [ first, second ] ) ).toEqual( [ false, true ] );
		expect( window.onGooglePayLoaded.mock.calls ).toEqual( [ updated ] );
	} );

	test( 'removes the previous Google Pay button before asking for a new one', async () => {
		const form = render();
		form.querySelector( '#container' ).innerHTML = '<button id="gpay-button-online-api-id"></button>';
		const started = walletButtons.startGooglePay( form, HOST );
		finish( 'blink-google-pay-api' );
		finish( 'google-pay-sdk' );
		await started;
		expect( document.querySelector( '#gpay-button-online-api-id' ) ).toBeNull();
	} );

	test( 'a script that fails to load is reported and can be tried again', async () => {
		const form = render();
		const failed = walletButtons.startGooglePay( form, HOST );
		finish( 'blink-google-pay-api' );
		finish( 'google-pay-sdk', 'error' );
		expect( await failed ).toBe( false );
		expect( consoleError ).toHaveBeenCalledTimes( 1 );
		expect( scripts( 'google-pay-sdk' ) ).toHaveLength( 0 );

		const retried = walletButtons.startGooglePay( form, HOST );
		finish( 'blink-google-pay-api' );
		finish( 'google-pay-sdk' );
		expect( await retried ).toBe( true );
	} );

	test( 'loads nothing when there is no wallet, or its settings are unreadable', async () => {
		const form = render();
		form.querySelector( '#blinkGooglePay' ).setAttribute( 'data-blink-wallet-args', 'alert(1)' );
		form.querySelector( '#apple-pay-btn' ).remove();
		expect( await walletButtons.startGooglePay( form, HOST ) ).toBe( false );
		expect( await walletButtons.startApplePay( form, HOST ) ).toBe( false );
		expect( await walletButtons.startGooglePay( null, HOST ) ).toBe( false );
		expect( await walletButtons.startApplePay( null, HOST ) ).toBe( false );
		expect( document.querySelectorAll( 'script' ) ).toHaveLength( 0 );
	} );

	test( 'an Apple Pay click calls Blink once, during the click, on every refresh', () => {
		walletButtons.startApplePay( render(), HOST );
		click( document.querySelector( '#apple-pay-btn span' ) );
		expect( window.onApplePayButtonClicked.mock.calls ).toEqual( [ APPLE_ARGS ] );

		const updated = [ '123', '20.00', ...APPLE_ARGS.slice( 2 ) ];
		walletButtons.startApplePay( render( GOOGLE_ARGS, updated ), HOST );
		click( document.querySelector( '#apple-pay-btn' ) );
		expect( window.onApplePayButtonClicked.mock.calls ).toEqual( [ APPLE_ARGS, updated ] );

		click( document.querySelector( '#googlePayToken' ) );
		expect( window.onApplePayButtonClicked ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'a second copy of this file on the page does not open Apple Pay twice', () => {
		walletButtons.startApplePay( render(), HOST );
		jest.isolateModules( () => {
			require( '../assets/js/wallet-buttons' ).startApplePay( document.querySelector( 'form' ), HOST );
		} );
		click( document.querySelector( '#apple-pay-btn' ) );
		expect( window.onApplePayButtonClicked ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'loads Apple\'s SDK once, and Blink\'s Apple script again only when asked', async () => {
		const first = walletButtons.startApplePay( render(), HOST );
		finish( 'apple-pay-sdk' );
		finish( 'blink-apple-pay-api' );
		expect( await first ).toBe( true );
		expect( window.blinkApplePaySdkLoaded ).toBe( true );
		const [ sdk ] = scripts( 'apple-pay-sdk' );
		const [ blinkScript ] = scripts( 'blink-apple-pay-api' );

		expect( await walletButtons.startApplePay( render(), HOST, false ) ).toBe( true );
		expect( scripts( 'blink-apple-pay-api' ) ).toEqual( [ blinkScript ] );

		walletButtons.startApplePay( render(), HOST );
		expect( scripts( 'blink-apple-pay-api' ) ).toHaveLength( 1 );
		expect( scripts( 'blink-apple-pay-api' )[ 0 ] ).not.toBe( blinkScript );
		expect( scripts( 'apple-pay-sdk' ) ).toEqual( [ sdk ] );
	} );

	test( 'tells Blink\'s script when Apple\'s SDK failed', async () => {
		const started = walletButtons.startApplePay( render(), HOST );
		finish( 'blink-apple-pay-api' );
		finish( 'apple-pay-sdk', 'error' );
		expect( await started ).toBe( false );
		expect( window.blinkApplePaySdkLoaded ).toBe( false );
	} );

	test( 'a new try after Apple\'s SDK failed does not look failed while it loads', async () => {
		const failed = walletButtons.startApplePay( render(), HOST );
		finish( 'blink-apple-pay-api' );
		finish( 'apple-pay-sdk', 'error' );
		await failed;

		// Blink's script removes the button if the flag is false when it runs.
		const retried = walletButtons.startApplePay( render(), HOST );
		expect( scripts( 'apple-pay-sdk' ) ).toHaveLength( 1 );
		expect( window.blinkApplePaySdkLoaded ).toBeUndefined();

		finish( 'blink-apple-pay-api' );
		finish( 'apple-pay-sdk' );
		expect( await retried ).toBe( true );
		expect( window.blinkApplePaySdkLoaded ).toBe( true );
	} );

	test( 'shares one script between callers that ask at the same time', async () => {
		const loads = [ 1, 2 ].map( () => walletButtons.loadWalletScriptOnce( 'https://example.com/a.js', 'a' ) );
		expect( scripts( 'a' ) ).toHaveLength( 1 );
		finish( 'a' );
		await Promise.all( loads );
		await walletButtons.loadWalletScriptOnce( 'https://example.com/a.js', 'a' );
		expect( scripts( 'a' ) ).toHaveLength( 1 );
	} );
} );
