<?php

define( 'ABSPATH', __DIR__ . '/' );

$tests_completed = false;
register_shutdown_function( function () use ( &$tests_completed ) {
	if ( ! $tests_completed ) {
		fwrite( STDERR, "FAIL: logger tests did not complete (unexpected exit or fatal error).\n" );
		exit( 1 );
	}
} );

$lg_options = array();
$lg_lines   = array();
$lg_uploads = '';
$lg_cleared = array();

define( 'WC_LOG_DIR', sys_get_temp_dir() . '/blink-logger-test-wc-logs-' . getmypid() . '/' );

function get_option( $name, $default = false ) {
	global $lg_options;
	return array_key_exists( $name, $lg_options ) ? $lg_options[ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	global $lg_options;
	$lg_options[ $name ] = $value;
	return true;
}
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $value ) ) ); }
function wp_check_invalid_utf8( $value ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) ? $response['response']['code'] : ''; }
function wp_remote_retrieve_body( $response ) { return is_array( $response ) ? $response['body'] : ''; }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function admin_url( $path = '' ) { return 'https://shop.example.com/wp-admin/' . $path; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function wp_upload_dir( $time = null, $create = true ) {
	global $lg_uploads;
	return array( 'basedir' => $lg_uploads );
}
$lg_undeletable = array();
function wp_delete_file( $file ) {
	global $lg_undeletable;
	if ( ! in_array( basename( $file ), $lg_undeletable, true ) ) {
		unlink( $file );
	}
}
function delete_option( $name ) {
	global $lg_options;
	unset( $lg_options[ $name ] );
	return true;
}
$lg_can_manage = true;
function current_user_can( $capability ) {
	global $lg_can_manage;
	return 'manage_woocommerce' === $capability && $lg_can_manage;
}
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_html_e( $text, $domain = '' ) { echo esc_html( $text ); }

/**
 * WooCommerce's woocommerce_log table, as rows of array( 'source' => ... ), with
 * a 'timestamp' where the test needs one (LG_OLD otherwise).
 */
const LG_OLD = '2026-12-01 10:00:00';
class LG_Wpdb {
	public $prefix      = 'wp_';
	public $rows        = array();
	public $table       = true;
	public $delete_fails = false;
	public $show_tables_fails = false;
	public $count_fails = false;
	public $last_error  = '';
	public $queries     = array();
	public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
	public function prepare( $query, ...$args ) {
		// Table names are passed as %i.
		if ( false !== strpos( $query, '%i' ) ) {
			$query = preg_replace( '/%i/', array_shift( $args ), $query, 1 );
		}
		return array( $query, $args );
	}
	private function matches( $row, $args ) {
		return $row['source'] === $args[0] && ( $row['timestamp'] ?? LG_OLD ) <= $args[1];
	}
	public function get_var( $prepared ) {
		list( $query, $args ) = $prepared;
		$this->last_error     = '';
		if ( 0 === strpos( $query, 'SHOW TABLES LIKE' ) ) {
			if ( $this->show_tables_fails ) {
				$this->last_error = 'MySQL server has gone away';
				return null;
			}
			return $this->table ? 'wp_woocommerce_log' : null;
		}
		if ( 'SELECT COUNT(*) FROM wp_woocommerce_log WHERE source = %s AND timestamp <= %s' === $query ) {
			if ( $this->count_fails ) {
				$this->last_error = 'MySQL server has gone away';
				return null;
			}
			return (string) count( array_filter( $this->rows, function ( $row ) use ( $args ) { return $this->matches( $row, $args ); } ) );
		}
		throw new RuntimeException( 'Unexpected query: ' . $query );
	}
	public function query( $prepared ) {
		list( $query, $args ) = $prepared;
		$this->queries[] = $prepared;
		if ( 'DELETE FROM wp_woocommerce_log WHERE source = %s AND timestamp <= %s' !== $query ) {
			throw new RuntimeException( 'Unexpected query: ' . $query );
		}
		if ( $this->delete_fails ) {
			return false;
		}
		$before     = count( $this->rows );
		$this->rows = array_values( array_filter( $this->rows, function ( $row ) use ( $args ) { return ! $this->matches( $row, $args ); } ) );
		return $before - count( $this->rows );
	}
}
$wpdb = new LG_Wpdb();

class WP_Error {
	private $message;
	public function __construct( $message ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}

$lg_clear_empties = false;
class LG_Logger {
	public function info( $message, $context ) {
		global $lg_lines;
		$lg_lines[] = array( 'message' => $message, 'context' => $context );
	}
	public function clear( $source = '', $quiet = false ) {
		global $lg_cleared, $lg_clear_empties, $lg_lines, $wpdb;
		$lg_cleared[] = array( $source, $quiet );
		if ( $lg_clear_empties ) {
			// Like WooCommerce's handlers: everything for the source goes, whatever its date.
			$lg_lines = array();
			foreach ( is_dir( WC_LOG_DIR ) ? scandir( WC_LOG_DIR ) : array() as $name ) {
				if ( preg_match( '/^' . $source . '(\.\d+)?-\d{4}/', $name ) ) {
					wp_delete_file( WC_LOG_DIR . $name );
				}
			}
			$wpdb->rows = array_values( array_filter( $wpdb->rows, function ( $row ) use ( $source ) { return $row['source'] !== $source; } ) );
		}
		return true;
	}
}
function wc_get_logger() { return new LG_Logger(); }

$lg_rmdir_works = true;
class WP_Filesystem_Direct {
	public function __construct( $arg ) {}
	public function rmdir( $dir ) {
		global $lg_rmdir_works;
		return $lg_rmdir_works ? rmdir( $dir ) : false;
	}
}

require_once dirname( __DIR__ ) . '/includes/class-blink-pg-logger.php';

function lg_assert( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Expected: ' . var_export( $expected, true ) . ' Actual: ' . var_export( $actual, true ) );
	}
}

function lg_assert_absent( $needle, $haystack, $message ) {
	if ( false !== strpos( $haystack, $needle ) ) {
		throw new RuntimeException( $message . ' Found: ' . $needle . ' in ' . $haystack );
	}
}

function lg_reset() {
	global $lg_options, $lg_lines, $lg_rmdir_works, $lg_cleared, $lg_undeletable, $lg_can_manage, $lg_clear_empties, $lg_uploads, $wpdb;
	$lg_clear_empties = false;
	$lg_uploads     = '';
	$lg_cleared     = array();
	$lg_undeletable = array();
	$lg_can_manage  = true;
	$wpdb           = new LG_Wpdb();
	$lg_options     = array( 'woocommerce_blink_settings' => array( 'debug_mode' => 'yes' ) );
	$lg_rmdir_works = true;
	$lg_lines   = array();
	$_REQUEST   = array();
	$reset      = function () { self::$order_id = ''; };
	$reset->bindTo( null, 'Blink_PG_Logger' )();
}

function lg_last_line() {
	global $lg_lines;
	return end( $lg_lines );
}

$tests = array();

$tests['lines go to the WooCommerce logger under the plugin source'] = function () {
	Blink_PG_Logger::log( 'hello' );
	lg_assert( array( 'source' => 'blink-payment-gateway' ), lg_last_line()['context'], 'Lines use the plugin log source.' );
};

$tests['nothing is logged when debug mode and WordPress debugging are off'] = function () {
	global $lg_options, $lg_lines;
	if ( Blink_PG_Logger::is_wp_debug_enabled() ) {
		return; // WP_DEBUG cannot be undefined once set.
	}
	$lg_options['woocommerce_blink_settings'] = array( 'debug_mode' => 'no' );
	Blink_PG_Logger::log( 'hello' );
	lg_assert( array(), $lg_lines, 'No line is written.' );
};

$tests['lines are tagged with the order ID, never the customer email'] = function () {
	Blink_PG_Logger::log( 'paying', array( 'order_id' => 42, 'billing_email' => 'someone@example.com', 'customer_email' => 'someone@example.com' ) );
	$line = lg_last_line()['message'];
	lg_assert( 0, strpos( $line, '42 ' ), 'The line starts with the order ID.' );
	lg_assert_absent( 'someone@example.com', $line, 'The email is not logged.' );
};

$tests['the order ID is read from the request, but nothing else from it is logged'] = function () {
	$_REQUEST = array( 'reference' => 'WC-77', 'billing_email' => 'someone@example.com' );
	Blink_PG_Logger::log( 'return' );
	$line = lg_last_line()['message'];
	lg_assert( 0, strpos( $line, '77 ' ), 'The request reference tags the line.' );
	lg_assert_absent( 'someone@example.com', $line, 'Request values are not logged.' );
};

$tests['customer and secret keys are removed from context at any depth'] = function () {
	Blink_PG_Logger::log( 'ctx', array(
		'status'   => 'Captured',
		'secret_key' => 'sk',
		'access_token' => 'tok',
		'payer_info' => array( 'customer_id' => 5 ),
		'nested'   => array(
			'customer_name'     => 'Test Person',
			'billing_address_1' => '1 Test Street',
			'billing_phone'     => '01234567890',
			'postcode'          => 'AB1 2CD',
			'card_number'       => '4242',
			'transaction_id'    => 'BL-1',
		),
	) );
	$line = lg_last_line()['message'];
	foreach ( array( 'sk', 'tok', 'payer_info', 'Test Person', '1 Test Street', '01234567890', 'AB1 2CD', '4242' ) as $value ) {
		lg_assert_absent( $value, $line, 'Redacted value must not appear.' );
	}
	lg_assert( true, false !== strpos( $line, '"transaction_id":"BL-1"' ) && false !== strpos( $line, '"status":"Captured"' ), 'Other keys stay.' );
};

$tests['HTML is removed from logged values, and URLs keep their percent codes'] = function () {
	Blink_PG_Logger::log( 'error', array( 'error' => array( 'message' => 'Bad key<script>alert(1)</script>' ), 'url' => 'https://shop.test/?a=1%2C2' ) );
	$line = str_replace( '\\/', '/', lg_last_line()['message'] );
	lg_assert_absent( 'alert', $line, 'Script is not logged.' );
	lg_assert( true, false !== strpos( $line, '"message":"Bad key"' ) && false !== strpos( $line, 'https://shop.test/?a=1%2C2' ), 'The rest stays.' );
};

$tests['Direct Debit bank details are removed from context'] = function () {
	Blink_PG_Logger::log( 'blink_process_direct_debit() POST directdebits', array(
		'payment_intent'      => 'pi_1',
		'account_holder_name' => 'Test Person',
		'branch_code'         => '012345',
		'account_number'      => '87654321',
	) );
	$line = lg_last_line()['message'];
	foreach ( array( 'branch_code', '012345', 'Test Person', '87654321' ) as $value ) {
		lg_assert_absent( $value, $line, 'Bank details must not appear.' );
	}
	lg_assert( true, false !== strpos( $line, '"payment_intent":"pi_1"' ), 'Other keys stay.' );
};

$tests['API responses keep only the diagnostic fields'] = function () {
	$response = array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( array(
			'success' => true,
			'data'    => array(
				'transaction_id'   => 'BL-9',
				'status'           => 'Captured',
				'amount'           => 18,
				'customer_name'    => 'Test Person',
				'customer_email'   => 'someone@example.com',
				'customer_address' => '1 Test Street',
				'notes'            => 'Leave with neighbour at 1 Test Street',
				'element'          => array( 'ccElement' => '<form>' ),
			),
		) ),
	);
	lg_assert(
		array( 'code' => 200, 'body' => array( 'success' => true, 'data' => array( 'transaction_id' => 'BL-9', 'status' => 'Captured', 'amount' => 18 ) ) ),
		Blink_PG_Logger::http_response_context( $response ),
		'Only RESPONSE_KEYS survive.'
	);
};

