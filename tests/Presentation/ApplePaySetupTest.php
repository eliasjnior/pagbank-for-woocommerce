<?php
/**
 * ApplePaySetup and ApplePaySession tests.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\ApplePaySession;
use PagBank_WooCommerce\Presentation\ApplePaySetup;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Class ApplePaySetupTest.
 */
class ApplePaySetupTest extends TestCase {

	private const NOW = 1800000000;
	private const DAY = 86400;

	/**
	 * Issue a certificate for a request, as Apple does.
	 */
	private function issue( string $csr ): string {
		openssl_x509_export( openssl_csr_sign( $csr, null, openssl_pkey_new( array( 'private_key_bits' => 2048 ) ), 30, array( 'digest_alg' => 'sha256' ) ), $pem );

		return $pem;
	}

	private function request( array $subject ): array {
		$key = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
		$csr = openssl_csr_new( $subject, $key, array( 'digest_alg' => 'sha256' ) );
		openssl_csr_export( $csr, $pem );

		return array( 'csr' => $pem );
	}

	private function der( string $pem ): string {
		return base64_decode( preg_replace( '/-----[A-Z ]+-----|\s/', '', $pem ) );
	}

	public function test_identity_request_has_a_matching_private_key(): void {
		$request = ApplePaySetup::create_identity_request();

		$this->assertStringContainsString( 'BEGIN CERTIFICATE REQUEST', $request['csr'] );
		$this->assertSame(
			openssl_pkey_get_details( openssl_pkey_get_private( $request['key'] ) )['key'],
			ApplePaySetup::get_request_public_key( $request['csr'] )
		);
	}

	public function test_reads_der_and_pem(): void {
		$request = $this->request( array( 'UID' => 'merchant.com.example' ) );
		$pem     = $this->issue( $request['csr'] );

		foreach ( array( $pem, $this->der( $pem ) ) as $contents ) {
			$certificate = ApplePaySetup::read_certificate( $contents );

			$this->assertIsArray( $certificate );
			$this->assertSame( 'merchant.com.example', $certificate['merchant_id'] );
			$this->assertSame( ApplePaySetup::get_request_public_key( $request['csr'] ), $certificate['public_key'] );
			$this->assertGreaterThan( time(), $certificate['expires_at'] );
		}
	}

	public function test_rejects_other_files(): void {
		$other = $this->issue( $this->request( array( 'commonName' => 'example.com' ) )['csr'] );

		$this->assertInstanceOf( WP_Error::class, ApplePaySetup::read_certificate( 'not a certificate' ) );
		$this->assertInstanceOf( WP_Error::class, ApplePaySetup::read_certificate( '' ) );
		$this->assertInstanceOf( WP_Error::class, ApplePaySetup::read_certificate( $other ) );
	}

	public function test_certificate_must_come_from_the_pending_request(): void {
		$identity    = $this->request( array( 'UID' => 'merchant.com.example' ) );
		$processing  = $this->request( array( 'UID' => 'merchant.com.example' ) );
		$setup       = array(
			'identity_request'   => $identity,
			'processing_request' => $processing,
		);
		$certificate = ApplePaySetup::read_certificate( $this->issue( $identity['csr'] ) );
		$now         = time();

		$this->assertTrue( ApplePaySetup::check_certificate( 'identity', $certificate, $setup, $now ) );
		$this->assertStringContainsString( 'swapped', ApplePaySetup::check_certificate( 'processing', $certificate, $setup, $now )->get_error_message() );
		$this->assertStringContainsString( 'was not created from', ApplePaySetup::check_certificate( 'identity', $certificate, array( 'identity_request' => $processing ), $now )->get_error_message() );
		$this->assertStringContainsString( 'Download the request', ApplePaySetup::check_certificate( 'identity', $certificate, array(), $now )->get_error_message() );
		$this->assertStringContainsString( 'expired', ApplePaySetup::check_certificate( 'identity', $certificate, $setup, $now + 31 * self::DAY )->get_error_message() );
	}

