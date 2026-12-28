<?php
/**
 * Tests for the address lookup by postal code.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\PostcodeLookup;
use PHPUnit\Framework\TestCase;

/**
 * Class PostcodeLookupTest.
 */
class PostcodeLookupTest extends TestCase {

	private const VIACEP    = '{"cep":"01310-100","logradouro":"Avenida Paulista","bairro":"Bela Vista","localidade":"São Paulo","uf":"SP"}';
	private const BRASILAPI = '{"cep":"01310100","state":"SP","city":"São Paulo","neighborhood":"Bela Vista","street":"Avenida Paulista"}';
	private const ADDRESS   = array(
		'address_1'    => 'Avenida Paulista',
		'neighborhood' => 'Bela Vista',
		'city'         => 'São Paulo',
		'state'        => 'SP',
	);

	/**
	 * Clean up the answers of the services.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_http'], $GLOBALS['pagbank_test_http_urls'] );
	}

	/**
	 * Every answer of each service.
	 *
	 * @dataProvider answers_provider
	 *
	 * @param string                     $service  Service.
	 * @param int                        $status   HTTP status.
	 * @param string                     $body     Response body.
	 * @param array<string,string>|string|null $expected Result.
	 */
	public function test_parse( string $service, int $status, string $body, $expected ): void {
		$this->assertSame( $expected, PostcodeLookup::parse( $service, $status, $body ) );
	}

	public function answers_provider(): array {
		$city = array(
			'address_1'    => '',
			'neighborhood' => '',
			'city'         => 'Pedreira',
			'state'        => 'SP',
		);

		return array(
			'viacep address'         => array( 'viacep', 200, self::VIACEP, self::ADDRESS ),
			'viacep unknown'         => array( 'viacep', 200, '{"erro":"true"}', 'unknown' ),
			'viacep old unknown'     => array( 'viacep', 200, '{"erro":true}', 'unknown' ),
			'viacep whole city'      => array( 'viacep', 200, '{"logradouro":"","bairro":"","localidade":"Pedreira","uf":"SP"}', $city ),
			'viacep refused'         => array( 'viacep', 400, '<h3>Http 400</h3>', null ),
			'viacep page'            => array( 'viacep', 200, '<html></html>', null ),
			'viacep without city'    => array( 'viacep', 200, '{"logradouro":"Rua A"}', null ),
			'viacep missing service' => array( 'viacep', 404, '', null ),
			'no answer'              => array( 'viacep', 0, '', null ),
			'brasilapi address'      => array( 'brasilapi', 200, self::BRASILAPI, self::ADDRESS ),
			'brasilapi nulls'        => array( 'brasilapi', 200, '{"state":"SP","city":"Pedreira","neighborhood":null,"street":null}', $city ),
			'brasilapi unknown'      => array( 'brasilapi', 404, '{"type":"service_error"}', 'unknown' ),
			'brasilapi down'         => array( 'brasilapi', 500, '', null ),
			'html is removed'        => array(
				'viacep',
				200,
				'{"logradouro":"<b>Rua A</b>","bairro":["x"],"localidade":"Pedreira","uf":"SP"}',
				array( 'address_1' => 'Rua A' ) + $city,
			),
		);
	}

	/**
	 * The second service is only asked when the first one has no address.
	 *
	 * @dataProvider lookup_provider
	 *
	 * @param array<int,array{int,string}|null> $answers  Answers in order, null for a timeout.
	 * @param int                               $asked    How many services were asked.
	 * @param array<string,string>|string|null  $expected Result.
	 */
	public function test_lookup( array $answers, int $asked, $expected ): void {
		$GLOBALS['pagbank_test_http'] = $answers;

		$this->assertSame( $expected, PostcodeLookup::lookup( '01310100' ) );
		$this->assertSame(
			array_slice(
				array(
					'https://viacep.com.br/ws/01310100/json/',
					'https://brasilapi.com.br/api/cep/v1/01310100',
				),
				0,
				$asked
			),
			$GLOBALS['pagbank_test_http_urls']
		);
	}

	public function lookup_provider(): array {
		$unknown = array( 200, '{"erro":"true"}' );

		return array(
			'first answers'                => array( array( array( 200, self::VIACEP ) ), 1, self::ADDRESS ),
			'first times out'              => array( array( null, array( 200, self::BRASILAPI ) ), 2, self::ADDRESS ),
			'first is down'                => array( array( array( 503, '' ), array( 200, self::BRASILAPI ) ), 2, self::ADDRESS ),
			'first does not know'          => array( array( $unknown, array( 200, self::BRASILAPI ) ), 2, self::ADDRESS ),
			'nobody knows'                 => array( array( $unknown, array( 404, '' ) ), 2, 'unknown' ),
			'both fail'                    => array( array( null, null ), 2, null ),
			'one fails, one does not know' => array( array( null, array( 404, '' ) ), 2, null ),
		);
	}
}
