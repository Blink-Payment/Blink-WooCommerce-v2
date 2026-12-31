<?php
/**
 * The 3DS form from Blink is reduced to a URL and sanitised hidden fields before
 * it is stored, and the challenge page is built from those alone.
 *
 * Runs against WordPress's own HTML parser and escaping functions. Set WP_CORE_DIR
 * if the plugin is not inside a WordPress install.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );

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
function esc_html_e( $text, $domain = null ) {
	echo esc_html( $text );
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
function _canonical_charset( $charset ) {
	return $charset;
}
function wp_allowed_protocols() {
	return array( 'http', 'https' );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function _doing_it_wrong( $name, $message, $version ) {
	throw new RuntimeException( "$name: $message" );
}
function language_attributes() {
}
function bloginfo( $key ) {
	echo 'UTF-8';
}
function wp_print_styles( $handle ) {
}
function wp_print_inline_script_tag( $script ) {
	echo '<script>' . $script . '</script>';
}
function wc_get_checkout_url() {
	return 'https://shop.test/checkout/';
}
function set_transient( $key, $value, $ttl ) {
	global $test_transients;
	$test_transients[ $key ] = $value;
	return true;
}
function wp_generate_uuid4() {
	return 'test-uuid';
}
function home_url( $path = '' ) {
	return 'https://shop.test' . $path;
}
function add_query_arg( $args, $url ) {
	return $url . '?' . http_build_query( $args );
}
function wp_remote_post( $url, $args ) {
	global $test_response;
	return $test_response;
}
function is_wp_error( $response ) {
	return false;
}
function wp_remote_retrieve_body( $response ) {
	return json_encode( $response['body'] );
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function WC() {
	return (object) array( 'cart' => null );
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function wc_get_order( $id ) {
	return new Blink_3DS_Test_Order();
}

class Blink_PG_Logger {
	public static function log( $message, $context = null ) {
		global $test_logs;
		$test_logs[] = $message . ' ' . json_encode( $context );
	}
	public static function http_response_context( $response ) {
		return array();
	}
}

foreach ( array( 'compat-utf8.php', 'utf8.php', 'class-wp-token-map.php', 'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-doctype-info.php', 'html-api/class-wp-html-tag-processor.php', 'formatting.php', 'kses.php' ) as $file ) {
	if ( is_file( $core . '/' . $file ) ) {
		require_once $core . '/' . $file;
	}
}
require_once dirname( __DIR__ ) . '/includes/helper.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-3d-secure.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-utils.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-handler.php';

$tests    = 0;
$failures = 0;
function check( $name, $expected, $actual ) {
	global $tests, $failures;
	++$tests;
	if ( $expected === $actual ) {
		echo "PASS: $name\n";
		return;
	}
	++$failures;
	echo "FAIL: $name\n  expected " . var_export( $expected, true ) . "\n  actual   " . var_export( $actual, true ) . "\n";
}

/** Hidden inputs, escaped the way Blink's API escapes them. */
function inputs( $fields ) {
	$html = '';
	foreach ( $fields as $name => $value ) {
		$html .= '<input type="hidden" name="' . htmlspecialchars( $name, ENT_QUOTES ) . '" value="' . htmlspecialchars( $value, ENT_QUOTES ) . '">';
	}
	return $html;
}

/** Blink's redirect layout: populateLegacyACSForm(). */
function redirect_form( $fields, $action = 'https://acs.test/challenge?a=1&b=2', $id = 'form3ds22' ) {
	return '<form id="' . $id . '" method="post" action="' . htmlspecialchars( $action, ENT_QUOTES ) . '">' . inputs( $fields )
		. '<input id="btnSubmit" type="submit" class="button expanded btn btn-primary" value="Please Wait..."></form>';
}

