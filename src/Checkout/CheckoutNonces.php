<?php
namespace Krokedil\Nexi\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Hands the checkout scripts fresh nonces when the checkout logs a new customer in.
 */
class CheckoutNonces {
	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'set_logged_in_cookie' ) );
		add_filter( 'woocommerce_payment_successful_result', array( __CLASS__, 'add_nonces_to_result' ), 10, 2 );
	}

	/**
	 * Make the new login cookie visible to this request, so nonces created after it are valid.
	 *
	 * WooCommerce does the same for the Store API, but not for the shortcode checkout.
	 *
	 * @param string $logged_in_cookie The logged-in cookie value.
	 * @return void
	 */
	public static function set_logged_in_cookie( $logged_in_cookie ) {
		if ( ! defined( 'LOGGED_IN_COOKIE' ) || ! is_checkout() || ! wp_doing_ajax() ) {
			return;
		}

		$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
	}

	/**
	 * Add fresh nonces to the checkout result, since a login during the checkout invalidates the page's.
	 *
	 * @param array $result The payment result.
	 * @param int   $order_id The WooCommerce order ID.
	 * @return array
	 */
	public static function add_nonces_to_result( $result, $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! is_array( $result ) || ! $order || 'dibs_easy' !== $order->get_payment_method() ) {
			return $result;
		}

		$result['nexi_nonces'] = array(
			'nets_checkout' => wp_create_nonce( 'nets_checkout' ),
			'log_to_file'   => wp_create_nonce( 'dibs_easy_wc_log_js' ),
		);

		return $result;
	}
}
