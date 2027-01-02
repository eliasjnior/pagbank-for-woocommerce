<?php
/**
 * Tests for PaymentDetails: what is read from the charges PagBank answered, and to which order it belongs.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\PaymentDetails;
use PagBank_WooCommerce\Presentation\SellerFeeQuote;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class PaymentDetailsTest.
 */
class PaymentDetailsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_orders']       = array();
		$GLOBALS['pagbank_test_stale_orders'] = array();
	}

	/**
	 * First charge of a recorded answer of PagBank.
	 */
	private static function recorded( string $scenario, string $step ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$fixture = json_decode( file_get_contents( dirname( __DIR__, 2 ) . "/dev/pagbank-mock/fixtures/$scenario.json" ), true );

		foreach ( $fixture['exchanges'] as $exchange ) {
			if ( $exchange['step'] === $step ) {
				return $exchange['response']['charges'][0] ?? $exchange['response'];
			}
		}

		self::fail( "$scenario has no step $step" );
	}

	private static function charge( array $overrides = array() ): array {
		return $overrides + array(
			'id'             => 'CHAR_1',
			'status'         => 'PAID',
			'amount'         => array(
				'value'   => 5000,
				'summary' => array( 'refunded' => 0 ),
			),
			'payment_method' => array( 'type' => 'PIX' ),
		);
	}

	private static function order( array $meta = array(), int $id = 10 ): WC_Order {
		$order = new WC_Order( $id, 'pagbank_credit_card', false, $meta );

		$GLOBALS['pagbank_test_orders'][ $id ] = $order;

		return $order;
	}

	/**
	 * @dataProvider installments_step_provider
	 */
	public function test_reads_a_card_with_interest( string $step ): void {
		$details = PaymentDetails::from_charge( self::recorded( 'card-installments', $step ) );

		$this->assertSame( 'PAID', $details['status'] );
		$this->assertSame( 141900, $details['value'] );
		$this->assertSame( 12, $details['installments'] );
		$this->assertSame( 21900, $details['interest'] );
		$this->assertSame( 9, $details['interest_installments'] );
		$this->assertSame( 'visa', $details['brand'] );
		$this->assertSame( '2097', $details['last_digits'] );
		$this->assertSame( '145803', $details['authorization_code'] );
		$this->assertStringStartsWith( 'ORDE_', $details['pagbank_order_id'] );
	}

	public function installments_step_provider(): array {
		return array(
			'answer to the checkout' => array( '12x buyer interest' ),
			'order read again'       => array( '12x buyer interest read' ),
		);
	}

	public function test_interest_free_installments_have_no_interest(): void {
		$details = PaymentDetails::from_charge( self::recorded( 'card-installments', '3x no interest' ) );

		$this->assertSame( 3, $details['installments'] );
		$this->assertArrayNotHasKey( 'interest', $details );
		$this->assertArrayNotHasKey( 'interest_installments', $details );
	}

	public function test_keeps_nothing_sensitive(): void {
		foreach ( array( array( 'card-installments', '12x buyer interest' ), array( 'card-saved', 'store' ), array( 'boleto', 'create' ) ) as $recorded ) {
			$json = wp_json_encode( PaymentDetails::from_charge( self::recorded( ...$recorded ) ) );

			foreach ( array( '453962', 'Cliente Teste', '52998224725', 'CARD_', 'exp_', 'encrypted' ) as $sensitive ) {
				$this->assertStringNotContainsString( $sensitive, $json );
			}
		}
	}

	public function test_reads_a_declined_card(): void {
		$details = PaymentDetails::from_charge( self::recorded( 'card-declined', 'create' ) );

		$this->assertSame( 'DECLINED', $details['status'] );
		$this->assertSame( '10002', $details['decline_code'] );
		$this->assertArrayNotHasKey( 'paid_at', $details );
	}

	public function test_reads_a_refund(): void {
		$charge = self::recorded( 'refund', 'partial refund' );

		$this->assertSame( 40, PaymentDetails::from_charge( $charge )['refunded'] );
	}

	/**
	 * @dataProvider malformed_charge_provider
	 */
	public function test_unknown_values_are_left_out( array $charge ): void {
		$details = PaymentDetails::from_charge( $charge );

		foreach ( array( 'value', 'refunded', 'interest', 'installments', 'last_digits', 'brand' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $details );
		}
	}

	public function malformed_charge_provider(): array {
		return array(
			'empty'       => array( array() ),
			'wrong types' => array(
				array(
					'amount'         => array(
						'value'   => '5000',
						'summary' => array( 'refunded' => -1 ),
						'fees'    => array( 'buyer' => array( 'interest' => array( 'total' => null ) ) ),
					),
					'payment_method' => array(
						'installments' => '3',
						'card'         => array(
							'brand'       => array(),
							'last_digits' => '453962',
						),
					),
				),
			),
			'no method'   => array( array( 'payment_method' => 'PIX' ) ),
		);
	}

	public function test_a_new_charge_replaces_the_previous_one_and_its_quote(): void {
		$order = self::order();

		PaymentDetails::record( $order, self::charge( array( 'status' => 'DECLINED' ) ) );
		$order->meta[ SellerFeeQuote::META ] = array(
			'order_id'  => 10,
			'charge_id' => 'CHAR_1',
			'amount'    => 5000,
			'fee'       => 100,
		);
		PaymentDetails::record( $order, self::charge( array( 'id' => 'CHAR_2' ) ) );

		$this->assertSame( 'CHAR_2', PaymentDetails::get( $order )['charge_id'] );
		$this->assertArrayNotHasKey( 'decline_code', PaymentDetails::get( $order ) );
		$this->assertArrayNotHasKey( SellerFeeQuote::META, $order->meta );
	}

	public function test_a_late_waiting_answer_does_not_undo_the_payment(): void {
		$order = self::order();

		PaymentDetails::record( $order, self::charge() );
		PaymentDetails::record( $order, self::charge( array( 'status' => 'WAITING' ) ) );

		$this->assertSame( 'PAID', PaymentDetails::get( $order )['status'] );
	}

	public function test_writes_on_what_another_request_saved(): void {
		$stale = new WC_Order( 10, 'pagbank_pix' );
		$fresh = self::order( array( '_pagbank_charge_id' => 'CHAR_1' ) );

		PaymentDetails::record( $stale, self::charge() );

		$this->assertSame( array(), $stale->meta );
		$this->assertSame( 'CHAR_1', PaymentDetails::get( $fresh )['charge_id'] );
	}

	public function test_the_card_check_of_a_free_order_is_not_its_payment(): void {
		$order = self::order( array( '_pagbank_card_check_charge_id' => 'CHAR_1' ) );

		PaymentDetails::record( $order, self::charge() );

		$this->assertSame( array(), PaymentDetails::get( $order ) );
	}

	public function test_details_copied_to_another_order_are_ignored(): void {
		$order = self::order();
		PaymentDetails::record( $order, self::charge() );
		$renewal = self::order( $order->meta, 11 );

		$this->assertSame( array(), PaymentDetails::get( $renewal ) );
	}

	public function test_details_of_an_older_charge_are_ignored(): void {
		$order = self::order( array( '_pagbank_charge_id' => 'CHAR_1' ) );
		PaymentDetails::record( $order, self::charge() );

		$order->meta['_pagbank_charge_id'] = 'CHAR_2';

		$this->assertSame( array(), PaymentDetails::get( $order ) );
	}

	public function test_subscriptions_do_not_copy_the_charge(): void {
		$data = array(
			PaymentDetails::META   => array( 'charge_id' => 'CHAR_1' ),
			SellerFeeQuote::META   => array( 'charge_id' => 'CHAR_1' ),
			'_billing_cpf'         => '52998224725',
		);

		$this->assertSame( array( '_billing_cpf' => '52998224725' ), PaymentDetails::get_instance()->exclude_from_copy( $data ) );
		$this->assertNull( PaymentDetails::get_instance()->exclude_from_copy( null ) );
	}
}
