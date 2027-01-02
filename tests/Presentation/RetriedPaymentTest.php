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
use PagBank_WooCommerce\Presentation\PaymentToken;
use PagBank_WooCommerce\Presentation\WebhookHandler;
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

	public function create_checkout( array $data, ?string $idempotency_key = null ) {
		return $this->create_order( $data );
	}
}

/**
 * Class RetriedPaymentTest.
 */
class RetriedPaymentTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_cart'] );
	}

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

		$GLOBALS['pagbank_test_orders']  = array( 7 => $stale );
		$GLOBALS['pagbank_test_mails']   = array();
		$GLOBALS['pagbank_test_actions'] = array();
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
		$this->assertSame( $is_kept ? 'CHAR_0' : 'CHAR_2', $fresh->get_meta( '_pagbank_charge_id' ) );
		// The copy read before the charge would undo what the webhook saved.
		$this->assertSame( 'CHAR_0', $stale->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( array(), $stale->calls );
		$this->assertSame( '' === $paid_by ? array( array( 'payment_complete', 'CHAR_2' ) ) : array(), $fresh->calls );
		$this->assertSame(
			'' === $paid_by && CreditCardPaymentGateway::class === $gateway_class,
			in_array( 'pagbank_order_completed', $GLOBALS['pagbank_test_actions'], true )
		);
	}

	public function second_charge_provider(): iterable {
		foreach ( array( CreditCardPaymentGateway::class, GooglePayPaymentGateway::class, ApplePayPaymentGateway::class ) as $gateway_class ) {
			$name = substr( strrchr( $gateway_class, '\\' ), 1 );

			yield "$name, not paid" => array( $gateway_class, '', 'PAID', false, 0 );
			yield "$name, paid by its own webhook" => array( $gateway_class, 'CHAR_2', 'PAID', false, 0 );
			yield "$name, left the review before the answer" => array( $gateway_class, 'CHAR_2', 'IN_ANALYSIS', false, 0 );
			yield "$name, paid twice" => array( $gateway_class, 'CHAR_1', 'PAID', true, 1 );
			yield "$name, second one under review" => array( $gateway_class, 'CHAR_1', 'IN_ANALYSIS', true, 0 );
			yield "$name, second one declined" => array( $gateway_class, 'CHAR_1', 'DECLINED', true, 0 );
		}
	}

	/**
	 * The webhook of an earlier charge gets to the order while the checkout asks for a new code or link.
	 *
	 * @dataProvider new_code_provider
	 *
	 * @param string $gateway_class Gateway.
	 * @param array  $answer        Answer of PagBank.
	 */
	public function test_a_payment_made_while_the_new_code_is_created_is_kept( string $gateway_class, array $answer ): void {
		list( $result, $stale, $fresh ) = self::ask_for_a_new_code(
			$gateway_class,
			$answer,
			static function ( WC_Order $order ) {
				self::pay( $order, 'CHAR_1' );
				$order->update_meta_data( '_pagbank_charge_id', 'CHAR_1' );
			}
		);

		$this->assertSame( self::ORDER_RECEIVED, $result );
		$this->assertSame( array(), $stale->calls );
		$this->assertSame( array( '_pagbank_reference_signature' => 'x' ), $stale->meta );
		$this->assertSame( 'processing', $fresh->status );
		$this->assertSame( 0, $fresh->saved );
		// The payment already reduced the stock.
		$this->assertSame( array(), $GLOBALS['pagbank_test_stock_reductions'] );
		$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );

		// The customer may still pay the new code, whose charge a redirect gateway never knew.
		$charge = array(
			'id'     => 'CHAR_2',
			'status' => 'PAID',
			'amount' => array( 'value' => 5000 ),
		);

		$this->assertSame( 'second-payment-reported', WebhookHandler::apply_charge( $fresh, $charge, 'CHAR_2', 'ORDE_2' ) );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
		$this->assertSame( 'CHAR_1', $fresh->get_meta( '_pagbank_charge_id' ) );
	}

	/**
	 * Without a stored charge, the webhook would take the new one, still waiting, for the payment of the order.
	 *
	 * @dataProvider new_code_provider
	 *
	 * @param string $gateway_class Gateway.
	 * @param array  $answer        Answer of PagBank.
	 */
	public function test_an_order_marked_as_paid_while_the_new_code_is_created_stays_paid( string $gateway_class, array $answer ): void {
		list( $result, $stale, $fresh ) = self::ask_for_a_new_code( $gateway_class, $answer, static fn( WC_Order $order ) => self::pay( $order, '' ) );

		$this->assertSame( self::ORDER_RECEIVED, $result );
		$this->assertSame( array(), $stale->calls );

		if ( isset( $answer['charges'] ) ) {
			$waiting = array( 'status' => 'WAITING' ) + $answer['charges'][0];

			$this->assertSame( 'previous-charge-ignored', WebhookHandler::apply_charge( $fresh, $waiting, 'CHAR_2', 'ORDE_2' ) );
		}

		$this->assertSame( 'processing', $fresh->status );
	}

	/**
	 * @dataProvider new_code_provider
	 *
	 * @param string $gateway_class Gateway.
	 * @param array  $answer        Answer of PagBank.
	 * @param string $status        Status the order gets.
	 */
	public function test_an_unpaid_order_gets_the_new_code( string $gateway_class, array $answer, string $status ): void {
		list( $result, $stale, $fresh ) = self::ask_for_a_new_code( $gateway_class, $answer, static fn() => null );

		$is_checkout = CheckoutPaymentGateway::class === $gateway_class;

		$this->assertSame( $is_checkout ? 'https://pagbank.test/pay' : self::ORDER_RECEIVED['redirect'], $result['redirect'] );
		$this->assertSame( $is_checkout ? array( 7 ) : array(), $GLOBALS['pagbank_test_stock_reductions'] );
		$this->assertSame( $is_checkout, $GLOBALS['pagbank_test_cart']->is_empty );
		$this->assertSame( array( array( 'update_status', $status ) ), $stale->calls );
		$this->assertSame( 'sandbox', $stale->get_meta( '_pagbank_environment' ) );
		$this->assertSame( '', $fresh->get_meta( WebhookHandler::PREVIOUS_CHARGES_META ) );
	}

	/**
	 * Another plugin may let the customer pay the rest of an order in a status of its own.
	 */
	public function test_an_order_that_was_already_in_a_paid_status_gets_the_new_code(): void {
		list( , $stale ) = self::ask_for_a_new_code( BoletoPaymentGateway::class, self::boleto(), static fn() => null, 'partially-paid', 'CHAR_1' );

		$this->assertSame( array( array( 'update_status', 'on-hold' ) ), $stale->calls );
	}

	public function test_a_pix_paid_at_once_after_another_payment_is_reported(): void {
		$answer                         = self::pix();
		$answer['charges'][0]['status'] = 'PAID';

		list( $result, $stale ) = self::ask_for_a_new_code( PixPaymentGateway::class, $answer, static fn( WC_Order $order ) => self::pay( $order, 'CHAR_1' ) );

		$this->assertSame( self::ORDER_RECEIVED, $result );
		$this->assertSame( array(), $stale->calls );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	private const ORDER_RECEIVED = array(
		'result'   => 'success',
		'redirect' => 'https://shop.test/order-received/7',
	);

	private static function pay( WC_Order $order, string $transaction_id ): void {
		$order->status         = 'processing';
		$order->paid           = true;
		$order->transaction_id = $transaction_id;
	}

	/**
	 * Run process_payment() on an order that another request may change before PagBank answers.
	 *
	 * @return array The result, the order the checkout had read and the order as it is now.
	 */
	private static function ask_for_a_new_code( string $gateway_class, array $answer, callable $meanwhile, string $status = 'pending', string $transaction_id = '' ): array {
		$stale                 = new WC_Order( 7, 'pagbank_pix', false, array( '_pagbank_reference_signature' => 'x' ) );
		$stale->total          = 50.0;
		$stale->status         = $status;
		$stale->transaction_id = $transaction_id;
		$fresh                 = clone $stale;

		$GLOBALS['pagbank_test_orders']           = array( 7 => $fresh );
		$GLOBALS['pagbank_test_stale_orders']     = array( 7 => $stale );
		$GLOBALS['pagbank_test_mails']            = array();
		$GLOBALS['pagbank_test_stock_reductions'] = array();
		$GLOBALS['pagbank_test_cart']             = new class() {
			public $is_empty = false;

			public function empty_cart() {
				$this->is_empty = true;
			}
		};

		$class      = new \ReflectionClass( $gateway_class );
		$gateway    = $class->newInstanceWithoutConstructor();
		$properties = array(
			'environment'        => 'sandbox',
			'expiration_minutes' => 60,
			'api'                => new FakeSlowApi( $answer, static fn() => $meanwhile( $fresh ) ),
		);

		foreach ( $properties as $name => $value ) {
			if ( $class->hasProperty( $name ) ) {
				$property = $class->getProperty( $name );
				$property->setAccessible( true );
				$property->setValue( $gateway, $value );
			}
		}

		$result = $gateway->process_payment( 7 );
		unset( $GLOBALS['pagbank_test_orders'], $GLOBALS['pagbank_test_stale_orders'] );

		return array( $result, $stale, $fresh );
	}

	private static function pix(): array {
		return array(
			'id'      => 'ORDE_2',
			'charges' => array(
				array(
					'id'      => 'CHAR_2',
					'status'  => 'WAITING',
					'amount'  => array( 'value' => 5000 ),
					'qr_code' => array( 'text' => 'code' ),
					'links'   => array(
						array(
							'rel'  => 'QRCODE.PNG',
							'href' => 'https://pagbank.test/qr.png',
						),
					),
				),
			),
		);
	}

	private static function boleto(): array {
		return array(
			'id'      => 'ORDE_2',
			'charges' => array(
				array(
					'id'             => 'CHAR_2',
					'status'         => 'WAITING',
					'amount'         => array( 'value' => 5000 ),
					'payment_method' => array(
						'boleto' => array(
							'due_date' => '2030-01-01',
							'barcode'  => '1',
						),
					),
				),
			),
		);
	}

	public function new_code_provider(): array {
		return array(
			'Pix'              => array( PixPaymentGateway::class, self::pix(), 'on-hold' ),
			'boleto'           => array( BoletoPaymentGateway::class, self::boleto(), 'on-hold' ),
			'Pay with PagBank' => array( PayWithPagBankGateway::class, array( 'id' => 'ORDE_2' ), 'on-hold' ),
			'Checkout PagBank' => array(
				CheckoutPaymentGateway::class,
				array(
					'id'    => 'CHEC_2',
					'links' => array(
						array(
							'rel'  => 'PAY',
							'href' => 'https://pagbank.test/pay',
						),
					),
				),
				'pending',
			),
		);
	}

	/**
	 * The webhook of a renewal gets to the order before the answer to the charge.
	 *
	 * @testWith ["PAID", false]
	 *           ["PAID", true]
	 *           ["IN_ANALYSIS", true]
	 *
	 * @param string $status  Status of the charge in the answer.
	 * @param bool   $is_paid Whether the webhook already completed the payment.
	 */
	public function test_a_renewal_is_completed_once( string $status, bool $is_paid ): void {
		$stale        = new WC_Order( 7, 'pagbank_credit_card', false, array( '_pagbank_payment_token_id' => 3 ) );
		$stale->total = 50.0;
		$fresh        = clone $stale;
		$charge       = array(
			'id'             => 'CHAR_1',
			'status'         => $status,
			'amount'         => array( 'value' => 5000 ),
			'payment_method' => array( 'card' => array( 'brand' => 'visa' ) ),
		);

		if ( $is_paid ) {
			$fresh->status         = 'processing';
			$fresh->paid           = true;
			$fresh->transaction_id = 'CHAR_1';
		}

		$GLOBALS['pagbank_test_tokens'] = array( 3 => $this->createStub( PaymentToken::class ) );
		$GLOBALS['pagbank_test_orders'] = array( 7 => $stale );

		$gateway                    = ( new \ReflectionClass( CreditCardPaymentGateway::class ) )->newInstanceWithoutConstructor();
		$gateway->environment       = 'sandbox';
		$gateway->card_field_prefix = 'pagbank_credit_card';
		$gateway->card_type         = 'CREDIT_CARD';
		$api                        = new \ReflectionProperty( CreditCardPaymentGateway::class, 'api' );
		$api->setAccessible( true );
		$api->setValue(
			$gateway,
			new FakeSlowApi(
				array(
					'id'      => 'ORDE_1',
					'charges' => array( $charge ),
				),
				static function () use ( $fresh ) {
					$GLOBALS['pagbank_test_orders'][7] = $fresh;
				}
			)
		);

		$gateway->scheduled_subscription_payment( '50', $stale );
		unset( $GLOBALS['pagbank_test_orders'], $GLOBALS['pagbank_test_tokens'] );

		$this->assertSame( array(), $stale->calls );
		$this->assertSame( $is_paid ? array() : array( array( 'payment_complete', 'CHAR_1' ) ), $fresh->calls );
		$this->assertSame( 'CHAR_1', $fresh->get_meta( '_pagbank_charge_id' ) );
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
