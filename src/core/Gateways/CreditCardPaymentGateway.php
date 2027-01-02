<?php
/**
 * Credit card payment gateway.
 *
 * @package PagBank_WooCommerce\Gateways
 */

namespace PagBank_WooCommerce\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use PagBank_WooCommerce\Gateways\Traits\CardFormTrait;
use PagBank_WooCommerce\Gateways\Traits\ReactSettingsTrait;
use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\CardCheck;
use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\Connect;
use PagBank_WooCommerce\Presentation\DeclineReasons;
use PagBank_WooCommerce\Presentation\GatewayAccess;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\InstallmentInterest;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PagBank_WooCommerce\Presentation\OrderPayFields;
use PagBank_WooCommerce\Presentation\PaymentDetails;
use PagBank_WooCommerce\Presentation\PaymentToken;
use PagBank_WooCommerce\Presentation\SandboxCards;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use WC_Customer;
use WC_Order;
use WC_Payment_Gateway_CC;
use WC_Payment_Token;
use WC_Payment_Tokens;
use WC_Subscriptions_Cart;
use WC_Subscriptions_Change_Payment_Gateway;
use WooCommerce;
use WP_Error;

/**
 * Class CreditCardPaymentGateway.
 */
class CreditCardPaymentGateway extends WC_Payment_Gateway_CC {

	use ReactSettingsTrait;
	use CardFormTrait;

	/**
	 * Saved card that pays the renewals, on the subscription and on the renewal orders copied from it.
	 */
	private const SUBSCRIPTION_TOKEN_META = '_pagbank_payment_token_id';

	/**
	 * Card the customer paid a failed renewal with, on the renewal order. Apart from the card of the
	 * subscription, which stays the one to charge while this payment is not confirmed.
	 */
	private const RENEWAL_TOKEN_META = '_pagbank_renewal_payment_token_id';

	/**
	 * Api instance.
	 */
	public Api $api;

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
	public bool $logs_enabled;

	/**
	 * Installments enabled.
	 */
	public bool $installments_enabled;

	/**
	 * Maximum installments.
	 */
	public int $maximum_installments;

	/**
	 * Transfer of interest enabled.
	 */
	public bool $transfer_of_interest_enabled;

	/**
	 * Maximum installments interest free.
	 */
	public int $maximum_installments_interest_free;

	/**
	 * 3DS authentication enabled.
	 */
	public bool $threeds_enabled;

	/**
	 * Accept payments without 3DS authentication: cards not eligible for 3DS and charges not authenticated.
	 */
	public bool $threeds_allow_unauthenticated;

	/**
	 * How often a saved card goes through 3DS (ThreeDSAuthentication::SAVED_CARDS_*).
	 */
	public string $threeds_saved_cards;

	/**
	 * Card type.
	 *
	 * @var string (CREDIT_CARD, DEBIT_CARD)
	 */
	public string $card_type;

	/**
	 * Card field prefix.
	 *
	 * To share gateway fields between credit and debit cards, we need to use a prefix to identify the fields.
	 */
	public string $card_field_prefix;

	/**
	 * CreditCardPaymentGateway constructor.
	 */
	public function __construct() {
		$this->id                = 'pagbank_credit_card';
		$this->icon              = plugins_url( 'dist/images/icons/card.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
		$this->card_type         = 'CREDIT_CARD';
		$this->card_field_prefix = 'pagbank_credit_card';
		$this->method_title      = __( 'PagBank Credit Card', 'pagbank-for-woocommerce' );
		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		$this->method_description = __( 'Accept credit card payments in a transparent checkout, with up to 18 installments (subject to approval), 3D Secure authentication, tokenization for future purchases and full or partial online refunds.', 'pagbank-for-woocommerce' );
		$this->has_fields         = true;
		$this->supports           = array(
			'products',
			'tokenization',
			'refunds',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'subscription_payment_method_change',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
			'multiple_subscriptions',
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title        = $this->get_option( 'title' );
		$this->environment  = $this->get_option( 'environment' );
		$this->logs_enabled = 'yes' === $this->get_option( 'logs_enabled' );
		$this->connect      = new Connect( $this->environment );
		$this->api          = new Api( $this->environment, $this->logs_enabled ? $this->id : null );

		$this->installments_enabled               = 'yes' === $this->get_option( 'installments_enabled' );
		$this->maximum_installments               = (int) $this->get_option( 'maximum_installments' );
		$this->transfer_of_interest_enabled       = 'yes' === $this->get_option( 'transfer_of_interest_enabled' );
		$maximum_installments_interest_free       = (int) $this->get_option( 'maximum_installments_interest_free' );
		$this->maximum_installments_interest_free = 1 === $maximum_installments_interest_free ? 0 : $maximum_installments_interest_free;

		$this->threeds_enabled               = 'yes' === $this->get_option( 'threeds_enabled' );
		$this->threeds_allow_unauthenticated = ThreeDSAuthentication::is_unauthenticated_allowed( $this->settings );
		$this->threeds_saved_cards           = (string) $this->get_option( ThreeDSAuthentication::SAVED_CARDS_OPTION, ThreeDSAuthentication::SAVED_CARDS_EVERY_PURCHASE );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		if ( $this->card_type === 'CREDIT_CARD' ) {
			add_action( 'woocommerce_api_' . $this->id . '_installments', array( $this, 'get_installments' ) );
		}

		add_action( 'woocommerce_api_' . $this->id . '_3ds_session', array( $this, 'get_3ds_session' ) );
		add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'scheduled_subscription_payment' ), 10, 2 );
		add_action( 'woocommerce_subscription_failing_payment_method_updated_' . $this->id, array( $this, 'update_failing_subscription_card' ), 10, 2 );
		add_filter( 'woocommerce_get_customer_payment_tokens', array( $this, 'filter_customer_tokens' ), 10, 3 );
		add_filter( 'woocommerce_subscription_payment_meta', array( $this, 'filter_subscription_payment_meta' ), 10, 2 );

		$this->is_available_validation();
	}

	/**
	 * Load the settings, carrying over the legacy key of the 3DS authentication setting.
	 */
	public function init_settings(): void {
		parent::init_settings();

		$this->settings = ThreeDSAuthentication::migrate_legacy_option( $this->settings );
	}

	/**
	 * Get installment options for select fields.
	 *
	 * By default returns options from 1x to 12x.
	 * If PAGBANK_FEATURE_FLAG_18X_INSTALLMENTS_ENABLED constant is defined,
	 * extends the options to include 13x through 18x.
	 *
	 * @return array Associative array of installment options.
	 */
	private function get_installment_options( bool $is_interest_free = false ): array {
		$options = array();
		$max     = true === Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_18X_INSTALLMENTS_ENABLED' ) ? 18 : 12;

		if ( $is_interest_free ) {
			$options['0'] = '1x';
			$options['1'] = '1x'; // Kept for backwards compatibility (converted to 0 at runtime).
			$start        = 2;
		} else {
			$start = 1;
		}

		for ( $i = $start; $i <= $max; $i++ ) {
			$options[ (string) $i ] = "{$i}x";
		}

		return $options;
	}

