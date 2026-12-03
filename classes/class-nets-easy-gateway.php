<?php
/**
 * Nets Gateway class
 *
 * @package DIBS_Easy/Classes
 */

use KrokedilNexiCheckoutDeps\Krokedil\SettingsPage\SettingsPage;
use KrokedilNexiCheckoutDeps\Krokedil\SettingsPage\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Nets_Easy_Gateway class
 */
class Nets_Easy_Gateway extends WC_Payment_Gateway {


	/**
	 * The checkout flow
	 *
	 * @var string
	 */
	public $checkout_flow;

	/**
	 * The payment gateway icon
	 *
	 * @var string
	 */
	public $payment_gateway_icon;

	/**
	 * The payment gateway icon max width
	 *
	 * @var string
	 */
	public $payment_gateway_icon_max_width;

	/**
	 * DIBS_Easy_Gateway constructor.
	 */
	public function __construct() {
		$this->id = 'dibs_easy';

		$this->method_title = __( 'Nexi Checkout', 'dibs-easy-for-woocommerce' );

		$this->method_description = __( 'Nexi Checkout Payment for checkout', 'dibs-easy-for-woocommerce' );

		$this->description = $this->get_option( 'description' );

		// Load the form fields.
		$this->init_form_fields();
		// Load the settings.
		$this->init_settings();
		// Get the settings values.
		$this->title                          = $this->get_option( 'title' );
		$this->enabled                        = $this->get_option( 'enabled' );
		$this->checkout_flow                  = $this->settings['checkout_flow'] ?? 'inline';
		$this->payment_gateway_icon           = $this->settings['payment_gateway_icon'] ?? 'default';
		$this->payment_gateway_icon_max_width = $this->settings['payment_gateway_icon_width'] ?? '145';

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		$this->supports = array(
			'products',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
			'subscription_payment_method_change',
			'multiple_subscriptions',
		);

		if ( 'yes' === $this->get_option( 'dibs_manage_orders' ) ) {
			$this->supports[] = 'refunds';
		}

		// Add class if DIBS Easy is set as the default gateway.
		add_filter( 'body_class', array( $this, 'dibs_add_body_class' ) );
		add_action( 'woocommerce_thankyou_dibs_easy', array( $this, 'dibs_thankyou' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'maybe_delete_dibs_sessions' ), 100, 1 );
	}

	/**
	 * Get gateway icon.
	 *
	 * @return string|null
	 */
	public function get_icon() {

		if ( empty( $this->payment_gateway_icon ) ) {
			return null;
		}

		if ( 'default' === strtolower( $this->payment_gateway_icon ) ) {
			$icon_src   = WC_DIBS__URL . '/assets/images/nexi-icon-visa-mastercard.png';
			$icon_width = '100';
		} else {
			$icon_src   = $this->payment_gateway_icon;
			$icon_width = $this->payment_gateway_icon_max_width;
		}

		$icon_html = '<img src="' . $icon_src . '" alt="Nexi - Payments made easy" style="max-width:' . $icon_width . 'px"/>';
		return apply_filters( 'wc_dibs_easy_icon_html', $icon_html );
	}

	/**
	 * Checks if method should be available.
	 *
	 * @return bool
	 */
	public function is_available() {
		return 'yes' === $this->enabled;
	}

	/**
	 * Init form fields.
	 */
	public function init_form_fields() {
		$this->form_fields = include WC_DIBS_PATH . '/includes/nets-easy-settings.php';
	}

