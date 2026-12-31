<?php
/**
 * 3D Secure challenge page and form handling.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Blink_PG_3D_Secure
 *
 * Handles the 3D Secure form submission and rendering process.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */
class Blink_PG_3D_Secure {

	const MINIMAL_PAGE_QUERY_VAR = 'blink_3ds_challenge';

	/**
	 * Form IDs Blink gives the challenge form, in the order to look for them.
	 * It can return other forms next to it, such as form3ds22-method.
	 */
	const ACS_FORM_IDS = array( 'form3ds22', 'form3ds' );

	/**
	 * Register rewrite rule and query var for the minimal 3DS page.
	 */
	public static function register_endpoint() {
		add_rewrite_rule( '^blink-3ds-challenge/?$', 'index.php?' . self::MINIMAL_PAGE_QUERY_VAR . '=1', 'top' );
		add_filter( 'query_vars', array( __CLASS__, 'add_query_vars' ) );
	}

	/**
	 * Add the 3DS challenge page's query var to the public list.
	 *
	 * @param array $vars Existing query vars.
	 * @return array
	 */
	public static function add_query_vars( $vars ) {
		$vars[] = self::MINIMAL_PAGE_QUERY_VAR;
		return $vars;
	}

	/**
	 * Serve the minimal 3DS challenge page. Exits after output.
	 */
	public static function serve_minimal_3ds_page() {
		if ( ! get_query_var( self::MINIMAL_PAGE_QUERY_VAR ) ) {
			return;
		}

		self::send_no_cache_headers();

		// The page is reached from Blink's 3DS redirect, so there is no WordPress nonce.
		// blink_3d_nonce is a one-time token checked with hash_equals() below.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
		$process_key = isset( $_GET['blink_3d_process'] ) ? sanitize_text_field( wp_unslash( $_GET['blink_3d_process'] ) ) : '';
		if ( empty( $process_key ) ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$challenge_token = isset( $_GET['blink_3d_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['blink_3d_nonce'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
		$stored_token = get_transient( 'blink_pg_3d_challenge_token_' . $process_key );
		$tokens_match = function_exists( 'hash_equals' )
			? hash_equals( (string) $stored_token, (string) $challenge_token )
			: ( (string) $stored_token === (string) $challenge_token );

		if ( empty( $challenge_token ) || empty( $stored_token ) || ! $tokens_match ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		self::output_minimal_3ds_page( get_transient( 'blink_pg_3d_process_' . $process_key ) );
		exit;
	}

	/**
	 * Read the bank's URL and the hidden fields out of the 3DS form HTML from Blink.
	 *
	 * Only these values are stored, and the challenge page builds its own form from
	 * them, so no HTML or script from the API is kept or printed.
	 *
	 * @param mixed $html The acsform value from Blink's API.
	 * @return array|null Keys action and fields (name => value), all sanitised, or
	 *                    null if there is no form that can be sent to the bank.
	 */
	public static function parse_acs_form( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return null;
		}

		$forms   = array();
		$form_id = null;
		$tags    = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'FORM' === $tag ) {
				$form_id = $tags->is_tag_closer() ? null : $tags->get_attribute( 'id' );
				if ( in_array( $form_id, self::ACS_FORM_IDS, true ) ) {
					$forms[ $form_id ] = array(
						'action' => $tags->get_attribute( 'action' ),
						'fields' => array(),
					);
				}
			} elseif ( 'INPUT' === $tag && is_string( $form_id ) && isset( $forms[ $form_id ] )
				&& 'hidden' === strtolower( (string) $tags->get_attribute( 'type' ) ) ) {
				$value = $tags->get_attribute( 'value' );

				$forms[ $form_id ]['fields'][ (string) $tags->get_attribute( 'name' ) ] = is_string( $value ) ? $value : '';
			}
		}

		foreach ( self::ACS_FORM_IDS as $id ) {
			if ( isset( $forms[ $id ] ) ) {
				return self::sanitize_acs_form( $forms[ $id ] );
			}
		}
		return null;
	}

	/**
	 * Sanitise the 3DS form's URL and fields.
	 *
	 * The bank rejects a request that has been altered, so a value that sanitising
	 * would change makes the whole form invalid instead of being sent changed.
	 * sanitize_text_field() is not used because it removes %XX codes, which URLs
	 * such as TermUrl can contain.
	 *
	 * @param array $form Keys action and fields, as read from the HTML.
	 * @return array|null The sanitised form, or null if it is not valid.
	 */
	private static function sanitize_acs_form( $form ) {
		$action = is_string( $form['action'] ) ? self::sanitize_acs_url( trim( $form['action'] ), array( 'https' ) ) : '';
		if ( '' === $action || ! wp_parse_url( $action, PHP_URL_HOST ) || empty( $form['fields'] ) ) {
			return null;
		}

		$fields = array();
		foreach ( $form['fields'] as $name => $value ) {
			$name = (string) $name;
			// Nested fields arrive as name[child].
			if ( ! preg_match( '/^[A-Za-z0-9_.\-]+(\[[A-Za-z0-9_.\-]*\])*$/D', $name ) ) {
				return null;
			}

			$value = trim( $value );
			if ( preg_match( '#^https?://#i', $value ) ) {
				$clean    = self::sanitize_acs_url( $value, array( 'http', 'https' ) );
				$is_valid = '' !== $clean;
			} else {
				$clean    = wp_strip_all_tags( wp_check_invalid_utf8( $value ) );
				$is_valid = $clean === $value;
			}
			if ( ! $is_valid ) {
				return null;
			}
			$fields[ $name ] = $clean;
		}

		return array(
			'action' => $action,
			'fields' => $fields,
		);
	}

	/**
	 * Sanitise a URL, refusing it if that changes more than its percent-encoding.
	 *
	 * @param string $url       URL to sanitise.
	 * @param array  $protocols Allowed protocols.
	 * @return string The sanitised URL, or an empty string if it is not valid.
	 */
	private static function sanitize_acs_url( $url, $protocols ) {
		$clean = esc_url_raw( $url, $protocols );
		return rawurldecode( $clean ) === rawurldecode( $url ) ? $clean : '';
	}

	/**
	 * Mark the 3DS challenge route as non-cacheable for WordPress and upstream caches.
	 *
	 * @return void
	 */
	private static function send_no_cache_headers() {
		// Caching plugins read these exact names, so they cannot be prefixed.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true );
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
	}

	/**
	 * Get path to the minimal 3DS challenge template (plugin only; no theme override).
	 *
	 * @return string
	 */
	public static function get_minimal_template_path() {
		return dirname( __DIR__ ) . '/templates/blink-3ds-challenge.php';
	}

	/**
	 * Output minimal HTML page by loading the plugin template.
	 *
	 * @param array|false $form 3DS form from parse_acs_form(), or false if it has expired.
	 */
	public static function output_minimal_3ds_page( $form ) {
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		}
		$css_path = dirname( __DIR__ ) . '/assets/css/blink-3ds-challenge.css';
		wp_register_style(
			'blink-pg-3ds-challenge',
			dirname( plugin_dir_url( __FILE__ ) ) . '/assets/css/blink-3ds-challenge.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : '1'
		);
		load_template( self::get_minimal_template_path(), false, array( 'form' => $form ) );
	}
}
