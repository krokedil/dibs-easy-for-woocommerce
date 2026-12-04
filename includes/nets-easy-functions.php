<?php
/**
 * Nets checkout functions
 *
 * @package DIBS_Easy/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Krokedil\Nexi\Checkout\PaymentVerification;

/**
 * Maybe create an order.
 *
 * @return array|mixed|void|WP_Error
 */
function dibs_easy_maybe_create_order() {
	$cart       = WC()->cart;
	$session    = WC()->session;
	$payment_id = WC()->session->get( 'dibs_payment_id' );
	$cart->calculate_fees();
	$cart->calculate_shipping();
	$cart->calculate_totals();
	if ( $payment_id ) {
		$dibs_easy_order = Nets_Easy()->api->get_nets_easy_order( $payment_id );
		if ( is_wp_error( $dibs_easy_order ) ) {
			$session->__unset( 'dibs_payment_id' );

			return dibs_easy_maybe_create_order();
		}

		return $dibs_easy_order;
	}
	// create the order.
	$dibs_easy_order = Nets_Easy()->api->create_nets_easy_order();
	if ( is_wp_error( $dibs_easy_order ) || ! $dibs_easy_order['paymentId'] ) {
		// If failed then bail.
		return;
	}
	// store payment id.
	$session->set( 'dibs_payment_id', $dibs_easy_order['paymentId'] );
	$session->set( 'nets_easy_currency', get_woocommerce_currency() );
	$session->set( 'nets_easy_last_update_hash', $cart->get_cart_hash() );
	$session->set( 'dibs_cart_contains_subscription', Nets_Easy_Subscriptions::cart_has_subscription() );
	// The create response has no expiry, so read it back for later checkout loads to check.
	nexi_store_payment_replace_time( Nets_Easy()->api->get_nets_easy_order( $dibs_easy_order['paymentId'] ) );
	// Set a transient for this paymentId. It's valid in DIBS system for 20 minutes.
	$payment_id = $dibs_easy_order['paymentId'];
	set_transient( 'dibs_payment_id_' . $payment_id, $payment_id, 15 * MINUTE_IN_SECONDS ); // phpcs:ignore

	// get dibs easy order.
	return $dibs_easy_order;
}

/**
 * Shows select another payment method button in DIBS Checkout page.
 */
function wc_dibs_show_another_gateway_button() {
	$available_gateways = WC()->payment_gateways()->get_available_payment_gateways();

	if ( count( $available_gateways ) > 1 ) {
		$settings                   = get_option( 'woocommerce_dibs_easy_settings' );
		$select_another_method_text = ! empty( $settings['select_another_method_text'] ?? '' ) ? $settings['select_another_method_text'] : __( 'Select another payment method', 'dibs-easy-for-woocommerce' );

		?>
		<p style="margin-top:30px">
			<a class="checkout-button button" href="#" id="dibs-easy-select-other">
				<?php echo esc_html( $select_another_method_text ); ?>
			</a>
		</p>
		<?php
	}
}

/**
 * Calculates cart totals.
 */
function wc_dibs_calculate_totals() {
	WC()->cart->calculate_fees();
	WC()->cart->calculate_shipping();
	WC()->cart->calculate_totals();
}

/**
 * Unset DIBS session
 */
function wc_dibs_unset_sessions() {

	if ( method_exists( WC()->session, '__unset' ) ) {
		if ( WC()->session->get( 'dibs_incomplete_order' ) ) {
			WC()->session->__unset( 'dibs_incomplete_order' );
		}
		if ( WC()->session->get( 'dibs_order_data' ) ) {
			WC()->session->__unset( 'dibs_order_data' );
		}
		if ( WC()->session->get( 'dibs_payment_id' ) ) {
			WC()->session->__unset( 'dibs_payment_id' );
		}
		if ( WC()->session->get( 'dibs_customer_order_note' ) ) {
			WC()->session->__unset( 'dibs_customer_order_note' );
		}
		if ( WC()->session->get( 'nets_easy_currency' ) ) {
			WC()->session->__unset( 'nets_easy_currency' );
		}
		if ( WC()->session->get( 'nets_easy_payment_replace_at' ) ) {
			WC()->session->__unset( 'nets_easy_payment_replace_at' );
		}

		if ( WC()->session->get( 'dibs_cart_contains_subscription' ) ) {
			WC()->session->__unset( 'dibs_cart_contains_subscription' );
		}
	}
}

