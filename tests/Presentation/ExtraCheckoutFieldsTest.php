<?php
/**
 * Tests for the optional checkout fields: IE, IM, RG, date of birth and gender.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use PagBank_WooCommerce\Presentation\CheckoutFieldsSettings;
use PagBank_WooCommerce\Presentation\ExtraCheckoutFields;
use PagBank_WooCommerce\Presentation\LegacyCheckoutFields;
use PHPUnit\Framework\TestCase;

/**
 * Class ExtraCheckoutFieldsTest.
 */
class ExtraCheckoutFieldsTest extends TestCase {

	private const GROUPS = array( 'ie', 'im', 'rg', 'birthdate', 'gender' );

	private const PAGBANK          = LegacyCheckoutFields::PROVIDED_BY_PAGBANK;
	private const BRAZILIAN_MARKET = LegacyCheckoutFields::PROVIDED_BY_BRAZILIAN_MARKET;
	private const LINKNACIONAL     = LegacyCheckoutFields::PROVIDED_BY_LINKNACIONAL;
	private const UNAVAILABLE      = LegacyCheckoutFields::UNAVAILABLE;

	/**
	 * Settings with every optional group on.
	 *
	 * @param array $settings Other settings.
	 */
	private static function all_on( array $settings = array() ): array {
		return $settings + array( 'groups' => array_fill_keys( self::GROUPS, array( 'enabled' => true ) ) );
	}

	/**
	 * The providers of the optional groups, in the order of GROUPS.
	 *
	 * @param array<string,string> $providers The provider of every group.
	 */
	private static function extras( array $providers ): array {
		return array_values( array_intersect_key( $providers, array_flip( self::GROUPS ) ) );
	}

	/**
	 * A store that never saved the settings gets none of the new fields.
	 */
	public function test_off_by_default(): void {
		$settings = CheckoutFieldsSettings::normalize( false );

		$this->assertSame( 'person_type', $settings['company_field'] );
		$this->assertFalse( $settings['number_shortcut'] );
		$this->assertSame( array_fill( 0, 5, LegacyCheckoutFields::PROVIDED_BY_NOBODY ), self::extras( LegacyCheckoutFields::resolve_providers( array() ) ) );

		$fields = LegacyCheckoutFields::insert_billing_fields( array(), LegacyCheckoutFields::resolve_provides( array() ), true );

		foreach ( array_keys( ExtraCheckoutFields::FIELDS ) as $key ) {
			$this->assertArrayNotHasKey( 'billing_' . $key, $fields );
		}
	}

	/**
	 * Who shows each group, in the order ie, im, rg, birthdate, gender.
	 *
	 * @dataProvider providers
	 *
	 * @param array $state   Plugin state, without the settings.
	 * @param array $classic Expected providers on the classic checkout.
	 * @param array $blocks  Expected providers on the Blocks checkout.
	 */
	public function test_resolution( array $state, array $classic, array $blocks ): void {
		$state += array( 'settings' => self::all_on() );

		$this->assertSame( $classic, self::extras( LegacyCheckoutFields::resolve_providers( $state ) ) );
		$this->assertSame( $blocks, self::extras( LegacyCheckoutFields::resolve_blocks_providers( $state ) ) );
	}

	public function providers(): array {
		$ours         = array_fill( 0, 5, self::PAGBANK );
		$linknacional = static function ( string $person_type, string $enabled ): array {
			return array(
				'linknacional'             => true,
				'linknacional_person_type' => $person_type,
				'linknacional_extras'      => array_fill_keys( self::GROUPS, $enabled ),
			);
		};
		$market       = static function ( int $person_type, array $extras ): array {
			return array(
				'brazilian_market'          => true,
				'brazilian_market_settings' => array( 'person_type' => $person_type ) + array_fill_keys( $extras, 1 ),
			);
		};

		$linknacional_on  = array_fill( 0, 5, self::LINKNACIONAL );
		$hidden_by_type   = array( self::UNAVAILABLE, self::UNAVAILABLE, self::UNAVAILABLE, self::PAGBANK, self::PAGBANK );
		$linknacional_cpf = array( self::UNAVAILABLE, self::UNAVAILABLE, self::LINKNACIONAL, self::LINKNACIONAL, self::LINKNACIONAL );

		return array(
			'alone'                                     => array( array(), $ours, $ours ),
			'only individuals'                          => array(
				array( 'settings' => self::all_on( array( 'person_types' => 'individual' ) ) ),
				array( self::UNAVAILABLE, self::UNAVAILABLE, self::PAGBANK, self::PAGBANK, self::PAGBANK ),
				array( self::UNAVAILABLE, self::UNAVAILABLE, self::PAGBANK, self::PAGBANK, self::PAGBANK ),
			),
			'LinkNacional with everything'              => array( $linknacional( 'both', 'yes' ), $linknacional_on, $linknacional_on ),
			// Its single document field does not say which person type it holds.
			'LinkNacional with only the document'       => array( $linknacional( 'both', 'no' ), $hidden_by_type, $hidden_by_type ),
			'LinkNacional without the document'         => array( $linknacional( 'none', 'no' ), $ours, $ours ),
			'LinkNacional for individuals'              => array( $linknacional( 'physical', 'yes' ), $linknacional_cpf, $linknacional_cpf ),
			'LinkNacional for companies, document only' => array(
				$linknacional( 'legal', 'no' ),
				array( self::PAGBANK, self::PAGBANK, self::UNAVAILABLE, self::PAGBANK, self::PAGBANK ),
				array( self::PAGBANK, self::PAGBANK, self::UNAVAILABLE, self::PAGBANK, self::PAGBANK ),
			),
			// It has no municipal registration.
			'Brazilian Market with everything'          => array(
				$market( 1, self::GROUPS ),
				array( self::BRAZILIAN_MARKET, self::PAGBANK, self::BRAZILIAN_MARKET, self::BRAZILIAN_MARKET, self::BRAZILIAN_MARKET ),
				$ours,
			),
			'Brazilian Market with only the document'   => array( $market( 1, array() ), $ours, $ours ),
			'Brazilian Market for individuals'          => array(
				$market( 2, array( 'ie', 'gender' ) ),
				array( self::UNAVAILABLE, self::UNAVAILABLE, self::PAGBANK, self::PAGBANK, self::BRAZILIAN_MARKET ),
				$ours,
			),
		);
	}

