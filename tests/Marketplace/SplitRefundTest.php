<?php
/**
 * Tests for SplitRefund: who PagBank debits for a refund.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_Test_Dokan_Refund;
use PagBank_Test_Order_Item;
use PagBank_Test_Wcfm;
use PagBank_WooCommerce\Marketplace\DokanIntegration;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PagBank_WooCommerce\Marketplace\SplitPayment;
use PagBank_WooCommerce\Marketplace\SplitRefund;
use PagBank_WooCommerce\Marketplace\WcfmIntegration;
use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;

require_once dirname( __DIR__ ) . '/stubs/dokan.php';
require_once dirname( __DIR__ ) . '/stubs/wcfm.php';

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test doubles.

/**
 * WCFM integration that registers no hooks.
 */
class SplitRefundWcfm extends WcfmIntegration {

	public function __construct() {}

	protected function wcfm(): ?object {
		return new PagBank_Test_Wcfm();
	}
}

/**
 * Dokan integration that registers no hooks.
 */
class SplitRefundDokan extends DokanIntegration {

	public function __construct() {}
}

/**
 * Class SplitRefundTest.
 */
class SplitRefundTest extends TestCase {

	private const NOTHING = array(
		'refunded' => 0,
		'vendors'  => array(),
	);

	private const VENDOR_A = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';
	private const VENDOR_B = 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';

