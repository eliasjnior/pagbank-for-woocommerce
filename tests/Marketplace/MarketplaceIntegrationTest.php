<?php
/**
 * Tests for the behaviour shared by the marketplace integrations.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use Exception;
use PagBank_Test_Order_Item;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Refund;
use WC_Product;

/**
 * Marketplace with fixed answers, so only the shared logic is exercised.
 */
class FakeMarketplace extends MarketplaceIntegration {

	public $vendors_by_product = array();
	public $earnings           = array();
	public $recorded           = array();
	public $vendors            = array( 7, 9 );

	public function is_vendor( int $user_id ): bool {
		return in_array( $user_id, $this->vendors, true );
	}

	public function get_product_vendor_id( int $product_id ): int {
		return $this->vendors_by_product[ $product_id ] ?? 0;
	}

	public function get_vendor_earnings( WC_Order $order ): array {
		return $this->earnings;
	}

	public function get_refund_parts( WC_Order $root, WC_Order $order, WC_Order_Refund $refund, int $cents ): ?array {
		return null;
	}

	public function estimate_vendor_earnings( WC_Order $purchase ): ?array {
		return $this->earnings;
	}

	protected function forget_previous_payouts( WC_Order $order ): bool {
		return true;
	}

	protected function record_vendor_payouts( WC_Order $order, array $payouts ): void {
		$this->recorded[] = array( $order->get_id(), $payouts );
	}
}

/**
 * Class MarketplaceIntegrationTest.
 */
class MarketplaceIntegrationTest extends TestCase {

	private const PRIMARY  = 'ACCO_11111111-1111-1111-1111-111111111111';
	private const VENDOR_A = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';
	private const VENDOR_B = 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';

	/**
	 * @var FakeMarketplace
	 */
	private $marketplace;

	protected function setUp(): void {
		$GLOBALS['pagbank_test_user_meta']      = array(
			7 => array( MarketplaceIntegration::ACCOUNT_ID_META => self::VENDOR_A ),
			9 => array( MarketplaceIntegration::ACCOUNT_ID_META => self::VENDOR_B ),
		);
		$GLOBALS['pagbank_test_orders']         = array();
		$GLOBALS['pagbank_test_stale_orders']   = array();
		$GLOBALS['pagbank_test_renewal_orders'] = array();
		$GLOBALS['pagbank_test_users']          = array( 7 => 'Loja A' );

		$this->marketplace                     = new FakeMarketplace();
		$this->marketplace->vendors_by_product = array(
			100 => 7,
			200 => 9,
			300 => 11,
		);
	}

	private function gateway( string $account_id = self::PRIMARY ): object {
		return (object) array(
			'connect' => new class( $account_id ) {
				private $account_id;

				public function __construct( $account_id ) {
					$this->account_id = $account_id;
				}

				public function get_data() {
					return array( 'account_id' => $this->account_id );
				}
			},
		);
	}

	private function request( int $amount ): array {
		return array(
			'charges' => array(
				array(
					'amount' => array(
						'value'    => $amount,
						'currency' => 'BRL',
					),
				),
			),
		);
	}

	private function order_with_products( array $product_ids, int $id = 1, string $payment_method = 'pagbank_pix', bool $paid = false ): WC_Order {
		$order                       = new WC_Order( $id, $payment_method, $paid );
		$order->items['line_item']   = array_map(
			static function ( $product_id ) {
				return new PagBank_Test_Order_Item( $product_id );
			},
			$product_ids
		);
		$GLOBALS['pagbank_test_orders'][ $id ] = $order;

		return $order;
	}

	public function test_vendor_account_id_is_read_normalized_and_validated(): void {
		$GLOBALS['pagbank_test_user_meta'][13][ MarketplaceIntegration::ACCOUNT_ID_META ] = ' acco_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa ';
		$GLOBALS['pagbank_test_user_meta'][15][ MarketplaceIntegration::ACCOUNT_ID_META ] = 'not-an-account';

		$this->assertSame( self::VENDOR_A, $this->marketplace->get_vendor_account_id( 13 ) );
		$this->assertSame( '', $this->marketplace->get_vendor_account_id( 15 ) );
		$this->assertSame( '', $this->marketplace->get_vendor_account_id( 404 ) );
	}

