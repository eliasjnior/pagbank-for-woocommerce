<?php
/**
 * Wallets tests.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Wallets;
use PHPUnit\Framework\TestCase;

/**
 * Class WalletsTest.
 */
class WalletsTest extends TestCase {

	private const FIELD = 'pagbank_google_pay-token';

	protected function tearDown(): void {
		unset( $_POST[ self::FIELD ] );
	}

	/**
	 * A token shaped like Google's: JSON strings nested inside JSON, so it is full of backslashes.
	 */
	private function google_token(): string {
		return '{"signature":"MEU\u003d","intermediateSigningKey":{"signedKey":"{\"keyValue\":\"MF\\\\u003d\"}","signatures":["MEY="]},"protocolVersion":"ECv2","signedMessage":"{\"tag\":\"x\\\\u003d\"}"}';
	}

	public function test_posted_token_keeps_its_backslashes(): void {
		$_POST[ self::FIELD ] = $this->google_token();

		$token = Wallets::get_posted_token( self::FIELD );

		$this->assertSame( $this->google_token(), $token );
		$this->assertSame( array( 'tag' => 'x=' ), json_decode( json_decode( $token, true )['signedMessage'], true ) );
	}

	/**
	 * @dataProvider invalid_tokens
	 */
	public function test_rejects_what_is_not_a_json_object( $value ): void {
		$_POST[ self::FIELD ] = $value;

		$this->assertNull( Wallets::get_posted_token( self::FIELD ) );
	}

	public function invalid_tokens(): array {
		return array(
			'empty'        => array( '' ),
			'not json'     => array( 'token' ),
			'json scalar'  => array( '"token"' ),
			'empty object' => array( '{}' ),
			'array'        => array( array( 'token' ) ),
			'unslashed'    => array( stripslashes( $this->google_token() ) ),
		);
	}

	public function test_missing_token(): void {
		$this->assertNull( Wallets::get_posted_token( self::FIELD ) );
	}

	/**
	 * @dataProvider woocommerce_versions
	 */
	public function test_minimum_woocommerce_version( ?string $version, bool $expected ): void {
		$this->assertSame( $expected, Wallets::is_woocommerce_version_supported( $version ) );
	}

	public function woocommerce_versions(): array {
		return array(
			'unknown'        => array( null, false ),
			'oldest allowed' => array( '9.9.0', false ),
			'just below'     => array( '10.5.3', false ),
			'minimum'        => array( '10.6.0', true ),
			'newer'          => array( '11.4.1', true ),
		);
	}

	/**
	 * @dataProvider merchant_ids
	 */
	public function test_google_merchant_id_format( string $merchant_id, bool $expected ): void {
		$this->assertSame( $expected, Wallets::is_valid_google_merchant_id( $merchant_id ) );
	}

	public function merchant_ids(): array {
		return array(
			'console id'        => array( 'BCR2DN4TZ6Q2XABC', true ),
			'numeric id'        => array( '12345678901234567890', true ),
			'surrounding space' => array( ' BCR2DN4TZ6Q2XABC ', true ),
			'empty'             => array( '', false ),
			'too short'         => array( 'BCR2DN', false ),
			'pagbank account'   => array( 'ACCO_01234567-8901-2345-6789-012345678901', false ),
			'inner space'       => array( 'BCR2DN 4TZ6Q2XABC', false ),
		);
	}

	public function test_google_auth_methods(): void {
		$this->assertSame( array( 'PAN_ONLY', 'CRYPTOGRAM_3DS' ), Wallets::get_google_auth_methods( false ) );
		$this->assertSame( array( 'CRYPTOGRAM_3DS' ), Wallets::get_google_auth_methods( true ) );
	}

	public function test_requirement_errors(): void {
		$this->assertSame( array(), Wallets::describe_unmet_requirements( '10.6.0', true, 'BRL', true ) );
		$this->assertCount( 1, Wallets::describe_unmet_requirements( '10.5.0', true, 'BRL', true ) );
		$this->assertCount( 1, Wallets::describe_unmet_requirements( '10.6.0', false, 'BRL', true ) );
		$this->assertCount( 1, Wallets::describe_unmet_requirements( '10.6.0', true, 'USD', true ) );
		$this->assertCount( 1, Wallets::describe_unmet_requirements( '10.6.0', true, 'BRL', false ) );
		$this->assertCount( 4, Wallets::describe_unmet_requirements( null, false, 'USD', false ) );
	}

	public function test_masks_wallet_keys_only(): void {
		$body = array(
			'reference_id' => '1:abc',
			'charges'      => array(
				array(
					'payment_method' => array(
						'type' => 'CREDIT_CARD',
						'card' => array(
							'wallet' => array(
								'type' => 'GOOGLE_PAY',
								'key'  => $this->google_token(),
							),
						),
					),
				),
			),
		);

		$masked = Wallets::mask_keys( $body );

		$this->assertSame( '*****', $masked['charges'][0]['payment_method']['card']['wallet']['key'] );
		$this->assertSame( 'GOOGLE_PAY', $masked['charges'][0]['payment_method']['card']['wallet']['type'] );
		$this->assertSame( '1:abc', $masked['reference_id'] );
	}

	public function test_leaves_bodies_without_a_wallet_alone(): void {
		$body = array( 'charges' => array( array( 'payment_method' => array( 'type' => 'PIX' ) ) ) );

		$this->assertSame( $body, Wallets::mask_keys( $body ) );
		$this->assertSame( array( 'grant_type' => 'x' ), Wallets::mask_keys( array( 'grant_type' => 'x' ) ) );
	}
}
