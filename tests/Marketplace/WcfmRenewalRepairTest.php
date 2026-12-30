<?php
/**
 * Tests for the repair of the renewals earlier versions left out of WCFM Marketplace.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_Test_Wcfm;
use PagBank_Test_Wcfm_Order;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PagBank_WooCommerce\Marketplace\WcfmIntegration;
use PagBank_WooCommerce\Marketplace\WcfmRenewalRepair;
use PagBank_WooCommerce\Presentation\Api;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;

require_once __DIR__ . '/WcfmIntegrationTest.php';

/**
 * WCFM integration that keeps the withdrawals in memory.
 */
class RepairableWcfmIntegration extends TestableWcfmIntegration {

	/** Withdrawal rows, by order and vendor. */
	public $withdrawals = array();
	public $linked      = array();
	public $backdated   = array();

	protected function get_withdrawals( int $order_id, int $vendor_id ): array {
		return $this->withdrawals[ $order_id ][ $vendor_id ] ?? array();
	}

	protected function link_commissions( int $withdrawal_id, array $rows ): void {
		$this->linked[ $withdrawal_id ] = $rows;
	}

	protected function backdate( WC_Order $order, array $withdrawals ): void {
		$this->backdated[ $order->get_id() ] = $withdrawals;
	}
}

/**
 * PagBank API with canned answers.
 */
class FakeRepairApi extends Api {

	public $order;
	public $charge;
	public $split;
	public $calls = 0;

	public function __construct() {}

	public function get_order( string $order_id, ?string $access_token = null ) {
		++$this->calls;

		return $this->order;
	}

	public function get_charge( string $charge_id, ?string $access_token = null ) {
		return $this->charge;
	}

	public function get_split( string $split_id ) {
		return $this->split;
	}
}

/**
 * Repair with the database search and the API replaced.
 */
class TestableWcfmRenewalRepair extends WcfmRenewalRepair {

	public $api;
	public $renewals          = array();
	public $has_subscriptions = true;

	protected function find_renewals( int $after, int $limit ): array {
		return array_slice( array_values( array_filter( $this->renewals, static fn( $id ) => $id > $after ) ), 0, $limit );
	}

	protected function get_api( WC_Order $order ): Api {
		return $this->api;
	}

	protected function has_subscriptions(): bool {
		return $this->has_subscriptions;
	}
}

/**
 * Class WcfmRenewalRepairTest.
 */
class WcfmRenewalRepairTest extends TestCase {

	private const STORE    = 'ACCO_00000000-0000-0000-0000-000000000000';
	private const VENDOR_A = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';
	private const VENDOR_B = 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';

	private RepairableWcfmIntegration $wcfm;
	private TestableWcfmRenewalRepair $repair;