	public function test_save_vendor_account_id(): void {
		$this->assertTrue( $this->marketplace->save_vendor_account_id( 20, ' acco_bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb' ) );
		$this->assertSame( self::VENDOR_B, $GLOBALS['pagbank_test_user_meta'][20][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$this->assertFalse( $this->marketplace->save_vendor_account_id( 20, 'garbage' ) );
		$this->assertSame( self::VENDOR_B, $GLOBALS['pagbank_test_user_meta'][20][ MarketplaceIntegration::ACCOUNT_ID_META ] );

		$this->assertTrue( $this->marketplace->save_vendor_account_id( 20, '   ' ) );
		$this->assertArrayNotHasKey( MarketplaceIntegration::ACCOUNT_ID_META, $GLOBALS['pagbank_test_user_meta'][20] );
	}

	public function test_products_of_vendors_without_account_are_not_purchasable(): void {
		$this->assertTrue( $this->marketplace->filter_is_purchasable( true, new WC_Product( 100 ) ) );
		$this->assertFalse( $this->marketplace->filter_is_purchasable( true, new WC_Product( 300 ) ) );
		$this->assertTrue( $this->marketplace->filter_is_purchasable( true, new WC_Product( 999 ) ), 'store products stay purchasable' );
		$this->assertFalse( $this->marketplace->filter_is_purchasable( false, new WC_Product( 100 ) ) );
	}

	public function test_variations_use_the_vendor_of_their_parent(): void {
		$this->assertFalse( $this->marketplace->filter_is_purchasable( true, new WC_Product( 301, 300 ) ) );
		$this->assertTrue( $this->marketplace->filter_is_purchasable( true, new WC_Product( 101, 100 ) ) );
	}

	public function test_payment_data_gets_split_and_payouts_are_stored(): void {
		$order                       = $this->order_with_products( array( 100, 200 ) );
		$this->marketplace->earnings = array(
			7 => 40.00,
			9 => 25.555,
		);

		$data = $this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway() );

		$this->assertSame(
			array(
				array( self::PRIMARY, 3444 ),
				array( self::VENDOR_A, 4000 ),
				array( self::VENDOR_B, 2556 ),
			),
			array_map(
				static function ( $receiver ) {
					return array( $receiver['account']['id'], $receiver['amount']['value'] );
				},
				$data['charges'][0]['splits']['receivers']
			)
		);
		$this->assertSame(
			array(
				7 => array(
					'account' => self::VENDOR_A,
					'amount'  => 4000,
				),
				9 => array(
					'account' => self::VENDOR_B,
					'amount'  => 2556,
				),
			),
			$order->get_meta( MarketplaceIntegration::SPLIT_META )
		);
	}

	public function test_vendors_sharing_an_account_get_one_receiver(): void {
		$GLOBALS['pagbank_test_user_meta'][9][ MarketplaceIntegration::ACCOUNT_ID_META ] = self::VENDOR_A;

		$order                       = $this->order_with_products( array( 100, 200 ) );
		$this->marketplace->earnings = array(
			7 => 1.15,
			9 => 0.57,
		);

		$data      = $this->marketplace->filter_payment_data( $this->request( 3990 ), $order, $this->gateway() );
		$receivers = $data['charges'][0]['splits']['receivers'];

		$this->assertCount( 2, $receivers );
		$this->assertSame( self::VENDOR_A, $receivers[1]['account']['id'] );
		$this->assertSame( 172, $receivers[1]['amount']['value'] );
		$this->assertSame( 3990, array_sum( array_column( array_column( $receivers, 'amount' ), 'value' ) ) );
		$this->assertSame( 115, $order->get_meta( MarketplaceIntegration::SPLIT_META )[7]['amount'] );
	}

	public function test_store_only_orders_get_no_split(): void {
		$order = $this->order_with_products( array( 999 ) );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 'stale' ) );

