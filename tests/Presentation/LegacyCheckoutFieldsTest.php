<?php
/**
 * Tests for the native classic-checkout fields (detection and field insertion).
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\LegacyCheckoutFields;
use PHPUnit\Framework\TestCase;

/**
 * Class LegacyCheckoutFieldsTest.
 */
class LegacyCheckoutFieldsTest extends TestCase {

	/**
	 * Brazilian Market `person_type` = 0 (or missing) means the CPF/CNPJ
	 * fields are disabled; any other value enables them.
	 */
	public function test_brazilian_market_document_fields_detection(): void {
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_document_fields( array( 'person_type' => 0 ) ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_document_fields( array( 'person_type' => '0' ) ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_document_fields( array() ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_document_fields( false ) );

		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_document_fields( array( 'person_type' => 1 ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_document_fields( array( 'person_type' => '1' ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_document_fields( array( 'person_type' => 2 ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_document_fields( array( 'person_type' => 3 ) ) );
	}

	/**
	 * Brazilian Market `cell_phone` semantics: '1' = separate optional field,
	 * '2' = separate required field, '-1' = phone relabeled as cellphone
	 * (role covered), '0'/unset/other = disabled.
	 */
	public function test_brazilian_market_cellphone_field_detection(): void {
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array() ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => '' ) ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => '0' ) ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => 'yes' ) ) );
		$this->assertFalse( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( false ) );

		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => 1 ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => '1' ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => '2' ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => '-1' ) ) );
		$this->assertTrue( LegacyCheckoutFields::brazilian_market_provides_cellphone_field( array( 'cell_phone' => -1 ) ) );
	}

	/**
	 * LinkNacional person type option: 'none' disables the fields; any other
	 * value (physical, legal, both) enables them.
	 */
	public function test_linknacional_document_fields_detection(): void {
		$this->assertFalse( LegacyCheckoutFields::linknacional_document_fields_enabled( 'none' ) );

		$this->assertTrue( LegacyCheckoutFields::linknacional_document_fields_enabled( 'physical' ) );
		$this->assertTrue( LegacyCheckoutFields::linknacional_document_fields_enabled( 'legal' ) );
		$this->assertTrue( LegacyCheckoutFields::linknacional_document_fields_enabled( 'both' ) );
	}

	/**
	 * When no external plugin provides any group, the person type selector,
	 * CPF, CNPJ, number, neighborhood and cellphone fields are inserted with
	 * the expected keys, priorities and classes.
	 */
	public function test_insert_billing_fields_adds_all_fields(): void {
		$provides = array(
			'document'     => false,
			'number'       => false,
			'neighborhood' => false,
			'cellphone'    => false,
		);

		$fields = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true );

		$this->assertArrayHasKey( 'billing_persontype', $fields );
		$this->assertArrayHasKey( 'billing_cpf', $fields );
		$this->assertArrayHasKey( 'billing_cnpj', $fields );
		$this->assertArrayHasKey( 'billing_number', $fields );
		$this->assertArrayHasKey( 'billing_neighborhood', $fields );
		$this->assertArrayHasKey( 'billing_cellphone', $fields );

		$this->assertSame( 41, $fields['billing_persontype']['priority'] );
		$this->assertSame( 42, $fields['billing_cpf']['priority'] );
		$this->assertSame( 43, $fields['billing_cnpj']['priority'] );
		$this->assertSame( 55, $fields['billing_number']['priority'] );
		$this->assertSame( 56, $fields['billing_neighborhood']['priority'] );
		$this->assertSame( 99, $fields['billing_cellphone']['priority'] );

		// The selector follows the interop convention: '1' = CPF, '2' = CNPJ.
		// (PHP casts numeric string array keys to int.)
		$this->assertSame( 'select', $fields['billing_persontype']['type'] );
		$this->assertSame( '1', $fields['billing_persontype']['default'] );
		$this->assertSame( array( 1, 2 ), array_keys( $fields['billing_persontype']['options'] ) );
		$this->assertTrue( $fields['billing_persontype']['required'] );

		// CPF/CNPJ requiredness depends on the selected person type, so the
		// core required flag stays off (enforced in validation instead).
		$this->assertFalse( $fields['billing_cpf']['required'] );
		$this->assertFalse( $fields['billing_cnpj']['required'] );

		$this->assertContains( 'person-type-field', $fields['billing_cpf']['class'] );
		$this->assertContains( 'person-type-field', $fields['billing_cnpj']['class'] );
		$this->assertContains( 'form-row-first', $fields['billing_number']['class'] );
		$this->assertContains( 'form-row-last', $fields['billing_neighborhood']['class'] );
	}

	/**
	 * When the person type selector is inserted and the core company field
	 * exists, it is relabeled as Razão Social next to the CNPJ field.
	 */
	public function test_insert_billing_fields_adjusts_company_field(): void {
		$provides = array(
			'document'     => false,
			'number'       => true,
			'neighborhood' => true,
			'cellphone'    => true,
		);

		$existing = array(
			'billing_company' => array(
				'label'    => 'Company name',
				'class'    => array( 'form-row-wide' ),
				'required' => false,
				'priority' => 30,
			),
		);

		$fields = LegacyCheckoutFields::insert_billing_fields( $existing, $provides, true );

		$this->assertSame( 'Legal name', $fields['billing_company']['label'] );
		$this->assertSame( 44, $fields['billing_company']['priority'] );
		$this->assertContains( 'person-type-field', $fields['billing_company']['class'] );
		$this->assertFalse( $fields['billing_company']['required'] );
	}

	/**
	 * The company field is created when missing (store hides the company
	 * field in the WooCommerce settings), since legal persons must provide
	 * the Razão Social.
	 */
	public function test_insert_billing_fields_creates_company_field_when_missing(): void {
		$provides = array(
			'document'     => false,
			'number'       => true,
			'neighborhood' => true,
			'cellphone'    => true,
		);

		$fields = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true );

		$this->assertArrayHasKey( 'billing_company', $fields );
		$this->assertSame( 'Legal name', $fields['billing_company']['label'] );
		$this->assertSame( 44, $fields['billing_company']['priority'] );
		$this->assertContains( 'person-type-field', $fields['billing_company']['class'] );
		$this->assertFalse( $fields['billing_company']['required'] );
	}

	/**
	 * The company field is NOT touched when the document group is provided
	 * externally or when another plugin already added the person type field.
	 */
	public function test_insert_billing_fields_leaves_company_field_alone(): void {
		$company = array(
			'label'    => 'Company name',
			'priority' => 30,
		);

		// Document group provided externally.
		$fields = LegacyCheckoutFields::insert_billing_fields(
			array( 'billing_company' => $company ),
			array(
				'document'     => true,
				'number'       => true,
				'neighborhood' => true,
				'cellphone'    => true,
			),
			true
		);
		$this->assertSame( $company, $fields['billing_company'] );

		// Person type field already present (unknown third-party plugin).
		$fields = LegacyCheckoutFields::insert_billing_fields(
			array(
				'billing_company'    => $company,
				'billing_persontype' => array( 'label' => 'Custom' ),
			),
			array(
				'document'     => false,
				'number'       => true,
				'neighborhood' => true,
				'cellphone'    => true,
			),
			true
		);
		$this->assertSame( $company, $fields['billing_company'] );
	}

	/**
	 * The `required` flag follows the country detection.
	 */
	public function test_insert_billing_fields_respects_required_flag(): void {
		$provides = array(
			'document'     => false,
			'number'       => false,
			'neighborhood' => false,
			'cellphone'    => false,
		);

		$fields = LegacyCheckoutFields::insert_billing_fields( array(), $provides, false );

		$this->assertFalse( $fields['billing_persontype']['required'] );
		$this->assertFalse( $fields['billing_number']['required'] );
	}

	/**
	 * Field groups provided by an external plugin are skipped, while the
	 * remaining groups are still inserted.
	 */
	public function test_insert_billing_fields_skips_provided_groups(): void {
		$provides = array(
			'document'     => true,
			'number'       => true,
			'neighborhood' => true,
			'cellphone'    => false,
		);

		$fields = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true );

		$this->assertArrayNotHasKey( 'billing_persontype', $fields );
		$this->assertArrayNotHasKey( 'billing_cpf', $fields );
		$this->assertArrayNotHasKey( 'billing_cnpj', $fields );
		$this->assertArrayNotHasKey( 'billing_number', $fields );
		$this->assertArrayNotHasKey( 'billing_neighborhood', $fields );
		$this->assertArrayHasKey( 'billing_cellphone', $fields );
	}

	/**
	 * Nothing is inserted when every group is provided externally.
	 */
	public function test_insert_billing_fields_adds_nothing_when_all_provided(): void {
		$provides = array(
			'document'     => true,
			'number'       => true,
			'neighborhood' => true,
			'cellphone'    => true,
		);

		$existing = array(
			'billing_first_name' => array( 'label' => 'First name' ),
		);

		$this->assertSame( $existing, LegacyCheckoutFields::insert_billing_fields( $existing, $provides, true ) );
	}

	/**
	 * Fields already present in the array are never overwritten (duplicate
	 * hardening against unknown third-party plugins).
	 */
	public function test_insert_billing_fields_never_overwrites_existing_fields(): void {
		$provides = array(
			'document'     => false,
			'number'       => false,
			'neighborhood' => false,
			'cellphone'    => false,
		);

		$existing_number = array(
			'label'    => 'Custom number',
			'priority' => 99,
		);

		$fields = LegacyCheckoutFields::insert_billing_fields(
			array( 'billing_number' => $existing_number ),
			$provides,
			true
		);

		$this->assertSame( $existing_number, $fields['billing_number'] );
		$this->assertArrayHasKey( 'billing_persontype', $fields );
	}

	/**
	 * Shipping fields are inserted only when no external plugin provides the
	 * address fields, and never overwrite existing entries.
	 */
	public function test_insert_shipping_fields(): void {
		$fields = LegacyCheckoutFields::insert_shipping_fields( array(), self::shipping_provides( false ), true );

		$this->assertArrayHasKey( 'shipping_number', $fields );
		$this->assertArrayHasKey( 'shipping_neighborhood', $fields );
		$this->assertSame( 55, $fields['shipping_number']['priority'] );
		$this->assertSame( 56, $fields['shipping_neighborhood']['priority'] );

		$this->assertSame( array(), LegacyCheckoutFields::insert_shipping_fields( array(), self::shipping_provides( true ), true ) );

		$existing = array( 'shipping_number' => array( 'label' => 'Custom' ) );
		$result   = LegacyCheckoutFields::insert_shipping_fields( $existing, self::shipping_provides( false ), true );
		$this->assertSame( $existing['shipping_number'], $result['shipping_number'] );
	}

	/**
	 * Individuals keep only the CPF: a partially typed CNPJ (and the Razão
	 * Social) left behind by the person type toggle is dropped.
	 */
	public function test_clear_document_posted_data_individual(): void {
		$data = LegacyCheckoutFields::clear_document_posted_data(
			array(
				'billing_persontype' => '1',
				'billing_cpf'        => '062.556.385-96',
				'billing_cnpj'       => '06.2',
				'billing_company'    => 'Cycle Labs',
			)
		);

		$this->assertSame( '062.556.385-96', $data['billing_cpf'] );
		$this->assertSame( '', $data['billing_cnpj'] );
		$this->assertSame( '', $data['billing_company'] );
	}

	/**
	 * Legal persons keep the CNPJ and Razão Social, never the CPF.
	 */
	public function test_clear_document_posted_data_legal_person(): void {
		$data = LegacyCheckoutFields::clear_document_posted_data(
			array(
				'billing_persontype' => '2',
				'billing_cpf'        => '062.5',
				'billing_cnpj'       => '12.345.678/0001-95',
				'billing_company'    => 'Cycle Labs',
			)
		);

		$this->assertSame( '', $data['billing_cpf'] );
		$this->assertSame( '12.345.678/0001-95', $data['billing_cnpj'] );
		$this->assertSame( 'Cycle Labs', $data['billing_company'] );
	}

	/**
	 * A missing person type defaults to individual, like the validation.
	 */
	public function test_clear_document_posted_data_defaults_to_individual(): void {
		$data = LegacyCheckoutFields::clear_document_posted_data(
			array(
				'billing_cpf'  => '062.556.385-96',
				'billing_cnpj' => '06.2',
			)
		);

		$this->assertSame( '062.556.385-96', $data['billing_cpf'] );
		$this->assertSame( '', $data['billing_cnpj'] );
	}

	/**
	 * LinkNacional gates the number and neighborhood fields behind settings that
	 * default to 'no', so its mere presence must not suppress ours: that gap is
	 * how an address could reach PagBank without a number.
	 *
	 * @dataProvider linknacional_provides_provider
	 */
	public function test_resolve_provides_for_linknacional( array $state, array $expected ): void {
		$this->assertSame( $expected, self::original_groups( LegacyCheckoutFields::resolve_provides( $state ) ) );
	}

	public function linknacional_provides_provider(): array {
		$base = array(
			'brazilian_market'          => false,
			'brazilian_market_settings' => null,
			'linknacional'              => true,
		);

		return array(
			'defaults: only the cellphone role is covered'       => array(
				$base + array(
					'linknacional_person_type'  => 'none',
					'linknacional_number'       => 'no',
					'linknacional_neighborhood' => 'no',
				),
				array(
					'document'     => false,
					'number'       => false,
					'neighborhood' => false,
					'cellphone'    => true,
				),
			),
			'person type on, address options off'               => array(
				$base + array(
					'linknacional_person_type'  => 'both',
					'linknacional_number'       => 'no',
					'linknacional_neighborhood' => 'no',
				),
				array(
					'document'     => true,
					'number'       => false,
					'neighborhood' => false,
					'cellphone'    => true,
				),
			),
			'number on, neighborhood off'                       => array(
				$base + array(
					'linknacional_person_type'  => 'none',
					'linknacional_number'       => 'yes',
					'linknacional_neighborhood' => 'no',
				),
				array(
					'document'     => false,
					'number'       => true,
					'neighborhood' => false,
					'cellphone'    => true,
				),
			),
			'everything on'                                     => array(
				$base + array(
					'linknacional_person_type'  => 'physical',
					'linknacional_number'       => 'yes',
					'linknacional_neighborhood' => 'yes',
				),
				array(
					'document'     => true,
					'number'       => true,
					'neighborhood' => true,
					'cellphone'    => true,
				),
			),
			'inactive plugin covers nothing'                    => array(
				array(
					'brazilian_market'          => false,
					'brazilian_market_settings' => null,
					'linknacional'              => false,
					'linknacional_person_type'  => 'both',
					'linknacional_number'       => 'yes',
					'linknacional_neighborhood' => 'yes',
				),
				array(
					'document'     => false,
					'number'       => false,
					'neighborhood' => false,
					'cellphone'    => false,
				),
			),
		);
	}

	/**
	 * Brazilian Market has no Blocks fields, so there it covers nothing, not even
	 * next to LinkNacional, which does.
	 */
	public function test_resolve_blocks_provides_ignores_brazilian_market(): void {
		$state = array(
			'brazilian_market'          => true,
			'brazilian_market_settings' => array(
				'person_type' => 1,
				'cell_phone'  => '1',
			),
			'linknacional'              => false,
			'linknacional_person_type'  => 'both',
			'linknacional_number'       => 'yes',
			'linknacional_neighborhood' => 'no',
		);

		$this->assertSame(
			array(
				'document'     => false,
				'number'       => false,
				'neighborhood' => false,
				'cellphone'    => false,
			),
			self::original_groups( LegacyCheckoutFields::resolve_blocks_provides( $state ) )
		);

		$state['linknacional'] = true;

		$this->assertSame(
			array(
				'document'     => true,
				'number'       => true,
				'neighborhood' => false,
				'cellphone'    => true,
			),
			self::original_groups( LegacyCheckoutFields::resolve_blocks_provides( $state ) )
		);
	}

	/**
	 * Brazilian Market adds the number and neighborhood unconditionally, while
	 * the document and cellphone groups follow its own settings.
	 */
	public function test_resolve_provides_for_brazilian_market(): void {
		$state = array(
			'brazilian_market'          => true,
			'brazilian_market_settings' => array(
				'person_type' => 0,
				'cell_phone'  => '0',
			),
			'linknacional'              => false,
		);

		$this->assertSame(
			array(
				'document'     => false,
				'number'       => true,
				'neighborhood' => true,
				'cellphone'    => false,
			),
			self::original_groups( LegacyCheckoutFields::resolve_provides( $state ) )
		);

		$state['brazilian_market_settings'] = array(
			'person_type' => 1,
			'cell_phone'  => '-1',
		);

		$this->assertSame(
			array(
				'document'     => true,
				'number'       => true,
				'neighborhood' => true,
				'cellphone'    => true,
			),
			self::original_groups( LegacyCheckoutFields::resolve_provides( $state ) )
		);
	}

	/**
	 * The number and neighborhood are inserted independently, so a plugin that
	 * only covers one of them still leaves the other to us.
	 */
	public function test_insert_billing_fields_splits_address_groups(): void {
		$fields = LegacyCheckoutFields::insert_billing_fields(
			array(),
			array(
				'document'     => true,
				'number'       => true,
				'neighborhood' => false,
				'cellphone'    => true,
			),
			true
		);

		$this->assertArrayNotHasKey( 'billing_number', $fields );
		$this->assertArrayHasKey( 'billing_neighborhood', $fields );
	}

	/**
	 * Same split on the shipping side.
	 */
	public function test_insert_shipping_fields_splits_address_groups(): void {
		$fields = LegacyCheckoutFields::insert_shipping_fields(
			array(),
			array(
				'number'       => false,
				'neighborhood' => true,
			),
			true
		);

		$this->assertArrayHasKey( 'shipping_number', $fields );
		$this->assertArrayNotHasKey( 'shipping_neighborhood', $fields );
	}

	/**
	 * With the postal code first, the complement goes between the number and the
	 * neighborhood, which no longer share a row.
	 *
	 * @dataProvider address_line_cases
	 *
	 * @param bool   $postcode_first Whether the postal code comes before the street.
	 * @param bool   $has_address_2  Whether the store shows the complement.
	 * @param string $third_party    The group another plugin provides, if any.
	 * @param bool   $is_stacked     Whether each one gets its own row.
	 */
	public function test_address_lines_with_postcode_first( bool $postcode_first, bool $has_address_2, string $third_party, bool $is_stacked ): void {
		$provides = array(
			'document'     => false,
			'number'       => 'number' === $third_party,
			'neighborhood' => 'neighborhood' === $third_party,
			'cellphone'    => false,
		);

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$existing = $has_address_2 ? array( $type . '_address_2' => array( 'priority' => LegacyCheckoutFields::ADDRESS_2_PRIORITY ) ) : array();
			$fields   = 'billing' === $type
				? LegacyCheckoutFields::insert_billing_fields( $existing, $provides, true, array(), $postcode_first )
				: LegacyCheckoutFields::insert_shipping_fields( $existing, $provides, true, array(), $postcode_first );

			$this->assertSame( 'number' !== $third_party, isset( $fields[ $type . '_number' ] ) );
			$this->assertSame( 'neighborhood' !== $third_party, isset( $fields[ $type . '_neighborhood' ] ) );

			if ( isset( $fields[ $type . '_number' ] ) ) {
				$this->assertSame( array( $is_stacked ? 'form-row-wide' : 'form-row-first', 'address-field' ), $fields[ $type . '_number' ]['class'] );
				$this->assertSame( 55, $fields[ $type . '_number' ]['priority'] );
			}

			if ( isset( $fields[ $type . '_neighborhood' ] ) ) {
				$this->assertSame( array( $is_stacked ? 'form-row-wide' : 'form-row-last', 'address-field' ), $fields[ $type . '_neighborhood' ]['class'] );
				$this->assertSame( $is_stacked ? 57 : 56, $fields[ $type . '_neighborhood' ]['priority'] );
			}
		}
	}

	/**
	 * Cases of test_address_lines_with_postcode_first().
	 */
	public static function address_line_cases(): array {
		return array(
			'postal code first'             => array( true, true, '', true ),
			'postal code last'              => array( false, true, '', false ),
			'no complement'                 => array( true, false, '', false ),
			'number of another plugin'      => array( true, true, 'number', false ),
			'neighborhood of another plugin' => array( true, true, 'neighborhood', false ),
		);
	}

	/**
	 * Build the shipping provides map used by insert_shipping_fields().
	 *
	 * @param bool $provided Whether both address groups come from a third party.
	 */
	private static function shipping_provides( bool $provided ): array {
		return array(
			'number'       => $provided,
			'neighborhood' => $provided,
		);
	}

	/**
	 * The four groups that existed before the optional ones, which have their own
	 * tests in ExtraCheckoutFieldsTest.
	 *
	 * @param array<string,bool> $provides Every group.
	 */
	private static function original_groups( array $provides ): array {
		return array_intersect_key( $provides, array_flip( array( 'document', 'number', 'neighborhood', 'cellphone' ) ) );
	}
}