	/**
	 * Initialize form fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'                                 => array(
				'title'   => __( 'Enable/Disable', 'pagbank-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable credit card', 'pagbank-for-woocommerce' ),
				'default' => 'no',
			),
			'access'                                  => GatewayAccess::get_form_field(),
			'environment'                             => array(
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
			'pagbank_connect'                         => array(
				'title'       => __( 'PagBank account', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Connect your PagBank account to accept payments.', 'pagbank-for-woocommerce' ),
			),
			'title'                                   => array(
				'title'       => __( 'Title', 'pagbank-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'This controls the title the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Credit card', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'                             => array(
				'title'       => __( 'Description', 'pagbank-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description the customer sees during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => __( 'Fill in your credit card details in the form below:', 'pagbank-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'installments_enabled'                    => array(
				'title'             => __( 'Installment payments', 'pagbank-for-woocommerce' ),
				'type'              => 'checkbox',
				'label'             => __( 'Enable installments', 'pagbank-for-woocommerce' ),
				'description'       => __( 'This enables installments during checkout.', 'pagbank-for-woocommerce' ),
				'default'           => 'no',
				'desc_tip'          => true,
				'custom_attributes' => array(
					'data-toggle' => implode(
						',',
						array(
							'#' . $this->get_field_key( 'maximum_installments' ),
							'#' . $this->get_field_key( 'transfer_of_interest_enabled' ),
						)
					),
				),
			),
			'maximum_installments'                    => array(
				'title'       => __( 'Maximum installments', 'pagbank-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'This sets the maximum number of installments during checkout.', 'pagbank-for-woocommerce' ),
				'default'     => '12',
				'options'     => $this->get_installment_options(),
				'desc_tip'    => true,
			),
			'transfer_of_interest_enabled'            => array(
				'title'             => __( 'Interest pass-through', 'pagbank-for-woocommerce' ),
				'type'              => 'checkbox',
				'label'             => __( 'Enable interest pass-through', 'pagbank-for-woocommerce' ),
				// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				'description'       => __( 'This passes the installment interest on to the customer during checkout. By default, installments are interest-free. This unlocks the option to set the number of interest-free installments.', 'pagbank-for-woocommerce' ),
				'default'           => 'no',
				'desc_tip'          => true,
				'custom_attributes' => array(
					'data-toggle' => implode(
						',',
						array(
							'#' . $this->get_field_key( 'maximum_installments_interest_free' ),
						)
					),
				),
			),
			'maximum_installments_interest_free'      => array(
				'title'       => __( 'Maximum interest-free installments', 'pagbank-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'This sets the number of installments that will be interest-free.', 'pagbank-for-woocommerce' ),
				'default'     => '0',
				'options'     => $this->get_installment_options( true ),
				'desc_tip'    => true,
			),
			'threeds_enabled'                         => array(
				'title'       => __( '3DS authentication', 'pagbank-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable 3DS authentication', 'pagbank-for-woocommerce' ),
				'description' => __( 'Adds an extra layer of security and shifts fraud liability to the issuing bank on authenticated transactions.', 'pagbank-for-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => true,
			),
			ThreeDSAuthentication::OPTION             => array(
				'title'       => __( 'Payments without 3DS authentication', 'pagbank-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Accept payments without 3DS authentication (no liability shift)', 'pagbank-for-woocommerce' ),
				// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				'description' => __( 'Accepts cards that are not eligible for 3DS and charges the issuer did not authenticate. These payments have no liability shift: the store bears fraud chargebacks. When off, they are cancelled immediately and the customer is asked to use another card.', 'pagbank-for-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => false,
			),
			ThreeDSAuthentication::SAVED_CARDS_OPTION => array(
				'title'       => __( '3DS on saved cards', 'pagbank-for-woocommerce' ),
				'type'        => 'select',
				// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				'description' => __( 'With "Only once per card", the customer authenticates when adding the card or on the first purchase with it. On the following purchases, the store bears fraud chargebacks.', 'pagbank-for-woocommerce' ),
				'default'     => ThreeDSAuthentication::SAVED_CARDS_EVERY_PURCHASE,
				'options'     => array(
					ThreeDSAuthentication::SAVED_CARDS_EVERY_PURCHASE => __( 'On every purchase', 'pagbank-for-woocommerce' ),
					ThreeDSAuthentication::SAVED_CARDS_ONCE => __( 'Only once per card', 'pagbank-for-woocommerce' ),
				),
				'desc_tip'    => false,
			),
			'logs_enabled'                            => array(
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
	 * Enqueue scripts in tokenization form.
	 */
	public function tokenization_script(): void {
		wp_enqueue_script( 'pagbank-sdk', 'https://assets.pagseguro.com.br/checkout-sdk-js/rc/dist/browser/pagseguro.min.js', array(), PAGBANK_WOOCOMMERCE_VERSION, true );

		wp_enqueue_script(
			'pagbank-checkout-credit-card',
			plugins_url( 'dist/public/legacy/checkout-credit-card.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array( 'jquery' ),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		wp_scripts()->add_data( 'pagbank-checkout-credit-card', 'pagbank_script', true );

		$connect_data = $this->connect->get_data();

		$gateway_config = array(
			'gateway_id'        => $this->id,
			'card_field_prefix' => $this->card_field_prefix,
			'card_type'         => $this->card_type,
			'messages'          => array(
				'inputs_not_found'              => __( 'Fields not found.', 'pagbank-for-woocommerce' ),
				'card_unavailable'              => __( 'Unable to process the card. Please reload the page and try again, or use a different payment method.', 'pagbank-for-woocommerce' ),
				'invalid_public_key'            => __( 'Invalid public key.', 'pagbank-for-woocommerce' ),
				'invalid_holder_name'           => __( 'Invalid cardholder name.', 'pagbank-for-woocommerce' ),
				'invalid_card_number'           => __( 'Invalid card number.', 'pagbank-for-woocommerce' ),
				'invalid_card_expiry_date'      => __( 'Invalid card expiry date.', 'pagbank-for-woocommerce' ),
				'invalid_security_code'         => __( 'Invalid security code.', 'pagbank-for-woocommerce' ),
				'invalid_encrypted_card'        => __( 'Encrypted card not found.', 'pagbank-for-woocommerce' ),
				'invalid_card_bin'              => __( 'Card BIN not found.', 'pagbank-for-woocommerce' ),
				// 3DS messages.
				'threeds_unavailable'           => __( 'Unable to validate the card right now. Please try again or use a different payment method.', 'pagbank-for-woocommerce' ),
				'threeds_auth_error'            => __( 'Unable to validate your card. Please try again or use a different card.', 'pagbank-for-woocommerce' ),
				'threeds_change_payment_method' => __( 'This card cannot be used. Please use a different payment method.', 'pagbank-for-woocommerce' ),
				'invalid_cellphone'             => __( 'The cellphone number is not valid.', 'pagbank-for-woocommerce' ),
				'threeds_not_supported'         => __( 'The card cannot be authenticated. Please use a different payment method.', 'pagbank-for-woocommerce' ),
				'installments_error'            => __( 'Unable to calculate the installments. Please try again.', 'pagbank-for-woocommerce' ),
				'installments_required'         => __( 'Please select the number of installments.', 'pagbank-for-woocommerce' ),
			),
			'settings'          => array(
				'installments_enabled'               => $this->installments_enabled,
				'maximum_installments'               => $this->maximum_installments,
				'transfer_of_interest_enabled'       => $this->transfer_of_interest_enabled,
				'maximum_installments_interest_free' => $this->maximum_installments_interest_free,
				// WooCommerce prints the page of a refused payment in the same request, so nothing has to be stored.
				'chosen_installments'                => absint( $this->get_posted_field( $this->card_field_prefix . '-installments' ) ),
				'card_public_key'                    => isset( $connect_data['public_key'] ) ? $connect_data['public_key'] : null,
				// 3DS settings.
				'threeds_enabled'                    => $this->threeds_enabled,
				'threeds_allow_unauthenticated'      => $this->threeds_allow_unauthenticated,
				'api_3ds_session_url'                => $this->get_api_3ds_session_url(),
				'threeds_nonce'                      => wp_create_nonce( 'pagbank_get_3ds_session' ),
				'threeds_saved_cards'                => (object) $this->get_saved_cards_requiring_threeds(),
				'environment'                        => $this->environment,
				'sandbox_cards'                      => $this->get_sandbox_cards(),
			),
		);

		// Each gateway pushes itself into a shared registry so the single legacy
		// script can drive both the credit and debit gateways when both render
		// on the same page.
		wp_add_inline_script(
			'pagbank-checkout-credit-card',
			'window.PagBankLegacyCheckoutGateways = window.PagBankLegacyCheckoutGateways || {};'
			. ' window.PagBankLegacyCheckoutGateways[' . wp_json_encode( $this->id ) . '] = '
			. wp_json_encode( $gateway_config ) . ';',
			'before'
		);

		// WooCommerce's script toggles the saved cards, which only the checkout lists.
		if ( ! $this->is_adding_card() ) {
			parent::tokenization_script();
		}
	}

	/**
	 * Test cards that work with the settings of this gateway, or null outside the sandbox.
	 */
	public function get_sandbox_cards(): ?array {
		return SandboxCards::get( $this->environment, $this->card_type, $this->threeds_enabled, $this->threeds_allow_unauthenticated );
	}

	/**
	 * Get installments.
	 *
	 * @throws Exception When card type does not support installments.
	 */
	public function get_installments(): void {
		if ( $this->card_type !== 'CREDIT_CARD' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception message.
			throw new Exception( __( 'The payment method does not support installments.', 'pagbank-for-woocommerce' ) );
		}

		$nonce                              = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : null;
		$maximum_installments               = (int) $this->maximum_installments;
		$maximum_installments_interest_free = min( (int) $this->maximum_installments_interest_free, $maximum_installments );
		$card_bin                           = isset( $_GET['card_bin'] ) ? sanitize_text_field( wp_unslash( $_GET['card_bin'] ) ) : null;
		$payment_token                      = isset( $_GET['payment_token'] ) ? sanitize_text_field( wp_unslash( $_GET['payment_token'] ) ) : null;
		$amount                             = isset( $_GET['amount'] ) ? (float) sanitize_text_field( wp_unslash( $_GET['amount'] ) ) : null;
		$amount_in_cents                    = Helpers::format_money_cents( $amount );

		if ( ! wp_verify_nonce( $nonce, 'pagbank_get_installments' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid nonce.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		}

		if ( false === $this->installments_enabled ) {
			wp_send_json_error(
				array(
					'message' => __( 'Installments are not enabled.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		}

		if ( false === $this->transfer_of_interest_enabled ) {
			wp_send_json_error(
				array(
					'message' => __( 'Interest pass-through is not enabled.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		}

		if ( empty( $card_bin ) && empty( $payment_token ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Either "card_bin" or "payment_token" is required.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		} elseif ( $card_bin && $payment_token ) {
			wp_send_json_error(
				array(
					'message' => __( 'You cannot send "card_bin" and "payment_token" at the same time.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		}

		if ( $payment_token && ! $card_bin ) {

			/**
			 * Convert to PaymentToken.
			 *
			 * @var PaymentToken
			 */
			$token = WC_Payment_Tokens::get( $payment_token );

			if ( null === $token || get_current_user_id() !== $token->get_user_id() ) {
				wp_send_json_error(
					array(
						'message' => __( 'Invalid payment token.', 'pagbank-for-woocommerce' ),
					),
					400
				);

				return;
			}

			if ( $token->get_type() !== 'PagBank_CC' ) {
				wp_send_json_error(
					array(
						'message' => __( 'Oops, there was an error with the payment token.', 'pagbank-for-woocommerce' ),
					),
					400
				);

				return;
			}

			$card_bin = $token->get_bin();
		}

		$charge_fees = $this->api->charge_fees( $amount_in_cents, $maximum_installments, $maximum_installments_interest_free, $card_bin );

		if ( is_wp_error( $charge_fees ) ) {
			wp_send_json_error(
				array(
					'message' => $charge_fees->get_error_message(),
				),
				500
			);
			return;
		}

		$key                = array_key_first( $charge_fees['payment_methods']['credit_card'] );
		$installments_plans = $charge_fees['payment_methods']['credit_card'][ $key ]['installment_plans'];

		/**
		 * Installment plans offered to the customer.
		 *
		 * @param array                    $installments_plans Plans PagBank calculated.
		 * @param int                      $amount_in_cents    Amount being paid, without interest.
		 * @param string                   $card_bin           First digits of the card.
		 * @param CreditCardPaymentGateway $gateway            Gateway.
		 */
		$installments_plans = (array) apply_filters( 'pagbank_installment_plans', $installments_plans, $amount_in_cents, (string) $card_bin, $this );

		$mapped_installments = array_map(
			function ( $plan ) {
				$installment_value = Helpers::format_money( $plan['installment_value'] / 100 );

				if ( $plan['interest_free'] ) {
					// translators: %1$d: number of installments, %2$s: installment value.
					$title = sprintf( __( '%1$dx of %2$s interest-free', 'pagbank-for-woocommerce' ), $plan['installments'], $installment_value );
				} else {
					$total = Helpers::format_money( $plan['amount']['value'] / 100 );
					// translators: 1: installments, 2: installment value, 3: installment total.
					$title = sprintf( __( '%1$dx of %2$s with interest (%3$s)', 'pagbank-for-woocommerce' ), $plan['installments'], $installment_value, $total );
				}

				return array(
					'installments'      => $plan['installments'],
					'installment_value' => $plan['installment_value'],
					'interest_free'     => $plan['interest_free'],
					'title'             => $title,
					'amount'            => $plan['amount']['value'],
				);
			},
			$installments_plans
		);

		wp_send_json_success(
			$mapped_installments
		);
	}

	/**
	 * Handle add payment method form.
	 *
	 * @return array Result.
	 */
	public function add_payment_method(): array {
		$user_id = get_current_user_id();

		$data = ApiHelpers::get_card_check_payment_data(
			CardCheck::get_billing_order( new WC_Customer( $user_id ) ),
			$user_id,
			(string) $this->get_posted_field( $this->card_field_prefix . '-encrypted-card' ),
			(string) $this->get_posted_field( $this->card_field_prefix . '-card-holder' ),
			$this->threeds_enabled ? $this->get_posted_threeds_field( 'id' ) : null
		);

		try {
			$check = $this->check_card( $data, $this->threeds_enabled );
		} catch ( Exception $ex ) {
			return $this->fail_add_payment_method( $ex->getMessage() );
		}

		$this->save_card( $user_id, $check['card'], $check['threeds_status'] );

		return array(
			'result'   => 'success',
			'redirect' => wc_get_endpoint_url( 'payment-methods' ),
		);
	}

	/**
	 * Charge and refund a card to know that it works.
	 *
	 * @param array         $data         Request from ApiHelpers::get_card_check_payment_data().
	 * @param bool          $uses_threeds Whether the charge must be authenticated.
	 * @param WC_Order|null $subscription Subscription the data comes from, whose form can correct it.
	 *
	 * @return array{card: array, threeds_status: string} Card returned by PagBank and its 3DS outcome.
	 *
	 * @throws Exception With the customer message, when the card cannot be used.
	 */
	private function check_card( array $data, bool $uses_threeds, ?WC_Order $subscription = null ): array {
		$response = $this->api->create_order( $data, ApiHelpers::get_create_order_idempotency_key( $data ) );

		if ( is_wp_error( $response ) ) {
			$errors = OrderErrorAlerts::parse_errors( $response->get_error_data() );

			if ( $subscription ) {
				OrderPayFields::remember_refused_fields( $subscription, $errors );
			}

			throw new Exception(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only shown through wc_add_notice().
				OrderErrorAlerts::get_customer_fixable_message( $errors )
					?? __( 'We could not verify this card. Please try again or use another card.', 'pagbank-for-woocommerce' )
			);
		}

		$charge = $response['charges'][0];

		if ( 'DECLINED' === $charge['status'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only shown through wc_add_notice().
			throw new Exception( DeclineReasons::get_customer_message( $charge ) );
		}

		CardCheck::refund( $this->api, $this->environment, (string) $response['id'], (string) $charge['id'] );

		if ( 'PAID' !== $charge['status'] || ! isset( $charge['payment_method']['card']['id'] ) ) {
			throw new Exception( esc_html__( 'We could not verify this card. Please try again or use another card.', 'pagbank-for-woocommerce' ) );
		}

		$threeds_status = $uses_threeds ? ThreeDSAuthentication::classify( $charge, $this->is_unsupported_threeds_accepted() ) : '';

		if ( $uses_threeds && ThreeDSAuthentication::should_reject( $this->threeds_allow_unauthenticated, $threeds_status ) ) {
			throw new Exception( esc_html__( 'Your bank did not authenticate this card, so it was not saved. Please use another card.', 'pagbank-for-woocommerce' ) );
		}

		return array(
			'card'           => $charge['payment_method']['card'],
			'threeds_status' => $threeds_status,
		);
	}

	/**
	 * Change the card that pays the renewals of a subscription.
	 *
	 * WooCommerce Subscriptions asks for a payment of zero. The card is checked like the ones added in
	 * My Account: a charge of the subscription itself would be split and send webhooks as if it were an order.
	 *
	 * @param WC_Order $subscription Subscription.
	 */
	private function change_subscription_card( WC_Order $subscription ): array {
		$token_id     = $this->get_posted_field( 'wc-' . $this->id . '-payment-token' );
		$is_new_card  = null === $token_id || 'new' === $token_id;
		$saved_card   = $is_new_card ? null : WC_Payment_Tokens::get( $token_id );
		$uses_threeds = $is_new_card ? $this->threeds_enabled : $this->saved_card_requires_threeds( $saved_card );
		$user_id      = $subscription->get_customer_id();

		$data = ApiHelpers::get_card_check_payment_data(
			$subscription,
			$user_id,
			(string) $this->get_posted_field( $this->card_field_prefix . '-encrypted-card' ),
			$saved_card instanceof PaymentToken ? $saved_card->get_holder() : (string) $this->get_posted_field( $this->card_field_prefix . '-card-holder' ),
			$uses_threeds ? $this->get_posted_threeds_field( 'id' ) : null
		);

		if ( $saved_card instanceof PaymentToken ) {
			$data['charges'][0]['payment_method']['card'] = array(
				'id'  => $saved_card->get_token(),
				'cvv' => $this->get_posted_field( $this->card_field_prefix . '-card-cvc' ),
			);
		}

		$data['charges'][0]['recurring'] = array( 'type' => 'INITIAL' );

		try {
			$check = $this->check_card( $data, $uses_threeds, $subscription );
		} catch ( Exception $ex ) {
			wc_add_notice( $ex->getMessage(), 'error' );

			return array( 'result' => 'failure' );
		}

		$save_card = $is_new_card && null !== $this->get_posted_field( 'wc-' . $this->id . '-new-payment-method' );
		$token     = $this->save_card( $save_card ? $user_id : 0, $check['card'], $check['threeds_status'] );

		$this->save_card_threeds_status( $saved_card, $check['threeds_status'] );

		$subscription->update_meta_data( self::SUBSCRIPTION_TOKEN_META, $token->get_id() );
		$subscription->save();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $subscription ),
		);
	}

	/**
	 * Tell WooCommerce Subscriptions which card to copy when the customer changes all subscriptions at once.
	 *
	 * Only then: in the admin and in the REST API, this data becomes a field to edit.
	 *
	 * @param mixed $payment_meta Payment meta by gateway.
	 * @param mixed $subscription Subscription.
	 *
	 * @return mixed
	 */
	public function filter_subscription_payment_meta( $payment_meta = array(), $subscription = null ) {
		if ( 'CREDIT_CARD' !== $this->card_type || ! is_array( $payment_meta ) || ! $subscription instanceof WC_Order || ! $this->is_changing_subscription_card() ) {
			return $payment_meta;
		}

		$payment_meta[ $this->id ] = array(
			'post_meta' => array(
				self::SUBSCRIPTION_TOKEN_META => array(
					'value' => $subscription->get_meta( self::SUBSCRIPTION_TOKEN_META ),
					'label' => __( 'Credit card', 'pagbank-for-woocommerce' ),
				),
			),
		);

		return $payment_meta;
	}

	/**
	 * Show why the card was not added.
	 *
	 * @param string $message Customer message.
	 */
	private function fail_add_payment_method( string $message ): array {
		wc_add_notice( $message, 'error' );

		// WooCommerce adds a generic notice of its own on 'failure'; an empty result keeps only ours.
		return array( 'result' => '' );
	}

	/**
	 * Whether the customer is adding a card in My Account.
	 */
	private function is_adding_card(): bool {
		return is_add_payment_method_page();
	}

	/**
	 * Whether the customer is changing the card of a subscription in My Account.
	 */
	private function is_changing_subscription_card(): bool {
		return class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) && WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment;
	}

	/**
	 * Whether the card being typed will pay the renewals of a subscription.
	 */
	public function is_paying_subscription(): bool {
		return ! $this->is_adding_card()
			&& ( $this->is_changing_subscription_card() || $this->is_charging_subscription() );
	}

	/**
	 * Whether the customer chooses installments: there are none for a card check, such as the one of a free trial,
	 * nor for a subscription or its renewal.
	 */
	private function takes_installments(): bool {
		return $this->installments_enabled && ! $this->is_adding_card() && ! $this->is_changing_subscription_card() && ! $this->is_charging_subscription() && $this->get_total_to_pay() > 0;
	}

	/**
	 * Whether the checkout shows a plan with this many installments for the total being paid.
	 *
	 * @param int $installments Installments.
	 */
	private function is_plan_offered( int $installments ): bool {
		// PagBank calculates the plans with interest: get_transfer_of_interest_fee() looks for the chosen one.
		if ( $this->transfer_of_interest_enabled || ! $this->takes_installments() ) {
			return true;
		}

		return $installments <= count( ApiHelpers::get_installments_plan_no_interest( $this->get_total_to_pay(), $this->maximum_installments ) );
	}

	/**
	 * Whether the order being paid, or the cart, is charged as a subscription, which `process_payment()` never splits.
	 */
	private function is_charging_subscription(): bool {
		$order = wc_get_order( get_query_var( 'order-pay' ) );

		return $order instanceof WC_Order
			? $this->order_contains_subscription( $order ) || $this->is_failed_renewal( $order )
			: $this->cart_contains_subscription() || $this->cart_contains_failed_renewal();
	}

	/**
	 * Total in cents of the order being paid, or of the cart.
	 */
	private function get_total_to_pay(): int {
		$order = wc_get_order( get_query_var( 'order-pay' ) );

		return Helpers::format_money_cents( $order instanceof WC_Order ? $order->get_total() : WC()->cart->get_totals()['total'] );
	}

	/**
	 * Whether the customer's billing data allows charging, and authenticating, a card outside the checkout.
	 */
	private function has_billing_data_to_add_card(): bool {
		$customer = new WC_Customer( get_current_user_id() );

		if ( ! ApiHelpers::has_customer_data( CardCheck::get_billing_order( $customer ) ) ) {
			return false;
		}

		if ( ! $this->threeds_enabled ) {
			return true;
		}

		return Helpers::is_valid_cellphone( ApiHelpers::get_cellphone( $customer ) )
			&& '' !== $customer->get_billing_address_1()
			&& '' !== (string) $customer->get_meta( 'billing_number' )
			&& '' !== $customer->get_billing_city()
			&& '' !== $customer->get_billing_state()
			&& '' !== $customer->get_billing_postcode();
	}

	/**
	 * Message asking for the billing data a card needs, with the link to fill it in.
	 */
	private function get_missing_billing_data_message(): string {
		return sprintf(
			/* translators: 1: opening link tag, 2: closing link tag. */
			__( 'To add a card, first %1$scomplete your billing address%2$s with your full name, CPF or CNPJ and cellphone.', 'pagbank-for-woocommerce' ),
			'<a href="' . esc_url( wc_get_endpoint_url( 'edit-address', 'billing', wc_get_page_permalink( 'myaccount' ) ) ) . '">',
			'</a>'
		);
	}

	/**
	 * Filter customer tokens.
	 *
	 * @param array  $tokens Customer tokens.
	 * @param int    $customer_id Customer ID.
	 * @param string $gateway_id Gateway ID.
	 *
	 * @return array The filtered tokens.
	 */
	public function filter_customer_tokens( array $tokens, int $customer_id, string $gateway_id ): array {
		if ( $gateway_id !== $this->id ) {
			return $tokens;
		}

		$connect_data = $this->connect->get_data();

		if ( ! $connect_data ) {
			return array();
		}

		$tokens = array_filter(
			$tokens,
			function ( $token ) use ( $connect_data ) {
				return $token->get_connect_account_id() === $connect_data['account_id'];
			}
		);

		return $tokens;
	}

	/**
	 * Checkout payment fields.
	 */
	public function payment_fields(): void {
		if ( $this->is_adding_card() ) {
			$this->add_card_fields();
			return;
		}

		if ( ! is_checkout() ) {
			echo '<p>' . esc_html( __( 'You can only add a card during checkout.', 'pagbank-for-woocommerce' ) ) . '</p>';
			return;
		}

		$this->tokenization_script();

		echo '<div class="pagbank-saved-cards">';
		$this->saved_payment_methods();
		$this->open_card_form();
		$this->form();
		if ( $this->takes_installments() ) {
			$this->installments_fields();
		}
		$this->save_payment_method_checkbox();
		$this->close_card_form( __( 'Secure payment with', 'pagbank-for-woocommerce' ) );
		echo '</div>';
	}

	/**
	 * Fields to add a card in My Account.
	 */
	private function add_card_fields(): void {
		if ( ! $this->has_billing_data_to_add_card() ) {
			echo '<p>' . wp_kses_post( $this->get_missing_billing_data_message() ) . '</p>';
			return;
		}

		$this->tokenization_script();
		$this->open_card_form();
		$this->form();

		$amount = Helpers::format_money( CardCheck::AMOUNT );

		echo '<p class="pagbank-card-check-notice">' . wp_kses_post(
			$this->threeds_enabled
				/* translators: %s: charge amount. */
				? sprintf( __( 'To verify the card, we charge %s and refund it right away. Your bank may ask for a confirmation.', 'pagbank-for-woocommerce' ), $amount )
				/* translators: %s: charge amount. */
				: sprintf( __( 'To verify the card, we charge %s and refund it right away.', 'pagbank-for-woocommerce' ), $amount )
		) . '</p>';

		$this->close_card_form( __( 'Card protected by', 'pagbank-for-woocommerce' ) );
	}

	/**
	 * Snapshot of cart/order data used as the source for the 3DS payload on
	 * the legacy checkout. The TS side prefers live `#billing_*` fields when
	 * available and falls back to this snapshot — primarily for order-pay,
	 * where those fields are absent.
	 *
	 * @return array{
	 *     amount_cents: int,
	 *     customer: array{name: string, email: string, phone: string},
	 *     billingAddress: array{street: string, number: string, regionCode: string, country: string, city: string, postalCode: string}
	 * }
	 */
	private function get_threeds_snapshot(): array {
		$order_id    = get_query_var( 'order-pay' );
		$is_checkout = empty( $order_id );
		$order       = $is_checkout ? null : wc_get_order( $order_id );

		if ( $is_checkout ) {
			$customer = WC()->customer;
			$total    = WC()->cart ? WC()->cart->get_totals()['total'] : 0;

			if ( $this->is_adding_card() ) {
				$total = CardCheck::AMOUNT;
			}

			$customer_name = $customer
				? ApiHelpers::sanitize_pagbank_name( $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name() )
				: '';

			if ( $customer && $this->is_adding_card() ) {
				$customer_name = ApiHelpers::get_order_customer_name( CardCheck::get_billing_order( $customer ) );
			}

			$email         = $customer ? $customer->get_billing_email() : '';
			$phone         = $customer ? ApiHelpers::get_cellphone( $customer ) : '';
			$street        = $customer ? $customer->get_billing_address_1() : '';
			$number        = $customer ? (string) $customer->get_meta( 'billing_number' ) : '';
			$state         = $customer ? $customer->get_billing_state() : '';
			$city          = $customer ? $customer->get_billing_city() : '';
			$postal_code   = $customer ? $customer->get_billing_postcode() : '';
		} else {
			$total = $order ? $order->get_total() : 0;

			if ( $this->is_changing_subscription_card() ) {
				$total = CardCheck::AMOUNT;
			}

			$customer_name = $order ? ApiHelpers::get_order_customer_name( $order ) : '';
			$email         = $order ? $order->get_billing_email() : '';
			$phone         = $order ? ApiHelpers::get_cellphone( $order ) : '';
			$street        = $order ? $order->get_billing_address_1() : '';
			$number        = $order ? (string) $order->get_meta( '_billing_number' ) : '';
			$state         = $order ? $order->get_billing_state() : '';
			$city          = $order ? $order->get_billing_city() : '';
			$postal_code   = $order ? $order->get_billing_postcode() : '';
		}

		return array(
			'amount_cents'   => Helpers::format_money_cents( $total ),
			'customer'       => array(
				// Name and e-mail take the same normalization the order API
				// applies, so the 3DS payload and the charge describe the
				// same customer.
				'name'  => $customer_name,
				'email' => ApiHelpers::sanitize_pagbank_email( $email ),
				'phone' => $phone,
			),
			'billingAddress' => array(
				'street'     => $street,
				'number'     => $number,
				'regionCode' => $state,
				'country'    => 'BRA',
				'city'       => $city,
				'postalCode' => preg_replace( '/\D/', '', (string) $postal_code ) ?? '',
			),
		);
	}

	/**
	 * Outputs fields for entering credit card information.
	 *
	 * @since 2.6.0
	 */
	public function form(): void {
		$is_paying_subscription = $this->is_paying_subscription();
		wp_enqueue_script( 'wc-credit-card-form' );

		// Snapshot of cart/order data used by the legacy 3DS flow.
		// On the regular checkout, the script prefers live `#billing_*` form
		// fields; this snapshot is the authoritative source for the order-pay
		// page (where those fields don't exist) and a fallback otherwise.
		$threeds_snapshot      = wp_json_encode( $this->get_threeds_snapshot() );
		$threeds_snapshot_attr = false === $threeds_snapshot ? '' : esc_attr( $threeds_snapshot );

		$fields = array();

		// phpcs:disable Generic.Files.LineLength -- HTML form fields cannot be reasonably split.
		$cvc_field = '<p class="form-row pagbank-card-cell pagbank-card-cell--half">
			<label for="' . esc_attr( $this->id ) . '-card-cvc">' . esc_html__( 'CVV', 'pagbank-for-woocommerce' ) . '</label>
			<input id="' . esc_attr( $this->id ) . '-card-cvc" class="input-text wc-credit-card-form-card-cvc" inputmode="numeric" autocomplete="cc-csc" autocorrect="no" autocapitalize="no" spellcheck="no" type="tel" maxlength="4" placeholder="123" aria-required="true" name="' . esc_attr( $this->id . '-card-cvc' ) . '" />
		</p>';

		// Text, not tel: LinkNacional's phone mask drops what a keyboard suggests with a space or a slash in every tel input.
		$default_fields = array(
			'card-number-field'      => '<p class="form-row pagbank-card-cell pagbank-card-cell--number">
				<label for="' . esc_attr( $this->id ) . '-card-number">' . esc_html__( 'Card number', 'pagbank-for-woocommerce' ) . '</label>
				<input id="' . esc_attr( $this->id ) . '-card-number" class="input-text wc-credit-card-form-card-number" inputmode="numeric" autocomplete="cc-number" autocorrect="no" autocapitalize="no" spellcheck="no" type="text" placeholder="0000 0000 0000 0000" aria-required="true" />
				<span class="pagbank-card-brand" aria-hidden="true"></span>
			</p>',
			'card-holder-field'      => '<p class="form-row pagbank-card-cell pagbank-card-cell--holder">
				<label for="' . esc_attr( $this->id ) . '-card-holder">' . esc_html__( 'Name on card', 'pagbank-for-woocommerce' ) . '</label>
				<input id="' . esc_attr( $this->id ) . '-card-holder" name="' . esc_attr( $this->id ) . '-card-holder" class="input-text wc-credit-card-form-card-holder" autocomplete="cc-name" autocorrect="no" autocapitalize="no" spellcheck="no" type="text" placeholder="' . esc_attr__( 'As shown on the card', 'pagbank-for-woocommerce' ) . '" aria-required="true" />
			</p>',
			'card-expiry-field'      => '<p class="form-row pagbank-card-cell' . ( $is_paying_subscription ? '' : ' pagbank-card-cell--half' ) . '">
				<label for="' . esc_attr( $this->id ) . '-card-expiry">' . esc_html__( 'Expiry', 'pagbank-for-woocommerce' ) . '</label>
				<input id="' . esc_attr( $this->id ) . '-card-expiry" class="input-text wc-credit-card-form-card-expiry" inputmode="numeric" autocomplete="cc-exp" autocorrect="no" autocapitalize="no" spellcheck="no" type="text" placeholder="' . esc_attr__( 'MM/YY', 'pagbank-for-woocommerce' ) . '" aria-required="true" />
			</p>',
			'encrypted-card-field'   => '<input id="' . esc_attr( $this->id ) . '-encrypted-card" type="hidden" name="' . esc_attr( $this->id ) . '-encrypted-card" />',
			'card-bin-field'         => '<input id="' . esc_attr( $this->id ) . '-card-bin" type="hidden" name="' . esc_attr( $this->id ) . '-card-bin" />',
			'threeds-id-field'       => '<input id="' . esc_attr( $this->id ) . '-threeds-id" type="hidden" name="' . esc_attr( $this->id ) . '-threeds-id" />',
			'threeds-status-field'   => '<input id="' . esc_attr( $this->id ) . '-threeds-status" type="hidden" name="' . esc_attr( $this->id ) . '-threeds-status" />',
			'threeds-snapshot-field' => '<input id="' . esc_attr( $this->id ) . '-threeds-snapshot" type="hidden" value="' . $threeds_snapshot_attr . '" />',
		);
		// phpcs:enable Generic.Files.LineLength

		if ( ! $is_paying_subscription ) {
			$default_fields['cart-cvc-field'] = $cvc_field;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		$fields = wp_parse_args( $fields, apply_filters( 'woocommerce_credit_card_form_fields', $default_fields, $this->id ) );
		?>

		<fieldset id="wc-<?php echo esc_attr( $this->id ); ?>-cc-form" class='wc-credit-card-form wc-payment-form'>
			<?php
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
			do_action( 'woocommerce_credit_card_form_start', $this->id );
			?>
			<?php if ( 'sandbox' === $this->environment ) : ?>
				<div class="pagbank-sandbox-cards" data-gateway="<?php echo esc_attr( $this->id ); ?>"></div>
			<?php endif; ?>
			<div class="pagbank-card-group">
				<?php
				foreach ( $fields as $field ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XSS ok.
					echo $field;
				}
				?>
			</div>
			<?php
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
			do_action( 'woocommerce_credit_card_form_end', $this->id );
			?>
			<div class="clear"></div>
		</fieldset>
		<?php

		if ( $is_paying_subscription ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $cvc_field is a HTML.
			echo '<fieldset class="pagbank-card-group">' . $cvc_field . '</fieldset>';
		}
	}

	/**
	 * Installments fields on checkout.
	 */
	public function installments_fields(): void {
		$order_id    = get_query_var( 'order-pay' );
		$is_checkout = empty( $order_id );
		$order       = $is_checkout ? null : wc_get_order( $order_id );
		$total       = $this->get_total_to_pay();

		if ( $this->transfer_of_interest_enabled ) {
			wc_get_template(
				'checkout/legacy/checkout-installments-fields-transfer-of-interest.php',
				array(
					'gateway'     => $this,
					'is_checkout' => $is_checkout,
					'order'       => $order,
					'total'       => $total,
				),
				'woocommerce/pagbank/',
				PAGBANK_WOOCOMMERCE_TEMPLATES_PATH
			);
		} else {
			wc_get_template(
				'checkout/legacy/checkout-installments-fields-no-interest.php',
				array(
					'gateway'     => $this,
					'is_checkout' => $is_checkout,
					'order'       => $order,
					'total'       => $total,
				),
				'woocommerce/pagbank/',
				PAGBANK_WOOCOMMERCE_TEMPLATES_PATH
			);
		}
	}

	/**
	 * Validate fields.
	 */
	public function validate_fields(): bool {
		$is_adding_card = $this->is_adding_card();

		if ( $is_adding_card && ! $this->has_billing_data_to_add_card() ) {
			wc_add_notice( $this->get_missing_billing_data_message(), 'error' );
			return false;
		}

		$is_changing_card = $this->is_changing_subscription_card();

		// Disable outside checkout. WooCommerce Subscriptions validates before WordPress knows which page it is.
		if ( ! $is_adding_card && ! $is_changing_card && ! is_checkout() ) {
			wc_add_notice( __( 'You can only add a card during checkout.', 'pagbank-for-woocommerce' ), 'error' );
			return false;
		}

		$is_paying_subscription = $this->is_paying_subscription();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
		$payment_token = isset( $_POST[ 'wc-' . $this->id . '-payment-token' ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'wc-' . $this->id . '-payment-token' ] ) ) : null;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
		$cvc = $is_paying_subscription && isset( $_POST[ $this->card_field_prefix . '-card-cvc' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $this->card_field_prefix . '-card-cvc' ] ) ) : null;

		$is_new_card = null === $payment_token || 'new' === $payment_token;

		// The encrypted data of a new card already carries the security code.
		if ( $is_paying_subscription && ! $is_new_card ) {
			if ( ! $cvc ) {
				wc_add_notice( __( 'The card security code is required for subscriptions.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}
		}

		// Validation for new cards.
		if ( $is_new_card ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$has_holder = isset( $_POST[ $this->card_field_prefix . '-card-holder' ] ) && ! empty( $_POST[ $this->card_field_prefix . '-card-holder' ] );
			if ( ! $has_holder ) {
				wc_add_notice( __( 'The cardholder is required.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$has_encrypted_card = isset( $_POST[ $this->card_field_prefix . '-encrypted-card' ] ) && ! empty( $_POST[ $this->card_field_prefix . '-encrypted-card' ] );
			if ( ! $has_encrypted_card ) {
				wc_add_notice( __( 'The card data did not reach the store. Wait for the page to finish loading, fill in the card again and try again.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$has_card_bin = isset( $_POST[ $this->card_field_prefix . '-card-bin' ] ) && ! empty( $_POST[ $this->card_field_prefix . '-card-bin' ] );
			if ( ! $has_card_bin ) {
				wc_add_notice( __( 'The card data did not reach the store. Wait for the page to finish loading, fill in the card again and try again.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$card_bin          = sanitize_text_field( wp_unslash( $_POST[ $this->card_field_prefix . '-card-bin' ] ) );
			$is_valid_card_bin = strlen( $card_bin ) === 6;
			if ( ! $is_valid_card_bin ) {
				wc_add_notice( __( 'Invalid card BIN. Please contact support.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}
		}

		// Validation for saved credit cards.
		if ( ! $is_new_card ) {
			$token = WC_Payment_Tokens::get( $payment_token );

			$is_token_from_same_user = $token instanceof PaymentToken && $token->get_user_id() === get_current_user_id();
			if ( ! $is_token_from_same_user ) {
				wc_add_notice( __( 'The payment token is invalid.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}
		}

		// Validation for installments.
		if ( $this->installments_enabled && ! $is_adding_card && ! $is_changing_card ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$has_installments = isset( $_POST[ $this->card_field_prefix . '-installments' ] ) && ! empty( $_POST[ $this->card_field_prefix . '-installments' ] );
			if ( ! $has_installments && $this->takes_installments() ) {
				wc_add_notice( __( 'Please select the number of installments.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$installments = $has_installments ? (int) sanitize_text_field( wp_unslash( $_POST[ $this->card_field_prefix . '-installments' ] ) ) : 1;
			if ( $installments > $this->maximum_installments || $installments < 1 || ! $this->is_plan_offered( $installments ) ) {
				wc_add_notice( __( 'The number of installments is invalid.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}
		}

		// Validation for 3DS.
		if ( $is_new_card || $this->saved_card_requires_threeds( $token ) ) {
			$is_threeds_requirement_met = Helpers::is_threeds_requirement_met(
				$this->threeds_enabled,
				$this->threeds_allow_unauthenticated,
				$this->get_posted_threeds_field( 'id' ),
				$this->get_posted_threeds_field( 'status' )
			);

			if ( ! $is_threeds_requirement_met ) {
				wc_add_notice( __( '3DS authentication is required for this card.', 'pagbank-for-woocommerce' ), 'error' );
				return false;
			}
		}

		return true;
	}

	/**
	 * Check if order contains a subscription.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_contains_subscription( WC_Order $order ): bool {
		return function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order );
	}

	/**
	 * Check if cart contains a subscription.
	 */
	public function cart_contains_subscription(): bool {
		return class_exists( 'WC_Subscriptions_Cart' ) && WC_Subscriptions_Cart::cart_contains_subscription();
	}

	/**
	 * Whether the customer is paying a failed renewal: its Pay link leads to the checkout, with the order in the cart.
	 */
	private function cart_contains_failed_renewal(): bool {
		$cart_item = function_exists( 'wcs_cart_contains_renewal' ) ? wcs_cart_contains_renewal() : false;
		$order     = $cart_item ? wc_get_order( $cart_item['subscription_renewal']['renewal_order_id'] ?? 0 ) : false;

		return $order instanceof WC_Order && $this->is_failed_renewal( $order );
	}

	/**
	 * Whether the card that pays the order becomes the one of its subscription.
	 *
	 * WooCommerce Subscriptions does not change the payment method of the subscriptions renewed by hand.
	 *
	 * @param WC_Order $order Order.
	 */
	private function is_failed_renewal( WC_Order $order ): bool {
		// The checkout and the retries put a failed order back to pending; WooCommerce Subscriptions keeps the meta.
		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' )
			|| ( ! $order->has_status( 'failed' ) && 'yes' !== $order->get_meta( '_failed_renewal_order' ) )
		) {
			return false;
		}

		foreach ( wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
			if ( ! $subscription->is_manual() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get API installments URL.
	 *
	 * @return string API installments URL.
	 */
	public function get_api_installments_url(): string {
		return WooCommerce::instance()->api_request_url( $this->id . '_installments' );
	}

	/**
	 * Get a 3DS field posted by the checkout.
	 *
	 * @param string $field Field suffix: 'id' or 'status'.
	 */
	private function get_posted_threeds_field( string $field ): ?string {
		$key = $this->card_field_prefix . '-threeds-' . $field;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';

		return '' !== $value ? $value : null;
	}

	/**
	 * Get API 3DS session URL.
	 *
	 * @return string API 3DS session URL.
	 */
	public function get_api_3ds_session_url(): string {
		return WooCommerce::instance()->api_request_url( $this->id . '_3ds_session' );
	}

	/**
	 * Read a field posted by the checkout.
	 *
	 * @param string $name Field name.
	 */
	private function get_posted_field( string $name ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
		return isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : null;
	}

	/**
	 * Whether the checkout reported a card not eligible for 3DS and the store accepts it.
	 */
	private function is_unsupported_threeds_accepted(): bool {
		return $this->threeds_allow_unauthenticated
			&& null === $this->get_posted_threeds_field( 'id' )
			&& ThreeDSAuthentication::AUTH_NOT_SUPPORTED === $this->get_posted_threeds_field( 'status' );
	}

	/**
	 * Whether a purchase with the saved card must go through 3DS.
	 *
	 * @param WC_Payment_Token|null $token Saved card.
	 */
	private function saved_card_requires_threeds( ?WC_Payment_Token $token ): bool {
		return 'CREDIT_CARD' === $this->card_type
			&& $token instanceof PaymentToken
			&& ThreeDSAuthentication::saved_card_requires_authentication( $this->threeds_enabled, $this->threeds_saved_cards, $token->get_threeds_status() );
	}

	/**
	 * PagBank ids of the current customer's saved cards that must go through 3DS.
	 *
	 * The 3DS SDK identifies a saved card by this id, so the checkout only gets it when needed.
	 *
	 * @return array<int, string> PagBank card id by payment token id.
	 */
	public function get_saved_cards_requiring_threeds(): array {
		if ( ! is_user_logged_in() || ! $this->threeds_enabled || 'CREDIT_CARD' !== $this->card_type ) {
			return array();
		}

		$cards = array();

		foreach ( WC_Payment_Tokens::get_customer_tokens( get_current_user_id(), $this->id ) as $token ) {
			if ( $this->saved_card_requires_threeds( $token ) ) {
				$cards[ $token->get_id() ] = $token->get_token();
			}
		}

		return $cards;
	}

	/**
	 * Get 3DS session for authentication.
	 */
	public function get_3ds_session(): void {
		$nonce = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : null;

		if ( ! wp_verify_nonce( $nonce, 'pagbank_get_3ds_session' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid nonce.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		}

		if ( false === $this->threeds_enabled ) {
			wp_send_json_error(
				array(
					'message' => __( '3DS authentication is not enabled.', 'pagbank-for-woocommerce' ),
				),
				400
			);
			return;
		}

		$session_response = $this->api->create_3ds_session();

		if ( is_wp_error( $session_response ) ) {
			wp_send_json_error(
				array(
					'message' => $session_response->get_error_message(),
				),
				500
			);
			return;
		}

		wp_send_json_success(
			array(
				'session'    => $session_response['session'],
				'expires_at' => $session_response['expires_at'],
				'env'        => $this->environment === 'production' ? 'PROD' : 'SANDBOX',
			)
		);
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

			if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
				return $this->change_subscription_card( $order );
			}

			$order_contains_subscription = $this->order_contains_subscription( $order ) || $this->is_failed_renewal( $order );

			$payment_token   = $this->get_posted_field( 'wc-' . $this->id . '-payment-token' );
			$encrypted_card  = $this->get_posted_field( $this->card_field_prefix . '-encrypted-card' );
			$card_holder     = $this->get_posted_field( $this->card_field_prefix . '-card-holder' );
			$card_bin        = $this->get_posted_field( $this->card_field_prefix . '-card-bin' );
			$save_card_field = 'wc-' . $this->id . '-new-payment-method';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$save_card_value = isset( $_POST[ $save_card_field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $save_card_field ] ) ) : '';
			$save_card_value = $this->get_posted_field( $this->card_field_prefix . '-save-card' ) ?? $save_card_value;
			$is_new_card     = $payment_token === null || $payment_token === 'new';
			$save_card       = $is_new_card && ( $save_card_value === 'true' || $save_card_value === '1' );
			// Debit cards have no installments.
			if ( $this->card_type === 'DEBIT_CARD' ) {
				$installments = 1;
			} else {
				$installments = Helpers::resolve_installments(
					$this->installments_enabled && ! $order_contains_subscription,
					$this->get_posted_field( $this->card_field_prefix . '-installments' )
				);
			}
			$cvc_field = $this->card_field_prefix . '-card-cvc';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before calling the gateway.
			$cvc_post               = isset( $_POST[ $cvc_field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $cvc_field ] ) ) : null;
			$cvc                    = $order_contains_subscription ? $cvc_post : null;
			$saved_card             = $is_new_card ? null : WC_Payment_Tokens::get( $payment_token );
			$uses_threeds           = $is_new_card || $this->saved_card_requires_threeds( $saved_card );
			$threeds_id             = $uses_threeds ? $this->get_posted_threeds_field( 'id' ) : null;
			$is_threeds_unsupported = $uses_threeds && $this->is_unsupported_threeds_accepted();
			// Debit cards keep their mandatory 3DS untouched.
			$is_threeds_payment = 'CREDIT_CARD' === $this->card_type
				&& $this->threeds_enabled
				&& ( null !== $threeds_id || $is_threeds_unsupported );

			// Usually done when the order left the review.
			InstallmentInterest::remove_unpaid( $order );

			$is_empty_order_with_subscription = $order_contains_subscription && Helpers::format_money_cents( $order->get_total() ) === 0;

			// The charge that checks the card of a free order has no installments.
			$transfer_of_interest_fee = $is_empty_order_with_subscription ? null : $this->get_transfer_of_interest_fee( $order, $installments, $saved_card, $is_new_card, $card_bin );

			$data = $is_empty_order_with_subscription ? ApiHelpers::get_card_payment_data_for_empty_value_subscription(
				$this,
				$order,
				$payment_token,
				$encrypted_card,
				$card_holder,
				$order_contains_subscription ? true : $save_card, // Force save card when it's subscription.
				$cvc,
				$order_contains_subscription,
				$installments,
				$transfer_of_interest_fee,
				$threeds_id
			) : ApiHelpers::get_card_payment_data(
				$this,
				$order,
				$payment_token,
				$encrypted_card,
				$card_holder,
				$order_contains_subscription ? true : $save_card, // Force save card when it's subscription.
				$cvc,
				$order_contains_subscription,
				$installments,
				$transfer_of_interest_fee,
				$threeds_id
			);

			// The zero-value subscription charge is refunded right away, so no money is at stake.
			$requires_threeds_authentication = $is_threeds_payment
				&& ! $this->threeds_allow_unauthenticated
				&& ! $is_empty_order_with_subscription;

			$this->prepare_threeds_meta( $order, $requires_threeds_authentication );

			$response = $this->api->create_order( $data, ApiHelpers::get_create_order_idempotency_key( $data, $order->get_id(), ApiHelpers::get_request_submission_id() ) );

			if ( is_wp_error( $response ) ) {
				$fallback = __( 'An error occurred during the payment. Please try again.', 'pagbank-for-woocommerce' );
				$message  = OrderErrorAlerts::handle_order_error( $this, $this->environment, $order, $response, $fallback );

				Helpers::add_payment_error_notice( $message );

				return array(
					'result'  => 'failure',
					'message' => $message,
				);
			}

			$charge = $response['charges'][0];

			OrderErrorAlerts::resolve( $this->environment, $this->id, $charge );

			if ( $is_empty_order_with_subscription ) {
				// Saved before the refund so the webhooks it triggers already find the charge marked.
				$order->update_meta_data( '_pagbank_card_check_charge_id', $charge['id'] );
				$order->save_meta_data();

				if ( ! in_array( $charge['status'], array( 'DECLINED', 'CANCELED' ), true )
					&& ! ChargeRefund::refund_or_schedule( $this->api, $order, (string) $charge['id'], (int) $charge['amount']['value'], ChargeRefund::REASON_CARD_CHECK, $this->environment )
				) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: charge ID. */
							__( 'PagBank has not refunded charge %s yet, used only to validate the card. The plugin will keep trying for the next hours.', 'pagbank-for-woocommerce' ),
							$charge['id']
						)
					);
				}
			}

			$threeds_status = $is_threeds_payment ? ThreeDSAuthentication::classify( $charge, $is_threeds_unsupported ) : null;

			if ( ! $is_empty_order_with_subscription && OrderErrorAlerts::is_paid_by_another_charge( $order, $charge ) ) {
				// The answer with the card of the other charge was lost, and the renewals need one.
				if ( $order_contains_subscription && in_array( $charge['status'], array( 'PAID', 'IN_ANALYSIS' ), true ) && isset( $charge['payment_method']['card']['id'] ) ) {
					$this->save_subscription_card( $order, $this->save_card( $save_card ? $order->get_user_id() : 0, $charge['payment_method']['card'], $threeds_status ?? '' ) );
				}

				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			PaymentDetails::record( $order, $charge );

			if (
				$requires_threeds_authentication
				&& null !== $threeds_status
				&& ThreeDSAuthentication::should_reject( false, $threeds_status )
				&& ! in_array( $charge['status'], array( 'DECLINED', 'CANCELED' ), true )
			) {
				return $this->reject_unauthenticated_payment( $order, $response, $threeds_status );
			}

			if ( $charge['status'] === 'DECLINED' ) {
				OrderErrorAlerts::handle_declined_charge( $this->environment, $order, $charge );

				$decline_message = DeclineReasons::get_customer_message( $charge );

				Helpers::add_payment_error_notice( $decline_message );

				return array(
					'result'  => 'failure',
					'message' => $decline_message,
				);
			} elseif ( ! in_array( $charge['status'], array( 'PAID', 'IN_ANALYSIS' ), true ) ) {
				Helpers::add_payment_error_notice( __( 'There was an error with the payment. Please contact support.', 'pagbank-for-woocommerce' ) );

				return array(
					'result'  => 'failure',
					'message' => __( 'There was an error with the payment. Please contact support.', 'pagbank-for-woocommerce' ),
				);
			}

			// The webhook of this charge may have changed the order meanwhile.
			$order = Helpers::get_fresh_order( $order->get_id() ) ?? $order;

			$card_payment_token = null;

			if ( ( $save_card || $order_contains_subscription ) && isset( $charge['payment_method']['card']['id'] ) ) {
				// Attach user only when it's saving card for the user.
				$user_id            = $save_card ? $order->get_user_id() : 0;
				$card_payment_token = $this->save_card( $user_id, $charge['payment_method']['card'], $threeds_status ?? '' );
			}

			$this->save_order_meta_data( $order, $response, $data, $card_payment_token );

			if ( null !== $threeds_status ) {
				$this->save_threeds_result( $order, $threeds_status );

				$this->save_card_threeds_status( $saved_card, $threeds_status );
			}

			$charge_id    = $charge['id'];
			$is_completed = false;

			// A free order owes nothing, and the webhooks of its card check are ignored: on hold, it would never leave.
			if ( $charge['status'] === 'IN_ANALYSIS' && ! $is_empty_order_with_subscription ) {
				if ( ! WebhookHandler::is_paid_by( $order, $charge_id ) ) {
					$order->update_status( 'on-hold', __( 'PagBank is reviewing the transaction.', 'pagbank-for-woocommerce' ) );
				}
			} else {
				$is_completed = WebhookHandler::complete_payment( $order, $charge_id );
			}

			if ( $is_completed && $charge['status'] === 'PAID' ) {
				do_action( 'pagbank_order_completed', $order );
			}

			if ( $this->environment === 'production' ) {
				$charge_url = 'https://minhaconta.pagbank.com.br/transacao/detalhes/' . str_replace( 'CHAR_', '', $charge_id );
				// phpcs:disable Generic.Files.LineLength -- Translation string cannot be split.
				$order->add_order_note(
					sprintf(
						/* translators: 1: charge ID, 2: installments, 3: card brand, 4: card last 4 digits, 5: PagBank charge URL. */
						__( '<b>Charge:</b> %1$s<br><b>Installments:</b> %2$d<br><b>Card brand:</b> %3$s<br><b>Card last 4 digits:</b> %4$s<br><a href="%5$s" target="_blank" rel="noreferrer">View payment on PagBank</a>', 'pagbank-for-woocommerce' ),
				// phpcs:enable Generic.Files.LineLength
						esc_html( $charge['id'] ),
						(int) $charge['payment_method']['installments'],
						esc_html( $charge['payment_method']['card']['brand'] ),
						esc_html( $charge['payment_method']['card']['last_digits'] ),
						esc_url( $charge_url )
					),
					false
				);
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
	 * Amount of the chosen installment plan, when the store passes the interest on to the customer.
	 *
	 * @param WC_Order              $order        Order.
	 * @param int                   $installments Installments.
	 * @param WC_Payment_Token|null $saved_card   Saved card, null for a new one.
	 * @param bool                  $is_new_card  Whether the card was typed.
	 * @param string|null           $card_bin     BIN of a new card.
	 *
	 * @return array|null Null when the store pays the interest or takes no installments.
	 *
	 * @throws Exception With the customer message, when there is no such plan.
	 */
	private function get_transfer_of_interest_fee( WC_Order $order, int $installments, ?WC_Payment_Token $saved_card, bool $is_new_card, ?string $card_bin ): ?array {
		if ( 'CREDIT_CARD' !== $this->card_type || ! $this->installments_enabled || ! $this->transfer_of_interest_enabled ) {
			return null;
		}

		if ( ! $is_new_card ) {
			if ( ! $saved_card instanceof PaymentToken ) {
				throw new Exception( esc_html__( 'The payment token is invalid.', 'pagbank-for-woocommerce' ) );
			}

			$card_bin = $saved_card->get_bin();
		}

		$charge_fees = $this->api->charge_fees(
			Helpers::format_money_cents( $order->get_total() ),
			$this->maximum_installments,
			$this->maximum_installments_interest_free,
			$card_bin
		);

		if ( is_wp_error( $charge_fees ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only shown through wc_add_notice().
			throw new Exception( OrderErrorAlerts::handle_order_error( $this, $this->environment, $order, $charge_fees, __( 'Error getting the installment plan.', 'pagbank-for-woocommerce' ) ) );
		}

		$key = array_key_first( $charge_fees['payment_methods']['credit_card'] );

		foreach ( $charge_fees['payment_methods']['credit_card'][ $key ]['installment_plans'] as $installments_plan ) {
			if ( $installments_plan['installments'] === $installments ) {
				return $installments_plan['amount'];
			}
		}

		throw new Exception( esc_html__( 'The installment plan was not found.', 'pagbank-for-woocommerce' ) );
	}

	/**
	 * Save credit card token.
	 *
	 * PagBank returns the same id for a card it already stored, so a card saved again updates its token.
	 *
	 * @param int    $user_id        Customer who owns the card, 0 when it only serves a subscription.
	 * @param array  $data           Card returned by PagBank.
	 * @param string $threeds_status Classified 3DS status of the charge, empty when it had none.
	 */
	private function save_card( int $user_id, array $data, string $threeds_status = '' ): PaymentToken {
		$token        = $this->find_saved_card( $user_id, $data['id'] ) ?? new PaymentToken();
		$connect_data = $this->connect->get_data();

		$token->set_holder( $data['holder']['name'] );
		$token->set_bin( $data['first_digits'] );
		$token->set_token( $data['id'] );
		$token->set_card_type( $data['brand'] );
		$token->set_last4( $data['last_digits'] );
		$token->set_expiry_month( $data['exp_month'] );
		$token->set_expiry_year( $data['exp_year'] );
		$token->set_gateway_id( $this->id );
		$token->set_connect_account_id( $connect_data['account_id'] );

		if ( '' !== $threeds_status ) {
			$token->set_threeds_status( $threeds_status );
		}

		switch ( $this->card_type ) {
			case 'CREDIT_CARD':
				$token->set_type( PaymentToken::TYPE_CREDIT_CARD );
				break;
			case 'DEBIT_CARD':
				$token->set_type( PaymentToken::TYPE_DEBIT_CARD );
				break;
		}

		if ( $user_id > 0 ) {
			$token->set_user_id( $user_id );
		}

		$token->save();

		return $token;
	}

	/**
	 * Find the token of a card the customer already saved.
	 *
	 * @param int    $user_id Customer id, 0 when nobody owns the card.
	 * @param string $card_id PagBank card id.
	 */
	private function find_saved_card( int $user_id, string $card_id ): ?PaymentToken {
		if ( $user_id <= 0 ) {
			return null;
		}

		foreach ( WC_Payment_Tokens::get_customer_tokens( $user_id, $this->id ) as $token ) {
			if ( $token instanceof PaymentToken && $token->get_token() === $card_id ) {
				return $token;
			}
		}

		return null;
	}

	/**
	 * Record on the saved card that a purchase with it was authenticated.
	 *
	 * @param WC_Payment_Token|null $token  Saved card, null when the purchase used a new one.
	 * @param string                $status Classified 3DS status of the charge.
	 */
	private function save_card_threeds_status( ?WC_Payment_Token $token, string $status ): void {
		if ( $token instanceof PaymentToken && ThreeDSAuthentication::is_liability_shifted( $status ) ) {
			$token->set_threeds_status( $status );
			$token->save();
		}
	}

	/**
	 * Save order meta data.
	 *
	 * @param WC_Order          $order Order object.
	 * @param array             $response Response data.
	 * @param array             $request Request data.
	 * @param PaymentToken|null $payment_token Payment token.
	 */
	private function save_order_meta_data( WC_Order $order, array $response, array $request, ?PaymentToken $payment_token ): void {
		$charge = $response['charges'][0];

		$order->update_meta_data( '_pagbank_order_id', $response['id'] );
		ChargeRefund::set_charge( $order, $charge['id'] );
		if ( isset( $charge['amount']['value'] ) && is_int( $charge['amount']['value'] ) ) {
			$order->update_meta_data( '_pagbank_charge_amount', $charge['amount']['value'] );
		}

		$order->update_meta_data( '_' . $this->card_field_prefix . '_brand', $charge['payment_method']['card']['brand'] );
		if ( isset( $charge['payment_method']['installments'] ) ) {
			$order->update_meta_data( '_' . $this->card_field_prefix . '_installments', $charge['payment_method']['installments'] );
		}
		$order->update_meta_data( '_pagbank_environment', $this->environment );

		if ( $payment_token ) {
			$this->save_subscription_card( $order, $payment_token );
		}

		// A retry charges the card of the subscription, so it forgets the one of an earlier attempt.
		if ( $payment_token && $this->is_failed_renewal( $order ) ) {
			$order->update_meta_data( self::RENEWAL_TOKEN_META, $payment_token->get_id() );
		} else {
			$order->delete_meta_data( self::RENEWAL_TOKEN_META );
		}

		$order->save_meta_data();

		if ( isset( $charge['amount']['fees'] ) ) {
			InstallmentInterest::add(
				$order,
				$charge['id'],
				InstallmentInterest::get_fee_name( $charge ),
				$charge['amount']['fees']['buyer']['interest']['total'] / 100
			);
		}

		do_action( 'pagbank_order_created', $order, $response, $request );
	}

	/**
	 * Set the card that renews the subscriptions of an order.
	 *
	 * @param WC_Order     $order         Order object.
	 * @param PaymentToken $payment_token Payment token.
	 */
	private function save_subscription_card( WC_Order $order, PaymentToken $payment_token ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		foreach ( wcs_get_subscriptions_for_order( $order ) as $subscription ) {
			$subscription->update_meta_data( self::SUBSCRIPTION_TOKEN_META, $payment_token->get_id() );
			$subscription->save();
		}
	}

	/**
	 * Reset the 3DS order meta of a previous attempt and record whether this one requires authentication,
	 * with the environment its webhooks are verified in.
	 *
	 * Written before the charge is created, so a webhook racing the checkout, or of a declined charge, already sees it.
	 *
	 * @param WC_Order $order    Order object.
	 * @param bool     $required Whether the charge must be 3DS authenticated.
	 */
	private function prepare_threeds_meta( WC_Order $order, bool $required ): void {
		$order->delete_meta_data( ThreeDSAuthentication::STATUS_META );

		if ( $required ) {
			$order->update_meta_data( ThreeDSAuthentication::REQUIRED_META, 'yes' );
		} else {
			$order->delete_meta_data( ThreeDSAuthentication::REQUIRED_META );
		}

		$order->update_meta_data( '_pagbank_environment', $this->environment );
		$order->save_meta_data();
	}

	/**
	 * Record the 3DS outcome of an accepted charge.
	 *
	 * @param WC_Order $order  Order object.
	 * @param string   $status Classified 3DS status.
	 */
	private function save_threeds_result( WC_Order $order, string $status ): void {
		$order->update_meta_data( ThreeDSAuthentication::STATUS_META, $status );
		$order->save_meta_data();

		$order->add_order_note(
			sprintf(
				/* translators: %s: description of the 3DS outcome. */
				__( '3DS authentication: %s', 'pagbank-for-woocommerce' ),
				ThreeDSAuthentication::describe( $status )
			)
		);
	}

	/**
	 * Cancel a charge that lost the 3DS liability shift and fail the order.
	 *
	 * @param WC_Order $order    Order object.
	 * @param array    $response PagBank order returned by create_order.
	 * @param string   $status   Classified 3DS status.
	 */
	private function reject_unauthenticated_payment( WC_Order $order, array $response, string $status ): array {
		$charge    = $response['charges'][0];
		$charge_id = (string) $charge['id'];
		$cents     = (int) $charge['amount']['value'];

		$order->update_meta_data( ThreeDSAuthentication::STATUS_META, $status );
		$order->update_meta_data( '_pagbank_order_id', $response['id'] );
		ChargeRefund::set_charge( $order, $charge_id );
		$order->update_meta_data( '_pagbank_charge_amount', $cents );
		$order->update_meta_data( '_pagbank_environment', $this->environment );
		// Saved before the cancellation, which may take hours, so no webhook of this charge moves the order.
		$rejected   = array_filter( (array) $order->get_meta( ThreeDSAuthentication::REJECTED_CHARGE_META ) );
		$rejected[] = $charge_id;
		$order->update_meta_data( ThreeDSAuthentication::REJECTED_CHARGE_META, $rejected );
		$order->save_meta_data();

		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		if ( ChargeRefund::refund_or_schedule( $this->api, $order, $charge_id, $cents, ChargeRefund::REASON_THREEDS, $this->environment ) ) {
			/* translators: 1: charge ID, 2: description of the 3DS outcome. */
			$note    = __( 'Payment refused for lacking 3DS authentication; charge %1$s was cancelled at PagBank. %2$s', 'pagbank-for-woocommerce' );
			$message = __( 'Your bank did not authenticate this card, so the payment was not accepted and the charge was cancelled. Please use another card or payment method.', 'pagbank-for-woocommerce' );
		} else {
			/* translators: 1: charge ID, 2: description of the 3DS outcome. */
			$note    = __( 'Payment refused for lacking 3DS authentication. PagBank has not cancelled charge %1$s yet; the plugin will keep trying for the next hours. %2$s', 'pagbank-for-woocommerce' );
			$message = __( 'We could not complete the payment with this card. If the amount shows up on your statement, it will be reversed. Please use another card or payment method.', 'pagbank-for-woocommerce' );
		}
		// phpcs:enable Generic.Files.LineLength

		$order->update_status( 'failed', sprintf( $note, $charge_id, ThreeDSAuthentication::describe( $status ) ) );

		Helpers::add_payment_error_notice( $message );

		return array(
			'result'  => 'failure',
			'message' => $message,
		);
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
	 * @return string If $echo_output = false, return the HTML content.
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
	 * Charge the next renewals to the card that paid a failed one.
	 *
	 * @param WC_Order $subscription  Subscription.
	 * @param WC_Order $renewal_order Renewal order, already paid.
	 */
	public function update_failing_subscription_card( WC_Order $subscription, WC_Order $renewal_order ): void {
		$token_id = $renewal_order->get_meta( self::RENEWAL_TOKEN_META );

		if ( ! $token_id ) {
			return;
		}

		$subscription->update_meta_data( self::SUBSCRIPTION_TOKEN_META, $token_id );
		$subscription->save();
	}

	/**
	 * Process recurring payment.
	 *
	 * @param string   $amount Amount.
	 * @param WC_Order $renewal_order Renewal order.
	 *
	 * @throws Exception When an error occurs.
	 */
	public function scheduled_subscription_payment( string $amount, WC_Order $renewal_order ): void {
		try {
			$payment_token = $renewal_order->get_meta( self::SUBSCRIPTION_TOKEN_META );
			$token         = WC_Payment_Tokens::get( $payment_token );

			if ( ! $payment_token || ! $token ) {
				throw new Exception( __( 'Payment token not found.', 'pagbank-for-woocommerce' ) );
			}

			$data = ApiHelpers::get_card_renewal_payment_data(
				$this,
				$renewal_order,
				$token,
				$amount
			);

			$idempotency_key = ApiHelpers::get_create_order_idempotency_key( $data, $renewal_order->get_id(), null );
			$declined_charge = (string) $renewal_order->get_meta( DeclineReasons::NOTE_META_KEY );

			// The same key would only repeat the decline, without charging the card again.
			if ( '' !== $declined_charge ) {
				$idempotency_key = md5( $idempotency_key . '|' . $declined_charge );
			}

			// Nobody is there to authenticate a renewal, even after a 3DS attempt of the customer on the same order.
			$this->prepare_threeds_meta( $renewal_order, false );

			$response = $this->api->create_order( $data, $idempotency_key );

			if ( is_wp_error( $response ) ) {
				OrderErrorAlerts::handle_order_error( $this, $this->environment, $renewal_order, $response, '' );

				throw new Exception( __( 'There was an error with the renewal payment.', 'pagbank-for-woocommerce' ) );
			}

			$charge = $response['charges'][0];

			OrderErrorAlerts::resolve( $this->environment, $this->id, $charge );
			PaymentDetails::record( $renewal_order, $charge );

			if ( $charge['status'] === 'DECLINED' ) {
				OrderErrorAlerts::handle_declined_charge( $this->environment, $renewal_order, $charge );
				WebhookHandler::add_failed_charge( $renewal_order, $charge['id'] );

				throw new Exception( __( 'The payment was declined.', 'pagbank-for-woocommerce' ) );
			} elseif ( ! in_array( $charge['status'], array( 'PAID', 'IN_ANALYSIS' ), true ) ) {
				throw new Exception( __( 'There was an error with the payment. Please contact support.', 'pagbank-for-woocommerce' ) );
			}

			// The webhook of this charge may have changed the order meanwhile.
			$renewal_order = Helpers::get_fresh_order( $renewal_order->get_id() ) ?? $renewal_order;

			$this->save_order_meta_data( $renewal_order, $response, $data, null );

			if ( $charge['status'] === 'IN_ANALYSIS' ) {
				// The webhook settles the order, and WooCommerce Subscriptions then updates the subscription.
				if ( ! WebhookHandler::is_paid_by( $renewal_order, $charge['id'] ) ) {
					$renewal_order->update_status( 'on-hold', __( 'PagBank is reviewing the transaction.', 'pagbank-for-woocommerce' ) );
				}

				return;
			}

			WebhookHandler::complete_payment( $renewal_order, $charge['id'] );
		} catch ( Exception $ex ) {
			// Renewals run on cron, where there is no session to carry a notice.
			// WooCommerce Subscriptions suspends the subscription and schedules its retries when the order fails.
			$renewal_order->update_status(
				'failed',
				sprintf(
					/* translators: %s: error message. */
					__( 'PagBank renewal failed: %s', 'pagbank-for-woocommerce' ),
					$ex->getMessage()
				)
			);
		}
	}
}
