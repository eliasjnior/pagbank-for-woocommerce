<?php
/**
 * Tests for ThreeDSAuthentication.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;
use PHPUnit\Framework\TestCase;

/**
 * Class ThreeDSAuthenticationTest.
 */
class ThreeDSAuthenticationTest extends TestCase {

	/**
	 * Build a charge as returned by /orders, with an optional authentication status.
	 *
	 * @param mixed $status Value of authentication_method.status, or null to omit it.
	 */
	private static function charge( $status = null ): array {
		$authentication_method = array(
			'type' => 'THREEDS',
			'id'   => '3DS_15CB7893-4D23-44FA-97B7-AC1BE516D418',
		);

		if ( null !== $status ) {
			$authentication_method['status'] = $status;
		}

		return array(
			'id'             => 'CHAR_1',
			'status'         => 'PAID',
			'payment_method' => array(
				'type'                  => 'CREDIT_CARD',
				'authentication_method' => $authentication_method,
			),
		);
	}

	/**
	 * Classifies the charges seen in production and the edge cases around them.
	 *
	 * @dataProvider classify_provider
	 *
	 * @param array  $charge     Charge.
	 * @param bool   $without_id Whether the checkout reported AUTH_NOT_SUPPORTED.
	 * @param string $expected   Expected status.
	 */
	public function test_classify( array $charge, bool $without_id, string $expected ): void {
		$this->assertSame( $expected, ThreeDSAuthentication::classify( $charge, $without_id ) );
	}

	/**
	 * Cases for test_classify.
	 */
	public function classify_provider(): array {
		return array(
			'authenticated (order 762)'         => array( self::charge( 'AUTHENTICATED' ), false, 'AUTHENTICATED' ),
			'not authenticated (order 763)'     => array( self::charge( 'NOT_AUTHENTICATED' ), false, 'NOT_AUTHENTICATED' ),
			'lowercase status'                  => array( self::charge( 'authenticated' ), false, 'AUTHENTICATED' ),
			'other status kept as is'           => array( self::charge( 'AUTHENTICATION_ATTEMPTED' ), false, 'AUTHENTICATION_ATTEMPTED' ),
			'status stripped of odd characters' => array( self::charge( '<b>NOT_AUTH</b>' ), false, 'BNOT_AUTHB' ),
			'missing status'                    => array( self::charge(), false, 'UNKNOWN' ),
			'empty status'                      => array( self::charge( '' ), false, 'UNKNOWN' ),
			'non-string status'                 => array( self::charge( array( 'x' ) ), false, 'UNKNOWN' ),
			'no authentication method'          => array( array( 'payment_method' => array() ), false, 'UNKNOWN' ),
			'card not eligible for 3DS'         => array( array( 'payment_method' => array() ), true, 'AUTH_NOT_SUPPORTED' ),
		);
	}

	/**
	 * A saved card authenticates on every purchase unless the store asks only once and it already did.
	 *
	 * @dataProvider saved_card_provider
	 *
	 * @param bool   $enabled  Whether the gateway uses 3DS.
	 * @param string $mode     Setting for saved cards.
	 * @param string $status   Status stored on the card.
	 * @param bool   $expected Expected result.
	 */
	public function test_saved_card_requires_authentication( bool $enabled, string $mode, string $status, bool $expected ): void {
		$this->assertSame( $expected, ThreeDSAuthentication::saved_card_requires_authentication( $enabled, $mode, $status ) );
	}

	/**
	 * Cases for test_saved_card_requires_authentication.
	 */
	public function saved_card_provider(): array {
		return array(
			'3DS disabled'                          => array( false, 'every_purchase', '', false ),
			'every purchase, new to 3DS'            => array( true, 'every_purchase', '', true ),
			'every purchase, already authenticated' => array( true, 'every_purchase', 'AUTHENTICATED', true ),
			'once, saved before 3DS was enabled'    => array( true, 'once', '', true ),
			'once, already authenticated'           => array( true, 'once', 'AUTHENTICATED', false ),
			'once, issuer did not authenticate'     => array( true, 'once', 'NOT_AUTHENTICATED', true ),
			'unknown mode falls back to always'     => array( true, '', 'AUTHENTICATED', true ),
		);
	}

	/**
	 * Only AUTHENTICATED shifts the liability to the issuer.
	 */
	public function test_is_liability_shifted(): void {
		$this->assertTrue( ThreeDSAuthentication::is_liability_shifted( 'AUTHENTICATED' ) );
		$this->assertFalse( ThreeDSAuthentication::is_liability_shifted( 'NOT_AUTHENTICATED' ) );
		$this->assertFalse( ThreeDSAuthentication::is_liability_shifted( 'AUTH_NOT_SUPPORTED' ) );
		$this->assertFalse( ThreeDSAuthentication::is_liability_shifted( 'UNKNOWN' ) );
	}

