<?php
/**
 * Tests for the WCFM Marketplace integration.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_Test_Refund;
use PagBank_Test_Wcfm;
use PagBank_Test_Wcfm_Order;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PagBank_WooCommerce\Marketplace\WcfmIntegration;
use PHPUnit\Framework\TestCase;

/**
 * WCFM integration with the database and the `$WCFMmp` global replaced by fakes.
 */
class TestableWcfmIntegration extends WcfmIntegration {

	public $wcfm;
	public $rows      = array();
	public $relabeled = array();
	public $locks     = array();

	/** Ids of the refunded and trashed rows, by order. */
	public $hidden_rows  = array();
	public $is_lock_free = true;

	public $has_withdrawals = true;

	public function __construct() {}

	protected function wcfm(): ?object {
		return $this->wcfm;
	}

	protected function find_commissions( int $order_id, int $vendor_id ): array {
		return $this->rows[ $order_id ][ $vendor_id ] ?? array();
	}

	protected function get_commission_ids( int $order_id ): array {
		return array_merge( $this->hidden_rows[ $order_id ] ?? array(), ...array_map( fn( $rows ) => array_column( $rows, 'ID' ), array_values( $this->rows[ $order_id ] ?? array() ) ) );
	}

	protected function has_withdrawals( int $order_id ): bool {
		return $this->has_withdrawals;
	}

	protected function lock_payouts( int $order_id ): bool {
		$this->locks[] = 'lock';

		return $this->is_lock_free;
	}

	protected function unlock_payouts( int $order_id ): void {
		$this->locks[] = 'unlock';
	}

	protected function retry_later( string $hook, array $args ): void {}

	protected function describe_withdrawal_in_ledger( int $withdrawal_id, \WC_Order $order ): void {
		$this->relabeled[] = $withdrawal_id;
	}
}

/**
 * Class WcfmIntegrationTest.
 */
class WcfmIntegrationTest extends TestCase {

	private const VENDOR_A = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';

	/**
	 * @var TestableWcfmIntegration
	 */
	private $wcfm;

	protected function setUp(): void {
		$GLOBALS['pagbank_test_user_meta']          = array();
		$GLOBALS['pagbank_test_orders']             = array();
		$GLOBALS['pagbank_test_renewal_orders']     = array();
		$GLOBALS['pagbank_test_action_args']        = array();
		$GLOBALS['pagbank_test_rendered_templates'] = array();
		$GLOBALS['pagbank_test_deleted_item_meta']  = array();
		$GLOBALS['pagbank_test_wcfm_vendors']       = array( 7, 9 );
		$GLOBALS['pagbank_test_wcfm_product_vendors'] = array(
			100 => 7,
			200 => 9,
			300 => 5,
			400 => '',
		);

		$this->wcfm       = new TestableWcfmIntegration();
		$this->wcfm->wcfm = new PagBank_Test_Wcfm();
	}

	private function order( int $id = 1, string $payment_method = 'pagbank_credit_card', bool $paid = false ): PagBank_Test_Wcfm_Order {
		$order                                 = new PagBank_Test_Wcfm_Order( $id, $payment_method, $paid );
		$GLOBALS['pagbank_test_orders'][ $id ] = $order;

		return $order;
	}

	private function row( int $id, string $commission, string $status = 'pending', int $auto = 0 ): array {
		return array(
			'ID'                 => $id,
			'total_commission'   => $commission,
			'withdraw_status'    => $status,
			'is_auto_withdrawal' => $auto,
		);
	}

	private function payouts( int $cents ): array {
		return array(
			7 => array(
				'account' => self::VENDOR_A,
				'amount'  => $cents,
			),
		);
	}

	public function test_only_wcfm_marketplace_vendors_own_products(): void {
		$this->assertSame( 7, $this->wcfm->get_product_vendor_id( 100 ) );
		$this->assertSame( 0, $this->wcfm->get_product_vendor_id( 300 ), 'a user WCFM does not know as a vendor' );
		$this->assertSame( 0, $this->wcfm->get_product_vendor_id( 400 ), 'store product' );
		$this->assertSame( 0, $this->wcfm->get_product_vendor_id( 999 ) );
		$this->assertSame( 0, $this->wcfm->get_product_vendor_id( 0 ) );

		$this->wcfm->wcfm = null;
		$this->assertSame( 0, $this->wcfm->get_product_vendor_id( 100 ), 'WCFM Core alone resolves other marketplaces' );
	}