$tests['error details keep only the diagnostic fields'] = function () {
	global $lg_lines;
	$logged = function ( $error ) {
		global $lg_lines;
		$lg_lines = array();
		Blink_PG_Logger::log( 'failed', array( 'error' => $error ) );
		$json = strstr( $lg_lines[0]['message'], '{"error"' );
		return json_decode( $json, true )['error'];
	};
	$body = array(
		'success'      => false,
		'error'        => array( 'message' => 'Bad key', 'code' => 'E1', 'trace' => 'x' ),
		'message'      => 'Refused',
		'errors'       => array(
			'amount'    => array( 'The amount is too low.' ),
			'<b>x</b>'  => array( 'dropped' ),
			'currency'  => array( 'message' => 'Not supported', 'trace' => 'x' ),
		),
		'account_info' => 'x',
		'debug'        => array( 'sql' => 'x' ),
	);
	$kept = array(
		'success' => false,
		'error'   => array( 'message' => 'Bad key', 'code' => 'E1' ),
		'message' => 'Refused',
		'errors'  => array(
			'amount'   => array( 'The amount is too low.' ),
			'currency' => array( 'message' => 'Not supported' ),
		),
	);
	lg_assert( $kept, $logged( $body ), 'A whole error response.' );
	lg_assert( 'Bad key', $logged( 'Bad key' ), 'Plain text.' );
	lg_assert( array( 'One', 'Two' ), $logged( array( 'One', 'Two' ) ), 'A list of messages.' );
	lg_assert( array( 'code' => 502, 'message' => 'Bad Gateway' ), $logged( array( 'code' => 502, 'message' => 'Bad Gateway' ) ), 'The HTTP status.' );

	$response = array( 'response' => array( 'code' => 422 ), 'body' => json_encode( $body ) );
	lg_assert( $kept, Blink_PG_Logger::http_response_context( $response )['body'], 'The response line.' );
};

