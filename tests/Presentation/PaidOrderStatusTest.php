<?php
/**
 * Tests of the status that the paid orders get.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\PaidOrderStatus;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class PaidOrderStatusTest.
 */
class PaidOrderStatusTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_options']        = array();
		$GLOBALS['pagbank_test_order_statuses'] = array(
			'wc-pending'        => 'Pending payment',
			'wc-processing'     => 'Processing',
			'wc-on-hold'        => 'On hold',
			'wc-completed'      => 'Completed',
			'wc-cancelled'      => 'Cancelled',
			'wc-refunded'       => 'Refunded',
			'wc-failed'         => 'Failed',
			'wc-checkout-draft' => 'Draft',
			'wc-picking'        => 'Picking',
		);
	}

	protected function tearDown(): void {
		$GLOBALS['pagbank_test_options'] = array();
		unset( $GLOBALS['pagbank_test_order_statuses'] );
	}

	private static function choose( string $status ): void {
		$GLOBALS['pagbank_test_options'][ PaidOrderStatus::OPTION ] = $status;
	}

	private static function order( string $gateway = 'pagbank_pix', string $status = 'on-hold' ): WC_Order {
		$order         = new WC_Order( 1, $gateway );
		$order->status = $status;

		return $order;
	}

	public function test_offers_only_the_statuses_of_a_paid_order(): void {
		$this->assertSame(
			array(
				'processing' => 'Processing',
				'completed'  => 'Completed',
				'picking'    => 'Picking',
			),
			PaidOrderStatus::get_choices()
		);
	}

	public function test_keeps_the_woocommerce_status_by_default(): void {
		$this->assertSame( 'processing', PaidOrderStatus::get_instance()->filter_status( 'processing', 1, self::order() ) );
		$this->assertSame( array( 'processing', 'completed' ), PaidOrderStatus::get_instance()->add_paid_status( array( 'processing', 'completed' ) ) );
	}

	/**
	 * @return array<string, array{string, string, mixed, string}>
	 */
	public static function statuses(): array {
		return array(
			'chosen status'                     => array( 'completed', 'processing', self::order(), 'completed' ),
			'status of another plugin'          => array( 'picking', 'processing', self::order(), 'picking' ),
			'order that already has it'         => array( 'picking', 'processing', self::order( 'pagbank_pix', 'picking' ), 'picking' ),
			'nothing to fulfil'                 => array( 'picking', 'completed', self::order(), 'completed' ),
			'moved to processing by hand'       => array( 'completed', 'processing', self::order( 'pagbank_pix', 'processing' ), 'processing' ),
			'another payment method'            => array( 'completed', 'processing', self::order( 'cod' ), 'processing' ),
			'hook called without the order'     => array( 'completed', 'processing', null, 'processing' ),
			'status whose plugin was removed'   => array( 'gone', 'processing', self::order(), 'processing' ),
			'status of an order that is unpaid' => array( 'on-hold', 'processing', self::order(), 'processing' ),
		);
	}

	/**
	 * @dataProvider statuses
	 */
	public function test_status_of_a_paid_order( string $chosen, string $status, $order, string $expected ): void {
		self::choose( $chosen );

		$this->assertSame( $expected, PaidOrderStatus::get_instance()->filter_status( $status, 1, $order ) );
	}

	public function test_the_chosen_status_counts_as_paid(): void {
		self::choose( 'picking' );

		$this->assertSame( array( 'processing', 'completed', 'picking' ), PaidOrderStatus::get_instance()->add_paid_status( array( 'processing', 'completed' ) ) );
		$this->assertSame( array( 'completed', 'picking', 'wc-picking' ), PaidOrderStatus::get_instance()->add_subscriptions_paid_status( array( 'completed' ) ) );
	}
}
