<?php
/**
 * Only the fields the plugin uses are kept from Blink's token and intent responses,
 * each one sanitised, and a response whose token or payment intent sanitising would
 * change is refused. Messages from Blink are sanitised before they are stored.
 *
 * Runs against WordPress's own sanitising functions. Set WP_CORE_DIR if the plugin is
 * not inside a WordPress install.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'WC_VERSION', '11.4.2' );

$core = ( getenv( 'WP_CORE_DIR' ) ? rtrim( getenv( 'WP_CORE_DIR' ), '/' ) : dirname( __DIR__, 4 ) ) . '/wp-includes';
if ( ! is_file( $core . '/html-api/class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "FAIL: WordPress not found at $core. Set WP_CORE_DIR.\n" );
	exit( 1 );
}

// Any PHP warning (such as "Undefined array key") fails the test.
set_error_handler(
	function ( $severity, $message, $file, $line ) {
		if ( E_DEPRECATED === $severity ) {
			return false;
		}
		throw new ErrorException( $message . ' in ' . basename( $file ) . ':' . $line, 0, $severity );
	}
);

$ars_transients    = array();
$ars_responses     = array();
$ars_requests      = array();
$ars_options       = array();
$ars_admin_notices = array();
$ars_wc_notices    = array();

function __( $text, $domain = null ) { return $text; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function do_action( ...$args ) {}
function apply_filters( $hook, $value ) { return $value; }
function get_option( $name, $fallback = false ) {
	global $ars_options;
	return 'blog_charset' === $name ? 'UTF-8' : ( $ars_options[ $name ] ?? $fallback );
}
function update_option( $name, $value ) {
	global $ars_options;
	$ars_options[ $name ] = $value;
	return true;
}
function is_utf8_charset( $charset = null ) { return true; }
function _wp_can_use_pcre_u( $set = null ) { return true; }
function _canonical_charset( $charset ) { return $charset; }
function wp_allowed_protocols() { return array( 'http', 'https' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function did_action( $hook ) { return 1; }
function _doing_it_wrong( $name, $message, $version ) { throw new RuntimeException( "$name: $message" ); }
if ( ! function_exists( 'array_any' ) ) {
	// WordPress polyfills this in compat.php.
	function array_any( array $items, callable $callback ) {
		foreach ( $items as $key => $item ) {
			if ( $callback( $item, $key ) ) {
				return true;
			}
		}
		return false;
	}
}
function get_bloginfo( $name = '' ) { return 'version' === $name ? '7.2' : 'Shop'; }
function is_admin() { return false; }
function is_checkout() { return true; }
function is_wc_endpoint_url( $endpoint ) { return false; }
function get_woocommerce_currency() { return 'GBP'; }
function get_transient( $key ) {
	global $ars_transients;
	return $ars_transients[ $key ] ?? false;
}
function set_transient( $key, $value, $ttl ) {
	global $ars_transients;
	$ars_transients[ $key ] = $value;
	return true;
}
function wc_add_notice( $message, $type = 'success' ) {
	global $ars_wc_notices;
	$ars_wc_notices[] = $message;
}
function WC() {
	return new class() {
		public $cart = null;
		public function api_request_url( $name ) { return 'https://shop.test/wc-api/' . $name . '/'; }
	};
}
/** Returns the next queued response for the endpoint. */
function wp_remote_post( $url, $args ) {
	global $ars_responses, $ars_requests;
	$ars_requests[] = $args['method'] . ' ' . $url;
	$endpoint       = false !== strpos( $url, '/tokens' ) ? 'token' : 'intent';
	$next           = array_shift( $ars_responses[ $endpoint ] );
	return array(
		'code'     => $next[0],
		'body'     => is_string( $next[1] ) ? $next[1] : json_encode( $next[1] ),
		'response' => array( 'code' => $next[0], 'message' => 'Status text' ),
	);
}
function is_wp_error( $response ) { return false; }
function wp_remote_retrieve_headers( $response ) { return array(); }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function wp_remote_retrieve_response_code( $response ) { return $response['code']; }