	private function setup_data( array $processing = array(), array $identity = array() ): array {
		return array(
			'processing' => array_merge(
				array(
					'merchant_id' => 'merchant.a',
					'expires_at'  => self::NOW + 90 * self::DAY,
					'account_id'  => 'ACCO_1',
				),
				$processing
			),
			'identity'   => array_merge(
				array(
					'merchant_id' => 'merchant.a',
					'expires_at'  => self::NOW + 90 * self::DAY,
				),
				$identity
			),
		);
	}

	public function test_problems(): void {
		$count = fn( array $setup ) => count( ApplePaySetup::get_problems( $setup, 'ACCO_1', self::NOW ) );

		$this->assertSame( 0, $count( $this->setup_data() ) );
		$this->assertSame( 2, $count( array() ) );
		$this->assertSame( 1, $count( $this->setup_data( array( 'expires_at' => self::NOW ) ) ) );
		$this->assertSame( 1, $count( $this->setup_data( array(), array( 'expires_at' => self::NOW ) ) ) );
		$this->assertSame( 1, $count( $this->setup_data( array( 'account_id' => 'ACCO_2' ) ) ) );
		$this->assertSame( 1, $count( $this->setup_data( array( 'merchant_id' => 'merchant.b' ) ) ) );
	}

	public function test_upcoming_expiration(): void {
		$soon = self::NOW + 10 * self::DAY;

		$this->assertNull( ApplePaySetup::get_upcoming_expiration( array(), self::NOW ) );
		$this->assertNull( ApplePaySetup::get_upcoming_expiration( $this->setup_data(), self::NOW ) );
		$this->assertSame( $soon, ApplePaySetup::get_upcoming_expiration( $this->setup_data( array(), array( 'expires_at' => $soon ) ), self::NOW ) );
	}

	public function test_domain_file(): void {
		$this->assertTrue( ApplePaySetup::is_valid_domain_file( str_repeat( '7B227073', 50 ) . "\n" ) );
		$this->assertFalse( ApplePaySetup::is_valid_domain_file( '' ) );
		$this->assertFalse( ApplePaySetup::is_valid_domain_file( '<html><script>alert(1)</script></html>' . str_repeat( 'a', 50 ) ) );
		$this->assertTrue( ApplePaySetup::is_domain_file_path( '/.well-known/apple-developer-merchantid-domain-association' ) );
		$this->assertTrue( ApplePaySetup::is_domain_file_path( '/.well-known/apple-developer-merchantid-domain-association.txt' ) );
		$this->assertFalse( ApplePaySetup::is_domain_file_path( '/.well-known/other' ) );
	}

	/**
	 * @dataProvider endpoint_cases
	 */
	public function test_endpoint_only_accepts_apple( string $url, string $environment, ?string $host ): void {
		$this->assertSame( $host ? "https://{$host}/paymentservices/paymentSession" : null, ApplePaySession::get_endpoint( $url, $environment ) );
	}

	public function endpoint_cases(): array {
		$live = 'apple-pay-gateway.apple.com';
		$test = 'apple-pay-gateway-cert.apple.com';

		return array(
			'production'               => array( "https://{$live}/paymentservices/startSession", 'production', $live ),
			'test host in production'  => array( "https://{$test}/paymentservices/startSession", 'production', null ),
			'test host in sandbox'     => array( "https://{$test}/paymentservices/startSession", 'sandbox', $test ),
			'path is not followed'     => array( "https://{$live}/other?x=1", 'sandbox', $live ),
			'suffix'                   => array( "https://{$live}.evil.com/", 'sandbox', null ),
			'user info'                => array( "https://{$live}@evil.com/", 'sandbox', null ),
			'internal address'         => array( 'http://169.254.169.254/', 'sandbox', null ),
			'empty'                    => array( '', 'sandbox', null ),
			'garbage'                  => array( 'http:///', 'sandbox', null ),
		);
	}
}