	protected function setUp(): void {
		$GLOBALS['pagbank_test_orders']               = array();
		$GLOBALS['pagbank_test_filters']              = array();
		$GLOBALS['pagbank_test_actions']              = array();
		$GLOBALS['pagbank_test_action_args']          = array();
		$GLOBALS['pagbank_test_http_requests']        = array();
		$GLOBALS['pagbank_test_wcfm_vendors']         = array( 7, 9 );
		$GLOBALS['pagbank_test_wcfm_product_vendors'] = array(
			100 => 7,
			200 => 9,
		);
		$GLOBALS['pagbank_test_dokan']                = array( 'sellers' => array( 7, 9 ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_http_requests'], $GLOBALS['pagbank_test_http_responses'] );
		$GLOBALS['pagbank_test_filters'] = array();
	}

	private static function part( int $part, int $whole, bool $is_last = false ): array {
		return compact( 'part', 'whole', 'is_last' );
	}

	/**
	 * Charge of 240.00 with 108.00 for each vendor.
	 *
	 * @dataProvider share_provider
	 */
	public function test_shares_a_refund( ?array $expected, int $cents, int $before, array $tracked, ?array $parts, int $charge = 24000 ): void {
		$payouts = array(
			7 => 10800,
			9 => 10800,
		);

		$this->assertSame( $expected, SplitRefund::share( $payouts, $charge, $cents, $before, $tracked, $parts ) );
	}

	public function share_provider(): array {
		$tracked = array(
			'refunded' => 6000,
			'vendors'  => array( 7 => 5400 ),
		);

		return array(
			'half of what one vendor sold'      => array( array( 7 => 5400 ), 6000, 0, self::NOTHING, array( 7 => self::part( 6000, 12000 ) ) ),
			'all that one vendor sold'          => array( array( 7 => 10800 ), 12000, 0, self::NOTHING, array( 7 => self::part( 12000, 12000, true ) ) ),
			'only the store'                    => array( array(), 1694, 0, self::NOTHING, array(), 25694 ),
			'the whole charge'                  => array( null, 24000, 0, self::NOTHING, array( 7 => self::part( 12000, 12000, true ) ) ),
			'the same part of each vendor'      => array( null, 12000, 0, self::NOTHING, array( 7 => self::part( 6000, 12000 ), 9 => self::part( 6000, 12000 ) ) ),
			'typed only as a total'             => array( null, 6000, 0, self::NOTHING, null ),
			'the rest after a refund that told' => array( array( 7 => 5400, 9 => 10800 ), 18000, 6000, $tracked, null ),
			'a total after a refund that told'  => array( null, 6000, 6000, $tracked, null ),
			'after a proportional refund'       => array( array( 7 => 9720 ), 12000, 2400, self::NOTHING, array( 7 => self::part( 12000, 12000, true ) ) ),
			'a vendor paid above the price'     => array( array( 7 => 6000 ), 6000, 0, self::NOTHING, array( 7 => self::part( 9000, 9000, true ) ) ),
			'an unknown charge'                 => array( null, 6000, 0, self::NOTHING, array(), 0 ),
		);
	}

	public function test_the_store_pays_what_the_vendors_do_not(): void {
		$split = static fn( array $debits ) => array_map(
			static fn( array $receiver ): array => array( $receiver['account']['id'], $receiver['amount']['value'] ),
			SplitPayment::build_refund( 'ACCO_STORE', 6000, $debits )['receivers']
		);

		$this->assertSame( array( array( 'ACCO_STORE', 600 ), array( self::VENDOR_A, 5400 ) ), $split( array( self::VENDOR_A => 5400 ) ) );
		$this->assertSame( array( array( self::VENDOR_A, 6000 ) ), $split( array( self::VENDOR_A => 6000 ) ) );
		$this->assertSame( array( array( 'ACCO_STORE', 6000 ) ), $split( array() ) );
		$this->assertSame( array( array( 'ACCO_STORE', 6000 ) ), $split( array( 'ACCO_STORE' => 1000 ) ) );
	}

	/**
	 * WCFM order of 240.00 with one product of each vendor.
	 */
	private function wcfm_order(): WC_Order {
		$order = new WC_Order(
			20,
			'pagbank_credit_card',
			true,
			array(
				'_pagbank_charge_id'               => 'CHAR_1',
				'_pagbank_charge_amount'           => 24000,
				MarketplaceIntegration::SPLIT_META => array(
					7 => array(
						'account' => self::VENDOR_A,
						'amount'  => 10800,
					),
					9 => array(
						'account' => self::VENDOR_B,
						'amount'  => 10800,
					),
				),
			)
		);

		$order->total              = 240.0;
		$order->items['line_item'] = array(
			51 => new WC_Order_Item_Product( 100, array(), 120.0 ),
			52 => new WC_Order_Item_Product( 200, array(), 120.0 ),
		);

		$GLOBALS['pagbank_test_orders'][20] = $order;

		return $order;
	}

	private function refund( WC_Order $order, string $amount, array $items ): PagBank_Test_Dokan_Refund {
		$refund                   = new PagBank_Test_Dokan_Refund( $order->get_id(), $amount );
		$refund->refunded_payment = false;

		foreach ( $items as $item_id => $total ) {
			$refund->items[] = new PagBank_Test_Order_Item( 0, array( '_refunded_item_id' => $item_id ), -$total );
		}

		array_unshift( $order->refunds, $refund );

		return $refund;
	}

	private function use_marketplace( MarketplaceIntegration $marketplace ): SplitRefund {
		$split_refund = new SplitRefund( $marketplace );

		$GLOBALS['pagbank_test_filters'] = array( 'pagbank_refund_debits' => array( $split_refund, 'filter_debits' ) );

		return $split_refund;
	}

	public function test_wcfm_debits_the_vendor_of_the_refunded_item(): void {
		$order        = $this->wcfm_order();
		$refund       = $this->refund( $order, '120.00', array( 52 => 120.0 ) );
		$split_refund = $this->use_marketplace( new SplitRefundWcfm() );

		$debits = $split_refund->filter_debits( null, $order, 12000 );

		$this->assertSame( array( self::VENDOR_B => 10800 ), $debits );

		$split_refund->record( $order, 12000, $debits );

		$this->assertSame( array( 9 => 10800 ), SplitRefund::get_debits( $refund ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( '108,00', $order->notes[0] );
		$this->assertStringContainsString( '12,00', $order->notes[0] );

		// The other vendor's item, once this one is settled.
		$refund->refunded_payment = true;
		$this->refund( $order, '120.00', array( 51 => 120.0 ) );

		$this->assertSame( array( self::VENDOR_A => 10800 ), $split_refund->filter_debits( null, $order, 12000 ) );
	}

	public function test_wcfm_refuses_a_partial_refund_without_items(): void {
		$order = $this->wcfm_order();

		$this->refund( $order, '50.00', array() );
		$this->use_marketplace( new SplitRefundWcfm() );

		$result = ApiHelpers::process_order_refund( new Api( 'sandbox' ), $order, 50.0 );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertStringContainsString( 'each refunded item', $result->get_error_message() );
		$this->assertCount( 0, $GLOBALS['pagbank_test_http_requests'] );
		$this->assertCount( 1, $order->notes );
	}

	public function test_wcfm_leaves_the_whole_refund_without_items_to_pagbank(): void {
		$order = $this->wcfm_order();

		$this->refund( $order, '240.00', array() );

		$this->assertNull( $this->use_marketplace( new SplitRefundWcfm() )->filter_debits( null, $order, 24000 ) );
	}

	public function test_wcfm_needs_no_items_when_one_vendor_sold_everything(): void {
		$order = $this->wcfm_order();
		$split = $order->meta[ MarketplaceIntegration::SPLIT_META ];

		$order->meta[ MarketplaceIntegration::SPLIT_META ] = array( 7 => array( 'amount' => 21600 ) + $split[7] );
		$GLOBALS['pagbank_test_wcfm_product_vendors'][200] = 7;

		$this->refund( $order, '50.00', array() );

		// The same as PagBank's own proportion.
		$this->assertNull( $this->use_marketplace( new SplitRefundWcfm() )->filter_debits( null, $order, 5000 ) );
	}

	public function test_wcfm_debits_the_interest_only_from_the_store(): void {
		$order  = $this->wcfm_order();
		$refund = $this->refund( $order, '10.00', array( 60 => 10.0 ) );

		$refund->items[0]->type = 'fee';

		$this->assertSame( array(), $this->use_marketplace( new SplitRefundWcfm() )->filter_debits( null, $order, 1000 ) );
	}

	public function test_an_order_without_a_split_is_left_alone(): void {
		$order = $this->wcfm_order();

		$order->delete_meta_data( MarketplaceIntegration::SPLIT_META );
		$this->refund( $order, '120.00', array( 52 => 120.0 ) );

		$this->assertNull( $this->use_marketplace( new SplitRefundWcfm() )->filter_debits( null, $order, 12000 ) );
	}

	public function test_dokan_debits_the_vendor_of_the_sub_order(): void {
		$parent             = $this->wcfm_order();
		$child              = new WC_Order( 21, 'pagbank_credit_card', true, array( '_dokan_vendor_id' => 9 ) );
		$child->parent_id   = 20;
		$child->total       = 120.0;
		$parent->total      = 256.94;
		$parent->meta['_pagbank_charge_amount'] = 25694;

		$GLOBALS['pagbank_test_orders'][21]            = $child;
		$GLOBALS['pagbank_test_dokan']['children'][20] = array( $child );

		$split_refund = $this->use_marketplace( new SplitRefundDokan() );

		$this->refund( $child, '60.00', array() );
		$this->assertSame( array( self::VENDOR_B => 5400 ), $split_refund->filter_debits( null, $child, 6000 ) );

		// The interest, refunded on the parent, is the store's.
		$this->refund( $parent, '16.94', array() );
		$this->assertSame( array(), $split_refund->filter_debits( null, $parent, 1694 ) );
	}

	private static function answer( int $status, array $body ): array {
		return array( $status, json_encode( $body ) );
	}

	private static function refunded( int $cents ): array {
		return self::answer(
			201,
			array(
				'id'     => 'CHAR_1',
				'status' => 'PAID',
				'amount' => array(
					'value'   => 24000,
					'summary' => array( 'refunded' => $cents ),
				),
			)
		);
	}

	private static function refused( string $code, string $error ): array {
		return self::answer( 400, array( 'error_messages' => array( array( 'code' => $code, 'error' => $error, 'description' => $error ) ) ) );
	}

	private function sent_splits(): array {
		return array_map(
			static fn( array $request ) => json_decode( $request[1]['body'], true )['splits']['receivers'] ?? null,
			$GLOBALS['pagbank_test_http_requests']
		);
	}

	public function test_the_refund_tells_pagbank_who_to_debit(): void {
		$order = $this->wcfm_order();

		$this->refund( $order, '120.00', array( 52 => 120.0 ) );
		$this->use_marketplace( new SplitRefundWcfm() );
		$GLOBALS['pagbank_test_http_responses'] = array( self::refunded( 12000 ) );

		$this->assertTrue( ApiHelpers::process_order_refund( new Api( 'sandbox' ), $order, 120.0 ) );

		$receivers = $this->sent_splits()[0];

		$this->assertSame( array( 1200, 10800 ), array_column( array_column( $receivers, 'amount' ), 'value' ) );
		$this->assertSame( self::VENDOR_B, $receivers[1]['account']['id'] );
		$this->assertContains( 'pagbank_order_refund_made', $GLOBALS['pagbank_test_actions'] );
	}

	public function test_a_refused_choice_refunds_nothing_and_is_noted(): void {
		$order = $this->wcfm_order();

		$this->refund( $order, '120.00', array( 52 => 120.0 ) );
		$this->use_marketplace( new SplitRefundWcfm() );
		$GLOBALS['pagbank_test_http_responses'] = array( self::refused( '40002', 'INVALID_RECEIVERS_LIST' ), self::refunded( 12000 ) );

		$result = ApiHelpers::process_order_refund( new Api( 'sandbox' ), $order, 120.0 );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertStringContainsString( 'nobody was debited', $result->get_error_message() );
		$this->assertCount( 1, $GLOBALS['pagbank_test_http_requests'] );
		$this->assertNotContains( 'pagbank_order_refund_made', $GLOBALS['pagbank_test_actions'] ?? array() );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'INVALID_RECEIVERS_LIST', $order->notes[0] );
	}

	public function test_other_refusals_never_debit_the_other_vendors(): void {
		$order = $this->wcfm_order();

		$this->refund( $order, '120.00', array( 52 => 120.0 ) );
		$this->use_marketplace( new SplitRefundWcfm() );
		$GLOBALS['pagbank_test_http_responses'] = array( self::refused( '40008', 'insufficient_balance' ), self::refunded( 12000 ) );

		$this->assertTrue( is_wp_error( ApiHelpers::process_order_refund( new Api( 'sandbox' ), $order, 120.0 ) ) );
		$this->assertCount( 1, $GLOBALS['pagbank_test_http_requests'] );
	}
}