class WC_Admin_Notices {
	public function add_custom_notice( $name, $html ) {
		global $ars_admin_notices;
		$ars_admin_notices[ $name ] = $html;
	}
}
class Blink_PG_Logger {
	public static function log( $message, $context = array() ) {}
	public static function http_response_context( $response ) { return array(); }
}
class WC_Payment_Gateway {}

foreach ( array( 'class-wp-token-map.php', 'compat-utf8.php', 'utf8.php', 'formatting.php', 'kses.php', 'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-doctype-info.php', 'html-api/class-wp-html-tag-processor.php' ) as $file ) {
	// Some of these files exist only in newer WordPress versions.
	if ( is_file( $core . '/' . $file ) ) {
		require_once $core . '/' . $file;
	}
}
require_once dirname( __DIR__ ) . '/includes/helper.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-elements.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-utils.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-gateway.php';

function ars_assert( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Expected: ' . var_export( $expected, true ) . ' Actual: ' . var_export( $actual, true ) );
	}
}

const ARS_SCRIPT = '<script>alert(1)</script>';
// The formats Blink uses: a JWT, and "pi_" with URL-safe base64.
const ARS_TOKEN  = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJtZXJjaGFudF9pZCI6MX0.c2ln-_bmF0dXJl';
const ARS_INTENT = 'pi_Zm9v-YmFy_YmF6';

/** A token response with every field Blink sends. */
function ars_token( $changes = array() ) {
	return array_merge(
		array(
			'access_token'       => ARS_TOKEN,
			'expired_on'         => gmdate( 'Y-m-d\TH:i:s\Z', time() + 1800 ),
			'payment_types'      => array( 'credit-card', 'direct-debit', 'open-banking' ),
			'currencies'         => array( 'GBP' ),
			'payment_api_status' => true,
			'account_name'       => 'Shop' . ARS_SCRIPT,
			'account_status'     => 'live',
		),
		$changes
	);
}

/** An intent response with every field Blink sends. */
function ars_intent( $changes = array() ) {
	return array_merge(
		array(
			'id'               => 77,
			'payment_intent'   => ARS_INTENT,
			'transaction_type' => 'SALE',
			'expiry_date'      => gmdate( 'Y-m-d\TH:i:s\Z', time() + 1800 ),
			'amount'           => '12.50',
			'currency'         => 'GBP',
			'payment_type'     => 'credit-card',
			'return_url'       => 'https://shop.test/',
			'notification_url' => null,
			'card_layout'      => 'basic',
			'element'          => array( 'ccElement' => '<div class="a">card</div>' ),
			'merchant_id'      => '123456',
			'unused'           => ARS_SCRIPT,
		),
		$changes
	);
}

function ars_without( $data, $key ) {
	unset( $data[ $key ] );
	return $data;
}

function ars_utils() {
	$gateway = new class() {
		public $preauthorize_payments = false;
		public $host_url              = 'https://blink.test/api';
		public $api_key               = 'key';
		public $secret_key            = 'secret';
		public $version               = '1';
		public function blink_get_return_url( $order ) { return 'https://shop.test/'; }
	};
	return new Blink_PG_Payment_Utils( $gateway );
}

/** Run blink_set_intents() with one token and one intent response. */
function ars_set_intents( $token, $intent, $request = array() ) {
	global $ars_responses;
	$_SERVER['REQUEST_URI'] = '/wp-json/blink/v1/set-intent';
	$ars_responses          = array(
		'token'  => array( array( 201, $token ) ),
		'intent' => is_array( $intent ) && isset( $intent[0] ) ? $intent : array( array( 201, $intent ) ),
	);
	return ars_utils()->blink_set_intents( $request, null, 12.5 );
}

$tests = array();

