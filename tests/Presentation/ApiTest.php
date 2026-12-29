<?php
/**
 * Tests for the PagBank API client.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests for the PagBank API client.
 */
class ApiTest extends TestCase {

	/**
	 * PagBank refuses a verifier outside RFC 7636, or a challenge that is not its unpadded S256 hash.
	 */
	public function test_generates_a_pkce_verifier_and_its_s256_challenge(): void {
		$api   = ( new ReflectionClass( Api::class ) )->newInstanceWithoutConstructor();
		$pkce  = $api->generate_code_challenge();
		$other = $api->generate_code_challenge();

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43,128}$/', $pkce['code_verifier'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $pkce['code_challenge'] );
		$this->assertSame(
			hash( 'sha256', $pkce['code_verifier'] ),
			bin2hex( base64_decode( strtr( $pkce['code_challenge'], '-_', '+/' ), true ) )
		);
		$this->assertNotSame( $pkce['code_verifier'], $other['code_verifier'] );
	}

	/**
	 * A saved card carries the CVV in clear text and a new card inside `encrypted`.
	 */
	private static function card_body(): array {
		return array(
			'reference_id' => '1:abc',
			'charges'      => array(
				array( 'payment_method' => array( 'card' => array( 'id' => 'CARD_1', 'cvv' => '987' ) ) ),
				array( 'payment_method' => array( 'card' => array( 'encrypted' => 'card-blob', 'store' => true ) ) ),
				array( 'payment_method' => array( 'card' => array( 'wallet' => array( 'type' => 'GOOGLE_PAY', 'key' => 'wallet-key' ) ) ) ),
			),
		);
	}

	/**
	 * Send a body and return what the logger received.
	 *
	 * @param string $method   Api method.
	 * @param array  $body     Request body.
	 * @param array  $response Status and body of the answer.
	 */
	private function get_logs_of( string $method, array $body, array $response = array( 201, '{"id":"ORDE_1"}' ) ): array {
		$GLOBALS['pagbank_test_logs']           = array();
		$GLOBALS['pagbank_test_http_requests']  = array();
		$GLOBALS['pagbank_test_http_responses'] = array( $response );

		( new Api( 'sandbox', 'pagbank_credit_card' ) )->$method( $body );

		$this->assertSame( $body, json_decode( $GLOBALS['pagbank_test_http_requests'][0][1]['body'], true ), 'the request itself is not masked' );

		return array_column( $GLOBALS['pagbank_test_logs'], 1 );
	}

	/**
	 * @dataProvider order_endpoints
	 */
	public function test_card_data_is_masked_in_the_logged_request( string $method ): void {
		$expected = self::card_body();
		$expected['charges'][0]['payment_method']['card']['cvv']           = '*****';
		$expected['charges'][1]['payment_method']['card']['encrypted']     = '*****';
		$expected['charges'][2]['payment_method']['card']['wallet']['key'] = '*****';

		$this->assertSame( $expected, $this->get_logs_of( $method, self::card_body() )[0][2]['body'] );
	}

	public function order_endpoints(): array {
		return array(
			'order'    => array( 'create_order' ),
			'checkout' => array( 'create_checkout' ),
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_card_data_is_masked_even_without_safe_logs(): void {
		define( 'PAGBANK_SAFE_REQUEST_LOG', false );

		$expected = self::card_body();
		$expected['charges'][0]['payment_method']['card']['cvv']       = '*****';
		$expected['charges'][1]['payment_method']['card']['encrypted'] = '*****';

		$this->assertSame( $expected, $this->get_logs_of( 'create_order', self::card_body() )[0][2]['body'], 'the wallet key follows the constant' );
	}

	public function test_card_data_echoed_by_a_response_is_masked(): void {
		$logs = $this->get_logs_of( 'create_order', self::card_body(), array( 400, (string) json_encode( self::card_body() ) ) );
		$card = $logs[1][2]['response_body']['charges'];

		$this->assertSame( '*****', $card[0]['payment_method']['card']['cvv'] );
		$this->assertSame( '*****', $card[1]['payment_method']['card']['encrypted'] );
	}

	public function test_a_body_without_card_data_is_logged_as_sent(): void {
		$body = array(
			'reference_id' => '1:abc',
			'qr_codes'     => array( array( 'amount' => array( 'value' => 100 ) ) ),
		);

		$this->assertSame( $body, $this->get_logs_of( 'create_order', $body )[0][2]['body'] );
	}
}
