<?php
/**
 * Takes payments for Blink orders.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}


/**
 * Sends Direct card, wallet, direct debit and open banking payments to Blink, and creates Hosted Paylinks.
 */
class Blink_PG_Payment_Handler {

	/**
	 * The gateway this handler belongs to.
	 *
	 * @var Blink_PG_Payment_Gateway
	 */
	protected $gateway;

	/**
	 * Access token data for the current payment.
	 *
	 * @var array
	 */
	protected $token;

	/**
	 * Payment intent data for the current payment.
	 *
	 * @var array|null
	 */
	protected $intent;

	/**
	 * Set up the handler for a gateway.
	 *
	 * @param Blink_PG_Payment_Gateway $gateway The Blink gateway.
	 */
	public function __construct( $gateway ) {
		$this->gateway = $gateway;
	}

	/**
	 * Create an open banking payment and return where to send the customer.
	 *
	 * @param WC_Order $order   WooCommerce order.
	 * @param array    $request Checkout request data.
	 * @return array Keys success, redirect_url and error; empty if the request failed.
	 */
	public function blink_process_open_banking( $order, $request ) {
		Blink_PG_Logger::log( 'process_open_banking called', array( 'order_id' => $order->get_id() ) );
		$order_id   = $order->get_id();
		$return_arr = array(
			'success'      => false,
			'redirect_url' => false,
			'error'        => false,
		);

		if ( ! empty( $this->token['access_token'] ) && ! empty( $this->intent['payment_intent'] ) ) {
			$request      = blink_pg_get_checkout_request( $request );
			$request_data = array(
				'merchant_id'       => $this->intent['merchant_id'],
				'payment_intent'    => $this->intent['payment_intent'],
				'user_name'         => ! empty( $request['customer_name'] ) ? $request['customer_name'] : $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
				'user_email'        => ! empty( $request['customer_email'] ) ? $request['customer_email'] : $order->get_billing_email(),
				'customer_address'  => ! empty( $request['customer_address'] ) ? $request['customer_address'] : $order->get_billing_address_1() . ', ' . $order->get_billing_address_2(),
				'customer_postcode' => ! empty( $request['customer_postcode'] ) ? $request['customer_postcode'] : $order->get_billing_postcode(),
				'merchant_data'     => blink_pg_get_payment_information( $order_id ),
			);
			$url          = $this->gateway->host_url . '/pay/v1/openbankings';
			Blink_PG_Logger::log( 'blink_process_open_banking() POST openbankings', $request_data );
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => Blink_PG_Payment_Utils::API_TIMEOUT,
					'method'  => 'POST',
					'headers' => array(
						'Authorization'   => 'Bearer ' . $this->token['access_token'],
						'user-agent'      => ! empty( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
						'accept'          => ! empty( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '',
						'accept-encoding' => 'gzip, deflate, br',
						'accept-charset'  => 'charset=utf-8',
					),
					'body'    => $request_data,
				)
			);
			Blink_PG_Logger::log( 'blink_process_open_banking() POST openbankings', Blink_PG_Logger::http_response_context( $response ) );

			if ( is_wp_error( $response ) ) {
				return array();
			}

			$api_body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$return_arr['success'] = true;
				if ( ! empty( $api_body['url'] ) ) {
					$return_arr['redirect_url'] = $api_body['url'];
				} elseif ( ! empty( $api_body['redirect_url'] ) ) {
					$return_arr['redirect_url'] = $api_body['redirect_url'];
				}
				Blink_PG_Logger::log( 'process_open_banking success', array( 'redirect_url' => $return_arr['redirect_url'] ) );
			}
			if ( ! empty( $api_body['error'] ) ) {
				$error                 = ! empty( $api_body['error_response'] ) ? $api_body['error_response'] : $api_body['error'];
				$return_arr['success'] = false;
				$return_arr['error']   = $error;
				Blink_PG_Logger::log( 'process_open_banking error', array( 'error' => $error ) );
			}
		}