/**
 * Get Nets locale.
 *
 * @return string
 */
function wc_dibs_get_locale() {
	switch ( get_locale() ) {
		case 'sv_SE':
			$language = 'sv-SE';
			break;
		case 'nb_NO':
		case 'nn_NO':
			$language = 'nb-NO';
			break;
		case 'da_DK':
			$language = 'da-DK';
			break;
		case 'de_DE':
		case 'de_CH':
		case 'de_AT':
		case 'de_DE_formal':
			$language = 'de-DE';
			break;
		case 'pl_PL':
			$language = 'pl-PL';
			break;
		case 'fi':
			$language = 'fi-FI';
			break;
		case 'fr_FR':
		case 'fr_BE':
			$language = 'fr-FR';
			break;
		case 'nl_NL':
		case 'nl_BE':
			$language = 'nl-NL';
			break;
		case 'es_ES':
			$language = 'es-ES';
			break;
		default:
			$language = 'en-GB';
	}

	return $language;
}



/**
 * Get name cleaned for Nets.
 *
 * @param string $name Name to be cleaned.
 */
function wc_dibs_clean_name( $name ) {
	$not_allowed_characters = array( '<', '>', '\\', '"', '&' );
	$name                   = wp_strip_all_tags( $name );
	$name                   = str_replace( $not_allowed_characters, '', $name );

	return substr( $name, 0, 128 );
}

/**
 * Confirm the order in WooCommerce.
 *
 * @param int $order_id Woocommerce order id.
 *
 * @return WP_Error|void WP_Error if the payment could not be retrieved from Nexi.
 */
function wc_dibs_confirm_dibs_order( $order_id ) {
	$order      = wc_get_order( $order_id );
	$payment_id = $order->get_meta( '_dibs_payment_id' );
	$settings   = get_option( 'woocommerce_dibs_easy_settings' );

	if ( 'dibs_easy' === $order->get_payment_method() ) {
		// Get checkout flow to see if we need to handle logic for embedded flow.
		$checkout_flow = $settings['checkout_flow'] ?? 'inline';
	} else {
		// For stand alone payment methods, use redirect.
		$checkout_flow = 'redirect';
	}

	if ( null === $payment_id ) {
		$payment_id = WC()->session->get( 'dibs_payment_id' );
	}

	if ( empty( $payment_id ) ) {
		Nets_Easy_Logger::log( 'No payment ID found in the confirmation request for WooCommerce order number: ' . $order->get_order_number() );
		return;
	}

	// Confirmations and checkouts that use the payment take turns.
	if ( ! PaymentVerification::lock_payment( $payment_id ) ) {
		Nets_Easy_Logger::log( "[CONFIRM]: $order_id: The payment ($payment_id) is being confirmed by another request. Not confirmed this time." );
		return new WP_Error( 'nexi_payment_locked', __( 'The payment is being confirmed by another request.', 'dibs-easy-for-woocommerce' ) );
	}

	try {
		// The order may have changed while this request waited. An order held for review is left to the merchant.
		$order = PaymentVerification::get_fresh_order( $order_id );
		if ( ! empty( $order->get_date_paid() ) || PaymentVerification::is_held_for_review( $order ) ) {
			Nets_Easy_Logger::log( "[CONFIRM]: $order_id: The order is already confirmed or on-hold for review. Not confirming it again." );
			return;
		}

		if ( strtolower( $order->get_meta( '_dibs_payment_id' ) ) !== strtolower( $payment_id ) ) {
			Nets_Easy_Logger::log( "[CONFIRM]: $order_id: The payment ($payment_id) is now saved on another order. Not confirming this one." );
			return;
		}

		return nexi_confirm_order_payment( $order, $payment_id, $checkout_flow );
	} finally {
		PaymentVerification::unlock_payment( $payment_id );
	}
}

/**
 * Confirm the order with the Nexi payment. Called by wc_dibs_confirm_dibs_order() while it holds the payment lock.
 *
 * @param WC_Order $order The WooCommerce order.
 * @param string   $payment_id The Nexi payment id.
 * @param string   $checkout_flow The checkout flow from the settings.
 *
 * @return WP_Error|void WP_Error if the payment could not be retrieved from Nexi.
 */