/** Blink's iframe layout: components/three-ds/acs-iframe.blade.php. */
function iframe_form( $fields, $action = 'https://acs.test/challenge', $id = 'form3ds22' ) {
	return '<link rel="stylesheet" href="https://blink.test/assets/css/acs-iframe.css"><div class="acs-page"><div class="acs-challenge" data-acs-version="2.2">
		<iframe name="acs-challenge-frame-method" style="display:none;" title="3-D Secure device fingerprint"></iframe>
		<form id="' . $id . '-method" method="post" action="https://acs.test/method" target="acs-challenge-frame-method"><input type="hidden" name="threeDSMethodData" value="WRONGFORM"></form>
		<form id="' . $id . '" method="post" action="' . $action . '" target="_top">' . inputs( $fields ) . '</form>
		<script nonce="n">(() => { const f = "<form id=\'form3ds22\' action=\'https://evil.test\'><input type=\'hidden\' name=\'x\' value=\'y\'>"; form?.submit(); })();</script></div></div>';
}

$fields = array(
	'creq'               => 'eyJ0aHJlZURTU2VydmVyVHJhbnNJRCI6IjEifQ-_==',
	'threeDSSessionData' => 'MTIz+/4=',
	'TermUrl'            => 'https://blink.test/pay/return?next=https%3A%2F%2Fshop.test%2F%3Fa%3D1&acs=1',
	'nested[a]'          => '1',
	'nested[b][c]'       => '',
);
$parse  = array( 'Blink_PG_3D_Secure', 'parse_acs_form' );

check(
	'redirect layout: URL and hidden fields are read unchanged',
	array(
		'action' => 'https://acs.test/challenge?a=1&b=2',
		'fields' => $fields,
	),
	$parse( redirect_form( $fields ) )
);
check(
	'iframe layout: only the challenge form is read',
	array(
		'action' => 'https://acs.test/challenge',
		'fields' => $fields,
	),
	$parse( iframe_form( $fields ) )
);
$pareq = array(
	'MD'      => 'abc123',
	'PaReq'   => "eJxVUtt\r\nuwjAM/ZWK==",
	'TermUrl' => 'https://blink.test/page?acs=1',
);
// HTML parsers, WordPress 7.2's included, read CRLF as LF, and browsers submit either as CRLF.
$parsed          = $parse( redirect_form( $pareq, 'https://acs.test/pa', 'form3ds' ) )['fields'];
$parsed['PaReq'] = preg_replace( '/\r?\n/', "\r\n", $parsed['PaReq'] );
check( '3DS 1 form (form3ds) with line breaks in PaReq', $pareq, $parsed );
check( 'form3ds22 wins when both forms are present', 'https://acs.test/two', $parse( redirect_form( array( 'PaReq' => 'x' ), 'https://acs.test/one', 'form3ds' ) . redirect_form( array( 'creq' => 'x' ), 'https://acs.test/two' ) )['action'] );
check( 'a URL that only needs percent-encoding is accepted', 'https://blink.test/r?x%5B0%5D=1', $parse( redirect_form( array( 'TermUrl' => 'https://blink.test/r?x[0]=1' ) ) )['fields']['TermUrl'] );

foreach (
	array(
		'missing value'               => null,
		'array instead of HTML'       => array( 'x' ),
		'empty string'                => '',
		'no form'                     => '<p>Error</p>',
		'other form ID'               => redirect_form( $fields, 'https://acs.test/', 'login' ),
		'no hidden fields'            => redirect_form( array() ),
		'http bank URL'               => redirect_form( $fields, 'http://acs.test/' ),
		'javascript bank URL'         => redirect_form( $fields, 'javascript:alert(1)' ),
		'relative bank URL'           => redirect_form( $fields, '/challenge' ),
		'empty bank URL'              => redirect_form( $fields, '' ),
		'markup in a field value'     => redirect_form( array( 'creq' => 'abc<script>alert(1)</script>' ) ),
		'markup in a URL field'       => redirect_form( array( 'TermUrl' => 'https://blink.test/"><script>alert(1)</script>' ) ),
		'invalid UTF-8 in a value'    => '<form id="form3ds22" action="https://acs.test/"><input type="hidden" name="creq" value="' . "ab\xff" . '"></form>',
		'unexpected field name'       => redirect_form( array( 'creq" onfocus="x' => '1' ) ),
		'form only inside a script'   => '<script>var a = "' . redirect_form( $fields ) . '";</script>',
		'fields outside the form'     => '<form id="form3ds22" action="https://acs.test/"></form>' . inputs( $fields ),
	) as $name => $html
) {
	check( "refused: $name", null, $parse( $html ) );
}

