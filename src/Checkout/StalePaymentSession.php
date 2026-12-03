<?php
namespace Krokedil\Nexi\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces a Nexi payment that can no longer be paid before the checkout reuses it.
 */
class StalePaymentSession {
	/**
	 * The query arg the checkout scripts add when they reload the checkout.
	 */
	const RELOAD_ARG = 'nexi_new_payment';

	/**
	 * Check the payment before the checkout scripts are enqueued with it.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_replace_payment' ), 5 );
	}

	/**
	 * Drop the session's payment if it was submitted for an order that is still unpaid, or is about to expire.
	 *
	 * A submitted payment can't be paid again, so this also ends one still open in another tab.
	 *
	 * @return void
	 */
	public static function maybe_replace_payment() {
		if ( ! is_checkout() || is_wc_endpoint_url() ) {
			return;
		}

		// The customer is returning from a payment page, which the confirmation handles.
		if ( ! empty( filter_input( INPUT_GET, 'paymentid', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) || ! empty( filter_input( INPUT_GET, 'paymentId', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ) {
			return;
		}

		$payment_id = WC()->session->get( 'dibs_payment_id' );
		$order      = wc_get_order( absint( WC()->session->get( 'order_awaiting_payment' ) ) );

		// The submit stores the payment on the order right before Nexi is told to take it.
		if ( ! empty( $payment_id ) && $order && $order->has_status( array( 'pending', 'failed' ) ) && $order->get_meta( '_dibs_payment_id' ) === $payment_id && self::is_same_site_request() ) {
			$order_id = $order->get_id();
			\Nets_Easy_Logger::log( "[SESSION]: $order_id: The checkout was loaded after the payment ($payment_id) was submitted. Checking it before the checkout reuses it." );

			// The payment went through after all, so confirm the order rather than take a second payment.
			if ( nexi_maybe_terminate_previous_payment_session( $order ) ) {
				wp_safe_redirect( add_query_arg( 'easy_confirm', 'yes', $order->get_checkout_order_received_url() ) );
				exit;
			}
		}

		// A logged-in session outlives the payment, which Nexi expires after a set time.
		$payment_id   = WC()->session->get( 'dibs_payment_id' );
		$replace_time = absint( WC()->session->get( 'nets_easy_payment_replace_at' ) );
		if ( ! empty( $payment_id ) && $replace_time && $replace_time <= time() ) {
			\Nets_Easy_Logger::log( "[SESSION]: The payment ($payment_id) is about to expire. Starting a new payment instead of reusing it." );
			// It can still be paid in another tab until it expires, so end it before starting a new one.
			nexi_terminate_session( $payment_id );
			wc_dibs_unset_sessions();
		}

		// Drop the reload flag from the URL, so it isn't bookmarked or shared.
		if ( ! empty( filter_input( INPUT_GET, self::RELOAD_ARG, FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ) {
			wp_safe_redirect( remove_query_arg( self::RELOAD_ARG ) );
			exit;
		}
	}

	/**
	 * Check that the browser opened the checkout from this store, or from a typed URL or bookmark.
	 *
	 * Browsers without Fetch Metadata send no header.
	 *
	 * @return bool
	 */
	private static function is_same_site_request() {
		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';

		return in_array( $fetch_site, array( '', 'same-origin', 'none' ), true );
	}
}
