<?php
/**
 * Tests for the mapping between the Blocks fields and the interop meta.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use PagBank_WooCommerce\Presentation\CheckoutFieldsSettings;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Class CheckoutBlocksFieldsTest.
 */
class CheckoutBlocksFieldsTest extends TestCase {

	/**
	 * Customer keys carry no leading underscore; order keys do.
	 */
	public function test_legacy_meta_key(): void {
		$this->assertSame( 'billing_cpf', CheckoutBlocksFields::legacy_meta_key( 'pagbank/cpf', 'billing', false ) );
		$this->assertSame( '_billing_cpf', CheckoutBlocksFields::legacy_meta_key( 'pagbank/cpf', 'billing', true ) );
		$this->assertSame( 'billing_persontype', CheckoutBlocksFields::legacy_meta_key( 'pagbank/persontype', 'billing', false ) );
		$this->assertSame( '_shipping_number', CheckoutBlocksFields::legacy_meta_key( 'pagbank/address-number', 'shipping', true ) );
		$this->assertSame( 'shipping_neighborhood', CheckoutBlocksFields::legacy_meta_key( 'pagbank/neighborhood', 'shipping', false ) );
		$this->assertSame( 'billing_cellphone', CheckoutBlocksFields::legacy_meta_key( 'pagbank/cellphone', 'billing', false ) );
	}

	/**
	 * The company maps to a core prop and the `other` group has no interop meta.
	 */
	public function test_legacy_meta_key_without_interop_meta(): void {
		$this->assertSame( '', CheckoutBlocksFields::legacy_meta_key( 'pagbank/company', 'billing', false ) );
		$this->assertSame( '', CheckoutBlocksFields::legacy_meta_key( 'pagbank/cpf', 'other', false ) );
		$this->assertSame( '', CheckoutBlocksFields::legacy_meta_key( 'acme/field', 'billing', true ) );
	}

	/**
	 * Interop customer keys resolve back to their group and field.
	 */
	public function test_blocks_field_for_legacy_key(): void {
		$this->assertSame(
			array(
				'group' => 'billing',
				'id'    => 'pagbank/cpf',
			),
			CheckoutBlocksFields::blocks_field_for_legacy_key( 'billing_cpf' )
		);

		$this->assertSame(
			array(
				'group' => 'shipping',
				'id'    => 'pagbank/address-number',
			),
			CheckoutBlocksFields::blocks_field_for_legacy_key( 'shipping_number' )
		);
	}

	/**
	 * Core and unknown keys have no field.
	 */
	public function test_blocks_field_for_unknown_legacy_key(): void {
		$this->assertSame( array(), CheckoutBlocksFields::blocks_field_for_legacy_key( 'billing_company' ) );
		$this->assertSame( array(), CheckoutBlocksFields::blocks_field_for_legacy_key( 'billing_first_name' ) );
		$this->assertSame( array(), CheckoutBlocksFields::blocks_field_for_legacy_key( '_billing_cpf' ) );
		$this->assertSame( array(), CheckoutBlocksFields::blocks_field_for_legacy_key( 'cpf' ) );
	}

	/**
	 * Every interop key round-trips through the field it maps to.
	 */
	public function test_mapping_round_trip(): void {
		foreach ( array( 'billing_persontype', 'billing_cpf', 'billing_cnpj', 'billing_number', 'billing_neighborhood', 'billing_cellphone', 'shipping_number', 'shipping_neighborhood' ) as $legacy_key ) {
			$field = CheckoutBlocksFields::blocks_field_for_legacy_key( $legacy_key );

			$this->assertSame( $legacy_key, CheckoutBlocksFields::legacy_meta_key( $field['id'], $field['group'], false ) );
		}
	}

	/**
	 * Matches the meta key WooCommerce stores the fields under.
	 */
	public function test_blocks_meta_key(): void {
		$this->assertSame( '_wc_billing/pagbank/cpf', CheckoutBlocksFields::blocks_meta_key( 'billing', 'pagbank/cpf' ) );
		$this->assertSame( '_wc_shipping/pagbank/neighborhood', CheckoutBlocksFields::blocks_meta_key( 'shipping', 'pagbank/neighborhood' ) );
	}

	/**
	 * The postal code goes right before the street in Brazil, only while it fills
	 * in the address, and never over the place another plugin gave it.
	 *
	 * @dataProvider locale_cases
	 *
	 * @param bool               $has_lookup Whether the lookup is on.
	 * @param array              $brazil     What other plugins set for Brazil.
	 * @param array<string,int>  $expected   The priorities of the address lines.
	 */
	public function test_brazil_locale_priorities( bool $has_lookup, array $brazil, array $expected ): void {
		$GLOBALS['pagbank_test_options'] = array( CheckoutFieldsSettings::OPTION => array( 'postcode_lookup' => $has_lookup ) );

		$others = array( 'US' => array( 'postcode' => array( 'label' => 'ZIP Code' ) ) );
		$fields = ( new ReflectionClass( CheckoutBlocksFields::class ) )->newInstanceWithoutConstructor();
		$locale = $fields->pin_brazil_locale_priorities( $others + array( 'BR' => $brazil ) );

		$GLOBALS['pagbank_test_options'] = array();

		$this->assertSame( $others['US'], $locale['US'] );
		$this->assertSame( $expected, array_map( static fn( string $key ): int => $locale['BR'][ $key ]['priority'], array_combine( array_keys( $expected ), array_keys( $expected ) ) ) );
	}

	/**
	 * Cases of test_brazil_locale_priorities().
	 */
	public static function locale_cases(): array {
		return array(
			'lookup off'                    => array(
				false,
				array(),
				array(
					'postcode'  => 90,
					'address_1' => 50,
					'address_2' => 60,
					'city'      => 70,
					'state'     => 80,
				),
			),
			'lookup on'                     => array(
				true,
				array(),
				array(
					'postcode'  => 50,
					'address_1' => 51,
					'address_2' => 56,
					'city'      => 70,
					'state'     => 80,
				),
			),
			'postal code of another plugin' => array(
				true,
				array( 'postcode' => array( 'priority' => 45 ) ),
				array(
					'postcode'  => 45,
					'address_1' => 51,
				),
			),
			'street of another plugin'      => array(
				true,
				array( 'address_1' => array( 'priority' => 35 ) ),
				array(
					'postcode'  => 34,
					'address_1' => 35,
				),
			),
		);
	}
}