	/**
	 * Process the payment and return the result.
	 *
	 * @param int $order_id WooCommerce order ID.
	 *
	 * @throws \Exception If an error occurs during payment processing.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		// If the order was created using WooCommerce blocks checkout, then we need to force the checkout flow to be redirect.
		if ( 'store-api' === $order->get_created_via() ) {
			$this->checkout_flow = 'redirect';
		}

		// Subscription payment method change.
		$change_payment_method = filter_input( INPUT_GET, 'change_payment_method', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! empty( $change_payment_method ) ) {
			$response = Nets_Easy()->api->create_nets_easy_order(
				array(
					'checkout_flow' => 'redirect',
					'order_id'      => $order_id,
				)
			);
			if ( ! is_wp_error( $response ) && array_key_exists( 'hostedPaymentPageUrl', $response ) ) {
				// All good. Redirect customer to DIBS payment page.
				$order->add_order_note( __( 'Customer redirected to Nets payment page.', 'dibs-easy-for-woocommerce' ) );
				Nets_Easy_Subscriptions::set_change_payment_id( $order, $response['paymentId'] );

				return array(
					'result'   => 'success',
					'redirect' => esc_url_raw( add_query_arg( 'language', wc_dibs_get_locale(), $response['hostedPaymentPageUrl'] ) ),
				);
			}

			// translators: %s: API error message.
			throw new \Exception( sprintf( esc_html__( "We couldn't start your payment session right now. Please try again in a moment or contact us if the issue continues. Error: %s", 'dibs-easy-for-woocommerce' ), esc_html( $response->get_error_message() ) ) );
		}
		// Regular purchase.
		// Embedded flow.
		if ( nexi_is_embedded( $this->checkout_flow ) && ! is_wc_endpoint_url( 'order-pay' ) ) {
			$order->update_meta_data( '_dibs_checkout_flow', $this->checkout_flow );
			$order->save();
			// Save payment type, card details & run $order->payment_complete() if all looks good.
			return $this->process_embedded_handler( $order_id );
		}

		// Overlay flow.
		if ( 'overlay' === $this->checkout_flow && ! wp_is_mobile() && ! is_wc_endpoint_url( 'order-pay' ) ) {
			$order->update_meta_data( '_dibs_checkout_flow', 'overlay' );
			$order->save();
			return $this->process_overlay_handler( $order_id );
		}

		$order->update_meta_data( '_dibs_checkout_flow', 'redirect' );
		$order->save();
		return $this->process_redirect_handler( $order_id );
	}

	/**
	 * Process the refund.
	 *
	 * @param  int               $order_id WooCommerce order ID.
	 * @param  float|string|null $amount Refund amount.
	 * @param  string            $reason Reason test message for the refund.
	 *
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		$response = Nets_Easy()->api->refund_nets_easy_order( $order_id );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( array_key_exists( 'refundId', $response ) ) { // Payment success
			// Translators: Nets refund ID.
			$order->add_order_note( sprintf( __( 'Refund made in Nexi Checkout with refund ID %s.', 'dibs-easy-for-woocommerce' ), $response['refundId'] ) ); // phpcs:ignore

			return true;
		}

		return false;
	}
	/**
	 * Add Nexi Checkout body class.
	 *
	 * @param  array $classes Body classes.
	 *
	 * @return array
	 */
	public function dibs_add_body_class( $classes ) {
		if ( is_checkout() ) {
			$available_payment_gateways = WC()->payment_gateways->get_available_payment_gateways();
			reset( $available_payment_gateways );
			$first_gateway = key( $available_payment_gateways );

			if ( 'dibs_easy' === $first_gateway ) {
				$classes[] = 'dibs-selected';
			}
		}
		return $classes;
	}

