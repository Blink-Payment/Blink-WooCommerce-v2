<?php

define( 'ABSPATH', __DIR__ . '/' );

$tests_completed = false;
register_shutdown_function( function () use ( &$tests_completed ) {
	if ( ! $tests_completed ) {
		fwrite( STDERR, "FAIL: option migration tests did not complete (unexpected exit or fatal error).\n" );
		exit( 1 );
	}
} );

$om_options     = array();
$om_fail_update = false;
$om_updates     = 0;

function get_option( $name, $default = false ) {
	global $om_options;
	return array_key_exists( $name, $om_options ) ? $om_options[ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	global $om_options, $om_fail_update, $om_updates;
	++$om_updates;
	if ( $om_fail_update ) {
		return false;
	}
	$om_options[ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	global $om_options;
	unset( $om_options[ $name ] );
	return true;
}
function sanitize_text_field( $value ) { return trim( strip_tags( preg_replace( '@<script[^>]*?>.*?</script>@si', '', (string) $value ) ) ); }

require_once dirname( __DIR__ ) . '/includes/helper.php';

function om_assert( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Expected: ' . var_export( $expected, true ) . ' Actual: ' . var_export( $actual, true ) );
	}
}

$tests = array();

$tests['a 1.4.1 admin token and Apple Pay verification are copied to the new names'] = function () {
	global $om_options;
	$token      = array( 'access_token' => 'tok', 'payment_types' => array( 'credit-card' ) );
	$om_options = array(
		'blink_admin_token'       => $token,
		'blink_apple_domain_auth' => 1,
	);
	blink_pg_migrate_options();
	om_assert(
		array(
			'blink_admin_token'          => array( 'payment_types' => array( 'credit-card' ) ),
			'blink_apple_domain_auth'    => 1,
			'blink_pg_admin_token'       => array( 'payment_types' => array( 'credit-card' ) ),
			'blink_pg_apple_domain_auth' => 1,
		),
		$om_options,
		'Values are under the new names and the old keys are kept for a rollback to 1.4.1, without the access token.'
	);
};

$tests['a value already saved under the new name is kept'] = function () {
	global $om_options;
	$om_options = array(
		'blink_admin_token'    => array( 'payment_types' => array( 'credit-card' ) ),
		'blink_pg_admin_token' => array( 'payment_types' => array( 'open-banking' ) ),
	);
	blink_pg_migrate_options();
	om_assert(
		array(
			'blink_admin_token'    => array( 'payment_types' => array( 'credit-card' ) ),
			'blink_pg_admin_token' => array( 'payment_types' => array( 'open-banking' ) ),
		),
		$om_options,
		'The newer value wins and the old key is kept.'
	);
};

$tests['a failed copy leaves the old value in place'] = function () {
	global $om_options, $om_fail_update;
	$token          = array( 'access_token' => 'tok', 'payment_types' => array( 'credit-card' ) );
	$om_options     = array( 'blink_admin_token' => $token );
	$om_fail_update = true;
	try {
		blink_pg_migrate_options();
	} finally {
		$om_fail_update = false;
	}
	om_assert( array( 'blink_admin_token' => $token ), $om_options, 'The old value survives a failed update_option.' );
};

$tests['saved token responses are reduced to clean payment types without saving the settings'] = function () {
	global $om_options, $om_updates;
	$script  = '<script>alert(1)</script>';
	$saved   = array(
		'access_token'  => 'tok',
		'expired_on'    => '2026-12-31T10:00:00Z',
		'account_name'  => 'Shop' . $script,
		'payment_types' => array( 'credit-card', 'direct-debit' . $script, $script, array( 'x' ) ),
	);
	$reduced = array( 'payment_types' => array( 'credit-card', 'direct-debit' ) );

	// Updated from 1.4.2 to 1.4.4, with and without the 1.4.1 option.
	$om_options = array( 'blink_pg_admin_token' => $saved, 'blink_pg_apple_domain_auth' => 1 );
	blink_pg_migrate_options();
	om_assert( array( 'blink_pg_admin_token' => $reduced, 'blink_pg_apple_domain_auth' => 1 ), $om_options, 'New name only.' );

	$om_options = array( 'blink_admin_token' => $saved, 'blink_pg_admin_token' => $saved );
	blink_pg_migrate_options();
	om_assert( array( 'blink_admin_token' => $reduced, 'blink_pg_admin_token' => $reduced ), $om_options, 'Both names.' );

	$om_updates = 0;
	blink_pg_migrate_options();
	om_assert( 0, $om_updates, 'Nothing is written on later requests.' );

	// Saved while the API keys were wrong, or damaged.
	foreach ( array( array(), array( 'access_token' => 'tok' ), array( 'payment_types' => 'credit-card' ), '', $script ) as $value ) {
		$om_options = array( 'blink_pg_admin_token' => $value );
		blink_pg_migrate_options();
		om_assert( array( 'blink_pg_admin_token' => array() ), $om_options, 'No payment types: ' . json_encode( $value ) );
	}
};

$tests['nothing changes for a new install or once migrated'] = function () {
	global $om_options;
	$om_options = array( 'blink_pg_apple_domain_auth' => 1 );
	blink_pg_migrate_options();
	om_assert( array( 'blink_pg_apple_domain_auth' => 1 ), $om_options, 'Options are untouched.' );
};

$failures = 0;
foreach ( $tests as $name => $test ) {
	try {
		$test();
		echo "PASS: {$name}\n";
	} catch ( Throwable $e ) {
		$failures++;
		echo "FAIL: {$name} - " . $e->getMessage() . "\n";
	}
}

$tests_completed = true;
echo count( $tests ) . " tests, {$failures} failures\n";
exit( $failures ? 1 : 0 );
