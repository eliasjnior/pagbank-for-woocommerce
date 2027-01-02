<?php
/**
 * Tests for DeclineReasons.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\DeclineReasons;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class DeclineReasonsTest.
 */
class DeclineReasonsTest extends TestCase {

	/**
	 * Build a declined charge.
	 *
	 * @param string $code     payment_response.code.
	 * @param string $message  payment_response.message.
	 * @param array  $raw_data payment_response.raw_data.
	 */
	private function charge( string $code, string $message = 'MENSAGEM', array $raw_data = array() ): array {
		return array(
			'id'               => 'CHAR_123',
			'status'           => 'DECLINED',
			'payment_response' => array(
				'code'     => $code,
				'message'  => $message,
				'raw_data' => $raw_data,
			),
		);
	}

	/**
	 * @dataProvider flags_provider
	 *
	 * @param string $code      Decline code.
	 * @param array  $raw_data  Raw data.
	 * @param bool   $retryable Expected retryable flag.
	 * @param bool   $merchant  Expected requires_merchant_action flag.
	 */
	public function test_flags( string $code, array $raw_data, bool $retryable, bool $merchant ): void {
		$charge = $this->charge( $code, 'X', $raw_data );

		$this->assertSame( $retryable, DeclineReasons::is_retryable( $charge ) );
		$this->assertSame( $merchant, DeclineReasons::requires_merchant_action( $charge ) );
	}

	public function flags_provider(): array {
		return array(
			'antifraud'                 => array( '10000', array(), true, false ),
			'too many attempts'         => array( '10001', array(), false, false ),
			'malformed transaction'     => array( '10003', array(), false, true ),
			'transaction not permitted' => array( '10004', array(), false, true ),
			'insufficient funds'        => array( '20003', array( 'reason_code' => '51' ), true, false ),
			'invalid card data'         => array( '20007', array( 'reason_code' => '14' ), false, false ),
			'20017 invalid merchant'    => array( '20017', array( 'reason_code' => '03' ), false, true ),
			'20017 amex invalid merch.' => array( '20017', array( 'reason_code' => '109' ), false, true ),
			'20017 stolen card'         => array( '20017', array( 'reason_code' => '43' ), false, false ),
			'20017 policy'              => array(
				'20017',
				array(
					'reason_code'          => '83',
					'merchant_advice_code' => '03',
				),
				false,
				false,
			),
			'20017 without reason'      => array( '20017', array(), false, false ),
			'wrong password'            => array( '20101', array(), false, false ),
			'new password'              => array( '20102', array(), true, false ),
			'unlock card'               => array( '20301', array(), true, false ),
			'contact acquirer'          => array( '20999', array(), true, true ),
			'unknown code'              => array( '99999', array(), false, false ),
		);
	}

	public function test_antifraud_is_not_disclosed_to_the_customer(): void {
		$message = DeclineReasons::get_customer_message( $this->charge( '10000', 'NAO AUTORIZADO PELO PAGSEGURO' ) );

		$this->assertStringNotContainsStringIgnoringCase( 'fraude', $message );
		$this->assertStringNotContainsString( 'PAGSEGURO', $message );
	}

	public function test_merchant_problems_are_not_disclosed_to_the_customer(): void {
		foreach ( array( '10003', '10004', '20999' ) as $code ) {
			$message = DeclineReasons::get_customer_message( $this->charge( $code ) );

			$this->assertStringNotContainsStringIgnoringCase( 'loja', $message, $code );
			$this->assertStringNotContainsStringIgnoringCase( 'lojista', $message, $code );
		}

		$message = DeclineReasons::get_customer_message( $this->charge( '20017', 'X', array( 'reason_code' => '3' ) ) );
		$this->assertStringNotContainsStringIgnoringCase( 'comerciante', $message );
	}

