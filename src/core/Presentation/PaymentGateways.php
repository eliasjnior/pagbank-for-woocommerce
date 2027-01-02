<?php
/**
 * Adds support for payment gateways and common scripts.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PaymentGateways.
 */
class PaymentGateways {

	/**
	 * Instance.
	 */
	private static ?PaymentGateways $instance = null;

	/**
	 * Gateway ids.
	 *
	 * @var array<string>
	 */
	public static array $gateway_ids = array(
		'pagbank_credit_card',
		'pagbank_debit_card',
		'pagbank_pix',
		'pagbank_boleto',
		'pagbank_pay_with_pagbank',
		'pagbank_checkout',
	);

	/**
	 * Get all active gateway IDs, including feature-flagged gateways.
	 *
	 * @return array<string>
	 */
	public static function get_gateway_ids(): array {
		$ids = self::$gateway_ids;

		if ( Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_GOOGLE_PAY_ENABLED', false ) ) {
			$ids[] = 'pagbank_google_pay';
		}

		if ( Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_APPLE_PAY_ENABLED', false ) ) {
			$ids[] = 'pagbank_apple_pay';
		}

		return $ids;
	}

	/**
	 * Admin title of a gateway in the current language, which may not be the one its instance was built with.
	 *
	 * @param string $gateway_id Gateway ID.
	 */
	public static function get_method_title( string $gateway_id ): string {
		$titles = array(
			'pagbank_credit_card'      => __( 'PagBank Credit Card', 'pagbank-for-woocommerce' ),
			'pagbank_debit_card'       => __( 'PagBank Debit Card', 'pagbank-for-woocommerce' ),
			'pagbank_pix'              => __( 'PagBank Pix', 'pagbank-for-woocommerce' ),
			'pagbank_boleto'           => __( 'PagBank Boleto', 'pagbank-for-woocommerce' ),
			'pagbank_pay_with_pagbank' => __( 'Pay with PagBank', 'pagbank-for-woocommerce' ),
			'pagbank_checkout'         => __( 'Checkout PagBank', 'pagbank-for-woocommerce' ),
			'pagbank_google_pay'       => __( 'PagBank Google Pay', 'pagbank-for-woocommerce' ),
			'pagbank_apple_pay'        => __( 'PagBank Apple Pay', 'pagbank-for-woocommerce' ),
		);

		return $titles[ $gateway_id ] ?? $gateway_id;
	}

	/**
	 * Init.
	 */
	public function __construct() {
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateways' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue_scripts' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_submission_script' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_icon_styles' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_card_styles' ) );
		add_filter( 'woocommerce_rest_prepare_payment_gateway', array( $this, 'add_icon_to_rest_response' ), 10, 2 );
	}

