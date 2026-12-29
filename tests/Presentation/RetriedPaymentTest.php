<?php
/**
 * Tests for the charge an order keeps when the customer tries to pay it again with another method.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Gateways\ApplePayPaymentGateway;
use PagBank_WooCommerce\Gateways\BoletoPaymentGateway;
use PagBank_WooCommerce\Gateways\CheckoutPaymentGateway;
use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Gateways\GooglePayPaymentGateway;
use PagBank_WooCommerce\Gateways\PayWithPagBankGateway;
use PagBank_WooCommerce\Gateways\PixPaymentGateway;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class RetriedPaymentTest.
 */
class RetriedPaymentTest extends TestCase {

	private const EARLIER_ATTEMPT = array(
		'_pagbank_order_id'        => 'ORDE_1',
		'_pagbank_charge_id'       => 'CHAR_1',
		'_pagbank_charge_amount'   => 5000,
		'_pagbank_refunded_amount' => 2000,
	);

	private static function save( string $gateway_class, WC_Order $order, array ...$args ): void {
		$class                = new \ReflectionClass( $gateway_class );
		$gateway              = $class->newInstanceWithoutConstructor();
		$gateway->environment = 'sandbox';
		$extra                = array(
			PayWithPagBankGateway::class    => array( false ),
			CreditCardPaymentGateway::class => array( null ),
		)[ $gateway_class ] ?? array();

		if ( $gateway instanceof CreditCardPaymentGateway ) {
			$gateway->card_field_prefix = 'pagbank_credit_card';
		}

		$class->getMethod( 'save_order_meta_data' )->invoke( $gateway, $order, ...$args, ...$extra );
	}

	/**
	 * @dataProvider redirect_provider
	 */
	public function test_redirect_gateways_forget_the_charge_of_an_earlier_attempt( string $gateway_class, string $pagbank_order_id ): void {
		$order = new WC_Order( 1, '', false, self::EARLIER_ATTEMPT );

		self::save( $gateway_class, $order, array( 'id' => 'ORDE_2' ), array() );

		$this->assertSame( '', $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( '', $order->get_meta( '_pagbank_charge_amount' ) );
		$this->assertSame( '', $order->get_meta( '_pagbank_refunded_amount' ) );
		$this->assertSame( $pagbank_order_id, $order->get_meta( '_pagbank_order_id' ) );
	}

	public function redirect_provider(): array {
		return array(
			'Pay with PagBank' => array( PayWithPagBankGateway::class, 'ORDE_2' ),
			'Checkout PagBank' => array( CheckoutPaymentGateway::class, '' ),
		);
	}

	/**
	 * @dataProvider wallet_provider
	 */
	public function test_wallets_keep_only_charges_that_were_not_declined( string $gateway_class, string $status, string $charge_id ): void {
		$order  = new WC_Order();
		$charge = array(
			'id'     => 'CHAR_2',
			'status' => $status,
			'amount' => array( 'value' => 5000 ),
		);

		self::save(
			$gateway_class,
			$order,
			array(
				'id'      => 'ORDE_2',
				'charges' => array( $charge ),
			),
			array()
		);

		$this->assertSame( $charge_id, $order->get_meta( '_pagbank_charge_id' ) );
		// The webhook of the declined charge is still verified in the right environment.
		$this->assertSame( 'sandbox', $order->get_meta( '_pagbank_environment' ) );
	}

	public function wallet_provider(): array {
		return array(
			'Google Pay declined'     => array( GooglePayPaymentGateway::class, 'DECLINED', '' ),
			'Google Pay under review' => array( GooglePayPaymentGateway::class, 'IN_ANALYSIS', 'CHAR_2' ),
			'Apple Pay declined'      => array( ApplePayPaymentGateway::class, 'DECLINED', '' ),
			'Apple Pay paid'          => array( ApplePayPaymentGateway::class, 'PAID', 'CHAR_2' ),
		);
	}

	/**
	 * @dataProvider charging_gateway_provider
	 */
	public function test_the_refunded_amount_follows_the_charge( string $gateway_class ): void {
		$response = static fn( string $charge_id ): array => array(
			'id'      => 'ORDE_2',
			'charges' => array(
				array(
					'id'             => $charge_id,
					'status'         => 'PAID',
					'amount'         => array( 'value' => 5000 ),
					'payment_method' => array(
						'card'   => array( 'brand' => 'visa' ),
						'boleto' => array(
							'due_date' => '2030-01-01',
							'barcode'  => '1',
						),
					),
				),
			),
		);
		$order    = new WC_Order( 1, '', false, self::EARLIER_ATTEMPT );

		self::save( $gateway_class, $order, $response( 'CHAR_1' ), array() );
		$this->assertSame( 2000, $order->get_meta( '_pagbank_refunded_amount' ) );

		self::save( $gateway_class, $order, $response( 'CHAR_2' ), array() );
		$this->assertSame( 'CHAR_2', $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( '', $order->get_meta( '_pagbank_refunded_amount' ) );
	}

	public function charging_gateway_provider(): array {
		return array(
			'credit card' => array( CreditCardPaymentGateway::class ),
			'Pix'         => array( PixPaymentGateway::class ),
			'boleto'      => array( BoletoPaymentGateway::class ),
			'Google Pay'  => array( GooglePayPaymentGateway::class ),
			'Apple Pay'   => array( ApplePayPaymentGateway::class ),
		);
	}

	public function test_a_card_records_its_environment_before_the_charge(): void {
		$class                = new \ReflectionClass( CreditCardPaymentGateway::class );
		$gateway              = $class->newInstanceWithoutConstructor();
		$gateway->environment = 'sandbox';
		$order                = new WC_Order();

		$class->getMethod( 'prepare_threeds_meta' )->invoke( $gateway, $order, false );

		$this->assertSame( 'sandbox', $order->get_meta( '_pagbank_environment' ) );
		$this->assertSame( 1, $order->saved );
	}
}
