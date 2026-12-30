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
use WC_Order;
use WP_REST_Request;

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

	/**
	 * WooCommerce 9.9 only takes rules that start at the properties of the document, and shows and
	 * requires every field when they are a whole schema.
	 */
	public function test_rules_start_at_the_customer(): void {
		$GLOBALS['pagbank_test_checkout_fields'] = array();
		$GLOBALS['pagbank_test_options']         = array(
			'woocommerce_checkout_company_field' => 'hidden',
			CheckoutFieldsSettings::OPTION       => array( 'groups' => array_fill_keys( array_keys( CheckoutFieldsSettings::GROUPS ), array( 'enabled' => true ) ) ),
		);

		( new ReflectionClass( CheckoutBlocksFields::class ) )->newInstanceWithoutConstructor()->register_additional_checkout_fields();

		$fields                          = $GLOBALS['pagbank_test_checkout_fields'];
		$GLOBALS['pagbank_test_options'] = array();

		$this->assertArrayHasKey( 'pagbank/company', $fields );
		$this->assertArrayHasKey( 'pagbank/ie', $fields );

		foreach ( $fields as $id => $field ) {
			foreach ( array_filter( array( $field['required'], $field['hidden'] ) ) as $rule ) {
				$this->assertSame( array( 'customer' ), array_keys( $rule ), $id );
			}
		}
	}

	/**
	 * What the classic checkout receives replaces only the copies the order has.
	 */
	public function test_update_order_copies(): void {
		$order = new WC_Order(
			1,
			'',
			false,
			array(
				'_billing_cpf'                  => '111.444.777-35',
				'_billing_number'               => '20',
				'_billing_company'              => 'Acme',
				'_wc_billing/pagbank/cpf'       => '529.982.247-25',
				'_wc_billing/pagbank/tax-id'    => '529.982.247-25',
				'_wc_billing/pagbank/company'   => 'Old',
				'_wc_billing/pagbank/cellphone' => '(11) 98765-4321',
			)
		);

		( new CheckoutBlocksFields() )->update_order_copies(
			$order,
			array(
				'billing_cpf'     => '111.444.777-35',
				'billing_number'  => '20',
				'billing_company' => 'Acme',
			)
		);

		$this->assertSame( '111.444.777-35', $order->get_meta( '_wc_billing/pagbank/cpf' ) );
		$this->assertSame( 'Acme', $order->get_meta( '_wc_billing/pagbank/company' ) );
		$this->assertSame( '(11) 98765-4321', $order->get_meta( '_wc_billing/pagbank/cellphone' ) );
		$this->assertFalse( $order->meta_exists( '_wc_billing/pagbank/address-number' ) );
		$this->assertFalse( $order->meta_exists( '_wc_billing/pagbank/tax-id' ) );
	}

	/**
	 * WooCommerce 9.9 empties the hidden fields before the plugin does, and leaves the interop meta as it was.
	 *
	 * @dataProvider foreign_person_types
	 *
	 * @param string $blocks_value What WooCommerce saved for the hidden person type.
	 */
	public function test_a_foreign_order_has_no_person_type( string $blocks_value ): void {
		$GLOBALS['pagbank_test_checkout_fields'] = array( 'pagbank/persontype' => array() );

		$order = new WC_Order(
			1,
			'',
			false,
			array(
				'billing_country'                => 'PT',
				'_billing_persontype'            => '1',
				'_wc_billing/pagbank/persontype' => $blocks_value,
			)
		);

		( new CheckoutBlocksFields() )->clear_hidden_order_fields( $order, new WP_REST_Request( 'POST' ) );

		unset( $GLOBALS['pagbank_test_checkout_fields'] );

		$this->assertSame( '', $order->get_meta( '_billing_persontype' ) );
		$this->assertSame( '', $order->get_meta( '_wc_billing/pagbank/persontype' ) );
	}

	/**
	 * What each WooCommerce saves for a hidden field.
	 */
	public static function foreign_person_types(): array {
		return array(
			'emptied by WooCommerce' => array( '' ),
			'sent as it was'         => array( '1' ),
		);
	}
}
