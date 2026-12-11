<?php

define( 'ABSPATH', __DIR__ . '/' );

$test_http_requests = array();
$test_orders        = array();
$test_is_order_pay  = false;

function __( $text, $domain = null ) {
	return $text;
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_email( $value ) {
	return (string) $value;
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return stripslashes( (string) $value );
}

function wc_get_order( $order_id ) {
	global $test_orders;
	return isset( $test_orders[ $order_id ] ) ? $test_orders[ $order_id ] : null;
}

$test_is_store_api = false;

class Blink_Payment_Token_Test_WooCommerce {
	public $cart = null;

	public function is_store_api_request() {
		global $test_is_store_api;
		return $test_is_store_api;
	}
}

function WC() {
	static $woocommerce;
	if ( ! $woocommerce ) {
		$woocommerce = new Blink_Payment_Token_Test_WooCommerce();
	}

	return $woocommerce;
}

function is_wc_endpoint_url( $endpoint ) {
	global $test_is_order_pay;
	return 'order-pay' === $endpoint && $test_is_order_pay;
}

function blink_pg_error_payment_process( $message ) {
	return array(
		'result' => 'failure',
		'error'  => $message,
	);
}

function get_woocommerce_currency() {
	return 'GBP';
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function absint( $value ) {
	return abs( (int) $value );
}

function wp_remote_post( $url, $args ) {
	global $test_http_requests;
	$test_http_requests[] = array(
		'url'  => $url,
		'args' => $args,
	);

	return array(
		'body'     => wp_json_encode( array( 'url' => 'https://example.com/complete' ) ),
		'response' => array( 'code' => 200 ),
	);
}

function is_wp_error( $response ) {
	return false;
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'];
}

function set_transient( $key, $value, $expiration ) {
	return true;
}

class Blink_PG_Logger {
	public static function log( $message, $context = null ) {
	}

	public static function http_response_context( $response ) {
		return array();
	}
}

require_once dirname( __DIR__ ) . '/includes/helper.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-utils.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-handler.php';

class Blink_Payment_Token_Test_Order {
	private $id;

	public function __construct( $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_total() {
		return 16.0;
	}

	public function get_billing_email() {
		return 'customer@example.com';
	}

	public function get_billing_first_name() {
		return 'Test';
	}

	public function get_billing_last_name() {
		return 'Customer';
	}

	public function get_billing_address_1() {
		return '1 Test Street';
	}

	public function get_billing_address_2() {
		return '';
	}

	public function get_billing_postcode() {
		return 'TE1 1ST';
	}

	public function add_meta_data( $key, $value ) {
		$GLOBALS['test_order_meta'][ $key ] = $value;
	}

	public function save() {
	}
}

class Blink_Payment_Token_Test_Utils {
	public function blink_set_tokens( $intent_id ) {
		return array( 'access_token' => 'access-token' );
	}

	public function blink_set_intents( $request, $order ) {
		return array(
			'merchant_id'    => 'merchant-id',
			'payment_intent' => 'payment-intent',
		);
	}

	public function blink_destroy_session_tokens( $intent_id ) {
	}
}

class Blink_Payment_Token_Test_Gateway {
	public $host_url             = 'https://gateway.example.com';
	public $payment_methods       = array( 'credit-card', 'direct-debit', 'open-banking' );
	public $preauthorize_payments = false;
	public $utils;

	public function __construct() {
		$this->utils = new Blink_Payment_Token_Test_Utils();
	}

	public function blink_is_hosted() {
		return false;
	}

	public function blink_get_return_url( $order ) {
		return 'https://example.com/order/' . $order->get_id();
	}
}

function blink_payment_token_assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException(
			$message . '\nExpected: ' . var_export( $expected, true ) . '\nActual: ' . var_export( $actual, true )
		);
	}
}

function blink_payment_token_request( $payment_by, $payment_token = null ) {
	$request = array(
		'payment_by'              => $payment_by,
		'intent_id'               => 'intent-id',
		'type'                    => '1',
		'device_timezone'         => '0',
		'device_capabilities'     => 'javascript',
		'device_accept_language'  => 'en-GB',
		'device_screen_resolution' => '1920x1080',
		'customer_name'           => 'Test Customer',
		'customer_email'          => 'customer@example.com',
	);

	if ( null !== $payment_token ) {
		$request['paymentToken'] = $payment_token;
	}

	return $request;
}

function blink_payment_token_run_request( $request, $is_order_pay = false, $is_store_api = false ) {
	global $test_http_requests, $test_is_order_pay, $test_is_store_api;

	$test_http_requests = array();
	$test_is_order_pay  = $is_order_pay;
	$test_is_store_api  = $is_store_api;
	$_POST              = $request;
	$_REQUEST           = $request;

	$handler = new Blink_PG_Payment_Handler( new Blink_Payment_Token_Test_Gateway() );
	$result  = $handler->blink_handle_payment( 17037 );
	$test_is_store_api = false;

	blink_payment_token_assert_same( 'success', $result['result'], 'Expected checkout to succeed.' );
	blink_payment_token_assert_same( 1, count( $test_http_requests ), 'Expected one API request.' );
	blink_payment_token_assert_same(
		'{"order_info":{"order_id":17037}}',
		$test_http_requests[0]['args']['body']['merchant_data'],
		'Every Direct request must send only the nested order ID, without customer data.'
	);

	return $test_http_requests[0];
}

function blink_payment_token_direct_debit_request( $branch_code, $account_number ) {
	return array_merge(
		blink_payment_token_request( 'direct-debit' ),
		array(
			'given_name'          => 'Test',
			'family_name'         => 'Customer',
			'email'               => 'customer@example.com',
			'account_holder_name' => 'Test Customer',
			'branch_code'         => $branch_code,
			'account_number'      => $account_number,
		)
	);
}

function blink_payment_token_run_failing_request( $request ) {
	global $test_http_requests;

	$test_http_requests = array();
	$_POST              = $request;
	$_REQUEST           = $request;
	$handler            = new Blink_PG_Payment_Handler( new Blink_Payment_Token_Test_Gateway() );
	$result             = $handler->blink_handle_payment( 17037 );

	blink_payment_token_assert_same( 'failure', $result['result'], 'Checkout must fail for ' . $request['branch_code'] . ' / ' . $request['account_number'] . '.' );
	blink_payment_token_assert_same( array(), $test_http_requests, 'Nothing is sent to Blink.' );

	return $result;
}

$apple_payment_data = array(
	'data'      => 'encrypted-data',
	'signature' => 'signature-value',
	'header'    => array(
		'publicKeyHash'      => 'public-key-hash',
		'ephemeralPublicKey' => 'ephemeral-public-key',
		'transactionId'      => 'transaction-id',
	),
	'version'   => 'EC_v1',
);
$apple_payment_json = wp_json_encode( $apple_payment_data );
$test_orders[17037] = new Blink_Payment_Token_Test_Order( 17037 );

$tests = array(
	'Open Banking sends minimal merchant_data and retains customer request fields' => function () {
		$request = blink_payment_token_run_request( blink_payment_token_request( 'open-banking' ) );
		blink_payment_token_assert_same( 'https://gateway.example.com/pay/v1/openbankings', $request['url'], 'Expected the Open Banking endpoint.' );
		blink_payment_token_assert_same( 'customer@example.com', $request['args']['body']['user_email'], 'Customer email outside merchant_data must be retained.' );
	},
	'Apple Pay keeps paymentData JSON text in the outgoing API body' => function () use ( $apple_payment_json ) {
		$request = blink_payment_token_run_request(
			blink_payment_token_request( 'apple-pay', addslashes( $apple_payment_json ) )
		);

		blink_payment_token_assert_same( 'https://gateway.example.com/pay/v1/applepay', $request['url'], 'Expected the Apple Pay endpoint.' );
		blink_payment_token_assert_same( $apple_payment_json, $request['args']['body']['paymentToken'], 'Expected Apple Pay token JSON to remain a scalar string.' );

		$encoded_body = http_build_query( $request['args']['body'] );
		blink_payment_token_assert_same( false, false !== strpos( $encoded_body, 'paymentToken%5B' ), 'Apple Pay token must not be expanded into bracketed fields.' );
	},
	'Google Pay keeps its existing decoded token representation' => function () use ( $apple_payment_json, $apple_payment_data ) {
		$request = blink_payment_token_run_request(
			blink_payment_token_request( 'google-pay', addslashes( $apple_payment_json ) )
		);

		blink_payment_token_assert_same( 'https://gateway.example.com/pay/v1/googlepay', $request['url'], 'Expected the Google Pay endpoint.' );
		blink_payment_token_assert_same( $apple_payment_data, $request['args']['body']['paymentToken'], 'Expected Google Pay token decoding to remain unchanged.' );
	},
	'credit card data keeps its existing token representation' => function () use ( $apple_payment_json ) {
		$request                     = blink_payment_token_request( 'credit-card' );
		$request['credit-card-data'] = http_build_query(
			array(
				'paymentToken' => $apple_payment_json,
				'type'         => '1',
			)
		);
		$http_request = blink_payment_token_run_request( $request );

		blink_payment_token_assert_same( 'https://gateway.example.com/pay/v1/creditcards', $http_request['url'], 'Expected the credit-card endpoint.' );
		blink_payment_token_assert_same( $apple_payment_json, $http_request['args']['body']['paymentToken'], 'Expected credit-card token handling to remain unchanged.' );
	},
	'Direct checkout still uses the direct debit request path' => function () {
		$request = blink_payment_token_request( 'direct-debit' );
		$request = array_merge(
			$request,
			array(
				'given_name'          => 'Test',
				'family_name'         => 'Customer',
				'company_name'        => '',
				'email'               => 'customer@example.com',
				'account_holder_name' => 'Test Customer',
				'branch_code'         => '123456',
				'account_number'      => '12345678',
			)
		);
		$http_request = blink_payment_token_run_request( $request );

		blink_payment_token_assert_same( 'https://gateway.example.com/pay/v1/directdebits', $http_request['url'], 'Expected the Direct Debit endpoint.' );
		blink_payment_token_assert_same( false, isset( $http_request['args']['body']['paymentToken'] ), 'Direct Debit must not gain a payment token.' );
	},
	'block checkout Google Pay token keeps the escaped JSON inside it' => function () {
		// Google's token holds JSON text in signedMessage. The Store API posts it
		// unslashed as paymenttoken, so unslashing would break those escapes.
		$signed_message = '{"encryptedMessage":"abc/def+==","tag":"xyz"}';
		$google_token   = json_encode(
			array(
				'protocolVersion' => 'ECv2',
				'signedMessage'   => $signed_message,
			)
		);
		$request                 = blink_payment_token_request( 'google-pay' );
		$request['paymenttoken'] = $google_token;
		$http_request            = blink_payment_token_run_request( $request );

		blink_payment_token_assert_same( $signed_message, $http_request['args']['body']['paymentToken']['signedMessage'], 'signedMessage must reach Blink unchanged.' );
	},
	'Apple Pay token with slashes in it comes back exactly as sent' => function () {
		$apple_json   = '{"data":"ab/cd+ef==","header":{"publicKeyHash":"x/y="},"version":"EC_v1"}';
		$http_request = blink_payment_token_run_request( blink_payment_token_request( 'apple-pay', addslashes( $apple_json ) ) );

		blink_payment_token_assert_same( $apple_json, $http_request['args']['body']['paymentToken'], 'Apple Pay JSON text must not change.' );
	},
	'Apple Pay token that is not JSON is refused' => function () {
		global $test_http_requests;
		$test_http_requests = array();
		$_POST              = blink_payment_token_request( 'apple-pay', 'not json' );
		$_REQUEST           = $_POST;
		$handler            = new Blink_PG_Payment_Handler( new Blink_Payment_Token_Test_Gateway() );
		$result             = $handler->blink_handle_payment( 17037 );

		blink_payment_token_assert_same( 'failure', $result['result'], 'Checkout must fail.' );
		blink_payment_token_assert_same( array(), $test_http_requests, 'Nothing is sent to Blink.' );
	},
	'tags are stripped from wallet tokens and customer fields' => function () {
		$request                  = blink_payment_token_request( 'google-pay', json_encode( array( 'signature' => '<b>sig</b>' ) ) );
		$request['customer_name'] = '<b>Test</b> Customer';
		$http_request             = blink_payment_token_run_request( $request );

		blink_payment_token_assert_same( array( 'signature' => 'sig' ), $http_request['args']['body']['paymentToken'], 'Token values are sanitised.' );
		blink_payment_token_assert_same( 'Test Customer', $http_request['args']['body']['customer_name'], 'Customer name is sanitised.' );
	},
	'intent_id is sanitised before it is saved on the order' => function () {
		$GLOBALS['test_order_meta'] = array();
		$request                    = blink_payment_token_request( 'google-pay', json_encode( array( 'signature' => 'sig' ) ) );
		$request['intent_id']       = '<i>intent-id</i>';
		blink_payment_token_run_request( $request );

		blink_payment_token_assert_same( 'intent-id', $GLOBALS['test_order_meta']['_blink_intent_id'], 'Saved intent ID is sanitised.' );
	},
	'direct debit bank details lose spaces and hyphens and unexpected fields are not sent' => function () {
		$request = blink_payment_token_direct_debit_request( '12-34-56', '1234 5678' );
		$request['unexpected'] = 'value';
		$body    = blink_payment_token_run_request( $request )['args']['body'];

		blink_payment_token_assert_same( '123456', $body['branch_code'], 'Hyphens are removed from the sort code.' );
		blink_payment_token_assert_same( '12345678', $body['account_number'], 'Spaces are removed from the account number.' );
		blink_payment_token_assert_same( '', $body['company_name'], 'A missing optional field is sent empty, without a PHP notice.' );
		blink_payment_token_assert_same( false, isset( $body['unexpected'] ), 'Unexpected fields are not sent.' );
	},
	'checkout fields keep only expected scalar values' => function () {
		$fields = blink_pg_get_checkout_request(
			array(
				'customer_name' => array( 'not', 'scalar' ),
				'order'         => '42abc',
				'payment_by'    => ' credit-card ',
				'other'         => 'dropped',
			)
		);
		blink_payment_token_assert_same(
			array(
				'order'      => 42,
				'payment_by' => 'credit-card',
			),
			$fields,
			'Only expected scalar fields are kept, sanitised.'
		);
	},
	'a sort code typed with spaces is accepted' => function () {
		$body = blink_payment_token_run_request( blink_payment_token_direct_debit_request( '12 34 56', '12345678' ) )['args']['body'];

		blink_payment_token_assert_same( '123456', $body['branch_code'], 'Spaces are removed from the sort code.' );
	},
	'direct debit with letters in the bank details is refused before Blink is called' => function () {
		$result = blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '12a345b6', '12345678' ) );
		blink_payment_token_assert_same( true, false !== strpos( $result['error'], 'sort code' ), 'The shopper is told the sort code is wrong.' );

		$result = blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '123456', '1234x678' ) );
		blink_payment_token_assert_same( true, false !== strpos( $result['error'], 'account number' ), 'The shopper is told the account number is wrong.' );
	},
	'direct debit with the wrong number of digits is refused before Blink is called' => function () {
		blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '12345', '12345678' ) );
		blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '1234567', '12345678' ) );
		blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '123456', '12345' ) );
		blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '123456', '01234' ) );
		blink_payment_token_run_failing_request( blink_payment_token_direct_debit_request( '123456', '123456789' ) );
	},
	'6, 7 and 8 digit account numbers reach Blink as typed, leading zeros kept' => function () {
		$cases = array(
			'012345'      => '012345',
			'0123456'     => '0123456',
			'01234567'    => '01234567',
			'01-23-45-67' => '01234567',
			'0123 456'    => '0123456',
		);
		foreach ( $cases as $typed => $expected ) {
			$body = blink_payment_token_run_request( blink_payment_token_direct_debit_request( '012345', $typed ) )['args']['body'];
			blink_payment_token_assert_same( $expected, $body['account_number'], "Account number {$typed}." );
			blink_payment_token_assert_same( '012345', $body['branch_code'], 'Sort code with a leading zero.' );
		}
	},
	'classic checkout fields are unslashed' => function () {
		// WordPress slashes form posts, so O'Brien arrives as O\'Brien.
		$request                  = blink_payment_token_request( 'google-pay', json_encode( array( 'signature' => 'sig' ) ) );
		$request['customer_name'] = addslashes( "Dan O'Brien" );
		$body                     = blink_payment_token_run_request( $request )['args']['body'];

		blink_payment_token_assert_same( "Dan O'Brien", $body['customer_name'], 'The slash WordPress added is removed.' );
	},
	'block checkout fields keep the backslashes the shopper typed' => function () {
		// The Store API puts its payment data in $_POST without slashing it.
		$request                     = blink_payment_token_request( 'google-pay' );
		$request['paymenttoken']     = json_encode( array( 'signature' => 'sig' ) );
		$request['customer_name']    = "Dan O'Brien";
		$request['customer_address'] = 'Unit 4\\5 High Street';
		$body                        = blink_payment_token_run_request( $request, false, true )['args']['body'];

		blink_payment_token_assert_same( "Dan O'Brien", $body['customer_name'], 'An apostrophe is unchanged.' );
		blink_payment_token_assert_same( 'Unit 4\\5 High Street', $body['customer_address'], 'A backslash is kept.' );
	},
	'block checkout is detected from rest_route with plain permalinks' => function () {
		$_GET = array( 'rest_route' => '/wc/store/v1/checkout' );
		blink_payment_token_assert_same( true, blink_pg_is_store_api_request(), 'Store API route in rest_route.' );
		$_GET = array( 'rest_route' => '/blink-payment-gateway/v1/webhook' );
		blink_payment_token_assert_same( false, blink_pg_is_store_api_request(), "The plugin's own REST routes are slashed form posts." );
		$_GET = array();
		blink_payment_token_assert_same( false, blink_pg_is_store_api_request(), 'Not a REST request.' );
	},
	'order-pay Apple Pay shares the scalar token path' => function () use ( $apple_payment_json ) {
		$request = blink_payment_token_run_request(
			blink_payment_token_request( 'apple-pay', addslashes( $apple_payment_json ) ),
			true
		);

		blink_payment_token_assert_same( $apple_payment_json, $request['args']['body']['paymentToken'], 'Expected order-pay Apple Pay token JSON to remain a scalar string.' );
	},
);

$failures = 0;
foreach ( $tests as $name => $test ) {
	try {
		$test();
		echo "PASS: {$name}\n";
	} catch ( Throwable $error ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$name} - {$error->getMessage()}\n" );
	}
}

echo count( $tests ) . ' tests, ' . $failures . " failures\n";
exit( 0 === $failures ? 0 : 1 );