$tests['a non-JSON response body is not logged'] = function () {
	$context = Blink_PG_Logger::http_response_context( array( 'response' => array( 'code' => 502 ), 'body' => '<html>someone@example.com</html>' ) );
	lg_assert( array( 'code' => 502, 'body' => '[non-JSON body, 32 bytes]' ), $context, 'Only the size is logged.' );
};

$tests['the settings link opens WooCommerce logs for the plugin source'] = function () {
	lg_assert( 'https://shop.example.com/wp-admin/admin.php?page=wc-status&tab=logs&source=blink-payment-gateway', Blink_PG_Logger::get_logs_url(), 'Logs URL.' );
};

$tests['old log files and their folder are deleted once'] = function () {
	global $lg_uploads, $lg_options;
	$lg_uploads = sys_get_temp_dir() . '/blink-logger-test-' . getmypid();
	$dir        = $lg_uploads . '/blink-logs';
	mkdir( $dir, 0777, true );
	file_put_contents( $dir . '/blink-2026-11-01.log', "someone@example.com\n" );
	file_put_contents( $dir . '/.htaccess', "deny from all\n" );

	Blink_PG_Logger::maybe_remove_legacy_logs();
	lg_assert( false, is_dir( $dir ), 'The folder is gone.' );
	lg_assert( 1, $lg_options['blink_pg_legacy_logs_removed'], 'The cleanup is recorded.' );

	mkdir( $dir );
	Blink_PG_Logger::maybe_remove_legacy_logs();
	lg_assert( true, is_dir( $dir ), 'Once recorded, the cleanup does not run again.' );
	rmdir( $dir );
	rmdir( $lg_uploads );
};

