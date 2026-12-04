<?php
/**
 * API Callback class
 *
 * @package DIBS_Easy/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Krokedil\Nexi\Logging\LogMasking;

/**
 * Nets_Easy_Api_Callbacks class.
 *
 * @since 1.4.0
 *
 * Class that handles DIBS API callbacks.
 */
class Nets_Easy_Api_Callbacks {

	/**
	 * Max number of times the payment created callback is run before giving up.
	 *
	 * @var int
	 */
	const MAX_CALLBACK_ATTEMPTS = 10;

	/**
	 * The reference the *Singleton* instance of this class.
	 *
	 * @var Nets_Easy_Api_Callbacks
	 */
	protected static $instance;
	/**
	 * Returns the *Singleton* instance of this class.
	 *
	 * @return Nets_Easy_Api_Callbacks The *Singleton* instance.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * DIBS_Api_Callbacks constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_api_dibs_api_callbacks', array( $this, 'payment_created_scheduler' ) );
		add_action( 'dibs_payment_created_callback', array( $this, 'execute_dibs_payment_created_callback' ), 10, 3 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'maybe_prevent_unpaid_cancel' ), 10, 2 );
	}

	/**
	 * Handle scheduling of payment completed webhook.
	 */
	public function payment_created_scheduler() {
		$dibs_payment_created_callback = filter_input( INPUT_GET, 'dibs-payment-created-callback', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! empty( $dibs_payment_created_callback ) && '1' === $dibs_payment_created_callback ) {

			$post_body = file_get_contents( 'php://input' );
			$data      = json_decode( $post_body, true );

			if ( ! is_array( $data ) || ! isset( $data['data'] ) ) {
				$json_error = json_last_error_msg();
				// Only the length of the body, since it could not be decoded for masking.
				Nets_Easy_Logger::log( 'Invalid JSON received from Nets on payment created callback. JSON error: ' . $json_error . '. No action scheduled. Post body length: ' . strlen( $post_body ) );
				return;
			}

			$amount       = $data['data']['order']['amount']['amount'];
			$payment_id   = $data['data']['paymentId'];
			$order_number = $data['data']['order']['reference'];

			// Log the payload as an array, so the masking can reach the customer details in it.
			Nets_Easy_Logger::log(
				array(
					'title' => 'Payment created webhook listener hit',
					'data'  => LogMasking::mask_response( $data ),
				)
			);

			as_schedule_single_action( time() + 120, 'dibs_payment_created_callback', array( $payment_id, $order_number, $amount ) );
			header( 'HTTP/1.1 200 OK' );
			die();
		}
	}

	/**
	 * Handle execution of payment created cronjob.
	 *
	 * @param string $payment_id Nets payment id.
	 * @param string $order_number WC order number.
	 * @param string $amount Nets order amount.
	 */
	public function execute_dibs_payment_created_callback( $payment_id, $order_number, $amount ) {

		Nets_Easy_Logger::log( 'Execute Payment created API callback. Payment ID:' . $payment_id . '. Order number: ' . $order_number . '. Amount: ' . $amount );

		$order = nets_easy_get_order_by_purchase_id( $payment_id );

		if ( empty( $order ) ) {
			Nets_Easy_Logger::log( 'No corresponding order ID was found for Payment ID ' . $payment_id );
			return;
		}

		// Maybe abort the callback (if the order already has been processed in Woo).
		if ( ! empty( $order->get_date_paid() ) ) {
			Nets_Easy_Logger::log( 'Aborting Payment created API callback. Order ' . $order->get_order_number() . '(order ID ' . $order->get_id() . ') already processed.' );
		} else {
			Nets_Easy_Logger::log( 'Order status not set correctly for order ' . $order->get_order_number() . ' during checkout process. Setting order status to Processing/Completed in API callback.' );
			// The confirmation compares the amount retrieved from Nexi with the order, so the webhook amount isn't used.
			$result = wc_dibs_confirm_dibs_order( $order->get_id() );
			if ( is_wp_error( $result ) ) {
				$this->maybe_reschedule_callback( $order, $payment_id, $order_number, $amount );
			}
		}
	}

	/**
	 * Reschedule the payment created callback with a growing delay, until the max number of attempts is reached.
	 *
	 * @param WC_Order $order WC order.
	 * @param string   $payment_id Nets payment id.
	 * @param string   $order_number WC order number.
	 * @param string   $amount Nets order amount.
	 */
	private function maybe_reschedule_callback( $order, $payment_id, $order_number, $amount ) {
		$attempts = absint( $order->get_meta( '_dibs_callback_attempts' ) ) + 1;
		$order->update_meta_data( '_dibs_callback_attempts', (string) $attempts );
		$order->save();

		if ( $attempts >= self::MAX_CALLBACK_ATTEMPTS ) {
			Nets_Easy_Logger::log( 'Payment created API callback failed ' . $attempts . ' times for order ' . $order->get_order_number() . '. Payment ID: ' . $payment_id . '. No more attempts.' );
			$order->add_order_note(
				sprintf(
					/* translators: %s: Nexi Checkout payment ID. */
					__( 'Nexi Checkout: The payment (%s) could not be confirmed with Nexi after several attempts. Please verify the payment in the Nexi portal before handling the order.', 'dibs-easy-for-woocommerce' ),
					$payment_id
				)
			);
			return;
		}

		// 1, 2, 4, 8... minutes, capped at one hour.
		$delay = min( MINUTE_IN_SECONDS * pow( 2, $attempts - 1 ), HOUR_IN_SECONDS );
		as_schedule_single_action( time() + $delay, 'dibs_payment_created_callback', array( $payment_id, $order_number, $amount ) );
		Nets_Easy_Logger::log( 'Payment created API callback failed for order ' . $order->get_order_number() . ' (attempt ' . $attempts . '). Rescheduled in ' . $delay . ' seconds.' );
	}

