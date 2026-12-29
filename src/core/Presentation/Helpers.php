<?php
/**
 * Application helper public static functions.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Caches\OrderCache;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use PagBank_WooCommerce\Validators\CPF;
use PagBank_WooCommerce\Validators\CNPJ;
use PagBank_WooCommerce\Validators\AlphanumericCNPJ;
use WC_Cache_Helper;
use WC_Data_Store;
use WC_Order;

/**
 * Class Helpers.
 */
class Helpers {

	/**
	 * Format money to cents.
	 *
	 * @param float $value Value.
	 */
	public static function format_money_cents( float $value ): int {
		return (int) round( $value * 100 );
	}

	/**
	 * Format money from cents.
	 *
	 * @param int $value Value.
	 */
	public static function format_money_from_cents( int $value ): float {
		return (float) ( $value / 100 );
	}

	/**
	 * Format money to string.
	 *
	 * @param float $value Value.
	 */
	public static function format_money( float $value ): string {
		$currency_symbol    = get_woocommerce_currency_symbol();
		$decimal_separator  = wc_get_price_decimal_separator();
		$thousand_separator = wc_get_price_thousand_separator();
		$decimals           = wc_get_price_decimals();
		$price_format       = get_woocommerce_price_format();

		$price = sprintf( $price_format, $currency_symbol, number_format( $value, $decimals, $decimal_separator, $thousand_separator ) );

		return html_entity_decode( $price );
	}