$tests['a folder that cannot be removed is not retried on every request'] = function () {
	global $lg_uploads, $lg_options, $lg_rmdir_works;
	$lg_uploads     = sys_get_temp_dir() . '/blink-logger-test-stuck-' . getmypid();
	$dir            = $lg_uploads . '/blink-logs';
	$lg_rmdir_works = false;
	mkdir( $dir, 0777, true );
	file_put_contents( $dir . '/blink-2026-11-01.log', "someone@example.com\n" );

	Blink_PG_Logger::maybe_remove_legacy_logs();
	lg_assert( false, file_exists( $dir . '/blink-2026-11-01.log' ), 'The log file is still deleted.' );
	lg_assert( 1, $lg_options['blink_pg_legacy_logs_removed'], 'The attempt is recorded.' );

	$lg_rmdir_works = true;
	Blink_PG_Logger::maybe_remove_legacy_logs();
	lg_assert( true, is_dir( $dir ), 'No second attempt.' );
	rmdir( $dir );
	rmdir( $lg_uploads );
};

function lg_legacy_notice() {
	ob_start();
	Blink_PG_Logger::render_legacy_logs_notice();
	return ob_get_clean();
}

/**
 * A stuck uploads/blink-logs folder is reported to store managers, and only
 * until it is gone. Leaves the folder deleted.
 */
function lg_assert_legacy_folder_reported( $dir ) {
	global $lg_can_manage;
	lg_assert( true, false !== strpos( lg_legacy_notice(), $dir ), 'The notice names the folder.' );
	$lg_can_manage = false;
	lg_assert( '', lg_legacy_notice(), 'Only store managers see the notice.' );
	$lg_can_manage = true;
	rmdir( $dir );
	lg_assert( '', lg_legacy_notice(), 'The notice goes away once the folder is gone.' );
}

$tests['a folder that cannot be removed is still reported after both cleanups have run'] = function () {
	global $lg_uploads, $lg_options, $lg_rmdir_works, $lg_clear_empties;
	$lg_uploads       = sys_get_temp_dir() . '/blink-logger-test-both-' . getmypid();
	$dir              = $lg_uploads . '/blink-logs';
	$lg_rmdir_works   = false;
	$lg_clear_empties = true;
	mkdir( $dir, 0777, true );

	Blink_PG_Logger::maybe_remove_legacy_logs();
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( 1, $lg_options['blink_pg_legacy_logs_removed'], 'The folder cleanup is recorded.' );
	lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'], 'The sort code cleanup is recorded.' );
	lg_assert_legacy_folder_reported( $dir );
	rmdir( $lg_uploads );
};

$tests['a folder left by an earlier version is reported when both cleanups were already recorded'] = function () {
	global $lg_uploads, $lg_options;
	$lg_uploads = sys_get_temp_dir() . '/blink-logger-test-recorded-' . getmypid();
	$dir        = $lg_uploads . '/blink-logs';
	mkdir( $dir, 0777, true );
	$lg_options['blink_pg_legacy_logs_removed']    = 1;
	$lg_options['blink_pg_sort_code_logs_removed'] = 1;

	Blink_PG_Logger::maybe_remove_legacy_logs();
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert_legacy_folder_reported( $dir );
	rmdir( $lg_uploads );
};

$tests['no folder is reported when the uploads folder is unknown'] = function () {
	lg_assert( '', lg_legacy_notice(), 'Nothing to report.' );
};

