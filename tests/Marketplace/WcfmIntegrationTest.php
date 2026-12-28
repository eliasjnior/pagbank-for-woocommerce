<?php
/**
 * Tests for the WCFM split amounts.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_WooCommerce\Marketplace\WcfmIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Class WcfmIntegrationTest.
 */
class WcfmIntegrationTest extends TestCase {

	/**
	 * Sum the receivers' amounts.
	 *
	 * @param array $splits Splits returned by build_splits().
	 */
	private function sum_receivers( array $splits ): int {
		return array_sum( array_column( array_column( $splits['receivers'], 'amount' ), 'value' ) );
	}

	/**
	 * Rounded commissions, with the main account taking the rest of the rounded total.
	 */
	public function test_build_splits_rounds_commissions_and_adds_up_to_the_total(): void {
		$splits = WcfmIntegration::build_splits(
			array(
				array(
					'account_id' => 'ACCO_VENDOR_A',
					'amount'     => 9.95,
				),
				array(
					'account_id' => 'ACCO_VENDOR_B',
					'amount'     => 4.35,
				),
			),
			19.99,
			'ACCO_MAIN'
		);

		$this->assertSame( 'FIXED', $splits['method'] );
		$this->assertSame(
			array(
				'ACCO_VENDOR_A' => 995,
				'ACCO_VENDOR_B' => 435,
				'ACCO_MAIN'     => 569,
			),
			array_combine(
				array_column( array_column( $splits['receivers'], 'account' ), 'id' ),
				array_column( array_column( $splits['receivers'], 'amount' ), 'value' )
			)
		);
		$this->assertSame( 1999, $this->sum_receivers( $splits ) );
	}

	/**
	 * Commissions with sub-cent parts round on their own; the main account absorbs the drift.
	 */
	public function test_build_splits_absorbs_rounding_drift_in_the_main_account(): void {
		$splits = WcfmIntegration::build_splits(
			array(
				array(
					'account_id' => 'ACCO_VENDOR_A',
					'amount'     => 3.335,
				),
				array(
					'account_id' => 'ACCO_VENDOR_B',
					'amount'     => 3.335,
				),
				array(
					'account_id' => 'ACCO_VENDOR_C',
					'amount'     => 3.335,
				),
			),
			10.00,
			'ACCO_MAIN'
		);

		$this->assertSame( 1000, $this->sum_receivers( $splits ) );
	}

	/**
	 * Commissions to the same account are merged into one receiver.
	 */
	public function test_build_splits_merges_receivers_of_the_same_account(): void {
		$splits = WcfmIntegration::build_splits(
			array(
				array(
					'account_id' => 'ACCO_VENDOR_A',
					'amount'     => 1.15,
				),
				array(
					'account_id' => 'ACCO_VENDOR_A',
					'amount'     => 0.57,
				),
			),
			39.90,
			'ACCO_MAIN'
		);

		$this->assertCount( 2, $splits['receivers'] );
		$this->assertSame( 172, $splits['receivers'][0]['amount']['value'] );
		$this->assertSame( 3990, $this->sum_receivers( $splits ) );
	}

	/**
	 * No commission means no split.
	 */
	public function test_build_splits_returns_null_without_commission(): void {
		$this->assertNull(
			WcfmIntegration::build_splits(
				array(
					array(
						'account_id' => 'ACCO_VENDOR_A',
						'amount'     => 0.0,
					),
				),
				19.99,
				'ACCO_MAIN'
			)
		);
	}
}
