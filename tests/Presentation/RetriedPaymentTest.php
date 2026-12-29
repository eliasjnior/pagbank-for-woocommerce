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
use PagBank_WooCommerce\Presentation\Api;
use PHPUnit\Framework\TestCase;
use WC_Order;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.

/**
 * Api where something happens to the order while PagBank creates the charge.
 */
class FakeSlowApi extends Api {

	private $answer;
	private $meanwhile;

	public function __construct( array $answer, callable $meanwhile ) {
		$this->answer    = $answer;
		$this->meanwhile = $meanwhile;
	}

	public function create_order( array $data, ?string $idempotency_key = null ) {
		( $this->meanwhile )();

		return $this->answer;
	}
}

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

	/**
	 * The webhook of a first charge, whose answer was lost, gets to the order while the checkout creates another one.
	 *
	 * @dataProvider second_charge_provider
	 *
	 * @param string $gateway_class Gateway.
	 * @param string $paid_by       Charge that paid the order meanwhile, empty for none.
	 * @param string $status        Status of the charge of the checkout.
	 * @param bool   $is_kept       Whether the order keeps the payment it had.
	 * @param int    $reports       E-mails to the merchant.
	 */
	public function test_a_payment_made_while_the_checkout_charges_is_kept( string $gateway_class, string $paid_by, string $status, bool $is_kept, int $reports ): void {
		$stale        = new WC_Order( 7, '', false, array( '_pagbank_charge_id' => 'CHAR_0' ) );
		$stale->total = 50.0;
		$fresh        = clone $stale;

		$GLOBALS['pagbank_test_orders'] = array( 7 => $stale );
		$GLOBALS['pagbank_test_mails']  = array();
		$_POST                          = array(
			'pagbank_google_pay-token'           => '{"a":1}',
			'pagbank_apple_pay-token'            => '{"a":1}',
			'pagbank_credit_card-encrypted-card' => 'encrypted',
			'pagbank_credit_card-card-holder'    => 'Maria Silva',
		);

		$charge = array(
			'id'             => 'CHAR_2',
			'status'         => $status,
			'amount'         => array( 'value' => 5000 ),
			'payment_method' => array(
				'installments' => 1,
				'card'         => array( 'brand' => 'visa' ),
			),
		);
		$api    = new FakeSlowApi(
			array(
				'id'      => 'ORDE_2',
				'charges' => array( $charge ),
			),
			static function () use ( $fresh, $paid_by ) {
				if ( '' !== $paid_by ) {
					$fresh->status         = 'processing';
					$fresh->paid           = true;
					$fresh->transaction_id = $paid_by;
				}

				$GLOBALS['pagbank_test_orders'][7] = $fresh;
			}
		);

		$class      = new \ReflectionClass( $gateway_class );
		$gateway    = $class->newInstanceWithoutConstructor();
		$properties = array(
			'environment'                   => 'sandbox',
			'api'                           => $api,
			'installments_enabled'          => false,
			'transfer_of_interest_enabled'  => false,
			'threeds_enabled'               => false,
			'threeds_allow_unauthenticated' => false,
			'card_field_prefix'             => 'pagbank_credit_card',
			'card_type'                     => 'CREDIT_CARD',
		);

		foreach ( $properties as $name => $value ) {
			if ( $class->hasProperty( $name ) ) {
				$property = $class->getProperty( $name );
				$property->setAccessible( true );
				$property->setValue( $gateway, $value );
			}
		}

		$result = $gateway->process_payment( 7 );
		$_POST  = array();
		unset( $GLOBALS['pagbank_test_orders'] );

		$this->assertSame( 'success', $result['result'], $result['message'] ?? '' );
		$this->assertCount( $reports, $GLOBALS['pagbank_test_mails'] );
		$this->assertSame( $is_kept ? 'CHAR_0' : 'CHAR_2', $stale->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( ! $is_kept, in_array( array( 'payment_complete', 'CHAR_2' ), $stale->calls, true ) );
	}

	public function second_charge_provider(): iterable {
		foreach ( array( CreditCardPaymentGateway::class, GooglePayPaymentGateway::class, ApplePayPaymentGateway::class ) as $gateway_class ) {
			$name = substr( strrchr( $gateway_class, '\\' ), 1 );

			yield "$name, not paid" => array( $gateway_class, '', 'PAID', false, 0 );
			yield "$name, paid by its own webhook" => array( $gateway_class, 'CHAR_2', 'PAID', false, 0 );
			yield "$name, paid twice" => array( $gateway_class, 'CHAR_1', 'PAID', true, 1 );
			yield "$name, second one under review" => array( $gateway_class, 'CHAR_1', 'IN_ANALYSIS', true, 0 );
			yield "$name, second one declined" => array( $gateway_class, 'CHAR_1', 'DECLINED', true, 0 );
		}
	}

	/**
	 * @testWith [4000, -1000]
	 *           [5000, 0]
	 *
	 * @param int $requested  Amount of the request, which a filter may change.
	 * @param int $difference Expected difference from the order.
	 */
	public function test_redirect_gateways_record_the_amount_they_ask_for( int $requested, int $difference ): void {
		$checkout = array(
			'items'             => array(
				array(
					'unit_amount' => 2000,
					'quantity'    => 2,
				),
			),
			'shipping'          => array( 'amount' => 1500 ),
			'additional_amount' => 0,
			'discount_amount'   => 5500 - $requested,
		);
		$payment  = array( array( 'amount' => array( 'value' => $requested ) ) );

		foreach (
			array(
				array( CheckoutPaymentGateway::class, $checkout ),
				array( PayWithPagBankGateway::class, array( 'qr_codes' => $payment ) ),
				array( PayWithPagBankGateway::class, array( 'deep_links' => $payment ) ),
			) as list( $gateway_class, $request )
		) {
			$order        = new WC_Order();
			$order->total = 50.0;

			self::save( $gateway_class, $order, array( 'id' => 'ORDE_2' ), $request );
			$this->assertSame( $difference, $order->get_meta( '_pagbank_page_amount_difference' ) );
		}
	}
}
