<?php
/**
 * Scripts and event handlers are removed from Blink's payment elements before they
 * are stored or shown, and the wallet settings are kept as plain data.
 *
 * tests/fixtures/blink-elements.json was made by Blink's own API code with test values.
 * Runs against WordPress's own HTML parser and wp_kses(). Set WP_CORE_DIR if the plugin
 * is not inside a WordPress install.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );

$core = ( getenv( 'WP_CORE_DIR' ) ? rtrim( getenv( 'WP_CORE_DIR' ), '/' ) : dirname( __DIR__, 4 ) ) . '/wp-includes';
if ( ! is_file( $core . '/html-api/class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "FAIL: WordPress not found at $core. Set WP_CORE_DIR.\n" );
	exit( 1 );
}

$test_transients = array();
$test_response   = array();
$test_logs       = array();

function __( $text, $domain = null ) {
	return $text;
}
function add_action( ...$args ) {
}
function add_filter( ...$args ) {
}
function do_action( ...$args ) {
}
function apply_filters( $hook, $value ) {
	return $value;
}
function get_option( $name, $fallback = false ) {
	return 'blog_charset' === $name ? 'UTF-8' : $fallback;
}
function is_utf8_charset( $charset = null ) {
	return true;
}
function _wp_can_use_pcre_u( $set = null ) {
	return true;
}
function _canonical_charset( $charset ) {
	return $charset;
}
function wp_allowed_protocols() {
	return array( 'http', 'https' );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}
function did_action( $hook ) {
	return 1;
}
function _doing_it_wrong( $name, $message, $version ) {
	throw new RuntimeException( "$name: $message" );
}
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
function is_wc_endpoint_url( $endpoint ) {
	return false;
}
function is_checkout() {
	return true;
}
function get_woocommerce_currency() {
	return 'GBP';
}
function get_transient( $key ) {
	global $test_transients;
	return $test_transients[ $key ] ?? false;
}
function set_transient( $key, $value, $ttl ) {
	global $test_transients;
	$test_transients[ $key ] = $value;
	return true;
}
function WC() {
	return new class() {
		public $cart = null;
		public function api_request_url( $name ) {
			return 'https://shop.test/wc-api/' . $name . '/';
		}
	};
}
function wp_remote_post( $url, $args ) {
	global $test_response;
	return $test_response;
}
function is_wp_error( $response ) {
	return false;
}
function wp_remote_retrieve_headers( $response ) {
	return array();
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function blink_pg_is_rest_request() {
	return true;
}
function blink_pg_check_timestamp_expired( $timestamp ) {
	return strtotime( $timestamp ) <= time() ? 1 : 0;
}

class Blink_PG_Logger {
	public static function log( $message, $context = array() ) {
		global $test_logs;
		$test_logs[] = $message;
	}
	public static function http_response_context( $response ) {
		return array();
	}
}

foreach ( array( 'class-wp-token-map.php', 'compat-utf8.php', 'utf8.php', 'formatting.php', 'kses.php', 'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-doctype-info.php', 'html-api/class-wp-html-tag-processor.php' ) as $file ) {
	// Some of these files exist only in newer WordPress versions.
	if ( is_file( $core . '/' . $file ) ) {
		require_once $core . '/' . $file;
	}
}
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-elements.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-utils.php';

function pe_assert( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Expected: ' . var_export( $expected, true ) . ' Actual: ' . var_export( $actual, true ) );
	}
}

function pe_fixture() {
	return json_decode( file_get_contents( __DIR__ . '/fixtures/blink-elements.json' ), true );
}

/** Every tag except scripts, with the attributes named, so two pieces of HTML can be compared. */
function pe_tags( $html, $skip_attributes = array() ) {
	$found = array();
	$tags  = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
		if ( 'SCRIPT' === $tags->get_tag() ) {
			continue;
		}
		$attributes = array();
		foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
			if ( ! in_array( $name, $skip_attributes, true ) ) {
				$attributes[ $name ] = $tags->get_attribute( $name );
			}
		}
		ksort( $attributes );
		$found[] = array( ( $tags->is_tag_closer() ? '/' : '' ) . $tags->get_tag(), $attributes );
	}
	return $found;
}

/** Names of any script tags, event handlers or script URLs in the HTML. */
function pe_executable( $html ) {
	$found = array();
	$tags  = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag() ) {
		if ( in_array( $tags->get_tag(), array( 'SCRIPT', 'IFRAME', 'OBJECT', 'EMBED', 'LINK', 'BASE', 'FORM', 'SVG' ), true ) ) {
			$found[] = $tags->get_tag();
		}
		foreach ( (array) $tags->get_attribute_names_with_prefix( 'on' ) as $name ) {
			$found[] = $name;
		}
	}
	return $found;
}

function pe_args( $html, $tag ) {
	$tags = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag( $tag ) ) {
		$args = $tags->get_attribute( Blink_PG_Payment_Elements::WALLET_ARGS_ATTRIBUTE );
		if ( null !== $args ) {
			return json_decode( $args, true );
		}
	}
	return null;
}

