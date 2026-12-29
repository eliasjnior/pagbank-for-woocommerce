<?php
/**
 * RenewalCorrections tests.
 *
 * @package PagBank_WooCommerce
 */

use PagBank_WooCommerce\Presentation\RenewalCorrections;
use PHPUnit\Framework\TestCase;

/**
 * Class RenewalCorrectionsTest.
 */
class RenewalCorrectionsTest extends TestCase {

	private const REFUSED = array(
		'_billing_persontype'           => '1',
		'_billing_cpf'                  => '529.982.247-25',
		'_wc_billing/pagbank/cpf'       => '529.982.247-25',
		'_wc_billing/pagbank/tax-id'    => '529.982.247-25',
		'_billing_email'                => 'old@example.com',
		'_billing_number'               => '10',
		'_billing_cellphone'            => '(11) 98765-4321',
		'_wc_billing/pagbank/cellphone' => '(11) 98765-4321',
	);

	private const CORRECTED = array(
		'_billing_persontype'           => '1',
		'_billing_cpf'                  => '111.444.777-35',
		'_wc_billing/pagbank/cpf'       => '111.444.777-35',
		'_billing_email'                => 'new@example.com',
		'_billing_number'               => '20',
		'_billing_cellphone'            => '(11) 91234-5678',
		'_wc_billing/pagbank/cellphone' => '(11) 91234-5678',
	);

	/**
	 * Leave nothing for the other tests.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_renewal_orders'] );
	}

	/**
	 * Pay a renewal with corrected data, after PagBank refused some parameters.
	 *
	 * @param string[] $parameters Refused parameters, one attempt each.
	 * @param array    $refused    Data of the subscription.
	 * @param array    $corrected  Data of the order when it is paid.
	 * @param int      $payer      Customer of the order.
	 */
	private function pay( array $parameters, array $refused = self::REFUSED, array $corrected = self::CORRECTED, int $payer = 5 ): WC_Subscription {
		$GLOBALS['pagbank_test_renewal_orders'] = array( 2 );

		$subscription              = new WC_Subscription( 1, '', false, $refused );
		$order                     = new WC_Order( 2, '', false, $refused );
		$subscription->customer_id = 5;
		$order->customer_id        = $payer;

		foreach ( $parameters as $parameter ) {
			RenewalCorrections::remember( $order, array( array( 'parameter_name' => $parameter ) ) );
		}

		$order->meta = $corrected + array_filter( $order->meta, static fn( $key ) => str_starts_with( $key, '_pagbank' ), ARRAY_FILTER_USE_KEY );

		( new RenewalCorrections() )->update_subscription( $subscription, $order );

		return $subscription;
	}

	/**
	 * Only the refused data follows, in both stores.
	 */
	public function test_copies_only_what_was_refused(): void {
		$expected = array(
			'_billing_cpf'            => '111.444.777-35',
			'_wc_billing/pagbank/cpf' => '111.444.777-35',
		) + self::REFUSED;
		unset( $expected['_wc_billing/pagbank/tax-id'] );

		$meta = array_filter( $this->pay( array( 'customer.tax_id' ) )->meta );

		ksort( $expected );
		ksort( $meta );
		$this->assertSame( $expected, $meta );
	}

	/**
	 * A second refusal does not make the correction of the first one be forgotten.
	 */
	public function test_copies_what_every_attempt_refused(): void {
		$subscription = $this->pay( array( 'customer.tax_id', 'customer.email' ) );

		$this->assertSame( '111.444.777-35', $subscription->get_meta( '_billing_cpf' ) );
		$this->assertSame( 'new@example.com', $subscription->get_billing_email() );
		$this->assertSame( '10', $subscription->get_meta( '_billing_number' ) );
	}

	/**
	 * Nothing follows without a refusal, such as after a declined card, nor from who does not own the subscription.
	 */
	public function test_leaves_the_subscription_alone(): void {
		foreach ( array( $this->pay( array() ), $this->pay( array( 'items[0].name' ) ), $this->pay( array( 'customer.tax_id' ), self::REFUSED, self::CORRECTED, 6 ) ) as $subscription ) {
			$this->assertSame( self::REFUSED, $subscription->meta );
			$this->assertSame( 0, $subscription->saved );
		}
	}

	/**
	 * A refused address moves whole, with the billing one only when PagBank got it from there.
	 */
	public function test_copies_the_address_that_was_sent(): void {
		$address  = static fn( string $group, string $number ) => array(
			"_{$group}_address_1" => 'Rua ' . $number,
			"_{$group}_postcode"  => '01310-100',
			"_{$group}_number"    => $number,
		);
		$old      = $address( 'billing', '1' ) + $address( 'shipping', '2' );
		$new      = $address( 'billing', '3' ) + $address( 'shipping', '4' );
		$numbers  = static fn( WC_Order $order ) => array( $order->get_meta( '_billing_number' ), $order->get_meta( '_shipping_number' ), $order->get_billing_address_1(), $order->get_shipping_address_1() );
		$sent     = array( 'shipping.address.number' );
		$no_field = array_diff_key( $old, array( '_shipping_number' => true ) );

		$this->assertSame( array( '1', '4', 'Rua 1', 'Rua 4' ), $numbers( $this->pay( $sent, $old, $new ) ) );
		$this->assertSame( array( '3', '4', 'Rua 3', 'Rua 4' ), $numbers( $this->pay( $sent, $no_field, $new ) ) );
		$this->assertSame( array( '3', '2', 'Rua 3', 'Rua 2' ), $numbers( $this->pay( array( 'charges[0].payment_method.boleto.holder.address.number' ), $old, $new ) ) );
	}

	/**
	 * Orders that are not renewals record nothing, and nothing recorded is copied between orders and subscriptions.
	 */
	public function test_keeps_the_record_on_the_renewal(): void {
		$order = new WC_Order( 3 );

		RenewalCorrections::remember( $order, array( array( 'parameter_name' => 'customer.tax_id' ) ) );
		$this->assertSame( array(), $order->meta );

		$data = array(
			'_billing_cpf'                  => '529.982.247-25',
			'_pagbank_refused_fields'       => array( 'document' ),
			'_pagbank_renewal_refused_data' => array( 'document' ),
		);

		$this->assertSame( array( '_billing_cpf' => '529.982.247-25' ), ( new RenewalCorrections() )->leave_out_refused_fields( $data ) );
	}
}
