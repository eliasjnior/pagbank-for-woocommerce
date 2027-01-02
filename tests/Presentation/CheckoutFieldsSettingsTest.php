<?php
/**
 * Tests for the checkout fields settings and how they resolve with the
 * third-party plugins.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use PagBank_WooCommerce\Presentation\CheckoutFieldsSettings;
use PagBank_WooCommerce\Presentation\LegacyCheckoutFields;
use PHPUnit\Framework\TestCase;

/**
 * Class CheckoutFieldsSettingsTest.
 */
class CheckoutFieldsSettingsTest extends TestCase {

	private const ALL_OFF = array(
		'groups' => array(
			'document'     => array(
				'enabled'  => false,
				'required' => false,
			),
			'number'       => array(
				'enabled'  => false,
				'required' => false,
			),
			'neighborhood' => array(
				'enabled'  => false,
				'required' => false,
			),
			'cellphone'    => array(
				'enabled'  => false,
				'required' => false,
			),
		),
	);

	/**
	 * Clean up the options.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_options'][ CheckoutFieldsSettings::OPTION ] );
	}

	/**
	 * A store that never saved the settings keeps the fields it had before they
	 * existed: all four groups, required, with the default names. Only the country
	 * selector of the phones is new to it.
	 *
	 * @dataProvider unsaved_settings_provider
	 *
	 * @param mixed $saved The option value.
	 */
	public function test_defaults_of_a_store_that_never_saved( $saved ): void {
		$settings = CheckoutFieldsSettings::normalize( $saved );

		foreach ( array( 'document', 'number', 'neighborhood', 'cellphone' ) as $group ) {
			$this->assertSame(
				array(
					'enabled'  => true,
					'required' => true,
				),
				$settings['groups'][ $group ]
			);
		}

		$this->assertSame( CheckoutFieldsSettings::default_labels(), CheckoutFieldsSettings::labels( $settings ) );
		$this->assertTrue( $settings['postcode_lookup'] );
		$this->assertTrue( $settings['address_after_postcode'] );
		$this->assertTrue( $settings['phone_country'] );
		$this->assertSame( CheckoutFieldsSettings::MASKS, $settings['masks'] );
	}

