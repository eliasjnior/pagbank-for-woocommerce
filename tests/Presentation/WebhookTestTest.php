<?php
/**
 * Tests for WebhookTest: what each answer to the test means, and who can answer it.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\WebhookTest;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Class WebhookTestTest.
 */
class WebhookTestTest extends TestCase {

	private const TOKEN = '0123456789abcdef0123456789abcdef';

	protected function setUp(): void {
		$GLOBALS['pagbank_test_transients'] = array( 'pagbank_webhook_test' => self::TOKEN );
	}

	protected function tearDown(): void {
		$GLOBALS['pagbank_test_transients'] = array();
	}

	/**
	 * @dataProvider answer_provider
	 */
	public function test_explains_the_answer( string $expected, int $status, string $body = '', array $headers = array() ): void {
		$this->assertSame( $expected, WebhookTest::classify( null, $status, $headers, $body, self::TOKEN ) );
	}

	public function answer_provider(): array {
		$cloudflare = array( 'cf-ray' => '8f0-GRU' );

		return array(
			'ModSecurity'                    => array( 'blocked', 403, '<h1>Forbidden</h1>' ),
			'ModSecurity of old hostings'    => array( 'blocked', 406, 'Not Acceptable! Mod_Security' ),
			'method refused'                 => array( 'blocked', 405 ),
			'rate limit'                     => array( 'blocked', 429 ),
			'Cloudflare challenge'           => array( 'cloudflare', 403, '', array( 'cf-mitigated' => 'challenge' ) ),
			'Cloudflare block'               => array( 'cloudflare', 403, 'Attention Required! | Cloudflare', $cloudflare ),
			'hosting block after Cloudflare' => array( 'blocked', 403, 'Mod_Security', $cloudflare ),
			'password'                       => array( 'password', 401 ),
			'redirect'                       => array( 'redirect', 301 ),
			'not found'                      => array( 'not_found', 404 ),
			'maintenance'                    => array( 'server_error', 503 ),
			'PHP error'                      => array( 'server_error', 500 ),
			'cached page'                    => array( 'unexpected', 200, '<html></html>' ),
			'request repeated back'          => array( 'unexpected', 200, '{"pagbank_webhook_test":"' . self::TOKEN . '"}' ),
			'default answer of WooCommerce'  => array( 'unexpected', 200, '-1' ),
		);
	}

	/**
	 * @dataProvider error_provider
	 */
	public function test_explains_a_failed_connection( string $expected, string $message ): void {
		$this->assertSame( $expected, WebhookTest::classify( new WP_Error( 'http_request_failed', $message ), 0, array(), '', self::TOKEN ) );
	}

	public function error_provider(): array {
		return array(
			'expired certificate' => array( 'certificate', 'cURL error 60: SSL certificate problem: certificate has expired' ),
			'timeout'             => array( 'unreachable', 'cURL error 28: Operation timed out after 20001 milliseconds' ),
			'slow handshake'      => array( 'unreachable', 'cURL error 28: SSL connection timeout' ),
			'refused'             => array( 'unreachable', 'cURL error 7: Failed to connect' ),
		);
	}

	public function test_the_plugin_proves_that_it_got_the_test(): void {
		$answer = WebhookTest::get_answer( array( 'reference_id' => '0:' . self::TOKEN ) );

		$this->assertIsArray( $answer );
		$this->assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( $answer ) );
		$this->assertSame( 'ok', WebhookTest::classify( null, 200, array(), (string) wp_json_encode( $answer ), self::TOKEN ) );
	}

	/**
	 * @dataProvider other_webhook_provider
	 */
	public function test_leaves_the_other_webhooks_alone( $payload ): void {
		$this->assertNull( WebhookTest::get_answer( $payload ) );
	}

	public function other_webhook_provider(): array {
		return array(
			'order'         => array( array( 'reference_id' => '12:' . self::TOKEN ) ),
			'another token' => array( array( 'reference_id' => '0:' . str_repeat( 'f', 32 ) ) ),
			'no token'      => array( array( 'reference_id' => '0:' ) ),
			'not text'      => array( array( 'reference_id' => array( '0:' ) ) ),
			'empty'         => array( null ),
		);
	}

	public function test_no_test_under_way(): void {
		$GLOBALS['pagbank_test_transients'] = array();

		$this->assertNull( WebhookTest::get_answer( array( 'reference_id' => '0:' . self::TOKEN ) ) );
		$this->assertNull( WebhookTest::get_answer( array( 'reference_id' => '0:' ) ) );
	}
}