	public function test_earnings_are_the_sum_of_wcfm_commission_rows(): void {
		$order = $this->order();
		$this->wcfm->wcfm->wcfmmp_commission->gross_sales = array(
			7 => 150.0,
			9 => 20.0,
		);
		$this->wcfm->rows[1]                              = array(
			7 => array( $this->row( 1, '0.10' ), $this->row( 2, '0.20' ), $this->row( 3, '89.70' ) ),
			9 => array( $this->row( 4, '18.00' ) ),
		);

		$this->assertSame(
			array(
				7 => 90.0,
				9 => 18.0,
			),
			$this->wcfm->get_vendor_earnings( $order )
		);
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->calculated );
	}

	public function test_earnings_fall_back_to_the_wcfm_calculation_without_rows(): void {
		$order = $this->order( 2 );
		$this->wcfm->wcfm->wcfmmp_commission->gross_sales = array(
			7 => 100.0,
			9 => 50.0,
		);
		$this->wcfm->wcfm->wcfmmp_commission->commissions = array(
			7 => 84.999,
			9 => 40,
		);
		$this->wcfm->rows[2]                              = array( 9 => array( $this->row( 5, '41.00' ) ) );

		$this->assertSame(
			array(
				7 => 85.0,
				9 => 41.0,
			),
			$this->wcfm->get_vendor_earnings( $order )
		);
		$this->assertSame( array( 7 ), $this->wcfm->wcfm->wcfmmp_commission->calculated );
	}

	public function test_earnings_cover_shipping_only_vendors_and_ignore_non_vendors(): void {
		$order = $this->order( 3 );
		$this->wcfm->wcfm->wcfmmp_commission->gross_sales = array(
			7 => 12.0,
			5 => 30.0,
			0 => 1.0,
		);
		$this->wcfm->wcfm->wcfmmp_commission->commissions = array( 7 => 12 );

		$this->assertSame( array( 7 => 12.0 ), $this->wcfm->get_vendor_earnings( $order ) );
	}

	public function test_renewal_orders_use_their_own_rows_and_calculation(): void {
		$renewal                                = $this->order( 4 );
		$GLOBALS['pagbank_test_renewal_orders'] = array( 4 );
		$this->wcfm->wcfm->wcfmmp_commission->gross_sales = array( 7 => 30.0 );
		$this->wcfm->wcfm->wcfmmp_commission->commissions = array( 7 => 27 );

		$this->assertSame( array( 7 => 27.0 ), $this->wcfm->get_vendor_earnings( $renewal ), 'rows not written yet' );

		$this->wcfm->rows[4] = array( 7 => array( $this->row( 8, '26.50' ) ) );
		$this->assertSame( array( 7 => 26.5 ), $this->wcfm->get_vendor_earnings( $renewal ), 'rows written at renewal creation' );
	}

	public function test_renewal_does_not_copy_the_processed_flag(): void {
		$data = array( '_billing_cpf' => '52998224725' );

		$this->assertSame( $data, $this->wcfm->keep_wcfm_flags_off_renewals( $data + array( '_wcfmmp_order_processed' => 'yes' ) ) );
		$this->assertSame( $data, $this->wcfm->keep_wcfm_flags_off_renewals( $data ), 'subscription without the flag' );
	}

	public function test_renewal_does_not_copy_the_transaction_charge_flag(): void {
		$data = array(
			'_billing_cpf' => '52998224725',
			'_wcfmmp_vendor_transacton_charge_adjusted_7' => 'yes',
			0              => 'numeric key',
		);

		$this->assertSame(
			array(
				'_billing_cpf' => '52998224725',
				0              => 'numeric key',
			),
			$this->wcfm->keep_wcfm_flags_off_renewals( $data )
		);
	}

	private function subscription( string $payment_method, bool $is_manual, float $total = 29.9 ): \WC_Order {
		$subscription = new class( $payment_method, $is_manual ) extends \WC_Order {
			public $is_manual;

			public function __construct( $payment_method, $is_manual ) {
				parent::__construct( 50, $payment_method );
				$this->is_manual = $is_manual;
			}

			public function is_manual() {
				return $this->is_manual;
			}
		};

		$subscription->total = $total;

		return $subscription;
	}

	private function renewal( string $payment_method = '' ): PagBank_Test_Wcfm_Order {
		return new class( 51, $payment_method ) extends PagBank_Test_Wcfm_Order {
			public function set_payment_method( $payment_method ) {
				$this->payment_method = $payment_method;
			}
		};
	}

	public function test_automatic_renewal_has_its_payment_method_when_wcfm_reads_it(): void {
		$renewal = $this->renewal();

		$this->assertSame( array( 'item' ), $this->wcfm->set_renewal_payment_method( array( 'item' ), $renewal, $this->subscription( 'pagbank_credit_card', false ) ) );
		$this->assertSame( 'pagbank_credit_card', $renewal->get_payment_method() );
		$this->assertSame( 1, $renewal->saved, 'WCFM reads it from the database' );
	}

	public function test_payment_method_of_the_other_renewals_is_left_alone(): void {
		$automatic = $this->subscription( 'pagbank_credit_card', false );

		foreach (
			array(
				'manual'         => array( $this->renewal(), $this->subscription( 'pagbank_credit_card', true ), '' ),
				'other gateway'  => array( $this->renewal(), $this->subscription( 'stripe', false ), '' ),
				'nothing to pay' => array( $this->renewal(), $this->subscription( 'pagbank_credit_card', false, 0.0 ), '' ),
				'already set'    => array( $this->renewal( 'pagbank_pix' ), $automatic, 'pagbank_pix' ),
				'no subscription' => array( $this->renewal(), null, '' ),
			) as $case => list( $renewal, $subscription, $expected )
		) {
			$this->assertSame( array( 'item' ), $this->wcfm->set_renewal_payment_method( array( 'item' ), $renewal, $subscription ), $case );
			$this->assertSame( $expected, $renewal->get_payment_method(), $case );
			$this->assertSame( 0, $renewal->saved, $case );
		}

		$this->assertSame( array(), $this->wcfm->set_renewal_payment_method() );
	}

	public function test_renewal_data_of_another_shape_is_returned_untouched(): void {
		foreach ( array( null, false, 4, '_wcfmmp_order_processed', new \stdClass() ) as $value ) {
			$this->assertSame( $value, $this->wcfm->keep_wcfm_flags_off_renewals( $value ) );
		}

		$this->assertSame( array(), $this->wcfm->keep_wcfm_flags_off_renewals() );
	}

	public function test_earnings_are_empty_without_wcfm_marketplace(): void {
		$this->wcfm->wcfm = null;

		$this->assertSame( array(), $this->wcfm->get_vendor_earnings( $this->order() ) );
	}

	private function paid_split_order( int $id, array $payouts ): PagBank_Test_Wcfm_Order {
		$order = $this->order( $id, 'pagbank_pix', true );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, $payouts );
		$order->update_meta_data( '_pagbank_charge_id', 'CHAR_1' );

		return $order;
	}

	public function test_payout_creates_one_completed_withdrawal_linked_to_the_rows(): void {
		$order                = $this->paid_split_order( 10, $this->payouts( 9000 ) );
		$this->wcfm->rows[10] = array( 7 => array( $this->row( 1, '60.00' ), $this->row( 2, '30.00' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 10 );

		$calls = $this->wcfm->wcfm->wcfmmp_withdraw->calls;

		$this->assertSame( array( 'processed', 7, 10, '1,2', 'pagbank_pix', '90.00', '90.00', 0, 'pending', 'by_split_pay', 0 ), $calls[0] );
		$this->assertSame( array( 'status', 101, 'completed', 'PagBank' ), $calls[1] );
		$this->assertSame( array( 'meta', 101, 'withdraw_amount', '90.00' ), $calls[2] );
		$this->assertSame( array( 'meta', 101, 'currency', 'BRL' ), $calls[3] );
		$this->assertSame( array( 'meta', 101, 'transaction_id', 'CHAR_1' ), $calls[4] );
		$this->assertSame( array( 101 ), $this->wcfm->relabeled );
		$this->assertContains( array( 'wcfmmp_withdrawal_request_approved', 101 ), $GLOBALS['pagbank_test_action_args'] );
		$this->assertSame( array( 7 => 101 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
	}

	public function test_payout_is_recorded_once(): void {
		$this->paid_split_order( 11, $this->payouts( 1000 ) );
		$this->wcfm->rows[11] = array( 7 => array( $this->row( 1, '10.00' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 11 );
		$this->wcfm->maybe_record_vendor_payouts( 11 );
		$this->wcfm->retry_vendor_payouts( 11 );

		$this->assertCount( 5, $this->wcfm->wcfm->wcfmmp_withdraw->calls );
	}

	public function test_payout_skips_vendors_already_recorded_when_retried(): void {
		$payouts = $this->payouts( 1000 ) + array(
			9 => array(
				'account' => 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB',
				'amount'  => 500,
			),
		);
		$order   = $this->paid_split_order( 12, $payouts );

		$this->wcfm->rows[12] = array( 7 => array( $this->row( 1, '10.00' ) ) );
		$this->wcfm->maybe_record_vendor_payouts( 12 );

		$this->assertSame( array( 7 => 101 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ), 'vendor 9 has no rows yet' );

		$this->wcfm->rows[12][9] = array( $this->row( 2, '5.00' ) );
		$this->wcfm->retry_vendor_payouts( 12 );

		$this->assertSame(
			array(
				7 => 101,
				9 => 102,
			),
			$order->get_meta( WcfmIntegration::WITHDRAWALS_META )
		);
		$this->assertNotSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ) );
	}

	public function test_a_new_charge_books_the_rows_wcfm_wrote_again(): void {
		$order                = $this->paid_split_order( 19, $this->payouts( 1000 ) );
		$this->wcfm->rows[19] = array( 7 => array( $this->row( 1, '10.00' ) ) );
		$this->wcfm->maybe_record_vendor_payouts( 19 );

		// WCFM deletes the rows of a failed order and writes pending ones when it is saved again.
		$this->wcfm->rows[19] = array( 7 => array( $this->row( 2, '10.00' ) ) );
		$this->wcfm->reopen_vendor_payouts( $order );
		$this->wcfm->maybe_record_vendor_payouts( 19 );
		$this->wcfm->maybe_record_vendor_payouts( 19 );

		$this->assertSame( array( 7 => 102 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
		$this->assertCount( 10, $this->wcfm->wcfm->wcfmmp_withdraw->calls );
	}

	public function test_a_new_charge_leaves_the_rows_wcfm_kept_settled(): void {
		$order                = $this->paid_split_order( 19, $this->payouts( 1000 ) );
		$this->wcfm->rows[19] = array( 7 => array( $this->row( 1, '10.00' ) ) );
		$this->wcfm->maybe_record_vendor_payouts( 19 );

		// A cancelled order keeps its rows, and reopening it restores them as they were.
		$this->wcfm->rows[19] = array( 7 => array( $this->row( 1, '10.00', 'completed' ) ) );
		$this->wcfm->reopen_vendor_payouts( $order );
		$this->wcfm->maybe_record_vendor_payouts( 19 );

		$this->assertCount( 5, $this->wcfm->wcfm->wcfmmp_withdraw->calls );
	}

	public function test_payout_waits_for_the_commission_rows(): void {
		$order = $this->paid_split_order( 13, $this->payouts( 1000 ) );

		$this->wcfm->maybe_record_vendor_payouts( 13 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ) );

		$this->wcfm->rows[13] = array( 7 => array( $this->row( 1, '10.00' ) ) );
		$this->wcfm->retry_vendor_payouts( 13 );

		$this->assertSame( '1', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][3] );
	}

	/** A paid order whose rows WCFM deleted, and writes again when asked to. */
	private function order_without_commissions( int $id, array $payouts ): PagBank_Test_Wcfm_Order {
		$order         = $this->paid_split_order( $id, $payouts );
		$order->status = 'processing';
		$item          = new \PagBank_Test_Order_Item( 100, array( '_vendor_id' => '7' ) );
		$item->id      = 55;

		$order->items['line_item'] = array( 55 => $item );
		$order->update_meta_data( '_wcfmmp_order_processed', 'yes' );

		$this->wcfm->wcfm->wcfmmp_commission->on_process = function ( $order_id ) {
			$this->wcfm->rows[ $order_id ] = array( 7 => array( $this->row( 30, '10.00' ) ) );

			// Hooked on wcfmmp_order_processed.
			$this->wcfm->retry_vendor_payouts( $order_id );
		};

		return $order;
	}

	public function test_lost_commissions_are_written_and_paid_once(): void {
		$order = $this->order_without_commissions( 40, $this->payouts( 1000 ) );

		$this->wcfm->maybe_record_vendor_payouts( 40 );
		$this->wcfm->maybe_record_vendor_payouts( 40 );

		$this->assertSame( array( 40 ), $this->wcfm->wcfm->wcfmmp_commission->processed );
		$this->assertSame( array( array( 55, '_wcfmmp_order_item_processed' ) ), $GLOBALS['pagbank_test_deleted_item_meta'] );
		$this->assertCount( 5, $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( array( 7 => 101 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
		$this->assertSame( array( 30 => 'processing' ), $this->wcfm->wcfm->wcfmmp_ledger->statuses );
	}

	public function test_lost_commissions_are_written_for_an_order_without_split(): void {
		$this->order_without_commissions( 41, array() );

		$this->wcfm->maybe_record_vendor_payouts( 41 );

		$this->assertSame( array( 41 ), $this->wcfm->wcfm->wcfmmp_commission->processed );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls, 'the store still owes the vendor' );
	}

	public function test_an_order_with_only_refunded_or_trashed_commissions_gets_no_new_ones(): void {
		$this->order_without_commissions( 42, $this->payouts( 1000 ) );
		$this->wcfm->hidden_rows[42] = array( 9 );

		$this->wcfm->maybe_record_vendor_payouts( 42 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
	}

	public function test_an_order_whose_commissions_wcfm_never_wrote_is_left_alone(): void {
		$order = $this->order_without_commissions( 43, array() );

		$order->items['line_item'] = array( 55 => new \PagBank_Test_Order_Item( 100 ) );
		$this->wcfm->maybe_record_vendor_payouts( 43 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
	}

	public function test_commissions_wcfm_cannot_write_are_asked_for_once(): void {
		$this->order_without_commissions( 49, $this->payouts( 1000 ) );

		// WCFM says it processed an order even when none of its products has a vendor anymore.
		$this->wcfm->wcfm->wcfmmp_commission->on_process = function ( $order_id ) {
			if ( count( $this->wcfm->wcfm->wcfmmp_commission->processed ) > 5 ) {
				throw new \RuntimeException( 'Endless recursion.' );
			}

			$this->wcfm->retry_vendor_payouts( $order_id );
		};

		$this->wcfm->maybe_record_vendor_payouts( 49 );

		$this->assertSame( array( 49 ), $this->wcfm->wcfm->wcfmmp_commission->processed );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
	}

	public function test_an_order_with_a_deleted_product_is_left_alone(): void {
		$order = $this->order_without_commissions( 50, $this->payouts( 1000 ) );

		$order->items['line_item'][55]->product = false;
		$this->wcfm->maybe_record_vendor_payouts( 50 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
	}

	public function test_an_unpaid_order_gets_no_commissions(): void {
		$order       = $this->order_without_commissions( 44, $this->payouts( 1000 ) );
		$order->paid = false;

		$this->wcfm->recheck_payouts_of_failed_order( 44, 'pending', 'failed' );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
	}

	public function test_commissions_deleted_after_the_payment_are_booked_again(): void {
		$order                = $this->order_without_commissions( 45, $this->payouts( 1000 ) );
		$this->wcfm->rows[45] = array( 7 => array( $this->row( 29, '10.00' ) ) );
		$this->wcfm->maybe_record_vendor_payouts( 45 );
		$this->wcfm->locks = array();

		$this->wcfm->hold_payouts_of_failed_order( 45, 'pending', 'failed' );
		$this->assertSame( array( 'lock' ), $this->wcfm->locks );

		$this->wcfm->rows[45] = array();
		$this->wcfm->recheck_payouts_of_failed_order( 45, 'pending', 'failed' );

		$this->assertSame( array( 'lock', 'unlock' ), array_slice( $this->wcfm->locks, 0, 2 ) );
		$this->assertSame( array( 7 => 102 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
	}

	public function test_payouts_deleted_after_the_payment_are_booked_again_for_the_rows_wcfm_wrote(): void {
		$order                = $this->order_without_commissions( 48, $this->payouts( 1000 ) );
		$this->wcfm->rows[48] = array( 7 => array( $this->row( 29, '10.00' ) ) );
		$this->wcfm->maybe_record_vendor_payouts( 48 );

		$this->wcfm->hold_payouts_of_failed_order( 48, 'pending', 'failed' );
		$this->wcfm->rows[48]         = array( 7 => array( $this->row( 31, '10.00' ) ) );
		$this->wcfm->has_withdrawals = false;
		$this->wcfm->retry_vendor_payouts( 48 );
		$this->assertCount( 5, $this->wcfm->wcfm->wcfmmp_withdraw->calls, 'WCFM is still deleting' );

		$this->wcfm->recheck_payouts_of_failed_order( 48, 'pending', 'failed' );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
		$this->assertSame( array( 7 => 102 ), $order->get_meta( WcfmIntegration::WITHDRAWALS_META ) );
	}

	public function test_a_lock_that_was_not_taken_is_not_released(): void {
		$this->wcfm->is_lock_free = false;

		$this->wcfm->hold_payouts_of_failed_order( 46, 'pending', 'failed' );
		$this->wcfm->recheck_payouts_of_failed_order( 46, 'pending', 'failed' );

		$this->assertSame( array( 'lock' ), $this->wcfm->locks );
	}

	public function test_other_statuses_do_not_hold_the_payouts(): void {
		$this->wcfm->hold_payouts_of_failed_order( 47, 'pending', 'processing' );
		$this->wcfm->recheck_payouts_of_failed_order( 47, 'pending', 'processing' );

		$this->assertSame( array(), $this->wcfm->locks );
	}

	public function test_payout_ignores_rows_wcfm_already_settled(): void {
		$order                = $this->paid_split_order( 14, $this->payouts( 1000 ) );
		$this->wcfm->rows[14] = array(
			7 => array(
				$this->row( 1, '4.00', 'completed' ),
				$this->row( 2, '6.00', 'pending', 1 ),
				$this->row( 3, '10.00' ),
			),
		);

		$this->wcfm->maybe_record_vendor_payouts( 14 );

		$this->assertSame( '3', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][3] );
		$this->assertNotSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ) );
	}

	public function test_payout_tolerates_one_cent_of_rounding_per_row(): void {
		$this->paid_split_order( 15, $this->payouts( 3332 ) );
		$this->wcfm->rows[15] = array( 7 => array( $this->row( 1, '16.67' ), $this->row( 2, '16.67' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 15 );

		$this->assertSame( '1,2', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][3] );
		$this->assertSame( '33.32', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][5], 'the amount that actually moved' );
	}

	public function test_fitted_payout_settles_every_row_and_reports_the_shortfall(): void {
		$order                = $this->paid_split_order( 16, $this->payouts( 7000 ) );
		$this->wcfm->rows[16] = array( 7 => array( $this->row( 1, '50.00' ), $this->row( 2, '40.00' ), $this->row( 3, '20.00' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 16 );

		$call = $this->wcfm->wcfm->wcfmmp_withdraw->calls[0];

		$this->assertSame( '1,2,3', $call[3], 'a row left pending would be withdrawn in full' );
		$this->assertSame( '70.00', $call[5], 'the amount that actually moved' );
		$this->assertCount( 2, $order->notes, 'the split note and the shortfall note' );
		$this->assertStringContainsString( '40,00', $order->notes[1] );
	}

	public function test_cent_rounding_per_row_is_not_reported_as_a_shortfall(): void {
		$order                = $this->paid_split_order( 17, $this->payouts( 8998 ) );
		$this->wcfm->rows[17] = array( 7 => array( $this->row( 1, '45.00' ), $this->row( 2, '45.00' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 17 );

		$this->assertSame( '89.98', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][5] );
		$this->assertCount( 1, $order->notes );
	}

	private function legacy_order( int $id, int $created ): PagBank_Test_Wcfm_Order {
		$GLOBALS['pagbank_test_options'][ WcfmIntegration::SPLIT_META_SINCE_OPTION ] = 2000;
		$GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] = self::VENDOR_A;

		$order               = $this->order( $id, 'pagbank_boleto', true );
		$order->date_created = new \DateTimeImmutable( '@' . $created );
		$order->update_meta_data( '_pagbank_charge_id', 'CHAR_LEGACY' );

		$this->wcfm->wcfm->wcfmmp_commission->gross_sales = array( 7 => 60.0 );

		return $order;
	}

	public function test_orders_split_before_the_upgrade_get_their_payouts_rebuilt(): void {
		$this->legacy_order( 30, 1000 );
		$this->wcfm->rows[30] = array( 7 => array( $this->row( 1, '54.00' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 30 );

		$this->assertSame( '54.00', $this->wcfm->wcfm->wcfmmp_withdraw->calls[0][5] );
	}

	public function test_payouts_of_an_old_renewal_without_commissions_are_not_guessed(): void {
		$order            = $this->legacy_order( 33, 1000 );
		$order->date_paid = new \DateTimeImmutable( '@1500' );
		$order->items     = array( 'line_item' => array( new \PagBank_Test_Order_Item( 100 ) ) );
		$order->update_meta_data( '_subscription_renewal', '50' );
		$this->wcfm->wcfm->wcfmmp_commission->commissions = array( 7 => 54 );

		$this->wcfm->maybe_record_vendor_payouts( 33 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_commission->processed );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ) );
	}

	public function test_orders_the_old_version_already_settled_are_left_alone(): void {
		$this->legacy_order( 31, 1000 );
		$this->wcfm->rows[31] = array( 7 => array( $this->row( 1, '54.00', 'completed' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 31 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
	}

	public function test_orders_created_after_the_upgrade_without_split_are_not_rebuilt(): void {
		$this->legacy_order( 32, 3000 );
		$this->wcfm->rows[32] = array( 7 => array( $this->row( 1, '54.00' ) ) );

		$this->wcfm->maybe_record_vendor_payouts( 32 );

		$this->assertSame( array(), $this->wcfm->wcfm->wcfmmp_withdraw->calls );
	}

	public function test_payout_without_wcfm_marketplace_is_retried_later(): void {
		$order            = $this->paid_split_order( 18, $this->payouts( 1000 ) );
		$this->wcfm->wcfm = null;

		$this->wcfm->maybe_record_vendor_payouts( 18 );

		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::PAYOUTS_RECORDED_META ) );
	}

	public function test_earnings_are_not_estimated_when_a_payment_method_is_charged_to_the_vendor(): void {
		$order = $this->order( 60, 'pagbank_pix', false );

		$this->assertSame( array(), $this->wcfm->estimate_vendor_earnings( $order ) );

		$this->wcfm->wcfm->wcfmmp_withdrawal_options = array( 'transaction_charge_type' => 'percent' );
		$this->assertNull( $this->wcfm->estimate_vendor_earnings( $order ) );
	}

	public function test_refund_of_a_split_order_is_explained_on_the_order(): void {
		$order                                  = $this->paid_split_order( 20, $this->payouts( 1000 ) );
		$GLOBALS['pagbank_test_orders'][21]     = new PagBank_Test_Refund( true );
		$GLOBALS['pagbank_test_orders'][22]     = new PagBank_Test_Refund( false );
		$this->order( 23, 'pagbank_pix', true );

		$this->wcfm->note_split_refund( 20, 22 );
		$this->assertCount( 0, $order->notes, 'manual refund: no money moved' );

		$this->wcfm->note_split_refund( 20, 21 );
		$this->assertCount( 1, $order->notes );

		$this->wcfm->note_split_refund( 23, 21 );
		$this->assertCount( 0, $GLOBALS['pagbank_test_orders'][23]->notes, 'order without a split' );
	}

	public function test_invalid_account_id_is_rejected_before_wcfm_saves_the_form(): void {
		$form = array( 'payment' => array( 'pagbank' => array( 'account_id' => 'nope' ) ) );

		$result = $this->wcfm->validate_vendor_settings( $form, 'vendor_setting_manage' );

		$this->assertTrue( $result['has_error'] );
		$this->assertNotEmpty( $result['message'] );
		$this->assertStringNotContainsString( '"', $result['message'], 'WCFM prints it inside a JSON string' );
	}

	public function test_valid_empty_and_foreign_forms_pass_validation(): void {
		$valid = array( 'payment' => array( 'pagbank' => array( 'account_id' => ' acco_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa ' ) ) );
		$empty = array( 'payment' => array( 'pagbank' => array( 'account_id' => '' ) ) );
		$other = array( 'payment' => array( 'pagbank' => array( 'account_id' => 'nope' ) ) );

		$this->assertArrayNotHasKey( 'has_error', $this->wcfm->validate_vendor_settings( $valid, 'vendor_setting_manage' ) );
		$this->assertArrayNotHasKey( 'has_error', $this->wcfm->validate_vendor_settings( $empty, 'vendor_setting_manage' ) );
		$this->assertArrayNotHasKey( 'has_error', $this->wcfm->validate_vendor_settings( array(), 'vendor_setting_manage' ) );
		$this->assertArrayNotHasKey( 'has_error', $this->wcfm->validate_vendor_settings( $other, 'profile_manage' ) );
		$this->assertSame( 'x', $this->wcfm->validate_vendor_settings( 'x' ) );
	}

	public function test_vendor_settings_save_the_normalised_account_id(): void {
		$this->wcfm->save_vendor_settings( 7, array( 'payment' => array( 'pagbank' => array( 'account_id' => ' acco_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa ' ) ) ) );
		$this->assertSame( self::VENDOR_A, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$this->wcfm->save_vendor_settings( 7, array( 'payment' => array( 'pagbank' => array( 'account_id' => 'garbage' ) ) ) );
		$this->assertSame( self::VENDOR_A, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ], 'invalid values never overwrite' );

		$this->wcfm->save_vendor_settings( 7, array( 'store_name' => 'Shop' ) );
		$this->assertSame( self::VENDOR_A, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ], 'forms without the field leave it alone' );

		$this->wcfm->save_vendor_settings( 7, array( 'payment' => array( 'pagbank' => array( 'account_id' => '' ) ) ) );
		$this->assertArrayNotHasKey( MarketplaceIntegration::ACCOUNT_ID_META, $GLOBALS['pagbank_test_user_meta'][7] );
	}

	public function test_payment_section_renders_the_saved_account_id(): void {
		$GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] = self::VENDOR_A;

		$this->wcfm->payments_settings( 7 );
		$this->wcfm->standalone_payments_settings( 7 );

		$this->assertCount( 1, $GLOBALS['pagbank_test_rendered_templates'], 'WCFM shows its own payment section' );
		$this->assertSame(
			array(
				'user_id'           => 7,
				'account_id'        => self::VENDOR_A,
				'standalone'        => false,
				'connect_available' => false,
			),
			$GLOBALS['pagbank_test_rendered_templates'][0]['args']
		);
	}
}