	/**
	 * Refuses every unauthenticated outcome unless the store accepts them.
	 *
	 * @dataProvider should_reject_provider
	 *
	 * @param bool   $allow    Whether the store accepts payments without 3DS authentication.
	 * @param string $status   Classified status.
	 * @param bool   $expected Expected result.
	 */
	public function test_should_reject( bool $allow, string $status, bool $expected ): void {
		$this->assertSame( $expected, ThreeDSAuthentication::should_reject( $allow, $status ) );
	}

	/**
	 * Cases for test_should_reject.
	 */
	public function should_reject_provider(): array {
		return array(
			'authenticated, store requires it'     => array( false, 'AUTHENTICATED', false ),
			'not authenticated, store requires it' => array( false, 'NOT_AUTHENTICATED', true ),
			'unknown, store requires it'           => array( false, 'UNKNOWN', true ),
			'other status, store requires it'      => array( false, 'AUTHENTICATION_ATTEMPTED', true ),
			'not eligible, store requires it'      => array( false, 'AUTH_NOT_SUPPORTED', true ),
			'authenticated, store accepts any'     => array( true, 'AUTHENTICATED', false ),
			'not authenticated, store accepts any' => array( true, 'NOT_AUTHENTICATED', false ),
			'not eligible, store accepts any'      => array( true, 'AUTH_NOT_SUPPORTED', false ),
		);
	}

	/**
	 * Reads the setting, falling back to its legacy key, and requires 3DS to be on.
	 *
	 * @dataProvider settings_provider
	 *
	 * @param array $settings Gateway settings.
	 * @param bool  $expected Expected result.
	 */
	public function test_is_unauthenticated_allowed( array $settings, bool $expected ): void {
		$this->assertSame( $expected, ThreeDSAuthentication::is_unauthenticated_allowed( $settings ) );
	}

	/**
	 * Cases for test_is_unauthenticated_allowed.
	 */
	public function settings_provider(): array {
		return array(
			'off by default'                => array( array( 'threeds_enabled' => 'yes' ), false ),
			'on'                            => array(
				array(
					'threeds_enabled'               => 'yes',
					'threeds_allow_unauthenticated' => 'yes',
				),
				true,
			),
			'off'                           => array(
				array(
					'threeds_enabled'               => 'yes',
					'threeds_allow_unauthenticated' => 'no',
				),
				false,
			),
			'3DS disabled'                  => array(
				array(
					'threeds_enabled'               => 'no',
					'threeds_allow_unauthenticated' => 'yes',
				),
				false,
			),
			'legacy key on'                 => array(
				array(
					'threeds_enabled'           => 'yes',
					'threeds_allow_unsupported' => 'yes',
				),
				true,
			),
			'new key wins over legacy key'  => array(
				array(
					'threeds_enabled'               => 'yes',
					'threeds_allow_unauthenticated' => 'no',
					'threeds_allow_unsupported'     => 'yes',
				),
				false,
			),
			'legacy key on, 3DS disabled'   => array(
				array(
					'threeds_enabled'           => 'no',
					'threeds_allow_unsupported' => 'yes',
				),
				false,
			),
		);
	}

	/**
	 * Copies the legacy key only when the new one was never saved.
	 */
	public function test_migrate_legacy_option(): void {
		$this->assertSame(
			array(
				'threeds_allow_unsupported'     => 'yes',
				'threeds_allow_unauthenticated' => 'yes',
			),
			ThreeDSAuthentication::migrate_legacy_option( array( 'threeds_allow_unsupported' => 'yes' ) )
		);

		$settings = array(
			'threeds_allow_unsupported'     => 'yes',
			'threeds_allow_unauthenticated' => 'no',
		);
		$this->assertSame( $settings, ThreeDSAuthentication::migrate_legacy_option( $settings ) );
		$this->assertSame( array(), ThreeDSAuthentication::migrate_legacy_option( array() ) );
	}

	/**
	 * A webhook never marks paid a charge the checkout would have refused.
	 *
	 * @dataProvider webhook_provider
	 *
	 * @param string $required      REQUIRED_META.
	 * @param string $stored_status STATUS_META.
	 * @param array  $charge        Canonical charge.
	 * @param bool   $expected      Expected result.
	 */
	public function test_can_complete_from_webhook( string $required, string $stored_status, array $charge, bool $expected ): void {
		$this->assertSame( $expected, ThreeDSAuthentication::can_complete_from_webhook( 'pagbank_credit_card', $required, $stored_status, $charge ) );
	}