	/**
	 * Another plugin that looks the address up keeps doing it alone.
	 */
	public function test_lookup_provider(): void {
		$on     = array( 'settings' => array( 'postcode_lookup' => true ) );
		$off    = array( 'settings' => array( 'postcode_lookup' => false ) );
		$others = array(
			'linknacional'        => true,
			'linknacional_lookup' => true,
		);

		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_NOBODY, LegacyCheckoutFields::resolve_lookup_provider( $off ) );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, LegacyCheckoutFields::resolve_lookup_provider( array() ) );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, LegacyCheckoutFields::resolve_lookup_provider( $on ) );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_LINKNACIONAL, LegacyCheckoutFields::resolve_lookup_provider( $others + $on ) );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, LegacyCheckoutFields::resolve_lookup_provider( array( 'linknacional' => true ) + $on ) );
		// Its options stay in the database after it is deactivated.
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, LegacyCheckoutFields::resolve_lookup_provider( array( 'linknacional_lookup' => true ) + $on ) );

		$this->assertTrue( LegacyCheckoutFields::is_postcode_first( $on ) );
		$this->assertFalse( LegacyCheckoutFields::is_postcode_first( $off ) );
		$this->assertFalse( LegacyCheckoutFields::is_postcode_first( $others + $on ) );
	}

	/**
	 * The country selector is never added to a phone of another plugin.
	 */
	public function test_phone_country_fields(): void {
		$off          = array( 'settings' => array( 'phone_country' => false ) );
		$market       = array(
			'brazilian_market'          => true,
			'brazilian_market_settings' => array(
				'cell_phone'  => '1',
				'maskedinput' => '1',
			),
		);
		$both         = array( 'cellphone', 'phone' );
		$linknacional = array( 'linknacional' => true );

		$this->assertSame( array(), LegacyCheckoutFields::resolve_phone_country_fields( $off, false ) );
		$this->assertSame( array(), LegacyCheckoutFields::resolve_phone_country_fields( $off, true ) );
		$this->assertSame( $both, LegacyCheckoutFields::resolve_phone_country_fields( array(), false ) );
		$this->assertSame( $both, LegacyCheckoutFields::resolve_phone_country_fields( array(), true ) );
		$this->assertSame( array(), LegacyCheckoutFields::resolve_phone_country_fields( $market, false ) );
		$this->assertSame( $both, LegacyCheckoutFields::resolve_phone_country_fields( $market, true ) );
		$this->assertSame( array(), LegacyCheckoutFields::resolve_phone_country_fields( $linknacional, false ) );
		$this->assertSame( array(), LegacyCheckoutFields::resolve_phone_country_fields( $linknacional, true ) );
	}

	/**
	 * The fields each checkout formats, given what the other plugins format.
	 *
	 * @dataProvider masks_provider
	 *
	 * @param array    $state   Detected state.
	 * @param string[] $classic Fields we format on the classic checkout.
	 * @param string[] $blocks  Fields we format on the Blocks checkout.
	 */
	public function test_mask_providers( array $state, array $classic, array $blocks ): void {
		$ours = static fn( array $providers ): array => array_keys( $providers, LegacyCheckoutFields::PROVIDED_BY_PAGBANK, true );

		$this->assertSame( $classic, $ours( LegacyCheckoutFields::resolve_mask_providers( $state ) ) );
		$this->assertSame( $blocks, $ours( LegacyCheckoutFields::resolve_blocks_mask_providers( $state ) ) );
	}

	public function masks_provider(): array {
		$all      = array( 'cpf', 'cnpj', 'cellphone', 'postcode', 'phone' );
		$on       = array( 'settings' => array( 'masks' => array_fill_keys( $all, true ) ) );
		$market   = array(
			'brazilian_market'          => true,
			'brazilian_market_settings' => array(
				'person_type' => 1,
				'cell_phone'  => '1',
				'maskedinput' => '1',
			),
		) + $on;
		$no_mask  = $market;

		unset( $no_mask['brazilian_market_settings']['maskedinput'] );

		$linknacional = array(
			'linknacional'             => true,
			'linknacional_person_type' => 'both',
		) + $on;

		return array(
			'defaults'                        => array( array(), $all, $all ),
			'all on'                          => array( $on, $all, $all ),
			'all off'                         => array( array( 'settings' => array( 'masks' => array_fill_keys( $all, false ) ) ), array(), array() ),
			'Brazilian Market'                => array( $market, array(), $all ),
			'Brazilian Market without masks'  => array( $no_mask, array( 'postcode', 'phone' ), $all ),
			'LinkNacional'                    => array( $linknacional, array( 'postcode' ), array( 'postcode' ) ),
			'LinkNacional and its lookup'     => array( array( 'linknacional_lookup' => true ) + $linknacional, array(), array() ),
			'LinkNacional without a document' => array( array( 'linknacional_person_type' => 'none' ) + $linknacional, array( 'cpf', 'cnpj', 'postcode' ), array( 'cpf', 'cnpj', 'postcode' ) ),
		);
	}

	public function unsaved_settings_provider(): array {
		return array(
			'missing option' => array( false ),
			'empty'          => array( array() ),
			'corrupted'      => array( 'yes' ),
			'corrupted keys' => array(
				array(
					'groups' => 'all',
					'labels' => array( 'cpf' => array( 'x' ) ),
				),
			),
		);
	}

	/**
	 * PagBank needs these fields, the cellphone for the 3DS authentication, so no
	 * request can turn them off.
	 */
	public function test_locked_groups_cannot_be_turned_off(): void {
		$groups = CheckoutFieldsSettings::normalize( self::ALL_OFF )['groups'];

		foreach ( array_keys( self::ALL_OFF['groups'] ) as $group ) {
			$this->assertTrue( $groups[ $group ]['enabled'], $group );
			$this->assertTrue( $groups[ $group ]['required'], $group );
		}

		// What the integration works without is off until the merchant wants it.
		foreach ( array( 'ie', 'im', 'rg', 'birthdate', 'gender' ) as $group ) {
			$this->assertFalse( CheckoutFieldsSettings::normalize( array() )['groups'][ $group ]['enabled'], $group );
		}
	}

	/**
	 * A blank name means the translated default, and names are plain text.
	 */
	public function test_labels(): void {
		$labels = CheckoutFieldsSettings::labels(
			array(
				'labels' => array(
					'cpf'          => ' Seu <b>CPF</b> ',
					'cnpj'         => '   ',
					'neighborhood' => str_repeat( 'é', 100 ),
					'unknown'      => 'x',
				),
			)
		);

		$this->assertSame( 'Seu CPF', $labels['cpf'] );
		$this->assertSame( 'CNPJ', $labels['cnpj'] );
		$this->assertSame( str_repeat( 'é', CheckoutFieldsSettings::LABEL_MAX_LENGTH ), $labels['neighborhood'] );
		$this->assertArrayNotHasKey( 'unknown', $labels );
	}

	/**
	 * The saved option is what label() and is_required() read.
	 */
	public function test_reads_the_saved_option(): void {
		$GLOBALS['pagbank_test_options'][ CheckoutFieldsSettings::OPTION ] = array(
			'groups' => array( 'ie' => array( 'required' => false ) ),
			'labels' => array( 'cellphone' => 'WhatsApp' ),
		);

		$this->assertSame( 'WhatsApp', CheckoutFieldsSettings::label( 'cellphone' ) );
		$this->assertFalse( CheckoutFieldsSettings::is_required( 'ie' ) );
		$this->assertTrue( CheckoutFieldsSettings::is_required( 'neighborhood' ) );
	}

	/**
	 * Ours fill in what another plugin does not show, even if the settings say no.
	 */
	public function test_settings_and_third_party_plugins_resolve_together(): void {
		$state = array(
			'linknacional'              => true,
			'linknacional_person_type'  => 'none',
			'linknacional_number'       => 'no',
			'linknacional_neighborhood' => 'no',
			'settings'                  => self::ALL_OFF,
		);

		$expected = array(
			'document'     => LegacyCheckoutFields::PROVIDED_BY_PAGBANK,
			'number'       => LegacyCheckoutFields::PROVIDED_BY_PAGBANK,
			'neighborhood' => LegacyCheckoutFields::PROVIDED_BY_PAGBANK,
			'cellphone'    => LegacyCheckoutFields::PROVIDED_BY_LINKNACIONAL,
			'im'           => LegacyCheckoutFields::PROVIDED_BY_NOBODY,
		);

		$this->assertSame( $expected, array_intersect_key( LegacyCheckoutFields::resolve_providers( $state ), $expected ) );
		$this->assertSame( $expected, array_intersect_key( LegacyCheckoutFields::resolve_blocks_providers( $state ), $expected ) );

		$provides = LegacyCheckoutFields::resolve_provides( $state );

		$this->assertFalse( $provides['document'] );
		$this->assertFalse( $provides['neighborhood'] );
		$this->assertTrue( $provides['im'] );
		$this->assertTrue( $provides['cellphone'] );
	}

	/**
	 * Brazilian Market shows the groups on the classic checkout only, so there
	 * the settings apply to the Blocks checkout alone.
	 */
	public function test_brazilian_market_differs_per_checkout(): void {
		$state = array(
			'brazilian_market'          => true,
			'brazilian_market_settings' => array( 'person_type' => 1 ),
			'settings'                  => self::ALL_OFF,
		);

		$classic = LegacyCheckoutFields::resolve_providers( $state );
		$blocks  = LegacyCheckoutFields::resolve_blocks_providers( $state );

		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_BRAZILIAN_MARKET, $classic['document'] );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, $blocks['document'] );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_BRAZILIAN_MARKET, $classic['neighborhood'] );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, $blocks['neighborhood'] );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_PAGBANK, $classic['cellphone'] );
	}

	/**
	 * Names and required flags reach the classic checkout fields.
	 */
	public function test_classic_fields_follow_the_settings(): void {
		$settings = array(
			'groups' => array(
				'neighborhood' => array( 'required' => false ),
				'im'           => array( 'enabled' => true ),
			),
			'labels' => array(
				'persontype'   => 'Comprar como',
				'company'      => 'Empresa',
				'neighborhood' => 'Bairro ou distrito',
			),
		);
		$provides = LegacyCheckoutFields::resolve_provides( array( 'settings' => $settings ) );
		$billing  = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true, $settings );
		$shipping = LegacyCheckoutFields::insert_shipping_fields( array(), $provides, true, $settings );

		$this->assertSame( 'Comprar como', $billing['billing_persontype']['label'] );
		$this->assertSame( 'CPF', $billing['billing_cpf']['label'] );
		$this->assertSame( 'Empresa', $billing['billing_company']['label'] );
		$this->assertSame( 'Bairro ou distrito', $billing['billing_neighborhood']['label'] );
		$this->assertTrue( $billing['billing_neighborhood']['required'] );
		$this->assertArrayHasKey( 'billing_im', $billing );
		$this->assertTrue( $billing['billing_number']['required'] );
		$this->assertSame( 'Bairro ou distrito', $shipping['shipping_neighborhood']['label'] );
		$this->assertTrue( $shipping['shipping_neighborhood']['required'] );
	}

	/**
	 * A store that sells to one person type loses the selector and the document of
	 * the other type, on the classic checkout.
	 */
	public function test_person_types(): void {
		$this->assertSame( '', CheckoutFieldsSettings::fixed_person_type( array() ) );
		$this->assertSame( '', CheckoutFieldsSettings::fixed_person_type( array( 'person_types' => 'everyone' ) ) );

		$provides = LegacyCheckoutFields::resolve_provides( array() );
		$company  = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true, array( 'person_types' => 'company' ) );

		$this->assertSame( 'hidden', $company['billing_persontype']['type'] );
		$this->assertSame( '2', $company['billing_persontype']['default'] );
		$this->assertArrayHasKey( 'billing_cnpj', $company );
		$this->assertArrayHasKey( 'billing_company', $company );
		$this->assertArrayNotHasKey( 'billing_cpf', $company );

		$individual = LegacyCheckoutFields::insert_billing_fields( array( 'billing_company' => array() ), $provides, true, array( 'person_types' => 'individual' ) );

		$this->assertSame( '1', $individual['billing_persontype']['default'] );
		$this->assertArrayHasKey( 'billing_cpf', $individual );
		$this->assertArrayNotHasKey( 'billing_cnpj', $individual );
		$this->assertArrayNotHasKey( 'billing_company', $individual );
	}

	/**
	 * What a Blocks order must not carry, by country and person type.
	 */
	public function test_hidden_blocks_fields(): void {
		$this->assertSame( array( 'pagbank/cnpj', 'pagbank/company' ), array_slice( CheckoutBlocksFields::hidden_fields( 'BR', '1' ), 0, 2 ) );
		$this->assertSame( CheckoutBlocksFields::hidden_fields( 'BR', '1' ), CheckoutBlocksFields::hidden_fields( 'BR', '' ) );
		$this->assertContains( 'pagbank/cpf', CheckoutBlocksFields::hidden_fields( 'BR', '2' ) );
		$this->assertNotContains( 'pagbank/cnpj', CheckoutBlocksFields::hidden_fields( 'BR', '2' ) );
		$this->assertSame( CheckoutBlocksFields::FIELD_IDS, CheckoutBlocksFields::hidden_fields( 'PT', '1' ) );
	}
}
