<?php
/**
 * Explains PagBank API errors to the store admin.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ErrorExplanations.
 *
 * Card declines are not API errors: see DeclineReasons.
 *
 * @see https://developer.pagbank.com.br/reference/codigos-de-erro-order
 * @see https://developer.pagbank.com.br/reference/codigos-de-erro-checkout
 * @see https://dev.pagbank.uol.com.br/docs/cancelando-uma-cobran%C3%A7a Refund deadlines.
 */
class ErrorExplanations {

	/**
	 * What went wrong with an order, a checkout or an installment calculation, and what to do about it.
	 *
	 * @param int|null $http_status HTTP status, null when no response arrived.
	 * @param array    $errors      Errors parsed by OrderErrorAlerts::parse_errors().
	 *
	 * @return string Empty when the error is not known.
	 */
	public static function explain_order( ?int $http_status, array $errors ): string {
		$explanations = array();

		foreach ( $errors as $error ) {
			$explanations[] = self::explain_order_error( $error );
		}

		$explanations = array_unique( array_filter( $explanations ) );

		if ( $explanations ) {
			return implode( ' ', $explanations );
		}

		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		if ( null === $http_status && ! $errors ) {
			return __( 'PagBank did not answer. It is usually temporary, and the customer can try again. If it keeps happening, ask your hosting provider whether the server can reach api.pagseguro.com.', 'pagbank-for-woocommerce' );
		}

		if ( 429 === $http_status ) {
			return self::rate_limit();
		}

		if ( null !== $http_status && $http_status >= 500 ) {
			return __( 'PagBank had an internal error. The customer can try again in a few minutes. If only this order fails, look for a very long product name or address and shorten it.', 'pagbank-for-woocommerce' );
		}
		// phpcs:enable Generic.Files.LineLength

		return '';
	}

	/**
	 * What went wrong with a refund, and what to do about it.
	 *
	 * @param array $error Error parsed by OrderErrorAlerts::parse_errors().
	 *
	 * @return string Empty when the error is not known.
	 */
	public static function explain_refund( array $error ): string {
		$identifiers = self::identifiers( $error );
		$description = strtolower( $error['description'] ?? '' );

		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		if ( array_intersect( array( '40008', 'refund_temporarily_unavailable' ), $identifiers ) ) {
			// PagBank refunds from the available balance; amounts not yet released by the receiving plan are not there.
			if ( str_contains( $description, 'balance' ) ) {
				return implode(
					' ',
					array(
						__( 'PagBank declined the refund because the account does not have enough available balance yet.', 'pagbank-for-woocommerce' ),
						__( 'This usually happens when the sale amount has not been released yet by the account\'s receiving plan.', 'pagbank-for-woocommerce' ),
						__( 'PagBank deducts its fee from the sale and may keep it after a refund, so the sale alone does not cover the whole refund: keep some balance in the account.', 'pagbank-for-woocommerce' ),
						__( 'Try again after the release or refund it from the PagBank dashboard.', 'pagbank-for-woocommerce' ),
					)
				);
			}

			// What it answers in the first minute after the payment.
			if ( str_contains( $description, 'not found' ) ) {
				return __( 'PagBank does not refund a payment right after it is made. Wait a few minutes and try again.', 'pagbank-for-woocommerce' );
			}

			if ( str_contains( $description, 'in progress' ) || str_contains( $description, 'blocked' ) ) {
				return __( 'PagBank is still processing another refund of this payment. Wait a few minutes and try again.', 'pagbank-for-woocommerce' );
			}

			return __( 'Refunds are temporarily unavailable at PagBank. Try again later or refund it from the PagBank dashboard.', 'pagbank-for-woocommerce' );
		}

		// The documentation says "unabled_refund", the API answers "unable_refund".
		if ( array_intersect( array( '40007', 'unable_refund', 'unabled_refund' ), $identifiers ) ) {
			return implode(
				' ',
				array(
					__( 'This payment cannot be refunded: it was already refunded or cancelled, or the amount is more than what is left to refund.', 'pagbank-for-woocommerce' ),
					__( 'The deadline may also be over: 90 days for Pix, 180 days for Mastercard debit cards and 350 days for the others.', 'pagbank-for-woocommerce' ),
					__( 'Check it in the PagBank dashboard.', 'pagbank-for-woocommerce' ),
				)
			);
		}

		if ( array_intersect( array( 'resource_not_found', 'not_found' ), $identifiers ) ) {
			return __( 'PagBank did not find this payment in the connected account. It may belong to another PagBank account or environment, or be too old. Check it in the dashboard of the account that received it.', 'pagbank-for-woocommerce' );
		}

		if ( in_array( 'unauthorized', $identifiers, true ) ) {
			return OrderErrorAlerts::get_admin_message( OrderErrorAlerts::KEY_UNAUTHORIZED );
		}

		if ( array_intersect( array( '40004', 'rate_limit' ), $identifiers ) ) {
			return self::rate_limit();
		}

		if ( str_starts_with( strtolower( $error['parameter_name'] ?? '' ), 'amount' ) ) {
			return __( 'PagBank did not accept the refund amount. Check how much is left to refund in the PagBank dashboard.', 'pagbank-for-woocommerce' );
		}
		// phpcs:enable Generic.Files.LineLength

		return '';
	}

