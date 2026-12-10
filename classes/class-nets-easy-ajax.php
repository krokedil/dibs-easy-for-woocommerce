<?php
/**
 * Ajax class
 *
 * @package DIBS_Easy/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Ajax class.
 */
class Nets_Easy_Ajax extends WC_AJAX {

	/**
	 * $private_key. Nets private key.
	 *
	 * @var string
	 */
	public $private_key;

	/**
	 * Hook in ajax handlers.
	 *
	 * @return void
	 */
	public static function init() {
		self::add_ajax_events();
	}

	/**
	 * Hook in methods - uses WordPress ajax handlers (admin-ajax).
	 *
	 * @return void
	 */
	public static function add_ajax_events() {
		$ajax_events = array(
			'customer_address_updated' => true,
			'get_order_data'           => true,
			'change_payment_method'    => true,
			'dibs_easy_wc_log_js'      => true,
		);
		foreach ( $ajax_events as $ajax_event => $nopriv ) {
			add_action( 'wp_ajax_woocommerce_' . $ajax_event, array( __CLASS__, $ajax_event ) );
			if ( $nopriv ) {
				add_action( 'wp_ajax_nopriv_woocommerce_' . $ajax_event, array( __CLASS__, $ajax_event ) );
				// WC AJAX can be used for frontend ajax requests.
				add_action( 'wc_ajax_' . $ajax_event, array( __CLASS__, $ajax_event ) );
			}
		}
	}

