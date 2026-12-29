<?php
/**
 * Boleto payment gateway.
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
use PagBank_WooCommerce\Presentation\GatewayAccess;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PagBank_WooCommerce\Presentation\PaymentDetails;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

/**
 * Class BoletoPaymentGateway.
 */
class BoletoPaymentGateway extends WC_Payment_Gateway {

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
	 * BoletoPaymentGateway constructor.
	 */
	public function __construct() {
		$this->id           = 'pagbank_boleto';
		$this->icon         = plugins_url( 'dist/images/icons/boleto.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
		$this->method_title = __( 'PagBank Boleto', 'pagbank-for-woocommerce' );
		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		$this->method_description = __( 'Accept boleto payments with a configurable due date. The boleto and its scannable barcode are available on the order page and in the customer email. Includes automatic confirmation via webhook and full or partial online refunds.', 'pagbank-for-woocommerce' );
		$this->description        = $this->get_option( 'description' );
		$this->has_fields         = ! empty( $this->description );
		$this->supports           = array(
			'products',
			'refunds',
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title        = $this->get_option( 'title' );
		$this->environment  = $this->get_option( 'environment' );
		$this->logs_enabled = $this->get_option( 'logs_enabled' );
		$this->connect      = new Connect( $this->environment );
		$this->api          = new Api( $this->environment, $this->logs_enabled === 'yes' ? $this->id : null );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_view_order', array( $this, 'view_order_page' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );

		$this->is_available_validation();
	}

	/**
	 * Initialize form fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable/Disable', 'pagbank-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable boleto', 'pagbank-for-woocommerce' ),
				'default' => 'no',
			),
			'access'          => GatewayAccess::get_form_field(),
			'environment'     => array(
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
			'pagbank_connect' => array(
				'title'       => __( 'PagBank account', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Connect your PagBank account to accept payments.', 'pagbank-for-woocommerce' ),
			),
			'title'           => array(
				'title'       => __( 'Title', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'This controls the title the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Boleto', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'pagbank-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'The boleto will be generated as soon as you place the order.', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'expiration_days' => array(
				'title'             => __( 'Days until due', 'pagbank-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'This controls how many days after being generated the boleto will be due.', 'pagbank-for-woocommerce' ),
				'default'           => '3',
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min' => 1,
				),
			),
			'logs_enabled'    => array(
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
			$order              = wc_get_order( $order_id );
			$expiration_in_days = $this->get_option( 'expiration_days' );
			$data               = ApiHelpers::get_boleto_payment_api_data( $this, $order, $expiration_in_days );
			$response           = $this->api->create_order( $data, ApiHelpers::get_create_order_idempotency_key( $data, $order->get_id(), ApiHelpers::get_request_submission_id() ) );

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

			if ( OrderErrorAlerts::is_paid_meanwhile( $order, $response['charges'][0] ?? array() ) ) {
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			// Add order details.
			$this->save_order_meta_data( $order, $response, $data );
			PaymentDetails::record( $order, $response['charges'][0] );

			// Update status to on-hold.
			$order->update_status( 'on-hold', __( 'Awaiting boleto payment.', 'pagbank-for-woocommerce' ) );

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
		$should_process_order_refund = apply_filters( 'pagbank_should_process_order_refund', true, $order, $amount );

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

		$order->update_meta_data( '_pagbank_order_id', $response['id'] );
		ChargeRefund::set_charge( $order, $charge['id'] );
		if ( isset( $charge['amount']['value'] ) && is_int( $charge['amount']['value'] ) ) {
			$order->update_meta_data( '_pagbank_charge_amount', $charge['amount']['value'] );
		}

		$order->update_meta_data( '_pagbank_boleto_expiration_date', $charge['payment_method']['boleto']['due_date'] );
		$order->update_meta_data( '_pagbank_boleto_barcode', $charge['payment_method']['boleto']['barcode'] );
		$order->update_meta_data( '_pagbank_boleto_link_pdf', ApiHelpers::find_charge_link_href_by_media( $charge['links'] ?? array(), 'application/pdf' ) );
		$order->update_meta_data( '_pagbank_boleto_link_png', ApiHelpers::find_charge_link_href_by_media( $charge['links'] ?? array(), 'image/png' ) );
		$order->update_meta_data( '_pagbank_environment', $this->environment );

		$order->save_meta_data();

		do_action( 'pagbank_order_created', $order, $response, $request );
	}

	/**
	 * Thanks you page HTML content.
	 *
	 * @param int $order_id Order ID.
	 */
	public function thankyou_page( int $order_id ): void {
		$order = wc_get_order( $order_id );

		$boleto_expiration_date = $order->get_meta( '_pagbank_boleto_expiration_date' );
		$boleto_barcode         = $order->get_meta( '_pagbank_boleto_barcode' );
		$boleto_link_pdf        = $order->get_meta( '_pagbank_boleto_link_pdf' );
		$boleto_link_png        = $order->get_meta( '_pagbank_boleto_link_png' );

		wc_get_template(
			'order-received/payment-instructions-boleto.php',
			array(
				'order_id'               => $order_id,
				'order_key'              => $order->get_order_key(),
				'is_paid'                => $order->is_paid(),
				'boleto_expiration_date' => $boleto_expiration_date,
				'boleto_barcode'         => $boleto_barcode,
				'boleto_link_pdf'        => $boleto_link_pdf,
				'boleto_link_png'        => $boleto_link_png,
			),
			'woocommerce/pagbank/',
			PAGBANK_WOOCOMMERCE_TEMPLATES_PATH
		);
	}

	/**
	 * View order page HTML content.
	 *
	 * @param int $order_id Order ID.
	 */
	public function view_order_page( int $order_id ): void {
		$order = wc_get_order( $order_id );

		// Only show for Boleto payment method.
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		// Enqueue styles and scripts for view-order page.
		$this->enqueue_boleto_scripts();

		// Use the same template as thankyou page.
		$this->thankyou_page( $order_id );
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
		$is_enabled   = ( 'yes' === $this->enabled );
		$is_available = $is_enabled;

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
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XSS ok.
			echo $html . parent::generate_settings_html( $form_fields, $echo_output );

			return '';
		} else {
			return $html . parent::generate_settings_html( $form_fields, $echo_output );
		}
	}

	/**
	 * Enqueue scripts.
	 */
	public function enqueue_styles(): void {
		$is_order_received_page = is_checkout() && ! empty( is_wc_endpoint_url( 'order-received' ) );

		if ( ! $is_order_received_page ) {
			return;
		}

		$order_id                  = get_query_var( 'order-received' );
		$order                     = wc_get_order( $order_id );
		$payment_method            = $order->get_payment_method();
		$is_order_paid_with_boleto = $this->id === $payment_method;

		if ( ! $is_order_paid_with_boleto ) {
			return;
		}

		$this->enqueue_boleto_scripts();
	}

	/**
	 * Enqueue Boleto scripts and styles.
	 */
	private function enqueue_boleto_scripts(): void {
		wp_enqueue_style(
			'pagbank-order-boleto',
			plugins_url( 'dist/styles/order-received/order-boleto.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION,
			'all'
		);

		wp_enqueue_script(
			'pagbank-payment-instructions',
			plugins_url( 'dist/public/order-received/payment-instructions.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array( 'react', 'react-jsx-runtime', 'react-dom', 'wp-api-fetch', 'wp-i18n' ),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		wp_localize_script(
			'pagbank-payment-instructions',
			'pagbankOrderStatus',
			array(
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'pagbank-payment-instructions', 'pagbank-for-woocommerce' );
		}

		wp_scripts()->add_data( 'pagbank-payment-instructions', 'pagbank_script', true );
	}
}
