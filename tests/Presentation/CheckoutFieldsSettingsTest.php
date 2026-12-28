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
	 * existed: all four groups, required, with the default names.
	 *
	 * @dataProvider unsaved_settings_provider
	 *
	 * @param mixed $saved The option value.
	 */
	public function test_defaults_keep_the_previous_behaviour( $saved ): void {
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
	 * PagBank refuses an order without the document or the number, so no request
	 * can turn them off.
	 */
	public function test_locked_groups_cannot_be_turned_off(): void {
		$groups = CheckoutFieldsSettings::normalize( self::ALL_OFF )['groups'];

		$this->assertTrue( $groups['document']['enabled'] );
		$this->assertTrue( $groups['document']['required'] );
		$this->assertTrue( $groups['number']['enabled'] );
		$this->assertTrue( $groups['number']['required'] );
		$this->assertFalse( $groups['neighborhood']['enabled'] );
		$this->assertFalse( $groups['cellphone']['required'] );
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
			'groups' => array( 'cellphone' => array( 'required' => false ) ),
			'labels' => array( 'cellphone' => 'WhatsApp' ),
		);

		$this->assertSame( 'WhatsApp', CheckoutFieldsSettings::label( 'cellphone' ) );
		$this->assertFalse( CheckoutFieldsSettings::is_required( 'cellphone' ) );
		$this->assertTrue( CheckoutFieldsSettings::is_required( 'neighborhood' ) );
	}

	/**
	 * A group turned off is shown by nobody; another plugin still shows its own.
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
			'neighborhood' => LegacyCheckoutFields::PROVIDED_BY_NOBODY,
			'cellphone'    => LegacyCheckoutFields::PROVIDED_BY_LINKNACIONAL,
		);

		$this->assertSame( $expected, array_intersect_key( LegacyCheckoutFields::resolve_providers( $state ), $expected ) );
		$this->assertSame( $expected, array_intersect_key( LegacyCheckoutFields::resolve_blocks_providers( $state ), $expected ) );

		$provides = LegacyCheckoutFields::resolve_provides( $state );

		$this->assertFalse( $provides['document'] );
		$this->assertTrue( $provides['neighborhood'] );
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
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_NOBODY, $blocks['neighborhood'] );
		$this->assertSame( LegacyCheckoutFields::PROVIDED_BY_NOBODY, $classic['cellphone'] );
	}

	/**
	 * Names and required flags reach the classic checkout fields.
	 */
	public function test_classic_fields_follow_the_settings(): void {
		$settings = array(
			'groups' => array(
				'neighborhood' => array( 'required' => false ),
				'cellphone'    => array( 'required' => false ),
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
		$this->assertFalse( $billing['billing_neighborhood']['required'] );
		$this->assertFalse( $billing['billing_cellphone']['required'] );
		$this->assertTrue( $billing['billing_number']['required'] );
		$this->assertSame( 'Bairro ou distrito', $shipping['shipping_neighborhood']['label'] );
		$this->assertFalse( $shipping['shipping_neighborhood']['required'] );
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