	public function test_lost_or_stolen_card_is_not_disclosed_to_the_customer(): void {
		$message = DeclineReasons::get_customer_message( $this->charge( '20017', 'X', array( 'reason_code' => '41' ) ) );

		$this->assertStringNotContainsStringIgnoringCase( 'stolen', $message );
		$this->assertStringNotContainsStringIgnoringCase( 'lost', $message );
	}

	/**
	 * @dataProvider actionable_provider
	 *
	 * @param string $code     Decline code.
	 * @param string $expected Fragment the customer message must contain.
	 */
	public function test_actionable_codes_tell_the_customer_what_to_do( string $code, string $expected ): void {
		$this->assertStringContainsString( $expected, DeclineReasons::get_customer_message( $this->charge( $code ) ) );
	}

	public function actionable_provider(): array {
		return array(
			'insufficient funds' => array( '20003', 'balance or limit' ),
			'check card data'    => array( '20007', 'Check the card details' ),
			'invalid bin'        => array( '20116', 'Check the card details' ),
			'card error'         => array( '20117', 'another card' ),
			'use credit'         => array( '20113', 'credit card option' ),
			'use debit'          => array( '20114', 'debit card option' ),
			'wrong password'     => array( '20101', 'password' ),
			'unlock card'        => array( '20301', 'unlocked' ),
			'contact issuer'     => array( '20001', 'customer service' ),
			'installments'       => array( '20008', 'installments' ),
			'retry later'        => array( '20019', 'a few minutes' ),
		);
	}

	public function test_customer_message_falls_back_without_payment_response(): void {
		$message = DeclineReasons::get_customer_message( array( 'status' => 'DECLINED' ) );

		$this->assertNotSame( '', $message );
	}

	public function test_admin_note_contains_everything_pagbank_returned(): void {
		$note = DeclineReasons::get_admin_note(
			$this->charge(
				'20017',
				'TRANSACAO NAO PERMITIDA - NAO TENTE NOVAMENTE',
				array(
					'reason_code'          => '83',
					'merchant_advice_code' => '03',
				)
			)
		);

		$this->assertStringContainsString( 'CHAR_123', $note );
		$this->assertStringContainsString( '20017', $note );
		$this->assertStringContainsString( 'TRANSACAO NAO PERMITIDA - NAO TENTE NOVAMENTE', $note );
		$this->assertStringContainsString( '(reason_code):</b> 83', $note );
		$this->assertStringContainsString( 'Merchant advice code:</b> 03', $note );
		$this->assertStringContainsString( 'Retryable according to PagBank:</b> no', $note );
		$this->assertStringNotContainsString( 'Store action required', $note );
	}

	public function test_admin_note_asks_to_contact_pagbank_support_on_merchant_problems(): void {
		$note = DeclineReasons::get_admin_note( $this->charge( '20999', 'LOJISTA, CONTATE O ADQUIRENTE' ) );

		$this->assertStringContainsString( 'PagBank support', $note );
		$this->assertStringContainsString( 'Store action required', $note );
		$this->assertStringContainsString( 'Retryable according to PagBank:</b> yes', $note );
	}

	public function test_admin_note_omits_missing_raw_data_and_escapes_the_message(): void {
		$note = DeclineReasons::get_admin_note( $this->charge( '20003', '<script>' ) );

		$this->assertStringNotContainsString( 'reason_code', $note );
		$this->assertStringNotContainsString( 'Merchant advice code', $note );
		$this->assertStringNotContainsString( '<script>', $note );
	}

	public function test_order_note_is_added_once_per_charge(): void {
		$order  = new WC_Order();
		$charge = $this->charge( '20003' );

		$this->assertTrue( DeclineReasons::add_order_note( $order, $charge ) );
		$this->assertFalse( DeclineReasons::add_order_note( $order, $charge ) );

		$this->assertCount( 1, $order->notes );
		$this->assertSame( 'CHAR_123', $order->get_meta( DeclineReasons::NOTE_META_KEY ) );

		$charge['id'] = 'CHAR_456';
		DeclineReasons::add_order_note( $order, $charge );

		$this->assertCount( 2, $order->notes );
	}
}
