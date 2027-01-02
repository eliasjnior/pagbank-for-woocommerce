<?php
/**
 * Tests for the personal data in the logs.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\LogPrivacy;
use PHPUnit\Framework\TestCase;

/**
 * Class LogPrivacyTest.
 */
class LogPrivacyTest extends TestCase {

	private const ADDRESS = array(
		'street'      => 'Rua Exemplo',
		'number'      => '100',
		'complement'  => '',
		'locality'    => 'Centro',
		'city'        => 'São Paulo',
		'region_code' => 'SP',
		'postal_code' => '01310100',
	);

	private const PAYLOAD = array(
		'reference_id' => '61:b68b8173106b68cddbcd8e94557bcc95',
		'customer'     => array(
			'name'   => 'Érica da Silva',
			'email'  => 'erica.silva@example.com',
			'tax_id' => '12345678909',
			'phones' => array(
				array(
					'area'   => '11',
					'number' => 999999912,
				),
			),
		),
		'items'        => array( array( 'name' => 'Camiseta Azul' ) ),
		'shipping'     => array( 'address' => self::ADDRESS ),
		'charges'      => array(
			array(
				'id'             => 'CHAR_1',
				'amount'         => array( 'value' => 1000 ),
				'payment_method' => array(
					'card' => array(
						'last_digits' => '1111',
						'issuer'      => array( 'name' => 'Banco Exemplo' ),
						'holder'      => array( 'name' => 'ERICA SILVA' ),
					),
				),
			),
		),
		'redirect_url' => 'https://example.com/pedido/61/?key=wc_order_AbC123&x=1',
	);

	public function test_hides_who_the_customer_is(): void {
		$expected = self::PAYLOAD;

		$expected['reference_id']        = '61:*****';
		$expected['customer']            = array(
			'name'   => 'É*** d*** S***',
			'email'  => 'e***@example.com',
			'tax_id' => '*****09',
			'phones' => array(
				array(
					'area'   => '11',
					'number' => '*****12',
				),
			),
		);
		$expected['shipping']['address'] = array(
			'street'      => '*****',
			'number'      => '*****',
			'complement'  => '',
			'locality'    => '*****',
			'city'        => 'São Paulo',
			'region_code' => 'SP',
			'postal_code' => '*****',
		);
		$expected['charges'][0]['payment_method']['card']['holder']['name'] = 'E*** S***';
		$expected['redirect_url'] = 'https://example.com/pedido/61/?key=wc_order_*****&x=1';

		$this->assertSame( array( 'payload' => $expected ), LogPrivacy::mask( array( 'payload' => self::PAYLOAD ) ) );
	}

	/**
	 * @dataProvider text_provider
	 */
	public function test_hides_personal_data_inside_a_text( string $text, string $expected ): void {
		$this->assertSame( array( 'error' => $expected ), LogPrivacy::mask( array( 'error' => $text ) ) );
	}

	public function text_provider(): array {
		return array(
			'e-mail in an error'   => array( 'Invalid e-mail: a.b+c@loja.com.br.', 'Invalid e-mail: a***@loja.com.br.' ),
			'older reference'      => array( '{"id":"456","password":"secret"}', '{"id":"456","password":"*****"}' ),
			'id of a charge'       => array( 'CHAR_2D19ECED-3CF3-4BE4-88F3-7077975E6F8B', 'CHAR_2D19ECED-3CF3-4BE4-88F3-7077975E6F8B' ),
			'text in another code' => array( "a\xE9@example.com", '*****' ),
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_shows_everything_when_the_safe_log_is_off(): void {
		define( 'PAGBANK_SAFE_REQUEST_LOG', false );

		$this->assertSame( self::PAYLOAD, LogPrivacy::mask( self::PAYLOAD ) );
	}
}