	/**
	 * The classic fields sit between the document and the street, and WooCommerce
	 * must not demand the ones hidden from the person type.
	 */
	public function test_classic_fields(): void {
		$settings = self::all_on( array( 'labels' => array( 'ie' => 'IE da empresa' ) ) );
		$fields   = LegacyCheckoutFields::insert_billing_fields( array(), LegacyCheckoutFields::resolve_provides( array( 'settings' => $settings ) ), true, $settings );

		foreach ( array_keys( ExtraCheckoutFields::FIELDS ) as $key ) {
			$this->assertFalse( $fields[ 'billing_' . $key ]['required'] );
			$this->assertGreaterThan( 44, $fields[ 'billing_' . $key ]['priority'] );
			$this->assertLessThan( 50, $fields[ 'billing_' . $key ]['priority'] );
		}

		$this->assertSame( 'IE da empresa', $fields['billing_ie']['label'] );
		$this->assertSame( 'date', $fields['billing_birthdate']['type'] );
		$this->assertArrayHasKey( 'Prefiro não dizer', $fields['billing_gender']['options'] );
	}

	/**
	 * The company name for everyone, on the classic checkout.
	 */
	public function test_company_field(): void {
		$provides = LegacyCheckoutFields::resolve_provides( array() );

		foreach ( array( 'both', 'individual' ) as $person_types ) {
			$required = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true, array( 'company_field' => 'required' ) + compact( 'person_types' ) );
			$optional = LegacyCheckoutFields::insert_billing_fields( array(), $provides, true, array( 'company_field' => 'optional' ) + compact( 'person_types' ) );

			$this->assertTrue( $required['billing_company']['required'] );
			$this->assertFalse( $optional['billing_company']['required'] );
		}

		$individual = array(
			'billing_persontype' => '1',
			'billing_company'    => 'Loja',
		);

