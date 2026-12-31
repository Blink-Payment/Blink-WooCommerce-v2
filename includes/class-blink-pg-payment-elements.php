<?php
/**
 * Cleans the payment form HTML that Blink's API returns.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Removes scripts and event handlers from Blink's payment elements.
 *
 * Blink starts Google Pay from a script tag's onload attribute and Apple Pay from
 * the button's onclick. The arguments of those two calls are kept as plain data, in
 * a data attribute. assets/js/wallet-buttons.js reads them, loads the wallet scripts
 * and makes the calls.
 */
class Blink_PG_Payment_Elements {

	/**
	 * Attribute that holds a wallet's arguments, as a JSON list of strings.
	 */
	const WALLET_ARGS_ATTRIBUTE = 'data-blink-wallet-args';

	/**
	 * The elements the plugin shows. Any other element Blink sends is dropped.
	 */
	const ELEMENTS = array( 'ccElement', 'ddElement', 'obElement', 'gpElement', 'apElement' );

	/**
	 * Clean every element of a payment intent. Safe to run again on its own output.
	 *
	 * @param mixed $elements HTML from the API, keyed by element name such as ccElement.
	 * @return array Clean HTML with the same keys. A wallet whose arguments can't be read is empty.
	 */
	public static function sanitize( $elements ) {
		$clean = array();
		if ( ! is_array( $elements ) ) {
			return $clean;
		}

		foreach ( $elements as $key => $html ) {
			if ( ! in_array( $key, self::ELEMENTS, true ) || ! is_string( $html ) ) {
				continue;
			}
			if ( 'gpElement' === $key ) {
				$html = self::keep_google_pay_args( $html );
			} elseif ( 'apElement' === $key ) {
				$html = self::keep_apple_pay_args( $html );
			}
			$clean[ $key ] = wp_kses( self::remove_scripts( $html ), self::allowed_html() );
		}

		return $clean;
	}

	/**
	 * HTML tags and attributes allowed in the payment elements.
	 *
	 * @return array Allowed HTML for wp_kses().
	 */
	public static function allowed_html() {
		return array(
			'div'              => array(
				'class'                     => true,
				'id'                        => true,
				'style'                     => true,
				self::WALLET_ARGS_ATTRIBUTE => true,
			),
			'label'            => array(
				'class' => true,
				'for'   => true,
			),
			'input'            => array(
				'type'                      => true,
				'name'                      => true,
				'value'                     => true,
				'id'                        => true,
				'class'                     => true,
				'placeholder'               => true,
				'autocomplete'              => true,
				'disabled'                  => true,
				'readonly'                  => true,
				'required'                  => true,
				'style'                     => true,
				'data-hostedfield'          => true,
				'data-hostedfield-type'     => true,
				'data-hostedfield-tokenise' => true,
				'data-validation-message'   => true,
			),
			'apple-pay-button' => array(
				'buttonstyle'               => true,
				'type'                      => true,
				'id'                        => true,
				'locale'                    => true,
				self::WALLET_ARGS_ATTRIBUTE => true,
			),
		);
	}

	/**
	 * Move Google Pay's arguments from the script's onload to its container.
	 *
	 * @param string $html Google Pay element.
	 * @return string The element, or an empty string when there are no usable arguments.
	 */
	private static function keep_google_pay_args( $html ) {
		$args = null;
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( null === $args && $tags->next_tag( 'script' ) ) {
			$args = self::parse_call( $tags->get_attribute( 'onload' ), 'onGooglePayLoaded' );
		}

		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'div' ) ) {
			if ( 'blinkGooglePay' === $tags->get_attribute( 'id' ) ) {
				return self::set_wallet_args( $tags, $args );
			}
		}

		return '';
	}

	/**
	 * Move Apple Pay's arguments from the button's onclick to a data attribute.
	 *
	 * @param string $html Apple Pay element.
	 * @return string The element, or an empty string when there are no usable arguments.
	 */
	private static function keep_apple_pay_args( $html ) {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'apple-pay-button' ) ) {
			if ( 'apple-pay-btn' === $tags->get_attribute( 'id' ) ) {
				$args = self::parse_call( $tags->get_attribute( 'onclick' ), 'onApplePayButtonClicked' );
				if ( null !== $args ) {
					// The last argument is the Blink URL that Apple Pay's merchant check is sent to.
					$args[7] = esc_url_raw( $args[7], array( 'https', 'http' ) );
					$args    = '' === $args[7] ? null : $args;
				}
				return self::set_wallet_args( $tags, $args );
			}
		}

		return '';
	}

	/**
	 * Store a wallet's arguments on the current tag.
	 *
	 * @param WP_HTML_Tag_Processor $tags Processor stopped at the tag that holds the arguments.
	 * @param array|null            $args Arguments, or null when the API's call could not be read.
	 * @return string The element, or an empty string when it has no arguments.
	 */
	private static function set_wallet_args( $tags, $args ) {
		if ( null !== $args ) {
			$tags->set_attribute( self::WALLET_ARGS_ATTRIBUTE, (string) wp_json_encode( $args ) );
			return $tags->get_updated_html();
		}

		// HTML that was already cleaned has the arguments but no call.
		if ( is_string( $tags->get_attribute( self::WALLET_ARGS_ATTRIBUTE ) ) ) {
			return $tags->get_updated_html();
		}

		Blink_PG_Logger::log( 'payment elements: wallet left out, its settings could not be read', array( 'element' => $tags->get_attribute( 'id' ) ) );
		return '';
	}

	/**
	 * Read the arguments of a JavaScript call such as onGooglePayLoaded('TEST','123',...).
	 *
	 * Both wallet calls have eight arguments, each in single quotes. Blink does not
	 * escape them, so the text is split at the quotes and commas between arguments:
	 * a business name with an apostrophe is then still read correctly.
	 *
	 * @param mixed  $code          Attribute value.
	 * @param string $function_name Function the attribute must call.
	 * @return string[]|null The arguments, or null when the code is anything else.
	 */
	private static function parse_call( $code, $function_name ) {
		if ( ! is_string( $code ) || ! preg_match( '/^\s*' . $function_name . '\s*\(\s*\'(.*)\'\s*\)\s*;?\s*$/s', $code, $matches ) ) {
			return null;
		}

		$args = preg_split( '/\'\s*,\s*\'/', $matches[1] );
		if ( ! is_array( $args ) || 8 !== count( $args ) ) {
			return null;
		}

		return array_map( 'sanitize_text_field', array_map( 'stripslashes', $args ) );
	}

	/**
	 * Remove script elements with their content, which wp_kses() would leave as text.
	 *
	 * @param string $html Payment element.
	 * @return string
	 */
	private static function remove_scripts( $html ) {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'script' ) ) {
			// An attribute value can contain ">", which would end the match below too early.
			foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
				$tags->remove_attribute( $name );
			}
		}

		return (string) preg_replace( '#<script\b[^>]*>.*?</script\s*>#is', '', $tags->get_updated_html() );
	}
}