function nexi_confirm_order_payment( $order, $payment_id, $checkout_flow ) {
	$order_id = $order->get_id();

	if ( '' !== $order->get_shipping_method() ) {
		wc_dibs_save_shipping_reference_to_order( $order_id );
	}

	$request = Nets_Easy()->api->get_nets_easy_order( $payment_id );

	if ( is_wp_error( $request ) ) {
		$order->add_order_note(
			sprintf(
				/* translators: %s: Error message */
				__( 'Nexi Checkout: Error when confirming order: %s', 'dibs-easy-for-woocommerce' ),
				$request->get_error_message()
			)
		);
		return $request;
	}

	if ( nexi_payment_is_paid( $request ) ) {

		do_action( 'dibs_easy_process_payment', $order_id, $request );

		$payment_method = $request['payment']['paymentDetails']['paymentMethod'];
		$payment_type   = $request['payment']['paymentDetails']['paymentType'];

		$order->update_meta_data( 'dibs_payment_type', $payment_type );
		$order->update_meta_data( 'dibs_payment_method', $payment_method );
		$order->update_meta_data( '_dibs_date_paid', gmdate( 'Y-m-d H:i:s' ) );
		$order->set_payment_method_title( nexi_get_payment_method_title( $order, $payment_method, $payment_type ) );
		$order->save();

		wc_dibs_maybe_add_invoice_fee( $order );

		if ( 'CARD' === $payment_type ) { // phpcs:ignore
			$order->update_meta_data( 'dibs_customer_card', $request['payment']['paymentDetails']['cardDetails']['maskedPan'] );
			$order->save();
		}

		if ( PaymentVerification::maybe_hold_for_review( $order, $request, $payment_id ) ) {
				return;
		}

		// Update order reference if this is embedded checkout flow.
		$_checkout_flow = $order->get_meta( '_dibs_checkout_flow' );
		$checkout_flow  = ! empty( $_checkout_flow ) ? $_checkout_flow : $checkout_flow;
		if ( nexi_is_embedded( $checkout_flow ) ) {
			$order_reference_response = Nets_Easy()->api->update_nets_easy_order_reference( $payment_id, $order_id );
			if ( is_wp_error( $order_reference_response ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: Error message */
						__( 'Nexi Checkout: Error when updating order reference to Nets. Error message : %s', 'dibs-easy-for-woocommerce' ),
						$order_reference_response->get_error_message()
					)
				);
			}
		}

		if ( isset( $request['payment']['charges'][0]['chargeId'] ) && ! empty( $request['payment']['charges'][0]['chargeId'] ) ) {
			// Get the DIBS order charge ID.
			$dibs_charge_id = $request['payment']['charges'][0]['chargeId'];
			$order->update_meta_data( '_dibs_charge_id', $dibs_charge_id );
			$order->save();

			// Translators: Nexi Checkout Payment ID.
			$order->add_order_note( sprintf( __( 'New payment created in Nexi Checkout with Payment ID %1$s. Payment type - %2$s. Charge ID %3$s.', 'dibs-easy-for-woocommerce' ), $payment_id, $payment_method, $dibs_charge_id ) );
		} else {
			// Translators: Nexi Checkout Payment ID.
			$order->add_order_note( sprintf( __( 'New payment created in Nexi Checkout with Payment ID %1$s. Payment type - %2$s. Awaiting charge.', 'dibs-easy-for-woocommerce' ), $payment_id, $payment_type ) );
		}
		$order->payment_complete( $payment_id );

	} else {
		// Purchase not finalized in DIBS. Leave a trace on the order, since the cancel order url cancels the order.
		Nets_Easy_Logger::log( "[CONFIRM]: $order_id: The payment ($payment_id) has not been reserved or charged. Redirecting the customer to the cancel order url." );
		$order->add_order_note(
			sprintf(
				/* translators: %s: Nexi Checkout payment ID. */
				__( 'The customer returned from Nexi Checkout, but the payment (%s) has not been reserved or charged. The order was cancelled and the customer was sent back to the cart.', 'dibs-easy-for-woocommerce' ),
				$payment_id
			)
		);

		// If this is a redirect checkout flow let's redirect the customer to cart page.
		wp_safe_redirect( html_entity_decode( $order->get_cancel_order_url(), ENT_QUOTES ) );
		exit;
	}
}