$tests['the cleanup is recorded when there is no old folder'] = function () {
	global $lg_uploads, $lg_options;
	$lg_uploads = sys_get_temp_dir() . '/blink-logger-test-missing-' . getmypid();
	Blink_PG_Logger::maybe_remove_legacy_logs();
	lg_assert( 1, $lg_options['blink_pg_legacy_logs_removed'], 'Nothing to delete still counts as done.' );
};

function lg_write_wc_logs( $names ) {
	if ( ! is_dir( WC_LOG_DIR ) ) {
		mkdir( WC_LOG_DIR, 0777, true );
	}
	foreach ( $names as $name ) {
		file_put_contents( WC_LOG_DIR . $name, "branch_code 012345\n" );
	}
}

function lg_remove_wc_logs() {
	if ( ! is_dir( WC_LOG_DIR ) ) {
		return;
	}
	foreach ( scandir( WC_LOG_DIR ) as $name ) {
		if ( is_file( WC_LOG_DIR . $name ) ) {
			unlink( WC_LOG_DIR . $name );
		}
	}
	rmdir( WC_LOG_DIR );
}

/**
 * Let the hour between attempts pass.
 */
function lg_expire_sort_code_retry() {
	global $lg_options;
	$lg_options['blink_pg_sort_code_logs_remaining']['checked'] -= Blink_PG_Logger::SORT_CODE_LOGS_RETRY;
}

function lg_notice() {
	ob_start();
	Blink_PG_Logger::render_sort_code_logs_notice();
	return ob_get_clean();
}

$tests['logs that may hold sort codes are deleted once, from both file handlers and the database'] = function () {
	global $lg_options, $lg_cleared, $wpdb;
	$ours   = array(
		'blink-payment-gateway-2026-12-01-0a1b2c3d.log',
		'blink-payment-gateway-2026-12-02-0a1b2c3d.1.log',
		'blink-payment-gateway.0-2026-12-03-0a1b2c3d.log',
		'blink-payment-gateway.9-2026-12-03-0a1b2c3d.log',
	);
	$others = array(
		'woocommerce-2026-12-01-0a1b2c3d.log',
		'woocommerce.0-2026-12-01-0a1b2c3d.log',
		'blink-payment-gateway-extra-2026-12-01-0a1b2c3d.log',
		'blink-payment-gateway-extra.0-2026-12-01-0a1b2c3d.log',
		'.htaccess',
	);
	lg_write_wc_logs( array_merge( $ours, $others ) );
	$wpdb->rows = array( array( 'source' => 'blink-payment-gateway' ), array( 'source' => 'other-plugin' ) );

	try {
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( array( array( 'blink-payment-gateway', true ) ), $lg_cleared, 'WooCommerce clears the plugin source quietly.' );
		foreach ( $ours as $name ) {
			lg_assert( false, file_exists( WC_LOG_DIR . $name ), 'Plugin log file deleted: ' . $name );
		}
		foreach ( $others as $name ) {
			lg_assert( true, file_exists( WC_LOG_DIR . $name ), 'Other log file kept: ' . $name );
		}
		lg_assert( array( array( 'source' => 'other-plugin' ) ), $wpdb->rows, 'Only the plugin rows are deleted from the database.' );
		lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'], 'The cleanup is recorded.' );
		lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_remaining'] ), 'Nothing is left to report.' );
		lg_assert( '', lg_notice(), 'No notice once done.' );

		lg_write_wc_logs( array( $ours[0] ) );
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( 1, count( $lg_cleared ), 'Once recorded, WooCommerce is not asked again.' );
		lg_assert( true, file_exists( WC_LOG_DIR . $ours[0] ), 'Once recorded, new logs are kept.' );
	} finally {
		lg_remove_wc_logs();
	}
};

$tests['a FileV2 rotated file left after switching to database logging is deleted'] = function () {
	global $lg_options, $wpdb;
	// The database handler is active, so WooCommerce's clear() only empties the table.
	$wpdb->rows = array( array( 'source' => 'blink-payment-gateway' ) );
	$rotated    = 'blink-payment-gateway.2-2026-11-20-5e6f7a8b9c.log';
	lg_write_wc_logs( array( $rotated ) );

	try {
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( false, file_exists( WC_LOG_DIR . $rotated ), 'The rotated file is deleted.' );
		lg_assert( array(), $wpdb->rows, 'The database rows are deleted.' );
		lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'], 'The cleanup is recorded.' );
	} finally {
		lg_remove_wc_logs();
	}
};

