<?php
/**
 * Credit Card Blocks Support for WooCommerce Checkout Blocks.
 *
 * @package PagBank_WooCommerce\Presentation\Blocks
 */

namespace PagBank_WooCommerce\Presentation\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Presentation\Connect;
use PagBank_WooCommerce\Presentation\PaymentGateways;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\SavedCards;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CreditCardBlocksSupport.
 */
final class CreditCardBlocksSupport extends AbstractPaymentMethodType {

	/**
	 * Payment method name.
	 *
	 * @var string
	 */
	protected $name = 'pagbank_credit_card';

	/**
	 * Gateway instance.
	 */
	private CreditCardPaymentGateway $gateway;

	/**
	 * Initializes the payment method.
	 */
	public function initialize(): void {
		$this->settings = get_option( 'woocommerce_pagbank_credit_card_settings', array() );

		$gateways      = WC()->payment_gateways->payment_gateways();
		$this->gateway = isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : null;
	}

	/**
	 * Returns if this payment method should be active.
	 */
	public function is_active(): bool {
		if ( ! $this->gateway ) {
			return false;
		}

		return $this->gateway->is_available();
	}

	/**
	 * Returns an array of scripts/handles to be registered for this payment method.
	 */
	public function get_payment_method_script_handles(): array {
		$asset_path = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/public/blocks/checkout-credit-card.js';

		if ( ! file_exists( $asset_path ) ) {
			return array();
		}

		// Register PagBank SDK for card encryption.
		wp_register_script(
			'pagbank-sdk',
			'https://assets.pagseguro.com.br/checkout-sdk-js/rc/dist/browser/pagseguro.min.js',
			array(),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		wp_register_script(
			'pagbank-credit-card-blocks',
			plugins_url( 'dist/public/blocks/checkout-credit-card.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(
				'react',
				'react-jsx-runtime',
				'wc-blocks-registry',
				'wc-price-format',
				'wc-settings',
				'wp-api-fetch',
				'wp-data',
				'wp-html-entities',
				'wp-element',
				'pagbank-sdk',
			),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		wp_localize_script(
			'pagbank-credit-card-blocks',
			'pagbank_credit_card_data',
			array(
				'plugin_url' => plugins_url( '', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			)
		);

		PaymentGateways::enqueue_card_form_styles();

		// A handle of its own: the one of the form may already be printed, and WooCommerce calls this more than once.
		if ( ! wp_style_is( 'pagbank-blocks-saved-cards', 'registered' ) ) {
			wp_register_style( 'pagbank-blocks-saved-cards', false, array(), PAGBANK_WOOCOMMERCE_VERSION );
			wp_add_inline_style( 'pagbank-blocks-saved-cards', SavedCards::get_blocks_css( SavedCards::get_cards( $this->name ) ) );
		}

		wp_enqueue_style( 'pagbank-blocks-saved-cards' );

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'pagbank-credit-card-blocks', 'pagbank-for-woocommerce' );
		}

		return array( 'pagbank-credit-card-blocks' );
	}

	/**
	 * Returns an array of script handles to enqueue for the admin.
	 */
	public function get_payment_method_script_handles_for_admin(): array {
		return $this->get_payment_method_script_handles();
	}

	/**
	 * Returns an array of data to be exposed to the payment method script.
	 */
	public function get_payment_method_data(): array {
		$environment  = $this->get_setting( 'environment', 'sandbox' );
		$connect      = new Connect( $environment );
		$connect_data = $connect->get_data();

		$installments_enabled               = 'yes' === $this->get_setting( 'installments_enabled', 'no' );
		$maximum_installments               = (int) $this->get_setting( 'maximum_installments', 12 );
		$transfer_of_interest_enabled       = 'yes' === $this->get_setting( 'transfer_of_interest_enabled', 'no' );
		$maximum_installments_interest_free = (int) $this->get_setting( 'maximum_installments_interest_free', 1 );

		// 3DS settings.
		$threeds_enabled               = 'yes' === $this->get_setting( 'threeds_enabled', 'no' );
		$threeds_allow_unauthenticated = ThreeDSAuthentication::is_unauthenticated_allowed( (array) $this->settings );

		// Calculate fixed installments plan if transfer of interest is disabled.
		$installments_plan = array();
		if ( $installments_enabled && ! $transfer_of_interest_enabled ) {
			$cart_total        = WC()->cart ? WC()->cart->get_total( 'edit' ) : 0;
			$amount_in_cents   = Helpers::format_money_cents( $cart_total );
			$installments_plan = ApiHelpers::get_installments_plan_no_interest( $amount_in_cents, $maximum_installments );
		}

		return array(
			'title'                              => $this->get_setting( 'title', __( 'Credit card', 'pagbank-for-woocommerce' ) ),
			'description'                        => $this->get_setting( 'description', '' ),
			'icon'                               => $this->gateway ? $this->gateway->icon : '',
			'logo_url' => plugins_url( 'dist/images/logos/logo-pagbank.png', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			'can_guest_checkout' => 'yes' === get_option( 'woocommerce_enable_guest_checkout' ),
			'supports'                           => $this->get_supported_features(),
			'card_public_key'                    => isset( $connect_data['public_key'] ) ? $connect_data['public_key'] : null,
			'installments_enabled'               => $installments_enabled,
			'maximum_installments'               => $maximum_installments,
			'transfer_of_interest_enabled'       => $transfer_of_interest_enabled,
			'maximum_installments_interest_free' => $maximum_installments_interest_free,
			'installments_plan'                  => $installments_plan,
			'api_installments_url'               => $this->gateway ? $this->gateway->get_api_installments_url() : '',
			'nonce'                              => wp_create_nonce( 'pagbank_get_installments' ),
			// 3DS settings.
			'threeds_enabled'                    => $threeds_enabled,
			'threeds_allow_unauthenticated'      => $threeds_allow_unauthenticated,
			'api_3ds_session_url'                => $this->gateway ? $this->gateway->get_api_3ds_session_url() : '',
			'threeds_nonce'                      => wp_create_nonce( 'pagbank_get_3ds_session' ),
			'threeds_saved_cards'                => (object) ( $this->gateway ? $this->gateway->get_saved_cards_requiring_threeds() : array() ),
			'sandbox_cards'                      => $this->gateway ? $this->gateway->get_sandbox_cards() : null,
			'saved_cards'                        => (object) SavedCards::get_cards( $this->name ),
			'messages'                           => array(
				'card_unavailable'              => __( 'Unable to process the card. Please reload the page and try again, or use a different payment method.', 'pagbank-for-woocommerce' ),
				'invalid_public_key'            => __( 'Invalid public key.', 'pagbank-for-woocommerce' ),
				'invalid_holder_name'           => __( 'Invalid cardholder name.', 'pagbank-for-woocommerce' ),
				'invalid_card_number'           => __( 'Invalid card number.', 'pagbank-for-woocommerce' ),
				'invalid_card_expiry_date'      => __( 'Invalid card expiry date.', 'pagbank-for-woocommerce' ),
				'invalid_security_code'         => __( 'Invalid security code.', 'pagbank-for-woocommerce' ),
				'invalid_encrypted_card'        => __( 'Encrypted card not found.', 'pagbank-for-woocommerce' ),
				'invalid_card_bin'              => __( 'Card BIN not found.', 'pagbank-for-woocommerce' ),
				'installments_error'            => __( 'Failed to load installments. Please try again.', 'pagbank-for-woocommerce' ),
				// 3DS messages.
				'threeds_unavailable'           => __( 'Unable to validate the card right now. Please try again or use a different payment method.', 'pagbank-for-woocommerce' ),
				'threeds_auth_error'            => __( 'Unable to validate your card. Please try again or use a different card.', 'pagbank-for-woocommerce' ),
				'threeds_change_payment_method' => __( 'This card cannot be authenticated. Please use a different payment method.', 'pagbank-for-woocommerce' ),
				'invalid_cellphone'             => __( 'The cellphone number is not valid.', 'pagbank-for-woocommerce' ),
				'threeds_not_supported'         => __( 'The card cannot be authenticated. Please use a different payment method.', 'pagbank-for-woocommerce' ),
			),
			// Subscription support.
			'cart_has_subscription'              => $this->gateway ? $this->gateway->is_paying_subscription() : false,
		);
	}

	/**
	 * Returns an array of supported features.
	 */
	public function get_supported_features(): array {
		$gateway = $this->gateway;

		if ( ! $gateway ) {
			return array();
		}

		return array_filter( $gateway->supports, array( $gateway, 'supports' ) );
	}
}
