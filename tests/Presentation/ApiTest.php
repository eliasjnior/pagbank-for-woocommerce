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
}
