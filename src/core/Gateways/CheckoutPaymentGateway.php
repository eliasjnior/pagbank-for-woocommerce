<?php
/**
 * Checkout PagBank payment gateway.
 *
 * This gateway redirects the user to PagBank's checkout page.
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
use PagBank_WooCommerce\Presentation\Connect;
use PagBank_WooCommerce\Presentation\GatewayAccess;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PagBank_WooCommerce\Presentation\PendingOrderCheck;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

/**
 * Class CheckoutPaymentGateway.
 */
class CheckoutPaymentGateway extends WC_Payment_Gateway {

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
	 *
	 * @var string yes|no.
	 */
	private string $logs_enabled;

	/**
	 * Expiration time in minutes.
	 */
	private int $expiration_minutes;

	/**
	 * CheckoutPaymentGateway constructor.
	 */
	public function __construct() {
		$this->id           = 'pagbank_checkout';
		$this->icon         = plugins_url( 'dist/images/icons/pagbank.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
		$this->method_title = __( 'Checkout PagBank', 'pagbank-for-woocommerce' );
		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		$this->method_description = __( '"All-in-one" option: the customer is redirected to a single PagBank payment page that accepts credit card, Pix, boleto and PagBank balance. Configurable expiration time, automatic confirmation via webhook and full or partial online refunds.', 'pagbank-for-woocommerce' );
		$this->description        = $this->get_option( 'description' );
		$this->has_fields         = ! empty( $this->description );
		$this->supports           = array(
			'products',
			'refunds',
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title              = $this->get_option( 'title' );
		$this->environment        = $this->get_option( 'environment' );
		$this->logs_enabled       = $this->get_option( 'logs_enabled' );
		$this->expiration_minutes = (int) $this->get_option( 'expiration_minutes', 120 );
		$this->connect            = new Connect( $this->environment );
		$this->api                = new Api( $this->environment, $this->logs_enabled === 'yes' ? $this->id : null );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		$this->is_available_validation();
	}

	/**
	 * Initialize form fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'            => array(
				'title'   => __( 'Enable/Disable', 'pagbank-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Checkout PagBank', 'pagbank-for-woocommerce' ),
				'default' => 'no',
			),
			'access'             => GatewayAccess::get_form_field(),
			'environment'        => array(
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
			'pagbank_connect'    => array(
				'title'       => __( 'PagBank account', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Connect your PagBank account to accept payments.', 'pagbank-for-woocommerce' ),
			),
			'title'              => array(
				'title'       => __( 'Title', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'This controls the title the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Checkout PagBank', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'        => array(
				'title'       => __( 'Description', 'pagbank-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'You will be redirected to PagBank to complete the payment.', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'expiration_minutes' => array(
				'title'             => __( 'Expiration time (minutes)', 'pagbank-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'Time in minutes for the checkout to expire. Default: 120 (2 hours).', 'pagbank-for-woocommerce' ),
				'default'           => 120,
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => 1,
					'max'  => 10080, // 7 days.
					'step' => 1,
				),
			),
			'logs_enabled'       => array(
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
			$order      = wc_get_order( $order_id );
			$return_url = $this->get_return_url( $order );

			$data     = ApiHelpers::get_checkout_api_data( $this, $order, $this->expiration_minutes, $return_url );
			$response = $this->api->create_checkout( $data, ApiHelpers::get_create_order_idempotency_key( $data, $order->get_id(), ApiHelpers::get_request_submission_id() ) );

			if ( is_wp_error( $response ) ) {
				$fallback = __( 'There was an error processing the payment. Please try again.', 'pagbank-for-woocommerce' );
				$message  = OrderErrorAlerts::handle_order_error( $this, $this->environment, $order, $response, $fallback );

				Helpers::add_payment_error_notice( $message );

				return array(
					'result'  => 'failure',
					'message' => $message,
				);
			}

			OrderErrorAlerts::resolve( $this->environment, $this->id );

			if ( OrderErrorAlerts::is_paid_meanwhile( $order ) ) {
				return array(
					'result'   => 'success',
					'redirect' => $return_url,
				);
			}

			// Save order meta data.
			$this->save_order_meta_data( $order, $response, $data );

			// Update status to pending payment.
			$order->update_status( 'pending', __( 'Awaiting payment via Checkout PagBank.', 'pagbank-for-woocommerce' ) );
			PendingOrderCheck::start( $order );

			// Get checkout redirect URL.
			$checkout_url = $this->get_checkout_redirect_url( $response );

			if ( ! $checkout_url ) {
				Helpers::add_payment_error_notice( __( 'Unable to get the checkout URL. Please try again.', 'pagbank-for-woocommerce' ) );

				return array(
					'result'  => 'failure',
					'message' => __( 'Unable to get the checkout URL. Please try again.', 'pagbank-for-woocommerce' ),
				);
			}

			// Reduce stock levels.
			wc_reduce_stock_levels( $order_id );

			// Remove cart.
			WC()->cart->empty_cart();

			return array(
				'result'   => 'success',
				'redirect' => $checkout_url,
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
	 * Get checkout redirect URL from response.
	 *
	 * @param array $response API response.
	 */
	private function get_checkout_redirect_url( array $response ): ?string {
		if ( empty( $response['links'] ) ) {
			return null;
		}

		foreach ( $response['links'] as $link ) {
			if ( $link['rel'] === 'PAY' ) {
				return $link['href'];
			}
		}

		return null;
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
	 * @param WC_Order $order    Order object.
	 * @param array    $response Response data.
	 * @param array    $request  Request data.
	 */
	private function save_order_meta_data( WC_Order $order, array $response, array $request ): void {
		$requested_cents = (int) ( $request['shipping']['amount'] ?? 0 ) + (int) ( $request['additional_amount'] ?? 0 ) - (int) ( $request['discount_amount'] ?? 0 );

		foreach ( $request['items'] ?? array() as $item ) {
			$requested_cents += (int) round( $item['unit_amount'] * $item['quantity'] );
		}

		WebhookHandler::forget_current_charge( $order, $requested_cents );
		$order->update_meta_data( '_pagbank_checkout_id', $response['id'] );
		$order->update_meta_data( '_pagbank_environment', $this->environment );

		if ( ! empty( $response['expiration_date'] ) ) {
			$order->update_meta_data( '_pagbank_checkout_expiration_date', $response['expiration_date'] );
		}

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

		if ( WC()->cart && 0 < $this->get_order_total() && 0 < $this->max_amount && $this->max_amount < $this->get_order_total() ) {
			return false;
		}

		$is_connected          = (bool) $this->connect->get_data();
		$is_brazilian_currency = get_woocommerce_currency() === 'BRL';

		if ( ! $is_connected || ! $is_brazilian_currency ) {
			return false;
		}

		return true;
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
			$data = $html . parent::generate_settings_html( $form_fields, $echo_output );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XSS ok.
			echo $data;

			return $data;
		} else {
			return $html . parent::generate_settings_html( $form_fields, $echo_output );
		}
	}
}