/**
 * Save shipping reference to Order.
 *
 * @param int $order_id order id.
 * @return void
 */
function wc_dibs_save_shipping_reference_to_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( isset( WC()->session ) && method_exists( WC()->session, 'get' ) ) {
		$chosen_methods  = WC()->session->get( 'chosen_shipping_methods', array() );
		$chosen_shipping = $chosen_methods[0] ?? '';
		if ( empty( $chosen_shipping ) ) {
			return;
		}

		$packages = WC()->shipping->get_packages();
		foreach ( $packages as $i => $package ) {
			foreach ( $package['rates'] as $method ) {
				if ( $chosen_shipping === $method->id ) {
					$order->update_meta_data( '_nets_shipping_reference', "shipping|{$method->id}" );
					$order->save();
				}
			}
		}
	}
}

/**
 * Add invoice fee to order.
 *
 * @param object $order WooCommerce order.
 * @return void
 */
function wc_dibs_maybe_add_invoice_fee( $order ) {
	// Add invoice fee to order.
	$order_id = $order->get_id();
	if ( 'INVOICE' === $order->get_meta( 'dibs_payment_type' ) ) {
			$dibs_settings = get_option( 'woocommerce_dibs_easy_settings' );
		if ( isset( $dibs_settings['dibs_invoice_fee'] ) && ! empty( $dibs_settings['dibs_invoice_fee'] ) ) {
			$invoice_fee_id = $dibs_settings['dibs_invoice_fee'];
			$invoice_fee    = wc_get_product( $invoice_fee_id );

			if ( is_object( $invoice_fee ) ) {
				$fee      = new WC_Order_Item_Fee();
				$fee_args = array(
					'name'  => $invoice_fee->get_name(),
					'total' => wc_get_price_excluding_tax( $invoice_fee ),
				);

				$fee->set_props( $fee_args );
				if ( 'none' === $invoice_fee->get_tax_status() ) {
					$tax_amount = '0';
					$fee->set_total_tax( $tax_amount );
					$fee->set_tax_status( $invoice_fee->get_tax_status() );
				} else {
					$fee->set_tax_class( $invoice_fee->get_tax_class() );
				}

				$order->add_item( $fee );
				$order->calculate_totals();
				$order->save();
			}
		}
	}
}

/**
 * Prints error message as notices.
 *
 * @param WP_Error $wp_error A WordPress error object.
 *
 * @return void
 */
function dibs_easy_print_error_message( $wp_error ) {
	$error_message = $wp_error->get_error_message();

	if ( is_array( $error_message ) ) {
		// Rather than assuming the first element is a string, we'll force a string conversion instead.
		$error_message = implode( ' ', $error_message );
	}

	if ( is_ajax() ) {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $error_message, 'error' );
		}
	} elseif ( function_exists( 'wc_print_notice' ) ) {
			wc_print_notice( $error_message, 'error' );
	}
}

/**
 * Finds an order based on a payment ID (the Nets order number).
 *
 * @param string      $payment_id Nets order number saved as Payment ID in WC order.
 * @param string|null $date_after Optional date to limit the search to orders created after a certain date. Format: 'YYYY-MM-DD HH:MM:SS'.
 * @return object|bool The WooCommerce order, or false if the order could not be found.
 */
function nets_easy_get_order_by_purchase_id( $payment_id, $date_after = null ) {
	$meta_key   = '_dibs_payment_id';
	$meta_value = wc_clean( wp_unslash( $payment_id ) );
	$args       = array(
		'meta_key'     => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value'   => $meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		'meta_compare' => '=',
		'order'        => 'DESC',
		'orderby'      => 'date',
		'limit'        => 1,
	);

	if ( $date_after ) {
		$args['date_after'] = $date_after;
	}

	$orders = wc_get_orders( $args );

	// If the orders array is empty, return false.
	if ( empty( $orders ) ) {
		return false;
	}

	// Get the first order in the array.
	$order = reset( $orders );

	// Validate that the order actual has the metadata we're looking for, and that it is the same.
	$stored_payment_id = $order->get_meta( '_dibs_payment_id', true );

	// If the meta value is not the same as the Nexi payment id, return false.
	if ( $meta_value !== $stored_payment_id ) {
		return false;
	}

	return $order;
}