$tests['a log file that cannot be deleted keeps the cleanup open, warns admins and is retried'] = function () {
	global $lg_options, $lg_cleared, $lg_undeletable, $lg_can_manage;
	$stuck = 'blink-payment-gateway.0-2026-12-03-0a1b2c3d.log';
	$gone  = 'blink-payment-gateway-2026-12-04-0a1b2c3d.log';
	lg_write_wc_logs( array( $stuck, $gone, 'woocommerce-2026-12-01-0a1b2c3d.log' ) );
	$lg_undeletable = array( $stuck );

	try {
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( false, file_exists( WC_LOG_DIR . $gone ), 'Files that can be deleted still are.' );
		lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_removed'] ), 'Not recorded as done.' );
		$remaining = $lg_options['blink_pg_sort_code_logs_remaining'];
		lg_assert( array( $stuck ), $remaining['files'], 'The file left is recorded, and only ours.' );
		lg_assert( 0, $remaining['rows'], 'No database rows left.' );

		$notice = lg_notice();
		lg_assert( true, false !== strpos( $notice, $stuck ), 'The notice names the file left.' );
		lg_assert( true, false !== strpos( $notice, WC_LOG_DIR ), 'The notice names the folder.' );
		lg_assert_absent( 'woocommerce-2026', $notice, 'Other plugins\' files are not listed.' );
		$lg_can_manage = false;
		lg_assert( '', lg_notice(), 'Only store managers see the notice.' );

		lg_write_wc_logs( array( $gone ) );
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( true, file_exists( WC_LOG_DIR . $gone ), 'Not retried within the hour.' );

		lg_expire_sort_code_retry();
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( false, file_exists( WC_LOG_DIR . $gone ), 'Retried after an hour.' );
		lg_assert( 1, count( $lg_cleared ), 'The retry does not use clear(), which ignores dates.' );
		lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_removed'] ), 'Still not done while the file remains.' );

		$lg_undeletable = array();
		lg_expire_sort_code_retry();
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( false, file_exists( WC_LOG_DIR . $stuck ), 'The retry deletes the file.' );
		lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'], 'Recorded as done once nothing is left.' );
		lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_remaining'] ), 'The leftovers record is removed.' );
		$lg_can_manage = true;
		lg_assert( '', lg_notice(), 'The notice goes away.' );
	} finally {
		lg_remove_wc_logs();
	}
};

$tests['database rows that cannot be deleted keep the cleanup open'] = function () {
	global $lg_options, $wpdb;
	$wpdb->rows         = array( array( 'source' => 'blink-payment-gateway' ), array( 'source' => 'blink-payment-gateway' ) );
	$wpdb->delete_fails = true;

	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_removed'] ), 'Not recorded as done.' );
	lg_assert( 2, $lg_options['blink_pg_sort_code_logs_remaining']['rows'], 'The rows left are counted.' );
	lg_assert( true, false !== strpos( lg_notice(), 'wp_woocommerce_log' ), 'The notice names the table.' );
};

$tests['the cleanup is done when there is no log folder or table'] = function () {
	global $lg_options, $wpdb;
	$wpdb->table = false;
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'], 'Nothing to delete still counts as done.' );
	lg_assert( array(), $wpdb->queries, 'No delete is run without the table.' );
	lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_remaining'] ), 'Nothing is left pending.' );
};

/**
 * Put the first cleanup two days ago, as if it has been stuck since. Returns
 * the days either side of the cutoff.
 */
function lg_start_cleanup_two_days_ago() {
	global $lg_options;
	$today = gmdate( 'Y-m-d' );
	lg_assert( $today, $lg_options['blink_pg_sort_code_logs_remaining']['cutoff'], 'The first cleanup records its UTC day.' );
	$days = array(
		'before' => gmdate( 'Y-m-d', time() - 3 * 86400 ),
		'update' => gmdate( 'Y-m-d', time() - 2 * 86400 ),
		'after'  => gmdate( 'Y-m-d', time() - 86400 ),
	);
	$lg_options['blink_pg_sort_code_logs_remaining']['cutoff'] = $days['update'];
	lg_expire_sort_code_retry();
	return $days;
}

