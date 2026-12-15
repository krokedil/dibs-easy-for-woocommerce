<?php
namespace Krokedil\Nexi\Checkout;

use Automattic\WooCommerce\Caches\OrderCache;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Checks that a Nexi payment belongs to the order it is used for, at checkout and at confirmation.
 */
class PaymentVerification {
	/**
	 * Order meta set when an order was put on-hold for review instead of being confirmed.
	 */
	const REVIEW_META = '_nexi_payment_review';

	/**
	 * Allowed difference at confirmation, in minor units.
	 */
	const CONFIRMATION_TOLERANCE = 30;

	/**
	 * Allowed difference at checkout, in minor units. Same as the checkout script's check.
	 */
	const CHECKOUT_TOLERANCE = 300;

	/**
	 * Allowed wait for another confirmation of the same payment, in seconds. A held lock doesn't expire.
	 */
	const LOCK_TIMEOUT = 15;

	/**
	 * Whether an amount in minor units matches the order total.
	 *
	 * @param WC_Order   $order The WooCommerce order.
	 * @param int|string $amount Amount in minor units.
	 * @param int        $tolerance Allowed difference in minor units.
	 * @return bool
	 */
	public static function amount_matches_order( $order, $amount, $tolerance = self::CONFIRMATION_TOLERANCE ) {
		$order_total = intval( round( $order->get_total() * 100 ) );
		return abs( $order_total - intval( $amount ) ) <= $tolerance;
	}

	/**
	 * Put the order on-hold for review if the paid Nexi payment doesn't belong to it.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param array    $response The response from a Nexi retrieve payment request.
	 * @param string   $payment_id The Nexi payment id.
	 * @return bool True if the order was put on-hold, and must not be confirmed.
	 */
	public static function maybe_hold_for_review( $order, $response, $payment_id ) {
		$other_order = self::get_other_paid_order( $payment_id, $order->get_id() );
		if ( $other_order ) {
			// The payment belongs to the other order. Without a paid date, order management won't capture or cancel it from this one.
			$order->delete_meta_data( '_dibs_date_paid' );
			self::hold_for_review(
				$order,
				sprintf(
					/* translators: 1: Nexi Checkout payment ID. 2: Order number. */
					__( 'Nexi Checkout: The payment (%1$s) has already been used for order %2$s. The order was put on-hold. Review it before shipping.', 'dibs-easy-for-woocommerce' ),
					$payment_id,
					$other_order->get_order_number()
				)
			);
			return true;
		}

		$amount_error = self::get_amount_error( $order, $response );
		if ( '' === $amount_error ) {
			return false;
		}

		// Keep the charge id, so order management doesn't charge the payment again.
		if ( ! empty( $response['payment']['charges'][0]['chargeId'] ) ) {
			$order->update_meta_data( '_dibs_charge_id', $response['payment']['charges'][0]['chargeId'] );
		}
		self::hold_for_review( $order, $amount_error );
		return true;
	}

	/**
	 * Whether the order was put on-hold for review instead of being confirmed.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return bool
	 */
	public static function is_held_for_review( $order ) {
		return wc_string_to_bool( $order->get_meta( self::REVIEW_META ) );
	}