	/**
	 * Explanation of one order error.
	 *
	 * @param array $error Parsed error.
	 */
	private static function explain_order_error( array $error ): string {
		$identifiers = self::identifiers( $error );
		$known       = array(
			'40003'                      => 'unknown_parameter',
			'parameter_unknow'           => 'unknown_parameter',
			'40004'                      => 'rate_limit',
			'rate_limit'                 => 'rate_limit',
			'40005'                      => 'repeated',
			'idempotency_key_in_use'     => 'repeated',
			'idempotency_conflict'       => 'repeated',
			'40009'                      => 'wallet',
			'wallet_key_already_used'    => 'wallet',
			'fees_not_configured'        => 'fees',
			'card_brand_not_supported'   => 'brand',
			'credit_card_bin_data_not_found' => 'brand',
			'card_cannot_be_stored'      => 'card_storage',
			'card_storage_not_allowed'   => 'card_storage',
			'invalid_discount_value'     => 'amount',
			'invalid_cart_total_value'   => 'amount',
		);

		foreach ( $identifiers as $identifier ) {
			if ( isset( $known[ $identifier ] ) ) {
				return self::explain_known( $known[ $identifier ] );
			}

			if ( str_starts_with( $identifier, 'max_installments' ) ) {
				// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				return __( 'PagBank did not accept the installment settings. Review the maximum installments and the interest-free installments in the credit card settings.', 'pagbank-for-woocommerce' );
			}
		}

		return self::explain_field( $error );
	}

	/**
	 * Explanation of an error that does not depend on a field.
	 *
	 * @param string $key Key from explain_order_error().
	 */
	private static function explain_known( string $key ): string {
		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		switch ( $key ) {
			case 'rate_limit':
				return self::rate_limit();
			case 'repeated':
				return __( 'PagBank received the same payment attempt twice with different data. Check in the PagBank dashboard whether the first one was paid; if not, the customer can place the order again.', 'pagbank-for-woocommerce' );
			case 'wallet':
				return __( 'The digital wallet authorization was already used in another payment. The customer must authorize the payment again.', 'pagbank-for-woocommerce' );
			case 'fees':
				return __( 'The PagBank account has no fees configured for installments with interest. Ask your PagBank account manager to configure them, or turn off passing the interest on to the customer in the credit card settings.', 'pagbank-for-woocommerce' );
			case 'brand':
				return __( 'PagBank does not accept this card or did not recognize its brand. The customer can use another card or payment method.', 'pagbank-for-woocommerce' );
			case 'card_storage':
				return __( 'PagBank could not save this card. The customer can use another card. If it happens with every card, ask PagBank support whether the account can save cards.', 'pagbank-for-woocommerce' );
			case 'amount':
				return self::amount();
			default:
				return __( 'PagBank did not recognize part of the data sent. Update the plugin and check whether another plugin or custom code changes the payment data.', 'pagbank-for-woocommerce' );
		}
		// phpcs:enable Generic.Files.LineLength
	}

