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

	/**
	 * The webhook of a charge of R$ 1,100, R$ 100 of them interest.
	 *
	 * @param array $overrides What changes in the charge.
	 */
	private static function recovered_charge( array $overrides = array() ): array {
		return array_replace_recursive(
			array(
				'id'             => 'CHAR_1',
				'status'         => 'PAID',
				'amount'         => array(
					'value' => 110000,
					'fees'  => array( 'buyer' => array( 'interest' => array( 'total' => 10000 ) ) ),
				),
				'payment_method' => array(
					'type'         => 'CREDIT_CARD',
					'installments' => 3,
				),
			),
			$overrides
		);
	}

	/**
	 * An order whose payment by CHAR_1 was charged back, reopened by the merchant for another attempt.
	 *
	 * @param string $payment_method Payment method.
	 */
	private static function order_charged_back( string $payment_method = 'pagbank_credit_card' ): \WC_Order {
		$order                             = self::order_with_interest();
		$order->payment_method             = $payment_method;
		$order->date_paid                  = new \DateTime();
		$order->transaction_id             = 'CHAR_1';
		$order->meta['_pagbank_charge_id'] = 'CHAR_1';

		self::assertSame( 'cancelled', self::apply( $order, 'CANCELED', 'CHAR_1' ) );
		self::assertSame( 1100.0, $order->total );

		return $order;
	}

	public function test_recovered_charge_without_another_attempt_keeps_its_interest(): void {
		$order = self::order_charged_back();

		$this->assertSame( 'completed', WebhookHandler::apply_charge( $order, self::recovered_charge(), 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 1100.0, $order->total );
	}

	/**
	 * @testWith [0, "DECLINED"]
	 *           [50, "DECLINED"]
	 *           [100, "DECLINED"]
	 *           [50, "IN_ANALYSIS"]
	 *
	 * @param int    $interest Interest of the later attempt, which follows its number of installments.
	 * @param string $status   Status of the later attempt.
	 */
	public function test_recovered_charge_pays_the_order_after_another_attempt( int $interest, string $status ): void {
		$order = self::order_charged_back();

		self::charge_again( $order, 'CHAR_2', (float) $interest );
		self::apply( $order, $status, 'CHAR_2' );

		// PagBank may repeat the webhook.
		foreach ( array( 'completed', 'already-paid' ) as $outcome ) {
			$this->assertSame( $outcome, WebhookHandler::apply_charge( $order, self::recovered_charge(), 'CHAR_1', 'ORDE_1' ) );
			$this->assertSame( 1100.0, $order->total );
			$this->assertSame( array( 2 ), array_keys( $order->items['fee'] ) );
			$this->assertSame( 'CHAR_1', $order->get_meta( '_pagbank_charge_id' ) );
		}
	}

	public function test_recovered_charge_without_interest_pays_the_order_after_another_attempt(): void {
		$order               = self::order_charged_back();
		$order->items['fee'] = array();
		$order->total        = 1000.0;
		$charge              = self::recovered_charge(
			array(
				'amount' => array(
					'value' => 100000,
					'fees'  => array( 'buyer' => array( 'interest' => array( 'total' => 0 ) ) ),
				),
			)
		);

		self::charge_again( $order, 'CHAR_2', 50.0 );
		self::apply( $order, 'DECLINED', 'CHAR_2' );

		$this->assertSame( 'completed', WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 1000.0, $order->total );
	}

	/**
	 * PagBank does not document that the charges of its page tell their interest.
	 *
	 * @testWith ["pagbank_checkout", 10000]
	 *           ["pagbank_checkout", 0]
	 *           ["pagbank_pay_with_pagbank", 0]
	 *
	 * @param string $payment_method Payment method.
	 * @param int    $interest       Interest PagBank tells, in cents.
	 */
	public function test_recovered_charge_pays_an_order_sent_to_the_page_of_pagbank_again( string $payment_method, int $interest ): void {
		$order = self::order_charged_back( $payment_method );
		WebhookHandler::forget_current_charge( $order, 110000 );
		$order->status = 'pending';
		$order->paid   = false;
		$charge        = self::recovered_charge( array( 'amount' => array( 'fees' => array( 'buyer' => array( 'interest' => array( 'total' => $interest ) ) ) ) ) );

		$this->assertSame( 'completed', WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 1100.0, $order->total );
	}

	public function test_recovered_charge_of_a_page_of_an_older_version_is_not_held_to_the_amount(): void {
		$order = self::order_charged_back( 'pagbank_checkout' );
		unset( $order->meta['_pagbank_charge_id'] );
		$order->status = 'pending';
		$order->paid   = false;
		$charge        = self::recovered_charge( array( 'amount' => array( 'value' => 109999 ) ) );

		$this->assertSame( 'completed', WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 1100.0, $order->total );
	}

	/**
	 * R$ 100 is also the interest, so counting it twice, or not at all, would hide the difference.
	 *
	 * @testWith ["pagbank_credit_card", 900, 10000]
	 *           ["pagbank_credit_card", 1100, 10000]
	 *           ["pagbank_checkout", 900, 10000]
	 *           ["pagbank_checkout", 1100, 10000]
	 *           ["pagbank_checkout", 900, 0]
	 *           ["pagbank_checkout", 1100, 0]
	 *
	 * @param string $payment_method Payment method.
	 * @param int    $subtotal       What the products cost after the merchant edited the order, instead of R$ 1,000.
	 * @param int    $interest       Interest PagBank tells, in cents.
	 */
	public function test_recovered_charge_does_not_pay_an_order_whose_total_changed( string $payment_method, int $subtotal, int $interest ): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order = self::order_charged_back( $payment_method );
		$order->update_meta_data( '_pagbank_page_amount_difference', 0 );
		self::charge_again( $order, 'CHAR_2', 50.0 );
		self::apply( $order, 'DECLINED', 'CHAR_2' );

		$order->items['line_item'][1] = new \PagBank_Test_Order_Item( 10, array(), (float) $subtotal );
		$order->calculate_totals( false );

		$charge = self::recovered_charge( array( 'amount' => array( 'fees' => array( 'buyer' => array( 'interest' => array( 'total' => $interest ) ) ) ) ) );

		$this->assertSame( 'amount-mismatch-reported', WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 'failed', $order->status );
		$this->assertFalse( $order->paid );
		$this->assertSame( $subtotal + 100.0, $order->total );
		$this->assertSame( 'CHAR_2', $order->get_meta( '_pagbank_charge_id' ) );
		// What the merchant sees on the order, without its interest twice.
		$this->assertStringContainsString( number_format( $subtotal + 100, 2, ',', '.' ), end( $order->notes ) );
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

	/**
	 * @dataProvider fee_name_provider
	 *
	 * @param array  $payment_method Payment method of the charge.
	 * @param string $name           Expected name.
	 */
	public function test_the_fee_says_it_is_interest( array $payment_method, string $name ): void {
		$this->assertSame( $name, InstallmentInterest::get_fee_name( array( 'payment_method' => $payment_method ) ) );
	}

	public function fee_name_provider(): iterable {
		yield 'installments' => array( array( 'installments' => 12 ), 'Installment interest (12x)' );
		yield 'unknown installments' => array( array(), 'Installment interest' );
	}
}
