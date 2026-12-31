<?php
/**
 * The classic checkout script must load on every checkout page. The page's saved content can hold
 * the Checkout block while a page builder shows the classic form in its place.
 */

define( 'ABSPATH', __DIR__ . '/' );

$tests_completed = false;
register_shutdown_function(
	function () use ( &$tests_completed ) {
		if ( ! $tests_completed ) {
			fwrite( STDERR, "FAIL: checkout script tests did not complete (unexpected exit or fatal error).\n" );
			exit( 1 );
		}
	}
);

$cs_has_block   = false;
$cs_is_checkout = true;
$cs_registered  = array();
$cs_enqueued    = array();
$cs_names       = array();

class WC_Payment_Gateway {
	public function get_option( $key ) {
		return '';
	}
}

class WC_Blocks_Utils {
	public static function has_block_in_page( $page_id, $block ) {
		global $cs_has_block;
		return 10 === $page_id && 'woocommerce/checkout' === $block && $cs_has_block;
	}
}

function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/\\' ) . '/'; }
function plugins_url( $path, $file ) { return 'http://example.test/' . ltrim( $path, './' ); }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function do_action( $hook ) {}
function do_action_deprecated( $hook, $args, $version, $replacement = '' ) {}
function is_wc_endpoint_url( $endpoint ) { return false; }
function is_cart() { return false; }
function is_checkout() { global $cs_is_checkout; return $cs_is_checkout; }
function is_ssl() { return true; }
function get_queried_object_id() { return 10; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function admin_url( $path ) { return 'http://example.test/wp-admin/' . $path; }
function apply_filters( $hook, $value ) { return $value; }
function apply_filters_deprecated( $hook, $args, $version, $replacement = '' ) { return $args[0]; }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function wp_register_style( $handle, $src, $deps = array(), $ver = false ) {}
function wp_enqueue_style( $handle ) {}
function wp_add_inline_style( $handle, $css ) {}
function wp_register_script( $handle, $src, $deps = array(), $ver = false, $footer = false ) { global $cs_registered; $cs_registered[ $handle ] = $deps; }
function wp_enqueue_script( $handle ) { global $cs_enqueued; $cs_enqueued[] = $handle; }
function wp_localize_script( $handle, $name, $data ) { global $cs_names; $cs_names[ $handle ] = $name; }

require_once dirname( __DIR__ ) . '/includes/helper.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-gateway.php';

function cs_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function cs_run( $has_block, $is_checkout = true ) {
	global $cs_has_block, $cs_is_checkout, $cs_registered, $cs_enqueued, $cs_names;
	$cs_has_block   = $has_block;
	$cs_is_checkout = $is_checkout;
	$cs_registered  = array();
	$cs_enqueued    = array();
	$cs_names       = array();

	$reflection = new ReflectionClass( 'Blink_PG_Payment_Gateway' );
	$gateway    = $reflection->newInstanceWithoutConstructor();
	foreach ( array( 'enabled' => 'yes', 'api_key' => 'key', 'secret_key' => 'secret', 'testmode' => true, 'version' => '1.0' ) as $property => $value ) {
		$gateway->$property = $value;
	}
	$gateway->blink_payment_scripts();
}

function cs_assert_classic_script_loaded() {
	global $cs_registered, $cs_enqueued, $cs_names;
	$handle = 'woocommerce_blink_payment_checkout';
	cs_assert( in_array( $handle, $cs_enqueued, true ), 'checkout.js is enqueued' );
	cs_assert( in_array( 'woocommerce_blink_wallet_submit', $cs_registered[ $handle ], true ), 'It brings wallet-submit.js' );
	cs_assert( in_array( 'woocommerce_blink_card_form_fields', $cs_registered[ $handle ], true ), 'It brings card-form-fields.js' );
	cs_assert( 'blink_pg_params' === $cs_names[ $handle ], 'It gets blink_pg_params' );
}

$tests = array(
	'a classic checkout page loads checkout.js' => function () {
		cs_run( false );
		cs_assert_classic_script_loaded();
	},
	'a page saved with the Checkout block also loads checkout.js' => function () {
		cs_run( true );
		cs_assert_classic_script_loaded();
	},
	'a page that is not a checkout loads no Blink scripts' => function () {
		global $cs_enqueued;
		cs_run( false, false );
		cs_assert( array() === $cs_enqueued, 'Nothing is enqueued' );
	},
);

$failed = 0;
foreach ( $tests as $name => $test ) {
	try {
		$test();
		echo "PASS: {$name}\n";
	} catch ( Throwable $e ) {
		++$failed;
		echo "FAIL: {$name}: {$e->getMessage()}\n";
	}
}
$tests_completed = true;
exit( $failed ? 1 : 0 );