	/**
	 * Explanation of an error about a field.
	 *
	 * @param array $error Parsed error.
	 */
	private static function explain_field( array $error ): string {
		$parameter = strtolower( $error['parameter_name'] ?? '' );

		if ( '' === $parameter ) {
			return '';
		}

		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		if ( str_contains( $parameter, 'authentication_method' ) ) {
			return __( 'The payment reached PagBank without 3DS authentication, which debit cards require. The customer can try again or use another payment method. If it happens with every card, contact the plugin support.', 'pagbank-for-woocommerce' );
		}

		if ( str_contains( $parameter, 'amount' ) ) {
			return self::amount();
		}

		if ( str_contains( $parameter, 'urls' ) || str_contains( $parameter, 'redirect_url' ) ) {
			return __( 'PagBank did not accept the address of the store. It must be a public address with HTTPS: check the site address in Settings > General.', 'pagbank-for-woocommerce' );
		}

		if ( str_contains( $parameter, 'soft_descriptor' ) ) {
			return __( 'PagBank did not accept the name shown on the card statement. Review it in the payment method settings, without special characters.', 'pagbank-for-woocommerce' );
		}

		if ( str_contains( $parameter, 'installments' ) ) {
			return __( 'PagBank did not accept the number of installments. The customer can choose another one.', 'pagbank-for-woocommerce' );
		}

		if ( str_starts_with( $parameter, 'items' ) ) {
			return self::explain_item( $parameter, $error );
		}
		// phpcs:enable Generic.Files.LineLength

		$label = self::customer_field( $parameter );

		if ( null === $label ) {
			return '';
		}

		if ( self::is_missing( $error ) ) {
			/* translators: %s: customer field, e.g. e-mail */
			$problem = sprintf( __( 'The order has no %s, which PagBank requires.', 'pagbank-for-woocommerce' ), $label );
		} else {
			/* translators: %s: customer field, e.g. e-mail */
			$problem = sprintf( __( 'PagBank did not accept this information of the customer: %s.', 'pagbank-for-woocommerce' ), $label );
		}

		return implode(
			' ',
			array_filter(
				array(
					$problem,
					self::describe_limit( $error['description'] ?? '' ),
					__( 'Check it in the order addresses and ask the customer to correct it.', 'pagbank-for-woocommerce' ),
				)
			)
		);
	}

	/**
	 * Explanation of an error about a product of the order.
	 *
	 * @param string $parameter Lowercase field.
	 * @param array  $error     Parsed error.
	 */
	private static function explain_item( string $parameter, array $error ): string {
		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		if ( 'items' === $parameter ) {
			return __( 'The order has no product PagBank can charge. Check whether every product has a price.', 'pagbank-for-woocommerce' );
		}

		$position = preg_match( '/^items\[(\d+)\]/', $parameter, $matches ) ? (int) $matches[1] + 1 : 1;

		if ( str_contains( $parameter, 'quantity' ) ) {
			/* translators: %d: position of the product in the order */
			return sprintf( __( 'PagBank did not accept the quantity of product %d of the order. It must be a whole number between 1 and 99999.', 'pagbank-for-woocommerce' ), $position );
		}
		// phpcs:enable Generic.Files.LineLength

		return implode(
			' ',
			array_filter(
				array(
					str_contains( $parameter, 'name' )
						/* translators: %d: position of the product in the order */
						? sprintf( __( 'PagBank did not accept the name of product %d of the order. Shorten it and remove special characters and HTML tags.', 'pagbank-for-woocommerce' ), $position )
						/* translators: %d: position of the product in the order */
						: sprintf( __( 'PagBank did not accept product %d of the order. Check its name and price.', 'pagbank-for-woocommerce' ), $position ),
					self::describe_limit( $error['description'] ?? '' ),
				)
			)
		);
	}