$tests['a retry deletes logs up to the update day and keeps newer ones'] = function () {
	global $lg_options, $lg_undeletable, $lg_clear_empties, $wpdb;
	$lg_clear_empties = true;
	$stuck            = 'blink-payment-gateway-2026-12-01-0a1b2c3d.log';
	lg_write_wc_logs( array( $stuck ) );
	$lg_undeletable = array( $stuck );

	try {
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		$days = lg_start_cleanup_two_days_ago();

		$old = array(
			"blink-payment-gateway-{$days['before']}-0a1b2c3d.log",
			"blink-payment-gateway-{$days['update']}-0a1b2c3d.log",
			"blink-payment-gateway.0-{$days['update']}-0a1b2c3d.log",
			"blink-payment-gateway-{$days['update']}-0a1b2c3d.1.log",
		);
		$new = array(
			"blink-payment-gateway-{$days['after']}-0a1b2c3d.log",
			"blink-payment-gateway.0-{$days['after']}-0a1b2c3d.log",
			"blink-payment-gateway-{$days['after']}-0a1b2c3d.1.log",
		);
		lg_write_wc_logs( array_merge( $old, $new ) );
		$new_row    = array( 'source' => 'blink-payment-gateway', 'timestamp' => $days['after'] . ' 00:00:00' );
		$other_row  = array( 'source' => 'other-plugin', 'timestamp' => $days['before'] . ' 12:00:00' );
		$wpdb->rows = array(
			array( 'source' => 'blink-payment-gateway', 'timestamp' => $days['before'] . ' 12:00:00' ),
			array( 'source' => 'blink-payment-gateway', 'timestamp' => $days['update'] . ' 23:59:59' ),
			$new_row,
			$other_row,
		);

		Blink_PG_Logger::maybe_remove_sort_code_logs();
		foreach ( $old as $name ) {
			lg_assert( false, file_exists( WC_LOG_DIR . $name ), 'Deleted by the retry: ' . $name );
		}
		foreach ( $new as $name ) {
			lg_assert( true, file_exists( WC_LOG_DIR . $name ), 'Kept by the retry: ' . $name );
		}
		lg_assert( array( $new_row, $other_row ), $wpdb->rows, 'Only rows up to the update day are deleted.' );

		$remaining = $lg_options['blink_pg_sort_code_logs_remaining'];
		lg_assert( array( $stuck ), $remaining['files'], 'Only the stuck file is left to report.' );
		lg_assert( 0, $remaining['rows'], 'Newer rows are not reported.' );
		lg_assert( $days['update'], $remaining['cutoff'], 'The cutoff does not move with retries.' );
	} finally {
		lg_remove_wc_logs();
	}
};

$tests['the cleanup finishes when only newer logs are left'] = function () {
	global $lg_options, $lg_clear_empties, $wpdb;
	$lg_clear_empties        = true;
	$wpdb->show_tables_fails = true;

	try {
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		$days = lg_start_cleanup_two_days_ago();
		$new  = "blink-payment-gateway-{$days['after']}-0a1b2c3d.log";
		lg_write_wc_logs( array( $new ) );
		$wpdb->rows              = array( array( 'source' => 'blink-payment-gateway', 'timestamp' => $days['after'] . ' 09:00:00' ) );
		$wpdb->show_tables_fails = false;

		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'] ?? null, 'Recorded as done.' );
		lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_remaining'] ), 'The leftovers record is removed.' );
		lg_assert( true, file_exists( WC_LOG_DIR . $new ), 'The newer file is kept.' );
		lg_assert( 1, count( $wpdb->rows ), 'The newer row is kept.' );
		lg_assert( '', lg_notice(), 'No notice once done.' );
	} finally {
		lg_remove_wc_logs();
	}
};

$tests['the notice only asks for logs up to the update day to be deleted'] = function () {
	global $wpdb;
	$today = gmdate( 'Y-m-d' );

	$wpdb->show_tables_fails = true;
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( true, false !== strpos( lg_notice(), 'dated ' . $today . ' or earlier' ), 'The table to check.' );

	lg_expire_sort_code_retry();
	$wpdb->show_tables_fails = false;
	$wpdb->delete_fails      = true;
	$wpdb->rows              = array( array( 'source' => 'blink-payment-gateway' ) );
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( true, false !== strpos( lg_notice(), 'dated ' . $today . ' or earlier' ), 'The rows left.' );
};

class LG_Skip extends Exception {}

/**
 * Lock WooCommerce's log folder with $mode, or skip the test where that does
 * not stop PHP (running as root). $still_open says whether PHP can still look.
 */
function lg_lock_wc_logs( $mode, $still_open ) {
	chmod( WC_LOG_DIR, $mode );
	clearstatcache();
	if ( $still_open() ) {
		chmod( WC_LOG_DIR, 0755 );
		throw new LG_Skip( 'file permissions do not restrict this user (root?)' );
	}
}

function lg_unlock_wc_logs() {
	if ( is_dir( WC_LOG_DIR ) ) {
		chmod( WC_LOG_DIR, 0755 );
		clearstatcache();
	}
}

/**
 * The cleanup was left open because something could not be inspected, the
 * notice says so, and a retry within the hour does nothing.
 */
