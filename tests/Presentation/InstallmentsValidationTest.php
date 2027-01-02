<?php
/**
 * Tests for the installments the credit card gateway accepts.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WC_Order;

/**
 * Class InstallmentsValidationTest.
 */
class InstallmentsValidationTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_notices'] = array();
	}

	protected function tearDown(): void {
		$_POST = array();

		unset( $GLOBALS['pagbank_test_cart'], $GLOBALS['pagbank_test_orders'], $GLOBALS['pagbank_test_query_vars'] );
	}

	/**
	 * Validate a new card with these installments.
	 *
	 * @param int  $installments      Installments posted.
	 * @param bool $transfer_interest Whether the customer pays the interest.
	 */
	private function validate( int $installments, bool $transfer_interest = false ): bool {
		$_POST = array(
			'pagbank_credit_card-card-holder'    => 'Cliente Teste',
			'pagbank_credit_card-encrypted-card' => 'encrypted',
			'pagbank_credit_card-card-bin'       => '453962',
			'pagbank_credit_card-installments'   => (string) $installments,
		);

		$gateway = ( new ReflectionClass( CreditCardPaymentGateway::class ) )->newInstanceWithoutConstructor();

		foreach ( array(
			'id'                            => 'pagbank_credit_card',
			'card_field_prefix'             => 'pagbank_credit_card',
			'installments_enabled'          => true,
			'maximum_installments'          => 12,
			'transfer_of_interest_enabled'  => $transfer_interest,
			'threeds_enabled'               => false,
			'threeds_allow_unauthenticated' => false,
		) as $name => $value ) {
			// The gateway declares some of them as protected.
			( function () use ( $name, $value ) {
				$this->$name = $value;
			} )->call( $gateway );
		}

		return $gateway->validate_fields();
	}

	/**
	 * Fill the cart.
	 *
	 * @param float $total Total.
	 */
	private function set_cart_total( float $total ): void {
		$GLOBALS['pagbank_test_cart'] = new class( $total ) {

			private $total;

			public function __construct( $total ) {
				$this->total = $total;
			}

			public function get_totals() {
				return array( 'total' => $this->total );
			}
		};
	}

	/**
	 * Without interest, only the plans of at least R$ 5 per installment that the checkouts show are accepted.
	 *
	 * @dataProvider plans_provider
	 *
	 * @param float $total        Total to pay.
	 * @param int   $installments Installments posted.
	 * @param bool  $expected     Whether they are accepted.
	 */
	public function test_accepts_only_the_plans_shown( float $total, int $installments, bool $expected ): void {
		$this->set_cart_total( $total );
		$this->assertSame( $expected, $this->validate( $installments ) );

		$order        = new WC_Order( 7 );
		$order->total = $total;

		// The cart no longer counts on the payment page of an order.
		$this->set_cart_total( $expected ? 5 : 1200 );
		$GLOBALS['pagbank_test_orders']     = array( 7 => $order );
		$GLOBALS['pagbank_test_query_vars'] = array( 'order-pay' => 7 );

		$this->assertSame( $expected, $this->validate( $installments ) );
		$this->assertSame(
			$expected ? array() : array_fill( 0, 2, 'The number of installments is invalid.' ),
			array_column( $GLOBALS['pagbank_test_notices'], 'message' )
		);
	}

	/**
	 * Cases for test_accepts_only_the_plans_shown.
	 */
	public function plans_provider(): array {
		return array(
			'last plan'                 => array( 45, 9, true ),
			'installment below minimum' => array( 45, 10, false ),
			'one cent short'            => array( 49.99, 10, false ),
			'store maximum'             => array( 1200, 12, true ),
			'above the store maximum'   => array( 1200, 13, false ),
			'total below the minimum'   => array( 3, 1, true ),
			'split below the minimum'   => array( 3, 2, false ),
		);
	}

	/**
	 * PagBank, not this rule, says which plans with interest exist.
	 */
	public function test_leaves_the_plans_with_interest_to_pagbank(): void {
		$this->set_cart_total( 45 );

		$this->assertTrue( $this->validate( 12, true ) );
	}

	/**
	 * An order of zero shows no plans, and process_payment() decides what to charge.
	 */
	public function test_ignores_installments_of_an_empty_total(): void {
		$this->set_cart_total( 0 );

		$this->assertTrue( $this->validate( 12 ) );
	}
}