	/**
	 * Name of a customer field, or null when the field is not one.
	 *
	 * @param string $parameter Lowercase field.
	 */
	private static function customer_field( string $parameter ): ?string {
		$fields = array(
			'tax_id'      => __( 'CPF or CNPJ', 'pagbank-for-woocommerce' ),
			'email'       => __( 'e-mail', 'pagbank-for-woocommerce' ),
			'phones'      => __( 'phone number', 'pagbank-for-woocommerce' ),
			'postal_code' => __( 'postcode', 'pagbank-for-woocommerce' ),
			'street'      => __( 'street', 'pagbank-for-woocommerce' ),
			'number'      => __( 'address number', 'pagbank-for-woocommerce' ),
			'complement'  => __( 'address complement', 'pagbank-for-woocommerce' ),
			'locality'    => __( 'neighborhood', 'pagbank-for-woocommerce' ),
			'city'        => __( 'city', 'pagbank-for-woocommerce' ),
			'region'      => __( 'state', 'pagbank-for-woocommerce' ),
			'address'     => __( 'address', 'pagbank-for-woocommerce' ),
			'name'        => __( 'name', 'pagbank-for-woocommerce' ),
		);

		if ( ! str_contains( $parameter, 'customer' ) && ! str_contains( $parameter, 'holder' ) && ! str_contains( $parameter, 'shipping' ) ) {
			return null;
		}

		foreach ( $fields as $field => $label ) {
			if ( str_contains( $parameter, $field ) ) {
				return $label;
			}
		}

		return null;
	}

	/**
	 * Whether the field was not sent, instead of sent with a bad value.
	 *
	 * @param array $error Parsed error.
	 */
	private static function is_missing( array $error ): bool {
		return (bool) array_intersect(
			array( '40001', 'required_parameter', 'parameter_required_missing', 'parameter_required_empty', 'field_cannot_be_empty', 'must not be null', 'must not be blank' ),
			self::identifiers( $error )
		);
	}

	/**
	 * Translate the length limit PagBank mentions, if any.
	 *
	 * @param string $description Description of the error.
	 */
	private static function describe_limit( string $description ): string {
		if ( preg_match( '/at most (\d+) characters/i', $description, $matches ) ) {
			/* translators: %d: number of characters */
			return sprintf( __( 'The limit is %d characters.', 'pagbank-for-woocommerce' ), (int) $matches[1] );
		}

		if ( preg_match( '/size must be between (\d+) and (\d+)/i', $description, $matches ) ) {
			/* translators: 1: minimum number of characters, 2: maximum number of characters */
			return sprintf( __( 'It must have between %1$d and %2$d characters.', 'pagbank-for-woocommerce' ), (int) $matches[1], (int) $matches[2] );
		}

		return '';
	}

	/**
	 * Explanation of a refused amount.
	 */
	private static function amount(): string {
		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		return __( 'PagBank did not accept the order amounts. The total may be below the minimum or above the maximum of this payment method, or the discount may be too high.', 'pagbank-for-woocommerce' );
	}

	/**
	 * Explanation of the usage limit.
	 */
	private static function rate_limit(): string {
		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		return __( 'PagBank received too many requests from this store in a short time. Wait a few minutes and try again.', 'pagbank-for-woocommerce' );
	}

	/**
	 * Lowercase identifiers of an error, which each PagBank API puts in a different key.
	 *
	 * @param array $error Parsed error.
	 *
	 * @return string[]
	 */
	private static function identifiers( array $error ): array {
		return array_map( 'strtolower', array_filter( array( $error['code'] ?? '', $error['error'] ?? '', $error['description'] ?? '' ) ) );
	}
}
