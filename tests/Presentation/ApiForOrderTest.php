<?php
/**
 * Tests for the environment the refund of an order is sent to.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class ApiForOrderTest.
 */
class ApiForOrderTest extends TestCase {

	private const PRODUCTION = 'https://api.pagseguro.com/';
	private const SANDBOX    = 'https://sandbox.api.pagseguro.com/';

	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_orders'], $GLOBALS['pagbank_test_http_requests'], $GLOBALS['pagbank_test_http_responses'] );
	}

	/**
	 * @dataProvider environment_provider
	 */
	public function test_the_environment_of_the_order_wins( string $gateway, $order_environment, string $expected ): void {
		$order = new WC_Order( 1, '', true, array( '_pagbank_environment' => $order_environment ) );

		$this->assertSame( $expected, ( new Api( $gateway ) )->for_order( $order )->get_api_url() );
	}

	public function environment_provider(): array {
		return array(
			'gateway moved to the sandbox'  => array( 'sandbox', 'production', self::PRODUCTION ),
			'gateway moved to production'   => array( 'production', 'sandbox', self::SANDBOX ),
			'same environment'              => array( 'production', 'production', self::PRODUCTION ),
			'order without the environment' => array( 'sandbox', '', self::SANDBOX ),
			'unknown environment'           => array( 'production', 'staging', self::PRODUCTION ),
		);
	}

	public function test_a_sub_order_uses_the_environment_of_its_parent(): void {
		$GLOBALS['pagbank_test_orders'] = array( 10 => new WC_Order( 10, '', true, array( '_pagbank_environment' => 'production' ) ) );

		$order            = new WC_Order( 11 );
		$order->parent_id = 10;

		$this->assertSame( self::PRODUCTION, ( new Api( 'sandbox' ) )->for_order( $order )->get_api_url() );
	}

	public function test_a_refund_goes_to_the_environment_of_the_order(): void {
		$GLOBALS['pagbank_test_http_requests']  = array();
		$GLOBALS['pagbank_test_http_responses'] = array(
			array( 201, '{"id":"CHAR_1","status":"CANCELED","amount":{"value":5000,"summary":{"refunded":5000}}}' ),
		);

		$meta  = array(
			'_pagbank_environment' => 'production',
			'_pagbank_charge_id'   => 'CHAR_1',
		);
		$order = new WC_Order( 1, 'pagbank_checkout', true, $meta );

		$this->assertTrue( ApiHelpers::process_order_refund( new Api( 'sandbox' ), $order, 50.0 ) );
		$this->assertSame( self::PRODUCTION . 'charges/CHAR_1/cancel', $GLOBALS['pagbank_test_http_requests'][0][0] );
	}
}
