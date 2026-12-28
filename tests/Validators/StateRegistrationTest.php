<?php
/**
 * Tests for the state registration validator.
 *
 * @package PagBank_WooCommerce\Tests\Validators
 */

namespace PagBank_WooCommerce\Tests\Validators;

use PagBank_WooCommerce\Validators\StateRegistration;
use PHPUnit\Framework\TestCase;

/**
 * Class StateRegistrationTest.
 */
class StateRegistrationTest extends TestCase {

	/**
	 * The examples of the guides the states publish, at least one per state and
	 * one per length or rule of the states that have several.
	 */
	private const EXAMPLES = array(
		'AC' => array( '01.004.823/001-12' ),
		'AL' => array( '240000048' ),
		'AM' => array( '999999990' ),
		'AP' => array( '030123459' ),
		'BA' => array( '123456-63', '612345-57', '1000003-06' ),
		'CE' => array( '06000001-5' ),
		'DF' => array( '07300001001-09' ),
		'ES' => array( '999999990' ),
		'GO' => array( '10.987.654-7' ),
		'MA' => array( '120000385' ),
		'MG' => array( '062.307.904/0081' ),
		'MS' => array( '280000006' ),
		'MT' => array( '0013000001-9' ),
		'PA' => array( '15-999999-5', '750000023' ),
		'PB' => array( '06000001-5' ),
		'PE' => array( '0321418-40', '18.1.001.0000004-9' ),
		'PI' => array( '012345679' ),
		'PR' => array( '123.45678-50' ),
		'RJ' => array( '99999993' ),
		'RN' => array( '20.040.040-1', '20.0.040.040-0' ),
		'RO' => array( '101.62521-3', '0000000062521-3' ),
		'RR' => array( '24006628-1', '24001755-6', '24003429-0', '24001360-3', '24008266-8', '24007356-2' ),
		'RS' => array( '224/3658792' ),
		'SC' => array( '251.040.852' ),
		'SE' => array( '27123456-3' ),
		'SP' => array( '110.042.490.114' ),
		'TO' => array( '29010227836' ),
	);

	/**
	 * Every state is known, and its examples are valid only as published.
	 */
	public function test_published_examples(): void {
		$this->assertCount( 27, self::EXAMPLES );

		foreach ( self::EXAMPLES as $state => $examples ) {
			foreach ( $examples as $example ) {
				$this->assertTrue( StateRegistration::is_valid( $example, $state ), "$state $example" );

				$wrong = substr( $example, 0, -1 ) . ( ( (int) substr( $example, -1 ) + 1 ) % 10 );

				$this->assertFalse( StateRegistration::is_valid( $wrong, $state ), "$state $wrong" );
				$this->assertFalse( StateRegistration::is_valid( $example . '000000', $state ), "$state length" );
			}
		}
	}

	/**
	 * A registration belongs to one state.
	 */
	public function test_another_state(): void {
		$this->assertFalse( StateRegistration::is_valid( '110042490114', 'RJ' ) );
	}

	/**
	 * What is not a number at all.
	 */
	public function test_refuses_what_is_not_a_registration(): void {
		foreach ( array( '', 'ISENTO', 'P-01100424.3/002', '000000000', '1' ) as $value ) {
			$this->assertFalse( StateRegistration::is_valid( $value, 'SP' ), $value );
			$this->assertFalse( StateRegistration::is_valid( $value, '' ), $value );
		}
	}

	/**
	 * Without a state there is no check digit to calculate.
	 */
	public function test_unknown_state(): void {
		$this->assertTrue( StateRegistration::is_valid( '110042490115', '' ) );
		$this->assertFalse( StateRegistration::is_valid( '110042490115000', '' ) );
	}
}
