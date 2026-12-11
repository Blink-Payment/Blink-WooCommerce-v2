<?php

define( 'ABSPATH', __DIR__ . '/' );

$test_notices = array();

function __( $text, $domain = null ) {
	return $text;
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_email( $value ) {
	return (string) $value;
}

function is_email( $value ) {
	return false !== filter_var( $value, FILTER_VALIDATE_EMAIL );
}

function absint( $value ) {
	return abs( (int) $value );
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return stripslashes( (string) $value );
}

function wc_add_notice( $message, $type ) {
	global $test_notices;
	$test_notices[] = $message;
}

require_once dirname( __DIR__ ) . '/includes/helper.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-fields-handler.php';

function blink_dd_assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . '.' );
	}
}

/**
 * Run the checkout validation for a direct debit with these bank details.
 *
 * @return string[] Checkout errors.
 */
function blink_dd_validate( $branch_code, $account_number ) {
	global $test_notices;

	$test_notices = array();
	$_POST        = array(
		'payment_by'          => 'direct-debit',
		'given_name'          => 'Test',
		'family_name'         => 'Customer',
		'email'               => 'customer@example.com',
		'account_holder_name' => 'Test Customer',
		'branch_code'         => $branch_code,
		'account_number'      => $account_number,
	);
	$handler      = new Blink_PG_Payment_Fields_Handler( null );
	$handler->blink_validate_fields();

	return $test_notices;
}

$tests = array(
	'valid bank details pass, with or without spaces and hyphens' => function () {
		blink_dd_assert_same( array(), blink_dd_validate( '123456', '12345678' ), 'Digits only.' );
		blink_dd_assert_same( array(), blink_dd_validate( '12-34-56', '1234-5678' ), 'Hyphens.' );
		blink_dd_assert_same( array(), blink_dd_validate( '12 34 56', '1234 5678' ), 'Spaces.' );
	},
	'a sort code with letters is refused, not stripped to digits' => function () {
		$errors = blink_dd_validate( '12a345b6', '12345678' );
		blink_dd_assert_same( 1, count( $errors ), 'One error.' );
		blink_dd_assert_same( true, false !== strpos( $errors[0], 'sort code' ), 'It names the sort code.' );
	},
	'an account number with letters is refused' => function () {
		$errors = blink_dd_validate( '123456', '1234x678' );
		blink_dd_assert_same( 1, count( $errors ), 'One error.' );
		blink_dd_assert_same( true, false !== strpos( $errors[0], 'account number' ), 'It names the account number.' );
		blink_dd_assert_same( true, false !== strpos( $errors[0], '6 to 8 digits' ), 'It gives the allowed length.' );
	},
	'6, 7 and 8 digit account numbers pass, including leading zeros' => function () {
		foreach ( array( '012345', '0123456', '01234567', '123456', '1234567', '12345678', '01-23-45', '0123 4567' ) as $account_number ) {
			blink_dd_assert_same( array(), blink_dd_validate( '123456', $account_number ), "Account number {$account_number}." );
		}
	},
	'the wrong number of digits is refused' => function () {
		blink_dd_assert_same( 1, count( blink_dd_validate( '12345', '12345678' ) ), '5-digit sort code.' );
		blink_dd_assert_same( 1, count( blink_dd_validate( '1234567', '12345678' ) ), '7-digit sort code.' );
		blink_dd_assert_same( 1, count( blink_dd_validate( '123456', '12345' ) ), '5-digit account number.' );
		blink_dd_assert_same( 1, count( blink_dd_validate( '123456', '01234' ) ), '5-digit account number with a leading zero.' );
		blink_dd_assert_same( 1, count( blink_dd_validate( '123456', '123456789' ) ), '9-digit account number.' );
		blink_dd_assert_same( 1, count( blink_dd_validate( '123456', '1234567890' ) ), '10-digit account number.' );
	},
	'a missing sort code gets only the required message' => function () {
		$errors = blink_dd_validate( '', '12345678' );
		blink_dd_assert_same( array( 'Branch code is required for Direct Debit Payment with Blink' ), $errors, 'No second, format error.' );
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