		$data = $this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway() );

		$this->assertArrayNotHasKey( 'splits', $data['charges'][0] );
		$this->assertSame( '', $order->get_meta( MarketplaceIntegration::SPLIT_META ), 'a previous attempt does not leak into this one' );
	}

	public function test_zero_amount_charges_get_no_split(): void {
		$order                       = $this->order_with_products( array( 100 ) );
		$this->marketplace->earnings = array( 7 => 10.0 );

		$data = $this->marketplace->filter_payment_data( $this->request( 0 ), $order, $this->gateway() );

		$this->assertArrayNotHasKey( 'splits', $data['charges'][0] );
	}

	public function test_disconnected_store_gets_no_split(): void {
		$order                       = $this->order_with_products( array( 100 ) );
		$this->marketplace->earnings = array( 7 => 10.0 );

		$data = $this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway( '' ) );

		$this->assertArrayNotHasKey( 'splits', $data['charges'][0] );
	}

	public function test_interest_paid_by_the_buyer_stays_with_the_store(): void {
		$order                       = $this->order_with_products( array( 100 ) );
		$this->marketplace->earnings = array( 7 => 90.0 );

		// R$ 100,00 order charged as R$ 112,34 with buyer-paid installment interest.
		$data = $this->marketplace->filter_payment_data( $this->request( 11234 ), $order, $this->gateway() );

		$this->assertSame( 2234, $data['charges'][0]['splits']['receivers'][0]['amount']['value'] );
		$this->assertSame( 9000, $data['charges'][0]['splits']['receivers'][1]['amount']['value'] );
	}

	public function test_checkout_with_a_vendor_without_account_is_refused(): void {
		$order                       = $this->order_with_products( array( 100, 300 ) );
		$this->marketplace->earnings = array(
			7  => 10.0,
			11 => 10.0,
		);

		$this->expectException( Exception::class );

		$this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway() );
	}

	public function test_renewal_with_a_vendor_without_account_charges_without_their_share(): void {
		$order                                  = $this->order_with_products( array( 100, 300 ), 5 );
		$GLOBALS['pagbank_test_renewal_orders'] = array( 5 );
		$this->marketplace->earnings            = array(
			7  => 10.0,
			11 => 10.0,
		);

		$data = $this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway() );

		$this->assertCount( 2, $data['charges'][0]['splits']['receivers'] );
		$this->assertSame( array( 7 ), array_keys( $order->get_meta( MarketplaceIntegration::SPLIT_META ) ) );
		$this->assertCount( 1, $order->notes );
	}

	public function test_vendor_paid_into_the_store_account_stays_out_of_the_split(): void {
		$GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] = self::PRIMARY;
		$order                       = $this->order_with_products( array( 100 ) );
		$this->marketplace->earnings = array( 7 => 10.0 );

		$data = $this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway() );

		$this->assertArrayNotHasKey( 'splits', $data['charges'][0] );
	}

	public function test_shares_above_the_charge_are_reduced_and_noted(): void {
		$order                       = $this->order_with_products( array( 100 ) );
		$this->marketplace->earnings = array( 7 => 120.0 );

		$data = $this->marketplace->filter_payment_data( $this->request( 10000 ), $order, $this->gateway() );

		$this->assertSame( 1, $data['charges'][0]['splits']['receivers'][0]['amount']['value'] );
		$this->assertSame( 9999, $order->get_meta( MarketplaceIntegration::SPLIT_META )[7]['amount'] );
		$this->assertCount( 1, $order->notes );
	}

	public function test_unsplittable_gateways_are_refused_for_vendor_orders(): void {
		$this->expectException( Exception::class );

		$this->marketplace->refuse_unsplittable_payment_data( array(), $this->order_with_products( array( 999, 100 ) ) );
	}

	public function test_unsplittable_gateways_still_work_for_store_orders(): void {
		$this->assertSame( array( 'x' => 1 ), $this->marketplace->refuse_unsplittable_payment_data( array( 'x' => 1 ), $this->order_with_products( array( 999 ) ) ) );
	}

	public function test_save_split_id_from_the_order_response(): void {
		$order = $this->order_with_products( array( 100 ) );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array() ) );

		$this->marketplace->save_split_id(
			$order,
			array(
				'charges' => array(
					array(
						'links' => array(
							array(
								'rel'  => 'SPLIT',
								'href' => 'https://api.pagseguro.com/splits/SPLI_123',
							),
						),
					),
				),
			)
		);

		$this->assertSame( 'SPLI_123', $order->get_meta( MarketplaceIntegration::SPLIT_ID_META ) );
	}

	public function test_payouts_are_recorded_once_after_payment(): void {
		$payouts = array(
			7 => array(
				'account' => self::VENDOR_A,
				'amount'  => 4000,
			),
		);
		$order   = $this->order_with_products( array( 100 ), 1, 'pagbank_credit_card', true );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, $payouts );

		$this->marketplace->maybe_record_vendor_payouts( 1 );
		$this->marketplace->maybe_record_vendor_payouts( 1 );

		$this->assertSame( array( array( 1, $payouts ) ), $this->marketplace->recorded );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'Loja A #7 (' . self::VENDOR_A . '): R$', $order->notes[0] );
		$this->assertStringContainsString( '40,00', $order->notes[0] );
	}

	/**
	 * The request that waited for the lock had read the order before the other one booked the payouts.
	 */
	public function test_payouts_booked_by_another_request_are_not_recorded_again(): void {
		$order = $this->order_with_products( array( 100 ), 1, 'pagbank_credit_card', true );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 100 ) ) );

		$GLOBALS['pagbank_test_stale_orders'][1] = clone $order;
		$order->update_meta_data( MarketplaceIntegration::PAYOUTS_RECORDED_META, time() );

		$this->marketplace->maybe_record_vendor_payouts( 1 );

		$this->assertSame( array(), $this->marketplace->recorded );
	}

	public function test_a_retried_ledger_write_does_not_repeat_the_note(): void {
		$order = $this->order_with_products( array( 100 ), 1, 'pagbank_pix', true );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'account' => self::VENDOR_A, 'amount' => 100 ) ) );

		$this->marketplace->maybe_record_vendor_payouts( 1 );
		$order->delete_meta_data( MarketplaceIntegration::PAYOUTS_RECORDED_META );
		$this->marketplace->maybe_record_vendor_payouts( 1 );

		$this->assertCount( 2, $this->marketplace->recorded );
		$this->assertCount( 1, $order->notes );
	}

	public function test_payouts_wait_for_the_payment(): void {
		$order = $this->order_with_products( array( 100 ), 1, 'pagbank_boleto', false );
		$order->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'amount' => 1 ) ) );

		$this->marketplace->maybe_record_vendor_payouts( 1 );

		$this->assertSame( array(), $this->marketplace->recorded );
	}

	public function test_payouts_ignore_orders_paid_elsewhere_or_without_split(): void {
		$other = $this->order_with_products( array( 100 ), 1, 'stripe', true );
		$other->update_meta_data( MarketplaceIntegration::SPLIT_META, array( 7 => array( 'amount' => 1 ) ) );
		$this->order_with_products( array( 100 ), 2, 'pagbank_pix', true );

		$this->marketplace->maybe_record_vendor_payouts( 1 );
		$this->marketplace->maybe_record_vendor_payouts( 2 );
		$this->marketplace->maybe_record_vendor_payouts( 404 );

		$this->assertSame( array(), $this->marketplace->recorded );
	}
}
