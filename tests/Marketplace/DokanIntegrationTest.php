<?php
/**
 * Tests for the Dokan integration.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_Test_Dokan_Order;
use PagBank_Test_Dokan_Refund;
use PagBank_Test_Order_Item;
use PagBank_WooCommerce\Marketplace\DokanIntegration;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PagBank_WooCommerce\Marketplace\SplitRefund;
use PagBank_WooCommerce\Presentation\InstallmentInterest;
use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Error;
use WP_User;

/**
 * Dokan integration with a public constructor.
 */
class TestableDokanIntegration extends DokanIntegration {

	/** Locks held, called while waiting for one, and whether another request keeps it. */
	public $locks   = array();
	public $on_lock = null;
	public $is_busy = false;

	public function __construct() {
		parent::__construct();
	}

	protected function lock_payouts( int $order_id ): bool {
		if ( $this->is_busy ) {
			return false;
		}

		$this->locks[] = $order_id;

		if ( $this->on_lock ) {
			$on_lock       = $this->on_lock;
			$this->on_lock = null;
			$on_lock();
		}

		return true;
	}

	protected function unlock_payouts( int $order_id ): void {
		unset( $this->locks[ array_search( $order_id, $this->locks, true ) ] );
	}

	public function record_for_test( WC_Order $order, array $payouts ): void {
		$this->record_vendor_payouts( $order, $payouts );
	}

	protected function find_order_balance_date( int $vendor_id, int $order_id ): ?string {
		return $GLOBALS['pagbank_test_dokan']['earning_dates'][ $order_id ] ?? null;
	}
}

/**
 * Class DokanIntegrationTest.
 */
class DokanIntegrationTest extends TestCase {

	private const VENDOR_A = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';
	private const VENDOR_B = 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';

	/**
	 * @var TestableDokanIntegration
	 */
	private $dokan;