/** Render the challenge page and return its HTML. */
function render( $form ) {
	$args = array( 'form' => $form );
	ob_start();
	include dirname( __DIR__ ) . '/templates/blink-3ds-challenge.php';
	return ob_get_clean();
}

$page   = render( $parse( iframe_form( $fields ) ) );
$tags   = new WP_HTML_Tag_Processor( $page );
$posted = array();
$counts = array();
while ( $tags->next_tag() ) {
	$counts[ $tags->get_tag() ] = ( $counts[ $tags->get_tag() ] ?? 0 ) + 1;
	if ( 'INPUT' === $tags->get_tag() ) {
		$posted[ $tags->get_attribute( 'name' ) ] = $tags->get_attribute( 'value' );
	}
}
check( 'page: the bank receives exactly the values Blink sent', $fields, $posted );
check( 'page: one form, and only the plugin\'s own script', array( 1, 1, false ), array( $counts['FORM'], $counts['SCRIPT'], isset( $counts['IFRAME'] ) ) );
foreach ( array( 'expired form' => false, 'HTML stored by an older version' => redirect_form( $fields ) ) as $name => $form ) {
	$page = render( $form );
	check( "page: $name shows the error", array( true, false ), array( false !== strpos( $page, '3D Secure token not found' ), false !== strpos( $page, '<form' ) ) );
}

class Blink_3DS_Test_Order {
	public function get_id() {
		return 55;
	}
	public function get_total() {
		return '10.00';
	}
	public function __call( $name, $args ) {
		return '';
	}
}

/** Take a card payment that Blink answers with $body. */
function pay( $body ) {
	global $test_response, $test_transients;
	$test_transients = array();
	$test_response   = array(
		'code' => 200,
		'body' => $body,
	);
	$handler         = new Blink_PG_Payment_Handler(
		(object) array(
			'host_url'              => 'https://blink.test',
			'preauthorize_payments' => false,
		)
	);
	foreach ( array( 'token' => array( 'access_token' => 't' ), 'intent' => array( 'payment_intent' => 'pi' ) ) as $property => $value ) {
		$reflection = new ReflectionProperty( $handler, $property );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}
		$reflection->setValue( $handler, $value );
	}
	return $handler->blink_process_credit_card( new Blink_3DS_Test_Order(), array( 'paymentToken' => 'tok' ) );
}

$result = pay( array( 'acsform' => iframe_form( $fields ) ) );
check( 'payment: only the URL and fields are stored', $parse( iframe_form( $fields ) ), $test_transients['blink_pg_3d_process_55'] ?? null );
check( 'payment: the shopper goes to the challenge page', array( true, 'https://shop.test/blink-3ds-challenge/?blink_3d_process=55&blink_3d_nonce=test-uuid' ), array( $result['success'], $result['redirect_url'] ) );

$result = pay( array( 'acsform' => '<p>Unavailable</p>' ) );
check( 'payment: an unusable form fails with a message and stores nothing', array( false, false, true, array() ), array( $result['success'], $result['redirect_url'], '' !== (string) $result['error'], $test_transients ) );

$result = pay( array( 'url' => 'https://shop.test/thanks' ) );
check( 'payment: a card without 3DS still succeeds', array( true, 'https://shop.test/thanks', array() ), array( $result['success'], $result['redirect_url'], $test_transients ) );
check( 'payment: field values are never logged', false, strpos( implode( "\n", $test_logs ), $fields['creq'] ) );

echo "$tests tests, $failures failures\n";
exit( $failures ? 1 : 0 );
