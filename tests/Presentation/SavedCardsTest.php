<?php
/**
 * Tests for how saved cards are listed.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\SavedCards;
use PHPUnit\Framework\TestCase;

/**
 * Class SavedCardsTest.
 */
class SavedCardsTest extends TestCase {

	/**
	 * @dataProvider brand_provider
	 */
	public function test_brands_with_a_logo( string $card_type, string $expected ): void {
		$this->assertSame( $expected, SavedCards::get_brand( $card_type ) );
	}

	public function brand_provider(): array {
		return array(
			'as PagBank sends'  => array( 'mastercard', 'mastercard' ),
			'capitalized'       => array( 'Visa', 'visa' ),
			'written out'       => array( 'American Express', 'amex' ),
			'brand without art' => array( 'cabal', '' ),
			'empty'             => array( '', '' ),
		);
	}
}