$tests['only the fields the plugin uses are stored'] = function () {
	global $ars_transients;
	$token  = ars_token();
	$body   = ars_intent();
	$intent = ars_set_intents( $token, $body );
	$expect = array(
		'id'             => '77',
		'payment_intent' => ARS_INTENT,
		'merchant_id'    => '123456',
		'amount'         => '12.50',
		'expiry_date'    => $body['expiry_date'],
		'element'        => array( 'ccElement' => '<div class="a">card</div>' ),
	);
	ars_assert( $expect, $intent, 'Returned intent.' );
	ars_assert( $expect, $ars_transients['blink_pg_intent_id_77'], 'Stored intent.' );
	ars_assert(
		array(
			'access_token'  => ARS_TOKEN,
			'expired_on'    => $token['expired_on'],
			'payment_types' => $token['payment_types'],
		),
		$ars_transients['blink_pg_token_id_77'],
		'Stored token.'
	);
	ars_assert( 2, count( $ars_transients ), 'Nothing else is stored.' );
};

$tests['script tags in the other fields are removed'] = function () {
	global $ars_transients;
	ars_set_intents(
		ars_token( array( 'payment_types' => array( 'credit-card' . ARS_SCRIPT, ARS_SCRIPT, array( 'x' ), 5 ) ) ),
		ars_intent(
			array(
				'merchant_id' => '123' . ARS_SCRIPT,
				'element'     => array(
					'ccElement'  => 'card' . ARS_SCRIPT,
					ARS_SCRIPT   => 'x',
					'ccMotoElement' => 'not shown by the plugin',
				),
			)
		)
	);
	ars_assert( false, strpos( serialize( $ars_transients ), 'script' ), 'No script is stored.' );
	ars_assert( '123', $ars_transients['blink_pg_intent_id_77']['merchant_id'], 'Merchant ID.' );
	ars_assert( array( 'ccElement' => 'card' ), $ars_transients['blink_pg_intent_id_77']['element'], 'Elements.' );
	ars_assert( array( 'credit-card' ), $ars_transients['blink_pg_token_id_77']['payment_types'], 'Payment types.' );
};

$tests['an access token that is missing or would be changed is refused'] = function () {
	global $ars_transients, $ars_admin_notices, $ars_requests;
	$cases = array(
		'script'    => ars_token( array( 'access_token' => ARS_TOKEN . ARS_SCRIPT ) ),
		'new line'  => ars_token( array( 'access_token' => ARS_TOKEN . "\r\nX-Header: 1" ) ),
		'space'     => ars_token( array( 'access_token' => ' ' . ARS_TOKEN ) ),
		'empty'     => ars_token( array( 'access_token' => '' ) ),
		'array'     => ars_token( array( 'access_token' => array( ARS_TOKEN ) ) ),
		'boolean'   => ars_token( array( 'access_token' => true ) ),
		'missing'   => ars_without( ars_token(), 'access_token' ),
		'not JSON'  => '<html>' . ARS_SCRIPT,
		'JSON text' => '"text"',
	);
	foreach ( $cases as $name => $token ) {
		$ars_transients    = array();
		$ars_admin_notices = array();
		$ars_requests      = array();
		ars_assert( array(), ars_set_intents( $token, ars_intent() ), "$name: no intent." );
		ars_assert( array(), $ars_transients, "$name: nothing stored." );
		ars_assert( array( 'POST https://blink.test/api/pay/v1/tokens' ), $ars_requests, "$name: the token is not used." );
		ars_assert( "Blink's response did not contain a valid access token.", $ars_admin_notices['blink-error'], "$name: message." );
	}
};

$tests['an intent whose ID or payment intent is missing or would be changed is refused'] = function () {
	global $ars_transients, $ars_admin_notices;
	$cases = array(
		'script'         => ars_intent( array( 'payment_intent' => ARS_INTENT . ARS_SCRIPT ) ),
		'percent code'   => ars_intent( array( 'payment_intent' => 'pi_a%3Cb' ) ),
		'array'          => ars_intent( array( 'payment_intent' => array( 'x' ) ) ),
		'missing'        => ars_without( ars_intent(), 'payment_intent' ),
		'null'           => ars_intent( array( 'payment_intent' => null ) ),
		'script in ID'   => ars_intent( array( 'id' => '77' . ARS_SCRIPT ) ),
		'path in ID'     => ars_intent( array( 'id' => '../77' ) ),
		'missing ID'     => ars_without( ars_intent(), 'id' ),
		'list as ID'     => ars_intent( array( 'id' => array( 77 ) ) ),
		'not JSON'       => '<html></html>',
	);
	foreach ( $cases as $name => $intent ) {
		$ars_transients    = array();
		$ars_admin_notices = array();
		ars_assert( array(), ars_set_intents( ars_token(), $intent ), "$name: no intent." );
		ars_assert( array(), $ars_transients, "$name: nothing stored." );
		ars_assert( "Blink's response did not contain a valid payment intent.", $ars_admin_notices['blink-error'], "$name: message." );
	}
};