	/**
	 * Nexi Checkout thank you page hook.
	 *
	 * @param  string $order_id WC order id.
	 *
	 * @return void
	 */
	public function dibs_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );

		// Embedded or redirect checkout flow.
		if ( nexi_is_embedded( $this->checkout_flow ) ) {
			// Save payment type, card details & run $order->payment_complete() if all looks good.
			if ( empty( $order->get_date_paid() ) && ! \Krokedil\Nexi\Checkout\PaymentVerification::is_held_for_review( $order ) ) {
				wc_dibs_confirm_dibs_order( $order_id );

				// The confirmation may have put the order on-hold for review instead.
				if ( ! empty( wc_get_order( $order_id )->get_date_paid() ) ) {
					$order->add_order_note( __( 'Order finalized in thankyou page.', 'dibs-easy-for-woocommerce' ) );
				}
				WC()->cart->empty_cart();
			}

			// Clear sessionStorage.
			echo '<script>sessionStorage.removeItem("DIBSRequiredFields")</script>';
			echo '<script>sessionStorage.removeItem("DIBSFieldData")</script>';

			// Unset sessions.
			wc_dibs_unset_sessions();
		} elseif ( empty( $order->get_date_paid() ) ) {
				wc_dibs_confirm_dibs_order( $order_id );
		}
	}

	/**
	 * Delete Nets sessions.
	 *
	 * @return void
	 */
	public function maybe_delete_dibs_sessions() {
		wc_dibs_unset_sessions();
	}

	/**
	 * Check if data is json.
	 *
	 * @param string $maybe_json Json object.
	 *
	 * @return mixed
	 */
	public function is_json( $maybe_json ) {
		json_decode( $maybe_json );
		return ( json_last_error() === JSON_ERROR_NONE );
	}

	/**
	 * Process the payment via redirect flow.
	 *
	 * @param int $order_id The WooCommerce order id.
	 *
	 * @throws \Exception  If an error occurs during payment processing.
	 * @return array|string[]
	 */
	protected function process_redirect_handler( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( empty( $order ) ) {
			Nets_Easy_Logger::log( "Could not load WooCommerce order ($order_id) when processing the payment." );
			throw new \Exception( esc_html__( 'Payment could not be initiated in Nexi Checkout. Please try again in a moment or contact us if the issue continues.', 'dibs-easy-for-woocommerce' ) );
		}

		// Make sure the order doesn't end up with two payable payment sessions in Nexi.
		if ( nexi_maybe_terminate_previous_payment_session( $order ) ) {
			return array(
				'result'   => 'success',
				'redirect' => esc_url_raw( add_query_arg( 'easy_confirm', 'yes', $order->get_checkout_order_received_url() ) ),
			);
		}

		// Create payment in Nets.
		$response = Nets_Easy()->api->create_nets_easy_order(
			array(
				'checkout_flow' => 'redirect',
				'order_id'      => $order_id,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new \Exception( esc_html( $response->get_error_message() ) );
		}

		if ( array_key_exists( 'hostedPaymentPageUrl', $response ) ) {
			// All good. Redirect customer to Nets payment page.
			$order->add_order_note( __( 'Customer redirected to Nets payment page.', 'dibs-easy-for-woocommerce' ) );
			$order->update_meta_data( '_dibs_payment_id', $response['paymentId'] );
			$order->save();

			return array(
				'result'   => 'success',
				'redirect' => esc_url_raw( add_query_arg( 'language', wc_dibs_get_locale(), $response['hostedPaymentPageUrl'] ) ),
			);
		}

		throw new \Exception( esc_html__( 'Payment could not be initiated in Nexi Checkout. Please try again in a moment or contact us if the issue continues.', 'dibs-easy-for-woocommerce' ) );
	}

	/**
	 * Process the payment via overlay flow.
	 *
	 * @param int $order_id The WooCommerce order id.
	 *
	 * @throws \Exception If an error occurs during payment processing.
	 * @return array|string[]
	 */
	protected function process_overlay_handler( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( empty( $order ) ) {
			Nets_Easy_Logger::log( "Could not load WooCommerce order ($order_id) when processing the payment." );
			throw new \Exception( esc_html__( 'Payment could not be initiated in Nexi Checkout. Please try again in a moment or contact us if the issue continues.', 'dibs-easy-for-woocommerce' ) );
		}

		// Make sure the order doesn't end up with two payable payment sessions in Nexi.
		if ( nexi_maybe_terminate_previous_payment_session( $order ) ) {
			return array(
				'result'   => 'success',
				'redirect' => esc_url_raw( add_query_arg( 'easy_confirm', 'yes', $order->get_checkout_order_received_url() ) ),
			);
		}

		// Create payment in Nets.
		$response = Nets_Easy()->api->create_nets_easy_order(
			array(
				'checkout_flow' => 'overlay',
				'order_id'      => $order_id,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new \Exception( esc_html( $response->get_error_message() ) );
		}

		if ( array_key_exists( 'hostedPaymentPageUrl', $response ) ) {
			// All good. Redirect customer to DIBS payment page.
			$order->add_order_note( __( 'Nets payment page displayed in overlay.', 'dibs-easy-for-woocommerce' ) );
			$order->update_meta_data( '_dibs_payment_id', $response['paymentId'] );
			$order->save();

			return array(
				'result'   => 'success',
				'redirect' => '#netseasy:' . base64_encode( add_query_arg( 'language', wc_dibs_get_locale(), $response['hostedPaymentPageUrl'] ) ), // phpcs:ignore
			);
		}

		throw new \Exception( esc_html__( 'Payment could not be initiated in Nexi Checkout. Please try again in a moment or contact us if the issue continues.', 'dibs-easy-for-woocommerce' ) );
	}

	/**
	 * Process the payment via embedded flow.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @throws \Exception When the Nexi payment doesn't match the order total.
	 *
	 * @return string[]|void
	 */
	protected function process_embedded_handler( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {

			// Update order number in DIBS system if this is the embedded checkout flow.
			$payment_id = WC()->session->get( 'dibs_payment_id' );
			\Krokedil\Nexi\Checkout\PaymentVerification::verify_checkout_amount( $order, $payment_id );
			\Krokedil\Nexi\Checkout\PaymentVerification::release_from_other_orders( $order, $payment_id );
			$order->update_meta_data( '_dibs_payment_id', $payment_id );
			$order->save();

			return array(
				'result'   => 'success',
				'redirect' => esc_url_raw( add_query_arg( 'easy_confirm', 'yes', $order->get_checkout_order_received_url() ) ),
			);
		}
	}

	/**
	 * Add sidebar to the settings page.
	 */
	public function admin_options() {
		$args = $this->get_settings_page_args();

		if ( empty( $args ) ) {
			parent::admin_options();
			return;
		}

		$args['icon']            = WC_DIBS__URL . '/assets/images/nexi-logo.png';
		$gateway_page            = new Gateway( $this, $args );
		$args['general_content'] = array( $gateway_page, 'output' );
		( SettingsPage::get_instance() )
		->set_plugin_name( 'Nexi Checkout' )
		->register_page( $this->id, $args, $this )
		->output( $this->id );
	}

	/**
	 * Read the settings page arguments from remote or local storage.
	 * If the args are stored locally, they are fetched from the transient cache.
	 * If they are not available locally, they are fetched from the remote source and stored in the transient cache.
	 * If the remote source is not available, the function returns null, and default settings page will be used instead.
	 *
	 * @return array|null
	 */
	private function get_settings_page_args() {
		$args = get_transient( 'nexi_checkout_settings_page_config' );
		if ( ! $args ) {
			$response = wp_remote_get( 'https://krokedil-settings-page-configs.s3.eu-north-1.amazonaws.com/develop/configs/nexi-checkout.json' );

			if ( is_wp_error( $response ) ) {
				Nets_Easy_Logger::log( 'Failed to fetch Nexi Checkout settings page config from remote source.' );
				return null;
			}

			$response_code = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $response_code ) {
				Nets_Easy_Logger::log( 'Unexpected HTTP status when fetching Nexi Checkout settings page config: ' . $response_code );
				return null;
			}

			$args = wp_remote_retrieve_body( $response );

			if ( empty( $args ) || ! $this->is_json( $args ) ) {
				Nets_Easy_Logger::log( 'Invalid JSON format for Nexi Checkout settings page config.' );
				return null;
			}

			set_transient( 'nexi_checkout_settings_page_config', $args, 60 * 60 * 24 ); // 24 hours lifetime.
		}

		$decoded = json_decode( $args, true );
		return is_array( $decoded ) ? $decoded : null;
	}
}
