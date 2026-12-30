<?php
/**
 * Tests for ChargeRefund: idempotency keys across attempts and background retries.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Error;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.

/**
 * Api that answers from a queue and records the idempotency keys.
 */
class FakeRefundApi extends Api {

	public $keys   = array();
	public $charge = null;
	public $answers;

	public function __construct( array $answers ) {
		$this->answers = $answers;
	}

	public function refund( string $charge_id, float $amount, ?string $idempotency_key = null, ?array $debits = null ) {
		$this->keys[] = $idempotency_key;

		return array_shift( $this->answers );
	}

	public function get_charge( string $charge_id, ?string $access_token = null ) {
		return $this->charge ?? new WP_Error( 'pagbank_get_charge_failed' );
	}
}

/**
 * Class ChargeRefundTest.
 */
class ChargeRefundTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_scheduled'] = array();
		$GLOBALS['pagbank_test_mails']     = array();
	}

	private static function charge( string $status, int $refunded ): array {
		return array(
			'id'     => 'CHAR_1',
			'status' => $status,
			'amount' => array(
				'value'   => 5000,
				'summary' => array( 'refunded' => $refunded ),
			),
		);
	}

	private static function refused( string $code ): WP_Error {
		return new WP_Error( 'pagbank_charge_refund_failed', $code, array( 'error_messages' => array( array( 'code' => $code ) ) ) );
	}

	public function test_a_refused_refund_does_not_reuse_its_key(): void {
		$order = new WC_Order();
		$api   = new FakeRefundApi( array( self::refused( '40008' ), self::charge( 'PAID', 1000 ), self::charge( 'PAID', 2000 ) ) );

		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
		$this->assertIsArray( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) );
		$this->assertIsArray( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) );
		$this->assertCount( 3, array_unique( $api->keys ) );
	}

	/**
	 * @dataProvider unanswered_provider
	 */
	public function test_a_refund_without_a_final_answer_keeps_its_key( WP_Error $error ): void {
		$order = new WC_Order();
		$api   = new FakeRefundApi( array( $error, self::charge( 'PAID', 1000 ) ) );

		ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 );
		ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 );

		$this->assertCount( 1, array_unique( $api->keys ) );
	}

	public function unanswered_provider(): array {
		return array(
			'timeout'        => array( new WP_Error( 'http_request_failed', 'cURL error 28' ) ),
			'error page'     => array( new WP_Error( 'pagbank_charge_refund_failed', '', null ) ),
			'internal error' => array( self::refused( '50000' ) ),
		);
	}

	public function test_a_used_key_is_a_success_when_the_earlier_refund_went_through(): void {
		$order       = new WC_Order( 1, '', true, array( '_pagbank_refunded_amount' => 500 ) );
		$api         = new FakeRefundApi( array( self::refused( '40005' ) ) );
		$api->charge = self::charge( 'PAID', 1500 );

		$this->assertSame( $api->charge, ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) );
	}

	public function test_a_used_key_is_replaced_when_nothing_was_refunded(): void {
		$order       = new WC_Order( 1, '', true, array( '_pagbank_refunded_amount' => 1000 ) );
		$api         = new FakeRefundApi( array( self::refused( '40005' ), self::charge( 'PAID', 2000 ) ) );
		$api->charge = self::charge( 'PAID', 1000 );

		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
		$this->assertIsArray( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) );
		$this->assertCount( 2, array_unique( $api->keys ) );
	}

	public function test_a_used_key_stays_when_the_dashboard_also_refunded(): void {
		$order       = new WC_Order();
		$api         = new FakeRefundApi( array( self::refused( '40005' ), self::refused( '40005' ) ) );
		$api->charge = self::charge( 'PAID', 2000 );

		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
		$this->assertCount( 1, array_unique( $api->keys ) );
	}

	public function test_a_used_key_of_a_sub_order_proves_nothing(): void {
		$order            = new WC_Order();
		$order->parent_id = 10;

		$api         = new FakeRefundApi( array( self::refused( '40005' ) ) );
		$api->charge = self::charge( 'PAID', 1000 );

		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
	}

	public function test_a_used_key_of_a_parent_with_sub_orders_proves_nothing(): void {
		$order            = new WC_Order();
		$order->meta['has_sub_order'] = true;

		$api         = new FakeRefundApi( array( self::refused( '40005' ) ) );
		$api->charge = self::charge( 'PAID', 1000 );

		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
	}

	public function test_a_used_key_stays_while_the_charge_cannot_be_read(): void {
		$order = new WC_Order();
		$api   = new FakeRefundApi( array( self::refused( '40005' ) ) );

		$this->assertTrue( is_wp_error( ChargeRefund::refund( $api, $order, 'CHAR_1', 10.0 ) ) );
		$this->assertSame( '', $order->get_meta( ChargeRefund::ATTEMPT_META ) );
		$this->assertSame( ApiHelpers::get_refund_idempotency_key( 'CHAR_1', 10.0, $order->get_id() . '|0' ), $api->keys[0] );
	}

	public function test_schedules_a_retry_only_when_refused(): void {
		$order = new WC_Order( 7 );
		$api   = new FakeRefundApi( array( self::charge( 'CANCELED', 100 ), self::refused( '40008' ) ) );

		$this->assertTrue( ChargeRefund::refund_or_schedule( $api, $order, 'CHAR_1', 100, ChargeRefund::REASON_CARD_CHECK, 'sandbox' ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );

		$this->assertFalse( ChargeRefund::refund_or_schedule( $api, $order, 'CHAR_1', 100, ChargeRefund::REASON_CARD_CHECK, 'sandbox' ) );
		$this->assertSame( array( 7, 'CHAR_1', 100, 'card_check', 'sandbox', 0 ), $GLOBALS['pagbank_test_scheduled'][0]['args'] );
	}

	public function test_a_retry_that_refunds_leaves_a_note(): void {
		$order = $this->unauthenticated_order();

		ChargeRefund::run_retry( new FakeRefundApi( array( self::charge( 'CANCELED', 5000 ) ) ), $order, 'CHAR_1', 5000, ChargeRefund::REASON_THREEDS, 'sandbox', 0 );

		$this->assertSame( 'failed', $order->status );
		$this->assertCount( 1, $order->notes );
		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
	}

	public function test_a_retry_keeps_the_charge_of_an_order_the_merchant_accepted(): void {
		$order         = $this->unauthenticated_order();
		$order->status = 'processing';
		$order->paid   = true;
		$api           = new FakeRefundApi( array() );

		ChargeRefund::run_retry( $api, $order, 'CHAR_1', 5000, ChargeRefund::REASON_THREEDS, 'sandbox', 0 );

		$this->assertSame( array(), $api->keys );
		$this->assertSame( 'processing', $order->status );
		$this->assertCount( 1, $order->notes );
	}

	public function test_a_retry_refunds_the_old_charge_of_an_order_paid_with_another(): void {
		$order                             = $this->unauthenticated_order();
		$order->status                     = 'processing';
		$order->paid                       = true;
		$order->meta['_pagbank_charge_id'] = 'CHAR_2';
		$api                               = new FakeRefundApi( array( self::charge( 'CANCELED', 5000 ) ) );

		ChargeRefund::run_retry( $api, $order, 'CHAR_1', 5000, ChargeRefund::REASON_THREEDS, 'sandbox', 0 );

		$this->assertCount( 1, $api->keys );

		$this->assertSame( 'processing', $order->status );
		$this->assertCount( 1, $order->notes );
	}

	public function test_a_retry_accepts_a_charge_cancelled_elsewhere(): void {
		$order       = $this->unauthenticated_order();
		$api         = new FakeRefundApi( array( self::refused( '40007' ) ) );
		$api->charge = self::charge( 'CANCELED', 5000 );

		ChargeRefund::run_retry( $api, $order, 'CHAR_1', 5000, ChargeRefund::REASON_THREEDS, 'sandbox', 0 );

		$this->assertSame( 'failed', $order->status );
		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
	}

	/**
	 * @dataProvider rejected_webhook_provider
	 */
	public function test_webhook_of_a_rejected_charge( string $order_status, string $charge_status, string $result, string $final_status, int $scheduled ): void {
		$order         = $this->unauthenticated_order();
		$order->status = $order_status;

		$this->assertSame( $result, ChargeRefund::handle_rejected_charge_webhook( $order, 'CHAR_1', self::charge( $charge_status, 0 ), 'sandbox' ) );
		$this->assertSame( $final_status, $order->status );
		$this->assertCount( $scheduled, $GLOBALS['pagbank_test_scheduled'] );
	}

	public function rejected_webhook_provider(): array {
		return array(
			'still retrying'                => array( 'failed', 'PAID', 'threeds-rejected-ignored', 'failed', 0 ),
			'cancelled by the retry'        => array( 'failed', 'CANCELED', 'threeds-rejected-ignored', 'failed', 0 ),
			'cancelled in the dashboard'    => array( 'on-hold', 'CANCELED', 'threeds-rejected-cancelled', 'failed', 0 ),
			'approved after a long review' => array( 'on-hold', 'PAID', 'threeds-rejected-rescheduled', 'on-hold', 1 ),
		);
	}

	/**
	 * The order then waits for Pay with PagBank, which clears the stored charge and its amount.
	 */
	public function test_a_rejected_charge_is_still_refunded_after_switching_methods(): void {
		$order         = $this->unauthenticated_order();
		$order->status = 'on-hold';
		WebhookHandler::forget_current_charge( $order, 5000 );

		$this->assertSame( 'threeds-rejected-cancelled', ChargeRefund::handle_rejected_charge_webhook( $order, 'CHAR_1', self::charge( 'CANCELED', 5000 ), 'sandbox' ) );
		$this->assertSame( 'threeds-rejected-rescheduled', ChargeRefund::handle_rejected_charge_webhook( $order, 'CHAR_1', self::charge( 'PAID', 0 ), 'sandbox' ) );
		$this->assertSame( 5000, $GLOBALS['pagbank_test_scheduled'][0]['args'][2] );

		$api = new FakeRefundApi( array( self::charge( 'CANCELED', 5000 ) ) );
		ChargeRefund::run_retry( $api, $order, 'CHAR_1', 5000, ChargeRefund::REASON_THREEDS, 'sandbox', 0 );

		$this->assertCount( 1, $api->keys );
		$this->assertSame( 'on-hold', $order->status );
	}

	public function test_retries_stop_with_the_order_on_hold_for_the_merchant(): void {
		$order = $this->unauthenticated_order();

		for ( $retry = 0; $retry < 6; $retry++ ) {
			ChargeRefund::run_retry( new FakeRefundApi( array( self::refused( '40008' ) ) ), $order, 'CHAR_1', 5000, ChargeRefund::REASON_THREEDS, 'sandbox', $retry );
		}

		$this->assertCount( 5, $GLOBALS['pagbank_test_scheduled'] );
		$this->assertSame( 'on-hold', $order->status );
	}

	public function exhausted_reason_provider(): array {
		return array(
			'lacking 3DS'     => array( ChargeRefund::REASON_THREEDS, 'Cancel a PagBank charge of order #1' ),
			'card validation' => array( ChargeRefund::REASON_CARD_CHECK, 'Refund the card validation charge of order #1' ),
		);
	}

	/**
	 * @dataProvider exhausted_reason_provider
	 */
	public function test_the_merchant_is_emailed_once_per_charge_when_the_retries_are_over( string $reason, string $title ): void {
		$order = $this->unauthenticated_order();

		// A webhook may restart the retries of the same charge.
		for ( $round = 0; $round < 2; $round++ ) {
			for ( $retry = 0; $retry < 6; $retry++ ) {
				$this->assertCount( min( 1, $round ), $GLOBALS['pagbank_test_mails'] );
				ChargeRefund::run_retry( new FakeRefundApi( array( self::refused( '40008' ) ) ), $order, 'CHAR_1', 5000, $reason, 'sandbox', $retry );
			}

			$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
		}

		$this->assertStringEndsWith( $title, $GLOBALS['pagbank_test_mails'][0]['subject'] );
		$this->assertStringContainsString( 'CHAR_1', $GLOBALS['pagbank_test_mails'][0]['message'] );
		$this->assertStringContainsString( '50,00', $GLOBALS['pagbank_test_mails'][0]['message'] );
		$this->assertStringContainsString( '>View order #1</a>', $GLOBALS['pagbank_test_mails'][0]['message'] );

		ChargeRefund::run_retry( new FakeRefundApi( array( self::refused( '40008' ) ) ), $order, 'CHAR_2', 5000, $reason, 'sandbox', 5 );
		$this->assertCount( 2, $GLOBALS['pagbank_test_mails'] );
	}

	private function unauthenticated_order(): WC_Order {
		$order = new WC_Order(
			1,
			'pagbank_credit_card',
			false,
			array(
				'_pagbank_charge_id'               => 'CHAR_1',
				ThreeDSAuthentication::STATUS_META => 'NOT_AUTHENTICATED',
			)
		);

		$order->status = 'failed';

		return $order;
	}
}