$tests['missing or wrong optional fields are left empty'] = function () {
	$empty = array( 'merchant_id' => '', 'amount' => '', 'expiry_date' => '', 'element' => array() );
	$cases = array(
		'missing' => ars_intent(),
		'arrays'  => ars_intent( array( 'merchant_id' => array( 1 ), 'amount' => array( 1 ), 'expiry_date' => array( 1 ), 'element' => 'text' ) ),
		'invalid' => ars_intent( array( 'merchant_id' => null, 'amount' => '1' . ARS_SCRIPT, 'expiry_date' => ARS_SCRIPT, 'element' => null ) ),
	);
	foreach ( array_keys( $empty ) as $key ) {
		unset( $cases['missing'][ $key ] );
	}
	foreach ( $cases as $name => $body ) {
		ars_assert( $empty, array_intersect_key( ars_set_intents( ars_token(), $body ), $empty ), $name );
	}

	global $ars_transients;
	ars_set_intents( ars_token( array( 'expired_on' => 'not a date', 'payment_types' => 'credit-card' ) ), ars_intent() );
	ars_assert( array( 'access_token' => ARS_TOKEN ), $ars_transients['blink_pg_token_id_77'], 'Token.' );
};

$tests['a stored intent with no expiry date is replaced, not reused'] = function () {
	global $ars_transients, $ars_requests;
	$ars_transients['blink_pg_intent_id_77'] = array( 'id' => '77', 'expiry_date' => '' );
	ars_set_intents( ars_token(), ars_intent(), array( 'intent_id' => '77' ) );
	ars_assert( 'POST https://blink.test/api/pay/v1/intents', end( $ars_requests ), 'A new intent is created.' );
};

$tests['a token cached by an earlier version is reduced before it is used and stored again'] = function () {
	global $ars_transients, $ars_requests;
	$cached                                 = ars_token( array( 'payment_types' => array( 'credit-card' . ARS_SCRIPT ) ) );
	$ars_transients['blink_pg_token_id_77'] = $cached;
	ars_set_intents( ars_token( array( 'access_token' => 'not.used.token' ) ), ars_intent(), array( 'intent_id' => '77' ) );
	ars_assert(
		array(
			'access_token'  => ARS_TOKEN,
			'expired_on'    => $cached['expired_on'],
			'payment_types' => array( 'credit-card' ),
		),
		$ars_transients['blink_pg_token_id_77'],
		'Stored again.'
	);
	ars_assert( array( 'POST https://blink.test/api/pay/v1/intents' ), $ars_requests, 'No new token is requested.' );
};

$tests['a cached token that would be refused or has no readable expiry date is replaced'] = function () {
	global $ars_transients, $ars_requests;
	$cases = array(
		'script'          => ars_token( array( 'access_token' => ARS_TOKEN . ARS_SCRIPT ) ),
		'new line'        => ars_token( array( 'access_token' => ARS_TOKEN . "\r\nX-Header: 1" ) ),
		'array'           => ars_token( array( 'access_token' => array( ARS_TOKEN ) ) ),
		'expired'         => ars_token( array( 'expired_on' => '2020-01-01T00:00:00Z' ) ),
		'script as date'  => ars_token( array( 'expired_on' => ARS_SCRIPT ) ),
		'no expiry date'  => ars_without( ars_token(), 'expired_on' ),
		'not a token'     => 'text',
	);
	foreach ( $cases as $name => $cached ) {
		$ars_transients = array( 'blink_pg_token_id_77' => $cached );
		$ars_requests   = array();
		$new            = ars_token( array( 'access_token' => 'new.valid.token' ) );
		ars_set_intents( $new, ars_intent(), array( 'intent_id' => '77' ) );
		ars_assert( 'POST https://blink.test/api/pay/v1/tokens', $ars_requests[0], "$name: a new token is requested." );
		ars_assert( 'new.valid.token', $ars_transients['blink_pg_token_id_77']['access_token'], "$name: the new token is stored." );
		ars_assert( $new['expired_on'], $ars_transients['blink_pg_token_id_77']['expired_on'], "$name: with its expiry date." );
	}
};

