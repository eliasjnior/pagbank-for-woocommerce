<?php
/**
 * PagBank's test cards, offered on the card form while the gateway is in sandbox.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chooses the test cards that work with the settings of a gateway, by what they test.
 *
 * Numbers from https://developer.pagbank.com.br/reference/cartoes-de-teste and
 * https://developer.pagbank.com.br/reference/criar-pagar-pedido-com-3ds-validacao-pagbank.
 */
class SandboxCards {

	private const HOLDER = 'Jose da Silva';
	private const EXPIRY = '12/30';

	private const APPROVED = array(
		'visa'       => '4539620659922097',
		'mastercard' => '5240082975622454',
		'elo'        => '4514161122113757',
		'amex'       => '345817690311361',
		'hipercard'  => '6062828598919021',
	);

	private const DECLINED = array(
		'visa'       => '4929291898380766',
		'mastercard' => '5530062640663264',
		'elo'        => '4389350446134811',
		'amex'       => '372938001199778',
		'hipercard'  => '6062822916014409',
	);

	private const FRICTIONLESS = array(
		'visa'       => '4000000000002701',
		'mastercard' => '5200000000001005',
		'elo'        => '6505050000001000',
	);

	private const CHALLENGE = array(
		'visa'       => '4000000000002503',
		'mastercard' => '5200000000001096',
		'elo'        => '6505050000001091',
	);

	private const NOT_AUTHENTICATED = array(
		'visa'       => '4000000000002370',
		'mastercard' => '5200000000001104',
		'elo'        => '6505050000001109',
	);

	// The docs say these end as NOT_AUTHENTICATED, but the sandbox answers AUTH_NOT_SUPPORTED.
	private const NOT_SUPPORTED = array(
		'visa'       => '4000000000002925',
		'mastercard' => '5200000000001013',
		'elo'        => '6505050000001018',
	);

	/**
	 * Total, in cents, that makes the sandbox decline each of the FRICTIONLESS cards.
	 */
	private const DECLINED_TOTALS = array(
		'visa'       => 4001,
		'mastercard' => 5201,
		'elo'        => 4001,
	);

	/**
	 * What the card form needs to offer the test cards, or null outside the sandbox.
	 *
	 * @param string $environment           Environment of the gateway.
	 * @param string $card_type             CREDIT_CARD or DEBIT_CARD.
	 * @param bool   $threeds_enabled       Whether the gateway uses 3DS.
	 * @param bool   $allow_unauthenticated Whether the store accepts payments without 3DS authentication.
	 *
	 * @return array{labels:array<string,string>,scenarios:array<int,array<string,mixed>>}|null
	 */
	public static function get( string $environment, string $card_type, bool $threeds_enabled, bool $allow_unauthenticated ): ?array {
		if ( 'sandbox' !== $environment ) {
			return null;
		}

		return array(
			'labels'    => array(
				'button' => __( 'Test cards', 'pagbank-for-woocommerce' ),
				'title'  => __( 'What do you want to test?', 'pagbank-for-woocommerce' ),
				'intro'  => __( 'Choose a card to fill in the form. This is the sandbox: nothing is really charged.', 'pagbank-for-woocommerce' ),
				'close'  => __( 'Close', 'pagbank-for-woocommerce' ),
			),
			'scenarios' => $threeds_enabled
				? self::threeds_scenarios( 'DEBIT_CARD' === $card_type, $allow_unauthenticated )
				: array(
					self::scenario(
						true,
						__( 'Payment approved', 'pagbank-for-woocommerce' ),
						__( 'The order is paid right away.', 'pagbank-for-woocommerce' ),
						self::APPROVED
					),
					self::declined_scenario(),
				),
		);
	}

	/**
	 * Scenarios of a gateway that uses 3DS. The ordinary test cards cannot be authenticated.
	 *
	 * @param bool $is_debit              Whether the gateway charges debit cards.
	 * @param bool $allow_unauthenticated Whether the store accepts payments without 3DS authentication.
	 */
	private static function threeds_scenarios( bool $is_debit, bool $allow_unauthenticated ): array {
		if ( $allow_unauthenticated ) {
			$not_authenticated = __( '3DS does not authenticate the card, and the store accepts the payment anyway.', 'pagbank-for-woocommerce' );
			$not_supported     = __( 'The card cannot go through 3DS, and the store accepts the payment anyway.', 'pagbank-for-woocommerce' );
		} else {
			$not_authenticated = $is_debit
				? __( '3DS does not authenticate the card, and the bank declines the debit.', 'pagbank-for-woocommerce' )
				: __( '3DS does not authenticate the card, and the store cancels the payment.', 'pagbank-for-woocommerce' );
			$not_supported     = __( 'The card cannot go through 3DS, and is refused before the charge.', 'pagbank-for-woocommerce' );
		}

		return array(
			self::scenario(
				true,
				__( 'Approved without confirmation', 'pagbank-for-woocommerce' ),
				__( '3DS authenticates the card on its own.', 'pagbank-for-woocommerce' ),
				self::FRICTIONLESS
			),
			self::scenario(
				true,
				__( 'Approved with confirmation', 'pagbank-for-woocommerce' ),
				__( 'The browser asks: OK authenticates the card and Cancel refuses it.', 'pagbank-for-woocommerce' ),
				self::CHALLENGE
			),
			self::scenario(
				$allow_unauthenticated,
				__( 'Not authenticated', 'pagbank-for-woocommerce' ),
				$not_authenticated,
				self::NOT_AUTHENTICATED
			),
			self::scenario(
				$allow_unauthenticated,
				__( 'Card without 3DS', 'pagbank-for-woocommerce' ),
				$not_supported,
				self::NOT_SUPPORTED
			),
			$allow_unauthenticated
				? self::declined_scenario()
				: self::scenario(
					false,
					__( 'Declined by the bank', 'pagbank-for-woocommerce' ),
					__( 'Only when the order total is exactly the one next to the card.', 'pagbank-for-woocommerce' ),
					self::FRICTIONLESS,
					self::DECLINED_TOTALS
				),
		);
	}

	/**
	 * Cards the bank declines for any total. They cannot be authenticated by 3DS.
	 */
	private static function declined_scenario(): array {
		return self::scenario(
			false,
			__( 'Declined by the bank', 'pagbank-for-woocommerce' ),
			__( 'The customer sees why and can try another card.', 'pagbank-for-woocommerce' ),
			self::DECLINED
		);
	}

	/**
	 * One behaviour and the cards that cause it.
	 *
	 * @param bool                 $is_paid     Whether the order ends up paid.
	 * @param string               $title       What happens.
	 * @param string               $description How it happens.
	 * @param array<string,string> $numbers     Card number by brand.
	 * @param array<string,int>    $totals      Order total the card needs, in cents, by brand.
	 */
	private static function scenario( bool $is_paid, string $title, string $description, array $numbers, array $totals = array() ): array {
		$cards = array();

		foreach ( $numbers as $brand => $number ) {
			$cards[] = array(
				'brand'  => $brand,
				'number' => $number,
				'holder' => self::HOLDER,
				'expiry' => self::EXPIRY,
				'cvc'    => 'amex' === $brand ? '1234' : '123',
				'note'   => isset( $totals[ $brand ] )
					? Helpers::format_money( $totals[ $brand ] / 100 )
					: substr( $number, -4 ),
			);
		}

		return array(
			'is_paid'     => $is_paid,
			'title'       => $title,
			'description' => $description,
			'cards'       => $cards,
		);
	}
}
