<?php
/**
 * Debug logging with customer details redacted.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Debug logging through WooCommerce's logger (WooCommerce › Status › Logs).
 *
 * Lines are tagged with the order ID only. Customer details are never logged:
 * Blink API responses are reduced to RESPONSE_KEYS, and context keys that name
 * personal or secret data are removed.
 */
class Blink_PG_Logger {

	/**
	 * WooCommerce log source.
	 */
	const SOURCE = 'blink-payment-gateway';

	/**
	 * Set once the plugin has tried to delete the log files older versions wrote to
	 * uploads/blink-logs. The folder may still be there if the host blocked it.
	 */
	const LEGACY_LOGS_OPTION = 'blink_pg_legacy_logs_removed';

	/**
	 * Set once the plugin's WooCommerce logs written by 1.4.2 to 1.4.4 are gone.
	 * Those versions logged Direct Debit sort codes (sent as branch_code).
	 */
	const SORT_CODE_LOGS_OPTION = 'blink_pg_sort_code_logs_removed';

	/**
	 * While some of those logs could not be deleted: the day of the first cleanup,
	 * when it last ran and what was left, for the retry and the admin notice.
	 */
	const SORT_CODE_LOGS_REMAINING_OPTION = 'blink_pg_sort_code_logs_remaining';

	/**
	 * Seconds between attempts while some of those logs remain.
	 */
	const SORT_CODE_LOGS_RETRY = 3600;

	/**
	 * Blink API response fields worth logging. Everything else is dropped.
	 */
	const RESPONSE_KEYS = array(
		'success',
		'message',
		'error',
		'errors',
		'status',
		'code',
		'id',
		'transaction_id',
		'paylink_id',
		'intent_id',
		'expiry_date',
		'transaction_type',
		'payment_source',
		'payment_type',
		'event_type',
		'amount',
		'currency',
		'reference',
	);

	/**
	 * Context keys removed before logging: secrets, and fragments of key names
	 * that hold customer or card details.
	 */
	const SECRET_KEYS            = array( 'secret_key', 'api_key', 'paymenttoken', 'access_token' );
	const PERSONAL_KEY_FRAGMENTS = array( 'email', 'name', 'phone', 'address', 'postcode', 'post_code', 'zip', 'billing', 'shipping', 'payer', 'card', 'cvv', 'iban', 'account_number', 'sort_code', 'branch_code' );

	/**
	 * Order identifier discovered during current PHP request.
	 *
	 * @var string
	 */
	private static $order_id = '';

	/**
	 * Check if debug mode is enabled in plugin settings.
	 */
	public static function is_enabled() {
		$settings = get_option( 'woocommerce_blink_settings', array() );
		return isset( $settings['debug_mode'] ) && 'yes' === $settings['debug_mode'];
	}

