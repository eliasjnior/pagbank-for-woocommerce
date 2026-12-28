<?php
/**
 * Debit card payment gateway.
 *
 * @package PagBank_WooCommerce\Gateways
 */

namespace PagBank_WooCommerce\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\Connect;
use PagBank_WooCommerce\Presentation\GatewayAccess;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;
/**
 * Class DebitCardPaymentGateway.
 */
class DebitCardPaymentGateway extends CreditCardPaymentGateway {

	/**
	 * DebitCardPaymentGateway constructor.
	 */
	public function __construct() {
		$this->id                = 'pagbank_debit_card';
		$this->icon              = plugins_url( 'dist/images/icons/card.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
		$this->card_type         = 'DEBIT_CARD';
		$this->card_field_prefix = 'pagbank_debit_card';
		$this->method_title      = __( 'PagBank Debit Card', 'pagbank-for-woocommerce' );
		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		$this->method_description = __( 'Accept debit card payments in a transparent checkout. 3D Secure authentication is required and shifts fraud liability to the issuing bank. Includes full or partial online refunds.', 'pagbank-for-woocommerce' );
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

		// DebitCardPaymentGateway doesn't call parent::__construct(), so every
		// typed property declared on CreditCardPaymentGateway must be set here.
		$this->installments_enabled               = false;
		$this->maximum_installments               = 1;
		$this->transfer_of_interest_enabled       = false;
		$this->maximum_installments_interest_free = 0;
		$this->threeds_enabled                    = true;
		$this->threeds_allow_unauthenticated      = false;
		$this->threeds_saved_cards                = ThreeDSAuthentication::SAVED_CARDS_EVERY_PURCHASE;

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_' . $this->id . '_3ds_session', array( $this, 'get_3ds_session' ) );
		add_filter( 'woocommerce_get_customer_payment_tokens', array( $this, 'filter_customer_tokens' ), 10, 3 );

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
				'label'   => __( 'Enable debit card', 'pagbank-for-woocommerce' ),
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
				'default'     => __( 'Debit card', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'pagbank-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Fill in your debit card details in the form below:', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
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
	 * Checkout payment fields.
	 */
	public function payment_fields(): void {
		if ( ! is_checkout() ) {
			echo '<p>' . esc_html( __( 'You can only add a debit card during checkout.', 'pagbank-for-woocommerce' ) ) . '</p>';
			return;
		}

		$this->tokenization_script();
		$this->open_card_form();
		$this->form();
		$this->close_card_form( __( 'Secure payment with', 'pagbank-for-woocommerce' ) );
	}
}