function pe_google( $onload ) {
	return '<div id="blinkGooglePay"><script async src="https://pay.google.com/gp/p/js/pay.js" onload="' . $onload . '"></script></div><div id="container"></div>';
}

function pe_clean( $key, $html ) {
	return Blink_PG_Payment_Elements::sanitize( array( $key => $html ) )[ $key ];
}

$google_args = array( 'TEST', '123', 'BCR2DN', 'shop.test', "Joe's Fish & Chips", 'eyJhbGciOiJFUzI1NiJ9.eyJtIjoiMSJ9.c2ln-_x', 'GBP', '12.50' );
$apple_args  = array( '123', '12.50', 'WC-1', 'GBP', "Joe's Fish & Chips", '77', 'shop.test', 'https://secure.blinkpayment.co.uk/' );

$tests = array();

$tests['the fixture still has the scripts and handlers this is about'] = function () {
	$fixture = pe_fixture();
	pe_assert( array( 'SCRIPT', 'SCRIPT', 'onload' ), pe_executable( $fixture['gpElement'] ), 'Google Pay.' );
	pe_assert( array( 'SCRIPT', 'SCRIPT', 'onclick' ), pe_executable( $fixture['apElement'] ), 'Apple Pay.' );
};

$tests['nothing executable is left in any element'] = function () {
	$clean = Blink_PG_Payment_Elements::sanitize( pe_fixture() );
	pe_assert( array( 'ccElement', 'ddElement', 'obElement', 'gpElement', 'apElement' ), array_keys( $clean ), 'Every element is kept.' );
	foreach ( $clean as $key => $html ) {
		pe_assert( array(), pe_executable( $html ), $key );
		pe_assert( false, (bool) preg_match( '/script|onload|onclick|onGooglePayLoaded|onApplePayButtonClicked/i', $html ), "$key text" );
	}
};

$tests['every other tag and attribute is unchanged'] = function () {
	$fixture = pe_fixture();
	foreach ( Blink_PG_Payment_Elements::sanitize( $fixture ) as $key => $html ) {
		pe_assert( pe_tags( $fixture[ $key ], array( 'onclick' ) ), pe_tags( $html, array( Blink_PG_Payment_Elements::WALLET_ARGS_ATTRIBUTE ) ), $key );
	}
};

$tests['the wallet settings are kept as data'] = function () use ( $google_args, $apple_args ) {
	$clean = Blink_PG_Payment_Elements::sanitize( pe_fixture() );
	pe_assert( $google_args, pe_args( $clean['gpElement'], 'div' ), 'Google Pay.' );
	pe_assert( $apple_args, pe_args( $clean['apElement'], 'apple-pay-button' ), 'Apple Pay.' );
};

$tests['cleaning twice, and the second wp_kses on output, change nothing'] = function () {
	$clean = Blink_PG_Payment_Elements::sanitize( pe_fixture() );
	pe_assert( $clean, Blink_PG_Payment_Elements::sanitize( $clean ), 'Second clean.' );
	foreach ( $clean as $key => $html ) {
		pe_assert( $html, wp_kses( $html, Blink_PG_Payment_Elements::allowed_html() ), $key );
	}
};

$tests['quotes and angle brackets in a business name stay inside the attribute'] = function () {
	$html = pe_clean( 'gpElement', pe_google( "onGooglePayLoaded('TEST','1','G','shop.test','A &quot;B&quot; > C','','GBP','1.00')" ) );
	$args = pe_args( $html, 'div' );
	pe_assert( 'A "B" > C', $args[4], 'Name.' );
	pe_assert( '', $args[5], 'An empty argument is kept.' );
	pe_assert( array(), pe_executable( $html ), 'Nothing executable.' );
};

$tests['escaped quotes are read as JavaScript would read them'] = function () {
	$args = pe_args( pe_clean( 'gpElement', pe_google( "onGooglePayLoaded('TEST','1','G','shop.test','Joe\\'s','','GBP','1.00');" ) ), 'div' );
	pe_assert( "Joe's", $args[4], 'Name.' );
};

$tests['a wallet whose call is anything else is left out and logged'] = function () {
	global $test_logs;
	$calls = array(
		'other function' => "alert('TEST','1','G','shop.test','N','','GBP','1.00')",
		'extra code'     => "onGooglePayLoaded('TEST','1','G','shop.test','N','','GBP','1.00');alert(1)",
		'code before'    => "alert(1);onGooglePayLoaded('TEST','1','G','shop.test','N','','GBP','1.00')",
		'too few'        => "onGooglePayLoaded('TEST','1')",
		'too many'       => "onGooglePayLoaded('TEST','1','G','shop.test','N','','GBP','1.00','x')",
		'not strings'    => 'onGooglePayLoaded(1,2,3,4,5,6,7,8)',
		'empty'          => '',
	);
	foreach ( $calls as $name => $call ) {
		$test_logs = array();
		pe_assert( '', pe_clean( 'gpElement', pe_google( $call ) ), $name );
		pe_assert( 1, count( $test_logs ), "$name is logged." );
	}
	pe_assert( '', pe_clean( 'gpElement', '<div id="container"></div>' ), 'No Google Pay container.' );
	pe_assert( '', pe_clean( 'apElement', '<div id="blinkApplePay"></div>' ), 'No Apple Pay button.' );
};

