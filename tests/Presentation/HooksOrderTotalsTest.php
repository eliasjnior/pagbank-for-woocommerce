<?php
/**
 * Tests for the payment method row of the order totals.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\Hooks;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class HooksOrderTotalsTest.
 */
class HooksOrderTotalsTest extends TestCase {

	/**
	 * A credit card order.
	 *
	 * @param float $total Order total.
	 */
	private function card_order( float $total ): WC_Order {
		$order        = new WC_Order( 1, 'pagbank_credit_card', true, array( '_pagbank_credit_card_installments' => 3 ) );
		$order->total = $total;

		return $order;
	}

	/**
	 * WooCommerce leaves the row out when the total is zero, and its templates read the label of every row.
	 */
	public function test_adds_no_row_when_woocommerce_has_none(): void {
		$rows = array(
			'order_total' => array(
				'type'  => 'total',
				'label' => 'Total:',
				'value' => '0',
			),
		);

		$this->assertSame( $rows, Hooks::get_instance()->filter_woocommerce_get_order_item_totals( $rows, $this->card_order( 0.0 ) ) );
	}

	/**
	 * Only the value of the row WooCommerce made changes.
	 */
	public function test_shows_the_installments_in_the_payment_method_row(): void {
		$row = array(
			'type'  => 'payment_method',
			'label' => 'Payment method:',
			'value' => 'Credit card',
		);

		$rows = Hooks::get_instance()->filter_woocommerce_get_order_item_totals( array( 'payment_method' => $row ), $this->card_order( 60.0 ) );

		$row['value'] = 'Credit card (3x of ' . Helpers::format_money( 20.0 ) . ')';
		$this->assertSame( array( 'payment_method' => $row ), $rows );
	}
}
