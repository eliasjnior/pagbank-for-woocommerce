<?php
/**
 * Tests for InstallmentInterest.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\InstallmentInterest;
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

	public function test_hook_fired_without_an_order_is_ignored(): void {
		InstallmentInterest::get_instance()->handle_unpaid_status();
		InstallmentInterest::get_instance()->handle_unpaid_status( 'x', false );

		$this->addToAssertionCount( 1 );
	}
}