function lg_assert_left_open( $flag, $needle ) {
	global $lg_options;
	lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_removed'] ), 'Not recorded as done when it could not look.' );
	lg_assert( true, $lg_options['blink_pg_sort_code_logs_remaining'][ $flag ], 'The failed check is recorded: ' . $flag . '.' );
	$notice = lg_notice();
	lg_assert( true, false !== strpos( $notice, 'Blink could not' ), 'The notice says what could not be checked.' );
	lg_assert( true, false !== strpos( $notice, $needle ), 'The notice names ' . $needle . '.' );
	$before = $lg_options['blink_pg_sort_code_logs_remaining'];
	$lg_options['blink_pg_sort_code_logs_remaining']['checked'] -= 10;
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( $before['checked'] - 10, $lg_options['blink_pg_sort_code_logs_remaining']['checked'], 'Not retried within the hour.' );
}

/**
 * A retry an hour later that can look finishes the cleanup and clears the notice.
 */
function lg_assert_retry_finishes() {
	global $lg_options;
	lg_expire_sort_code_retry();
	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( 1, $lg_options['blink_pg_sort_code_logs_removed'], 'Recorded as done once the retry could look.' );
	lg_assert( false, isset( $lg_options['blink_pg_sort_code_logs_remaining'] ), 'The leftovers record is removed.' );
	lg_assert( '', lg_notice(), 'The notice goes away.' );
}

$tests['a log folder that cannot be listed keeps the cleanup open, warns admins and is retried'] = function () {
	$ours = 'blink-payment-gateway-2026-12-01-0a1b2c3d.log';
	lg_write_wc_logs( array( $ours ) );
	try {
		lg_lock_wc_logs( 0300, function () { return is_readable( WC_LOG_DIR ); } );
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert_left_open( 'dir_unreadable', WC_LOG_DIR );

		lg_unlock_wc_logs();
		lg_assert_retry_finishes();
		lg_assert( false, file_exists( WC_LOG_DIR . $ours ), 'The retry deletes the file.' );
	} finally {
		lg_unlock_wc_logs();
		lg_remove_wc_logs();
	}
};

$tests['a log folder whose files cannot be checked keeps the cleanup open, warns admins and is retried'] = function () {
	$ours = 'blink-payment-gateway-2026-12-01-0a1b2c3d.log';
	lg_write_wc_logs( array( $ours, 'woocommerce-2026-12-01-0a1b2c3d.log' ) );
	try {
		// Readable but not searchable: the names list, but the files cannot be checked.
		lg_lock_wc_logs( 0644, function () use ( $ours ) { return is_file( WC_LOG_DIR . $ours ); } );
		Blink_PG_Logger::maybe_remove_sort_code_logs();
		lg_assert_left_open( 'dir_unreadable', WC_LOG_DIR );

		lg_unlock_wc_logs();
		lg_assert_retry_finishes();
		lg_assert( false, file_exists( WC_LOG_DIR . $ours ), 'The retry deletes the file.' );
		lg_assert( true, file_exists( WC_LOG_DIR . 'woocommerce-2026-12-01-0a1b2c3d.log' ), 'Other log files are kept.' );
	} finally {
		lg_unlock_wc_logs();
		lg_remove_wc_logs();
	}
};

$tests['a failed log table check keeps the cleanup open, warns admins and is retried'] = function () {
	global $wpdb;
	$wpdb->rows              = array( array( 'source' => 'blink-payment-gateway' ), array( 'source' => 'woocommerce' ) );
	$wpdb->show_tables_fails = true;

	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert( array(), $wpdb->queries, 'No delete is run while the table is unknown.' );
	lg_assert_left_open( 'table_unreadable', 'wp_woocommerce_log' );

	$wpdb->show_tables_fails = false;
	lg_assert_retry_finishes();
	lg_assert( array( array( 'source' => 'woocommerce' ) ), $wpdb->rows, 'The retry deletes only our rows.' );
};

$tests['a failed log row count keeps the cleanup open, warns admins and is retried'] = function () {
	global $wpdb;
	$wpdb->rows        = array( array( 'source' => 'blink-payment-gateway' ) );
	$wpdb->count_fails = true;

	Blink_PG_Logger::maybe_remove_sort_code_logs();
	lg_assert_left_open( 'table_unreadable', 'wp_woocommerce_log' );

	$wpdb->count_fails = false;
	lg_assert_retry_finishes();
	lg_assert( array(), $wpdb->rows, 'The rows are gone.' );
};

$failures = 0;
foreach ( $tests as $name => $test ) {
	lg_reset();
	try {
		$test();
		echo "PASS: {$name}\n";
	} catch ( LG_Skip $e ) {
		echo "SKIP: {$name} - " . $e->getMessage() . "\n";
	} catch ( Throwable $e ) {
		$failures++;
		echo "FAIL: {$name} - " . $e->getMessage() . "\n";
	}
}

$tests_completed = true;
echo count( $tests ) . " tests, {$failures} failures\n";
exit( $failures ? 1 : 0 );
