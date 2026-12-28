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

	public function test_blocks_css_points_each_card_to_its_logo_and_expiry(): void {
		$css = SavedCards::get_blocks_css(
			array(
				4 => array(
					'brand'  => 'visa',
					'last4'  => '2701',
					'holder' => 'Maria',
					'expiry' => '12/30',
				),
				9 => array(
					'brand'  => '',
					'last4'  => '1111',
					'holder' => 'Maria',
					'expiry' => '01/31"}</style>',
				),
			)
		);

		$this->assertStringContainsString( 'saved-tokens-4"]{--pagbank-saved-card:"";--pagbank-saved-card-logo:var(--pagbank-brand-visa);--pagbank-saved-card-expiry:"Valid until 12/30"}', $css );
		$this->assertStringContainsString( 'saved-tokens-9"]{--pagbank-saved-card:"";--pagbank-saved-card-logo:var(--pagbank-brand-generic)', $css );
		$this->assertStringNotContainsString( '<', $css );
	}

	public function test_blocks_css_is_empty_without_cards(): void {
		$this->assertSame( '', SavedCards::get_blocks_css( array() ) );
	}
}