	/**
	 * Enqueue the classic checkout submission identifier script.
	 *
	 * Enqueued for every gateway rather than per payment method: the field has
	 * to be in the form before the customer picks one, and the Blocks checkout
	 * carries the identifier through `paymentMethodData` instead.
	 */
	public function enqueue_checkout_submission_script(): void {
		if ( ! function_exists( 'is_checkout' ) || ! ( is_checkout() || is_checkout_pay_page() ) ) {
			return;
		}

		$asset_path = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/public/legacy/checkout-submission.js';

		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		wp_enqueue_script(
			'pagbank-checkout-submission',
			plugins_url( 'dist/public/legacy/checkout-submission.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array( 'jquery' ),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);
	}

	/**
	 * Enqueue the payment method icon styles on the classic and Blocks checkouts and in My Account.
	 */
	public function enqueue_checkout_icon_styles(): void {
		if ( ! function_exists( 'is_checkout' ) || ! ( is_checkout() || is_checkout_pay_page() || is_add_payment_method_page() ) ) {
			return;
		}

		wp_enqueue_style(
			'pagbank-checkout-icons',
			plugins_url( 'dist/styles/public/checkout-icons.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION
		);
	}

	/**
	 * Enqueue the card form styles in the head of the pages that show cards.
	 */
	public function enqueue_card_styles(): void {
		if ( ! function_exists( 'is_checkout' ) ) {
			return;
		}

		if ( is_checkout() || is_checkout_pay_page() || is_add_payment_method_page() ) {
			self::enqueue_card_form_styles();
		}
	}

	/**
	 * Enqueue the card form styles.
	 */
	public static function enqueue_card_form_styles(): void {
		wp_enqueue_style(
			'pagbank-card-form',
			plugins_url( 'dist/styles/public/card-form.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION
		);
	}

	/**
	 * Add icon field to REST API payment gateway response.
	 *
	 * @param \WP_REST_Response   $response The response object.
	 * @param \WC_Payment_Gateway $gateway  The gateway object.
	 */
	public function add_icon_to_rest_response( \WP_REST_Response $response, \WC_Payment_Gateway $gateway ): \WP_REST_Response {
		$data         = $response->get_data();
		$data['icon'] = $gateway->icon ?? '';
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): PaymentGateways {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Add gateways.
	 *
	 * @param array $methods Payment gateways.
	 */
	public function add_gateways( array $methods ): array {
		$methods[] = 'PagBank_WooCommerce\Gateways\CreditCardPaymentGateway';
		$methods[] = 'PagBank_WooCommerce\Gateways\DebitCardPaymentGateway';
		$methods[] = 'PagBank_WooCommerce\Gateways\BoletoPaymentGateway';
		$methods[] = 'PagBank_WooCommerce\Gateways\PixPaymentGateway';
		$methods[] = 'PagBank_WooCommerce\Gateways\PayWithPagBankGateway';

		if ( Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_GOOGLE_PAY_ENABLED', false ) ) {
			$methods[] = 'PagBank_WooCommerce\Gateways\GooglePayPaymentGateway';
		}

		if ( Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_APPLE_PAY_ENABLED', false ) ) {
			$methods[] = 'PagBank_WooCommerce\Gateways\ApplePayPaymentGateway';
		}

		$methods[] = 'PagBank_WooCommerce\Gateways\CheckoutPaymentGateway';

		return $methods;
	}

	/**
	 * Enqueue scripts in admin.
	 *
	 * @param string $hook Hook.
	 */
	public function admin_enqueue_scripts( string $hook ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing.
		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing.
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';

		// Add PagBank branding to payment gateways list.
		if ( 'checkout' === $tab && empty( $section ) ) {
			$this->enqueue_gateway_list_styles();
			return;
		}

		if ( GeneralSettings::TAB === $tab ) {
			$this->enqueue_settings_scripts( 'pagbank-general-settings', 'dist/admin/general-settings.js' );
			return;
		}

		if ( ! in_array( $section, self::get_gateway_ids(), true ) ) {
			return;
		}

		// Enqueue React gateway settings.
		$this->enqueue_settings_scripts( 'pagbank-gateway-settings', 'dist/admin/gateway-settings.js', $section );
	}

	/**
	 * Enqueue styles for gateway list page.
	 */
	private function enqueue_gateway_list_styles(): void {
		wp_enqueue_style(
			'pagbank-gateway-list',
			plugins_url( 'dist/styles/admin/gateway-list.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION
		);

		// Pass dynamic values via CSS custom properties.
		$icon_url   = plugins_url( 'dist/images/icons/pagbank.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
		$badge_text = __( 'Official PagBank', 'pagbank-for-woocommerce' );

		wp_add_inline_style(
			'pagbank-gateway-list',
			':root { --pagbank-icon-url: url("' . esc_url( $icon_url ) . '"); --pagbank-badge-text: "' . esc_attr( $badge_text ) . '"; }'
		);
	}

	/**
	 * Enqueue one of the React settings screens.
	 *
	 * @param string $handle     Script handle.
	 * @param string $script     Script path inside the plugin.
	 * @param string $gateway_id Gateway ID, on the screen of a gateway.
	 */
	private function enqueue_settings_scripts( string $handle, string $script, string $gateway_id = '' ): void {
		$dependencies = array(
			'react',
			'react-jsx-runtime',
			'react-dom',
			'wp-element',
			'wp-components',
			'wp-api-fetch',
			'wp-html-entities',
			'wp-i18n',
		);

		wp_enqueue_script(
			$handle,
			plugins_url( $script, PAGBANK_WOOCOMMERCE_FILE_PATH ),
			$dependencies,
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		wp_set_script_translations( $handle, 'pagbank-for-woocommerce' );

		wp_enqueue_style(
			'pagbank-gateway-settings',
			plugins_url( 'dist/styles/admin/gateway-settings.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array( 'wp-components' ),
			PAGBANK_WOOCOMMERCE_VERSION
		);

		wp_localize_script(
			$handle,
			'pagbankSettings',
			array(
				'gatewayId'                   => $gateway_id,
				'registeredGatewayIds'        => self::get_gateway_ids(),
				'restUrl'                     => rest_url(),
				'nonce'                       => wp_create_nonce( 'wp_rest' ),
				'oauthNonce'                  => wp_create_nonce( 'pagbank_woocommerce_oauth' ),
				'ajaxUrl'                     => admin_url( 'admin-ajax.php' ),
				'isLocalhost'                 => Helpers::is_localhost(),
				'connectApplications'         => Connect::get_connect_applications(),
				'defaultSandboxApplicationId' => Connect::get_default_sandbox_application_id(),
				'pluginUrl'                   => plugins_url( '', PAGBANK_WOOCOMMERCE_FILE_PATH ),
				'walletUnmetRequirements'     => Wallets::get_unmet_requirements(),
				'storeUrl'                    => home_url(),
				'settingsUrl'                 => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' ),
				'generalSettingsUrl'          => GeneralSettings::url(),
				'logsUrl'                     => admin_url( 'admin.php?page=wc-status&tab=logs&source=' ),
			)
		);

		// Configure api-fetch to use the nonce.
		wp_add_inline_script(
			'wp-api-fetch',
			sprintf(
				'wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( "%s" ) );',
				wp_create_nonce( 'wp_rest' )
			),
			'after'
		);
	}
}
