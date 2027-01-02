<?php
/**
 * Tests for the test cards of the sandbox.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\SandboxCards;
use PHPUnit\Framework\TestCase;

/**
 * Class SandboxCardsTest.
 */
class SandboxCardsTest extends TestCase {

	public function test_production_has_no_test_cards(): void {
		$this->assertNull( SandboxCards::get( 'production', 'CREDIT_CARD', false, false ) );
		$this->assertNull( SandboxCards::get( 'production', 'DEBIT_CARD', true, false ) );
		$this->assertNull( SandboxCards::get( '', 'CREDIT_CARD', false, false ) );
	}

	/**
	 * The cards follow the settings of the gateway, and so does what they do.
	 *
	 * @dataProvider settings_provider
	 *
	 * @param string $card_type Card type.
	 * @param bool   $threeds   Whether the gateway uses 3DS.
	 * @param bool   $allow     Whether the store accepts payments without 3DS authentication.
	 * @param array  $expected  Visa card of each scenario, its note and whether the order is paid.
	 */
	public function test_scenarios( string $card_type, bool $threeds, bool $allow, array $expected ): void {
		$scenarios = SandboxCards::get( 'sandbox', $card_type, $threeds, $allow )['scenarios'];

		$this->assertSame(
			$expected,
			array_map( static fn( array $scenario ): array => array( $scenario['cards'][0]['number'], $scenario['cards'][0]['note'], $scenario['is_paid'] ), $scenarios )
		);
	}

	public function settings_provider(): array {
		$authenticated = array(
			array( '4000000000002701', '2701', true ),
			array( '4000000000002503', '2503', true ),
		);
		$refused       = array_merge(
			$authenticated,
			array(
				array( '4000000000002370', '2370', false ),
				array( '4000000000002925', '2925', false ),
				array( '4000000000002701', "R$\u{00A0}40,01", false ),
			)
		);

		return array(
			'credit without 3DS'            => array( 'CREDIT_CARD', false, false, array( array( '4539620659922097', '2097', true ), array( '4929291898380766', '0766', false ) ) ),
			'credit with 3DS'               => array( 'CREDIT_CARD', true, false, $refused ),
			'credit accepting any with 3DS' => array(
				'CREDIT_CARD',
				true,
				true,
				array_merge(
					$authenticated,
					array(
						array( '4000000000002370', '2370', true ),
						array( '4000000000002925', '2925', true ),
						array( '4929291898380766', '0766', false ),
					)
				),
			),
			'debit'                         => array( 'DEBIT_CARD', true, false, $refused ),
		);
	}
}