		return $return_arr;
	}

	/**
	 * Create a direct debit payment and return where to send the customer.
	 *
	 * @param WC_Order $order   WooCommerce order.
	 * @param array    $request Checkout request data.
	 * @return array Keys success, redirect_url and error; empty if the request failed.
	 */
	public function blink_process_direct_debit( $order, $request ) {
		Blink_PG_Logger::log( 'process_direct_debit called', array( 'order_id' => $order->get_id() ) );
		$order_id   = $order->get_id();
		$return_arr = array(
			'success'      => false,
			'redirect_url' => false,
			'error'        => false,
		);

		$request    = blink_pg_get_checkout_request( $request );
		$bank_error = blink_pg_get_bank_details_error(
			isset( $request['branch_code'] ) ? $request['branch_code'] : '',
			isset( $request['account_number'] ) ? $request['account_number'] : ''
		);
		if ( '' !== $bank_error ) {
			// blink_validate_fields() normally stops the checkout first; this keeps bad details from reaching Blink.
			Blink_PG_Logger::log( 'process_direct_debit error: invalid bank details', array( 'order_id' => $order_id ) );
			$return_arr['error'] = $bank_error;
			return $return_arr;
		}

		if ( ! empty( $this->token['access_token'] ) && ! empty( $this->intent['payment_intent'] ) ) {
			$request_data = array(
				'payment_intent'      => $this->intent['payment_intent'],
				'given_name'          => ! empty( $request['given_name'] ) ? $request['given_name'] : $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
				'family_name'         => isset( $request['family_name'] ) ? $request['family_name'] : '',
				'company_name'        => isset( $request['company_name'] ) ? $request['company_name'] : '',
				'email'               => ! empty( $request['email'] ) ? $request['email'] : $order->get_billing_email(),
				'country_code'        => get_woocommerce_currency(),
				'account_holder_name' => isset( $request['account_holder_name'] ) ? $request['account_holder_name'] : '',
				'branch_code'         => isset( $request['branch_code'] ) ? $request['branch_code'] : '',
				'account_number'      => isset( $request['account_number'] ) ? $request['account_number'] : '',
				'customer_address'    => ! empty( $request['customer_address'] ) ? $request['customer_address'] : $order->get_billing_address_1() . ', ' . $order->get_billing_address_2(),
				'customer_postcode'   => ! empty( $request['customer_postcode'] ) ? $request['customer_postcode'] : $order->get_billing_postcode(),
				'merchant_data'       => blink_pg_get_payment_information( $order_id ),
			);
			$url          = $this->gateway->host_url . '/pay/v1/directdebits';
			Blink_PG_Logger::log( 'blink_process_direct_debit() POST directdebits', $request_data );
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => Blink_PG_Payment_Utils::API_TIMEOUT,
					'method'  => 'POST',
					'headers' => array(
						'Authorization'   => 'Bearer ' . $this->token['access_token'],
						'user-agent'      => ! empty( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
						'accept'          => ! empty( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '',
						'accept-encoding' => 'gzip, deflate, br',
						'accept-charset'  => 'charset=utf-8',
					),
					'body'    => $request_data,
				)
			);
			Blink_PG_Logger::log( 'blink_process_direct_debit() POST directdebits', Blink_PG_Logger::http_response_context( $response ) );

			if ( is_wp_error( $response ) ) {
				return array();
			}

			$api_body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$return_arr['success'] = true;
				if ( ! empty( $api_body['url'] ) ) {
					$return_arr['redirect_url'] = $api_body['url'];
				}
				Blink_PG_Logger::log( 'process_direct_debit success', array( 'redirect_url' => $return_arr['redirect_url'] ) );
			}
			if ( ! empty( $api_body['error'] ) ) {
				$error                 = ! empty( $api_body['error_response'] ) ? $api_body['error_response'] : $api_body['error'];
				$return_arr['success'] = false;
				$return_arr['error']   = $error;
				Blink_PG_Logger::log( 'process_direct_debit error', array( 'error' => $error ) );
			}
		}

		return $return_arr;
	}

	/**
	 * Send a card, Google Pay or Apple Pay payment and return where to send the customer, including the 3-D Secure challenge.
	 *
	 * @param WC_Order $order    WooCommerce order.
	 * @param array    $request  Checkout request data, including the payment token.
	 * @param string   $endpoint Blink pay endpoint: creditcards, googlepay or applepay.
	 * @return array Keys success, redirect_url and error; empty if the request failed.
	 */
	public function blink_process_credit_card( $order, $request, $endpoint = 'creditcards' ) {
		Blink_PG_Logger::log(
			'process_credit_card called',
			array(
				'order_id' => $order->get_id(),
				'endpoint' => $endpoint,
			)
		);
		$cart_amount = null;

		if ( WC()->cart && method_exists( WC()->cart, 'get_total' ) ) {
			$cart_amount = WC()->cart->get_total( 'raw' );
		}

		$amount = ! empty( $order ) ? $order->get_total() : $cart_amount;

		if ( empty( $amount ) ) {
				Blink_PG_Logger::log( 'process_credit_card: empty amount' );
				return array(
					'success'      => false,
					'redirect_url' => false,
					'error'        => 'Invalid order.',
				);
		}

		$return_arr = array(
			'success'      => false,
			'redirect_url' => false,
			'error'        => false,
		);

		if ( ! empty( $request['paymenttoken'] ) ) {
			$request['paymentToken'] = $request['paymenttoken'];
		}
		// The token was sanitised by blink_handle_payment(); the other fields are sanitised here.
		$payment_token = isset( $request['paymentToken'] ) ? $request['paymentToken'] : '';
		$request       = blink_pg_get_checkout_request( $request );

		if ( empty( $payment_token ) ) {
			Blink_PG_Logger::log( 'process_credit_card: missing payment token' );
			return array(
				'success'      => false,
				'redirect_url' => false,
				'error'        => __( 'Invalid Payment Token!', 'blink-payment-gateway-for-woocommerce' ),
			);
		}

		$order_id = $order->get_id();
		if ( ! empty( $this->token['access_token'] ) && ! empty( $this->intent['payment_intent'] ) ) {
			// Determine transaction type based on preauthorization setting.
			$transaction_type = $this->gateway->preauthorize_payments ? 'PREAUTH' : 'SALE';

			$request_data = array(
				'resource'           => $endpoint,
				'payment_intent'     => $this->intent['payment_intent'],
				'paymentToken'       => $payment_token,
				'type'               => isset( $request['type'] ) ? $request['type'] : '',
				'transaction_type'   => $transaction_type,
				'raw_amount'         => $amount,
				'customer_email'     => ! empty( $request['customer_email'] ) ? $request['customer_email'] : $order->get_billing_email(),
				'customer_name'      => ! empty( $request['customer_name'] ) ? $request['customer_name'] : $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
				'customer_address'   => ! empty( $request['customer_address'] ) ? $request['customer_address'] : $order->get_billing_address_1() . ', ' . $order->get_billing_address_2(),
				'customer_postcode'  => ! empty( $request['customer_postcode'] ) ? $request['customer_postcode'] : $order->get_billing_postcode(),
				'transaction_unique' => 'WC-' . $order_id,
				'merchant_data'      => blink_pg_get_payment_information( $order_id ),
			);

			foreach ( array( 'device_timezone', 'device_capabilities', 'device_accept_language', 'device_screen_resolution' ) as $device_field ) {
				$request_data[ $device_field ] = isset( $request[ $device_field ] ) ? $request[ $device_field ] : '';
			}

			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$ip = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) )[0];
			} else {
				$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			}

			$request_data['remote_address']    = $ip;
			$request_data['device_ip_address'] = $ip;

			$url = $this->gateway->host_url . '/pay/v1/' . $endpoint;
			Blink_PG_Logger::log( 'blink_process_credit_card() POST ' . $endpoint, $request_data );
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => Blink_PG_Payment_Utils::API_TIMEOUT,
					'method'  => 'POST',
					'headers' => array(
						'Authorization'   => 'Bearer ' . $this->token['access_token'],
						'user-agent'      => ! empty( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
						'accept'          => ! empty( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '',
						'accept-encoding' => 'gzip, deflate, br',
						'accept-charset'  => 'charset=utf-8',
					),
					'body'    => $request_data,
				)
			);
			Blink_PG_Logger::log( 'blink_process_credit_card() POST ' . $endpoint, Blink_PG_Logger::http_response_context( $response ) );

			if ( is_wp_error( $response ) ) {
				return array();
			}

			$api_body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$return_arr['success'] = true;

				if ( isset( $api_body['acsform'] ) ) {
					$threeds_form = Blink_PG_3D_Secure::parse_acs_form( $api_body['acsform'] );
					if ( null === $threeds_form ) {
						Blink_PG_Logger::log( 'process_credit_card error: no usable 3DS form in the response', array( 'order_id' => $order_id ) );
						$return_arr['success'] = false;
						$return_arr['error']   = __( 'Your bank\'s security check could not be started. Please try again or use another card.', 'blink-payment-gateway-for-woocommerce' );
						return $return_arr;
					}
					set_transient( 'blink_pg_3d_process_' . $order_id, $threeds_form, 300 );
					$nonce = wp_generate_uuid4();
					set_transient( 'blink_pg_3d_challenge_token_' . $order_id, $nonce, 300 );
					$return_arr['redirect_url'] = blink_pg_get_3ds_challenge_url( $order_id, $nonce );
				} elseif ( isset( $api_body['url'] ) ) {
					$return_arr['redirect_url'] = $api_body['url'];
				}
					Blink_PG_Logger::log( 'process_credit_card success', array( 'redirect_url' => $return_arr['redirect_url'] ) );
			} elseif ( isset( $api_body['url'] ) ) {
					$return_arr['redirect_url'] = $api_body['url'];
			}
			if ( ! empty( $api_body['error'] ) ) {
				$error                 = ! empty( $api_body['error_response'] ) ? $api_body['error_response'] : $api_body['error'];
				$return_arr['success'] = false;
				$return_arr['error']   = $error;
				Blink_PG_Logger::log( 'process_credit_card error', array( 'error' => $error ) );
			}
		}

		return $return_arr;
	}

	/**
	 * Take payment for an order with the payment method the customer chose, or hand it to the Hosted flow.
	 *
	 * @param int $order_id Order ID.
	 * @return array|null Result and redirect URL for WooCommerce, or null on the order-pay page when there is no intent or token.
	 */
	public function blink_handle_payment( $order_id ) {

		Blink_PG_Logger::log( 'handle_payment called', array( 'order_id' => $order_id ) );
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			Blink_PG_Logger::log( 'handle_payment error: invalid order', array( 'order_id' => $order_id ) );
			return blink_pg_error_payment_process( __( 'Invalid order.', 'blink-payment-gateway-for-woocommerce' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- WooCommerce verified the checkout nonce (woocommerce-process_checkout, woocommerce-pay or the Store API nonce) before calling the gateway.
		$request     = blink_pg_get_posted_checkout_request();
		$order_total = (float) $order->get_total();
		if ( $order_total <= 0 ) {
			Blink_PG_Logger::log( 'handle_payment zero total order', array( 'order_id' => $order_id ) );
			return array(
				'result'   => 'success',
				'redirect' => $this->gateway->blink_get_return_url( $order ),
			);
		}

		$intent_id   = ! empty( $request['intent_id'] ) ? $request['intent_id'] : '';
		$this->token = $this->gateway->utils->blink_set_tokens( $intent_id );
		$order->add_meta_data( '_blink_intent_id', $intent_id );
		$order->save();
		if ( method_exists( $this->gateway, 'blink_is_hosted' ) && $this->gateway->blink_is_hosted() ) {
			if ( empty( $this->token['access_token'] ) ) {
				Blink_PG_Logger::log( 'handle_payment error: no access token for the hosted payment', array( 'order_id' => $order_id ) );
				return blink_pg_error_payment_process( __( 'We could not reach the payment provider. Please try again in a moment.', 'blink-payment-gateway-for-woocommerce' ) );
			}
			return $this->blink_handle_hosted_payment( $order, $request );
		}

		$this->intent = $this->gateway->utils->blink_set_intents( $request, $order );

		if ( empty( $this->intent ) || empty( $this->token ) ) {
			if ( is_wc_endpoint_url( 'order-pay' ) ) {
				return;
			}
			Blink_PG_Logger::log( 'handle_payment error: missing intent or token' );
			return blink_pg_error_payment_process( __( 'Missing intent or token', 'blink-payment-gateway-for-woocommerce' ) );
		}

		$payment_by = isset( $request['payment_by'] ) ? $request['payment_by'] : '';

		// Apple Pay expects paymentData as JSON text; Google Pay and card tokens are
		// sent decoded. The classic and order-pay forms post paymentToken, slashed
		// like all of $_POST. The block checkout's Store API puts its payment data in
		// $_POST unslashed and with lowercase keys, so that token is paymenttoken and
		// unslashing it would break the escaped JSON inside a Google Pay token.
		$as_json_text = ( 'apple-pay' === $payment_by );
		if ( ! empty( $_POST['paymentToken'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by blink_pg_sanitize_payment_token().
			$request['paymentToken'] = blink_pg_sanitize_payment_token( wp_unslash( $_POST['paymentToken'] ), $as_json_text );
		}
		if ( ! empty( $_POST['paymenttoken'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Store API data is not slashed (see above). Sanitised by blink_pg_sanitize_payment_token().
			$request['paymenttoken'] = blink_pg_sanitize_payment_token( $_POST['paymenttoken'], $as_json_text );
		}

		$supported_methods = array();
		if ( ! empty( $this->gateway->payment_methods ) && is_array( $this->gateway->payment_methods ) ) {
			$supported_methods = $this->gateway->payment_methods;
		}
		if ( in_array( 'credit-card', $supported_methods, true ) ) {
			$supported_methods[] = 'google-pay';
			$supported_methods[] = 'apple-pay';
		}
		$supported_methods = array_unique( $supported_methods );

		if ( empty( $payment_by ) ) {
			Blink_PG_Logger::log( 'handle_payment error: missing payment_by', array( 'order_id' => $order_id ) );
			return blink_pg_error_payment_process( __( 'Unable to determine Blink payment method.', 'blink-payment-gateway-for-woocommerce' ) );
		}

		if ( empty( $supported_methods ) || ! in_array( $payment_by, $supported_methods, true ) ) {
			Blink_PG_Logger::log(
				'handle_payment error: unsupported payment_by',
				array(
					'order_id'   => $order_id,
					'payment_by' => $payment_by,
				)
			);
			return blink_pg_error_payment_process( __( 'Unsupported Blink payment method.', 'blink-payment-gateway-for-woocommerce' ) );
		}

		$response = null;

		switch ( $payment_by ) {
			case 'credit-card':
				if ( isset( $_REQUEST['credit-card-data'] ) && is_string( $_REQUEST['credit-card-data'] ) ) {
					// The card form's fields, serialised by checkout.js / order-pay.js.
					parse_str( sanitize_text_field( wp_unslash( $_REQUEST['credit-card-data'] ) ), $parsed_data );
					$card_fields = blink_pg_get_checkout_request( $parsed_data );
					foreach ( array( 'paymentToken', 'paymenttoken' ) as $token_key ) {
						if ( isset( $parsed_data[ $token_key ] ) && is_scalar( $parsed_data[ $token_key ] ) ) {
							// The hosted-fields card token is plain text, so it is not decoded.
							$card_fields[ $token_key ] = sanitize_text_field( (string) $parsed_data[ $token_key ] );
						}
					}
					// The name and email posted with the checkout form win over the copies
					// in credit-card-data.
					unset( $card_fields['customer_name'], $card_fields['customer_email'] );
					$request = array_merge( $request, $card_fields );
				}
				$response = $this->blink_process_credit_card( $order, $request );
				break;
			case 'google-pay':
				$response = $this->blink_process_credit_card( $order, $request, 'googlepay' );
				break;
			case 'apple-pay':
				$response = $this->blink_process_credit_card( $order, $request, 'applepay' );
				break;
			case 'direct-debit':
				$response = $this->blink_process_direct_debit( $order, $request );
				break;
			case 'open-banking':
				$response = $this->blink_process_open_banking( $order, $request );
				break;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

		if ( ! is_array( $response ) || ! array_key_exists( 'success', $response ) ) {
			Blink_PG_Logger::log( 'handle_payment failed: invalid processor response', array( 'payment_by' => $payment_by ) );
			$this->gateway->utils->blink_destroy_session_tokens( $intent_id );
			return blink_pg_error_payment_process( __( 'Unable to complete Blink payment. Please try again.', 'blink-payment-gateway-for-woocommerce' ) );
		}

		if ( ! $response['success'] ) {
			Blink_PG_Logger::log( 'handle_payment failed', array( 'error' => $response['error'] ) );
			$this->gateway->utils->blink_destroy_session_tokens( $intent_id );
			return blink_pg_error_payment_process( ! empty( $response['error'] ) ? $response['error'] : __( 'Unable to complete Blink payment. Please try again.', 'blink-payment-gateway-for-woocommerce' ) );
		}

		Blink_PG_Logger::log( 'handle_payment success', array( 'redirect' => $response['redirect_url'] ) );
		return array(
			'result'   => 'success',
			'redirect' => $response['redirect_url'],
		);
	}

	/**
	 * Handle hosted payment (paylink API).
	 *
	 * @param WC_Order $order   WooCommerce order.
	 * @param array    $request Checkout request data. Not used.
	 * @return array Result and redirect URL for WooCommerce.
	 */
	public function blink_handle_hosted_payment( $order, $request ) {
		Blink_PG_Logger::log( 'handle_hosted_payment called', array( 'order_id' => $order->get_id() ) );
		$order_id = $order->get_id();
		// Before any call to Blink, while the loaded order is still current: run
		// later, a status change from a webhook in the meantime could be overwritten.
		$this->blink_start_hosted_attempt( $order );

		// Prepare paylink API data.
		$payment_methods = array();
		if ( isset( $this->gateway->payment_methods ) && is_array( $this->gateway->payment_methods ) ) {
			$payment_methods = $this->gateway->payment_methods;
		} else {
			$payment_methods = array( 'credit-card' );
		}

		$amount        = (float) $order->get_total();
		$customer_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();

		// Determine transaction type based on preauthorization setting.
		$transaction_type = $this->gateway->preauthorize_payments ? 'PREAUTH' : 'SALE';

		$paylink_data = array(
			'payment_method'     => $payment_methods,
			'transaction_type'   => $transaction_type,
			'full_name'          => $customer_name,
			'email'              => $order->get_billing_email(),
			'transaction_unique' => 'WC-' . $order_id,
			'is_decide_amount'   => false,
			'amount'             => $amount,
			'address'            => blink_pg_get_full_address( $order ),
			'postcode'           => $order->get_billing_postcode(),
			'notes'              => 'WooCommerce Order #' . $order_id,
			'currency'           => get_woocommerce_currency(),
			'redirect_url'       => $this->gateway->blink_get_return_url( $order ),
			'notification_url'   => WC()->api_request_url( 'blink_gateway' ),
		);

		// A Hosted order keeps one Paylink across attempts: Blink keeps a declined
		// Paylink payable, so the customer goes back to it rather than to a new one.
		$check = $this->gateway->transaction_handler->blink_check_hosted_paylinks( $order );
		if ( 'unavailable' === $check['result'] ) {
			// An earlier Paylink may already be paid, so a new one could take a second payment.
			return blink_pg_error_payment_process( __( 'We could not reach the payment provider. Please try again in a moment.', 'blink-payment-gateway-for-woocommerce' ) );
		}
		if ( 'paid' === $check['result'] ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->gateway->blink_get_return_url( $order ),
			);
		}
		if ( 'mismatch' === $check['result'] ) {
			return blink_pg_error_payment_process( __( 'We received a payment that does not match this order. Please contact us rather than paying again.', 'blink-payment-gateway-for-woocommerce' ) );
		}
		if ( null !== $check['payable'] && $this->blink_paylink_fits_attempt( $check['payable'], $paylink_data ) ) {
			Blink_PG_Logger::log(
				'handle_hosted_payment reusing Paylink',
				array(
					'order_id'   => $order_id,
					'paylink_id' => $check['payable']['id'],
				)
			);
			return array(
				'result'   => 'success',
				'redirect' => $check['payable']['paylink_url'],
			);
		}

		$url = $this->gateway->host_url . '/paylink/v1/paylinks';
		Blink_PG_Logger::log( 'handle_hosted_payment() POST paylinks', $paylink_data );
		$response = wp_remote_post(
			$url,
			array(
				'method'  => 'POST',
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->token['access_token'],
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $paylink_data ),
				'timeout' => 30,
			)
		);
		Blink_PG_Logger::log( 'handle_hosted_payment() POST paylinks', Blink_PG_Logger::http_response_context( $response ) );

		if ( is_wp_error( $response ) ) {
			return blink_pg_error_payment_process( $response->get_error_message() );
		}

		$api_body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( isset( $api_body['paylink_url'] ) ) {
			// Webhooks are verified against the Paylinks this order created.
			if ( ! empty( $api_body['id'] ) && is_scalar( $api_body['id'] ) ) {
				$order->add_meta_data( '_blink_paylink_id', sanitize_text_field( (string) $api_body['id'] ) );
				$order->save();
			}
			Blink_PG_Logger::log( 'handle_hosted_payment success', array( 'redirect' => $api_body['paylink_url'] ) );
			return array(
				'result'   => 'success',
				'redirect' => $api_body['paylink_url'],
			);
		} else {
			$error = ! empty( $api_body['error'] ) ? $api_body['error'] : $api_body;
			Blink_PG_Logger::log( 'handle_hosted_payment error', array( 'error' => $error ) );
			return blink_pg_error_payment_process( $error );
		}
	}

	/**
	 * Whether a still-payable Paylink can be reused for this attempt: it must take
	 * the amount, currency and transaction type a new Paylink would be created with.
	 *
	 * @param array $paylink      The Paylink as Blink returns it.
	 * @param array $paylink_data What a new Paylink would be created with.
	 * @return bool
	 */
	private function blink_paylink_fits_attempt( $paylink, $paylink_data ) {
		$amount   = isset( $paylink['amount'] ) && is_numeric( $paylink['amount'] ) ? (int) round( (float) $paylink['amount'] * 100 ) : null;
		$currency = isset( $paylink['currency'] ) && is_scalar( $paylink['currency'] ) ? strtoupper( (string) $paylink['currency'] ) : '';
		$type     = isset( $paylink['transaction_type'] ) && is_scalar( $paylink['transaction_type'] ) ? strtolower( (string) $paylink['transaction_type'] ) : '';
		return ! empty( $paylink['paylink_url'] ) && is_string( $paylink['paylink_url'] )
			&& (int) round( (float) $paylink_data['amount'] * 100 ) === $amount
			&& strtoupper( (string) $paylink_data['currency'] ) === $currency
			&& strtolower( $paylink_data['transaction_type'] ) === $type;
	}

	/**
	 * Start a Hosted attempt: an order Failed by an earlier decline (before declines
	 * stopped failing Hosted orders) returns to Pending, and the previous attempt's
	 * decline state is cleared.
	 *
	 * @param WC_Order $order WooCommerce order.
	 */
	private function blink_start_hosted_attempt( $order ) {
		if ( $order->has_status( 'failed' ) ) {
			$order->update_status( 'pending', __( 'Blink: new payment attempt started.', 'blink-payment-gateway-for-woocommerce' ) );
		}
		$order->delete_meta_data( '_blink_payment_message' );
		$order->delete_meta_data( '_blink_res_expired' );
		$order->save();
	}
}