/**
 * Find another paid order that holds the same Nexi payment ID.
 *
 * @param string   $payment_id The Nexi payment ID.
 * @param WC_Order $order The order to leave out of the search.
 * @return WC_Order|false The paid order, or false if there is none.
 */
function nexi_get_other_paid_order_by_payment_id( $payment_id, $order ) {
	// Only shop orders, since subscriptions copy the payment ID and can be on-hold.
	$orders = wc_get_orders(
		array(
			'type'         => 'shop_order',
			'meta_key'     => '_dibs_payment_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'   => $payment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_compare' => '=',
			'exclude'      => array( $order->get_id() ),
			'limit'        => -1,
		)
	);

	foreach ( $orders as $other_order ) {
		if ( ! empty( $other_order->get_meta( '_dibs_date_paid' ) ) || $other_order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {
			return $other_order;
		}
	}

	return false;
}

/**
 * Get all payment method IDs.
 *
 * @return array
 */
function nets_easy_all_payment_method_ids() {
	return array( 'dibs_easy', 'nets_easy_card', 'nets_easy_sofort', 'nets_easy_trustly', 'nets_easy_swish', 'nets_easy_ratepay_sepa', 'nets_easy_klarna', 'nets_easy_mobilepay', 'nets_easy_vipps' );
}


/**
 * Get payment method title.
 *
 * @param WC_Order $order The WooCommerce order.
 * @param string   $method Payment method.
 * @param string   $type Payment type.
 * @return string The payment method title.
 */
function nexi_get_payment_method_title( $order, $method, $type ) {
	$gateway = $order->get_payment_method_title();

	// Split on capital letter (e.g., "EasyInvoice" → "Easy Invoice").
	$method = preg_replace( '/(?<!^)([A-Z])/', ' $1', $method );
	// Check if same words appear in method and type (e.g., "EasyInvoice" and "Invoice" → "Easy Invoice" and "").
	$method_parts = explode( ' ', $method );
	$type         = strtolower( end( $method_parts ) ) === strtolower( $type ) ? '' : $type;

	// Change first letter to uppercase only (e.g., "CARD" → "Card").
	$type = ucfirst( strtolower( $type ) );

	return apply_filters( 'nexi_custom_payment_method_title', "$gateway / $method $type", $order, $method, $type );
}

/**
 * Check if the checkout flow is embedded.
 *
 * @param string $checkout_flow The checkout flow.
 * @return bool
 */
function nexi_is_embedded( $checkout_flow ) {
	return in_array( $checkout_flow, array( 'embedded', 'inline' ), true );
}

/**
 * Terminate Nexi session.
 *
 * @param string $payment_id The payment ID.
 * @return void
 */
function nexi_terminate_session( $payment_id ) {
	try {
		if ( empty( $payment_id ) && isset( WC()->session ) && method_exists( WC()->session, 'get' ) ) {
			$payment_id = WC()->session->get( 'dibs_payment_id' );
		}

		if ( empty( $payment_id ) ) {
			Nets_Easy_Logger::log( 'No payment ID provided for session termination.' );
			return;
		}

		$response = Nets_Easy()->api->terminate_nets_easy_session( $payment_id );
		if ( is_wp_error( $response ) ) {
			Nets_Easy_Logger::log( 'Error terminating Nexi session: ' . $response->get_error_message() );
		}
	} catch ( Exception $e ) {
		Nets_Easy_Logger::log( 'Exception when terminating Nexi session: ' . $e->getMessage() );
	}
}

/**
 * Get when the checkout should stop reusing a Nexi payment and start a new one.
 *
 * Leaves a margin before Nexi's expiry, capped at half the payment's lifetime so a short-lived payment is never replaced at once.
 *
 * @param array|WP_Error $response The response from a Nexi retrieve payment request.
 * @return int|false Unix timestamp, or false if the response has no expiry.
 */
function nexi_get_payment_replace_time( $response ) {
	if ( is_wp_error( $response ) ) {
		return false;
	}

	$expires = strtotime( $response['payment']['checkout']['expiresAt'] ?? '' );
	if ( false === $expires ) {
		return false;
	}

	$margin_seconds = 30 * MINUTE_IN_SECONDS;
	$created        = strtotime( $response['payment']['created'] ?? '' );
	$margin         = false === $created ? 0 : min( $margin_seconds, intdiv( max( 0, $expires - $created ), 2 ) );

	return $expires - $margin;
}

/**
 * Store when the session's Nexi payment should be replaced, so checkout loads can check it without a request.
 *
 * @param array|WP_Error $response The response from a Nexi retrieve payment request.
 * @return void
 */
function nexi_store_payment_replace_time( $response ) {
	$replace_time = nexi_get_payment_replace_time( $response );
	if ( false !== $replace_time ) {
		WC()->session->set( 'nets_easy_payment_replace_at', $replace_time );
	}
}

/**
 * Check whether a retrieved Nexi payment can no longer be paid in the checkout.
 *
 * Nexi still answers 200 for an expired or terminated payment, so the response must be read.
 *
 * @param array $response The response from a Nexi retrieve payment request.
 * @return bool
 */
function nexi_payment_is_unusable( $response ) {
	$replace_time = nexi_get_payment_replace_time( $response );

	return ! empty( $response['payment']['terminated'] ) || ( false !== $replace_time && $replace_time <= time() );
}

/**
 * Check whether a retrieved Nexi payment has been paid for.
 *
 * @param array|WP_Error $response The response from a Nexi retrieve payment request.
 * @return bool
 */
function nexi_payment_is_paid( $response ) {
	if ( is_wp_error( $response ) || ! isset( $response['payment'] ) || ! is_array( $response['payment'] ) ) {
		return false;
	}

	$payment = $response['payment'];

	return isset( $payment['summary']['reservedAmount'] ) || isset( $payment['summary']['chargedAmount'] ) || isset( $payment['subscription']['id'] );
}

/**
 * Make sure an order never has more than one payable payment session in Nexi.
 *
 * @param WC_Order $order The WooCommerce order.
 * @return bool True if the payment stored on the order has already been paid for.
 */
function nexi_maybe_terminate_previous_payment_session( $order ) {

	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	$payment_id = $order->get_meta( '_dibs_payment_id' );
	if ( empty( $payment_id ) ) {
		return false;
	}

	$order_id = $order->get_id();

	// If the payment has already been paid for, the order must not get a second session. Let the confirmation handle it instead.
	if ( nexi_payment_is_paid( Nets_Easy()->api->get_nets_easy_order( $payment_id, true ) ) ) {
		Nets_Easy_Logger::log( "[SESSION]: $order_id: The payment ($payment_id) already stored on the order has been paid for. Confirming the order instead of creating a new payment session." );
		return true;
	}

	Nets_Easy_Logger::log( "[SESSION]: $order_id: A payment session ($payment_id) already exists for the order. Terminating it before a new one is created." );

	$response = Nets_Easy()->api->terminate_nets_easy_session( $payment_id );

	// Make sure the checkout doesn't keep using the session we just terminated.
	if ( isset( WC()->session ) && method_exists( WC()->session, 'get' ) && WC()->session->get( 'dibs_payment_id' ) === $payment_id ) {
		wc_dibs_unset_sessions();
	}

	if ( ! is_wp_error( $response ) ) {
		$order->add_order_note(
			sprintf(
				/* translators: %s: Nexi Checkout payment ID. */
				__( 'A new payment session was requested for this order. The previous payment session (%s) was terminated in Nexi Checkout.', 'dibs-easy-for-woocommerce' ),
				$payment_id
			)
		);

		return false;
	}

	Nets_Easy_Logger::log( "[SESSION]: $order_id: Could not terminate the payment session ($payment_id): " . $response->get_error_message() );

	// Nexi refuses to terminate a payment that has been paid for. Check again, in case it was paid while we were terminating it.
	if ( nexi_payment_is_paid( Nets_Easy()->api->get_nets_easy_order( $payment_id, true ) ) ) {
		Nets_Easy_Logger::log( "[SESSION]: $order_id: The payment ($payment_id) was paid for before it could be terminated. Confirming the order instead of creating a new payment session." );
		return true;
	}

	$order->add_order_note(
		sprintf(
			/* translators: %s: Nexi Checkout payment ID. */
			__( 'A new payment session was requested for this order. The previous payment session (%s) could not be terminated in Nexi Checkout, and may still be possible to pay.', 'dibs-easy-for-woocommerce' ),
			$payment_id
		)
	);

	return false;
}
