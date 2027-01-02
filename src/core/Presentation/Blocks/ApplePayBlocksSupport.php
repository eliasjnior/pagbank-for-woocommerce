<?php
/**
 * Apple Pay Blocks Support for WooCommerce Checkout Blocks.
 *
 * @package PagBank_WooCommerce\Presentation\Blocks
 */

namespace PagBank_WooCommerce\Presentation\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use PagBank_WooCommerce\Gateways\ApplePayPaymentGateway;
use PagBank_WooCommerce\Presentation\ApplePaySession;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ApplePayBlocksSupport.
 */
final class ApplePayBlocksSupport extends AbstractPaymentMethodType {

	/**
	 * Payment method name.
	 *
	 * @var string
	 */
	protected $name = 'pagbank_apple_pay';

	/**
	 * Gateway instance.
	 */
	private ?ApplePayPaymentGateway $gateway = null;

	/**
	 * Initializes the payment method.
	 */
	public function initialize(): void {
		$this->settings = get_option( 'woocommerce_pagbank_apple_pay_settings', array() );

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
		$asset_path = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/public/blocks/checkout-apple-pay.js';

		if ( ! file_exists( $asset_path ) ) {
			return array();
		}

		// Register Apple Pay SDK (external script, versioning managed by Apple).
		wp_register_script(
			'apple-pay-sdk',
			'https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js',
			array(),
			'1.0', // External SDK version placeholder.
			true
		);

		wp_register_script(
			'pagbank-apple-pay-blocks',
			plugins_url( 'dist/public/blocks/checkout-apple-pay.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(
				'react',
				'react-jsx-runtime',
				'wc-blocks-registry',
				'wc-settings',
				'wp-data',
				'wp-html-entities',
				'wp-element',
				'apple-pay-sdk',
			),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		wp_localize_script(
			'pagbank-apple-pay-blocks',
			'pagbank_apple_pay_data',
			array(
				'plugin_url' => plugins_url( '', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			)
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'pagbank-apple-pay-blocks', 'pagbank-for-woocommerce' );
		}

		return array( 'pagbank-apple-pay-blocks' );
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
		return array(
			'title'         => $this->get_setting( 'title', __( 'Apple Pay', 'pagbank-for-woocommerce' ) ),
			'description'   => $this->get_setting( 'description', '' ),
			'icon'          => $this->gateway ? $this->gateway->icon : '',
			'supports'      => $this->get_supported_features(),
			'merchant_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'session_url'   => \WC_AJAX::get_endpoint( ApplePaySession::AJAX_ACTION ),
			'session_nonce' => wp_create_nonce( ApplePaySession::AJAX_ACTION ),
			'messages'      => array(
				'token_error' => __( 'Unable to get the Apple Pay payment token.', 'pagbank-for-woocommerce' ),
			),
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
