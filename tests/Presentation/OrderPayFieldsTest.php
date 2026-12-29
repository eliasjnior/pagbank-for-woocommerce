<?php
/**
 * OrderPayFields tests.
 *
 * @package PagBank_WooCommerce
 */

use PagBank_WooCommerce\Presentation\OrderPayFields;
use PHPUnit\Framework\TestCase;

/**
 * Class OrderPayFieldsTest.
 */
class OrderPayFieldsTest extends TestCase {

	private const COMPLETE = array(
		'_billing_name'         => 'Ana Souza',
		'_billing_email'        => 'ana@example.com',
		'_billing_cpf'          => '529.982.247-25',
		'_billing_cellphone'    => '(11) 98765-4321',
		'_billing_country'      => 'BR',
		'_billing_postcode'     => '01310-100',
		'_billing_address_1'    => 'Rua Augusta',
		'_billing_number'       => '10',
		'_billing_neighborhood' => 'Sé',
		'_billing_city'         => 'São Paulo',
		'_billing_state'        => 'SP',
	);

	private const SHIPPING = array(
		'_shipping_postcode'     => '01310-100',
		'_shipping_address_1'    => 'Rua Augusta',
		'_shipping_number'       => '10',
		'_shipping_neighborhood' => 'Sé',
		'_shipping_city'         => 'São Paulo',
		'_shipping_state'        => 'SP',
	);

	private const ADDRESS = array( 'postcode', 'address_1', 'number', 'city', 'state', 'neighborhood' );

	/**
	 * Orders and the fields each kind of method asks for.
	 */
	public static function orders(): array {
		$no_address = array_intersect_key( self::COMPLETE, array_flip( array( '_billing_name', '_billing_email', '_billing_cpf', '_billing_cellphone' ) ) );

		// Each row: order data, whether the address, the billing data and the cellphone are needed, and the result.
		return array(
			'complete'                              => array( self::COMPLETE, true, true, true, array() ),
			'empty'                                 => array( array(), true, true, true, array_merge( array( 'first_name', 'last_name', 'email', 'document', 'cellphone' ), self::ADDRESS ) ),
			'empty, without shipping'               => array( array(), false, false, false, array( 'first_name', 'last_name', 'email', 'document' ) ),
			'invalid CPF'                           => array( array( '_billing_cpf' => '111.111.111-11' ) + self::COMPLETE, true, false, false, array( 'document' ) ),
			'only a CNPJ'                           => array( array( '_billing_cpf' => '', '_billing_cnpj' => '11.222.333/0001-81' ) + self::COMPLETE, true, false, false, array() ),
			'landline'                              => array( array( '_billing_cellphone' => '(11) 3333-4444' ) + self::COMPLETE, true, true, true, array( 'cellphone' ) ),
			'landline, without 3DS'                 => array( array( '_billing_cellphone' => '(11) 3333-4444' ) + self::COMPLETE, true, true, false, array() ),
			'cellphone in the phone field'          => array( array( '_billing_cellphone' => '', '_billing_phone' => '11987654321' ) + self::COMPLETE, true, true, true, array() ),
			'no neighborhood'                       => array( array( '_billing_neighborhood' => '' ) + self::COMPLETE, true, true, true, array() ),
			'no number'                             => array( array( '_billing_number' => '' ) + self::COMPLETE, true, false, false, array( 'number' ) ),
			'only the shipping address'             => array( self::SHIPPING + $no_address, true, false, false, array() ),
			'only the shipping address, for boleto' => array( self::SHIPPING + $no_address, true, true, false, self::ADDRESS ),
			'address abroad'                        => array( array( '_billing_country' => 'US', '_billing_postcode' => '90210', '_billing_number' => '' ) + self::COMPLETE, true, true, false, array() ),
			'refused e-mail'                        => array( array( '_pagbank_refused_fields' => array( 'email' ) ) + self::COMPLETE, true, true, true, array( 'email' ) ),
		);
	}

	/**
	 * Asks only for what the payment needs.
	 *
	 * @dataProvider orders
	 *
	 * @param array    $data      Order data.
	 * @param bool     $address   Whether the method sends an address.
	 * @param bool     $billing   Whether it must be the billing one.
	 * @param bool     $cellphone Whether the method goes through 3DS.
	 * @param string[] $expected  Fields.
	 */
	public function test_missing_fields( array $data, bool $address, bool $billing, bool $cellphone, array $expected ): void {
		$this->assertSame( $expected, OrderPayFields::get_missing_fields( new WC_Order( 1, '', false, $data ), $address, $billing, $cellphone ) );
	}

	/**
	 * Only the errors the page can solve bring a field back.
	 */
	public function test_refused_fields(): void {
		$refused = static fn( string ...$parameters ) => OrderPayFields::get_refused_fields( array_map( static fn( $parameter ) => array( 'parameter_name' => $parameter ), $parameters ) );

		$this->assertSame( array( 'document' ), $refused( 'customer.tax_id', 'charges[0].payment_method.boleto.holder.tax_id' ) );
		$this->assertSame( array( 'first_name', 'last_name', 'email' ), $refused( 'customer.name', 'customer.email' ) );
		$this->assertContains( 'number', $refused( 'shipping.address.number' ) );
		$this->assertSame( array(), $refused( 'items[0].name', 'charges[0].payment_method.card.holder.name', '' ) );
	}

	/**
	 * A refused delivery address does not ask for the billing one, which would not correct it.
	 */
	public function test_refused_address_the_page_cannot_correct(): void {
		$missing = static function ( string $parameter, array $data ): array {
			$order = new WC_Order( 1, '', false, $data + self::COMPLETE );

			OrderPayFields::remember_refused_fields( $order, array( array( 'parameter_name' => $parameter ) ) );

			return OrderPayFields::get_missing_fields( $order, true, true, false );
		};

		$this->assertSame( array(), $missing( 'shipping.address.postal_code', self::SHIPPING ) );
		$this->assertContains( 'postcode', $missing( 'shipping.address.postal_code', array() ) );
		$this->assertContains( 'postcode', $missing( 'charges[0].payment_method.boleto.holder.address.postal_code', self::SHIPPING ) );
	}
}