	protected function setUp(): void {
		pagbank_test_dokan_reset();

		// Dokan grants `dokandar` to administrators as well.
		$GLOBALS['pagbank_test_dokan']['sellers']         = array( 1, 7, 9 );
		$GLOBALS['pagbank_test_user_caps']                = array( 1 => array( 'manage_woocommerce' ) );
		$GLOBALS['pagbank_test_dokan']['product_authors'] = array(
			100 => 7,
			200 => 9,
			300 => 1,
		);
		$GLOBALS['pagbank_test_user_meta']                = array(
			7 => array( MarketplaceIntegration::ACCOUNT_ID_META => self::VENDOR_A ),
			9 => array( MarketplaceIntegration::ACCOUNT_ID_META => self::VENDOR_B ),
		);
		$GLOBALS['pagbank_test_orders']                   = array();
		$GLOBALS['pagbank_test_stale_orders']             = array();
		$GLOBALS['pagbank_test_renewal_orders']           = array();
		$_POST                                            = array();

		$this->dokan = new TestableDokanIntegration();
	}

	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['pagbank_test_filters'] );
	}

	private function order( int $id, array $meta = array(), int $parent_id = 0, array $products = array(), float $total = 100.0 ): PagBank_Test_Dokan_Order {
		$order                     = new PagBank_Test_Dokan_Order( $id, 'pagbank_credit_card', true, $meta );
		$order->parent_id          = $parent_id;
		$order->total              = $total;
		$order->items['line_item'] = array_map(
			static function ( $product_id ) {
				return new PagBank_Test_Order_Item( $product_id );
			},
			$products
		);

		$GLOBALS['pagbank_test_orders'][ $id ] = $order;

		return $order;
	}

	private function table( string $name ): array {
		return $GLOBALS['wpdb']->rows( 'wp_' . $name );
	}

	public function test_product_vendor_is_the_dokan_seller_or_zero_for_the_store(): void {
		$this->assertSame( 7, $this->dokan->get_product_vendor_id( 100 ) );
		$this->assertSame( 9, $this->dokan->get_product_vendor_id( 200 ), 'another vendor' );
		$this->assertSame( 0, $this->dokan->get_product_vendor_id( 300 ), 'the author is the admin, not a vendor' );
		$this->assertSame( 0, $this->dokan->get_product_vendor_id( 404 ), 'unknown product' );
	}

	public function test_earnings_of_a_single_vendor_order_come_from_dokans_table(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$GLOBALS['pagbank_test_dokan']['rows'][1] = 45.5;

		$this->assertSame( array( 7 => 45.5 ), $this->dokan->get_vendor_earnings( $order ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_dokan']['split_calls'], 'Dokan already did its checkout bookkeeping' );
		$this->assertSame( array(), $GLOBALS['pagbank_test_dokan']['sync_calls'] );
	}

	public function test_earnings_are_computed_and_synced_when_dokan_has_not_recorded_the_order(): void {
		$order = $this->order( 2, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$GLOBALS['pagbank_test_dokan']['earnings'][2] = 40.0;

		$this->assertSame( array( 7 => 40.0 ), $this->dokan->get_vendor_earnings( $order ) );
		$this->assertSame( array( 2 ), $GLOBALS['pagbank_test_dokan']['sync_calls'] );
	}

	public function test_earnings_of_a_multi_vendor_order_come_from_the_sub_orders(): void {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100, 200, 300 ) );

		$GLOBALS['pagbank_test_dokan']['children'][10] = array(
			$this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 ),
			$this->order( 12, array( '_dokan_vendor_id' => 9 ), 10 ),
			$this->order( 13, array( '_dokan_vendor_id' => 1 ), 10 ),
		);
		$GLOBALS['pagbank_test_dokan']['rows']         = array(
			11 => 30.0,
			12 => 20.0,
			13 => 5.0,
		);

		$this->assertSame(
			array(
				7 => 30.0,
				9 => 20.0,
			),
			$this->dokan->get_vendor_earnings( $parent ),
			'the admin sub-order and the parent are not vendor earnings'
		);
		$this->assertSame( array(), $GLOBALS['pagbank_test_dokan']['sync_calls'] );
	}

	public function test_orders_without_vendor_items_have_no_vendor_earnings_and_are_left_alone(): void {
		$order = $this->order( 3, array(), 0, array( 300 ) );

		$this->assertSame( array(), $this->dokan->get_vendor_earnings( $order ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_dokan']['split_calls'] );
		$this->assertSame( array(), $GLOBALS['pagbank_test_dokan']['sync_calls'] );
	}

	public function test_single_vendor_renewal_is_recorded_in_dokan_before_it_is_charged(): void {
		// The renewal copied `_dokan_vendor_id` from its subscription, which made Dokan skip it.
		$order                                    = $this->order( 20, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$GLOBALS['pagbank_test_renewal_orders']   = array( 20 );
		$GLOBALS['pagbank_test_dokan']['on_sync'] = static function ( $synced ): void {
			$GLOBALS['pagbank_test_dokan']['rows'][ $synced->get_id() ] = 25.0;
		};

		$this->assertSame( array( 7 => 25.0 ), $this->dokan->get_vendor_earnings( $order ) );
		$this->assertSame( array( 20 ), $GLOBALS['pagbank_test_dokan']['split_calls'] );
		$this->assertSame( array( 20 ), $GLOBALS['pagbank_test_dokan']['sync_calls'] );
	}

	public function test_multi_vendor_renewal_is_split_ignoring_the_copied_sub_order_flag(): void {
		$order                                    = $this->order( 30, array( 'has_sub_order' => true ), 0, array( 100, 200 ) );
		$GLOBALS['pagbank_test_renewal_orders']   = array( 30 );
		$GLOBALS['pagbank_test_dokan']['on_split'] = function ( $split ): void {
			$this->assertSame( '', $split->get_meta( 'has_sub_order' ), 'stale flag removed before Dokan reads it' );

			$GLOBALS['pagbank_test_dokan']['children'][30] = array(
				$this->order( 31, array( '_dokan_vendor_id' => 7 ), 30 ),
				$this->order( 32, array( '_dokan_vendor_id' => 9 ), 30 ),
			);
			$GLOBALS['pagbank_test_dokan']['rows']          = array(
				31 => 12.0,
				32 => 8.0,
			);
		};

		$this->assertSame(
			array(
				7 => 12.0,
				9 => 8.0,
			),
			$this->dokan->get_vendor_earnings( $order )
		);
		$this->assertSame( array(), $GLOBALS['pagbank_test_dokan']['sync_calls'], 'sub-orders are synced by Dokan itself' );
	}

	public function test_payout_is_booked_as_an_approved_withdrawal_with_an_offsetting_credit(): void {
		$GLOBALS['pagbank_test_dokan']['threshold'][7] = 3;

		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$this->dokan->record_for_test( $order, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4550 ) ) );

		$withdraws = $this->table( 'dokan_withdraw' );
		$balances  = $this->table( 'dokan_vendor_balance' );

		$this->assertCount( 1, $withdraws );
		$this->assertSame( 7, $withdraws[0]['user_id'] );
		$this->assertSame( '45.50', $withdraws[0]['amount'] );
		$this->assertSame( 1, $withdraws[0]['status'], 'approved' );
		$this->assertSame( 'pagbank', $withdraws[0]['method'] );
		$this->assertSame( self::VENDOR_A, unserialize( $withdraws[0]['details'] )['account'] );

		$this->assertCount( 1, $balances );
		$this->assertSame( 7, $balances[0]['vendor_id'] );
		$this->assertSame( $withdraws[0]['id'], $balances[0]['trn_id'] );
		$this->assertSame( 'dokan_withdraw', $balances[0]['trn_type'] );
		$this->assertSame( '45.50', $balances[0]['credit'] );
		$this->assertSame( 0, $balances[0]['debit'] );
		$this->assertSame( 'approved', $balances[0]['status'] );
		$this->assertSame( '2026-01-05 10:00:00', $balances[0]['balance_date'], 'matures with the order earning' );
	}

	public function test_payout_matures_on_the_same_day_as_the_order_earning(): void {
		$GLOBALS['pagbank_test_dokan']['threshold'][7]      = 7;
		$GLOBALS['pagbank_test_dokan']['earning_dates'][1] = '2026-01-08 09:00:00';

		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );

		$this->dokan->record_for_test( $order, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) ) );

		$this->assertSame( '2026-01-08 09:00:00', $this->table( 'dokan_vendor_balance' )[0]['balance_date'], 'not the day it was booked plus the threshold' );
	}

	public function test_payout_is_recorded_once(): void {
		$order   = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$payouts = array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) );

		$this->dokan->record_for_test( $order, $payouts );
		$this->dokan->record_for_test( $order, $payouts );

		$this->assertCount( 1, $this->table( 'dokan_withdraw' ) );
		$this->assertCount( 1, $this->table( 'dokan_vendor_balance' ) );
	}

	public function test_only_the_amount_actually_split_is_booked(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$GLOBALS['pagbank_test_dokan']['rows'][1] = 45.0;

		// The earning was 45.00 but the charge only had room for 30.00.
		$this->dokan->record_for_test( $order, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 3000 ) ) );

		$this->assertSame( '30.00', $this->table( 'dokan_vendor_balance' )[0]['credit'], 'the other 15.00 stays withdrawable' );
	}

	public function test_payout_of_a_multi_vendor_order_is_mapped_to_the_vendors_sub_order(): void {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100, 200 ), 100.0 );
		$first  = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );
		$second = $this->order( 12, array( '_dokan_vendor_id' => 9 ), 10 );

		$GLOBALS['pagbank_test_dokan']['children'][10] = array( $first, $second );

		$this->dokan->record_for_test(
			$parent,
			array(
				7 => array( 'account' => self::VENDOR_A, 'amount' => 3000 ),
				9 => array( 'account' => self::VENDOR_B, 'amount' => 2000 ),
			)
		);

		$ledger = $parent->get_meta( DokanIntegration::LEDGER_META );

		$this->assertSame( 11, $ledger['vendors'][7]['order_id'] );
		$this->assertSame( 12, $ledger['vendors'][9]['order_id'] );
		$this->assertSame( 10000, $ledger['charge'] );
		$this->assertSame( $ledger['vendors'][7]['withdraw_id'], $first->get_meta( '_pagbank_split_withdraw_id' ) );
		$this->assertSame( $ledger['vendors'][9]['withdraw_id'], $second->get_meta( '_pagbank_split_withdraw_id' ) );
		$this->assertStringContainsString( '#11', $parent->notes[0] );
	}

	public function test_failed_ledger_write_is_rolled_back_and_flagged_to_the_admin(): void {
		$GLOBALS['wpdb']->fail_on = array( 'wp_dokan_vendor_balance' );

		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$this->dokan->record_for_test( $order, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) ) );

		$this->assertSame( array(), $this->table( 'dokan_withdraw' ), 'no withdrawal without its ledger row' );
		$this->assertSame( '', $order->get_meta( DokanIntegration::LEDGER_META ) );
		$this->assertStringContainsString( '7', $order->notes[0] );
	}

	public function test_payouts_are_booked_when_the_order_is_paid_and_only_once(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$order->meta[ MarketplaceIntegration::SPLIT_META ] = array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) );

		$this->dokan->maybe_record_vendor_payouts( 1 );
		$this->dokan->maybe_record_vendor_payouts( 1 );

		$this->assertCount( 1, $this->table( 'dokan_withdraw' ) );
		$this->assertCount( 1, $this->table( 'dokan_vendor_balance' ) );
	}

	public function test_refund_of_a_split_parent_with_sub_orders_is_refused(): void {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100, 200 ) );
		$parent->meta[ MarketplaceIntegration::SPLIT_META ] = array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 3000 ) );

		$GLOBALS['pagbank_test_dokan']['children'][10] = array( $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 ) );

		$result = $this->dokan->filter_should_process_order_refund( true, $parent );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pagbank_dokan_parent_refund', $result->get_error_code() );
	}

	public function test_refund_of_a_single_vendor_order_is_allowed(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$order->meta[ MarketplaceIntegration::SPLIT_META ] = array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) );

		$this->assertTrue( $this->dokan->filter_should_process_order_refund( true, $order ) );
	}

	public function test_refund_of_a_sub_order_uses_the_parents_charge(): void {
		$this->order( 10, array( '_pagbank_charge_id' => 'CHAR_PARENT' ) );
		$sub_order = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );

		$this->assertTrue( $this->dokan->filter_should_process_order_refund( true, $sub_order ) );
		$this->assertSame( 'CHAR_PARENT', $sub_order->get_meta( '_pagbank_charge_id' ) );
	}

	public function test_refund_filter_leaves_other_cases_alone(): void {
		$sub_order                 = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );
		$sub_order->payment_method = 'bacs';
		$error                     = new WP_Error( 'x', 'y' );

		$this->assertTrue( $this->dokan->filter_should_process_order_refund( true, $sub_order ) );
		$this->assertSame( '', $sub_order->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( $error, $this->dokan->filter_should_process_order_refund( $error, $this->order( 1 ) ) );
		$this->assertFalse( $this->dokan->filter_should_process_order_refund( false, $this->order( 2 ) ) );
		$this->assertTrue( $this->dokan->filter_should_process_order_refund( true, false ) );
	}

	/**
	 * Parent of 100.00 split 45.00 to vendor 7 and 30.00 to vendor 9, both already booked.
	 */
	private function paid_multi_vendor_order(): PagBank_Test_Dokan_Order {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100, 200 ), 100.0 );

		$GLOBALS['pagbank_test_dokan']['children'][10] = array(
			$this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 ),
			$this->order( 12, array( '_dokan_vendor_id' => 9 ), 10 ),
		);

		$payouts = array(
			7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ),
			9 => array( 'account' => self::VENDOR_B, 'amount' => 3000 ),
		);

		$parent->update_meta_data( MarketplaceIntegration::SPLIT_META, $payouts );
		$this->dokan->record_for_test( $parent, $payouts );

		return $parent;
	}

	/**
	 * The same parent with 10.00 of installment interest on top: a charge of 110.00.
	 */
	private function paid_multi_vendor_order_with_interest(): PagBank_Test_Dokan_Order {
		$parent = $this->paid_multi_vendor_order();

		$parent->delete_meta_data( DokanIntegration::LEDGER_META );
		$GLOBALS['wpdb']->tables = array();

		$parent->total                      = 110.0;
		$parent->meta['_pagbank_charge_id'] = 'CHAR_1';
		$parent->items['fee']               = array(
			new PagBank_Test_Order_Item( 0, array( InstallmentInterest::CHARGE_ID_META => 'CHAR_1' ), 10.0 ),
			new PagBank_Test_Order_Item( 0, array(), 5.0 ),
		);

		$this->dokan->record_for_test( $parent, $parent->get_meta( MarketplaceIntegration::SPLIT_META ) );

		return $parent;
	}

	/**
	 * Ask for a refund the way WooCommerce does: already counted in the refunded total.
	 *
	 * @return bool|WP_Error
	 */
	private function request_refund( PagBank_Test_Dokan_Order $order, float $amount ) {
		$order->total_refunded += $amount;

		$result = $this->dokan->filter_should_process_order_refund( true, $order, $amount );

		if ( true !== $result ) {
			$order->total_refunded -= $amount;
		}

		return $result;
	}

	public function test_the_interest_of_a_split_parent_can_be_refunded_up_to_what_is_left(): void {
		$parent = $this->paid_multi_vendor_order_with_interest();

		$refused = $this->request_refund( $parent, 10.01 );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'pagbank_dokan_parent_refund', $refused->get_error_code() );
		$this->assertStringContainsString( '10,00', $refused->get_error_message(), 'tells how much interest is left' );

		$this->assertTrue( $this->request_refund( $parent, 4.0 ) );

		$refused = $this->request_refund( $parent, 6.01 );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertStringContainsString( '6,00', $refused->get_error_message() );

		$this->assertTrue( $this->request_refund( $parent, 6.0 ) );
		$this->assertInstanceOf( WP_Error::class, $this->request_refund( $parent, 0.01 ) );
	}

	public function test_the_interest_of_an_order_charged_again_is_the_one_of_both_charges(): void {
		$parent = $this->paid_multi_vendor_order_with_interest();

		$this->assertTrue( $this->request_refund( $parent, 4.0 ) );
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 10, '4.00' ), true );
		$parent->update_meta_data( '_pagbank_refunded_amount', 11000 );

		$this->dokan->handle_charge_cancelled( $parent );
		$this->assertInstanceOf( WP_Error::class, $this->request_refund( $parent, 1.0 ) );

		// The second charge was made for the whole total, first interest included, plus its own.
		$parent->total          = 121.0;
		$parent->items['fee'][] = new PagBank_Test_Order_Item( 0, array( InstallmentInterest::CHARGE_ID_META => 'CHAR_2' ), 11.0 );
		$parent->update_meta_data( '_pagbank_charge_id', 'CHAR_2' );
		$this->pay_again( $parent, array( 7 => 4500, 9 => 3000 ) );

		$this->assertSame( '', $parent->get_meta( '_pagbank_refunded_amount' ), 'the refunds of the first charge do not cap the ones of the second' );
		$this->assertInstanceOf( WP_Error::class, $this->request_refund( $parent, 21.01 ) );
		$this->assertTrue( $this->request_refund( $parent, 21.0 ) );

		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 10, '21.00' ), true );

		// 21/121 of each payout of the second charge; the first ones were already replaced.
		$this->assertSame( array( '0.00', '0.00', '37.20', '24.80' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertInstanceOf( WP_Error::class, $this->request_refund( $parent, 0.01 ) );
	}

	public function test_refunds_of_a_fully_returned_charge_do_not_use_up_the_interest_of_the_next(): void {
		$parent = $this->paid_multi_vendor_order_with_interest();

		$this->assertTrue( $this->request_refund( $parent, 10.0 ) );
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 10, '10.00' ), true );

		foreach ( $GLOBALS['pagbank_test_dokan']['children'][10] as $child ) {
			$child->status = 'cancelled';
		}

		$this->dokan->handle_charge_cancelled( $parent );
		$this->announce_new_charge( $parent, array( 7 => 4500 ) );

		$this->assertTrue( $this->request_refund( $parent, 10.0 ) );
		$this->assertInstanceOf( WP_Error::class, $this->request_refund( $parent, 0.01 ) );
	}

	public function test_the_interest_cannot_be_refunded_once_pagbank_returned_the_charge(): void {
		$parent = $this->paid_multi_vendor_order_with_interest();

		$this->dokan->handle_charge_cancelled( $parent );

		$this->assertInstanceOf( WP_Error::class, $this->request_refund( $parent, 1.0 ) );
	}

	public function test_a_refund_of_the_interest_gives_the_vendors_back_what_pagbank_debited(): void {
		$parent = $this->paid_multi_vendor_order_with_interest();

		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 10, '10.00' ), true );

		// 10/110 of 45.00 and of 30.00 leave the payouts; the earnings, untouched by Dokan, cover them.
		$this->assertSame(
			array(
				7 => '40.91',
				9 => '27.28',
			),
			array_column( $this->table( 'dokan_vendor_balance' ), 'credit', 'vendor_id' )
		);
		$this->assertStringContainsString( '6,81', end( $parent->notes ) );

		// With the sub-orders refunded too, nothing is left of the payouts.
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, '60.00' ), true );
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 12, '40.00' ), true );

		$this->assertSame( 11000, $parent->get_meta( DokanIntegration::LEDGER_META )['refunded'] );

		$this->assertSame( array( '0.00', '0.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_payout_waits_until_dokan_counts_the_order_in_the_balance(): void {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100, 200 ), 100.0 );
		$first  = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );
		$second = $this->order( 12, array( '_dokan_vendor_id' => 9 ), 10 );

		$first->status  = 'processing';
		$second->status = 'completed';

		$GLOBALS['pagbank_test_dokan']['children'][10] = array( $first, $second );
		$parent->update_meta_data( MarketplaceIntegration::PAYOUTS_RECORDED_META, time() );

		$payouts = array(
			7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ),
			9 => array( 'account' => self::VENDOR_B, 'amount' => 3000 ),
		);

		$this->dokan->record_for_test( $parent, $payouts );

		$this->assertSame( array( 9 ), array_map( 'intval', array_column( $this->table( 'dokan_vendor_balance' ), 'vendor_id' ) ) );
		$this->assertSame( '', $parent->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ), 'retried on the next status change' );

		$first->status = 'completed';
		$this->dokan->record_for_test( $parent, $payouts );

		$this->assertSame( array( '30.00', '45.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_payout_booked_after_a_refund_leaves_out_what_pagbank_already_debited(): void {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100, 200 ), 100.0 );
		$child  = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );

		$child->status = 'processing';

		$GLOBALS['pagbank_test_dokan']['children'][10] = array( $child );

		$payouts = array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) );
		$parent->update_meta_data( MarketplaceIntegration::SPLIT_META, $payouts );

		$this->dokan->record_for_test( $parent, $payouts );
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, '20.00' ), true );

		$child->status = 'completed';
		$this->dokan->record_for_test( $parent, $payouts );

		$this->assertSame( array( '36.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( 900, $parent->get_meta( DokanIntegration::LEDGER_META )['vendors'][7]['returned'] );
	}

	public function test_refund_takes_back_what_pagbank_debited_from_each_vendor(): void {
		$parent = $this->paid_multi_vendor_order();
		$refund = new PagBank_Test_Dokan_Refund( 11, '20.00' );

		$this->dokan->adjust_payouts_for_refund( $refund, true );

		$credits = array_column( $this->table( 'dokan_vendor_balance' ), 'credit', 'vendor_id' );
		$amounts = array_column( $this->table( 'dokan_withdraw' ), 'amount', 'user_id' );

		// 20% of the charge: 20% of 45.00 and 20% of 30.00 leave with the refund.
		$this->assertSame(
			array(
				7 => '36.00',
				9 => '24.00',
			),
			$credits
		);
		$this->assertSame( $credits, $amounts );
		$this->assertSame( 900, $parent->get_meta( DokanIntegration::LEDGER_META )['vendors'][7]['returned'] );
		$this->assertNotEmpty( $refund->get_meta( DokanIntegration::REFUND_ADJUSTED_META ) );
	}

	public function test_a_refund_that_named_who_to_debit_only_lowers_that_payout(): void {
		$parent = $this->paid_multi_vendor_order();
		$refund = new PagBank_Test_Dokan_Refund( 11, '20.00' );

		$refund->update_meta_data( SplitRefund::DEBITS_META, array( 7 => 1500 ) );
		$this->dokan->adjust_payouts_for_refund( $refund, true );

		$this->assertSame(
			array(
				7 => '30.00',
				9 => '30.00',
			),
			array_column( $this->table( 'dokan_vendor_balance' ), 'credit', 'vendor_id' )
		);

		// Booked again from the ledger, a payout leaves out the same amount.
		$ledger            = $parent->get_meta( DokanIntegration::LEDGER_META );
		$ledger['vendors'] = array();
		$parent->update_meta_data( DokanIntegration::LEDGER_META, $ledger );
		$GLOBALS['wpdb']->tables = array();
		$this->dokan->record_for_test( $parent, $parent->get_meta( MarketplaceIntegration::SPLIT_META ) );

		$this->assertSame( array( '30.00', '30.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_refunds_are_adjusted_when_woocommerce_records_them(): void {
		$this->paid_multi_vendor_order();

		$done                        = new PagBank_Test_Dokan_Refund( 11, '20.00' );
		$manual                      = new PagBank_Test_Dokan_Refund( 11, '20.00' );
		$manual->refunded_payment    = false;
		$GLOBALS['pagbank_test_orders'][50] = $done;
		$GLOBALS['pagbank_test_orders'][51] = $manual;

		$this->dokan->handle_order_refunded( 11, 51 );
		$this->assertSame( array( '45.00', '30.00' ), array_values( array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) ), 'a refund made outside PagBank moved no split money' );

		$this->dokan->handle_order_refunded( 11, 50 );
		$this->assertSame( array( '36.00', '24.00' ), array_values( array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) ) );
	}

	public function test_a_charge_cancelled_in_pagbank_takes_back_the_payouts_of_cancelled_sub_orders(): void {
		$parent = $this->paid_multi_vendor_order();

		// Dokan cancels sub-orders that were not completed; completed ones keep their earning.
		$GLOBALS['pagbank_test_dokan']['children'][10][1]->status = 'cancelled';
		$GLOBALS['pagbank_test_orders'][12]->status                = 'cancelled';

		$this->dokan->handle_charge_cancelled( $parent );
		$this->dokan->handle_charge_cancelled( $parent );

		$this->assertSame(
			array(
				7 => '45.00',
				9 => '0.00',
			),
			array_column( $this->table( 'dokan_vendor_balance' ), 'credit', 'vendor_id' )
		);
		$this->assertSame( 10000, $parent->get_meta( DokanIntegration::LEDGER_META )['refunded'] );
	}

	public function test_a_charge_cancelled_before_the_payouts_were_booked_books_nothing_later(): void {
		$parent = $this->order( 10, array( 'has_sub_order' => true ), 0, array( 100 ), 100.0 );
		$child  = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );

		$child->status = 'processing';

		$GLOBALS['pagbank_test_dokan']['children'][10] = array( $child );

		$payouts = array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) );
		$parent->update_meta_data( MarketplaceIntegration::SPLIT_META, $payouts );

		$this->dokan->record_for_test( $parent, $payouts );
		$this->dokan->handle_charge_cancelled( $parent );

		$child->status = 'completed';
		$this->dokan->record_for_test( $parent, $payouts );

		$this->assertSame( array(), $this->table( 'dokan_vendor_balance' ) );
	}

	/**
	 * Charge the order again with a split, the way the gateways announce it, and pay it.
	 */
	private function pay_again( PagBank_Test_Dokan_Order $order, array $amounts ): void {
		$this->announce_new_charge( $order, $amounts );
		$this->dokan->maybe_record_vendor_payouts( $order->get_id() );
		$this->dokan->maybe_record_vendor_payouts( $order->get_id() );
	}

	private function announce_new_charge( PagBank_Test_Dokan_Order $order, array $amounts ): void {
		$accounts = array( 7 => self::VENDOR_A, 9 => self::VENDOR_B );
		$payouts  = array();

		foreach ( $amounts as $vendor_id => $cents ) {
			$payouts[ $vendor_id ] = array( 'account' => $accounts[ $vendor_id ], 'amount' => $cents );
		}

		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, $payouts );
		$this->dokan->reopen_vendor_payouts( $order );
	}

	private function single_vendor_order_paid_and_cancelled(): PagBank_Test_Dokan_Order {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) ) );
		$this->dokan->maybe_record_vendor_payouts( 1 );

		$order->status = 'cancelled';
		$this->dokan->handle_charge_cancelled( $order );

		return $order;
	}

	public function test_an_order_paid_again_after_a_cancelled_charge_books_the_new_payout(): void {
		$order         = $this->single_vendor_order_paid_and_cancelled();
		$order->status = 'completed';

		$this->pay_again( $order, array( 7 => 4000 ) );

		$this->assertSame( array( '0.00', '40.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( array( '0.00', '40.00' ), array_column( $this->table( 'dokan_withdraw' ), 'amount' ) );

		// The refund of the new charge only touches the new payout.
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 1, '50.00' ), true );

		$this->assertSame( array( '0.00', '20.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );

		// A cancelled second charge can be followed by a third one.
		$order->status = 'cancelled';
		$this->dokan->handle_charge_cancelled( $order );
		$order->status = 'completed';
		$this->pay_again( $order, array( 7 => 4500 ) );

		$this->assertSame( array( '0.00', '0.00', '45.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	/**
	 * The answer of PagBank was lost, so only the webhook tells about the new charge.
	 *
	 * @testWith [[{"rel": "SPLIT", "href": "https://api.pagseguro.com/splits/SPLI_2"}], "SPLI_2"]
	 *           [[], ""]
	 *
	 * @param array  $links    Links of the new charge.
	 * @param string $split_id Split id the order must have.
	 */
	public function test_a_charge_only_the_webhook_knows_books_the_new_payout( array $links, string $split_id ): void {
		$order         = $this->single_vendor_order_paid_and_cancelled();
		$order->status = 'completed';
		$order->update_meta_data( MarketplaceIntegration::SPLIT_ID_META, 'SPLI_1' );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4000 ) ) );

		$this->dokan->handle_charge_replaced( $order, array( 'id' => 'CHAR_2', 'links' => $links ) );
		$this->dokan->maybe_record_vendor_payouts( 1 );

		$this->assertSame( array( '0.00', '40.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( $split_id, $order->get_meta( MarketplaceIntegration::SPLIT_ID_META ) );
	}

	/**
	 * Another request booked the payouts after this one had read the order.
	 */
	public function test_payouts_are_reopened_from_the_ledger_in_the_database(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) ) );

		$stale                                   = clone $order;
		$GLOBALS['pagbank_test_stale_orders'][1] = $stale;
		$this->dokan->record_for_test( $order, $order->get_meta( MarketplaceIntegration::SPLIT_META ) );
		$ledger = $order->get_meta( DokanIntegration::LEDGER_META );

		$this->dokan->reopen_vendor_payouts( $order );

		$this->assertSame( $ledger, $order->get_meta( DokanIntegration::LEDGER_META ) );
		$this->assertSame( '', $stale->get_meta( DokanIntegration::LEDGER_META ) );
	}

	public function test_a_charge_cancelled_before_it_was_booked_does_not_hide_the_payout_of_the_next_one(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) ) );

		$order->status = 'cancelled';
		$this->dokan->handle_charge_cancelled( $order );
		$order->status = 'completed';
		$this->pay_again( $order, array( 7 => 4500 ) );

		$this->assertSame( array( '45.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_a_declined_new_charge_keeps_the_history_of_the_cancelled_one(): void {
		$order  = $this->single_vendor_order_paid_and_cancelled();
		$ledger = $order->get_meta( DokanIntegration::LEDGER_META );

		// The gateways store the split before the charge, and do not announce a declined one.
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4000 ) ) );
		$order->status = 'completed';
		$this->dokan->maybe_record_vendor_payouts( 1 );

		$this->assertSame( $ledger, $order->get_meta( DokanIntegration::LEDGER_META ) );
		$this->assertSame( array( '0.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_sub_orders_left_cancelled_get_the_new_payout_once_reopened(): void {
		$parent                 = $this->paid_multi_vendor_order();
		list( $first, $second ) = $GLOBALS['pagbank_test_dokan']['children'][10];

		$parent->update_meta_data( MarketplaceIntegration::PAYOUTS_RECORDED_META, time() );
		$second->status = 'cancelled';
		$this->dokan->handle_charge_cancelled( $parent );

		$this->announce_new_charge( $parent, array( 7 => 4000, 9 => 2500 ) );

		$this->assertSame( array( '45.00', '0.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ), 'the completed sub-order stays offset until the new payment' );

		// Dokan does not reopen a cancelled sub-order with its parent.
		$this->dokan->maybe_record_vendor_payouts( 10 );
		$this->assertSame( array( '0.00', '0.00', '40.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );

		$second->status = 'completed';
		$this->dokan->retry_vendor_payouts( 12 );
		$this->dokan->retry_vendor_payouts( 11 );

		$this->assertSame( array( '0.00', '0.00', '40.00', '25.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( 'completed', $first->status );
	}

	public function test_a_refund_before_the_new_payout_is_booked_leaves_the_previous_one_alone(): void {
		$parent = $this->paid_multi_vendor_order();
		$first  = $GLOBALS['pagbank_test_dokan']['children'][10][0];

		$this->dokan->handle_charge_cancelled( $parent );
		$this->announce_new_charge( $parent, array( 7 => 4000 ) );

		$first->status = 'processing';
		$this->dokan->maybe_record_vendor_payouts( 10 );
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, '20.00' ), true );

		$this->assertSame( '45.00', $this->table( 'dokan_vendor_balance' )[0]['credit'] );

		$first->status = 'completed';
		$this->dokan->retry_vendor_payouts( 11 );

		$this->assertSame( array( '0.00', '30.00', '32.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_a_new_charge_keeps_the_payouts_of_one_pagbank_did_not_return(): void {
		$parent = $this->paid_multi_vendor_order();
		$parent->update_meta_data( MarketplaceIntegration::PAYOUTS_RECORDED_META, time() );
		$ledger = $parent->get_meta( DokanIntegration::LEDGER_META );

		$this->pay_again( $parent, array( 7 => 4500, 9 => 3000 ) );

		$this->assertSame( $ledger, $parent->get_meta( DokanIntegration::LEDGER_META ) );
		$this->assertSame( array( '45.00', '30.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_refund_of_a_sub_order_follows_the_parent_to_its_new_charge(): void {
		$parent    = $this->order( 10, array( '_pagbank_charge_id' => 'CHAR_FIRST' ) );
		$sub_order = $this->order( 11, array( '_dokan_vendor_id' => 7 ), 10 );

		$this->dokan->filter_should_process_order_refund( true, $sub_order );
		$sub_order->update_meta_data( '_pagbank_refunded_amount', 1000 );
		$this->dokan->filter_should_process_order_refund( true, $sub_order );
		$this->assertSame( 1000, $sub_order->get_meta( '_pagbank_refunded_amount' ) );

		$parent->update_meta_data( '_pagbank_charge_id', 'CHAR_SECOND' );
		$this->dokan->filter_should_process_order_refund( true, $sub_order );

		$this->assertSame( '', $sub_order->get_meta( '_pagbank_refunded_amount' ) );
		$this->assertSame( 'CHAR_SECOND', $sub_order->get_meta( '_pagbank_charge_id' ) );
	}

	/**
	 * Refund a sub-order the way WooCommerce does: the refund exists before the gateway is called.
	 */
	private function refund_sub_order( PagBank_Test_Dokan_Order $sub_order, string $amount, bool $through_pagbank = true ): void {
		$refund                   = new PagBank_Test_Dokan_Refund( $sub_order->get_id(), $amount );
		$refund->refunded_payment = false;

		array_unshift( $sub_order->refunds, $refund );

		if ( $through_pagbank ) {
			$this->assertTrue( $this->dokan->filter_should_process_order_refund( true, $sub_order, $amount ) );
		}
	}

	private function is_cancel_covered( PagBank_Test_Dokan_Order $order, string $charge_id = 'CHAR_1' ): bool {
		$GLOBALS['pagbank_test_filters'] = array( 'pagbank_order_refunded_cents' => array( $this->dokan, 'add_sub_order_refunds' ) );

		return WebhookHandler::is_cancel_covered_by_refunds(
			$order,
			array(
				'id'     => $charge_id,
				'status' => 'CANCELED',
				'amount' => array( 'summary' => array( 'refunded' => 10000 ) ),
			)
		);
	}

	public function test_a_charge_refunded_by_the_sub_orders_does_not_cancel_the_parent(): void {
		$parent                 = $this->paid_multi_vendor_order();
		list( $first, $second ) = $GLOBALS['pagbank_test_dokan']['children'][10];

		$parent->meta['_pagbank_charge_id'] = 'CHAR_1';

		$this->refund_sub_order( $first, '60.00' );
		$this->assertFalse( $this->is_cancel_covered( $parent ), 'the other 40.00 were returned in the panel' );

		$this->refund_sub_order( $second, '30.00' );
		$this->refund_sub_order( $second, '10.00' );
		$this->assertTrue( $this->is_cancel_covered( $parent ) );
	}

	public function test_the_interest_refunded_on_the_parent_adds_up_with_the_sub_orders(): void {
		$parent = $this->paid_multi_vendor_order();

		$parent->meta['_pagbank_charge_id'] = 'CHAR_1';
		$parent->total_refunded             = 10.0;

		$this->refund_sub_order( $GLOBALS['pagbank_test_dokan']['children'][10][0], '90.00' );

		$this->assertTrue( $this->is_cancel_covered( $parent ) );
	}

	public function test_refunds_of_the_parent_before_the_charge_do_not_add_up_with_the_sub_orders(): void {
		$parent                 = $this->paid_multi_vendor_order();
		$parent->total_refunded = 10.0;

		ChargeRefund::set_charge( $parent, 'CHAR_1' );
		$this->refund_sub_order( $GLOBALS['pagbank_test_dokan']['children'][10][0], '90.00' );

		$this->assertFalse( $this->is_cancel_covered( $parent ) );

		$parent->total_refunded = 20.0;
		$this->assertTrue( $this->is_cancel_covered( $parent ) );
	}

	public function test_refunds_of_the_sub_orders_that_did_not_return_the_charge_do_not_cover_its_cancellation(): void {
		$parent                 = $this->paid_multi_vendor_order();
		list( $first, $second ) = $GLOBALS['pagbank_test_dokan']['children'][10];

		$parent->meta['_pagbank_charge_id'] = 'CHAR_1';

		$this->refund_sub_order( $first, '100.00', false );
		$this->assertFalse( $this->is_cancel_covered( $parent ), 'refunded by hand' );

		// Paid on its own: its charge is not the parent's.
		$second->meta['_pagbank_order_id']  = 'ORDE_2';
		$second->meta['_pagbank_charge_id'] = 'CHAR_OWN';
		$this->refund_sub_order( $second, '100.00' );
		$this->assertFalse( $this->is_cancel_covered( $parent ), 'another charge' );

		$this->refund_sub_order( $first, '100.00' );
		$this->assertTrue( $this->is_cancel_covered( $parent ) );
		$this->assertFalse( $this->is_cancel_covered( $parent, 'CHAR_2' ), 'the order was charged again' );
	}

	public function test_a_fully_refunded_charge_leaves_no_payout_to_the_vendors(): void {
		$this->paid_multi_vendor_order();

		foreach ( array( '33.33', '33.33', '33.34' ) as $amount ) {
			$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, $amount ), true );
		}

		$this->assertSame( array( '0.00', '0.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
	}

	public function test_a_refund_is_only_adjusted_once(): void {
		$this->paid_multi_vendor_order();
		$refund = new PagBank_Test_Dokan_Refund( 11, '20.00' );

		$this->dokan->adjust_payouts_for_refund( $refund, true );
		$this->dokan->adjust_payouts_for_refund( $refund, true );

		$this->assertSame( '36.00', $this->table( 'dokan_vendor_balance' )[0]['credit'] );
	}

	/**
	 * Have the request read everything before another one changes the order while it waits for the lock.
	 *
	 * @param callable $other What the other request does.
	 */
	private function meanwhile( callable $other ): void {
		$GLOBALS['pagbank_test_stale_orders'] = array_map( static fn( $order ) => clone $order, $GLOBALS['pagbank_test_orders'] );

		$this->dokan->on_lock = static function () use ( $other ): void {
			$stale                                = $GLOBALS['pagbank_test_stale_orders'];
			$GLOBALS['pagbank_test_stale_orders'] = array();
			$other();
			$GLOBALS['pagbank_test_stale_orders'] = $stale;
		};
	}

	public function test_two_refunds_at_once_both_lower_the_payouts(): void {
		$parent = $this->paid_multi_vendor_order();
		$first  = new PagBank_Test_Dokan_Refund( 11, '20.00' );
		$second = new PagBank_Test_Dokan_Refund( 12, '10.00' );

		$this->meanwhile( fn() => $this->dokan->handle_order_refunded( 11, $first->get_id() ) );
		$this->dokan->handle_order_refunded( 12, $second->get_id() );

		$this->assertSame( array( '31.50', '21.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( 3000, $parent->get_meta( DokanIntegration::LEDGER_META )['refunded'] );
		$this->assertSame( array(), $this->dokan->locks );
	}

	public function test_a_refund_handled_by_two_requests_lowers_the_payouts_once(): void {
		$parent = $this->paid_multi_vendor_order();
		$refund = new PagBank_Test_Dokan_Refund( 11, '20.00' );

		$this->meanwhile( fn() => $this->dokan->handle_order_refunded( 11, $refund->get_id() ) );
		$this->dokan->handle_order_refunded( 11, $refund->get_id() );

		$this->assertSame( array( '36.00', '24.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( 2000, $parent->get_meta( DokanIntegration::LEDGER_META )['refunded'] );
		$this->assertSame( array(), $this->dokan->locks );
	}

	public function test_a_charge_cancelled_while_the_payouts_are_booked_takes_them_back(): void {
		$order = $this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 4500 ) ) );

		$this->meanwhile(
			function () use ( $order ): void {
				$this->dokan->maybe_record_vendor_payouts( 1 );
				$order->status = 'cancelled';
			}
		);
		$this->dokan->handle_charge_cancelled( $GLOBALS['pagbank_test_stale_orders'][1] );

		$this->assertSame( array( '0.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );
		$this->assertSame( 4500, $order->get_meta( DokanIntegration::LEDGER_META )['vendors'][7]['returned'] );
		$this->assertSame( array(), $this->dokan->locks );
	}

	/**
	 * Skipping any of them would leave the balance of the vendor wrong.
	 */
	public function test_what_the_lock_did_not_let_through_is_retried(): void {
		$GLOBALS['pagbank_test_scheduled'] = array();

		$parent = $this->paid_multi_vendor_order();
		$refund = new PagBank_Test_Dokan_Refund( 11, '20.00' );
		$parent->update_meta_data( '_pagbank_charge_id', 'CHAR_1' );

		$this->dokan->is_busy = true;
		$this->dokan->maybe_record_vendor_payouts( 10 );
		$this->dokan->handle_order_refunded( 11, $refund->get_id() );
		$this->dokan->handle_charge_cancelled( $parent );

		$this->assertSame(
			array(
				array( MarketplaceIntegration::PAYOUTS_RETRY_HOOK, array( 10 ) ),
				array( DokanIntegration::REFUND_RETRY_HOOK, array( 11, $refund->get_id() ) ),
				array( DokanIntegration::CANCEL_RETRY_HOOK, array( 10, 'CHAR_1' ) ),
			),
			array_map( static fn( $action ) => array( $action['hook'], $action['args'] ), $GLOBALS['pagbank_test_scheduled'] )
		);
		$this->assertSame( array( '45.00', '30.00' ), array_column( $this->table( 'dokan_vendor_balance' ), 'credit' ) );

		$this->dokan->is_busy = false;
		$parent->update_meta_data( '_pagbank_charge_id', 'CHAR_2' );
		$this->dokan->retry_charge_cancelled( 10, 'CHAR_1' );
		$this->assertSame( 0, $parent->get_meta( DokanIntegration::LEDGER_META )['refunded'] ?? 0, 'the order was charged again' );

		$this->dokan->retry_charge_cancelled( 10, 'CHAR_2' );
		$this->assertSame( 10000, $parent->get_meta( DokanIntegration::LEDGER_META )['refunded'] );
	}

	public function test_refunds_pagbank_did_not_process_leave_the_ledger_alone(): void {
		$this->paid_multi_vendor_order();

		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, '20.00' ), false );
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, '20.00' ), null );
		$this->dokan->adjust_payouts_for_refund( null, true );

		$this->assertSame( '45.00', $this->table( 'dokan_vendor_balance' )[0]['credit'] );
	}

	public function test_debits_round_down_and_never_exceed_the_payout(): void {
		$parent = $this->paid_multi_vendor_order();

		// 33.33 of 100.00: 1499.85 and 999.90 cents, rounded down like PagBank does.
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 11, '33.33' ), true );

		$vendors = $parent->get_meta( DokanIntegration::LEDGER_META )['vendors'];

		$this->assertSame( 1499, $vendors[7]['returned'] );
		$this->assertSame( 999, $vendors[9]['returned'] );

		// A full refund of what is left cannot take back more than was paid out.
		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 12, '100.00' ), true );

		$vendors = $parent->get_meta( DokanIntegration::LEDGER_META )['vendors'];

		$this->assertSame( 4500, $vendors[7]['returned'] );
		$this->assertSame( 3000, $vendors[9]['returned'] );
		$this->assertSame( '0.00', $this->table( 'dokan_vendor_balance' )[0]['credit'] );
	}

	public function test_refund_of_an_order_without_booked_payouts_changes_nothing(): void {
		$this->order( 1, array( '_dokan_vendor_id' => 7 ), 0, array( 100 ) );

		$this->dokan->adjust_payouts_for_refund( new PagBank_Test_Dokan_Refund( 1, '10.00' ), true );

		$this->assertSame( array(), $this->table( 'dokan_vendor_balance' ) );
	}

	public function test_withdraw_method_is_registered_and_active(): void {
		$methods = $this->dokan->register_withdraw_method( array( 'bank' => array( 'title' => 'Bank' ) ) );

		$this->assertSame( 'PagBank', $methods['pagbank']['title'] );
		$this->assertSame( array( $this->dokan, 'render_withdraw_method' ), $methods['pagbank']['callback'] );
		$this->assertFalse( $methods['pagbank']['apply_charge'] );
		$this->assertSame( array( 'bank' => 'bank', 'pagbank' => 'pagbank' ), $this->dokan->activate_withdraw_method( array( 'bank' => 'bank' ) ) );
	}

	public function test_method_is_connected_only_with_a_valid_account_id(): void {
		$GLOBALS['pagbank_test_user_meta'][11][ MarketplaceIntegration::ACCOUNT_ID_META ] = 'garbage';

		$this->assertTrue( $this->dokan->filter_seller_connected( false, 'pagbank', 7 ) );
		$this->assertFalse( $this->dokan->filter_seller_connected( true, 'pagbank', 11 ), 'invalid id' );
		$this->assertFalse( $this->dokan->filter_seller_connected( true, 'pagbank', 12 ), 'no id' );
		$this->assertTrue( $this->dokan->filter_seller_connected( true, 'paypal', 12 ), 'other methods are Dokan\'s' );
	}

	public function test_dashboard_field_gets_the_vendors_account_id(): void {
		$GLOBALS['pagbank_test_dokan']['current_user']  = 7;
		$GLOBALS['pagbank_test_rendered_templates']     = array();
		$GLOBALS['pagbank_test_enqueued_styles']        = array();

		$this->dokan->render_withdraw_method( array() );

		$rendered = $GLOBALS['pagbank_test_rendered_templates'][0];

		$this->assertSame( 'my-account/legacy/dokan-payment-settings.php', $rendered['template'] );
		$this->assertSame( self::VENDOR_A, $rendered['args']['account_id'] );
		$this->assertFalse( $rendered['args']['connect_available'] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_enqueued_styles'], 'the style lays out the field without the card too' );
	}

	public function test_setup_wizard_shows_a_note_instead_of_the_field(): void {
		$GLOBALS['pagbank_test_dokan']['dashboard']     = false;
		$GLOBALS['pagbank_test_rendered_templates']     = array();

		ob_start();
		$this->dokan->render_withdraw_method( array() );
		$output = ob_get_clean();

		$this->assertNotSame( '', $output );
		$this->assertSame( array(), $GLOBALS['pagbank_test_rendered_templates'] );
	}

	public function test_payment_form_refuses_an_invalid_account_id(): void {
		$_POST['settings']['pagbank']['account_id'] = 'not-an-account';

		$result = $this->dokan->validate_payment_settings( true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'pagbank_account_id' ), $result->get_error_codes() );

		$existing = new WP_Error( 'dokan_email', 'Invalid email' );

		$this->assertSame( array( 'dokan_email', 'pagbank_account_id' ), $this->dokan->validate_payment_settings( $existing )->get_error_codes() );
	}

	public function test_payment_form_accepts_valid_empty_and_missing_account_ids(): void {
		$_POST['settings']['pagbank']['account_id'] = ' acco_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa ';
		$this->assertTrue( $this->dokan->validate_payment_settings( true ) );

		$_POST['settings']['pagbank']['account_id'] = '';
		$this->assertTrue( $this->dokan->validate_payment_settings( true ), 'clearing the id is allowed' );

		$_POST = array( 'settings' => array( 'paypal' => array( 'email' => 'a@b.co' ) ) );
		$this->assertFalse( $this->dokan->validate_payment_settings( false ), 'other methods are not ours to judge' );
	}

	public function test_payment_form_saves_the_account_id_for_the_vendor(): void {
		$_POST = array(
			'_wpnonce' => 'abc',
			'settings' => array( 'pagbank' => array( 'account_id' => ' acco_bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb ' ) ),
		);

		$this->dokan->save_payment_settings( 7 );

		$this->assertSame( self::VENDOR_B, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$_POST['settings']['pagbank']['account_id'] = '';
		$this->dokan->save_payment_settings( 7 );

		$this->assertArrayNotHasKey( MarketplaceIntegration::ACCOUNT_ID_META, $GLOBALS['pagbank_test_user_meta'][7] );
	}

	public function test_payment_form_does_not_save_invalid_ids_or_unauthorised_requests(): void {
		$_POST = array(
			'_wpnonce' => 'abc',
			'settings' => array( 'pagbank' => array( 'account_id' => 'garbage' ) ),
		);

		$this->dokan->save_payment_settings( 7 );
		$this->assertSame( self::VENDOR_A, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$_POST['settings']['pagbank']['account_id'] = 'acco_bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

		$GLOBALS['pagbank_test_dokan']['nonce_valid'] = false;
		$this->dokan->save_payment_settings( 7 );
		$this->assertSame( self::VENDOR_A, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ], 'bad nonce' );

		$GLOBALS['pagbank_test_dokan']['nonce_valid'] = true;
		$this->dokan->save_payment_settings( 55 );
		$this->assertArrayNotHasKey( 55, $GLOBALS['pagbank_test_user_meta'], 'not a vendor' );
	}

	public function test_admin_profile_saves_validates_and_reports_the_account_id(): void {
		$_POST = array(
			'dokan_update_user_profile_info_nonce' => 'abc',
			'pagbank_account_id'                   => 'acco_bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
		);

		$this->dokan->save_admin_profile_field( 7 );
		$this->assertSame( self::VENDOR_B, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$errors = new WP_Error();
		$this->dokan->add_admin_profile_error( $errors );
		$this->assertSame( array(), $errors->get_error_codes() );

		$_POST['pagbank_account_id'] = 'garbage';
		$this->dokan->save_admin_profile_field( 7 );
		$this->dokan->add_admin_profile_error( $errors );

		$this->assertSame( array( 'pagbank_account_id' ), $errors->get_error_codes() );
		$this->assertSame( self::VENDOR_B, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ], 'the saved id stays' );

		$again = new WP_Error();
		$this->dokan->add_admin_profile_error( $again );
		$this->assertSame( array(), $again->get_error_codes(), 'the error is reported once' );
	}

	public function test_admin_profile_needs_the_capability_and_a_vendor(): void {
		$_POST = array(
			'dokan_update_user_profile_info_nonce' => 'abc',
			'pagbank_account_id'                   => 'acco_bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
		);

		$GLOBALS['pagbank_test_dokan']['can_manage'] = false;
		$this->dokan->save_admin_profile_field( 7 );
		$this->assertSame( self::VENDOR_A, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$GLOBALS['pagbank_test_dokan']['can_manage'] = true;
		$this->dokan->save_admin_profile_field( 55 );
		$this->assertArrayNotHasKey( 55, $GLOBALS['pagbank_test_user_meta'] );
	}

	public function test_admin_profile_field_is_only_shown_for_vendors_and_escaped(): void {
		$GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] = self::VENDOR_A;

		ob_start();
		$this->dokan->render_admin_profile_field( new WP_User( 7 ) );
		$vendor_output = ob_get_clean();

		ob_start();
		$this->dokan->render_admin_profile_field( new WP_User( 55 ) );
		$customer_output = ob_get_clean();

		$this->assertStringContainsString( 'name="pagbank_account_id"', $vendor_output );
		$this->assertStringContainsString( 'value="' . self::VENDOR_A . '"', $vendor_output );
		$this->assertSame( '', $customer_output );
	}
}
