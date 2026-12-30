<?php
/**
 * Api helper public static functions.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use PagBank_WooCommerce\Gateways\BoletoPaymentGateway;
use PagBank_WooCommerce\Gateways\CheckoutPaymentGateway;
use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Gateways\GooglePayPaymentGateway;
use PagBank_WooCommerce\Gateways\ApplePayPaymentGateway;
use PagBank_WooCommerce\Gateways\PayWithPagBankGateway;
use PagBank_WooCommerce\Gateways\PixPaymentGateway;
use WC_Customer;
use WC_Order;
use WC_Payment_Tokens;
use WP_Error;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;

/**
 * Api helper class.
 *
 * @package PagBank_WooCommerce\Presentation
 */
class ApiHelpers {

	/**
	 * Read a Blocks additional checkout field from an order, if available.
	 *
	 * Returns an empty string when the Blocks runtime is unavailable or the
	 * field is not registered/filled (e.g. classic checkout, or a third-party
	 * plugin providing its own Blocks fields).
	 *
	 * @param WC_Order $order The order.
	 * @param string   $key   The additional checkout field key (e.g. pagbank/tax-id).
	 * @param string   $group The field group (billing or shipping).
	 */
	private static function get_order_additional_field( WC_Order $order, string $key, string $group ): string {
		if ( ! class_exists( Package::class ) ) {
			return '';
		}

		try {
			$checkout_fields = Package::container()->get( CheckoutFields::class );

			return (string) $checkout_fields->get_field_from_object( $key, $order, $group );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Get the first non-empty value from a list.
	 *
	 * @param array $values The values.
	 */
	private static function first_not_empty( array $values ): string {
		foreach ( $values as $value ) {
			if ( ! empty( $value ) ) {
				return (string) $value;
			}
		}

		return '';
	}

	/**
	 * Get order person type.
	 *
	 * Reads the Blocks additional checkout field first, then falls back to
	 * the legacy meta contract shared with the external checkout fields
	 * plugins, so every checkout combination (Blocks or classic, native or
	 * third-party fields) and non-checkout contexts (subscription renewals,
	 * admin-created orders) resolve the same way.
	 *
	 * @param WC_Order $order The order.
	 * @return array{type: string, tax_id: string}  The data.
	 */
	private static function get_order_person_type( WC_Order $order ): array {
		// Prefer the Blocks additional checkout fields (Store API checkouts).
		$blocks_persontype = self::get_not_empty(
			self::get_order_additional_field( $order, 'pagbank/persontype', 'billing' ),
			self::get_order_additional_field( $order, 'pagbank/persontype', 'shipping' )
		);
		$blocks_cpf        = self::get_not_empty(
			self::get_order_additional_field( $order, 'pagbank/cpf', 'billing' ),
			self::get_order_additional_field( $order, 'pagbank/cpf', 'shipping' )
		);
		$blocks_cnpj       = self::get_not_empty(
			self::get_order_additional_field( $order, 'pagbank/cnpj', 'billing' ),
			self::get_order_additional_field( $order, 'pagbank/cnpj', 'shipping' )
		);

		$tax_id = '2' === $blocks_persontype ? $blocks_cnpj : self::get_not_empty( $blocks_cpf, $blocks_cnpj );

		if ( ! $tax_id ) {
			// Orders placed before the person type split used a unified field.
			$tax_id = self::get_not_empty(
				self::get_order_additional_field( $order, 'pagbank/tax-id', 'billing' ),
				self::get_order_additional_field( $order, 'pagbank/tax-id', 'shipping' )
			);
		}

		if ( $tax_id ) {
			$parsed_tax_id = Helpers::parse_cpf_or_cnpj( $tax_id );

			if ( $parsed_tax_id['is_valid'] ) {
				return array(
					'type'   => $parsed_tax_id['type'],
					'tax_id' => $parsed_tax_id['value'],
				);
			}
		}

		// `_billing_persontype` is the key written by this plugin and the
		// external plugins; `_billing_person_type` is kept as a secondary
		// read for orders created before this convention was aligned.
		$person_type = self::get_not_empty( (string) $order->get_meta( '_billing_persontype' ), (string) $order->get_meta( '_billing_person_type' ) );
		$cpf         = Helpers::filter_only_numbers( (string) $order->get_meta( '_billing_cpf' ) );
		$cnpj        = Helpers::sanitize_cnpj( (string) $order->get_meta( '_billing_cnpj' ) );

		switch ( $person_type ) {
			case '2':
			case 'cnpj':
				return array(
					'type'   => 'cnpj',
					'tax_id' => $cnpj,
				);
			case '1':
			case 'cpf':
				return array(
					'type'   => 'cpf',
					'tax_id' => $cpf,
				);
			default:
				return array(
					'type'   => $cnpj ? 'cnpj' : 'cpf',
					'tax_id' => $cnpj ? $cnpj : $cpf,
				);
		}
	}

	/**
	 * Get order tax id.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_order_tax_id_api_data( WC_Order $order ): string {
		$data = self::get_order_person_type( $order );

		return $data['tax_id'];
	}

	/**
	 * Get the paid products of an order.
	 *
	 * @param WC_Order $order           Order.
	 * @param int      $max_name_length Longest item name the endpoint accepts.
	 */
	private static function get_order_products_api_data( WC_Order $order, int $max_name_length ): array {
		$items = array();

		if ( 0 < count( $order->get_items() ) ) {
			foreach ( $order->get_items() as $order_item ) {
				if ( $order_item['qty'] ) {
					$unit_amount = Helpers::format_money_cents( $order->get_item_subtotal( $order_item, false ) );

					if ( 0 >= $unit_amount ) {
						continue;
					}

					$item_name = self::sanitize_pagbank_item_name( (string) $order_item['name'], $max_name_length );

					$items[] = array(
						'name'        => '' !== $item_name ? $item_name : self::get_order_description( $order, $max_name_length ),
						'unit_amount' => $unit_amount,
						'quantity'    => $order_item['qty'],
					);
				}
			}
		}

		return $items;
	}

	/**
	 * Get order items.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_items_api_data( WC_Order $order ): array {
		$items = self::get_order_products_api_data( $order, 200 );

		// PagBank requires an item, but an order can charge only shipping or fees when its products are free.
		return $items ? $items : self::get_order_total_item( $order, 200 );
	}

	/**
	 * Represent the whole order as a single item.
	 *
	 * @param WC_Order $order           Order.
	 * @param int      $max_name_length Longest item name the endpoint accepts.
	 */
	private static function get_order_total_item( WC_Order $order, int $max_name_length ): array {
		$total = Helpers::format_money_cents( $order->get_total() );

		if ( 0 >= $total ) {
			return array();
		}

		return array(
			array(
				'name'        => self::get_order_description( $order, $max_name_length ),
				'unit_amount' => $total,
				'quantity'    => 1,
			),
		);
	}

	/**
	 * Describe the order as the customer sees it at PagBank.
	 *
	 * @param WC_Order $order      Order.
	 * @param int      $max_length Longest text the field accepts.
	 */
	private static function get_order_description( WC_Order $order, int $max_length = 100 ): string {
		return self::sanitize_pagbank_item_name(
			// translators: %1$s: order id, %2$s: blog name.
			sprintf( __( 'Order %1$s - %2$s', 'pagbank-for-woocommerce' ), $order->get_id(), get_bloginfo( 'name' ) ),
			$max_length
		);
	}

	/**
	 * Fit a product or store name in a PagBank text field.
	 *
	 * Checkout PagBank refuses anything that looks like a tag, even "< 5 kg >", and the firewall of
	 * the other endpoints refuses some of them.
	 *
	 * @param string $name       Raw name.
	 * @param int    $max_length Longest text the field accepts, in characters.
	 */
	public static function sanitize_pagbank_item_name( string $name, int $max_length ): string {
		$cleaned = preg_replace(
			array( '/<\/?[a-z][^<>]*>/i', '/<([^<>]*)>/', '/ {2,}/' ),
			array( ' ', '‹$1›', ' ' ),
			str_replace( '&ndash;', '-', $name )
		);

		return self::clip( trim( (string) $cleaned ), $max_length );
	}

	/**
	 * Get order customer.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_customer_api_data( WC_Order $order ): array {
		return array(
			'name'   => self::clip( self::get_order_customer_name( $order ), 120 ),
			'email'  => self::sanitize_pagbank_email( $order->get_billing_email() ),
			'tax_id' => self::get_order_tax_id_api_data( $order ),
		);
	}

	/**
	 * POST field carrying the per-submission identifier.
	 *
	 * The Blocks checkout sends it through `paymentMethodData`, which
	 * WooCommerce copies into `$_POST` before calling `process_payment()`
	 * (see `StoreApi\Legacy::process_legacy_payment`), so both checkouts
	 * read it from the same place.
	 */
	public const SUBMISSION_ID_FIELD = 'pagbank_submission_id';

	/**
	 * Read the submission identifier sent by the checkout, if any.
	 *
	 * Absent on flows with no browser submit (subscription renewals,
	 * admin-created orders), where the owning order ID already scopes the
	 * idempotency key.
	 */
	public static function get_request_submission_id(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only; the checkout verifies its own nonce.
		if ( ! isset( $_POST[ self::SUBMISSION_ID_FIELD ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only; the checkout verifies its own nonce.
		$submission_id = sanitize_text_field( wp_unslash( $_POST[ self::SUBMISSION_ID_FIELD ] ) );

		return is_string( $submission_id ) && '' !== $submission_id ? $submission_id : null;
	}

	/**
	 * Compute an idempotency key for a create-order request.
	 *
	 * Keyed on the submission identifier the checkout generates per attempt, so
	 * resending one attempt dedupes while a deliberate retry is accepted. The
	 * order ID cannot do this: a declined payment keeps the same WC order, so
	 * retries reused the key while the body shifted underneath them (fresh
	 * encrypted blob, new Pix expiration, different `store` flag) and PagBank
	 * answered IDEMPOTENCY_CONFLICT.
	 *
	 * Without an identifier the payload itself stands in, which keeps retries
	 * working when the checkout script is stale. Deterministic payloads (a
	 * renewal charging a stored card) still hash the same, so a re-run cron
	 * cannot charge twice.
	 *
	 * @param array       $data          The create-order payload.
	 * @param int|null    $order_id      Owning WC order ID.
	 * @param string|null $submission_id Per-submission identifier from the checkout.
	 */
	public static function get_create_order_idempotency_key( array $data, ?int $order_id = null, ?string $submission_id = null ): string {
		$parts = array(
			(string) ( $order_id ?? '' ),
			(string) ( $submission_id ?? '' ),
			$data['customer']['email'] ?? '',
			$data['customer']['tax_id']['value'] ?? '',
			(string) ( $data['charges'][0]['amount']['value'] ?? '' ),
			$data['charges'][0]['payment_method']['type'] ?? '',
			$data['charges'][0]['payment_method']['authentication_method']['id'] ?? '',
			(string) wp_json_encode( $data['items'] ?? array() ),
		);

		if ( null === $submission_id ) {
			$parts[] = (string) wp_json_encode( $data );
		}

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Compute an idempotency key for a refund request.
	 *
	 * The scope tells apart refunds of the same amount that WooCommerce records on
	 * different orders of one charge, or one after another on the same order.
	 *
	 * @param string $charge_id Charge ID.
	 * @param float  $amount    Amount in reais.
	 * @param string $scope     Order and attempt of the refund.
	 */
	public static function get_refund_idempotency_key( string $charge_id, float $amount, string $scope = '' ): string {
		return md5( $charge_id . '|' . Helpers::format_money_cents( $amount ) . ( '' === $scope ? '' : '|' . $scope ) );
	}

	/**
	 * Clean a person/company name before it is sent to the PagBank API.
	 *
	 * Customers type digits and symbols into billing names ("Elias jiniid5"),
	 * which PagBank rejects (40002) or mishandles. Only letters, apostrophes and
	 * hyphens inside words survive; digits too when `$keep_digits` is set, for
	 * company names such as "3M do Brasil".
	 *
	 * @param string $name        Raw name.
	 * @param bool   $keep_digits Whether digits are part of the name.
	 */
	public static function sanitize_pagbank_name( string $name, bool $keep_digits = false ): string {
		$word = $keep_digits ? '\p{L}\p{M}\p{N}' : '\p{L}\p{M}';

		$cleaned = preg_replace(
			array(
				'/\x{2019}/u',
				$keep_digits ? '/(?!)/u' : '/\p{N}+/u',
				"/[^{$word}\s'-]+/u",
				// Apostrophes and hyphens only count inside a word.
				"/(?<![{$word}])['-]+|['-]+(?![{$word}])/u",
				'/\s+/u',
			),
			array( "'", '', ' ', ' ', ' ' ),
			$name
		);

		return trim( is_string( $cleaned ) ? $cleaned : '' );
	}

	/**
	 * Pick the first name that has both a first name and a surname.
	 *
	 * PagBank requires `customer.name` to carry both, so a cleaned name left
	 * with one word yields to the next candidate. When none has two words the
	 * first non-empty one is kept, as before.
	 *
	 * @param string[] $names Already sanitized names, in order of preference.
	 */
	public static function pick_pagbank_full_name( array $names ): string {
		$names = array_values( array_filter( $names, static fn( $name ) => '' !== $name ) );

		foreach ( $names as $name ) {
			if ( str_contains( $name, ' ' ) ) {
				return $name;
			}
		}

		return $names[0] ?? '';
	}

	/**
	 * Get the phone the 3DS authentication uses: the cellphone or, without it, the phone.
	 *
	 * LinkNacional's plugin stores the number and the code of its country apart.
	 *
	 * @param WC_Order|WC_Customer $wc_object Order or customer.
	 */
	public static function get_cellphone( $wc_object ): string {
		$prefix    = $wc_object instanceof WC_Order ? '_billing_' : 'billing_';
		$cellphone = (string) $wc_object->get_meta( $prefix . 'cellphone' );
		$phone     = $wc_object->get_billing_phone();
		$number    = '' !== $cellphone ? $cellphone : $phone;
		$code      = '' !== $cellphone ? (string) $wc_object->get_meta( $prefix . 'cellphone_country_code' ) : '';

		// The code of the phone says nothing about another number.
		if ( '' === $code && ( '' === $phone || Helpers::filter_only_numbers( $number ) === Helpers::filter_only_numbers( $phone ) ) ) {
			$code = (string) $wc_object->get_meta( $prefix . 'phone_country_code' );
		}

		$code = Helpers::filter_only_numbers( $code );

		if ( '' === $number || '+' === $number[0] || in_array( $code, array( '', '55' ), true ) ) {
			return $number;
		}

		$international = "+$code $number";

		return Helpers::is_valid_cellphone( $international ) ? $international : $number;
	}

	/**
	 * Get the name of who buys, as sent to PagBank: the company of an order with a
	 * CNPJ, otherwise the person.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_order_customer_name( WC_Order $order ): string {
		$company = self::get_order_company_name( $order );

		return '' !== $company ? $company : self::get_order_person_name( $order );
	}

	/**
	 * Get the company that buys, as sent to PagBank. Empty when the order goes under a person's name.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_order_company_name( WC_Order $order ): string {
		return 'cnpj' === self::get_order_person_type( $order )['type'] ? self::sanitize_pagbank_name( $order->get_billing_company(), true ) : '';
	}

	/**
	 * Get the order's person name as sent to PagBank, falling back to the shipping name.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_person_name( WC_Order $order ): string {
		return self::pick_pagbank_full_name(
			array(
				self::sanitize_pagbank_name( $order->get_formatted_billing_full_name() ),
				self::sanitize_pagbank_name( $order->get_formatted_shipping_full_name() ),
			)
		);
	}

	/**
	 * Get the card holder name as sent to PagBank.
	 *
	 * Falls back to the order's person name when nothing is left after cleaning,
	 * since PagBank requires a holder on encrypted and 3DS charges.
	 *
	 * @param string   $holder Holder name typed in the card form or stored on the token.
	 * @param WC_Order $order  Order.
	 */
	private static function get_card_holder_name( string $holder, WC_Order $order ): string {
		$name = self::sanitize_pagbank_name( $holder );

		return '' !== $name ? $name : self::get_order_person_name( $order );
	}

	/**
	 * Normalize an e-mail address for the PagBank API.
	 *
	 * The boleto `holder.email` rejects the whole order with 40002 on any
	 * capital letter, while `customer.email` accepts the same address. Only
	 * the payload is normalized; the stored order e-mail keeps its casing.
	 */
	public static function sanitize_pagbank_email( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * Normalize the e-mail of a boleto holder, which PagBank requires but refuses with a "+".
	 *
	 * Dropping the "+tag" reaches the same mailbox; `customer.email` still carries the full address.
	 *
	 * @param string $email E-mail address.
	 */
	public static function sanitize_pagbank_boleto_email( string $email ): string {
		return (string) preg_replace( '/^([^+@]+)\+[^@]*@/', '$1@', self::sanitize_pagbank_email( $email ) );
	}

	/**
	 * Cut a text to the characters a PagBank field accepts.
	 *
	 * Above 255 bytes PagBank answers an empty 500, which accents reach before the documented limit.
	 *
	 * @param string $text       Text.
	 * @param int    $max_length Longest text the field accepts, in characters.
	 */
	private static function clip( string $text, int $max_length ): string {
		$clipped = mb_substr( $text, 0, $max_length );
		$bytes   = strlen( $clipped );

		while ( $bytes > 255 ) {
			$clipped = mb_substr( $clipped, 0, -1 );
			$bytes   = strlen( $clipped );
		}

		return trim( $clipped );
	}

	/**
	 * Get the value that is not empty.
	 *
	 * @param string $value1 Value 1.
	 * @param string $value2 Value 2.
	 */
	private static function get_not_empty( string $value1, string $value2 ): string {
		return ! empty( $value1 ) ? $value1 : $value2;
	}

	/**
	 * Get order shipping address.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $address Address.
	 */
	public static function get_order_shipping_address_api_data( WC_Order $order, array $address = array() ): array {
		$number = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/address-number', 'shipping' ),
				$order->get_meta( '_shipping_number' ),
				self::get_order_additional_field( $order, 'pagbank/address-number', 'billing' ),
				$order->get_meta( '_billing_number' ),
			)
		);

		$locality = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/neighborhood', 'shipping' ),
				$order->get_meta( '_shipping_neighborhood' ),
				self::get_order_additional_field( $order, 'pagbank/neighborhood', 'billing' ),
				$order->get_meta( '_billing_neighborhood' ),
			)
		);

		$defaults = array(
			'street'      => self::clip( self::get_not_empty( $order->get_shipping_address_1(), $order->get_billing_address_1() ), 160 ),
			'number'      => self::clip( $number, 20 ),
			'locality'    => self::clip( $locality, 60 ),
			'city'        => self::clip( self::get_not_empty( $order->get_shipping_city(), $order->get_billing_city() ), 90 ),
			'region_code' => self::clip( self::get_not_empty( $order->get_shipping_state(), $order->get_billing_state() ), 2 ),
			'country'     => 'BRA',
			'postal_code' => preg_replace( '/[^0-9]/', '', self::get_not_empty( $order->get_shipping_postcode(), $order->get_billing_postcode() ) ),
		);

		if ( $order->get_shipping_address_2() ) {
			$defaults['complement'] = self::clip( self::get_not_empty( $order->get_shipping_address_2(), $order->get_billing_address_2() ), 40 );
		}

		$data = wp_parse_args( $address, $defaults );

		if ( empty( $data['locality'] ) ) {
			$data['locality'] = 'N/A';
		}

		return $data;
	}

	/**
	 * Get order billing address.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $address Address.
	 */
	public static function get_order_billing_address_api_data( WC_Order $order, array $address = array() ): array {
		$number = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/address-number', 'billing' ),
				$order->get_meta( '_billing_number' ),
			)
		);

		$locality = self::first_not_empty(
			array(
				self::get_order_additional_field( $order, 'pagbank/neighborhood', 'billing' ),
				$order->get_meta( '_billing_neighborhood' ),
			)
		);

		$defaults = array(
			'street'      => self::clip( $order->get_billing_address_1(), 160 ),
			'number'      => self::clip( $number, 20 ),
			'locality'    => self::clip( $locality, 60 ),
			'city'        => self::clip( $order->get_billing_city(), 90 ),
			'region'      => self::clip( $order->get_billing_state(), 2 ),
			'region_code' => self::clip( $order->get_billing_state(), 2 ),
			'country'     => 'BRA',
			'postal_code' => preg_replace( '/[^0-9]/', '', $order->get_billing_postcode() ),
		);

		if ( $order->get_billing_address_2() ) {
			$defaults['complement'] = self::clip( $order->get_billing_address_2(), 40 );
		}

		$data = wp_parse_args( $address, $defaults );

		if ( empty( $data['locality'] ) ) {
			$data['locality'] = 'N/A';
		}

		return $data;
	}

	/**
	 * Get pix payment api data.
	 *
	 * @param PixPaymentGateway $gateway Gateway.
	 * @param WC_Order          $order Order.
	 * @param int               $expiration_in_minutes Expiration in minutes.
	 */
	public static function get_pix_payment_api_data( PixPaymentGateway $gateway, WC_Order $order, int $expiration_in_minutes ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					'description'    => self::get_order_description( $order ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type' => 'PIX',
						'pix'  => array(
							'expiration_date' => gmdate( DATE_ATOM, time() + (int) $expiration_in_minutes * MINUTE_IN_SECONDS ),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_pix_payment_data', $data, $order, $gateway );
	}

	/**
	 * Find a charge link href by its relation type.
	 *
	 * The Pix charge response returns multiple links (e.g. QRCODE.PNG,
	 * QRCODE.BASE64, JSR_BIOMETRIC_PIX), so the link must be selected by its
	 * `rel` instead of a fixed index.
	 *
	 * @param array  $links The charge `links` array.
	 * @param string $rel   The relation type to look for (e.g. QRCODE.PNG).
	 *
	 * @return string The matching href, or an empty string when not found.
	 */
	public static function find_charge_link_href( array $links, string $rel ): string {
		foreach ( $links as $link ) {
			if ( isset( $link['rel'], $link['href'] ) && $link['rel'] === $rel ) {
				return $link['href'];
			}
		}

		return '';
	}

	/**
	 * Find a charge link href by its media type.
	 *
	 * Boleto links share the `SELF` rel and a split charge adds a `SPLIT` link, so
	 * neither the rel nor the position identifies the PDF or the PNG.
	 *
	 * @param array  $links The charge `links` array.
	 * @param string $media The media type to look for (e.g. application/pdf).
	 *
	 * @return string The matching href, or an empty string when not found.
	 */
	public static function find_charge_link_href_by_media( array $links, string $media ): string {
		foreach ( $links as $link ) {
			if ( isset( $link['media'], $link['href'] ) && strtolower( $link['media'] ) === $media ) {
				return $link['href'];
			}
		}

		return '';
	}

	/**
	 * Get Pay with PagBank payment api data.
	 *
	 * @param PayWithPagBankGateway $gateway Gateway.
	 * @param WC_Order              $order Order.
	 * @param bool                  $is_mobile Whether the request is from a mobile device.
	 * @param string|null           $redirect_url Redirect URL for deeplink (mobile only).
	 */
	public static function get_pay_with_pagbank_api_data( PayWithPagBankGateway $gateway, WC_Order $order, bool $is_mobile = false, ?string $redirect_url = null ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		$amount_value = Helpers::format_money_cents( $order->get_total() );

		if ( $is_mobile && $redirect_url ) {
			// Deeplink for mobile.
			$data['deep_links'] = array(
				array(
					'amount'       => array(
						'value' => $amount_value,
					),
					'redirect_url' => $redirect_url,
				),
			);
		} else {
			// QR Code for desktop.
			$data['qr_codes'] = array(
				array(
					'amount'       => array(
						'value' => $amount_value,
					),
					'arrangements' => array( 'PAGBANK' ),
				),
			);
		}

		return apply_filters( 'pagbank_pay_with_pagbank_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Checkout PagBank api data.
	 *
	 * @param CheckoutPaymentGateway $gateway Gateway.
	 * @param WC_Order               $order Order.
	 * @param int                    $expiration_in_minutes Expiration in minutes.
	 * @param string                 $return_url Return URL after payment.
	 */
	public static function get_checkout_api_data( CheckoutPaymentGateway $gateway, WC_Order $order, int $expiration_in_minutes, string $return_url ): array {
		$items = self::get_order_products_api_data( $order, 100 );

		$data = array(
			'reference_id'              => self::get_order_reference_id_data( $order ),
			'items'                     => $items,
			'customer'                  => self::get_order_customer_api_data( $order ),
			'expiration_date'           => gmdate( DATE_ATOM, time() + (int) $expiration_in_minutes * MINUTE_IN_SECONDS ),
			'redirect_url'              => $return_url,
			'return_url'                => $return_url,
			'notification_urls'         => array(
				WebhookHandler::get_webhook_url(),
			),
			'payment_notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		// Add shipping data if order needs shipping.
		$shipping_data = self::get_checkout_shipping_api_data( $order );
		if ( $shipping_data ) {
			$data['shipping'] = $shipping_data;
		}

		// The Checkout API has no explicit total field: PagBank computes it as
		// sum(items) + shipping.amount + additional_amount - discount_amount.
		// The items use the pre-discount subtotal (excluding tax) and shipping
		// carries only the shipping cost, so coupons, fees and taxes would
		// otherwise make the charged amount diverge from the order total.
		// Reconcile the breakdown against the authoritative order total and push
		// the remainder into additional_amount (charge more) or discount_amount
		// (charge less). This also absorbs any per-item rounding drift.
		$items_total = 0;
		foreach ( $items as $item ) {
			$items_total += $item['unit_amount'] * $item['quantity'];
		}

		$shipping_total = isset( $data['shipping']['amount'] ) ? $data['shipping']['amount'] : 0;

		$order_total = Helpers::format_money_cents( $order->get_total() );
		$difference  = $order_total - $items_total - $shipping_total;

		// PagBank refuses an empty list and a discount that covers every item, even with shipping to charge.
		if ( ! $items || $difference <= -$items_total ) {
			$data['items'] = self::get_order_total_item( $order, 100 );
			$difference    = 0;

			if ( isset( $data['shipping'] ) ) {
				$data['shipping']['type'] = 'FREE';
				unset( $data['shipping']['amount'] );
			}
		}

		if ( $difference > 0 ) {
			$data['additional_amount'] = $difference;
		} elseif ( $difference < 0 ) {
			$data['discount_amount'] = abs( $difference );
		}

		return apply_filters( 'pagbank_checkout_data', $data, $order, $gateway );
	}

	/**
	 * Whether the order has a product to ship.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_needs_shipping( WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			if ( $product && $product->needs_shipping() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get shipping data for Checkout PagBank API.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array|null Shipping data or null if no shipping needed.
	 */
	private static function get_checkout_shipping_api_data( WC_Order $order ): ?array {
		// If no shipping needed (virtual products), return null.
		if ( ! self::order_needs_shipping( $order ) ) {
			return null;
		}

		$shipping_total = (float) $order->get_shipping_total();

		// Determine shipping type based on shipping total.
		if ( $shipping_total > 0 ) {
			// Fixed shipping with value.
			return array(
				'type'               => 'FIXED',
				'amount'             => Helpers::format_money_cents( $shipping_total ),
				'address_modifiable' => false,
				'address'            => self::get_order_shipping_address_api_data( $order ),
			);
		}

		// Free shipping.
		return array(
			'type'               => 'FREE',
			'address_modifiable' => false,
			'address'            => self::get_order_shipping_address_api_data( $order ),
		);
	}

	/**
	 * Get order amount.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_amount_api_data( WC_Order $order ): array {
		return array(
			'value'    => Helpers::format_money_cents( $order->get_total() ),
			'currency' => $order->get_currency(),
		);
	}

	/**
	 * Get the due date of a boleto, counted in calendar days from its issue.
	 *
	 * PagBank reads the date in Brazil's time, whatever the timezone of the site, which
	 * WordPress leaves in UTC until the merchant changes it.
	 *
	 * @param int $days Days until due.
	 * @param int $now  Issue moment as a Unix timestamp.
	 */
	public static function get_boleto_due_date( int $days, int $now ): string {
		return ( new DateTimeImmutable( '@' . $now ) )
			->setTimezone( new DateTimeZone( 'America/Sao_Paulo' ) )
			->modify( sprintf( '%+d days', $days ) )
			->format( 'Y-m-d' );
	}

	/**
	 * Get Boleto payment api data.
	 *
	 * @param BoletoPaymentGateway $gateway Gateway.
	 * @param WC_Order             $order Order.
	 * @param int                  $expiration_in_days Expiration in days.
	 */
	public static function get_boleto_payment_api_data( BoletoPaymentGateway $gateway, WC_Order $order, int $expiration_in_days ): array {
		$holder_address           = self::get_order_billing_address_api_data( $order );
		$holder_address['street'] = self::clip( $holder_address['street'], 100 );

		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					'description'    => self::get_order_description( $order ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'   => 'BOLETO',
						'boleto' => array(
							'due_date'          => self::get_boleto_due_date( $expiration_in_days, time() ),
							'instruction_lines' => array(
								// translators: %s: blog name.
								'line_1' => self::sanitize_pagbank_item_name( sprintf( __( 'Payment to %s', 'pagbank-for-woocommerce' ), get_bloginfo( 'name' ) ), 75 ),
								'line_2' => __( 'PagBank', 'pagbank-for-woocommerce' ),
							),
							'holder'            => array(
								'name'    => self::clip( self::get_order_customer_name( $order ), 100 ),
								'tax_id'  => self::get_order_tax_id_api_data( $order ),
								'email'   => self::sanitize_pagbank_boleto_email( $order->get_billing_email() ),
								'address' => $holder_address,
							),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_boleto_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Google Pay payment api data.
	 *
	 * @param GooglePayPaymentGateway $gateway Gateway.
	 * @param WC_Order                $order Order.
	 * @param string                  $google_pay_token Google Pay payment token (JSON string from Google Pay API).
	 */
	public static function get_google_pay_payment_api_data( GooglePayPaymentGateway $gateway, WC_Order $order, string $google_pay_token ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					'description'    => self::get_order_description( $order ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'         => 'CREDIT_CARD',
						'installments' => 1,
						'capture'      => true,
						'card'         => array(
							'wallet' => array(
								'type' => 'GOOGLE_PAY',
								'key'  => $google_pay_token,
							),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_google_pay_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get Apple Pay payment api data.
	 *
	 * @param ApplePayPaymentGateway $gateway Gateway.
	 * @param WC_Order               $order Order.
	 * @param string                 $apple_pay_token Apple Pay payment token (JSON string from Apple Pay API).
	 */
	public static function get_apple_pay_payment_api_data( ApplePayPaymentGateway $gateway, WC_Order $order, string $apple_pay_token ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					'description'    => self::get_order_description( $order ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'         => 'CREDIT_CARD',
						'installments' => 1,
						'capture'      => true,
						'card'         => array(
							'wallet' => array(
								'type' => 'APPLE_PAY',
								'key'  => $apple_pay_token,
							),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_apple_pay_payment_data', $data, $order, $gateway );
	}

	/**
	 * Reference ID data.
	 *
	 * Returns `{order_id}:{signature}`. The order id lets the webhook handler
	 * load the WC order by primary key; the 32-char hex signature (128 bits of
	 * entropy) is persisted as `_pagbank_reference_signature` meta and checked
	 * with hash_equals so a forged reference_id cannot bind to someone else's
	 * order. The PagBank API remains the source of truth for status.
	 *
	 * Idempotent: subsequent calls (retries, renewals) return the same value.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_order_reference_id_data( WC_Order $order ): string {
		$signature = (string) $order->get_meta( '_pagbank_reference_signature' );

		if ( '' === $signature ) {
			$signature = bin2hex( random_bytes( 16 ) );
			$order->update_meta_data( '_pagbank_reference_signature', $signature );
			$order->save_meta_data();
		}

		return $order->get_id() . ':' . $signature;
	}

	/**
	 * Get Credit Card payment data.
	 *
	 * @param CreditCardPaymentGateway $gateway Gateway.
	 * @param WC_Order                 $order Order.
	 * @param string|null              $payment_token Payment token.
	 * @param string|null              $encrypted_card Encrypted card.
	 * @param string|null              $card_holder Card holder.
	 * @param bool                     $save_card Save card.
	 * @param string|null              $cvv CVV.
	 * @param bool                     $is_subscription Is subscription.
	 * @param int                      $installments Installments.
	 * @param array|null               $transfer_of_interest_fee Transfer of interest fee.
	 * @param string|null              $threeds_id 3DS authentication ID.
	 *
	 * @throws Exception Throws exception when card is not valid.
	 */
	public static function get_card_payment_data( // phpcs:ignore Generic.Files.LineLength
		CreditCardPaymentGateway $gateway,
		WC_Order $order,
		?string $payment_token = null,
		?string $encrypted_card = null,
		?string $card_holder = null,
		bool $save_card = false,
		?string $cvv = null,
		bool $is_subscription = false,
		int $installments = 1,
		?array $transfer_of_interest_fee = null,
		?string $threeds_id = null
	): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $order ),
			'items'             => self::get_order_items_api_data( $order ),
			'customer'          => self::get_order_customer_api_data( $order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $order ),
					'description'    => self::get_order_description( $order ),
					'amount'         => self::get_order_amount_api_data( $order ),
					'payment_method' => array(
						'type'         => $gateway->card_type,
						'installments' => $installments,
						'capture'      => true,
						'holder'       => array(
							'tax_id' => self::get_order_tax_id_api_data( $order ),
						),
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		if ( $card_holder ) {
			$data['charges'][0]['payment_method']['holder']['name'] = self::get_card_holder_name( $card_holder, $order );
		}

		if ( null !== $transfer_of_interest_fee ) {
			$data['charges'][0]['amount'] = $transfer_of_interest_fee;
		}

		$is_new_card = null === $payment_token || 'new' === $payment_token;

		if ( $is_new_card ) {
			$is_missing_new_card = null === $encrypted_card || empty( $encrypted_card );

			if ( $is_missing_new_card ) {
				throw new Exception( esc_html__( 'The encrypted card is invalid. Please contact support.', 'pagbank-for-woocommerce' ) );
			}

			$data['charges'][0]['payment_method']['card'] = array(
				'encrypted' => $encrypted_card,
			);

			if ( $save_card ) {
				$data['charges'][0]['payment_method']['card']['store'] = true;
			}
		} else {
			/**
			 * The payment token.
			 *
			 * @var PaymentToken
			 */
			$token = WC_Payment_Tokens::get( $payment_token );

			if ( null === $token || $token->get_user_id() !== get_current_user_id() ) {
				throw new Exception( esc_html__( 'The payment token was not found.', 'pagbank-for-woocommerce' ) );
			}

			$card_id                                      = $token->get_token();
			$data['charges'][0]['payment_method']['card'] = array(
				'id' => $card_id,
			);
			$data['charges'][0]['payment_method']['holder']['name'] = self::get_card_holder_name( $token->get_holder(), $order );
		}

		if ( $cvv ) {
			$data['charges'][0]['payment_method']['card']['cvv'] = $cvv;
		}

		if ( $is_subscription ) {
			$data['charges'][0]['recurring'] = array(
				'type' => 'INITIAL',
			);
		}

		if ( $threeds_id ) {
			$data['charges'][0]['payment_method']['authentication_method'] = array(
				'type' => 'THREEDS',
				'id'   => $threeds_id,
			);
		}

		return apply_filters( 'pagbank_card_payment_data', $data, $order, $gateway );
	}

	/**
	 * Get the payment data of the charge that checks a card added in My Account.
	 *
	 * It carries no notification URL: the charge belongs to no order and is refunded right away.
	 *
	 * @param WC_Order    $billing        Customer billing data, see CardCheck::get_billing_order().
	 * @param int         $user_id        Customer id.
	 * @param string      $encrypted_card Encrypted card.
	 * @param string      $card_holder    Card holder.
	 * @param string|null $threeds_id     3DS authentication ID.
	 */
	public static function get_card_check_payment_data( WC_Order $billing, int $user_id, string $encrypted_card, string $card_holder, ?string $threeds_id = null ): array {
		$reference_id   = 'card-check-' . $user_id . '-' . bin2hex( random_bytes( 8 ) );
		$amount         = Helpers::format_money_cents( CardCheck::AMOUNT );
		$description    = __( 'Card verification', 'pagbank-for-woocommerce' );
		$payment_method = array(
			'type'         => 'CREDIT_CARD',
			'installments' => 1,
			'capture'      => true,
			'card'         => array(
				'encrypted' => $encrypted_card,
				'store'     => true,
			),
			'holder'       => array(
				'name'   => self::get_card_holder_name( $card_holder, $billing ),
				'tax_id' => self::get_order_tax_id_api_data( $billing ),
			),
		);

		if ( $threeds_id ) {
			$payment_method['authentication_method'] = array(
				'type' => 'THREEDS',
				'id'   => $threeds_id,
			);
		}

		return array(
			'reference_id' => $reference_id,
			'items'        => array(
				array(
					'name'        => $description,
					'unit_amount' => $amount,
					'quantity'    => 1,
				),
			),
			'customer'     => self::get_order_customer_api_data( $billing ),
			'charges'      => array(
				array(
					'reference_id'   => $reference_id,
					'description'    => $description,
					'amount'         => array(
						'value'    => $amount,
						'currency' => 'BRL',
					),
					'payment_method' => $payment_method,
				),
			),
		);
	}

	/**
	 * Whether the billing data has what PagBank requires to charge a card.
	 *
	 * @param WC_Order $billing Billing data.
	 */
	public static function has_customer_data( WC_Order $billing ): bool {
		$customer = self::get_order_customer_api_data( $billing );

		// PagBank wants a surname from people; a company may have a one-word name.
		$has_name = 14 === strlen( $customer['tax_id'] ) ? '' !== $customer['name'] : str_contains( $customer['name'], ' ' );

		return $has_name && '' !== $customer['email'] && '' !== $customer['tax_id'];
	}

	/**
	 * Get Credit Card payment data when order has a empty value subscription.
	 *
	 * @param CreditCardPaymentGateway $gateway Gateway.
	 * @param WC_Order                 $order Order.
	 * @param string|null              $payment_token Payment token.
	 * @param string|null              $encrypted_card Encrypted card.
	 * @param string|null              $card_holder Card holder.
	 * @param bool                     $save_card Save card.
	 * @param string|null              $cvv CVV.
	 * @param bool                     $is_subscription Is subscription.
	 * @param int                      $installments Installments.
	 * @param array|null               $transfer_of_interest_fee Transfer of interest fee.
	 * @param string|null              $threeds_id 3DS authentication ID.
	 *
	 * @throws Exception Throws exception when card is not valid.
	 */
	public static function get_card_payment_data_for_empty_value_subscription(
		CreditCardPaymentGateway $gateway,
		WC_Order $order,
		?string $payment_token = null,
		?string $encrypted_card = null,
		?string $card_holder = null,
		bool $save_card = false,
		?string $cvv = null,
		bool $is_subscription = false,
		int $installments = 1,
		?array $transfer_of_interest_fee = null,
		?string $threeds_id = null
	): array {
		$data = self::get_card_payment_data(
			$gateway,
			$order,
			$payment_token,
			$encrypted_card,
			$card_holder,
			$save_card,
			$cvv,
			$is_subscription,
			$installments,
			$transfer_of_interest_fee,
			$threeds_id
		);

		$data['items'] = array(
			array(
				'name'        => __( 'Subscription', 'pagbank-for-woocommerce' ),
				'unit_amount' => Helpers::format_money_cents( 1 ),
				'quantity'    => 1,
			),
		);

		$data['charges'][0]['amount']['value'] = Helpers::format_money_cents( 1 );

		return $data;
	}

	/**
	 * Get Credit Card renewal payment data.
	 *
	 * @param CreditCardPaymentGateway $gateway Gateway.
	 * @param WC_Order                 $renewal_order Renewal order.
	 * @param PaymentToken             $payment_token Payment token.
	 * @param float                    $amount Amount.
	 */
	public static function get_card_renewal_payment_data( CreditCardPaymentGateway $gateway, WC_Order $renewal_order, PaymentToken $payment_token, float $amount ): array {
		$data = array(
			'reference_id'      => self::get_order_reference_id_data( $renewal_order ),
			'items'             => self::get_order_items_api_data( $renewal_order ),
			'customer'          => self::get_order_customer_api_data( $renewal_order ),
			'shipping'          => array(
				'address' => self::get_order_shipping_address_api_data( $renewal_order ),
			),
			'charges'           => array(
				array(
					'reference_id'   => self::get_order_reference_id_data( $renewal_order ),
					'description'    => self::get_order_description( $renewal_order ),
					'amount'         => array(
						'value'    => Helpers::format_money_cents( $amount ),
						'currency' => $renewal_order->get_currency(),
					),
					'payment_method' => array(
						'type'         => $gateway->card_type,
						'installments' => 1,
						'capture'      => true,
						'card'         => array(
							'id' => $payment_token->get_token(),
						),
						'holder'       => array(
							'name'   => self::get_card_holder_name( $payment_token->get_holder(), $renewal_order ),
							'tax_id' => self::get_order_tax_id_api_data( $renewal_order ),
						),
					),
					'recurring'      => array(
						'type' => 'SUBSEQUENT',
					),
				),
			),
			'notification_urls' => array(
				WebhookHandler::get_webhook_url(),
			),
		);

		return apply_filters( 'pagbank_card_payment_data', $data, $renewal_order, $gateway );
	}

	/**
	 * Get installments plan without interest.
	 *
	 * @param int $value Value in cents.
	 * @param int $installments Installments.
	 * @param int $minimum_installment_value Minimum installment value in cents.
	 */
	public static function get_installments_plan_no_interest( int $value, int $installments = 1, int $minimum_installment_value = 500 ): array {
		$installments_plan = array();
		$installment_value = $value / $installments;

		if ( $installment_value < $minimum_installment_value ) {
			$installments = max( 1, floor( $value / $minimum_installment_value ) );
		}

		for ( $i = 1; $i <= $installments; $i++ ) {
			$i_value             = floor( $value / $i );
			$installments_plan[] = array(
				'installments'      => $i,
				'installment_value' => $i_value,
				'interest_free'     => true,
				// translators: %1$d: number of installments, %2$s: installment value.
				'title'             => sprintf( __( '%1$dx of %2$s interest-free', 'pagbank-for-woocommerce' ), $i, Helpers::format_money( $i_value / 100 ) ),
				'amount'            => $value,
			);
		}

		return $installments_plan;
	}

	/**
	 * Process order refund.
	 *
	 * @param Api        $api    PagBank API.
	 * @param WC_Order   $order  Order.
	 * @param float|null $amount Amount to refund.
	 * @param string     $reason Reason for refund (not used by PagBank API).
	 *
	 * @return bool|WP_Error
	 */
	public static function process_order_refund( Api $api, WC_Order $order, ?float $amount = null, string $reason = '' ) {
		$amount = floatval( $amount );

		if ( $amount <= 0 ) {
			return new WP_Error( 'error', __( 'The refund amount must be greater than zero.', 'pagbank-for-woocommerce' ) );
		}

		$pagbank_charge_id = $order->get_meta( '_pagbank_charge_id' );

		$amount = self::cap_refund_amount(
			$amount,
			$order->get_meta( '_pagbank_charge_amount' ),
			$order->get_meta( ChargeRefund::REFUNDED_META )
		);

		try {
			$api = $api->for_order( $order );

			/**
			 * Cents to debit from each vendor account for the refund of a split charge.
			 *
			 * @param array|null $debits Null lets PagBank debit every receiver in proportion.
			 * @param WC_Order   $order  Order being refunded.
			 * @param int        $cents  Amount being refunded.
			 */
			$debits = apply_filters( 'pagbank_refund_debits', null, $order, Helpers::format_money_cents( $amount ) );
			$refund = ChargeRefund::refund( $api, $order, $pagbank_charge_id, $amount, $debits );

			$error = is_wp_error( $refund ) ? OrderErrorAlerts::classify( 400, OrderErrorAlerts::parse_errors( $refund->get_error_data() ) ) : null;

			// The customer must not wait for the money because PagBank did not take who to debit.
			if ( null !== $debits && is_wp_error( $refund ) && in_array( $error, array( OrderErrorAlerts::KEY_SPLIT, OrderErrorAlerts::KEY_SPLIT_FEE ), true ) ) {
				$refusal = $refund->get_error_message();
				$debits  = null;
				$refund  = ChargeRefund::refund( $api, $order, $pagbank_charge_id, $amount );

				if ( ! is_wp_error( $refund ) ) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: reason. */
							__( 'PagBank did not accept debiting the refund only from who sold the items, so it was debited from the store and every vendor in proportion to what each one received. %s', 'pagbank-for-woocommerce' ), // phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
							$refusal
						)
					);
				}
			}

			if ( is_wp_error( $refund ) ) {
				if ( 'http_request_failed' === $refund->get_error_code() ) {
					$refund = new WP_Error(
						'pagbank_charge_refund_failed',
						// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
						__( 'PagBank did not answer, so the refund may or may not have been made. Try the same amount again: the plugin does not refund it twice.', 'pagbank-for-woocommerce' )
					);
				}

				// WooCommerce only shows the reason in a browser alert.
				$order->add_order_note(
					sprintf(
						/* translators: 1: refund amount, 2: reason */
						__( 'The refund of %1$s was not made. %2$s', 'pagbank-for-woocommerce' ),
						Helpers::format_money( $amount ),
						$refund->get_error_message()
					)
				);

				return $refund;
			}

			if ( self::is_refund_successful( $refund, $amount ) ) {
				$refunded = $refund['amount']['summary']['refunded'] ?? null;

				if ( is_numeric( $refunded ) ) {
					$order->update_meta_data( ChargeRefund::REFUNDED_META, (int) $refunded );
					$order->save();
				}

				/**
				 * PagBank refunded part of an order or all of it.
				 *
				 * @param WC_Order   $order  Refunded order.
				 * @param int        $cents  Refunded amount.
				 * @param array|null $debits What PagBank was told to debit from each vendor account, if anything.
				 */
				do_action( 'pagbank_order_refund_made', $order, Helpers::format_money_cents( $amount ), $debits );

				return true;
			}

			return new WP_Error( 'error', __( 'An error occurred while trying to process the refund.', 'pagbank-for-woocommerce' ) );
		} catch ( Exception $ex ) {
			return new WP_Error( 'error', __( 'An error occurred while trying to process the refund.', 'pagbank-for-woocommerce' ) );
		}
	}

	/**
	 * Cap a refund at what is still refundable on the PagBank charge.
	 *
	 * Charges created before amounts were rounded to cents can be 1 cent below the order total, so
	 * refunding the whole order would ask PagBank for more than was charged.
	 *
	 * @param float $amount         Requested refund amount in reais.
	 * @param mixed $charged_cents  Stored `_pagbank_charge_amount`, empty when unknown.
	 * @param mixed $refunded_cents Stored `_pagbank_refunded_amount`, empty when nothing was refunded.
	 */
	public static function cap_refund_amount( float $amount, $charged_cents, $refunded_cents ): float {
		if ( ! is_numeric( $charged_cents ) ) {
			return $amount;
		}

		$remaining = (int) $charged_cents - ( is_numeric( $refunded_cents ) ? (int) $refunded_cents : 0 );

		// Nothing left to cap to: let PagBank reject the request with its own error.
		if ( $remaining <= 0 || Helpers::format_money_cents( $amount ) <= $remaining ) {
			return $amount;
		}

		return Helpers::format_money_from_cents( $remaining );
	}

	/**
	 * Whether a charge cancel response confirms the requested refund.
	 *
	 * A partial refund keeps the charge PAID, so the cumulative `summary.refunded` is checked too.
	 *
	 * @param mixed $charge Decoded charge returned by the cancel endpoint.
	 * @param float $amount Requested refund amount.
	 */
	public static function is_refund_successful( $charge, float $amount ): bool {
		if ( ! is_array( $charge ) ) {
			return false;
		}

		if ( ( $charge['status'] ?? '' ) === 'CANCELED' ) {
			return true;
		}

		$refunded = $charge['amount']['summary']['refunded'] ?? null;

		return is_numeric( $refunded ) && (int) $refunded >= Helpers::format_money_cents( $amount );
	}

	/**
	 * Build the admin-facing message for a refund declined by PagBank.
	 *
	 * @param mixed $response_body Decoded error response.
	 */
	public static function get_refund_error_message( $response_body ): string {
		$errors = OrderErrorAlerts::parse_errors( $response_body );

		if ( ! $errors ) {
			return __( 'An error occurred while trying to process the refund.', 'pagbank-for-woocommerce' );
		}

		$details     = OrderErrorAlerts::describe_errors( null, $errors );
		$explanation = ErrorExplanations::explain_refund( $errors[0] );

		if ( '' === $explanation ) {
			/* translators: %s: error description and code from PagBank */
			return sprintf( __( 'PagBank declined the refund: %s', 'pagbank-for-woocommerce' ), $details );
		}

		/* translators: 1: what went wrong and what to do, 2: PagBank error details */
		return sprintf( __( '%1$s PagBank error: %2$s', 'pagbank-for-woocommerce' ), $explanation, $details );
	}
}