		$this->assertSame( '', LegacyCheckoutFields::clear_document_posted_data( $individual )['billing_company'] );
		$this->assertSame( 'Loja', LegacyCheckoutFields::clear_document_posted_data( $individual, true )['billing_company'] );
		$this->assertNotContains( 'pagbank/company', CheckoutBlocksFields::hidden_fields( 'BR', '1', '', true ) );
	}

	/**
	 * What each person type sees on Blocks. The number only exists for a taxpayer.
	 */
	public function test_hidden_blocks_fields(): void {
		$individual = CheckoutBlocksFields::hidden_fields( 'BR', '1', '1' );

		$this->assertContains( 'pagbank/ie-indicator', $individual );
		$this->assertContains( 'pagbank/ie', $individual );
		$this->assertContains( 'pagbank/im', $individual );
		$this->assertNotContains( 'pagbank/rg', $individual );
		$this->assertNotContains( 'pagbank/birthdate', $individual );

		$this->assertSame( array( 'pagbank/cpf', 'pagbank/rg' ), CheckoutBlocksFields::hidden_fields( 'BR', '2', '1' ) );
		$this->assertSame( array( 'pagbank/cpf', 'pagbank/ie', 'pagbank/rg' ), CheckoutBlocksFields::hidden_fields( 'BR', '2', '2' ) );
	}

	/**
	 * Valid and invalid values of each field.
	 *
	 * @dataProvider values
	 *
	 * @param string $key   Field.
	 * @param string $value Typed value.
	 * @param bool   $valid Whether it is accepted.
	 * @param string $state State of the address.
	 */
	public function test_validation( string $key, string $value, bool $valid, string $state = '' ): void {
		$this->assertSame( $valid, '' === ExtraCheckoutFields::error( $key, $value, $state ) );
	}

	public function values(): array {
		return array(
			'empty is for the required check' => array( 'ie', '', true ),
			'IE of the state'                 => array( 'ie', '110.042.490.114', true, 'SP' ),
			'IE of another state'             => array( 'ie', '110.042.490.114', false, 'RJ' ),
			'IE before the state is known'    => array( 'ie', '110.042.490.114', true ),
			'ISENTO has its own option'       => array( 'ie', 'ISENTO', false, 'SP' ),
			'taxpayer'                        => array( 'ie_indicator', '1', true ),
			'exempt'                          => array( 'ie_indicator', '2', true ),
			'not a taxpayer'                  => array( 'ie_indicator', '9', true ),
			'unknown indicator'               => array( 'ie_indicator', '3', false ),
			'IM'                              => array( 'im', '1.234.567-8', true ),
			'IM with letters'                 => array( 'im', 'ab 123/4', true ),
			'IM without a digit'              => array( 'im', 'ISENTO', false ),
			'IM over 15 characters'           => array( 'im', '1234567890123456', false ),
			'RG'                              => array( 'rg', '12.345.678-x', true ),
			'RG with the state'               => array( 'rg', 'MG-12.345.678', true ),
			'RG too short'                    => array( 'rg', '123', false ),
			'RG with symbols'                 => array( 'rg', '12345<678>', false ),
			'date in Brazil'                  => array( 'birthdate', '29/02/2000', true ),
			'date of the browser'             => array( 'birthdate', '2000-02-29', true ),
			'impossible date'                 => array( 'birthdate', '31/02/2000', false ),
			'American date'                   => array( 'birthdate', '12/31/2000', false ),
			'future date'                     => array( 'birthdate', gmdate( 'Y-m-d', time() + 2 * 86400 ), false ),
			'too long ago'                    => array( 'birthdate', '01/01/1890', false ),
			'gender'                          => array( 'gender', 'Prefiro não dizer', true ),
			'unknown gender'                  => array( 'gender', 'x', false ),
		);
	}

	/**
	 * What is stored under the shared keys: only what the customer saw, in the
	 * formats of the other plugins.
	 */
	public function test_clean_and_interop_formats(): void {
		$typed = array(
			'ie_indicator' => '1',
			'ie'           => '110.042.490.114',
			'im'           => 'a-1',
			'rg'           => '12.345.678-x',
			'birthdate'    => '29/02/2000',
			'gender'       => 'Outro',
		);

		$this->assertSame(
			array(
				'ie_indicator' => '1',
				'ie'           => '110042490114',
				'im'           => 'A-1',
				'rg'           => '',
				'birthdate'    => '2000-02-29',
				'gender'       => 'Outro',
			),
			ExtraCheckoutFields::clean( $typed, '2' )
		);

		$individual = ExtraCheckoutFields::clean( $typed, '' );

		$this->assertSame( '', $individual['ie_indicator'] . $individual['ie'] . $individual['im'] );
		$this->assertSame( '12.345.678-X', $individual['rg'] );

		$this->assertSame( '110042490114', ExtraCheckoutFields::interop_ie( '1', '110.042.490.114' ) );
		$this->assertSame( 'ISENTO', ExtraCheckoutFields::interop_ie( '2', '110042490114' ) );
		$this->assertSame( '', ExtraCheckoutFields::interop_ie( '9', '110042490114' ) );
		// An order of another plugin, without the indicator.
		$this->assertSame( 'ISENTO', ExtraCheckoutFields::interop_ie( '', 'ISENTO' ) );
	}

	/**
	 * What another plugin or the other checkout saved comes back to the fields.
	 */
	public function test_saved_values_return_to_the_fields(): void {
		$this->assertSame( '', ExtraCheckoutFields::to_field( 'ie', 'isento' ) );
		$this->assertSame( '110042490114', ExtraCheckoutFields::to_field( 'ie', '110042490114' ) );
		$this->assertSame( '2000-02-29', ExtraCheckoutFields::to_field( 'birthdate', '29/02/2000' ) );
		$this->assertSame( '29/02/2000', ExtraCheckoutFields::to_field( 'birthdate', '2000-02-29', true ) );
		$this->assertSame( '2', ExtraCheckoutFields::indicator_for_ie( 'ISENTO' ) );
		$this->assertSame( '1', ExtraCheckoutFields::indicator_for_ie( '110042490114' ) );
		$this->assertSame( '', ExtraCheckoutFields::indicator_for_ie( '' ) );
	}

	/**
	 * The customer meta belongs to billing: the extras describe the customer, not
	 * where the order goes.
	 */
	public function test_interop_keys(): void {
		$this->assertSame( '_billing_ie', CheckoutBlocksFields::legacy_meta_key( 'pagbank/ie', 'billing', true ) );
		$this->assertSame( 'billing_birthdate', CheckoutBlocksFields::legacy_meta_key( 'pagbank/birthdate', 'billing', false ) );
		$this->assertSame( '', CheckoutBlocksFields::legacy_meta_key( 'pagbank/rg', 'shipping', true ) );
	}
}