	/**
	 * Prevent WooCommerce from cancelling an unpaid order that has been paid in Nexi, and confirm it instead.
	 *
	 * @param bool     $cancel Whether the order should be cancelled.
	 * @param WC_Order $order WC order.
	 *
	 * @return bool
	 */
	public function maybe_prevent_unpaid_cancel( $cancel, $order ) {
		if ( ! $cancel || ! in_array( $order->get_payment_method(), nets_easy_all_payment_method_ids(), true ) ) {
			return $cancel;
		}

		$payment_id = $order->get_meta( '_dibs_payment_id' );
		if ( empty( $payment_id ) || ! empty( $order->get_meta( '_dibs_date_paid' ) ) ) {
			return $cancel;
		}

		// Leave the order to the cleanup when another order already holds the payment.
		$paid_order = nexi_get_other_paid_order_by_payment_id( $payment_id, $order );
		if ( $paid_order ) {
			Nets_Easy_Logger::log( 'Unpaid order ' . $order->get_order_number() . ' shares payment ' . $payment_id . ' with paid order ' . $paid_order->get_order_number() . '. Letting it be cancelled instead of confirming it.' );
			$order->add_order_note(
				sprintf(
					/* translators: 1: Nexi Checkout payment ID, 2: WooCommerce order number. */
					__( 'Nexi Checkout: The unpaid order was not confirmed, since its payment (%1$s) belongs to order %2$s.', 'dibs-easy-for-woocommerce' ),
					$payment_id,
					$paid_order->get_order_number()
				)
			);
			return $cancel;
		}

		$nexi_order = Nets_Easy()->api->get_nets_easy_order( $payment_id );
		if ( is_wp_error( $nexi_order ) ) {
			// We can't tell if the payment is completed, so leave the order pending until the next run.
			Nets_Easy_Logger::log( 'Could not retrieve payment ' . $payment_id . ' before cancelling unpaid order ' . $order->get_order_number() . '. Cancellation postponed.' );
			if ( empty( $order->get_meta( '_dibs_unpaid_cancel_deferred' ) ) ) {
				$order->update_meta_data( '_dibs_unpaid_cancel_deferred', 'yes' );
				$order->add_order_note(
					sprintf(
						/* translators: %s: Error message. */
						__( 'Nexi Checkout: The unpaid order was not cancelled, since the payment status could not be retrieved from Nexi. Error message: %s', 'dibs-easy-for-woocommerce' ),
						$nexi_order->get_error_message()
					)
				);
				$order->save();
			}
			return false;
		}

		if ( nexi_payment_is_paid( $nexi_order ) ) {
			Nets_Easy_Logger::log( 'Unpaid order ' . $order->get_order_number() . ' has a completed payment in Nexi (' . $payment_id . '). Confirming the order instead of cancelling it.' );
			wc_dibs_confirm_dibs_order( $order->get_id() );
			return false;
		}

		return $cancel;
	}

	/**
	 * Check order totals.
	 *
	 * @param object $order WC order.
	 * @param string $dibs_order_total Order total amount from Nets.
	 */
	public function check_order_totals( $order, $dibs_order_total ) {

		$order_totals_match = true;

		// Check order total and compare it with Woo.
		$woo_order_total = intval( round( $order->get_total() * 100 ) );

		if ( $woo_order_total > $dibs_order_total && ( $woo_order_total - $dibs_order_total ) > 30 ) {
			/* Translators: Nets order total. */
			$order->update_status( 'on-hold', sprintf( __( 'Order needs manual review. WooCommerce order total and Nexi order total do not match. Nexi order total: %s.', 'dibs-easy-for-woocommerce' ), $dibs_order_total ) );
			Nets_Easy_Logger::log( 'Order total mismatch in order:' . $order->get_order_number() . '. Woo order total: ' . $woo_order_total . '. Nexi order total: ' . $dibs_order_total );
			$order_totals_match = false;
		} elseif ( $dibs_order_total > $woo_order_total && ( $dibs_order_total - $woo_order_total ) > 30 ) {
			/* Translators: Nets order total. */
			$order->update_status( 'on-hold', sprintf( __( 'Order needs manual review. WooCommerce order total and Nexi order total do not match. Nexi order total: %s.', 'dibs-easy-for-woocommerce' ), $dibs_order_total ) );
			Nets_Easy_Logger::log( 'Order total mismatch in order:' . $order->get_order_number() . '. Woo order total: ' . $woo_order_total . '. Nexi order total: ' . $dibs_order_total );
			$order_totals_match = false;
		}

		return $order_totals_match;
	}
}
Nets_Easy_Api_Callbacks::get_instance();
