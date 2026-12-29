<?php
/**
 * Tests for InstallmentInterest.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\InstallmentInterest;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use PHPUnit\Framework\TestCase;

/**
 * Class InstallmentInterestTest.
 */
class InstallmentInterestTest extends TestCase {

	private static function order_with_interest(): \WC_Order {
		$order        = new \WC_Order( 1, 'pagbank_credit_card' );
		$order->total = 1100.0;
		$order->items = array(
			'line_item' => array( 1 => new \PagBank_Test_Order_Item( 10, array(), 1000.0 ) ),
			'fee'       => array( 2 => new \PagBank_Test_Order_Item( 0, array( InstallmentInterest::CHARGE_ID_META => 'CHAR_1' ), 100.0 ) ),
		);

		return $order;
	}

	public function test_unpaid_order_loses_the_interest_whatever_the_payment_method(): void {
		$order                 = self::order_with_interest();
		$order->payment_method = 'pagbank_pix';

		InstallmentInterest::get_instance()->handle_unpaid_status( 1, $order );

		$this->assertSame( 1000.0, $order->total );
		$this->assertSame( array( array( 'calculate_totals', false ) ), $order->calls );

		InstallmentInterest::get_instance()->handle_unpaid_status( 1, $order );

		$this->assertCount( 1, $order->calls );
	}

	public function test_paid_order_keeps_the_interest(): void {
		$order            = self::order_with_interest();
		$order->date_paid = new \DateTime();

		InstallmentInterest::get_instance()->handle_unpaid_status( 1, $order );

		$this->assertSame( 1100.0, $order->total );
	}

	/**
	 * An order of R$ 1,100 paid by CHAR_1, charged back, reopened and charged again by CHAR_2 with R$ 50 of interest.
	 *
	 * @param string $transaction_id Transaction WooCommerce kept, empty when the order was marked as paid by hand.
	 */
	private static function order_charged_again( string $transaction_id = 'CHAR_1' ): \WC_Order {
		$order                 = self::order_with_interest();
		$order->date_paid      = new \DateTime();
		$order->transaction_id = $transaction_id;

		self::charge_again( $order, 'CHAR_2', 50.0 );

		return $order;
	}

	private static function charge_again( \WC_Order $order, string $charge_id, float $interest ): void {
		$order->paid                       = false;
		$order->status                     = 'on-hold';
		$order->meta['_pagbank_charge_id'] = $charge_id;

		InstallmentInterest::add( $order, $charge_id, 'Interest', $interest );
	}

	private static function apply( \WC_Order $order, string $status, string $charge_id ): string {
		return WebhookHandler::apply_charge_status(
			$order,
			array(
				'id'     => $charge_id,
				'status' => $status,
			),
			$charge_id
		);
	}

	/**
	 * @testWith ["CHAR_1"]
	 *           [""]
	 *
	 * @param string $transaction_id Transaction of the first payment.
	 */
	public function test_declined_charge_of_an_order_paid_before_loses_only_its_interest( string $transaction_id ): void {
		$order = self::order_charged_again( $transaction_id );
		$this->assertSame( 1150.0, $order->total );

		$this->assertSame( 'failed', self::apply( $order, 'DECLINED', 'CHAR_2' ) );
		$this->assertSame( 1100.0, $order->total );
		$this->assertSame( array( 2 ), array_keys( $order->items['fee'] ) );

		// Approved after all.
		self::apply( $order, 'PAID', 'CHAR_2' );
		$this->assertSame( 1150.0, $order->total );

		self::apply( $order, 'CANCELED', 'CHAR_2' );
		$this->assertSame( 1150.0, $order->total );
	}

	public function test_interest_of_every_charge_that_paid_the_order_stays(): void {
		$order = self::order_charged_again();

		// Without its webhook, as when the checkout completes the order.
		$order->payment_complete( 'CHAR_2' );
		$order->transaction_id = 'CHAR_2';

		InstallmentInterest::remove_unpaid( $order );
		$this->assertSame( 1150.0, $order->total );

		self::charge_again( $order, 'CHAR_3', 30.0 );
		$this->assertSame( 1180.0, $order->total );

		self::apply( $order, 'DECLINED', 'CHAR_3' );
		$this->assertSame( 1150.0, $order->total );
	}

	public function test_order_charged_again_and_marked_as_paid_by_hand_keeps_the_interest_once_pagbank_confirms(): void {
		$order       = self::order_charged_again();
		$order->paid = true;

		$this->assertSame( 'already-paid', self::apply( $order, 'PAID', 'CHAR_2' ) );
		$this->assertSame( 'cancelled', self::apply( $order, 'CANCELED', 'CHAR_2' ) );
		$this->assertSame( 1150.0, $order->total );
	}

	public function test_another_charge_replaces_the_unpaid_interest_of_an_order_paid_before(): void {
		$order  = self::order_charged_again();
		$charge = array(
			'id'     => 'CHAR_3',
			'status' => 'PAID',
			'amount' => array(
				'value' => 113000,
				'fees'  => array( 'buyer' => array( 'interest' => array( 'total' => 3000 ) ) ),
			),
		);

		$this->assertSame( 'completed', WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_3' ) );
		$this->assertSame( 1130.0, $order->total );
	}

	public function test_fee_that_does_not_say_its_charge_is_left_alone(): void {
		$order                         = self::order_charged_again();
		$order->items['fee'][2]->meta = array();

		self::apply( $order, 'DECLINED', 'CHAR_2' );

		$this->assertSame( 1100.0, $order->total );
	}

	public function test_hook_fired_without_an_order_is_ignored(): void {
		InstallmentInterest::get_instance()->handle_unpaid_status();
		InstallmentInterest::get_instance()->handle_unpaid_status( 'x', false );

		$this->addToAssertionCount( 1 );
	}
}