	protected function setUp(): void {
		$GLOBALS['pagbank_test_options']              = array( WcfmIntegration::SPLIT_META_SINCE_OPTION => 2000 );
		$GLOBALS['pagbank_test_orders']               = array();
		$GLOBALS['pagbank_test_scheduled']            = array();
		$GLOBALS['pagbank_test_logs']                 = array();
		$GLOBALS['pagbank_test_action_args']          = array();
		$GLOBALS['pagbank_test_deleted_item_meta']    = array();
		$GLOBALS['pagbank_test_is_admin']             = true;
		$GLOBALS['pagbank_test_wcfm_vendors']         = array( 7, 9 );
		$GLOBALS['pagbank_test_wcfm_product_vendors'] = array(
			100 => 7,
			200 => 9,
		);
		$GLOBALS['pagbank_test_user_meta']            = array(
			7 => array( MarketplaceIntegration::ACCOUNT_ID_META => self::VENDOR_A ),
			9 => array( MarketplaceIntegration::ACCOUNT_ID_META => self::VENDOR_B ),
		);

		$this->wcfm       = new RepairableWcfmIntegration();
		$this->wcfm->wcfm = new PagBank_Test_Wcfm();

		$commission              = $this->wcfm->wcfm->wcfmmp_commission;
		$commission->gross_sales = array( 7 => 29.9 );
		$commission->commissions = array( 7 => 26.57 );
		$commission->on_process  = function ( $order_id ) {
			$this->wcfm->rows[ $order_id ] = array( 7 => array( $this->row( 40 + $order_id ) ) );
		};

		$this->repair      = new TestableWcfmRenewalRepair( $this->wcfm );
		$this->repair->api = new FakeRepairApi();
		$this->answer( array( array( self::VENDOR_A, 2657 ) ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_is_admin'], $GLOBALS['pagbank_test_wcfm_reverse_methods'] );
	}

	private function row( int $id ): array {
		return array(
			'ID'                 => $id,
			'total_commission'   => '26.57',
			'withdraw_status'    => 'pending',
			'is_auto_withdrawal' => 0,
		);
	}

	private function answer( array $vendors, int $order_id = 1 ): void {
		$receivers = array_map(
			static fn( $vendor ) => array(
				'account' => array( 'id' => $vendor[0] ),
				'amount'  => array( 'value' => $vendor[1] ),
				'type'    => 'SECONDARY',
			),
			$vendors
		);

		$receivers[] = array(
			'account' => array( 'id' => self::STORE ),
			'amount'  => array( 'value' => 2990 - array_sum( array_column( $vendors, 1 ) ) ),
			'type'    => 'PRIMARY',
		);

		$this->repair->api->split = array(
			'method'    => 'FIXED',
			'receivers' => $receivers,
		);
		$this->repair->api->order = array( 'charges' => array( $this->charge( $order_id ) ) );
	}

	private function charge( int $order_id ): array {
		return array(
			'id'           => 'CHAR_1',
			'reference_id' => $order_id . ':' . str_repeat( 'a', 32 ),
			'status'       => 'PAID',
			'amount'       => array(
				'value'   => 2990,
				'summary' => array( 'refunded' => 0 ),
			),
			'links'        => array(
				array(
					'rel'  => 'SPLIT',
					'href' => 'https://api.pagseguro.com/splits/SPLI_1',
				),
			),
		);
	}

	private function renewal( int $id = 1 ): PagBank_Test_Wcfm_Order {
		$order                 = new PagBank_Test_Wcfm_Order( $id, 'pagbank_credit_card', true );
		$order->status         = 'processing';
		$order->transaction_id = 'CHAR_1';
		$order->date_created   = new \DateTimeImmutable( '@1000' );
		$order->date_paid      = new \DateTimeImmutable( '@1100' );
		$order->items          = array( 'line_item' => array( new WC_Order_Item_Product( 100 ) ) );
		$order->meta           = array(
			'_subscription_renewal' => '50',
			'_pagbank_order_id'     => 'ORDE_1',
			'_pagbank_charge_id'    => 'CHAR_1',
		);

		$GLOBALS['pagbank_test_orders'][ $id ] = $order;

		return $order;
	}

	private function assert_untouched( WC_Order $order, string $message = '' ): void {
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed, $message );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls, $message );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::SPLIT_META ), $message );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ), $message );
	}

	public function test_records_what_pagbank_confirms(): void {
		$order = $this->renewal();

		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $this->repair->repair( 1 ) );

		$call = $this->wcfm->wcfm->wcfmmp_withdraw->calls[0];

		$this->assertSame( array( 'processed', 7, 1, '41', 'pagbank_credit_card', '26.57' ), array_slice( $call, 0, 6 ) );
		$this->assertSame( 'completed', $call[8] );
		$this->assertNotContains( 'status', array_column( $this->wcfm->wcfm->wcfmmp_withdraw->calls, 0 ), 'it would message the vendor' );
		$this->assertSame( array( 41 => 101 ), $this->wcfm->wcfm->wcfmmp_commission->withdrawal_ids );
		$this->assertSame( array( 1 => array( 101 ) ), $this->wcfm->backdated );
		$this->assertSame( array( 7 => 101 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
		$this->assertSame( 'SPLI_1', $order->get_meta( MarketplaceIntegration::SPLIT_ID_META ) );
		$this->assertSame( 'yes', $order->get_meta( '_wcfmmp_order_email_triggered' ), 'WCFM would e-mail the vendor' );
		$this->assertSame( array(), $order->calls, 'the status stays' );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( self::VENDOR_A . ': R$', $order->notes[0] );
		$this->assertSame( array( 'lock', 'unlock' ), $this->wcfm->locks );
	}

	public function test_second_run_changes_nothing(): void {
		$order = $this->renewal();
		$this->repair->repair( 1 );
		$calls = $this->wcfm->wcfm->wcfmmp_withdraw->calls;
		$meta  = $order->meta;

		$this->assertSame( WcfmRenewalRepair::OUTCOME_SKIPPED, $this->repair->repair( 1 ) );
		$this->wcfm->maybe_record_vendor_payouts( 1 );

		$this->assertSame( $calls, $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( $meta, $order->meta );
		$this->assertCount( 1, $order->notes );
		$this->assertSame( 1, $this->repair->api->calls );
	}

	public function test_truncated_cents_of_the_old_version_are_the_payout(): void {
		$this->renewal();
		$this->answer( array( array( self::VENDOR_A, 2656 ) ) );

		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $this->repair->repair( 1 ) );
		$this->assertSame( '26.56', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][5] );
	}

	public function test_withdrawal_of_the_old_version_is_reused(): void {
		$this->renewal();
		$this->wcfm->withdrawals[1][7] = array( $this->withdrawal( 88 ) );

		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $this->repair->repair( 1 ) );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( array( 88 => array( 41 ) ), $this->wcfm->linked );
		$this->assertSame( array( 1 => array() ), $this->wcfm->backdated, 'its dates were already right' );
	}

	private function withdrawal( int $id, array $changes = array() ): array {
		return array_merge(
			array(
				'ID'              => $id,
				'commission_ids'  => '',
				'withdraw_amount' => '26.57',
				'withdraw_status' => 'completed',
			),
			$changes
		);
	}

	public function test_other_withdrawals_are_left_for_the_merchant(): void {
		foreach (
			array(
				'repeated by the webhooks' => array( $this->withdrawal( 88 ), $this->withdrawal( 89 ) ),
				'another amount'           => array( $this->withdrawal( 88, array( 'withdraw_amount' => '20.00' ) ) ),
				'requested by the vendor'  => array( $this->withdrawal( 88, array( 'withdraw_status' => 'requested' ) ) ),
				'of other commissions'     => array( $this->withdrawal( 88, array( 'commission_ids' => '3' ) ) ),
			) as $case => $withdrawals
		) {
			$order                         = $this->renewal();
			$this->wcfm->withdrawals[1][7] = $withdrawals;

			$this->assertSame( WcfmRenewalRepair::OUTCOME_LEFT_OUT, $this->repair->repair( 1 ), $case );
			$this->assert_untouched( $order, $case );
			$this->assertCount( 1, $order->notes, $case );
		}
	}

	public function test_methods_wcfm_settles_by_itself_are_left_for_the_merchant(): void {
		$order = $this->renewal();
		$this->wcfm->wcfm->wcfmmp_withdrawal_options  = array( 'withdrawal_reverse' => 'yes' );
		$GLOBALS['pagbank_test_wcfm_reverse_methods'] = array( 'pagbank_credit_card' => 'PagBank' );

		$this->assertSame( WcfmRenewalRepair::OUTCOME_LEFT_OUT, $this->repair->repair( 1 ) );
		$this->assert_untouched( $order );
	}

	public function test_orders_that_need_no_repair_are_not_asked_to_pagbank(): void {
		$cases = array(
			'not a renewal'          => static fn( $order ) => $order->delete_meta_data( '_subscription_renewal' ),
			'unpaid'                 => static function ( $order ) {
				$order->paid = false;
			},
			'refunded in part'       => static function ( $order ) {
				$order->total_refunded = 1.0;
			},
			'refund without amount'  => static function ( $order ) {
				$order->refunds = array( 'refund' );
			},
			'other gateway'          => static function ( $order ) {
				$order->payment_method = 'pagbank_debit_card';
			},
			'paid by this version'   => static function ( $order ) {
				$order->date_paid = new \DateTimeImmutable( '@2500' );
			},
			'no payment date'        => static function ( $order ) {
				$order->date_paid = null;
			},
			'split by this version'  => static fn( $order ) => $order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array() ) ),
			'already left out'       => static fn( $order ) => $order->update_meta_data( WcfmIntegration::REPAIR_META, WcfmRenewalRepair::OUTCOME_LEFT_OUT ),
			'only store products'    => static function ( $order ) {
				$order->items = array( 'line_item' => array( new WC_Order_Item_Product( 999 ) ) );
			},
			'no charge'              => static fn( $order ) => $order->delete_meta_data( '_pagbank_charge_id' ),
			'paid outside of the plugin' => static function ( $order ) {
				$order->transaction_id = 'TED-1';
			},
		);

		foreach ( $cases as $case => $change ) {
			$order = $this->renewal();
			$change( $order );
			$meta = $order->meta;

			$this->assertSame( WcfmRenewalRepair::OUTCOME_SKIPPED, $this->repair->repair( 1 ), $case );
			$this->assertSame( $meta, $order->meta, $case );
			$this->assertSame( array(), $order->notes, $case );
			$this->assertSame( 0, $this->repair->api->calls, $case );
			$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed, $case );
		}

		$this->assertSame( WcfmRenewalRepair::OUTCOME_SKIPPED, $this->repair->repair( 404 ), 'deleted order' );
	}

	public function test_orders_with_rows_are_never_touched(): void {
		$order                       = $this->renewal();
		$this->wcfm->hidden_rows[1] = array( 5 );

		$this->assertSame( WcfmRenewalRepair::OUTCOME_SKIPPED, $this->repair->repair( 1 ), 'refunded or trashed row' );
		$this->assert_untouched( $order );
		$this->assertSame( 0, $this->repair->api->calls );
	}

	public function test_charges_that_do_not_prove_a_payment_are_skipped(): void {
		$cases = array(
			'of another order'    => array( 'reference_id' => '2:' . str_repeat( 'a', 32 ) ),
			'without reference'   => array( 'reference_id' => null ),
			'cancelled'           => array( 'status' => 'CANCELED' ),
			'refunded in PagBank' => array(
				'amount' => array(
					'value'   => 2990,
					'summary' => array( 'refunded' => 100 ),
				),
			),
			'not split'           => array( 'links' => array() ),
		);

		foreach ( $cases as $case => $changes ) {
			$order                    = $this->renewal();
			$this->repair->api->order = array( 'charges' => array( array_merge( $this->charge( 1 ), $changes ) ) );

			$this->assertSame( WcfmRenewalRepair::OUTCOME_SKIPPED, $this->repair->repair( 1 ), $case );
			$this->assert_untouched( $order, $case );
			$this->assertSame( array(), $order->notes, $case );
		}
	}

	public function test_reference_of_version_2_0_0_is_understood(): void {
		$this->renewal()->transaction_id = '';
		$this->repair->api->order        = array(
			'charges' => array(
				array_merge(
					$this->charge( 1 ),
					array(
						'reference_id' => json_encode(
							array(
								'id'       => 1,
								'password' => 'secret',
							)
						),
					)
				),
			),
		);

		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $this->repair->repair( 1 ) );
	}

	public function test_splits_that_do_not_match_wcfm_are_left_for_the_merchant(): void {
		$cases = array(
			'another commission'  => function () {
				$this->answer( array( array( self::VENDOR_A, 2500 ) ) );
			},
			'another account'     => function () {
				$this->answer( array( array( self::VENDOR_B, 2657 ) ) );
			},
			'one more account'    => function () {
				$this->answer( array( array( self::VENDOR_A, 2657 ), array( self::VENDOR_B, 100 ) ) );
			},
			'only the store'      => function () {
				$this->answer( array() );
			},
			'incomplete split'    => function () {
				$this->repair->api->split['receivers'] = array();
			},
			'deleted product'     => function ( $order ) {
				$order->items['line_item'][0]->product = false;
			},
		);

		foreach ( $cases as $case => $change ) {
			$this->answer( array( array( self::VENDOR_A, 2657 ) ) );
			$order = $this->renewal();
			$change( $order );

			$this->assertSame( WcfmRenewalRepair::OUTCOME_LEFT_OUT, $this->repair->repair( 1 ), $case );
			$this->assert_untouched( $order, $case );
			$this->assertCount( 1, $order->notes, $case );
			$this->assertSame( WcfmRenewalRepair::OUTCOME_SKIPPED, $this->repair->repair( 1 ), $case . ', once' );
		}
	}

	public function test_nothing_is_kept_when_wcfm_writes_no_commission(): void {
		$order = $this->renewal();
		$this->wcfm->wcfm->wcfmmp_commission->on_process = null;

		$this->assertSame( WcfmRenewalRepair::OUTCOME_LEFT_OUT, $this->repair->repair( 1 ) );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::SPLIT_META ) );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ) );
	}

	public function test_error_before_the_commissions_starts_again(): void {
		$order      = $this->renewal();
		$on_process = $this->wcfm->wcfm->wcfmmp_commission->on_process;

		$this->wcfm->wcfm->wcfmmp_commission->on_process = static function () {
			throw new \RuntimeException( 'WCFM failed' );
		};

		$this->repair->handle_order( 1 );
		$this->assertSame( '', $order->get_meta( WcfmIntegration::REPAIR_META ) );
		$this->assertSame( array( 1, 1 ), $GLOBALS['pagbank_test_scheduled'][0]['args'] );

		$this->wcfm->wcfm->wcfmmp_commission->on_process = $on_process;
		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $this->repair->repair( 1 ) );
	}

	public function test_request_that_ended_halfway_is_finished_without_writing_twice(): void {
		$order = $this->renewal();
		$order->update_meta_data( WcfmIntegration::REPAIR_META, WcfmIntegration::REPAIR_WRITING );
		$order->update_meta_data(
			MarketplaceIntegration::SPLIT_META,
			array(
				7 => array(
					'account' => self::VENDOR_A,
					'amount'  => 2657,
				),
			)
		);
		$this->wcfm->rows[1]           = array( 7 => array( $this->row( 41 ) ) );
		$this->wcfm->withdrawals[1][7] = array( $this->withdrawal( 88, array( 'commission_ids' => '41' ) ) );

		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $this->repair->repair( 1 ) );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( array( 7 => 88 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
	}

	public function test_order_in_use_by_another_request_is_tried_later(): void {
		$order                    = $this->renewal();
		$this->wcfm->is_lock_free = false;

		$this->assertSame( WcfmRenewalRepair::OUTCOME_RETRY, $this->repair->repair( 1 ) );
		$this->assert_untouched( $order );
	}

	public function test_silence_of_pagbank_is_retried_and_then_told(): void {
		$order                     = $this->renewal();
		$this->repair->api->order  = new \WP_Error( 'timeout' );
		$this->repair->api->charge = new \WP_Error( 'timeout' );

		foreach ( array( 300, 3600, 21600, 86400 ) as $attempt => $delay ) {
			$GLOBALS['pagbank_test_scheduled'] = array();
			$this->repair->handle_order( 1, $attempt );

			$this->assertSame( WcfmRenewalRepair::ORDER_HOOK, $GLOBALS['pagbank_test_scheduled'][0]['hook'] );
			$this->assertSame( array( 1, $attempt + 1 ), $GLOBALS['pagbank_test_scheduled'][0]['args'] );
			$this->assertEqualsWithDelta( $delay, $GLOBALS['pagbank_test_scheduled'][0]['delay'], 2 );
			$this->assertSame( array(), $order->notes );
		}

		$GLOBALS['pagbank_test_scheduled'] = array();
		$this->repair->handle_order( 1, 4 );

		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
		$this->assertCount( 1, $order->notes );
		$this->assert_untouched( $order );
	}

	public function test_unanswered_split_is_retried(): void {
		$order                    = $this->renewal();
		$this->repair->api->split = new \WP_Error( 'timeout' );

		$this->assertSame( WcfmRenewalRepair::OUTCOME_RETRY, $this->repair->repair( 1 ) );
		$this->assert_untouched( $order );
	}

	public function test_batches_go_through_every_renewal_once(): void {
		foreach ( range( 1, 30 ) as $id ) {
			$this->renewal( $id )->paid = false;
		}

		$this->repair->renewals = range( 1, 30 );

		$this->repair->run_batch();
		$this->assertSame( 25, $this->state()['after'] );
		$this->assertSame( array( WcfmRenewalRepair::BATCH_HOOK ), array_column( $GLOBALS['pagbank_test_scheduled'], 'hook' ) );

		$this->repair->run_batch();
		$this->assertSame( 30, $this->state()['after'] );
		$this->assertFalse( $this->state()['done'] );

		$this->repair->run_batch();
		$this->assertTrue( $this->state()['done'] );

		$GLOBALS['pagbank_test_scheduled'] = array();
		$this->renewal( 31 );
		$this->repair->renewals = array( 31 );
		$this->repair->run_batch();
		$this->repair->maybe_schedule();

		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'], 'it runs once per site' );
		$this->assertSame( 0, $this->repair->api->calls );
	}

	private function state(): array {
		return $GLOBALS['pagbank_test_options'][ WcfmRenewalRepair::STATE_OPTION ];
	}

	public function test_renewal_that_ends_the_request_does_not_stop_the_others(): void {
		$GLOBALS['pagbank_test_options'][ WcfmRenewalRepair::STATE_OPTION ] = array(
			'after'   => 0,
			'current' => 1,
			'tries'   => 2,
		);

		$first  = $this->renewal( 1 );
		$second = $this->renewal( 2 );
		$this->answer( array( array( self::VENDOR_A, 2657 ) ), 2 );
		$this->repair->renewals = array( 1, 2 );

		$this->repair->run_batch();

		$this->assertSame( array(), $first->notes );
		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $second->get_meta( WcfmIntegration::REPAIR_META ) );
	}

	public function test_renewal_already_with_commissions_is_finished_by_the_next_batch(): void {
		$GLOBALS['pagbank_test_options'][ WcfmRenewalRepair::STATE_OPTION ] = array(
			'current' => 1,
			'tries'   => 1,
		);

		$order = $this->renewal();
		$order->update_meta_data( WcfmIntegration::REPAIR_META, WcfmIntegration::REPAIR_WRITING );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 2657 ) ) );
		$this->wcfm->rows[1] = array( 7 => array( $this->row( 41 ) ) );

		$this->repair->run_batch();

		$this->assertSame( WcfmRenewalRepair::OUTCOME_REPAIRED, $order->get_meta( WcfmIntegration::REPAIR_META ) );
	}

	public function test_waits_for_woocommerce_subscriptions(): void {
		$this->repair->has_subscriptions = false;

		$this->repair->maybe_schedule();
		$this->repair->run_batch();

		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
		$this->assertArrayNotHasKey( WcfmRenewalRepair::STATE_OPTION, $GLOBALS['pagbank_test_options'], 'it still runs when activated later' );

		$this->repair->has_subscriptions = true;
		$this->repair->maybe_schedule();
		$this->repair->maybe_schedule();

		$this->assertCount( 1, $GLOBALS['pagbank_test_scheduled'] );
	}

	public function test_visits_to_the_store_do_not_schedule_it(): void {
		$GLOBALS['pagbank_test_is_admin'] = false;

		$this->repair->maybe_schedule();

		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
	}
}
