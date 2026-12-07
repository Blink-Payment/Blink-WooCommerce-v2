<?php

define( 'ABSPATH', __DIR__ . '/' );

$test_orders = array();

class WC_Payment_Gateway {
}

class Blink_Title_Test_Order {
	private $status;

	public function __construct( $status ) {
		$this->status = $status;
	}

	public function has_status( $status ) {
		return $status === $this->status;
	}
}

function __( $text, $domain = null ) {
	return $text;
}

function absint( $value ) {
	return abs( (int) $value );
}

function wc_get_order( $order_id ) {
	global $test_orders;
	return isset( $test_orders[ $order_id ] ) ? $test_orders[ $order_id ] : false;
}

require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-gateway.php';

function blink_title_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function blink_title_for( $query_vars ) {
	global $wp;
	$wp         = (object) array( 'query_vars' => $query_vars );
	$reflection = new ReflectionClass( 'Blink_PG_Payment_Gateway' );
	$gateway    = $reflection->newInstanceWithoutConstructor();
	return $gateway->blink_change_title( 'Order received' );
}

$test_orders[10] = new Blink_Title_Test_Order( 'failed' );
$test_orders[11] = new Blink_Title_Test_Order( 'processing' );

$tests = array(
	'an order that does not exist keeps the default title' => function () {
		blink_title_assert( 'Order received' === blink_title_for( array( 'order-received' => '999' ) ), 'Default title for a missing order' );
	},
	'a failed order reads Order Failed' => function () {
		blink_title_assert( 'Order Failed' === blink_title_for( array( 'order-received' => '10' ) ), 'Failed order title' );
	},
	'a paid order keeps the default title' => function () {
		blink_title_assert( 'Order received' === blink_title_for( array( 'order-received' => '11' ) ), 'Paid order title' );
	},
	'a non-numeric or missing order ID keeps the default title' => function () {
		blink_title_assert( 'Order received' === blink_title_for( array( 'order-received' => 'abc' ) ), 'Non-numeric ID' );
		blink_title_assert( 'Order received' === blink_title_for( array() ), 'Missing query var' );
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
