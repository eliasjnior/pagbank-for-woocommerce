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
			'e-mail only WordPress refuses'         => array( array( '_billing_email' => 'a@b.c' ) + self::COMPLETE, true, false, false, array( 'email' ) ),
			// Editing the billing address would not change what PagBank gets.
			'invalid delivery postcode'             => array( array( '_shipping_postcode' => '0131' ) + self::SHIPPING + self::COMPLETE, true, false, false, array() ),
			'delivery address without postcode'     => array( array( '_shipping_postcode' => '', '_billing_postcode' => '0131' ) + self::SHIPPING + self::COMPLETE, true, false, false, array( 'postcode' ) ),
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
		$this->assertSame( array(), $missing( 'shipping.address.postal_code', array( '_shipping_postcode' => '01310-100' ) ) );
		$this->assertContains( 'postcode', $missing( 'charges[0].payment_method.boleto.holder.address.postal_code', self::SHIPPING ) );
	}

	/**
	 * A refused name brings back the one that was sent: the company, when it is the one that buys.
	 */
	public function test_refused_company_name(): void {
		$missing = static function ( array $data ): array {
			$order = new WC_Order( 1, '', false, $data + self::COMPLETE );

			OrderPayFields::remember_refused_fields( $order, array( array( 'parameter_name' => 'customer.name' ) ) );

			return OrderPayFields::get_missing_fields( $order, false, false, false );
		};
		$cnpj    = array( '_billing_persontype' => '2', '_billing_cnpj' => '11.222.333/0001-81' );

		$this->assertSame( array( 'company' ), $missing( $cnpj + array( '_billing_company' => '3M' ) ) );
		$this->assertSame( array( 'first_name', 'last_name' ), $missing( $cnpj ) );
		$this->assertSame( array( 'first_name', 'last_name' ), $missing( array( '_billing_company' => 'Acme' ) ) );
	}

	/**
	 * Submit the page to pay with Pix.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $posted What was typed.
	 * @param array    $access Whether the nonce and the capability are the right ones.
	 */
	private function pay( WC_Order $order, array $posted, array $access = array() ): void {
		$GLOBALS['pagbank_test_gateways'] = array( 'pagbank_pix' => new stdClass() );
		$GLOBALS['pagbank_test_notices']  = array();
		$GLOBALS['pagbank_test_dokan']    = $access;
		$_POST                            = array( 'payment_method' => 'pagbank_pix' ) + $posted;

		( new OrderPayFields() )->save( $order );
	}

	/**
	 * Leave nothing for the other tests.
	 */
	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['pagbank_test_gateways'], $GLOBALS['pagbank_test_notices'], $GLOBALS['pagbank_test_dokan'], $GLOBALS['pagbank_test_session'] );
	}

	/**
	 * The e-mails WooCommerce refuses with an exception get a message instead.
	 */
	public function test_saves_only_the_emails_woocommerce_takes(): void {
		foreach ( array( 'a@b.c', 'joao@[127.0.0.1]' ) as $email ) {
			$order = new WC_Order( 1, '', false, array( '_billing_email' => '' ) + self::COMPLETE );

			$this->pay( $order, array( 'billing_email' => $email ) );
			$this->assertSame( '', $order->get_billing_email() );
			$this->assertCount( 1, $GLOBALS['pagbank_test_notices'] );
		}

		$this->pay( $order, array( 'billing_email' => 'ana@example.com' ) );
		$this->assertSame( 'ana@example.com', $order->get_billing_email() );
		$this->assertSame( array(), $GLOBALS['pagbank_test_notices'] );
	}

	/**
	 * The company typed replaces the one of the order and its copy from the Blocks checkout.
	 */
	public function test_saves_the_company(): void {
		$order = new WC_Order(
			1,
			'',
			false,
			array(
				'_billing_persontype'         => '2',
				'_billing_cnpj'               => '11.222.333/0001-81',
				'_billing_company'            => 'Acme',
				'_wc_billing/pagbank/company' => 'Acme',
				'_pagbank_refused_fields'     => array( 'first_name', 'last_name' ),
			) + self::COMPLETE
		);

		$this->pay( $order, array( 'billing_company' => 'Acme Ltda' ) );
		$this->assertSame( 'Acme Ltda', $order->get_billing_company() );
		$this->assertSame( 'Acme Ltda', $order->get_meta( '_wc_billing/pagbank/company' ) );
		$this->assertSame( 'Ana Souza', $order->get_formatted_billing_full_name() );
		$this->assertSame( '', $order->get_meta( '_pagbank_refused_fields' ) );
	}

	/**
	 * The form to change the card asks again for what PagBank refused, leaving nothing on the subscription.
	 */
	public function test_refused_fields_of_a_subscription(): void {
		$subscription = new WC_Subscription( 7, '', false, self::COMPLETE );
		$missing      = static fn( WC_Order $order ) => OrderPayFields::get_missing_fields( $order, false, false, false );

		OrderPayFields::remember_refused_fields( $subscription, array( array( 'parameter_name' => 'customer.tax_id' ) ) );

		$this->assertSame( self::COMPLETE, $subscription->meta );
		$this->assertSame( array( 'document' ), $missing( $subscription ) );
		$this->assertSame( array(), $missing( new WC_Subscription( 8, '', false, self::COMPLETE ) ) );

		$this->pay( $subscription, array( 'billing_document' => '111.111.111-11' ) );
		$this->assertSame( array( 'document' ), $missing( $subscription ) );

		$this->pay( $subscription, array( 'billing_document' => '111.444.777-35' ) );
		$this->assertSame( '111.444.777-35', $subscription->get_meta( '_billing_cpf' ) );
		$this->assertSame( array(), $missing( $subscription ) );
	}

	/**
	 * Without the nonce of the page, or the right to pay the order, nothing is saved nor blocked.
	 */
	public function test_ignores_who_did_not_see_the_fields(): void {
		foreach ( array( array( 'nonce_valid' => false ), array( 'can_manage' => false ) ) as $access ) {
			foreach ( array( '529.982.247-25', '' ) as $document ) {
				$order = new WC_Order( 1, '', false, array( '_billing_cpf' => '' ) + self::COMPLETE );

				$this->pay( $order, array( 'billing_document' => $document ), $access );
				$this->assertSame( '', $order->get_meta( '_billing_cpf' ) );
				$this->assertSame( array(), $GLOBALS['pagbank_test_notices'] );
				$this->assertSame( 0, $order->saved );
			}
		}

		$this->pay( $order, array( 'billing_document' => '' ) );
		$this->assertCount( 1, $GLOBALS['pagbank_test_notices'] );
	}
}