	/**
	 * Cases for test_can_complete_from_webhook.
	 */
	public function webhook_provider(): array {
		return array(
			'not required (3DS off, saved card, debit)'  => array( '', '', self::charge(), true ),
			'not required, charge not authenticated'     => array( '', 'NOT_AUTHENTICATED', self::charge( 'NOT_AUTHENTICATED' ), true ),
			'required, charge authenticated'             => array( 'yes', '', self::charge( 'AUTHENTICATED' ), true ),
			'required, charge not authenticated'         => array( 'yes', '', self::charge( 'NOT_AUTHENTICATED' ), false ),
			'required, rejected at checkout'             => array( 'yes', 'NOT_AUTHENTICATED', self::charge( 'NOT_AUTHENTICATED' ), false ),
			'required, no status anywhere (race)'        => array( 'yes', '', self::charge(), false ),
			'required, no status, checkout authenticated' => array( 'yes', 'AUTHENTICATED', self::charge(), true ),
			'required, paid by Pix'                      => array( 'yes', 'NOT_AUTHENTICATED', array( 'payment_method' => array( 'type' => 'PIX' ) ), true ),
			'required, credit card'                      => array( 'yes', '', array( 'payment_method' => array( 'type' => 'CREDIT_CARD' ) ), false ),
			'required, empty type'                       => array( 'yes', '', array( 'payment_method' => array( 'type' => '' ) ), false ),
			'required, charge contradicts stored status' => array( 'yes', 'AUTHENTICATED', self::charge( 'NOT_AUTHENTICATED' ), false ),
		);
	}

	/**
	 * The description tells who bears fraud chargebacks, without the raw status.
	 */
	public function test_describe(): void {
		$store_is_responsible = 'the store is responsible';

		$this->assertStringContainsString( 'issuer', ThreeDSAuthentication::describe( 'AUTHENTICATED' ) );
		$this->assertStringNotContainsString( $store_is_responsible, ThreeDSAuthentication::describe( 'AUTHENTICATED' ) );

		foreach ( array( 'NOT_AUTHENTICATED', 'AUTH_NOT_SUPPORTED', 'UNKNOWN', 'SOME_NEW_STATUS' ) as $status ) {
			$this->assertStringContainsString( $store_is_responsible, ThreeDSAuthentication::describe( $status ) );
			$this->assertStringNotContainsString( $status, ThreeDSAuthentication::describe( $status ) );
		}
	}

	/**
	 * Orders without the liability shift are flagged while there is something to review.
	 *
	 * @dataProvider provide_flagged_orders
	 *
	 * @param string $payment_method Payment method of the order.
	 * @param string $threeds_status Stored 3DS status.
	 * @param string $order_status   Order status.
	 * @param bool   $expected       Expected result.
	 */
	public function test_should_flag_order( string $payment_method, string $threeds_status, string $order_status, bool $expected ): void {
		$this->assertSame( $expected, ThreeDSAuthentication::should_flag_order( $payment_method, $threeds_status, $order_status ) );
	}

	/**
	 * Cases for test_should_flag_order.
	 */
	public static function provide_flagged_orders(): array {
		return array(
			'not authenticated'                 => array( 'pagbank_credit_card', 'NOT_AUTHENTICATED', 'processing', true ),
			'card not eligible'                 => array( 'pagbank_credit_card', 'AUTH_NOT_SUPPORTED', 'processing', true ),
			'status not reported'               => array( 'pagbank_credit_card', 'UNKNOWN', 'processing', true ),
			'charge that could not be cancelled' => array( 'pagbank_credit_card', 'NOT_AUTHENTICATED', 'on-hold', true ),
			'custom order status'               => array( 'pagbank_credit_card', 'NOT_AUTHENTICATED', 'separating', true ),
			'authenticated'                     => array( 'pagbank_credit_card', 'AUTHENTICATED', 'processing', false ),
			'no 3DS'                            => array( 'pagbank_credit_card', '', 'processing', false ),
			'failed'                            => array( 'pagbank_credit_card', 'NOT_AUTHENTICATED', 'failed', false ),
			'cancelled'                         => array( 'pagbank_credit_card', 'NOT_AUTHENTICATED', 'cancelled', false ),
			'refunded'                          => array( 'pagbank_credit_card', 'NOT_AUTHENTICATED', 'refunded', false ),
			'refused card, then paid with Pix'  => array( 'pagbank_pix', 'NOT_AUTHENTICATED', 'processing', false ),
		);
	}
}
