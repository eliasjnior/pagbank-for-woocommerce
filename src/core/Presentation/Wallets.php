<?php
/**
 * Shared rules of the digital wallets (Google Pay and Apple Pay).
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Wallets.
 */
class Wallets {

	/**
	 * First WooCommerce whose Checkout block accepts a gateway's own place order button.
	 */
	public const MINIMUM_WC_VERSION = '10.6';

	/**
	 * Whether a WooCommerce version can render the official wallet buttons.
	 *
	 * @param string|null $version WooCommerce version, null when unknown.
	 */
	public static function is_woocommerce_version_supported( ?string $version ): bool {
		return null !== $version && version_compare( $version, self::MINIMUM_WC_VERSION, '>=' );
	}

	/**
	 * Whether the installed WooCommerce can render the official wallet buttons.
	 */
	public static function is_woocommerce_supported(): bool {
		return self::is_woocommerce_version_supported( self::get_woocommerce_version() );
	}

	/**
	 * Installed WooCommerce version.
	 */
	public static function get_woocommerce_version(): ?string {
		return defined( 'WC_VERSION' ) ? (string) WC_VERSION : null;
	}

	/**
	 * Message telling the admin to update WooCommerce.
	 *
	 * @param string|null $version Installed version, null when unknown.
	 */
	private static function get_woocommerce_version_message( ?string $version ): string {
		return sprintf(
			/* translators: 1: minimum WooCommerce version, 2: installed WooCommerce version. */
			__( 'This payment method requires WooCommerce %1$s or newer. Your store runs version %2$s. Update WooCommerce to offer it at checkout.', 'pagbank-for-woocommerce' ),
			self::MINIMUM_WC_VERSION,
			$version ?? '?'
		);
	}

	/**
	 * What the store still lacks to show the wallets at checkout.
	 *
	 * @return array<string>
	 */
	public static function get_unmet_requirements(): array {
		return self::describe_unmet_requirements(
			self::get_woocommerce_version(),
			Helpers::is_checkout_block(),
			get_woocommerce_currency(),
			'https' === wp_parse_url( wc_get_checkout_url(), PHP_URL_SCHEME )
		);
	}

	/**
	 * Describe the requirements a store does not meet.
	 *
	 * @param string|null $version           WooCommerce version, null when unknown.
	 * @param bool        $is_checkout_block Whether the checkout page uses the Checkout block.
	 * @param string      $currency          Store currency.
	 * @param bool        $is_https          Whether the checkout is served over HTTPS.
	 *
	 * @return array<string>
	 */
	public static function describe_unmet_requirements( ?string $version, bool $is_checkout_block, string $currency, bool $is_https ): array {
		$errors = array();

		if ( ! self::is_woocommerce_version_supported( $version ) ) {
			$errors[] = self::get_woocommerce_version_message( $version );
		}

		if ( ! $is_checkout_block ) {
			$errors[] = __( 'The checkout page must use the WooCommerce Checkout block. This payment method is not available on the classic (shortcode) checkout.', 'pagbank-for-woocommerce' );
		}

		if ( 'BRL' !== $currency ) {
			$errors[] = __( 'The store currency is not BRL.', 'pagbank-for-woocommerce' );
		}

		if ( ! $is_https ) {
			$errors[] = __( 'The checkout must use HTTPS (SSL).', 'pagbank-for-woocommerce' );
		}

		return $errors;
	}

	/**
	 * Whether a value looks like the merchant ID issued by Google, unlike PagBank's `ACCO_` one.
	 *
	 * @param string $merchant_id Merchant ID.
	 */
	public static function is_valid_google_merchant_id( string $merchant_id ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9]{10,}$/D', trim( $merchant_id ) );
	}

	/**
	 * Card authentication methods to request from Google.
	 *
	 * @param bool $device_authenticated_only Whether to refuse cards charged without authentication.
	 *
	 * @return array<string>
	 */
	public static function get_google_auth_methods( bool $device_authenticated_only ): array {
		return $device_authenticated_only ? array( 'CRYPTOGRAM_3DS' ) : array( 'PAN_ONLY', 'CRYPTOGRAM_3DS' );
	}

	/**
	 * Whether the current checkout can show the wallet buttons.
	 */
	public static function is_checkout_supported(): bool {
		if ( ! self::is_woocommerce_supported() || ! Helpers::is_checkout_block() ) {
			return false;
		}

		// WooCommerce renders the classic form to pay an existing order, even when the checkout page uses the block.
		return ! is_wc_endpoint_url( 'order-pay' );
	}

	/**
	 * Get the wallet token posted by the Checkout block.
	 *
	 * @param string $field Field name.
	 *
	 * @return string|null The JSON token as the wallet issued it, or null when it is missing or malformed.
	 */
	public static function get_posted_token( string $field ): ?string {
		// The Store API fills $_POST without slashes, so wp_unslash() would strip the backslashes of the JSON nested in the token.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- WooCommerce verifies the nonce; the token is signed, so it is validated as JSON and never altered.
		$token = $_POST[ $field ] ?? null;

		if ( ! is_string( $token ) ) {
			return null;
		}

		$decoded = json_decode( $token, true );

		return is_array( $decoded ) && ! empty( $decoded ) ? $token : null;
	}

	/**
	 * Whether a charge returned by PagBank was paid with a wallet. Its payment method type is the one of a card.
	 *
	 * @param array $charge Charge returned by PagBank.
	 */
	public static function is_wallet_charge( array $charge ): bool {
		return in_array( $charge['payment_method']['card']['wallet']['type'] ?? '', array( 'GOOGLE_PAY', 'APPLE_PAY' ), true );
	}

	/**
	 * Hide the wallet tokens of an order request, for logging.
	 *
	 * @param array $body Request body.
	 */
	public static function mask_keys( array $body ): array {
		if ( ! isset( $body['charges'] ) || ! is_array( $body['charges'] ) ) {
			return $body;
		}

		foreach ( $body['charges'] as $index => $charge ) {
			if ( isset( $charge['payment_method']['card']['wallet']['key'] ) ) {
				$body['charges'][ $index ]['payment_method']['card']['wallet']['key'] = '*****';
			}
		}

		return $body;
	}
}