	/**
	 * Get the order as it is saved now. WooCommerce caches orders for the request, which hides changes made by other requests.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @return WC_Order|false
	 */
	public static function get_fresh_order( $order_id ) {
		if ( class_exists( OrderCache::class ) ) {
			wc_get_container()->get( OrderCache::class )->remove( $order_id );
		}
		clean_post_cache( $order_id );

		// Without HPOS the order meta has its own cache, which clean_post_cache() leaves.
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->read_meta_data( true );
		}
		return $order;
	}

	/**
	 * Wait until no other request is using the payment, and take the lock for it.
	 *
	 * @param string $payment_id The Nexi payment id.
	 * @param bool   $allow_without_lock Whether to go on without the lock if the database can't give one.
	 * @return bool False if the lock wasn't taken and the request must not go on.
	 */
	public static function lock_payment( $payment_id, $allow_without_lock = true ) {
		global $wpdb;
		// WordPress has no lock API. A MySQL named lock is atomic, and is released when the connection ends.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::get_lock_name( $payment_id ), self::LOCK_TIMEOUT ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Null is a database error, not a busy lock.
		return '1' === $locked || ( null === $locked && $allow_without_lock );
	}

	/**
	 * Let other requests confirm the payment again. MySQL also releases the lock when the request ends.
	 *
	 * @param string $payment_id The Nexi payment id.
	 * @return void
	 */
	public static function unlock_payment( $payment_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::get_lock_name( $payment_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Find another order that has already been paid with the payment.
	 *
	 * @param string $payment_id The Nexi payment id.
	 * @param int    $order_id The order to leave out.
	 * @return WC_Order|null
	 */
	public static function get_other_paid_order( $payment_id, $order_id ) {
		foreach ( self::get_other_orders( $payment_id, $order_id ) as $other_order ) {
			if ( self::is_paid( $other_order ) ) {
				return $other_order;
			}
		}

		return null;
	}

	/**
	 * Make sure the session's payment is for the order total before the order is submitted to Nexi.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param string   $payment_id The Nexi payment id.
	 * @throws \Exception When the payment can't be retrieved, or its amount doesn't match the order.
	 * @return void
	 */
	public static function verify_checkout_amount( $order, $payment_id ) {
		$response = Nets_Easy()->api->get_nets_easy_order( $payment_id, true );
		if ( is_wp_error( $response ) || ! isset( $response['payment']['orderDetails']['amount'] ) ) {
			\Nets_Easy_Logger::log( '[CHECKOUT]: ' . $order->get_id() . ": The payment ($payment_id) could not be retrieved to check its amount. Order not submitted." );
			throw new \Exception( esc_html__( 'The payment could not be verified with Nexi Checkout. Please try again.', 'dibs-easy-for-woocommerce' ) );
		}

		$details  = $response['payment']['orderDetails'];
		$currency = strtoupper( $details['currency'] ?? $order->get_currency() );
		if ( $currency !== $order->get_currency() || ! self::amount_matches_order( $order, $details['amount'], self::CHECKOUT_TOLERANCE ) ) {
			\Nets_Easy_Logger::log( '[CHECKOUT]: ' . $order->get_id() . ": The payment ($payment_id) amount does not match the order total. Order not submitted. Order total: " . $order->get_total() . ' ' . $order->get_currency() . '. Nexi amount: ' . $details['amount'] . ' ' . $currency );
			throw new \Exception( esc_html__( 'Cart total does not match Nets order total. Please try refreshing the page.', 'dibs-easy-for-woocommerce' ) );
		}
	}

	/**
	 * Save the payment on the order, and remove it from other unpaid orders.
	 *
	 * @param WC_Order $order The order the payment is saved on.
	 * @param string   $payment_id The Nexi payment id.
	 * @throws \Exception When another request is still confirming the payment.
	 * @return void
	 */
	public static function assign_to_order( $order, $payment_id ) {
		if ( ! empty( $payment_id ) && ! self::lock_payment( $payment_id, false ) ) {
			\Nets_Easy_Logger::log( '[CHECKOUT]: ' . $order->get_id() . ": The payment ($payment_id) is being confirmed by another request. Order not submitted." );
			throw new \Exception( esc_html__( 'The payment could not be verified with Nexi Checkout. Please try again.', 'dibs-easy-for-woocommerce' ) );
		}

		self::release_from_other_orders( $order, $payment_id );
		$order->update_meta_data( '_dibs_payment_id', $payment_id );
		$order->save();

		if ( ! empty( $payment_id ) ) {
			self::unlock_payment( $payment_id );
		}
	}

	/**
	 * Remove the payment from other unpaid orders, so it belongs to one order only.
	 *
	 * @param WC_Order $order The order the payment is saved on.
	 * @param string   $payment_id The Nexi payment id.
	 * @return void
	 */
	private static function release_from_other_orders( $order, $payment_id ) {
		if ( empty( $payment_id ) ) {
			return;
		}

		foreach ( self::get_other_orders( $payment_id, $order->get_id() ) as $other_order ) {
			if ( self::is_paid( $other_order ) || self::is_held_for_review( $other_order ) ) {
				continue;
			}

			$other_order->delete_meta_data( '_dibs_payment_id' );
			$other_order->add_order_note(
				sprintf(
					/* translators: 1: Nexi Checkout payment ID. 2: Order number. */
					__( 'Nexi Checkout: The payment (%1$s) was moved to order %2$s, which was placed from the same checkout.', 'dibs-easy-for-woocommerce' ),
					$payment_id,
					$order->get_order_number()
				)
			);
			$other_order->save();
		}
	}

	/**
	 * Put the order on-hold for review, and flag it so it isn't confirmed again.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param string   $reason The order note that explains why.
	 * @return void
	 */
	private static function hold_for_review( $order, $reason ) {
		$order->update_meta_data( self::REVIEW_META, 'yes' );
		$order->update_status( 'on-hold', $reason );
		\Nets_Easy_Logger::log( '[CONFIRM]: ' . $order->get_id() . ': Order put on-hold instead of confirmed. ' . $reason );
	}

	/**
	 * Get the reason the paid amount doesn't match the order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param array    $response The response from a Nexi retrieve payment request.
	 * @return string The order note, or an empty string if the amount matches.
	 */
	private static function get_amount_error( $order, $response ) {
		$payment = $response['payment'];

		// A free trial or other zero amount subscription order has no amount to compare.
		if ( isset( $payment['subscription']['id'] ) && 0.0 === floatval( $order->get_total() ) ) {
			return '';
		}

		$summary  = $payment['summary'] ?? array();
		$paid     = $summary['reservedAmount'] ?? $summary['chargedAmount'] ?? 0;
		$currency = strtoupper( $payment['orderDetails']['currency'] ?? $order->get_currency() );

		// Nexi reserves a surcharge, like an invoice fee, on top of the paid amount. The order total may or may not include it.
		$surcharge = $summary['reservedSurchargeAmount'] ?? $summary['chargedSurchargeAmount'] ?? 0;
		$matches   = self::amount_matches_order( $order, $paid ) || self::amount_matches_order( $order, $paid + $surcharge );

		if ( $currency === $order->get_currency() && $matches ) {
			return '';
		}

		return sprintf(
			/* translators: 1: Paid amount and currency. 2: Order total and currency. */
			__( 'Nexi Checkout: The paid amount (%1$s) does not match the order total (%2$s). The order was put on-hold. Review it before shipping.', 'dibs-easy-for-woocommerce' ),
			wc_format_decimal( $paid / 100, 2 ) . ' ' . $currency,
			wc_format_decimal( $order->get_total(), 2 ) . ' ' . $order->get_currency()
		);
	}

	/**
	 * Whether the order has been paid, or a confirmation has started saving the payment on it.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return bool
	 */
	private static function is_paid( $order ) {
		return ! empty( $order->get_date_paid() ) || ! empty( $order->get_meta( '_dibs_date_paid' ) );
	}

	/**
	 * Get the name of the database lock for the payment. MySQL lock names are server wide and at most 64 characters.
	 *
	 * @param string $payment_id The Nexi payment id.
	 * @return string
	 */
	private static function get_lock_name( $payment_id ) {
		global $wpdb;
		return 'nexi_confirm_' . md5( $wpdb->prefix . $payment_id );
	}

	/**
	 * Get the other orders that carry the payment id, as order meta or as the transaction id.
	 *
	 * @param string $payment_id The Nexi payment id.
	 * @param int    $order_id The order to leave out.
	 * @return WC_Order[]
	 */
	private static function get_other_orders( $payment_id, $order_id ) {
		if ( empty( $payment_id ) ) {
			return array();
		}

		$args = array(
			'type'    => 'shop_order',
			'exclude' => array( $order_id ),
			'limit'   => -1,
		);

		// A paid order keeps the payment id as its transaction id, even if the meta is gone.
		$cached_orders = array_merge(
			wc_get_orders( array_merge( $args, array( 'transaction_id' => $payment_id ) ) ),
			wc_get_orders(
				array_merge(
					$args,
					array(
						'meta_key'   => '_dibs_payment_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => $payment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					)
				)
			)
		);

		$orders = array();
		foreach ( $cached_orders as $cached_order ) {
			if ( isset( $orders[ $cached_order->get_id() ] ) ) {
				continue;
			}

			// Another request may have paid the order after it was cached in this one.
			$other_order = self::get_fresh_order( $cached_order->get_id() );
			if ( $other_order && ( strtolower( $other_order->get_meta( '_dibs_payment_id' ) ) === strtolower( $payment_id ) || strtolower( $other_order->get_transaction_id() ) === strtolower( $payment_id ) ) ) {
				$orders[ $other_order->get_id() ] = $other_order;
			}
		}
		return array_values( $orders );
	}
}