$tests['an update is sanitised too, and an invalid one falls back to a new intent'] = function () {
	global $ars_requests;
	$request = array( 'intent_id' => '77', 'intent_expiry_date' => gmdate( 'c', time() + 600 ) );
	$intent  = ars_set_intents( ars_token(), array( array( 200, ars_intent() ) ), $request );
	ars_assert( false, isset( $intent['unused'] ), 'Unused fields are dropped.' );
	ars_assert( 'PATCH https://blink.test/api/pay/v1/intents/77', end( $ars_requests ), 'Updated.' );

	$bad    = ars_intent( array( 'payment_intent' => ARS_SCRIPT ) );
	$intent = ars_set_intents( ars_token(), array( array( 200, $bad ), array( 201, ars_intent( array( 'id' => 78 ) ) ) ), $request );
	ars_assert( '78', $intent['id'], 'The new intent is used.' );
};

$tests['saving the settings stores the payment types without the access token'] = function () {
	global $ars_options, $ars_responses;
	$gateway        = ( new ReflectionClass( 'Blink_PG_Payment_Gateway' ) )->newInstanceWithoutConstructor();
	$gateway->utils = ars_utils();
	$ars_responses  = array( 'token' => array( array( 201, ars_token( array( 'payment_types' => array( 'credit-card', ARS_SCRIPT ) ) ) ), array( 401, array( 'error' => 'no' ) ) ) );
	$gateway->blink_process_admin_options();
	ars_assert( array( 'payment_types' => array( 'credit-card' ) ), $ars_options['blink_pg_admin_token'], 'Saved.' );
	$gateway->blink_process_admin_options();
	ars_assert( array(), $ars_options['blink_pg_admin_token'], 'Refused keys.' );
};

$tests['messages from Blink are sanitised before they are stored'] = function () {
	global $ars_admin_notices, $ars_wc_notices;
	$default = 'Error! Something went wrong.';
	blink_pg_add_notice( array( 'error' => 'Bad key' . ARS_SCRIPT ) );
	ars_assert( 'Bad key', $ars_admin_notices['blink-error'], 'Admin notice.' );
	blink_pg_add_notice( array( 'error' => array( 'x' ) ) );
	ars_assert( $default, $ars_admin_notices['blink-error'], 'Admin notice from a list.' );

	ars_assert( 'Declined', blink_pg_error_payment_process( 'Declined' . ARS_SCRIPT )['messages'], 'Checkout message.' );
	blink_pg_error_payment_process( array( 'x' ) );
	blink_pg_error_payment_process( ARS_SCRIPT );
	ars_assert( array( 'Declined', $default, $default ), $ars_wc_notices, 'Checkout notices.' );

	ars_assert( 'Too late', blink_pg_api_message( array( 'error' => ARS_SCRIPT, 'message' => 'Too late' . ARS_SCRIPT ), 'none' ), 'Order note.' );
};

$failed = 0;
foreach ( $tests as $name => $test ) {
	$ars_transients    = array();
	$ars_requests      = array();
	$ars_options       = array();
	$ars_admin_notices = array();
	$ars_wc_notices    = array();
	try {
		$test();
		echo "PASS: $name\n";
	} catch ( Throwable $e ) {
		++$failed;
		echo "FAIL: $name: {$e->getMessage()}\n";
	}
}
echo count( $tests ) . " tests, $failed failures\n";
exit( $failed ? 1 : 0 );
