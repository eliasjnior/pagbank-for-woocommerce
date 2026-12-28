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
	 * @param string     $expiration_date Stored expiration date.
	 * @param array      $extra           Other stored fields.
	 * @param array|null $failure         Recorded refresh failure.
	 */
	private function get_data( string $expiration_date, array $extra = array(), ?array $failure = null ): ?array {
		$GLOBALS['pagbank_test_options'] = array(
			'woocommerce_pagbank_connect_data_sandbox'   => array_merge( array( 'expiration_date' => $expiration_date ), $extra ),
			'woocommerce_pagbank_connect_health_sandbox' => $failure,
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

	/**
	 * While the backoff holds, a token due for refresh keeps working without calling PagBank.
	 */
	public function test_keeps_a_token_due_for_refresh_while_backing_off(): void {
		$expiration_date = gmdate( 'Y-m-d\TH:i:s\Z', time() + 10 * 86400 );
		$extra           = array( 'refresh_token' => 'refresh' );

		$this->assertSame(
			array_merge( array( 'expiration_date' => $expiration_date ), $extra ),
			$this->get_data( $expiration_date, $extra, $this->recent_failure() )
		);
	}

	/**
	 * An expired token whose refresh is backing off leaves the gateways unavailable.
	 */
	public function test_discards_an_expired_token_while_backing_off(): void {
		$this->assertNull(
			$this->get_data( gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ), array( 'refresh_token' => 'refresh' ), $this->recent_failure() )
		);
	}

	/**
	 * An unreadable expiration date counts as expired.
	 */
	public function test_parses_expiration_dates(): void {
		$this->assertSame( 1800000000, Connect::parse_expiration_date( '2027-01-15T08:00:00.000000Z' ) );
		$this->assertSame( 0, Connect::parse_expiration_date( 'not a date' ) );
	}

	/**
	 * A definitive failure recorded a minute ago.
	 */
	private function recent_failure(): array {
		return array(
			'status'         => 'definitive',
			'last_failed_at' => time() - 60,
		);
	}
}
