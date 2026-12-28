<?php
/**
 * Connect tests.
 *
 * @package PagBank_WooCommerce
 */

use PagBank_WooCommerce\Presentation\Connect;
use PHPUnit\Framework\TestCase;

/**
 * Class ConnectTest.
 */
class ConnectTest extends TestCase {

	/**
	 * Read the connect data stored with the given expiration date.
	 *
	 * @param string $expiration_date Stored expiration date.
	 */
	private function get_data( string $expiration_date ): ?array {
		$GLOBALS['pagbank_test_options'] = array(
			'woocommerce_pagbank_connect_data_sandbox' => array( 'expiration_date' => $expiration_date ),
		);

		$connect  = ( new ReflectionClass( Connect::class ) )->newInstanceWithoutConstructor();
		$property = new ReflectionProperty( Connect::class, 'environment' );
		$property->setAccessible( true );
		$property->setValue( $connect, 'sandbox' );

		return $connect->get_data();
	}

	/**
	 * Tokens stored by earlier releases carry microseconds and a Z suffix.
	 */
	public function test_keeps_a_token_that_is_far_from_expiring(): void {
		$expiration_date = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() + 60 * 86400 );

		$this->assertSame( array( 'expiration_date' => $expiration_date ), $this->get_data( $expiration_date ) );
	}

	/**
	 * An expired token is discarded.
	 */
	public function test_discards_an_expired_token(): void {
		$this->assertNull( $this->get_data( gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );
	}
}