	/**
	 * Customer address updated - triggered when address-changed event is fired
	 *
	 * @return void
	 */
	public static function customer_address_updated() {

		$nonce = isset( $_POST['nonce'] ) ? sanitize_key( $_POST['nonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, 'nets_checkout' ) ) {
			wp_send_json_error( 'bad_nonce' );
			exit;
		}

		$update_needed      = 'no';
		$must_login         = 'no';
		$must_login_message = apply_filters( 'woocommerce_registration_error_email_exists', __( 'An account is already registered with your email address. Please log in.', 'woocommerce' ) ); //phpcs:ignore

		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		// Get customer data from Nets.
		$address   = filter_input( INPUT_POST, 'address', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );
		$country   = strlen( $address['countryCode'] ) > 2 ? dibs_get_iso_2_country( $address['countryCode'] ) : sanitize_text_field( $address['countryCode'] ); // Country code returned with 2 letters from ApplePay.
		$post_code = $address['postalCode'];

		// If customer is not logged in and this is a subscription purchase - get customer email from DIBS.
		if ( ( ! is_user_logged_in() && Nets_Easy_Subscriptions::cart_has_subscription() ) || ( 'no' === get_option( 'woocommerce_enable_guest_checkout' ) ) ) {
			$payment_id = WC()->session->get( 'dibs_payment_id' );
			if ( empty( $payment_id ) ) {
				wp_send_json_error( 'Failed to update customer address. Payment ID missing.' );
			}

			$response = Nets_Easy()->api->get_nets_easy_order( $payment_id );
			if ( ! is_wp_error( $response ) ) {
				$email = $response['payment']['consumer']['privatePerson']['email'];
				if ( email_exists( $email ) ) {
					// Email exist in a user account, customer must login.
					$must_login = 'yes';
				}
			}
		}

		if ( $country ) {
			// If country is changed then we need to trigger an cart update in the DIBS Easy Checkout.
			if ( WC()->customer->get_billing_country() !== $country ) {
				$update_needed = 'yes';
			}

			// If country is changed then we need to trigger an cart update in the DIBS Easy Checkout.
			if ( WC()->customer->get_shipping_postcode() !== $post_code ) {
				$update_needed = 'yes';
			}

			// Set customer data in Woo.
			WC()->customer->set_billing_country( $country );
			WC()->customer->set_shipping_country( $country );
			WC()->customer->set_billing_postcode( $post_code );
			WC()->customer->set_shipping_postcode( $post_code );
			WC()->customer->save();

			WC()->cart->calculate_totals();

			$items      = Nets_Easy_Cart_Helper::get_items();
			$cart_total = Nets_Easy_Order_Helper::get_order_total( $items );

		}
		$response = array(
			'updateNeeded'     => $update_needed,
			'country'          => $country,
			'postCode'         => $post_code,
			'mustLogin'        => $must_login,
			'mustLoginMessage' => $must_login_message,
			'cart_total'       => $cart_total,
		);
		wp_send_json_success( $response );
	}

	/**
	 * Whether the Nexi payment has an email for the consumer type the checkout will use.
	 *
	 * @param array $response The Nexi payment response.
	 * @return bool
	 */
	private static function has_consumer_email( $response ) {
		$consumer = $response['payment']['consumer'] ?? array();

		$email = ! empty( $consumer['company']['name'] ) ? ( $consumer['company']['contactDetails']['email'] ?? '' ) : ( $consumer['privatePerson']['email'] ?? '' );

		return ! empty( $email );
	}

	/**
	 * Get Nets order data, right before WC form is submitted in checkout.
	 *
	 * @return void
	 * @throws Exception When query validation fails.
	 */
	public static function get_order_data() {

		$nonce = isset( $_POST['nonce'] ) ? sanitize_key( $_POST['nonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, 'nets_checkout' ) ) {
			wp_send_json_error( 'bad_nonce' );
			exit;
		}

		if ( ! defined( 'WOOCOMMERCE_CHECKOUT' ) ) {
			define( 'WOOCOMMERCE_CHECKOUT', true );
		}

		$payment_id = filter_input( INPUT_POST, 'paymentId', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		if ( empty( $payment_id ) ) {
			wp_send_json_error( 'Failed to get the Nexi order data. Payment ID missing.' );
		}

		$payment_id_session = WC()->session->get( 'dibs_payment_id' );

		if ( $payment_id !== $payment_id_session ) {
			Nets_Easy_Logger::log( sprintf( '[AJAX]: Payment ID used in checkout (%s) not the same as the one stored in WC session (%s).', $payment_id, $payment_id_session ) );
			wp_send_json_error( 'Failed to get the Nexi order data. Payment ID does not match the session.' );
		}

		// Prevent duplicate orders if payment complete event is triggered twice or if order already exist in Woo (via webhook).
		$query          = new WC_Order_Query(
			array(
				'limit'          => - 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'ids',
				'payment_method' => 'dibs_easy',
				'date_created'   => '>' . ( time() - DAY_IN_SECONDS ),
			)
		);
		$orders         = $query->get_orders();
		$order_id_match = null;
		foreach ( $orders as $order_id ) {
			$order            = wc_get_order( $order_id );
			$order_payment_id = $order->get_meta( '_dibs_payment_id' );
			if ( strtolower( $order_payment_id ) === strtolower( $payment_id ) ) {
				$order_id_match = $order_id;
				break;
			}
		}
		// _dibs_payment_id already exist in an order. Let's redirect the customer to the thankyou page for that order.
		if ( $order_id_match ) {
			$order = wc_get_order( $order_id_match );
			if ( $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {
				Nets_Easy_Logger::log( "[AJAX]: Process Woo checkout triggered but _dibs_payment_id ($order_payment_id ) already exist in this order: $order_id_match" );
				$location = $order->get_checkout_order_received_url();
				// The order received URL carries the order key, so only the order is named.
				Nets_Easy_Logger::log( "[AJAX]: Redirecting to the order received page for order $order_id_match" );
				wp_send_json_error( array( 'redirect' => $location ) );
			}
		}

		// Make the request.
		$response = Nets_Easy()->api->get_nets_easy_order( $payment_id );

		if ( is_wp_error( $response ) || empty( $response ) ) {
			// Something went wrong.
			if ( is_wp_error( $response ) ) {
				$message = $response->get_error_message();
			} else {
				$message = 'Empty response from Nets.';
			}

			Nets_Easy_Logger::log( "[AJAX]: processWooCheckout triggered for Nets payment ID $payment_id, but something went wrong. WooCommerce form not submitted. Error message: " . wp_json_encode( $message ) );

			// @todo - log and/or improve this error response?
			wp_send_json_error( $message );
		} else {

			// Convert country code from 3 to 2 letters.
			if ( ! empty( $response['payment']['consumer']['shippingAddress']['country'] ) ) {
				$response['payment']['consumer']['shippingAddress']['country'] = dibs_get_iso_2_country( $response['payment']['consumer']['shippingAddress']['country'] );
			}

			// Nexi can have an address the checkout never received, so calculate shipping for it before comparing totals.
			self::prepare_cart_before_form_processing( $response['payment']['consumer']['shippingAddress']['country'] ?? false, $response['payment']['consumer'] ?? array() );

			// Check if the WC cart total matches the Nets order total.
			$cart_total       = intval( round( WC()->cart->total * 100 ) );
			$nets_order_total = $response['payment']['orderDetails']['amount'];

			// Allow for a difference, measured in the smallest currency unit (e.g., 300 = 3 SEK).
			if ( abs( $cart_total - $nets_order_total ) > 300 ) {
				Nets_Easy_Logger::log( "[AJAX]: processWooCheckout triggered for Nets payment ID $payment_id, but cart total does not match Nets order total. WooCommerce form not submitted. Cart total: $cart_total, Nets order total: $nets_order_total" );

				// Update the Nexi payment, so the customer sees the new total and can pay it on the next attempt.
				$updated = Nets_Easy()->api->update_nets_easy_order( $payment_id );
				if ( ! is_wp_error( $updated ) ) {
					WC()->session->set( 'nets_easy_last_update_hash', WC()->cart->get_cart_hash() );
					Nets_Easy_Logger::log( "[AJAX]: Nexi payment ID $payment_id updated to the cart total $cart_total. The customer has to confirm the new total." );

					wp_send_json_error(
						array(
							'totalUpdated' => true,
							'billing'      => array(
								'country'  => WC()->customer->get_billing_country(),
								'postcode' => WC()->customer->get_billing_postcode(),
								'city'     => WC()->customer->get_billing_city(),
							),
							'shipping'     => array(
								'country'  => WC()->customer->get_shipping_country(),
								'postcode' => WC()->customer->get_shipping_postcode(),
								'city'     => WC()->customer->get_shipping_city(),
							),
							'message'      => __( 'Your order total has been updated, for example with the shipping cost for your address. Please review it and try again.', 'dibs-easy-for-woocommerce' ),
						)
					);
				}

				wp_send_json_error( __( 'Cart total does not match Nets order total. Please try refreshing the page.', 'dibs-easy-for-woocommerce' ) );
			}

			// Nexi can lack the consumer email right after the pay click, so the checkout script retries the request.
			if ( ! self::has_consumer_email( $response ) ) {
				Nets_Easy_Logger::log( "[AJAX]: processWooCheckout triggered for Nets payment ID $payment_id, but the consumer email is missing. WooCommerce form not submitted." );

				wp_send_json_error(
					array(
						'retry'   => true,
						'message' => __( 'We could not get your contact details from Nexi. Please wait a moment and try again.', 'dibs-easy-for-woocommerce' ),
					)
				);
			}

			// Store the order data in a session. We might need it if form processing in Woo fails.
			WC()->session->set( 'dibs_order_data', $response );

			Nets_Easy_Logger::log( "[AJAX]: processWooCheckout triggered and checkout form about to be submitted for Nets payment ID $payment_id" );

			wp_send_json_success( $response );
		}
	}

	/**
	 * Change payment method.
	 *
	 * @return void
	 */
	public static function change_payment_method() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_key( $_POST['nonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, 'nets_checkout' ) ) {
			wp_send_json_error( 'bad_nonce' );
			exit;
		}

		// Comment out this part. That is not what we are doing in all other plugins we have so far.
		WC()->cart->calculate_shipping();
		WC()->cart->calculate_fees();
		WC()->cart->calculate_totals();

		$available_gateways = WC()->payment_gateways()->get_available_payment_gateways();
		$dibs_easy          = filter_input( INPUT_POST, 'dibs_easy', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ?? false;

		if ( ! wc_string_to_bool( $dibs_easy ) ) {
			// Set chosen payment method to first gateway that is not DIBS Easy.
			$first_gateway = reset( $available_gateways );
			if ( 'dibs_easy' !== $first_gateway->id ) {
				WC()->session->set( 'chosen_payment_method', $first_gateway->id );
			} else {
				$second_gateway = next( $available_gateways );
				WC()->session->set( 'chosen_payment_method', $second_gateway->id );
			}
		} else {
			WC()->session->set( 'chosen_payment_method', 'dibs_easy' );
		}
		WC()->payment_gateways()->set_current_gateway( $available_gateways );

		$redirect = wc_get_checkout_url();
		$data     = array(
			'redirect' => $redirect,
		);
		wp_send_json_success( $data );
	}

	/**
	 * Applies the Nexi address to the customer session and recalculates the cart, as the order form will.
	 *
	 * @param string|false $country  Customer country, as two letters.
	 * @param array        $consumer The Nexi consumer, for the postcode and city.
	 */
	public static function prepare_cart_before_form_processing( $country = false, $consumer = array() ) {
		if ( $country ) {
			$shipping = $consumer['shippingAddress'] ?? array();
			// Same fallback as the checkout form: billing uses the shipping address when Nexi has no billing address.
			$billing = ! empty( $consumer['billingAddress'] ) && is_array( $consumer['billingAddress'] ) ? $consumer['billingAddress'] : $shipping;

			// With shipping forced to the billing address the form has no shipping fields, so WooCommerce ships to billing.
			if ( wc_ship_to_billing_address_only() ) {
				$shipping = $billing;
			}

			WC()->customer->set_billing_country( $country );
			WC()->customer->set_shipping_country( $country );

			// Set even when empty, as the form fill does, so a postcode left in the session is not used for the check.
			WC()->customer->set_shipping_postcode( sanitize_text_field( $shipping['postalCode'] ?? '' ) );
			WC()->customer->set_shipping_city( sanitize_text_field( $shipping['city'] ?? '' ) );
			WC()->customer->set_billing_postcode( sanitize_text_field( $billing['postalCode'] ?? '' ) );
			WC()->customer->set_billing_city( sanitize_text_field( $billing['city'] ?? '' ) );

			WC()->customer->save();
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Logs messages from the JavaScript to the server log.
	 *
	 * @return void
	 */
	public static function dibs_easy_wc_log_js() {
		check_ajax_referer( 'dibs_easy_wc_log_js', 'nonce' );
		$payment_id = WC()->session->get( 'dibs_payment_id' );

		// Get the content size of the request.
		$post_size = (int) $_SERVER['CONTENT_LENGTH'] ?? 0;

		// If the post data is too long, log an error message and return.
		if ( $post_size > 1024 ) {
			Nets_Easy_Logger::log( "[AJAX]: Frontend JS $payment_id: message too long and can't be logged." );
			wp_send_json_success(); // Return success to not stop anything in the frontend if this happens.
		}

		$posted_message = filter_input( INPUT_POST, 'message', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$message        = "[AJAX]: Frontend JS $payment_id: $posted_message";
		Nets_Easy_Logger::log( $message );
		wp_send_json_success();
	}
}

Nets_Easy_Ajax::init();
