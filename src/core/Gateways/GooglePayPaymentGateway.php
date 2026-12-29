<?php
/**
 * Google Pay payment gateway.
 *
 * @package PagBank_WooCommerce\Gateways
 */

namespace PagBank_WooCommerce\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use PagBank_WooCommerce\Gateways\Traits\ReactSettingsTrait;
use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\Connect;
use PagBank_WooCommerce\Presentation\DeclineReasons;
use PagBank_WooCommerce\Presentation\GatewayAccess;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PagBank_WooCommerce\Presentation\PaymentDetails;
use PagBank_WooCommerce\Presentation\Wallets;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

/**
 * Class GooglePayPaymentGateway.
 */
class GooglePayPaymentGateway extends WC_Payment_Gateway {

	use ReactSettingsTrait;

	/**
	 * Api instance.
	 */
	private Api $api;

	/**
	 * Connect instance.
	 */
	public Connect $connect;

	/**
	 * Environment.
	 */
	public string $environment;

	/**
	 * Logs enabled.
	 */
	private bool $logs_enabled;

	/**
	 * GooglePayPaymentGateway constructor.
	 */
	public function __construct() {
		$this->id                 = 'pagbank_google_pay';
		$this->icon               = plugins_url( 'dist/images/icons/google-pay.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
		$this->method_title       = __( 'PagBank Google Pay', 'pagbank-for-woocommerce' );
		$this->method_description = __( 'Accept Google Pay payments through PagBank.', 'pagbank-for-woocommerce' );
		$this->description        = $this->get_option( 'description' );
		$this->has_fields         = true;
		$this->supports           = array(
			'products',
			'refunds',
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title        = $this->get_option( 'title' );
		$this->environment  = $this->get_option( 'environment' );
		$this->logs_enabled = 'yes' === $this->get_option( 'logs_enabled' );
		$this->connect      = new Connect( $this->environment );
		$this->api          = new Api( $this->environment, $this->logs_enabled ? $this->id : null );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		$this->is_available_validation();
	}

	/**
	 * Initialize form fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'                   => array(
				'title'   => __( 'Enable/Disable', 'pagbank-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Google Pay', 'pagbank-for-woocommerce' ),
				'default' => 'no',
			),
			'access'                    => GatewayAccess::get_form_field(),
			'environment'               => array(
				'title'       => __( 'Environment', 'pagbank-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'This sets the sandbox or production environment.', 'pagbank-for-woocommerce' ),
				'default'     => 'sandbox',
				'options'     => array(
					'sandbox'    => __( 'Sandbox (testing)', 'pagbank-for-woocommerce' ),
					'production' => __( 'Production', 'pagbank-for-woocommerce' ),
				),
				'desc_tip'    => true,
			),
			'pagbank_connect'           => array(
				'title'       => __( 'PagBank account', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Connect your PagBank account to accept payments.', 'pagbank-for-woocommerce' ),
			),
			'title'                     => array(
				'title'       => __( 'Title', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'This controls the title the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Google Pay', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'               => array(
				'title'       => __( 'Description', 'pagbank-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Pay quickly and securely with Google Pay.', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'merchant_id'               => array(
				'title'       => __( 'Google merchant ID', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Merchant ID shown in the Google Pay & Wallet Console. Required in production.', 'pagbank-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'device_authenticated_only' => array(
				'title'       => __( 'Card authentication', 'pagbank-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Accept only cards authenticated by the device', 'pagbank-for-woocommerce' ),
				'description' => __( 'Refuses cards that are only saved in the Google account, which are charged without authentication.', 'pagbank-for-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => true,
			),
			'logs_enabled'              => array(
				'title'       => __( 'Debug logs', 'pagbank-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable logs', 'pagbank-for-woocommerce' ),
				'description' => __( 'This enables debug logs to help with support requests.', 'pagbank-for-woocommerce' ),
				'default'     => 'yes',
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Get payment method title.
	 *
	 * @return string The title.
	 */
	public function get_title(): string {
		if ( is_admin() ) {
			$screen = get_current_screen();

			if ( $screen && $screen->id === 'woocommerce_page_wc-orders' ) {
				return $this->method_title;
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		return apply_filters( 'woocommerce_gateway_title', $this->title, $this->id );
	}

	/**
	 * Process order payment.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @throws Exception When an error occurs.
	 */
	public function process_payment( $order_id ): array {
		try {
			$order = wc_get_order( $order_id );

			$google_pay_token = Wallets::get_posted_token( 'pagbank_google_pay-token' );

			if ( null === $google_pay_token ) {
				throw new Exception( __( 'The Google Pay token was not found. Please try again.', 'pagbank-for-woocommerce' ) );
			}

			$data     = ApiHelpers::get_google_pay_payment_api_data( $this, $order, $google_pay_token );
			$response = $this->api->create_order( $data, ApiHelpers::get_create_order_idempotency_key( $data, $order->get_id(), ApiHelpers::get_request_submission_id() ) );

			if ( is_wp_error( $response ) ) {
				$fallback = __( 'There was an error processing the payment. Please try again.', 'pagbank-for-woocommerce' );
				$message  = OrderErrorAlerts::handle_order_error( $this, $this->environment, $order, $response, $fallback );

				Helpers::add_payment_error_notice( $message );

				return array(
					'result'  => 'failure',
					'message' => $message,
				);
			}

			$charge = $response['charges'][0];

			OrderErrorAlerts::resolve( $this->environment, $this->id, $charge );

			if ( OrderErrorAlerts::is_paid_by_another_charge( $order, $charge ) ) {
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			// The webhook of this charge may have changed the order meanwhile.
			$order = Helpers::get_fresh_order( $order->get_id() ) ?? $order;

			// Add order details.
			$this->save_order_meta_data( $order, $response, $data );
			PaymentDetails::record( $order, $charge );

			// Handle payment status.
			switch ( $charge['status'] ) {
				case 'PAID':
					WebhookHandler::complete_payment( $order, $charge['id'] );
					break;
				case 'IN_ANALYSIS':
					if ( ! WebhookHandler::is_paid_by( $order, $charge['id'] ) ) {
						$order->update_status( 'on-hold', __( 'Payment under review by PagBank.', 'pagbank-for-woocommerce' ) );
					}
					break;
				case 'DECLINED':
					OrderErrorAlerts::handle_declined_charge( $this->environment, $order, $charge );

					throw new Exception( DeclineReasons::get_customer_message( $charge ) );
			}

			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		} catch ( Exception $e ) {
			Helpers::add_payment_error_notice( $e->getMessage() );

			return array(
				'result'  => 'failure',
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Process a refund.
	 *
	 * @param int         $order_id Order ID.
	 * @param string|null $amount   Refund amount.
	 * @param string      $reason   Refund reason.
	 *
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order                       = wc_get_order( $order_id );
		$should_process_order_refund = apply_filters( 'pagbank_should_process_order_refund', true, $order );

		if ( is_wp_error( $should_process_order_refund ) ) {
			return $should_process_order_refund;
		}

		if ( $should_process_order_refund === true ) {
			return ApiHelpers::process_order_refund( $this->api, $order, $amount, $reason );
		}

		return new WP_Error( 'error', __( 'An unknown error occurred while trying to process the refund.', 'pagbank-for-woocommerce' ) );
	}

	/**
	 * Save order meta data.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $response Response data.
	 * @param array    $request Request data.
	 */
	private function save_order_meta_data( WC_Order $order, array $response, array $request ): void {
		$charge = $response['charges'][0];

		// The order may still be paid with another charge, whose webhooks a declined one would block.
		if ( 'DECLINED' !== $charge['status'] ) {
			$order->update_meta_data( '_pagbank_order_id', $response['id'] );
			ChargeRefund::set_charge( $order, $charge['id'] );
			if ( isset( $charge['amount']['value'] ) && is_int( $charge['amount']['value'] ) ) {
				$order->update_meta_data( '_pagbank_charge_amount', $charge['amount']['value'] );
			}
		}

		$order->update_meta_data( '_pagbank_environment', $this->environment );
		$order->update_meta_data( '_pagbank_payment_method', 'google_pay' );

		$order->save_meta_data();
	}

	/**
	 * Check if gateway needs setup.
	 */
	public function needs_setup(): bool {
		$is_connected = (bool) $this->connect->get_data();

		return ! $is_connected;
	}

	/**
	 * Check if gateway is available for use.
	 */
	public function is_available(): bool {
		$is_available = ( 'yes' === $this->enabled );

		if ( ! $is_available ) {
			return false;
		}

		if ( ! Wallets::is_checkout_supported() ) {
			return false;
		}

		if ( WC()->cart && 0 < $this->get_order_total() && 0 < $this->max_amount && $this->max_amount < $this->get_order_total() ) {
			return false;
		}

		$is_connected          = (bool) $this->connect->get_data();
		$is_brazilian_currency = get_woocommerce_currency() === 'BRL';

		if ( ! $is_connected || ! $is_brazilian_currency ) {
			return false;
		}

		if ( ! is_ssl() || $this->lacks_merchant_id() ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether the merchant ID Google demands in production is missing or malformed.
	 */
	private function lacks_merchant_id(): bool {
		return 'production' === $this->environment && ! Wallets::is_valid_google_merchant_id( (string) $this->get_option( 'merchant_id' ) );
	}

	/**
	 * Add errors in case of some validation error that will appear during the checkout.
	 */
	public function is_available_validation(): void {
		$is_enabled            = ( 'yes' === $this->enabled );
		$is_connected          = (bool) $this->connect->get_data();
		$is_brazilian_currency = get_woocommerce_currency() === 'BRL';

		$errors = array();

		if ( ! $is_enabled ) {
			$errors[] = '- ' . __( 'The payment method is disabled.', 'pagbank-for-woocommerce' );
		}

		if ( ! $is_connected ) {
			$errors[] = '- ' . __( 'Your PagBank account is not connected.', 'pagbank-for-woocommerce' );
		}

		if ( ! $is_brazilian_currency ) {
			$errors[] = '- ' . __( 'The store currency is not BRL.', 'pagbank-for-woocommerce' );
		}

		if ( ! is_ssl() ) {
			$errors[] = '- ' . __( 'The store must use HTTPS (SSL) to accept Google Pay payments.', 'pagbank-for-woocommerce' );
		}

		if ( $errors ) {
			array_unshift( $errors, __( 'Some errors may be preventing the payment method from being displayed during checkout:', 'pagbank-for-woocommerce' ) );

			$this->add_error( implode( '<br />', $errors ) );
		}
	}

	/**
	 * Generate HTML settings HTML with errors.
	 *
	 * @param array $form_fields The form fields to display.
	 * @param bool  $echo_output Should echo or return.
	 *
	 * @return string If $echo = false, return the HTML content.
	 */
	public function generate_settings_html( $form_fields = array(), $echo_output = true ): string {
		ob_start();
		$this->display_errors();
		$html = ob_get_clean();

		if ( $echo_output ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XSS ok.
			echo $html . parent::generate_settings_html( $form_fields, $echo_output );

			return '';
		} else {
			return $html . parent::generate_settings_html( $form_fields, $echo_output );
		}
	}

	/**
	 * Get the gateway merchant ID for Google Pay.
	 */
	public function get_gateway_merchant_id(): ?string {
		$connect_data = $this->connect->get_data();

		return $connect_data['account_id'] ?? null;
	}
}