	/**
	 * Check if WordPress debug logging is enabled via wp-config.
	 */
	public static function is_wp_debug_enabled() {
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG );
	}

	/**
	 * Write a line to the WooCommerce log when the plugin's debug mode or
	 * WordPress debugging is on.
	 *
	 * @param string $message Message to log.
	 * @param mixed  $context Extra data appended as JSON after redaction.
	 */
	public static function log( $message, $context = array() ) {
		if ( ! self::is_enabled() && ! self::is_wp_debug_enabled() ) {
			return;
		}
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		self::set_context( $context );
		self::capture_identifier_from_request();

		$line = self::get_prefix_identifier() . ' ' . self::with_caller_method_prefix( $message ) . self::format_log_context( $context );
		wc_get_logger()->info( $line, array( 'source' => self::SOURCE ) );
	}

	/**
	 * Manually set order context for current request.
	 *
	 * @param array|object $context Source context.
	 * @return void
	 */
	public static function set_context( $context ) {
		$order_id = self::extract_order_id( $context );
		if ( '' !== $order_id ) {
			self::$order_id = $order_id;
		}
	}

	/**
	 * Prepare log context for output.
	 *
	 * @param mixed $context Context passed to logger.
	 * @return string
	 */
	private static function format_log_context( $context ) {
		if ( empty( $context ) && 0 !== $context && '0' !== $context ) {
			return '';
		}

		if ( is_object( $context ) ) {
			$context = (array) $context;
		}

		if ( is_array( $context ) ) {
			$context = self::redact_context( $context );
			return ! empty( $context ) ? ' ' . wp_json_encode( $context ) : '';
		}

		return ' ' . wp_json_encode( $context );
	}

	/**
	 * Remove secrets, customer details and HTML recursively before writing logs.
	 *
	 * @param array $context Context array.
	 * @return array
	 */
	private static function redact_context( $context ) {
		foreach ( $context as $key => $value ) {
			if ( is_string( $key ) && self::is_redacted_key( $key ) ) {
				unset( $context[ $key ] );
				continue;
			}

			if ( is_object( $value ) ) {
				$value = (array) $value;
			}
			if ( is_array( $value ) ) {
				// Blink's error responses are logged under this key.
				$value           = 'error' === $key ? self::response_summary( $value, true ) : $value;
				$context[ $key ] = self::redact_context( $value );
			} elseif ( is_string( $value ) ) {
				// Not sanitize_text_field(), which would remove %XX codes from logged URLs.
				$context[ $key ] = wp_strip_all_tags( wp_check_invalid_utf8( $value ) );
			}
		}

		return $context;
	}

	/**
	 * Check whether a context key names secret or personal data.
	 *
	 * @param string $key Context key.
	 * @return bool
	 */
	private static function is_redacted_key( $key ) {
		$key = strtolower( $key );
		if ( in_array( $key, self::SECRET_KEYS, true ) ) {
			return true;
		}
		foreach ( self::PERSONAL_KEY_FRAGMENTS as $fragment ) {
			if ( false !== strpos( $key, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Extract order identifier from context data.
	 *
	 * @param mixed $context Input context.
	 * @return string
	 */
	private static function extract_order_id( $context ) {
		if ( is_object( $context ) ) {
			$context = (array) $context;
		}

		if ( ! is_array( $context ) ) {
			return '';
		}

		$order_id = self::find_value_by_keys( $context, array( 'order_id', 'blink_3d_process' ) );
		if ( '' === $order_id ) {
			// normalize_order_value() has already reduced "WC-123" to "123".
			$reference = self::find_value_by_keys( $context, array( 'reference', 'transaction_unique' ) );
			if ( ctype_digit( $reference ) ) {
				$order_id = $reference;
			}
		}

		return $order_id;
	}

	/**
	 * Tag the line with the order the current request is about, when the request
	 * names one. Only an order ID is read, and nothing from the request is logged.
	 *
	 * @return void
	 */
	private static function capture_identifier_from_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup of an order ID for the log tag.
		if ( empty( $_REQUEST ) || ! is_array( $_REQUEST ) ) {
			return;
		}

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only lookup; extract_order_id() sanitises the one value it keeps.
		self::set_context( wp_unslash( $_REQUEST ) );
	}

	/**
	 * Build final prefix identifier.
	 *
	 * @return string
	 */
	private static function get_prefix_identifier() {
		return '' !== self::$order_id ? self::$order_id : '0';
	}

	/**
	 * Build standard HTTP response context for logs: the status code and the
	 * RESPONSE_KEYS fields of a JSON body.
	 *
	 * @param mixed $response Result from wp_remote_get/wp_remote_post.
	 * @return array
	 */
	public static function http_response_context( $response ) {
		$context = array(
			'code' => wp_remote_retrieve_response_code( $response ),
			'body' => '',
		);

		if ( is_wp_error( $response ) ) {
			$context['body'] = array(
				'error' => $response->get_error_message(),
			);
			return $context;
		}

		$body    = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );

		if ( is_array( $decoded ) ) {
			$context['body'] = self::response_summary( $decoded );
			return $context;
		}

		$context['body'] = '' === $body ? '' : sprintf( '[non-JSON body, %d bytes]', strlen( $body ) );
		return $context;
	}

	/**
	 * Keep only RESPONSE_KEYS from a decoded Blink response, looking inside
	 * 'data' and lists.
	 *
	 * @param array $body     Decoded response.
	 * @param bool  $is_error Whether this is error detail, where a list can hold plain messages.
	 * @return array
	 */
	private static function response_summary( $body, $is_error = false ) {
		$summary = array();
		foreach ( $body as $key => $value ) {
			if ( 'errors' === $key && is_array( $value ) ) {
				$summary[ $key ] = self::field_errors( $value );
			} elseif ( is_array( $value ) && ( 'data' === $key || is_int( $key ) || in_array( $key, self::RESPONSE_KEYS, true ) ) ) {
				$summary[ $key ] = self::response_summary( $value, $is_error || 'error' === $key );
			} elseif ( ! is_array( $value ) && ( is_int( $key ) ? $is_error : in_array( $key, self::RESPONSE_KEYS, true ) ) ) {
				$summary[ $key ] = $value;
			}
		}
		return $summary;
	}

	/**
	 * Keep the messages from an 'errors' list, which Blink keys by the name of the
	 * request field each one is about. Keys that are not field names are dropped.
	 *
	 * @param array $errors Messages, or lists of messages, by field name.
	 * @return array
	 */
	private static function field_errors( $errors ) {
		$summary = array();
		foreach ( $errors as $field => $messages ) {
			if ( preg_match( '/^[A-Za-z0-9_.-]+$/D', (string) $field ) ) {
				$summary[ $field ] = is_array( $messages ) ? self::response_summary( $messages, true ) : $messages;
			}
		}
		return $summary;
	}

	/**
	 * Prefix the log message with caller method name.
	 *
	 * @param mixed $message Message content.
	 * @return string
	 */
	private static function with_caller_method_prefix( $message ) {
		$message      = (string) $message;
		$method_label = self::get_caller_method_label();

		if ( empty( $method_label ) ) {
			return $message;
		}

		// Avoid duplicates when message already starts with the same method label.
		if ( 0 === strpos( $message, $method_label ) ) {
			return $message;
		}

		return $method_label . ' ' . $message;
	}

	/**
	 * Resolve caller method/function label from stack.
	 *
	 * @return string
	 */
	private static function get_caller_method_label() {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Names the calling function in the log line.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 10 );
		foreach ( $trace as $frame ) {
			$function = isset( $frame['function'] ) ? (string) $frame['function'] : '';
			$class    = isset( $frame['class'] ) ? (string) $frame['class'] : '';

			if ( '' === $function ) {
				continue;
			}

			if ( __CLASS__ === $class ) {
				continue;
			}

			if ( in_array( $function, array( 'call_user_func', 'call_user_func_array' ), true ) ) {
				continue;
			}

			return $function . '()';
		}

		return '';
	}

	/**
	 * Find first scalar value in a context array by key (recursive).
	 *
	 * @param array $context Context array.
	 * @param array $keys    Candidate key names.
	 * @return string
	 */
	private static function find_value_by_keys( $context, $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $context[ $key ] ) ) {
				$value = self::normalize_order_value( $context[ $key ] );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		foreach ( $context as $value ) {
			if ( is_object( $value ) ) {
				$value = (array) $value;
			}
			if ( is_array( $value ) ) {
				$found = self::find_value_by_keys( $value, $keys );
				if ( '' !== $found ) {
					return $found;
				}
				continue;
			}

			if ( ! is_string( $value ) ) {
				continue;
			}

			if ( self::looks_like_json( $value ) ) {
				$decoded = json_decode( $value, true );
				if ( is_array( $decoded ) ) {
					$found = self::find_value_by_keys( $decoded, $keys );
					if ( '' !== $found ) {
						return $found;
					}
				}
			}

			if ( self::looks_like_query_string( $value ) ) {
				$parsed = array();
				parse_str( $value, $parsed );
				if ( is_array( $parsed ) ) {
					$found = self::find_value_by_keys( $parsed, $keys );
					if ( '' !== $found ) {
						return $found;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Normalize order-related values to a safe string.
	 *
	 * @param mixed $value Value to normalize.
	 * @return string
	 */
	private static function normalize_order_value( $value ) {
		if ( null === $value || is_array( $value ) || is_object( $value ) ) {
			return '';
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}

		$value = sanitize_text_field( (string) $value );
		if ( '' === $value || 'null' === strtolower( $value ) ) {
			return '';
		}

		if ( preg_match( '/WC-(\d+)/', $value, $matches ) ) {
			return $matches[1];
		}

		return $value;
	}

	/**
	 * Determine whether a string appears to be JSON.
	 *
	 * @param string $value Candidate string.
	 * @return bool
	 */
	private static function looks_like_json( $value ) {
		$value = trim( $value );
		if ( '' === $value ) {
			return false;
		}
		return ( '{' === $value[0] && '}' === substr( $value, -1 ) )
			|| ( '[' === $value[0] && ']' === substr( $value, -1 ) );
	}

	/**
	 * Determine whether a string appears to be a query string.
	 *
	 * @param string $value Candidate string.
	 * @return bool
	 */
	private static function looks_like_query_string( $value ) {
		return false !== strpos( $value, '=' ) && false !== strpos( $value, '&' );
	}

	/**
	 * Where an admin reads the plugin's logs: WooCommerce › Status › Logs,
	 * filtered to this source.
	 *
	 * @return string
	 */
	public static function get_logs_url() {
		return add_query_arg(
			array(
				'page'   => 'wc-status',
				'tab'    => 'logs',
				'source' => self::SOURCE,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Delete the log files older versions wrote to uploads/blink-logs.
	 * They held customer details and could be fetched over HTTP. Runs once: if the host
	 * blocks the delete, a later request will not do better, so
	 * render_legacy_logs_notice() tells the merchant instead.
	 *
	 * @return void
	 */
	public static function maybe_remove_legacy_logs() {
		if ( get_option( self::LEGACY_LOGS_OPTION ) ) {
			return;
		}

		$dir = self::get_legacy_log_dir();
		if ( '' === $dir ) {
			return;
		}

		if ( is_dir( $dir ) ) {
			foreach ( (array) scandir( $dir ) as $name ) {
				$file = trailingslashit( $dir ) . $name;
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}

			// The files were just deleted as the PHP user, so the direct method can
			// remove the folder. WP_Filesystem() could pick FTP/SSH here and leave an
			// unconnected object that throws when used.
			if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			}
			$filesystem = new WP_Filesystem_Direct( null );
			$filesystem->rmdir( $dir );
		}

		update_option( self::LEGACY_LOGS_OPTION, 1, true );
	}

	/**
	 * Warn store managers while uploads/blink-logs still exists.
	 *
	 * Goes by the folder, not LEGACY_LOGS_OPTION, which is also set when the
	 * delete failed. A log line would not do: maybe_remove_sort_code_logs()
	 * deletes the plugin's logs.
	 *
	 * @return void
	 */
	public static function render_legacy_logs_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$dir = self::get_legacy_log_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		?>
		<div class="notice notice-error blink-pg-legacy-logs-notice">
			<p><strong><?php esc_html_e( 'Blink: an old log folder that may contain customer details could not be deleted', 'blink-payment-gateway-for-woocommerce' ); ?></strong></p>
			<p>
				<?php
				/* translators: %s: log folder path. */
				echo esc_html( sprintf( __( 'Older versions of Blink wrote logs to %s, where they could be read over the web. Please delete this folder, or ask your host to. This notice goes away once it is gone.', 'blink-payment-gateway-for-woocommerce' ), $dir ) );
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * The uploads/blink-logs folder older versions logged to, whether or not it
	 * exists, or '' if the uploads folder is unknown.
	 *
	 * @return string
	 */
	private static function get_legacy_log_dir() {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['basedir'] ) ? '' : trailingslashit( $uploads['basedir'] ) . 'blink-logs';
	}

	/**
	 * Delete the plugin's WooCommerce logs, as 1.4.2 to 1.4.4 wrote Direct Debit
	 * sort codes to them, and record it as done only once none are left.
	 *
	 * WooCommerce clears only the handler in use, so the plugin's log files and
	 * database rows are also deleted directly: a store that switched handler keeps
	 * the other one's logs, and the legacy file handler (WooCommerce before 8.6)
	 * empties only today's file on clear. Only this source's logs are touched.
	 *
	 * If any remain, or the log folder or table could not be inspected, the
	 * cleanup is retried at most once per SORT_CODE_LOGS_RETRY seconds and an
	 * admin notice names what is left or could not be checked. Failing to look is
	 * never taken to mean there is nothing there.
	 *
	 * Logs dated after the first cleanup hold no sort codes, so retries leave them
	 * alone. That day's own logs still go, as they can hold lines from both
	 * versions. Days are UTC, like WooCommerce's log file names and timestamps.
	 *
	 * @return void
	 */
	public static function maybe_remove_sort_code_logs() {
		if ( get_option( self::SORT_CODE_LOGS_OPTION ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$remaining = get_option( self::SORT_CODE_LOGS_REMAINING_OPTION );
		if ( is_array( $remaining ) && isset( $remaining['checked'] ) && time() - (int) $remaining['checked'] < self::SORT_CODE_LOGS_RETRY ) {
			return;
		}

		if ( is_array( $remaining ) && ! empty( $remaining['cutoff'] ) ) {
			$cutoff = (string) $remaining['cutoff'];
		} else {
			$cutoff = gmdate( 'Y-m-d' );
			// First cleanup only: clear() deletes the source's logs whatever their date.
			$logger = wc_get_logger();
			if ( is_callable( array( $logger, 'clear' ) ) ) {
				$logger->clear( self::SOURCE, true );
			}
		}

		foreach ( (array) self::find_log_files( $cutoff ) as $file ) {
			wp_delete_file( $file );
		}

		$table = self::get_log_table();
		if ( null !== $table && '' !== $table ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of this plugin's rows.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source = %s AND timestamp <= %s', $table, self::SOURCE, $cutoff . ' 23:59:59' ) );
		}

		$files = self::find_log_files( $cutoff );
		$rows  = null === $table ? null : self::count_database_logs( $table, $cutoff );

		if ( array() === $files && 0 === $rows ) {
			update_option( self::SORT_CODE_LOGS_OPTION, 1, true );
			delete_option( self::SORT_CODE_LOGS_REMAINING_OPTION );
			return;
		}

		update_option(
			self::SORT_CODE_LOGS_REMAINING_OPTION,
			array(
				'cutoff'           => $cutoff,
				'checked'          => time(),
				'dir'              => self::get_log_dir(),
				'files'            => null === $files ? array() : array_map( 'basename', $files ),
				'dir_unreadable'   => null === $files,
				'table'            => null === $table ? self::get_log_table_name() : $table,
				'rows'             => null === $rows ? 0 : $rows,
				'table_unreadable' => null === $rows,
			),
			true
		);
	}

	/**
	 * Warn store managers about plugin logs from 1.4.2 to 1.4.4 that could not be
	 * deleted, as they may hold Direct Debit sort codes.
	 *
	 * @return void
	 */
	public static function render_sort_code_logs_notice() {
		if ( get_option( self::SORT_CODE_LOGS_OPTION ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$remaining = get_option( self::SORT_CODE_LOGS_REMAINING_OPTION );
		if ( ! is_array( $remaining ) || ( empty( $remaining['files'] ) && empty( $remaining['rows'] ) && empty( $remaining['dir_unreadable'] ) && empty( $remaining['table_unreadable'] ) ) ) {
			return;
		}
		$cutoff = empty( $remaining['cutoff'] ) ? gmdate( 'Y-m-d' ) : (string) $remaining['cutoff'];
		?>
		<div class="notice notice-error blink-pg-sort-code-logs-notice">
			<p><strong><?php esc_html_e( 'Blink: old logs that may contain Direct Debit sort codes could not be deleted', 'blink-payment-gateway-for-woocommerce' ); ?></strong></p>
			<p><?php esc_html_e( 'Blink 1.4.2 to 1.4.4 wrote Direct Debit sort codes to their debug logs. Blink 1.4.5 deletes those logs, but could not delete or check the ones below. Please delete them, or ask your host to. Blink tries again every hour, and this notice goes away once they are gone.', 'blink-payment-gateway-for-woocommerce' ); ?></p>
			<?php if ( ! empty( $remaining['dir_unreadable'] ) ) : ?>
				<p>
					<?php
					/* translators: 1: log folder path, 2: log source name, 3: date as YYYY-MM-DD. */
					echo esc_html( sprintf( __( 'Blink could not read the log folder %1$s. Please delete any files in it whose names start with %2$s and that are dated %3$s or earlier.', 'blink-payment-gateway-for-woocommerce' ), (string) $remaining['dir'], self::SOURCE, $cutoff ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $remaining['table_unreadable'] ) ) : ?>
				<p>
					<?php
					/* translators: 1: database table name, 2: log source name, 3: date as YYYY-MM-DD. */
					echo esc_html( sprintf( __( 'Blink could not check the %1$s database table. Please delete its rows whose source is %2$s and that are dated %3$s or earlier.', 'blink-payment-gateway-for-woocommerce' ), (string) $remaining['table'], self::SOURCE, $cutoff ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $remaining['files'] ) ) : ?>
				<p>
					<?php
					/* translators: %s: log folder path. */
					echo esc_html( sprintf( __( 'Files in %s:', 'blink-payment-gateway-for-woocommerce' ), (string) $remaining['dir'] ) );
					?>
				</p>
				<ul>
					<?php foreach ( (array) $remaining['files'] as $name ) : ?>
						<li><code><?php echo esc_html( $name ); ?></code></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( ! empty( $remaining['rows'] ) ) : ?>
				<p>
					<?php
					/* translators: 1: database table name, 2: log source name, 3: date as YYYY-MM-DD. */
					echo esc_html( sprintf( __( 'Rows in the %1$s database table whose source is %2$s and that are dated %3$s or earlier.', 'blink-payment-gateway-for-woocommerce' ), (string) $remaining['table'], self::SOURCE, $cutoff ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * WooCommerce's log folder, with a trailing slash, or '' if there is none.
	 *
	 * @return string
	 */
	private static function get_log_dir() {
		return defined( 'WC_LOG_DIR' ) && is_dir( WC_LOG_DIR ) ? trailingslashit( WC_LOG_DIR ) : '';
	}

	/**
	 * Paths of this source's log files in WooCommerce's log folder dated up to
	 * $cutoff, written by either file handler:
	 *   blink-payment-gateway-2026-12-01-<hash>.log    both handlers
	 *   blink-payment-gateway-2026-12-01-<hash>.0.log  legacy handler, rotated
	 *   blink-payment-gateway.0-2026-12-01-<hash>.log  FileV2 handler, rotated
	 *
	 * Returns null if the folder exists but cannot be inspected: it cannot be
	 * listed, or a matching name in it cannot be checked (a folder that can be
	 * read but not searched). An empty array means none were found.
	 *
	 * @param string $cutoff Last day to include, as YYYY-MM-DD.
	 * @return string[]|null
	 */
	private static function find_log_files( $cutoff ) {
		$dir = self::get_log_dir();
		if ( '' === $dir ) {
			return array();
		}

		// Checked first: scandir() warns on failure, and its false must not read
		// as an empty folder.
		$names = is_readable( $dir ) ? scandir( $dir ) : false;
		if ( false === $names ) {
			return null;
		}

		$pattern = '/^' . preg_quote( self::SOURCE, '/' ) . '(?:\.\d+)?-(\d{4}-\d{2}-\d{2})-[a-z0-9]+(\.\d+)?\.log$/';
		$files   = array();
		foreach ( $names as $name ) {
			if ( ! preg_match( $pattern, (string) $name, $matches ) || strcmp( $matches[1], $cutoff ) > 0 ) {
				continue;
			}
			$path = $dir . $name;
			if ( is_file( $path ) ) {
				$files[] = $path;
			} elseif ( ! file_exists( $path ) && ! is_link( $path ) ) {
				// Listed but cannot be looked at, so it may still be a log file.
				return null;
			}
		}
		return $files;
	}

	/**
	 * Name of WooCommerce's database log table, or '' without a database.
	 *
	 * @return string
	 */
	private static function get_log_table_name() {
		global $wpdb;
		return isset( $wpdb ) && is_object( $wpdb ) ? $wpdb->prefix . 'woocommerce_log' : '';
	}

	/**
	 * WooCommerce's database log table, '' if it does not exist, or null if the
	 * check failed.
	 *
	 * @return string|null
	 */
	private static function get_log_table() {
		global $wpdb;
		$table = self::get_log_table_name();
		if ( '' === $table ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checks the table exists before the one-off cleanup.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		// No row and no error means no table; no row with an error means the check failed.
		if ( null === $found && '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return $table === $found ? $table : '';
	}

	/**
	 * Number of this source's rows in the database log table dated up to $cutoff,
	 * or null if the count failed, so the cleanup is not recorded as done without
	 * proof.
	 *
	 * @param string $table  Table from get_log_table().
	 * @param string $cutoff Last day to include, as YYYY-MM-DD.
	 * @return int|null
	 */
	private static function count_database_logs( $table, $cutoff ) {
		if ( '' === $table ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifies the one-off cleanup.
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s AND timestamp <= %s', $table, self::SOURCE, $cutoff . ' 23:59:59' ) );
		return null === $count ? null : (int) $count;
	}
}