$tests['Apple Pay is left out when its Blink URL is not http or https'] = function () {
	$button = '<apple-pay-button id="apple-pay-btn" onclick="onApplePayButtonClicked(\'1\', \'1.00\', \'WC-1\', \'GBP\', \'N\', \'7\', \'shop.test\', \'%s\')"></apple-pay-button>';
	pe_assert( '', pe_clean( 'apElement', sprintf( $button, 'javascript:alert(1)' ) ), 'javascript: URL.' );
	pe_assert( 'https://blink.test/', pe_args( pe_clean( 'apElement', sprintf( $button, 'https://blink.test/' ) ), 'apple-pay-button' )[7], 'https URL.' );
};

$tests['hostile markup is removed with its content'] = function () {
	$html = pe_clean( 'ccElement', '<input name="a" onfocus="x()" autofocus><script data-x="a>b">alert(1)</script><SCRIPT>alert(2)</SCRIPT ><img src=x onerror=alert(3)><a href="javascript:alert(4)">t</a><iframe src="//x"></iframe><svg onload=alert(5)><form action="//x"><link rel="stylesheet" href="//x"><div onclick="x()" style="color:red">ok</div>' );
	pe_assert( array(), pe_executable( $html ), 'Nothing executable.' );
	pe_assert( false, strpos( $html, 'alert' ), 'No script text is left on the page.' );
	pe_assert( true, false !== strpos( $html, '<input name="a"' ) && false !== strpos( $html, '>ok</div>' ), 'The form markup stays.' );
};

$tests['unexpected element data is ignored'] = function () {
	pe_assert( array(), Blink_PG_Payment_Elements::sanitize( null ), 'null.' );
	pe_assert( array(), Blink_PG_Payment_Elements::sanitize( '<script></script>' ), 'A string.' );
	pe_assert( array( 'ccElement' => '' ), Blink_PG_Payment_Elements::sanitize( array( 'ccElement' => '', 'ddElement' => array( 'x' ) ) ), 'Mixed values.' );
};

$tests['a new intent is stored and returned with clean elements'] = function () use ( $google_args ) {
	global $test_transients, $test_response;
	$test_transients = array();
	$expiry          = gmdate( 'c', time() + 600 );
	$test_response   = array(
		'code' => 201,
		'body' => json_encode( array( 'id' => 5, 'payment_intent' => 'pi_test', 'expiry_date' => $expiry, 'element' => pe_fixture() ) ),
	);
	$gateway         = new class() {
		public $preauthorize_payments = false;
		public $host_url              = 'https://blink.test/api';
		public $token                 = array();
		public $intent                = array();
		public function blink_get_return_url( $order ) {
			return 'https://shop.test/';
		}
	};
	$utils           = new Blink_PG_Payment_Utils( $gateway );
	$token           = new ReflectionProperty( $utils, 'token' );
	$token->setValue( $utils, array( 'access_token' => 't', 'expired_on' => $expiry ) );

	$intent = $utils->blink_set_intents( array(), null, 12.5 );
	pe_assert( $google_args, pe_args( $intent['element']['gpElement'], 'div' ), 'Wallet settings.' );

	$stored = array_filter( $test_transients, function ( $value ) {
		return isset( $value['element'] );
	} );
	pe_assert( 1, count( $stored ), 'The intent is stored.' );
	foreach ( array( $intent, reset( $stored ) ) as $copy ) {
		foreach ( $copy['element'] as $key => $html ) {
			pe_assert( array(), pe_executable( $html ), $key );
		}
	}
};

$tests['the plugin allows no scripts, handlers or eval'] = function () {
	$root = dirname( __DIR__ );
	foreach ( Blink_PG_Payment_Elements::allowed_html() as $tag => $attributes ) {
		pe_assert( false, 'script' === $tag, 'script is not allowed.' );
		foreach ( array_keys( $attributes ) as $name ) {
			pe_assert( false, 0 === strpos( $name, 'on' ), "$tag $name" );
		}
	}
	foreach ( array_merge( glob( "$root/assets/js/*.js" ), glob( "$root/src/*.js" ), glob( "$root/dist/*.js" ) ) as $file ) {
		pe_assert( 0, preg_match( '/\beval\s*\(|new Function\s*\(/', file_get_contents( $file ) ), basename( $file ) );
	}
};

$failed = 0;
foreach ( $tests as $name => $test ) {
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
