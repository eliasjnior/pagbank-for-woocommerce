<?php
/**
 * Tests for the PagBank API client.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ConnectAjaxApi;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Tests for the PagBank API client.
 */
class ApiTest extends TestCase {

	private const APPLICATION_ID = 'fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1';

	private const TOKEN_RESPONSE = '{"token_type":"Bearer","access_token":"new/access+token","refresh_token":"new-refresh","expires_in":31536000,"scope":"payments.read","account_id":"ACCO_1"}';

	protected function setUp(): void {
		$GLOBALS['pagbank_test_logs']           = array();
		$GLOBALS['pagbank_test_transients']     = array();
		$GLOBALS['pagbank_test_http_requests']  = array();
		$GLOBALS['pagbank_test_http_responses'] = array();
	}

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

	/**
	 * The refresh log keeps what diagnoses a failure, and the plugin still gets the real tokens.
	 */
	public function test_masks_the_tokens_of_a_successful_refresh_in_the_log(): void {
		$GLOBALS['pagbank_test_http_responses'] = array( array( 200, self::TOKEN_RESPONSE ) );

		$tokens = ( new Api( 'sandbox' ) )->refresh_access_token( 'old-refresh', 'sandbox', self::APPLICATION_ID );

		$this->assertSame( 'new/access+token', $tokens['access_token'] );
		$this->assertSame( 'new-refresh', $tokens['refresh_token'] );
		$this->assertSame(
			'{"grant_type":"refresh_token","refresh_token":"old-refresh"}',
			$GLOBALS['pagbank_test_http_requests'][0][1]['body']
		);

		list( $request, $response ) = $this->logged_contexts();

		$this->assertSame( 'https://sandbox.api.pagseguro.com/oauth2/refresh', $request['url'] );
		$this->assertSame(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => '*****',
			),
			$request['body']
		);
		$this->assertSame( 200, $response['response_code'] );
		$this->assertSame(
			array(
				'token_type'    => 'Bearer',
				'access_token'  => '*****',
				'refresh_token' => '*****',
				'expires_in'    => 31536000,
				'scope'         => 'payments.read',
				'account_id'    => 'ACCO_1',
			),
			$response['response_body']
		);
	}

	public function test_logs_the_whole_error_of_a_refused_refresh(): void {
		$error = array( 'error_messages' => array( array( 'code' => 'invalid_grant', 'description' => 'Invalid refresh token' ) ) );

		$GLOBALS['pagbank_test_http_responses'] = array( array( 400, json_encode( $error ) ) );

		$result = ( new Api( 'sandbox' ) )->refresh_access_token( 'old-refresh', 'sandbox', self::APPLICATION_ID );

		$this->assertTrue( is_wp_error( $result ) );

		list( $request, $response ) = $this->logged_contexts();

		$this->assertSame( '*****', $request['body']['refresh_token'] );
		$this->assertSame( 400, $response['response_code'] );
		$this->assertSame( $error, $response['response_body'] );
	}

	/**
	 * A body cut short is not JSON, so it is logged as text.
	 */
	public function test_masks_the_tokens_of_a_malformed_response_in_the_log(): void {
		$GLOBALS['pagbank_test_http_responses'] = array( array( 200, '{"access_token": "new-access","expires_in":10,"refresh_token":"new-ref' ) );

		( new Api( 'sandbox' ) )->refresh_access_token( 'old-refresh', 'sandbox', self::APPLICATION_ID );

		$this->assertSame(
			'{"access_token": "*****","expires_in":10,"refresh_token":"*****',
			$this->logged_contexts()[1]['response_body']
		);
	}

	public function test_masks_the_verifier_and_the_state_of_the_oauth_url_in_the_log(): void {
		$url = ( new Api( 'sandbox' ) )->get_oauth_url( 'https://example.com/callback?a=1', 'sandbox', 'nonce123', self::APPLICATION_ID );

		$this->assertStringStartsWith( 'https://connect.sandbox.pagseguro.uol.com.br/oauth2/authorize?scope=', $url );
		$this->assertStringContainsString( '&redirect_uri=https%3A%2F%2Fexample.com%2Fcallback%3Fa%3D1&', $url );
		$this->assertStringContainsString( '&state=nonce123&', $url );

		$context = $this->logged_contexts()[0];

		$this->assertSame( str_replace( 'state=nonce123', 'state=*****', $url ), $context['url'] );
		$this->assertSame( '*****', $context['code_verifier'] );
	}

	public function test_masks_the_callback_url_logged_with_an_oauth_error(): void {
		$method = new ReflectionMethod( ConnectAjaxApi::class, 'log_oauth_error' );
		$method->setAccessible( true );
		$method->invoke(
			( new ReflectionClass( ConnectAjaxApi::class ) )->newInstanceWithoutConstructor(),
			'OAuth error from PagBank',
			array(
				'error_code'   => 'access_denied',
				'callback_url' => '/wp-admin/admin-ajax.php?code=abc&state=nonce123&error=access_denied',
			)
		);

		$this->assertSame(
			array(
				'source'       => 'pagbank_oauth',
				'error_code'   => 'access_denied',
				'callback_url' => '/wp-admin/admin-ajax.php?code=*****&state=*****&error=access_denied',
			),
			$GLOBALS['pagbank_test_logs'][0][1][1]
		);
	}

	/**
	 * PAGBANK_LOG_OAUTH_REQUEST only adds the code exchange to the log; the values stay masked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_masks_the_code_exchange_when_it_is_logged(): void {
		define( 'PAGBANK_LOG_OAUTH_REQUEST', true );

		$this->exchange_code();

		list( $request, $response ) = $this->logged_contexts();

		$this->assertSame(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => '*****',
				'redirect_uri'  => 'https://example.com',
				'code_verifier' => '*****',
			),
			$request['body']
		);
		$this->assertSame( '*****', $response['response_body']['access_token'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_logs_the_real_values_when_the_safe_log_is_off(): void {
		define( 'PAGBANK_LOG_OAUTH_REQUEST', true );
		define( 'PAGBANK_SAFE_REQUEST_LOG', false );

		$this->exchange_code();

		list( $request, $response ) = $this->logged_contexts();

		$this->assertSame( 'the-code', $request['body']['code'] );
		$this->assertSame( 'new-refresh', $response['response_body']['refresh_token'] );
	}

	private function exchange_code(): void {
		set_transient( 'pagbank_oauth_code_verifier', 'the-verifier' );
		set_transient( 'pagbank_oauth_application_id', self::APPLICATION_ID );
		set_transient( 'pagbank_oauth_environment', 'sandbox' );

		$GLOBALS['pagbank_test_http_responses'] = array( array( 200, self::TOKEN_RESPONSE ) );

		$tokens = ( new Api( 'sandbox' ) )->get_access_token_from_oauth_code( 'https://example.com', 'the-code' );

		$this->assertSame( 'new/access+token', $tokens['access_token'] );
	}

	/**
	 * Entries of several requests are mixed in one log, so the answer repeats which one it is of.
	 */
	public function test_the_logged_answer_says_its_request(): void {
		$logs = $this->get_logs_of( 'create_order', self::card_body(), array( 400, '{"error_messages":[]}' ) );

		$this->assertSame( array( 'debug', 'Request to PagBank: POST /orders' ), array_slice( $logs[0], 0, 2 ) );
		$this->assertSame( array( 'error', 'Answer from PagBank to POST /orders: HTTP 400' ), array_slice( $logs[1], 0, 2 ) );
		$this->assertSame( 'POST /orders', $logs[1][2]['request'] );
		$this->assertIsInt( $logs[1][2]['duration_ms'] );
	}

	public function test_the_charge_lookup_the_sandbox_lacks_is_not_logged_as_an_error(): void {
		$levels = array();

		foreach ( array( 'sandbox', 'production' ) as $environment ) {
			$GLOBALS['pagbank_test_logs']           = array();
			$GLOBALS['pagbank_test_http_responses'] = array( array( 400, '<!doctype html>' ) );

			$this->assertInstanceOf( \WP_Error::class, ( new Api( $environment, 'pagbank_webhook' ) )->get_charge( 'CHAR_1', 'token' ) );

			$levels[ $environment ] = $GLOBALS['pagbank_test_logs'][1][1][0];
		}

		$this->assertSame(
			array(
				'sandbox'    => 'debug',
				'production' => 'error',
			),
			$levels
		);
	}

	/**
	 * Contexts the API client sent to the logger.
	 */
	private function logged_contexts(): array {
		return array_map(
			static function ( array $log ): array {
				return $log[1][2];
			},
			$GLOBALS['pagbank_test_logs']
		);
	}
}