	/**
	 * Base64 encode text.
	 *
	 * @param string $text Text.
	 */
	public static function encode_text( string $text ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $text );
	}

	/**
	 * Base64 decode text.
	 *
	 * @param string $text Text.
	 */
	public static function decode_text( string $text ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return base64_decode( $text );
	}

	/**
	 * Sanitize checkout field.
	 *
	 * @param string $html The HTML content.
	 *
	 * @return string Sanitized HTML content.
	 */
	public static function sanitize_checkout_field( string $html ): string {
		return wp_kses(
			html_entity_decode( $html ?? '' ),
			array(
				'fieldset' => array(
					'id'    => array(),
					'class' => array(),
				),
				'span'     => array(
					'id' => array(),
				),
				'p'        => array(
					'class' => array(),
				),
				'input'    => array(
					'id'             => array(),
					'name'           => array(),
					'class'          => array(),
					'autocomplete'   => array(),
					'autocorrect'    => array(),
					'autocapitalize' => array(),
					'spellcheck'     => array(),
					'type'           => array(),
					'style'          => array(),
				),
				'label'    => array(
					'for' => array(),
				),
			)
		);
	}

	/**
	 * Check if WooCommerce is activated.
	 *
	 * @return bool If WooCommerce is activated.
	 */
	public static function is_woocommerce_activated(): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		return class_exists( 'WooCommerce' ) || in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ), true );
	}

	/**
	 * Check if WCFM Marketplace is activated. Reliable from `plugins_loaded` on.
	 *
	 * WCFM Core alone is only a dashboard and can run on top of Dokan.
	 *
	 * @return bool If WCFM Marketplace is activated.
	 */
	public static function is_wcfm_marketplace_activated(): bool {
		return class_exists( 'WCFMmp' );
	}

	/**
	 * Check if Dokan is activated. Reliable from `plugins_loaded` on.
	 *
	 * @return bool If Dokan is activated.
	 */
	public static function is_dokan_activated(): bool {
		return class_exists( 'WeDevs_Dokan' );
	}

	/**
	 * Check if the store is localhost.
	 *
	 * @return bool If is localhost.
	 */
	public static function is_localhost(): bool {
		return wp_parse_url( get_site_url() )['host'] === 'localhost';
	}

	/**
	 * Validate CPF number.
	 *
	 * @param string $cpf CPF number (with or without formatting).
	 *
	 * @return bool True if valid, false otherwise.
	 */
	public static function is_valid_cpf( string $cpf ): bool {
		$validator = new CPF( $cpf );

		return $validator->is_valid();
	}

	/**
	 * Format CPF number.
	 *
	 * @param string $cpf CPF number (with or without formatting).
	 *
	 * @return string Formatted CPF (000.000.000-00).
	 */
	public static function format_cpf( string $cpf ): string {
		$validator = new CPF( $cpf );

		return $validator->format();
	}

	/**
	 * Whether a cellphone number is valid, a Brazilian one unless it has a country code.
	 *
	 * @param string $cellphone Cellphone number in any accepted notation.
	 */
	public static function is_valid_cellphone( string $cellphone ): bool {
		$phone_util = PhoneNumberUtil::getInstance();

		try {
			return $phone_util->isValidNumber( $phone_util->parse( $cellphone, 'BR' ) );
		} catch ( NumberParseException $e ) {
			return false;
		}
	}

	/**
	 * Format a cellphone number as (00) 00000-0000.
	 *
	 * National, not international: it matches what the checkout masks render, so
	 * a stored value round-trips instead of its +55 being read back as the DDD. A
	 * number of another country keeps its code.
	 *
	 * @param string $cellphone Cellphone number in any accepted notation.
	 */
	public static function format_cellphone( string $cellphone ): string {
		$phone_util = PhoneNumberUtil::getInstance();

		try {
			$number = $phone_util->parse( $cellphone, 'BR' );

			return $phone_util->format( $number, 55 === $number->getCountryCode() ? PhoneNumberFormat::NATIONAL : PhoneNumberFormat::INTERNATIONAL );
		} catch ( NumberParseException $e ) {
			return $cellphone;
		}
	}

	/**
	 * Validate CNPJ number.
	 *
	 * When PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED is true, validates both traditional
	 * numeric CNPJ and the new alphanumeric format (starting July 2026).
	 *
	 * @param string $cnpj CNPJ number (with or without formatting).
	 *
	 * @return bool True if valid, false otherwise.
	 */
	public static function is_valid_cnpj( string $cnpj ): bool {
		if ( self::get_constant_value( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', false ) ) {
			$validator = new AlphanumericCNPJ( $cnpj );

			return $validator->is_valid();
		}

		$validator = new CNPJ( $cnpj );

		return $validator->is_valid();
	}

	/**
	 * Format CNPJ number.
	 *
	 * When PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED is true, formats both traditional
	 * numeric CNPJ and the new alphanumeric format (starting July 2026).
	 *
	 * @param string $cnpj CNPJ number (with or without formatting).
	 *
	 * @return string Formatted CNPJ (00.000.000/0000-00 or XX.XXX.XXX/XXXX-XX).
	 */
	public static function format_cnpj( string $cnpj ): string {
		if ( self::get_constant_value( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', false ) ) {
			$validator = new AlphanumericCNPJ( $cnpj );

			return $validator->format();
		}

		$validator = new CNPJ( $cnpj );

		return $validator->format();
	}

	/**
	 * Format CPF or CNPJ number based on its length/validity.
	 *
	 * @param string $value CPF or CNPJ number (with or without formatting).
	 *
	 * @return string|null Formatted CPF/CNPJ or null if invalid.
	 */
	public static function format_cpf_or_cnpj( string $value ): ?string {
		$is_valid_cpf  = self::is_valid_cpf( $value );
		$is_valid_cnpj = self::is_valid_cnpj( $value );

		return $is_valid_cpf ? self::format_cpf( $value ) : ( $is_valid_cnpj ? self::format_cnpj( $value ) : null );
	}

	/**
	 * Get the value of a PagBank constant if defined.
	 *
	 * Use this method to retrieve string/value constants like PAGBANK_WEBHOOK_SITE_URL.
	 *
	 * @param string $constant_name The full constant name.
	 * @param mixed  $fallback      Fallback value if constant is not defined.
	 *
	 * @return mixed The constant value or fallback.
	 */
	public static function get_constant_value( string $constant_name, $fallback = null ) {
		return \defined( $constant_name ) ? \constant( $constant_name ) : $fallback;
	}

	/**
	 * Filter a string to keep only numeric characters.
	 *
	 * @param string $value Input string.
	 *
	 * @return string String containing only numbers.
	 */
	public static function filter_only_numbers( string $value ): string {
		return preg_replace( '/[^0-9]/', '', $value );
	}

	/**
	 * Sanitize a CNPJ value, preserving its raw characters.
	 *
	 * When PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED is true, letters are
	 * preserved and uppercased to support the new alphanumeric CNPJ format
	 * (starting July 2026). Otherwise, only digits are kept (legacy behavior).
	 *
	 * @param string $value CNPJ number (with or without formatting).
	 *
	 * @return string The sanitized CNPJ (alphanumeric uppercase or digits only).
	 */
	public static function sanitize_cnpj( string $value ): string {
		if ( self::get_constant_value( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', false ) ) {
			return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $value ) );
		}

		return self::filter_only_numbers( $value );
	}

	/**
	 * Validate alphanumeric CNPJ (new format starting July 2026).
	 *
	 * The alphanumeric CNPJ has 14 positions:
	 * - First 12 positions: alphanumeric (0-9, A-Z)
	 * - Last 2 positions: numeric digits (verification digits)
	 *
	 * The verification digits are calculated using module 11, where each character
	 * is converted to its ASCII code minus 48 (so '0' = 0, 'A' = 17, 'Z' = 42).
	 *
	 * @see https://www.gov.br/receitafederal/pt-br/acesso-a-informacao/acoes-e-programas/programas-e-atividades/cnpj-alfanumerico
	 * @see https://www.serpro.gov.br/menu/noticias/noticias-2024/cnpj-alfanumerico
	 *
	 * @param string $cnpj CNPJ alfanumérico (with or without formatting).
	 *
	 * @return bool True if valid, false otherwise.
	 */
	public static function is_valid_alphanumeric_cnpj( string $cnpj ): bool {
		$validator = new AlphanumericCNPJ( $cnpj );

		return $validator->is_valid();
	}

	/**
	 * Format alphanumeric CNPJ.
	 *
	 * @param string $cnpj CNPJ alfanumérico (without formatting).
	 *
	 * @return string Formatted CNPJ (XX.XXX.XXX/XXXX-XX).
	 */
	public static function format_alphanumeric_cnpj( string $cnpj ): string {
		$validator = new AlphanumericCNPJ( $cnpj );

		return $validator->format();
	}

	/**
	 * Check if the checkout page uses WooCommerce Blocks.
	 *
	 * @return bool True if using Blocks checkout, false for legacy checkout.
	 */
	public static function is_checkout_block(): bool {
		$checkout_page_id = wc_get_page_id( 'checkout' );

		if ( $checkout_page_id <= 0 ) {
			return false;
		}

		$checkout_page = get_post( $checkout_page_id );

		if ( ! $checkout_page ) {
			return false;
		}

		return has_block( 'woocommerce/checkout', $checkout_page );
	}

	/**
	 * Parse CPF or CNPJ value and return structured data.
	 *
	 * @param string $value CPF or CNPJ number (with or without formatting).
	 *
	 * @return array{type: string, value: string|null, is_valid: bool, error_message: string|null} Parsed data.
	 */
	public static function parse_cpf_or_cnpj( string $value ): array {
		$is_valid_cpf  = self::is_valid_cpf( $value );
		$is_valid_cnpj = self::is_valid_cnpj( $value );

		$is_valid = $is_valid_cpf || $is_valid_cnpj;

		// Sanitize keeping the characters relevant to each document type. CPF is
		// always numeric; CNPJ may be alphanumeric when the new format is enabled.
		$sanitized = $is_valid_cpf ? self::filter_only_numbers( $value ) : self::sanitize_cnpj( $value );

		// Determine error message based on validation result.
		$error_message = null;
		if ( ! $is_valid ) {
			$length = strlen( $sanitized );

			if ( 11 === $length ) {
				$error_message = __( 'Invalid CPF. Please check the digits you entered.', 'pagbank-for-woocommerce' );
			} elseif ( 14 === $length ) {
				$error_message = __( 'Invalid CNPJ. Please check the digits you entered.', 'pagbank-for-woocommerce' );
			} else {
				$error_message = __( 'Invalid CPF/CNPJ. Enter 11 digits for a CPF or 14 for a CNPJ.', 'pagbank-for-woocommerce' );
			}
		}

		return array(
			'type'          => $is_valid_cpf ? 'cpf' : ( $is_valid_cnpj ? 'cnpj' : 'unknown' ),
			'value'         => $is_valid ? $sanitized : null,
			'is_valid'      => $is_valid,
			'error_message' => $error_message,
		);
	}

	/**
	 * Queue a payment error notice for the legacy checkout.
	 *
	 * The Store API renders the `message` returned by `process_payment()` and
	 * never flushes the notice queue when a gateway fails with one, so a notice
	 * added here survives in the session and `CartController::validate_cart_items()`
	 * turns it into a 409 cart error on the customer's next place-order request,
	 * blocking every retry before any gateway runs.
	 *
	 * @param string $message Customer-facing error message.
	 */
	public static function add_payment_error_notice( string $message ): void {
		if ( WC()->is_store_api_request() ) {
			return;
		}

		wc_add_notice( $message, 'error' );
	}

	/**
	 * Whether a new card payment meets the gateway's 3DS requirement.
	 *
	 * AUTH_NOT_SUPPORTED carries no authentication id, so it only passes when the
	 * store accepts payments without 3DS authentication.
	 *
	 * @param bool        $threeds_enabled       Whether 3DS is required.
	 * @param bool        $allow_unauthenticated Whether payments without 3DS authentication are accepted.
	 * @param string|null $threeds_id            Authentication id posted by the checkout.
	 * @param string|null $threeds_status        Authentication status posted by the checkout.
	 */
	public static function is_threeds_requirement_met(
		bool $threeds_enabled,
		bool $allow_unauthenticated,
		?string $threeds_id,
		?string $threeds_status
	): bool {
		if ( ! $threeds_enabled || ( null !== $threeds_id && '' !== $threeds_id ) ) {
			return true;
		}

		return $allow_unauthenticated && ThreeDSAuthentication::AUTH_NOT_SUPPORTED === $threeds_status;
	}

	/**
	 * Installments to charge.
	 *
	 * @param bool        $is_choice_allowed Whether the customer can choose installments for this order.
	 * @param string|null $posted            Installments posted by the checkout.
	 */
	public static function resolve_installments( bool $is_choice_allowed, ?string $posted ): int {
		// validate_fields() enforces the maximum, but lets an empty value or a zero pass when the cart is empty.
		return $is_choice_allowed ? max( 1, (int) $posted ) : 1;
	}

	/**
	 * Read an order from the database, whatever this request had cached of it.
	 *
	 * Another request may have changed the order since, and `wc_get_order()` would not show it.
	 *
	 * @param int $order_id Order id.
	 */
	public static function get_fresh_order( int $order_id ): ?WC_Order {
		self::clear_order_cache( $order_id );

		$order = wc_get_order( $order_id );

		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Forget what this request has cached of an order or refund.
	 *
	 * @param int $order_id Order or refund id.
	 */
	public static function clear_order_cache( int $order_id ): void {
		clean_post_cache( $order_id );

		wp_cache_delete( WC_Order::generate_meta_cache_key( $order_id, 'orders' ), 'orders' );
		wp_cache_delete( 'order-items-' . $order_id, 'orders' );

		// WooCommerce renamed the first key to the second one after 9.9.
		foreach ( array( 'refunds', 'refund_ids', 'total_refunded' ) as $key ) {
			wp_cache_delete( WC_Cache_Helper::get_cache_prefix( 'orders' ) . $key . $order_id, 'orders' );
		}

		// Only the HPOS data store has it, for its optional data cache.
		$data_store = WC_Data_Store::load( 'order' );

		if ( $data_store->has_callable( 'clear_cached_data' ) ) {
			// @phpstan-ignore method.notFound (WC_Data_Store forwards it to the data store.)
			$data_store->clear_cached_data( array( $order_id ) );
		}

		wc_get_container()->get( OrderCache::class )->remove( $order_id );
	}
}
