<?php
/**
 * Tests for the PagBank split payload builder.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_WooCommerce\Marketplace\SplitPayment;
use PHPUnit\Framework\TestCase;

/**
 * Class SplitPaymentTest.
 */
class SplitPaymentTest extends TestCase {

	private const PRIMARY = 'ACCO_11111111-1111-1111-1111-111111111111';
	private const VENDOR_A = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';
	private const VENDOR_B = 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';

	/**
	 * @dataProvider account_id_provider
	 *
	 * @param string $account_id Account id.
	 * @param bool   $valid      Expected validity.
	 */
	public function test_is_valid_account_id( string $account_id, bool $valid ): void {
		$this->assertSame( $valid, SplitPayment::is_valid_account_id( $account_id ) );
	}

	public function account_id_provider(): array {
		return array(
			'uppercase uuid'      => array( self::VENDOR_A, true ),
			'lowercase uuid'      => array( 'ACCO_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', true ),
			'missing prefix'      => array( 'AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA', false ),
			'email'               => array( 'vendor@example.com', false ),
			'truncated uuid'      => array( 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA', false ),
			'surrounding spaces'  => array( ' ' . self::VENDOR_A, false ),
			'empty'               => array( '', false ),
		);
	}

	public function test_normalize_account_id_trims_and_uppercases(): void {
		$this->assertSame( self::VENDOR_A, SplitPayment::normalize_account_id( "  acco_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa \n" ) );
	}

	/**
	 * @dataProvider cents_provider
	 *
	 * @param float $amount   Amount.
	 * @param int   $expected Cents.
	 */
	public function test_to_cents_rounds_floating_point_noise( float $amount, int $expected ): void {
		$this->assertSame( $expected, SplitPayment::to_cents( $amount ) );
	}

	public function cents_provider(): array {
		return array(
			'19.99' => array( 19.99, 1999 ),
			'0.29'  => array( 0.29, 29 ),
			'0.005' => array( 0.005, 1 ),
			'zero'  => array( 0.0, 0 ),
		);
	}

	public function test_build_gives_the_primary_account_the_remainder(): void {
		$splits = SplitPayment::build( self::PRIMARY, 10000, array( self::VENDOR_A => 7000 ) );

		$this->assertSame(
			array(
				'method'    => 'FIXED',
				'receivers' => array(
					array(
						'account' => array( 'id' => self::PRIMARY ),
						'amount'  => array( 'value' => 3000 ),
					),
					array(
						'account' => array( 'id' => self::VENDOR_A ),
						'amount'  => array( 'value' => 7000 ),
					),
				),
			),
			$splits
		);
	}

	public function test_build_receivers_always_add_up_to_the_charge(): void {
		$splits = SplitPayment::build( self::PRIMARY, 10789, array( self::VENDOR_A => 4000, self::VENDOR_B => 3333 ) );

		$this->assertSame( 10789, array_sum( array_column( array_column( $splits['receivers'], 'amount' ), 'value' ) ) );
		$this->assertCount( 3, $splits['receivers'] );
	}

	public function test_build_without_vendor_amounts_has_no_split(): void {
		$this->assertNull( SplitPayment::build( self::PRIMARY, 10000, array() ) );
		$this->assertNull( SplitPayment::build( self::PRIMARY, 10000, array( self::VENDOR_A => 0 ) ) );
		$this->assertNull( SplitPayment::build( self::PRIMARY, 10000, array( '' => 500 ) ) );
	}

	public function test_build_ignores_vendors_paid_into_the_primary_account(): void {
		$this->assertNull( SplitPayment::build( self::PRIMARY, 10000, array( self::PRIMARY => 5000 ) ) );
	}

	public function test_build_refuses_to_leave_the_primary_account_with_nothing(): void {
		$this->assertNull( SplitPayment::build( self::PRIMARY, 10000, array( self::VENDOR_A => 10000 ) ) );
		$this->assertNull( SplitPayment::build( self::PRIMARY, 10000, array( self::VENDOR_A => 12000 ) ) );
	}

	public function test_fit_keeps_shares_that_already_fit(): void {
		$this->assertSame( array( 7 => 4000, 9 => 5000 ), SplitPayment::fit( array( 7 => 4000, 9 => 5000 ), 10000 ) );
	}

	public function test_fit_leaves_one_cent_to_the_primary_account(): void {
		$this->assertSame( array( 7 => 9999 ), SplitPayment::fit( array( 7 => 10000 ), 10000 ) );
	}

	public function test_fit_takes_the_excess_from_the_largest_share_first(): void {
		$fitted = SplitPayment::fit( array( 7 => 3000, 9 => 8000 ), 10000 );

		$this->assertSame( 3000, $fitted[7] );
		$this->assertSame( 6999, $fitted[9] );
	}

	public function test_fit_drops_shares_that_reach_zero(): void {
		$this->assertSame( array( 7 => 1 ), SplitPayment::fit( array( 7 => 500, 9 => 600 ), 2 ) );
		$this->assertSame( array(), SplitPayment::fit( array( 7 => 500 ), 1 ) );
	}

	public function test_fit_drops_non_positive_shares(): void {
		$this->assertSame( array( 7 => 100 ), SplitPayment::fit( array( 7 => 100, 9 => 0, 11 => -50 ), 10000 ) );
	}

	public function test_find_split_id_reads_the_split_link(): void {
		$charge = array(
			'links' => array(
				array(
					'rel'  => 'SELF',
					'href' => 'https://sandbox.api.pagseguro.com/charges/CHAR_1',
				),
				array(
					'rel'  => 'SPLIT',
					'href' => 'https://sandbox.api.pagseguro.com/splits/SPLI_ABC-123',
				),
			),
		);

		$this->assertSame( 'SPLI_ABC-123', SplitPayment::find_split_id( $charge ) );
	}

	public function test_find_split_id_without_split_link(): void {
		$this->assertNull( SplitPayment::find_split_id( array( 'links' => array( array( 'rel' => 'SELF', 'href' => 'https://x/charges/CHAR_1' ) ) ) ) );
		$this->assertNull( SplitPayment::find_split_id( array() ) );
	}

	private function split( array $receivers, string $method = 'FIXED' ): array {
		return array(
			'method'    => $method,
			'receivers' => array_map(
				static fn( $receiver ) => array(
					'account' => array( 'id' => $receiver[0] ),
					'amount'  => array( 'value' => $receiver[1] ),
					'type'    => $receiver[2],
				),
				$receivers
			),
		);
	}

	public function test_sent_amounts_leave_out_the_owner_of_the_charge(): void {
		$split = $this->split(
			array(
				array( 'ACCO_STORE', 299, 'PRIMARY' ),
				array( 'ACCO_A', 1000, 'SECONDARY' ),
				array( 'ACCO_B', 1691, 'SECONDARY' ),
			)
		);

		$this->assertSame(
			array(
				'ACCO_A' => 1000,
				'ACCO_B' => 1691,
			),
			SplitPayment::get_sent_amounts( $split, 2990 )
		);
	}

	public function test_sent_amounts_are_unknown_when_the_split_does_not_explain_the_charge(): void {
		$store  = array( 'ACCO_STORE', 299, 'PRIMARY' );
		$vendor = array( 'ACCO_A', 2691, 'SECONDARY' );

		$this->assertNull( SplitPayment::get_sent_amounts( $this->split( array( $store, $vendor ) ), 3000 ), 'another total' );
		$this->assertNull( SplitPayment::get_sent_amounts( $this->split( array( $store, $vendor ), 'PERCENTAGE' ), 2990 ), 'percentages' );
		$this->assertNull( SplitPayment::get_sent_amounts( $this->split( array( $vendor ) ), 2691 ), 'no owner' );
		$this->assertNull( SplitPayment::get_sent_amounts( array( 'receivers' => 'x' ), 0 ), 'another shape' );
	}
}
