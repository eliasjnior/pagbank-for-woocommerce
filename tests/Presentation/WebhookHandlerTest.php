<?php
/**
 * Tests for the pure parts of WebhookHandler.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\InstallmentInterest;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use PHPUnit\Framework\TestCase;

/**
 * Class WebhookHandlerTest.
 */
class WebhookHandlerTest extends TestCase {

	private const REFERENCE_ID = '61:b68b8173106b68cddbcd8e94557bcc95';

	/**
	 * The parser returns a discriminated structure: legacy JSON payloads carry
	 * id+password, the new `{order_id}:{hash}` form returns the order id with
	 * the 32-char hex signature, and anything else is rejected.
	 *
	 * @dataProvider reference_id_provider
	 *
	 * @param string|null $raw      Raw reference_id as sent by the webhook payload.
	 * @param array|null  $expected Expected parse result (null = should not parse).
	 */
	public function test_parse_reference_id( ?string $raw, ?array $expected ): void {
		$this->assertSame( $expected, WebhookHandler::parse_reference_id( $raw ) );
	}

	public function reference_id_provider(): array {
		$hash = str_repeat( 'a1b2c3d4', 4 );

		return array(
			'legacy json with id and password'    => array(
				'{"id":"456","password":"secret"}',
				array(
					'kind'     => 'json',
					'order_id' => 456,
					'password' => 'secret',
				),
			),
			'legacy json with integer id'         => array(
				'{"id":789,"password":"x"}',
				array(
					'kind'     => 'json',
					'order_id' => 789,
					'password' => 'x',
				),
			),
			'legacy json without password'        => array( '{"id":"42"}', null ),
			'legacy json with empty password'     => array( '{"id":"42","password":""}', null ),
			'json without id key'                 => array( '{"password":"x"}', null ),
			'json with zero id'                   => array( '{"id":0,"password":"x"}', null ),
			'json with negative id'               => array( '{"id":-5,"password":"x"}', null ),
			'empty json object'                   => array( '{}', null ),
			'signed id:hash'                      => array(
				"123:{$hash}",
				array(
					'kind'     => 'signed',
					'order_id' => 123,
					'hash'     => $hash,
				),
			),
			'signed hash too short'               => array( '123:' . str_repeat( 'a', 16 ), null ),
			'signed hash too long'                => array( '123:' . str_repeat( 'a', 33 ), null ),
			'signed uppercase hex rejected'       => array( '123:' . strtoupper( $hash ), null ),
			'signed with zero id'                 => array( "0:{$hash}", null ),
			'signed missing separator'            => array( '123' . $hash, null ),
			'signed bare hash without id'         => array( $hash, null ),
			'plain numeric string rejected'       => array( '123', null ),
			'non-numeric non-hex string rejected' => array( 'abc', null ),
			'empty string'                        => array( '', null ),
			'null'                                => array( null, null ),
		);
	}

	/**
	 * The status mapper covers every status the plugin reacts to. Unknown
	 * statuses fall through to null so the handler can no-op safely.
	 *
	 * @dataProvider charge_status_provider
	 *
	 * @param string      $charge_status The status string from the PagBank charge payload.
	 * @param string|null $expected      Expected action keyword.
	 */
	public function test_map_charge_status( string $charge_status, ?string $expected ): void {
		$this->assertSame( $expected, WebhookHandler::map_charge_status( $charge_status ) );
	}

	public function charge_status_provider(): array {
		return array(
			'IN_ANALYSIS maps to on-hold' => array( 'IN_ANALYSIS', 'on-hold' ),
			'WAITING maps to on-hold'     => array( 'WAITING', 'on-hold' ),
			'DECLINED maps to failed'     => array( 'DECLINED', 'failed' ),
			'PAID maps to completed'      => array( 'PAID', 'completed' ),
			'CANCELED maps to cancelled'  => array( 'CANCELED', 'cancelled' ),
			'unknown status is ignored'   => array( 'AUTHORIZED', null ),
			'empty string is ignored'     => array( '', null ),
		);
	}

	/**
	 * The GET /orders fallback only yields a charge when the order, its reference,
	 * the charge id and the charged amount all match what the plugin stored for the WC order.
	 *
	 * @dataProvider order_charge_provider
	 *
	 * @param array             $pagbank_order Decoded GET /orders/{id} response.
	 * @param array|string|null $expected      Expected charge, or rejection reason.
	 */
	public function test_verify_order_charge( array $pagbank_order, $expected ): void {
		$result = WebhookHandler::verify_order_charge(
			$pagbank_order,
			'ORDE_1',
			self::REFERENCE_ID,
			'CHAR_1',
			500,
			'BRL'
		);

		$this->assertSame( $expected ?? $pagbank_order['charges'][0], $result );
	}

	/**
	 * Without a stored charged amount the amount is not compared, since the order total differs
	 * from the charge for interest and the 1-cent card check.
	 */
	public function test_verify_order_charge_skips_amount_without_stored_amount(): void {
		$charge = array(
			'id'           => 'CHAR_1',
			'reference_id' => self::REFERENCE_ID,
			'amount'       => array(
				'value'    => 1,
				'currency' => 'BRL',
			),
		);

		$pagbank_order = array(
			'id'           => 'ORDE_1',
			'reference_id' => self::REFERENCE_ID,
			'charges'      => array( $charge ),
		);

		$this->assertSame( $charge, WebhookHandler::verify_order_charge( $pagbank_order, 'ORDE_1', self::REFERENCE_ID, 'CHAR_1', null, 'BRL' ) );
		$this->assertSame( 'currency_mismatch', WebhookHandler::verify_order_charge( $pagbank_order, 'ORDE_1', self::REFERENCE_ID, 'CHAR_1', null, 'USD' ) );
	}

	public function order_charge_provider(): array {
		$charge = array(
			'id'           => 'CHAR_1',
			'reference_id' => self::REFERENCE_ID,
			'status'       => 'PAID',
			'amount'       => array(
				'value'    => 500,
				'currency' => 'BRL',
				'summary'  => array(
					'total'    => 500,
					'paid'     => 500,
					'refunded' => 0,
				),
			),
		);

		$order = static function ( array $charge_overrides = array(), array $order_overrides = array() ) use ( $charge ): array {
			return array_replace(
				array(
					'id'           => 'ORDE_1',
					'reference_id' => self::REFERENCE_ID,
					'charges'      => array( array_replace_recursive( $charge, $charge_overrides ) ),
				),
				$order_overrides
			);
		};

		$without_charge_reference = $charge;
		unset( $without_charge_reference['reference_id'] );

		return array(
			'matching order returns the charge'      => array( $order(), null ),
			'charge without reference_id is accepted' => array(
				$order( array(), array( 'charges' => array( $without_charge_reference ) ) ),
				null,
			),
			'charge found among several'             => array(
				$order( array(), array( 'charges' => array( array_replace( $charge, array( 'id' => 'CHAR_0' ) ), $charge ) ) ),
				$charge,
			),
			'different order id'                     => array( $order( array(), array( 'id' => 'ORDE_2' ) ), 'order_id_mismatch' ),
			'different order reference'              => array( $order( array(), array( 'reference_id' => '62:' . str_repeat( 'a', 32 ) ) ), 'reference_id_mismatch' ),
			'missing order reference'                => array( $order( array(), array( 'reference_id' => null ) ), 'reference_id_mismatch' ),
			'different charge id'                    => array( $order( array( 'id' => 'CHAR_2' ) ), 'charge_not_found' ),
			'no charges'                             => array( $order( array(), array( 'charges' => array() ) ), 'charge_not_found' ),
			// The order that lists the charge is what proves whose it is.
			'different charge reference'             => array( $order( array( 'reference_id' => 'other' ) ), null ),
			'different amount'                       => array( $order( array( 'amount' => array( 'value' => 1 ) ) ), 'amount_mismatch' ),
			'amount as string'                       => array( $order( array( 'amount' => array( 'value' => '500' ) ) ), 'amount_mismatch' ),
			'different currency'                     => array( $order( array( 'amount' => array( 'currency' => 'USD' ) ) ), 'currency_mismatch' ),
		);
	}

	/**
	 * Build a verified charge.
	 *
	 * @param string $status   Charge status.
	 * @param int    $refunded Amount refunded, in cents.
	 */
	private static function charge( string $status, int $refunded = 0 ): array {
		return array(
			'id'     => 'CHAR_1',
			'status' => $status,
			'amount' => array(
				'value'    => 5000,
				'currency' => 'BRL',
				'summary'  => array(
					'total'    => 5000,
					'paid'     => 5000,
					'refunded' => $refunded,
				),
			),
		);
	}

	/**
	 * Build an order paid with the charge.
	 *
	 * @param string $status Order status.
	 * @param array  $meta   Extra order meta.
	 */
	private static function order( string $status, array $meta = array() ): \WC_Order {
		$order         = new \WC_Order( 61, 'pagbank_credit_card', in_array( $status, array( 'processing', 'completed' ), true ), array_merge( array( '_pagbank_charge_id' => 'CHAR_1' ), $meta ) );
		$order->status = $status;
		$order->total  = 50.0;

		return $order;
	}

	protected function setUp(): void {
		$GLOBALS['pagbank_test_actions'] = array();
	}

	/**
	 * The zero-amount sign-up card check is refunded right away, so neither its PAID nor CANCELED webhook touches the order.
	 *
	 * @dataProvider card_check_status_provider
	 *
	 * @param string $status Charge status.
	 */
	public function test_card_check_charge_is_ignored( string $status ): void {
		$order = self::order( 'processing', array( '_pagbank_card_check_charge_id' => 'CHAR_1' ) );

		$this->assertSame( 'card-check-ignored', WebhookHandler::apply_charge_status( $order, self::charge( $status, 'CANCELED' === $status ? 5000 : 0 ), 'CHAR_1' ) );
		$this->assertSame( 'processing', $order->status );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( array(), $order->notes );
		$this->assertSame( array(), $GLOBALS['pagbank_test_actions'] );
	}

	public function card_check_status_provider(): array {
		return array(
			'PAID'     => array( 'PAID' ),
			'CANCELED' => array( 'CANCELED' ),
		);
	}

	public function test_is_card_check_charge_requires_matching_charge(): void {
		$this->assertTrue( WebhookHandler::is_card_check_charge( self::order( 'processing', array( '_pagbank_card_check_charge_id' => 'CHAR_1' ) ), 'CHAR_1' ) );
		$this->assertFalse( WebhookHandler::is_card_check_charge( self::order( 'processing', array( '_pagbank_card_check_charge_id' => 'CHAR_0' ) ), 'CHAR_1' ) );
		$this->assertFalse( WebhookHandler::is_card_check_charge( self::order( 'processing' ), 'CHAR_1' ) );
	}

	public function test_canceled_on_refunded_order_keeps_refunded(): void {
		$order                 = self::order( 'refunded' );
		$order->total_refunded = 50.0;

		$this->assertSame( 'refunded-kept', WebhookHandler::apply_charge_status( $order, self::charge( 'CANCELED', 5000 ), 'CHAR_1' ) );
		$this->assertSame( 'refunded', $order->status );
		$this->assertSame( array(), $order->calls );
		$this->assertCount( 2, $order->notes );
		$this->assertNotContains( 'pagbank_order_cancelled', $GLOBALS['pagbank_test_actions'] );
	}

	/**
	 * The webhook can arrive after the wp-admin refund is recorded but before WooCommerce moves the order to Refunded.
	 */
	public function test_canceled_covered_by_refunds_keeps_status(): void {
		$order                 = self::order( 'processing' );
		$order->total_refunded = 50.0;

		$this->assertSame( 'refunded-kept', WebhookHandler::apply_charge_status( $order, self::charge( 'CANCELED', 5000 ), 'CHAR_1' ) );
		$this->assertSame( 'processing', $order->status );
	}

	/**
	 * @dataProvider uncovered_cancel_provider
	 *
	 * @param float $total_refunded Amount refunded in WooCommerce.
	 * @param int   $refunded       Amount PagBank reports as refunded, in cents.
	 */
	public function test_canceled_without_covering_refunds_cancels( float $total_refunded, int $refunded ): void {
		$order                 = self::order( 'processing' );
		$order->total_refunded = $total_refunded;

		$this->assertSame( 'cancelled', WebhookHandler::apply_charge_status( $order, self::charge( 'CANCELED', $refunded ), 'CHAR_1' ) );
		$this->assertSame( 'cancelled', $order->status );
		$this->assertSame( array( 'pagbank_order_cancelled' ), $GLOBALS['pagbank_test_actions'] );
	}

	public function test_refunds_of_an_earlier_charge_do_not_cover_the_cancellation(): void {
		$order                 = self::order( 'pending', array( '_pagbank_charge_id' => 'CHAR_0' ) );
		$order->total_refunded = 50.0;
		$order->total          = 100.0;

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' ) );
		$this->assertFalse( WebhookHandler::is_cancel_covered_by_refunds( $order, self::charge( 'CANCELED', 5000 ) ) );

		$order->total_refunded = 100.0;
		$this->assertTrue( WebhookHandler::is_cancel_covered_by_refunds( $order, self::charge( 'CANCELED', 5000 ) ) );
	}

	public function uncovered_cancel_provider(): array {
		return array(
			'no refunds'                    => array( 0.0, 0 ),
			'refunded outside WooCommerce'  => array( 0.0, 5000 ),
			'partial WooCommerce refund'    => array( 10.0, 5000 ),
		);
	}

	public function test_canceled_on_pending_order_cancels(): void {
		$order = self::order( 'pending' );

		$this->assertSame( 'cancelled', WebhookHandler::apply_charge_status( $order, self::charge( 'CANCELED' ), 'CHAR_1' ) );
		$this->assertSame( array( array( 'update_status', 'cancelled' ) ), $order->calls );
	}

	public function test_paid_on_paid_order_skips_payment_complete(): void {
		$order                 = self::order( 'processing' );
		$order->total_refunded = 10.0;

		$this->assertSame( 'already-paid', WebhookHandler::apply_charge_status( $order, self::charge( 'PAID', 1000 ), 'CHAR_1' ) );
		$this->assertSame( 'processing', $order->status );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( array(), $GLOBALS['pagbank_test_actions'] );
	}

	public function test_paid_on_unpaid_order_completes_payment(): void {
		$order = self::order( 'on-hold' );

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' ) );
		$this->assertSame( array( array( 'payment_complete', 'CHAR_1' ) ), $order->calls );
		$this->assertSame( array( 'pagbank_order_completed' ), $GLOBALS['pagbank_test_actions'] );
	}

	/**
	 * The checkout completed the payment after this webhook read the order.
	 */
	public function test_paid_on_a_stale_copy_does_not_complete_the_payment_again(): void {
		$stale                 = self::order( 'pending' );
		$fresh                 = self::order( 'processing' );
		$fresh->transaction_id = 'CHAR_1';

		$GLOBALS['pagbank_test_orders'] = array( 61 => $fresh );

		$outcome = WebhookHandler::apply_charge_status( $stale, self::charge( 'PAID' ), 'CHAR_1' );
		unset( $GLOBALS['pagbank_test_orders'] );

		$this->assertSame( 'already-paid', $outcome );
		$this->assertSame( array(), array_merge( $stale->calls, $fresh->calls ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_actions'] );
	}

	/**
	 * The checkout and the webhook read the order as unpaid at once: the second one waits for the first.
	 */
	public function test_a_payment_completed_while_waiting_for_the_lock_is_not_repeated(): void {
		$stale                 = self::order( 'pending' );
		$fresh                 = self::order( 'processing' );
		$fresh->transaction_id = 'CHAR_1';

		$GLOBALS['pagbank_test_orders'] = array( 61 => $stale );
		$GLOBALS['wpdb']                = new \wpdb();
		$GLOBALS['wpdb']->on_query      = static function ( string $query ) use ( $fresh ) {
			if ( str_contains( $query, 'GET_LOCK' ) ) {
				$GLOBALS['pagbank_test_orders'][61] = $fresh;
			}
		};

		$is_completed = WebhookHandler::complete_payment( $stale, 'CHAR_1' );
		$queries      = $GLOBALS['wpdb']->queries;
		unset( $GLOBALS['wpdb'], $GLOBALS['pagbank_test_orders'] );

		$this->assertFalse( $is_completed );
		$this->assertSame( array(), $stale->calls );
		$this->assertCount( 2, $queries );
		$this->assertStringContainsString( 'RELEASE_LOCK', $queries[1] );
	}

	/**
	 * A chargeback cancels the order, and the same charge pays it again when it is reversed.
	 */
	public function test_paid_after_a_reversed_chargeback_completes_again(): void {
		$order                 = self::order( 'cancelled' );
		$order->transaction_id = 'CHAR_1';
		$order->date_paid      = '2026-01-01';

		$GLOBALS['pagbank_test_orders'] = array( 61 => $order );

		$outcome = WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' );
		unset( $GLOBALS['pagbank_test_orders'] );

		$this->assertSame( 'completed', $outcome );
		$this->assertSame( array( array( 'payment_complete', 'CHAR_1' ) ), $order->calls );
	}

	/**
	 * The checkout cancelled the charge for lacking 3DS authentication and failed the order; its webhooks leave it failed.
	 *
	 * @dataProvider card_check_status_provider
	 *
	 * @param string $status Charge status.
	 */
	public function test_threeds_rejected_charge_is_ignored( string $status ): void {
		$order = self::order(
			'failed',
			array(
				'_pagbank_threeds_required'           => 'yes',
				'_pagbank_threeds_status'             => 'NOT_AUTHENTICATED',
				'_pagbank_threeds_rejected_charge_id' => 'CHAR_1',
			)
		);

		$this->assertSame( 'threeds-rejected-ignored', WebhookHandler::apply_charge_status( $order, self::charge( $status ), 'CHAR_1' ) );
		$this->assertSame( 'failed', $order->status );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( array(), $GLOBALS['pagbank_test_actions'] );
	}

	/**
	 * A PAID webhook racing the checkout, or after a failed cancel, never completes an order that required 3DS.
	 */
	public function test_paid_without_threeds_authentication_is_not_completed(): void {
		$order  = self::order( 'pending', array( '_pagbank_threeds_required' => 'yes' ) );
		$charge = self::charge( 'PAID' ) + array(
			'payment_method' => array( 'authentication_method' => array( 'status' => 'NOT_AUTHENTICATED' ) ),
		);

		$this->assertSame( 'threeds-unauthenticated-kept', WebhookHandler::apply_charge_status( $order, $charge, 'CHAR_1' ) );
		$this->assertSame( 'pending', $order->status );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( array(), $GLOBALS['pagbank_test_actions'] );
	}

	/**
	 * A declined 3DS card leaves its requirement on the order the customer then pays with another method.
	 *
	 * @dataProvider other_payment_method_provider
	 *
	 * @param string $payment_method Payment method of the order.
	 * @param string $charge_type    Payment method type of the charge.
	 */
	public function test_paid_with_another_method_after_a_declined_threeds_card_completes( string $payment_method, string $charge_type ): void {
		$order                 = self::order( 'on-hold', array( '_pagbank_threeds_required' => 'yes' ) );
		$order->payment_method = $payment_method;
		$charge                = self::charge( 'PAID' ) + array( 'payment_method' => array( 'type' => $charge_type ) );

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, $charge, 'CHAR_1' ) );
		$this->assertSame( array( array( 'payment_complete', 'CHAR_1' ) ), $order->calls );
		$this->assertSame( array( 'pagbank_order_completed' ), $GLOBALS['pagbank_test_actions'] );
	}

	/**
	 * The charge is what was paid: the order may already have the card the customer tried in another tab.
	 *
	 * @dataProvider charge_without_threeds_provider
	 *
	 * @param string $charge_type Payment method type of the charge.
	 */
	public function test_paid_in_another_tab_after_a_declined_threeds_card_completes( string $charge_type ): void {
		$order  = self::order(
			'pending',
			array(
				'_pagbank_charge_id'        => '',
				'_pagbank_threeds_required' => 'yes',
			)
		);
		$charge = self::charge( 'PAID' ) + array( 'payment_method' => array( 'type' => $charge_type ) );

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, $charge, 'CHAR_1' ) );
		$this->assertSame( array( array( 'payment_complete', 'CHAR_1' ) ), $order->calls );
	}

	/**
	 * @dataProvider charge_without_threeds_provider
	 *
	 * @param string $charge_type Payment method type of the charge.
	 */
	public function test_paid_after_a_card_rejected_by_threeds_completes( string $charge_type ): void {
		$order  = self::order_with_another_charge(
			'failed',
			array(
				'_pagbank_threeds_required'           => 'yes',
				'_pagbank_threeds_status'             => 'NOT_AUTHENTICATED',
				'_pagbank_threeds_rejected_charge_id' => array( 'CHAR_0' ),
			)
		);
		$charge = self::charge( 'PAID' ) + array( 'payment_method' => array( 'type' => $charge_type ) );

		$this->assertSame( 'completed', WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' ) );
		$this->assertSame( array( array( 'payment_complete', 'CHAR_1' ) ), $order->calls );
		// Or the order screen would ask the merchant to review a payment that has no 3DS.
		$this->assertSame( '', $order->get_meta( '_pagbank_threeds_status' ) );
	}

	public function charge_without_threeds_provider(): array {
		return array(
			'Pix'         => array( 'PIX' ),
			'boleto'      => array( 'BOLETO' ),
			'PagBank app' => array( 'PAGBANK' ),
		);
	}

	/**
	 * A card used on PagBank's own page looks like a card of our form whose answer was lost.
	 *
	 * @testWith ["", "CREDIT_CARD"]
	 *           ["", ""]
	 *           ["CHAR_0", "CREDIT_CARD"]
	 *           ["CHAR_0", ""]
	 *
	 * @param string $stored_charge_id Charge the order had before the webhook.
	 * @param string $charge_type      Payment method type of the charge, or empty when PagBank does not tell it.
	 */
	public function test_a_card_without_threeds_is_refused_and_reported_once( string $stored_charge_id, string $charge_type ): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order  = self::order(
			'pending',
			array(
				'_pagbank_charge_id'        => $stored_charge_id,
				'_pagbank_threeds_required' => 'yes',
			)
		);
		$charge = self::charge( 'PAID' ) + array( 'payment_method' => array_filter( array( 'type' => $charge_type ) ) );

		foreach ( array( 1, 2 ) as $delivery ) {
			$outcome = '' === $stored_charge_id
				? WebhookHandler::apply_charge_status( $order, $charge, 'CHAR_1' )
				: WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' );

			$this->assertSame( 'threeds-unauthenticated-kept', $outcome, "Delivery $delivery" );
		}

		$reports = preg_grep( '/CHAR_1 .*50,00.*3DS/', $order->notes );

		$this->assertSame( array(), $order->calls );
		$this->assertSame( $stored_charge_id, $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertCount( 1, $reports );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	public function other_payment_method_provider(): array {
		return array(
			'Pix'              => array( 'pagbank_pix', 'PIX' ),
			'boleto'           => array( 'pagbank_boleto', 'BOLETO' ),
			'Checkout PagBank' => array( 'pagbank_checkout', 'CREDIT_CARD' ),
			'Google Pay'       => array( 'pagbank_google_pay', 'CREDIT_CARD' ),
		);
	}

	/**
	 * @dataProvider previous_charge_provider
	 *
	 * @param string $charge_status Status of the charge of the earlier attempt.
	 * @param array  $meta          Where the order kept that charge.
	 */
	public function test_an_earlier_charge_does_not_move_the_new_attempt( string $charge_status, array $meta ): void {
		$order       = self::order( 'on-hold' );
		$order->meta = $meta;
		WebhookHandler::forget_current_charge( $order, 5000 );
		WebhookHandler::forget_current_charge( $order, 5000 );

		$this->assertSame( 'previous-charge-ignored', WebhookHandler::apply_charge_status( $order, self::charge( $charge_status ), 'CHAR_1' ) );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( array(), $order->notes );
	}

	public function previous_charge_provider(): array {
		return array(
			'declined review'          => array( 'DECLINED', array( '_pagbank_charge_id' => 'CHAR_1' ) ),
			'cancelled'                => array( 'CANCELED', array( '_pagbank_charge_id' => 'CHAR_1' ) ),
			'declined at the checkout' => array( 'DECLINED', array( '_pagbank_decline_note_charge_id' => 'CHAR_1' ) ),
		);
	}

	public function test_an_earlier_charge_paid_late_still_pays_the_order(): void {
		$order = self::order( 'on-hold' );
		WebhookHandler::forget_current_charge( $order, 5000 );

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' ) );
		$this->assertSame( 'CHAR_1', $order->get_meta( '_pagbank_charge_id' ) );
	}

	public function test_a_partial_refund_of_an_earlier_charge_does_not_pay_the_order(): void {
		$order = self::order( 'on-hold' );
		WebhookHandler::forget_current_charge( $order, 5000 );

		$this->assertSame( 'previous-charge-ignored', WebhookHandler::apply_charge_status( $order, self::charge( 'PAID', 1000 ), 'CHAR_1' ) );
		$this->assertSame( array(), $order->calls );
	}

	/**
	 * @dataProvider refunded_amount_provider
	 *
	 * @param string $stored_charge_id Charge the order had before the webhook.
	 * @param mixed  $expected         Refunded amount the order keeps.
	 */
	public function test_the_refunded_amount_follows_the_charge_of_the_webhook( string $stored_charge_id, $expected ): void {
		$order = self::order(
			'pending',
			array(
				'_pagbank_charge_id'       => $stored_charge_id,
				'_pagbank_refunded_amount' => 2000,
			)
		);

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' ) );
		$this->assertSame( $expected, $order->get_meta( '_pagbank_refunded_amount' ) );
	}

	public function refunded_amount_provider(): array {
		return array(
			'same charge' => array( 'CHAR_1', 2000 ),
			'new charge'  => array( '', '' ),
		);
	}

	public function test_paid_with_threeds_authentication_completes(): void {
		$order  = self::order( 'pending', array( '_pagbank_threeds_required' => 'yes' ) );
		$charge = self::charge( 'PAID' ) + array(
			'payment_method' => array( 'authentication_method' => array( 'status' => 'AUTHENTICATED' ) ),
		);

		$this->assertSame( 'completed', WebhookHandler::apply_charge_status( $order, $charge, 'CHAR_1' ) );
	}

	/**
	 * After a failed cancel the order is on hold; a later cancel from the PagBank dashboard still cancels it.
	 */
	public function test_canceled_after_failed_threeds_cancel_cancels(): void {
		$order = self::order(
			'on-hold',
			array(
				'_pagbank_threeds_required' => 'yes',
				'_pagbank_threeds_status'   => 'NOT_AUTHENTICATED',
			)
		);

		$this->assertSame( 'cancelled', WebhookHandler::apply_charge_status( $order, self::charge( 'CANCELED', 5000 ), 'CHAR_1' ) );
	}

	/**
	 * Build an order of R$ 1,000 with a fee of the store and the interest of its installments.
	 *
	 * @param string $status Order status.
	 */
	private static function order_with_interest( string $status ): \WC_Order {
		$order        = self::order( $status );
		$order->total = 1110.0;
		$order->items = array(
			'line_item' => array( 1 => new \PagBank_Test_Order_Item( 10, array(), 1000.0 ) ),
			'fee'       => array(
				2 => new \PagBank_Test_Order_Item( 0, array(), 10.0 ),
				3 => new \PagBank_Test_Order_Item( 0, array( InstallmentInterest::CHARGE_ID_META => 'CHAR_1' ), 100.0 ),
			),
		);

		return $order;
	}

	/**
	 * @dataProvider unpaid_charge_provider
	 *
	 * @param string $charge_status Charge status.
	 * @param string $order_status  Order status it leads to.
	 */
	public function test_unpaid_charge_takes_its_interest_off_the_order( string $charge_status, string $order_status ): void {
		$order = self::order_with_interest( 'on-hold' );

		$this->assertSame( $order_status, WebhookHandler::apply_charge_status( $order, self::charge( $charge_status ), 'CHAR_1' ) );
		$this->assertSame( array( 2 ), array_keys( $order->items['fee'] ) );
		$this->assertSame( 1010.0, $order->total );
		// Before the status, whose e-mails show the total, and without calculating the taxes again.
		$this->assertSame( array( array( 'calculate_totals', false ), array( 'update_status', $order_status ) ), $order->calls );

		// PagBank may repeat the webhook.
		WebhookHandler::apply_charge_status( $order, self::charge( $charge_status ), 'CHAR_1' );
		$this->assertSame( 1010.0, $order->total );
	}

	public function unpaid_charge_provider(): array {
		return array(
			'DECLINED' => array( 'DECLINED', 'failed' ),
			'CANCELED' => array( 'CANCELED', 'cancelled' ),
		);
	}

	/**
	 * WooCommerce Subscriptions puts a failed renewal back to pending until it tries the payment again.
	 */
	public function test_a_repeated_decline_does_not_fail_the_order_again(): void {
		$order = self::order( 'on-hold', array( '_pagbank_charge_id' => 'CHAR_1' ) );

		$this->assertSame( 'failed', WebhookHandler::apply_charge_status( $order, self::charge( 'DECLINED' ), 'CHAR_1' ) );

		$order->status = 'pending';
		$order->calls  = array();
		$order->notes  = array();

		$this->assertSame( 'already-failed', WebhookHandler::apply_charge_status( $order, self::charge( 'DECLINED' ), 'CHAR_1' ) );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( array(), $order->notes );
	}

	public function test_a_later_charge_of_the_same_order_still_fails_it(): void {
		$order = self::order( 'pending' );
		WebhookHandler::add_failed_charge( $order, 'CHAR_0' );

		$this->assertSame( 'failed', WebhookHandler::apply_charge_status( $order, self::charge( 'DECLINED' ), 'CHAR_1' ) );
		$this->assertSame( array( array( 'update_status', 'failed' ) ), $order->calls );
	}

	/**
	 * A chargeback, or a refund made in PagBank's panel, cancels a charge the customer did pay.
	 */
	public function test_canceled_on_paid_order_keeps_the_interest(): void {
		$order            = self::order_with_interest( 'processing' );
		$order->date_paid = new \DateTime();

		$this->assertSame( 'cancelled', WebhookHandler::apply_charge_status( $order, self::charge( 'CANCELED', 5000 ), 'CHAR_1' ) );
		$this->assertSame( array( 2, 3 ), array_keys( $order->items['fee'] ) );
		$this->assertSame( 1110.0, $order->total );
	}

	/**
	 * @dataProvider kept_interest_provider
	 *
	 * @param string $charge_status Charge status.
	 */
	public function test_review_and_payment_keep_the_interest( string $charge_status ): void {
		$order = self::order_with_interest( 'on-hold' );

		WebhookHandler::apply_charge_status( $order, self::charge( $charge_status ), 'CHAR_1' );
		$this->assertSame( 1110.0, $order->total );
	}

	public function kept_interest_provider(): array {
		return array(
			'IN_ANALYSIS' => array( 'IN_ANALYSIS' ),
			'PAID'        => array( 'PAID' ),
		);
	}

	/**
	 * Paid only after the order left the review without the webhook, by hand, and lost its interest.
	 *
	 * @dataProvider late_payment_provider
	 *
	 * @param bool   $paid    Whether the merchant also marked the order as paid.
	 * @param string $outcome Expected outcome.
	 */
	public function test_late_payment_gives_the_interest_back_once( bool $paid, string $outcome ): void {
		$order                         = self::order_with_interest( 'on-hold' );
		$order->items['fee'][3]->name = 'Installment payments';

		InstallmentInterest::remove_unpaid( $order );
		$this->assertSame( 1010.0, $order->total );

		$order->paid  = $paid;
		$order->calls = array();

		$this->assertSame( $outcome, WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' ) );
		$this->assertSame( 1110.0, $order->total );
		// Before the payment, whose e-mails show the total, and without calculating the taxes again.
		$this->assertSame( array( 'calculate_totals', false ), $order->calls[0] );

		$fee = end( $order->items['fee'] );
		$this->assertSame( 'Installment payments', $fee->get_name() );
		$this->assertSame( 'none', $fee->tax_status );
		$this->assertSame( 'CHAR_1', $fee->get_meta( InstallmentInterest::CHARGE_ID_META ) );

		WebhookHandler::apply_charge_status( $order, self::charge( 'PAID' ), 'CHAR_1' );
		$this->assertSame( 1110.0, $order->total );
		$this->assertCount( 2, $order->items['fee'] );
	}

	public function late_payment_provider(): array {
		return array(
			'order waiting for payment'     => array( false, 'completed' ),
			'order marked as paid by hand' => array( true, 'already-paid' ),
		);
	}

	public function test_payment_of_another_charge_does_not_bring_the_interest_back(): void {
		$order = self::order_with_interest( 'on-hold' );

		InstallmentInterest::remove_unpaid( $order );
		WebhookHandler::apply_charge_status( $order, array( 'id' => 'CHAR_2' ) + self::charge( 'PAID' ), 'CHAR_2' );

		$this->assertSame( 1010.0, $order->total );
	}

	/**
	 * An order of R$ 50 whose stored charge is not CHAR_1.
	 *
	 * @param string $status Order status.
	 * @param array  $meta   Extra order meta.
	 */
	private static function order_with_another_charge( string $status, array $meta = array() ): \WC_Order {
		return self::order(
			$status,
			$meta + array(
				'_pagbank_charge_id'     => 'CHAR_0',
				'_pagbank_charge_amount' => 7000,
				'_pagbank_order_id'      => 'ORDE_0',
			)
		);
	}

	public function test_a_charge_whose_answer_was_lost_pays_the_order(): void {
		$order = self::order_with_another_charge( 'failed' );

		$this->assertSame( 'completed', WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' ) );
		$this->assertSame( array( array( 'payment_complete', 'CHAR_1' ) ), $order->calls );
		$this->assertSame( 'CHAR_1', $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( 5000, $order->get_meta( '_pagbank_charge_amount' ) );
		$this->assertSame( 'ORDE_1', $order->get_meta( '_pagbank_order_id' ) );
	}

	/**
	 * The marketplaces start a new ledger before the payment books the payouts.
	 */
	public function test_a_charge_whose_answer_was_lost_is_announced_before_the_payment(): void {
		$GLOBALS['pagbank_test_actions']     = array();
		$GLOBALS['pagbank_test_action_args'] = array();

		$order  = self::order_with_another_charge( 'pending' );
		$charge = self::charge( 'PAID' );

		WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' );

		$this->assertSame( array( 'pagbank_order_charge_replaced', 'pagbank_order_completed' ), $GLOBALS['pagbank_test_actions'] );
		$this->assertSame( array( 'pagbank_order_charge_replaced', $order, $charge ), $GLOBALS['pagbank_test_action_args'][0] );
	}

	public function test_the_interest_of_an_unknown_charge_is_not_part_of_the_order_total(): void {
		$charge = self::charge( 'PAID' );

		$charge['amount']['value'] = 5500;
		$this->assertSame( 'amount-mismatch-reported', WebhookHandler::apply_other_charge( self::order_with_another_charge( 'pending' ), $charge, 'ORDE_1' ) );

		$charge['amount']['fees'] = array( 'buyer' => array( 'interest' => array( 'total' => 500 ) ) );
		$this->assertSame( 'completed', WebhookHandler::apply_other_charge( self::order_with_another_charge( 'pending' ), $charge, 'ORDE_1' ) );
	}

	/**
	 * @dataProvider unusable_charge_provider
	 *
	 * @param string $order_status Order status.
	 * @param array  $meta         Extra order meta.
	 * @param array  $charge       Charge of the webhook.
	 * @param string $outcome      Expected outcome.
	 */
	public function test_an_unknown_charge_that_does_not_pay_the_order( string $order_status, array $meta, array $charge, string $outcome ): void {
		$order = self::order_with_another_charge( $order_status, $meta );

		$this->assertSame( $outcome, WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' ) );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( 'CHAR_0', $order->get_meta( '_pagbank_charge_id' ) );
	}

	public function unusable_charge_provider(): array {
		$paid = self::charge( 'PAID' );
		$card = $paid + array( 'payment_method' => array( 'type' => 'CREDIT_CARD' ) );

		return array(
			'declined'            => array( 'pending', array(), self::charge( 'DECLINED' ), 'other-charge-ignored' ),
			'partially refunded'  => array( 'pending', array(), self::charge( 'PAID', 1000 ), 'other-charge-ignored' ),
			'card check'          => array( 'pending', array( '_pagbank_card_check_charge_id' => 'CHAR_1' ), $paid, 'other-charge-ignored' ),
			'rejected by 3DS'     => array( 'failed', array( '_pagbank_threeds_rejected_charge_id' => array( 'CHAR_1', 'CHAR_0' ) ), $paid, 'other-charge-ignored' ),
			'order refunded'      => array( 'refunded', array(), $paid, 'other-charge-ignored' ),
			// The stored status is of the other charge.
			'card without 3DS'    => array(
				'on-hold',
				array(
					'_pagbank_threeds_required' => 'yes',
					'_pagbank_threeds_status'   => 'AUTHENTICATED',
				),
				$card,
				'threeds-unauthenticated-kept',
			),
		);
	}

	/**
	 * @dataProvider paid_order_provider
	 *
	 * @param string $order_status Order status.
	 */
	public function test_a_second_payment_is_reported_once( string $order_status ): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order                 = self::order_with_another_charge( $order_status );
		$order->transaction_id = 'CHAR_0';

		$this->assertSame( 'second-payment-reported', WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' ) );
		$this->assertSame( 'second-payment-known', WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' ) );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( 'CHAR_0', $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'Refund charge CHAR_1', $order->notes[0] );
		$this->assertStringContainsString( '50,00', $order->notes[0] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );

		$another = array( 'id' => 'CHAR_2' ) + self::charge( 'PAID' );
		$this->assertSame( 'second-payment-reported', WebhookHandler::apply_other_charge( $order, $another, 'ORDE_2' ) );
	}

	public function paid_order_provider(): array {
		return array(
			'processing'    => array( 'processing' ),
			'custom status' => array( 'shipped' ),
		);
	}

	public function test_the_payment_of_an_order_marked_as_paid_by_hand_is_not_a_second_one(): void {
		$order = self::order_with_another_charge( 'processing' );

		$this->assertSame( 'other-charge-ignored', WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' ) );
		$this->assertSame( array(), $order->notes );
	}

	public function test_another_amount_leaves_the_order_unpaid_and_is_reported_once(): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order        = self::order_with_another_charge( 'pending' );
		$order->total = 80.0;

		WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' );
		WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' );

		$this->assertSame( array(), $order->calls );
		$this->assertSame( 'CHAR_0', $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'CHAR_1', $order->notes[0] );
		$this->assertStringContainsString( '50,00', $order->notes[0] );
		$this->assertStringContainsString( '80,00', $order->notes[0] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	/**
	 * @dataProvider other_method_order_provider
	 *
	 * @param string $order_status Order status.
	 * @param string $stored_id    PagBank charge the order kept.
	 */
	public function test_a_late_payment_of_an_order_with_another_method_is_reported_once( string $order_status, string $stored_id ): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order                 = self::order( $order_status, array( '_pagbank_charge_id' => $stored_id ) );
		$order->payment_method = 'bacs';

		WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' );
		WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' );

		$this->assertSame( array(), $order->calls );
		$this->assertSame( $order_status, $order->status );
		$this->assertSame( $stored_id, $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'another payment method', $order->notes[0] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	public function other_method_order_provider(): array {
		return array(
			'paid, with the same charge'   => array( 'processing', 'CHAR_1' ),
			'paid, after Pay with PagBank' => array( 'processing', '' ),
			'waiting for a transfer'       => array( 'on-hold', 'CHAR_0' ),
		);
	}

	public function test_a_charge_that_paid_the_order_is_not_a_payment_of_another_method(): void {
		$order                 = self::order( 'processing' );
		$order->payment_method = 'bacs';
		$order->transaction_id = 'CHAR_1';

		$this->assertSame( 'other-charge-ignored', WebhookHandler::apply_other_charge( $order, self::charge( 'PAID' ), 'ORDE_1' ) );
		$this->assertSame( array(), $order->notes );
	}

	/**
	 * @testWith ["CHAR_0"]
	 *           ["CHAR_1"]
	 *
	 * @param string $fee_charge_id Charge of the interest on the order.
	 */
	public function test_the_interest_of_the_paying_charge_replaces_the_one_of_the_unpaid( string $fee_charge_id ): void {
		$order                               = self::order_with_interest( 'on-hold' );
		$order->items['fee'][3]->meta        = array( InstallmentInterest::CHARGE_ID_META => $fee_charge_id );
		$total                               = $order->total - InstallmentInterest::get_total( $order );
		$order->meta['_pagbank_charge_id']   = 'CHAR_0';
		$charge                              = self::charge( 'PAID' );
		$charge['amount']['value']           = (int) round( $total * 100 ) + 700;
		$charge['amount']['fees']            = array( 'buyer' => array( 'interest' => array( 'total' => 700 ) ) );

		$this->assertSame( 'completed', WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' ) );
		$this->assertSame( 7.0, InstallmentInterest::get_total( $order ) );
		$this->assertSame( $total + 7.0, $order->total );
	}

	public function test_an_order_charged_again_keeps_the_interest_it_already_paid(): void {
		$order                             = self::order_with_interest( 'pending' );
		$order->date_paid                  = 'yesterday';
		$order->meta['_pagbank_charge_id'] = 'CHAR_0';
		$total                             = $order->total;
		$charge                            = self::charge( 'PAID' );
		$charge['amount']['value']         = (int) round( $total * 100 );

		$this->assertSame( 'completed', WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' ) );
		$this->assertSame( $total, $order->total );
	}

	/**
	 * The two requests of a retry, each with its own copy of an order of R$ 1,000 and of what it has read of it.
	 *
	 * @return \WC_Order[]
	 */
	private static function two_copies_of_an_order(): array {
		$GLOBALS['pagbank_test_last_item_id']  = 10;
		$GLOBALS['pagbank_test_cache_deletes'] = array();

		$database = new \ArrayObject( array( 'fee' => array() ) );

		return array_map(
			static function () use ( $database ) {
				$order           = self::order_with_another_charge( 'pending' );
				$order->total    = 1000.0;
				$order->items    = array( 'line_item' => array( 1 => new \PagBank_Test_Order_Item( 10, array(), 1000.0 ) ) );
				$order->database = $database;

				return $order;
			},
			array( 0, 1 )
		);
	}

	/**
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_webhook_first Whether the webhook gets to the order before the checkout.
	 */
	public function test_the_checkout_and_the_webhook_add_the_interest_of_a_charge_once( bool $is_webhook_first ): void {
		list( $checkout, $webhook ) = self::two_copies_of_an_order();

		$charge                    = self::charge( 'PAID' );
		$charge['amount']['value'] = 100700;
		$charge['amount']['fees']  = array( 'buyer' => array( 'interest' => array( 'total' => 700 ) ) );

		$requests = array(
			fn() => $this->assertSame( 'completed', WebhookHandler::apply_other_charge( $webhook, $charge, 'ORDE_1' ) ),
			fn() => InstallmentInterest::add( $checkout, 'CHAR_1', 'Interest', 7.0 ),
		);

		foreach ( $is_webhook_first ? $requests : array_reverse( $requests ) as $request ) {
			$request();
		}

		$this->assertCount( 1, $webhook->database['fee'] );

		foreach ( array( $checkout, $webhook ) as $order ) {
			$this->assertSame( 7.0, InstallmentInterest::get_total( $order ) );
			$this->assertSame( 1007.0, $order->total );
		}
	}

	public function test_interest_removed_by_another_request_does_not_come_back(): void {
		list( $checkout, $webhook ) = self::two_copies_of_an_order();

		InstallmentInterest::add( $checkout, 'CHAR_0', 'Interest', 5.0 );
		InstallmentInterest::add( $webhook, 'CHAR_0', 'Interest', 5.0 );
		InstallmentInterest::replace( $webhook, 'CHAR_1', 'Interest', 700 );
		InstallmentInterest::add( $checkout, 'CHAR_1', 'Interest', 7.0 );

		$this->assertSame( 1007.0, $checkout->total );
		$this->assertCount( 1, $checkout->database['fee'] );
	}

	public function test_the_card_check_of_a_free_order_is_not_a_payment_of_another_amount(): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order                     = self::order_with_another_charge( 'pending' );
		$order->total              = 0.0;
		$charge                    = self::charge( 'PAID' );
		$charge['amount']['value'] = 100;

		$this->assertSame( 'other-charge-ignored', WebhookHandler::apply_other_charge( $order, $charge, 'ORDE_1' ) );
		$this->assertSame( array(), $order->notes );
		$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );
	}

	/**
	 * An order of R$ 50 without a stored charge.
	 *
	 * @param string $payment_method Payment method.
	 * @param array  $meta           Order meta.
	 */
	private static function order_without_charge( string $payment_method, array $meta = array() ): \WC_Order {
		$order                 = self::order( 'pending', $meta );
		$order->payment_method = $payment_method;
		$order->items          = array( 'line_item' => array( 1 => new \PagBank_Test_Order_Item( 10, array(), 50.0 ) ) );
		unset( $order->meta['_pagbank_charge_id'] );

		return $order;
	}

	/**
	 * @dataProvider unstored_payment_provider
	 *
	 * @param string $payment_method Payment method.
	 * @param array  $meta           Order meta.
	 * @param array  $charge         What changes in a charge of R$ 50.
	 * @param float  $interest       Interest the order gets.
	 */
	public function test_a_payment_of_an_order_without_charge_completes_it( string $payment_method, array $meta, array $charge, float $interest ): void {
		$order  = self::order_without_charge( $payment_method, $meta );
		$charge = array_replace_recursive( self::charge( 'PAID' ), $charge );

		$this->assertSame( 'completed', WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertContains( array( 'payment_complete', 'CHAR_1' ), $order->calls );
		$this->assertSame( $interest, InstallmentInterest::get_total( $order ) );
		$this->assertSame( 50.0 + $interest, $order->total );
		$this->assertSame( 'CHAR_1', $order->get_meta( '_pagbank_charge_id' ) );
		$this->assertSame( 'ORDE_1', $order->get_meta( '_pagbank_order_id' ) );
		$this->assertSame( $charge['amount']['value'], $order->get_meta( '_pagbank_charge_amount' ) );
		// The marketplaces take the split of the charge from it.
		$this->assertContains( 'pagbank_order_charge_replaced', $GLOBALS['pagbank_test_actions'] );
	}

	public function unstored_payment_provider(): array {
		$page         = array( '_pagbank_page_amount_difference' => 0 );
		$with_fees    = array(
			'amount' => array(
				'value' => 5500,
				'fees'  => array( 'buyer' => array( 'interest' => array( 'total' => 500 ) ) ),
			),
		);
		$installments = array(
			'type'         => 'CREDIT_CARD',
			'installments' => 3,
		);

		return array(
			'card whose answer was lost'          => array( 'pagbank_credit_card', array(), $with_fees, 5.0 ),
			'Checkout PagBank'                    => array( 'pagbank_checkout', $page, array(), 0.0 ),
			'Pay with PagBank'                    => array( 'pagbank_pay_with_pagbank', $page, array(), 0.0 ),
			'page, interest told'                 => array( 'pagbank_checkout', $page, $with_fees, 5.0 ),
			'page, interest not told'             => array(
				'pagbank_checkout',
				$page,
				array(
					'amount'         => array( 'value' => 5500 ),
					'payment_method' => $installments,
				),
				5.0,
			),
			'page, interest left out of the value' => array(
				'pagbank_checkout',
				$page,
				array(
					'amount'         => array( 'fees' => $with_fees['amount']['fees'] ),
					'payment_method' => $installments,
				),
				0.0,
			),
			'page with a discount of a filter'    => array( 'pagbank_checkout', array( '_pagbank_page_amount_difference' => -500 ), array( 'amount' => array( 'value' => 4500 ) ), 0.0 ),
			'page of an older version'            => array( 'pagbank_checkout', array(), array( 'amount' => array( 'value' => 4999 ) ), 0.0 ),
		);
	}

	/**
	 * @testWith ["pagbank_credit_card", 1000]
	 *           ["pagbank_checkout", 1000]
	 *           ["pagbank_checkout", 5500]
	 *           ["pagbank_pay_with_pagbank", 1000]
	 *
	 * @param string $payment_method Payment method.
	 * @param int    $cents          Amount of the charge.
	 */
	public function test_another_amount_does_not_pay_an_order_without_charge( string $payment_method, int $cents ): void {
		$order                     = self::order_without_charge( $payment_method, array( '_pagbank_page_amount_difference' => 0 ) );
		$charge                    = self::charge( 'PAID' );
		$charge['amount']['value'] = $cents;

		$this->assertSame( 'amount-mismatch-reported', WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( array(), $order->calls );
		$this->assertSame( '', $order->get_meta( '_pagbank_charge_id' ) );
	}

	/**
	 * @testWith ["DECLINED", "failed"]
	 *           ["IN_ANALYSIS", "on-hold"]
	 *           ["WAITING", "on-hold"]
	 *           ["CANCELED", "cancelled"]
	 *
	 * @param string $status  Charge status.
	 * @param string $outcome Expected outcome.
	 */
	public function test_other_statuses_still_move_an_order_without_charge( string $status, string $outcome ): void {
		$order = self::order_without_charge( 'pagbank_checkout' );

		$this->assertSame( $outcome, WebhookHandler::apply_charge( $order, self::charge( $status ), 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( $outcome, $order->status );
	}

	public function test_a_custom_status_that_takes_payments_is_unpaid(): void {
		$GLOBALS['pagbank_test_filters']['woocommerce_valid_order_statuses_for_payment_complete'] = static fn( array $statuses ): array => array_merge( $statuses, array( 'awaiting' ) );

		$order         = self::order_without_charge( 'pagbank_checkout' );
		$order->status = 'awaiting';
		$outcome       = WebhookHandler::apply_charge( $order, self::charge( 'PAID' ), 'CHAR_1', 'ORDE_1' );

		unset( $GLOBALS['pagbank_test_filters']['woocommerce_valid_order_statuses_for_payment_complete'] );

		$this->assertSame( 'completed', $outcome );
	}

	/**
	 * @testWith [{}, false]
	 *           [{"reference_id": null}, false]
	 *           [{"reference_id": "61:a"}, false]
	 *           [{"reference_id": "62:b"}, true]
	 *
	 * @param array $charge   Charge found by its id.
	 * @param bool  $expected Whether its PagBank order must be checked.
	 */
	public function test_a_charge_with_another_reference_needs_its_order( array $charge, bool $expected ): void {
		$this->assertSame( $expected, WebhookHandler::has_other_reference( $charge, '61:a' ) );
	}

	/**
	 * The card of the earlier attempt left its 3DS requirement on the order, and PagBank's page has no 3DS of ours.
	 *
	 * @testWith ["pagbank_checkout", "", "completed"]
	 *           ["pagbank_pay_with_pagbank", "", "completed"]
	 *           ["pagbank_credit_card", "", "threeds-unauthenticated-kept"]
	 *           ["pagbank_checkout", "CHAR_0", "threeds-unauthenticated-kept"]
	 *
	 * @param string $payment_method   Method the order has now.
	 * @param string $stored_charge_id Charge of the order.
	 * @param string $outcome          Expected outcome.
	 */
	public function test_a_card_on_the_page_of_pagbank_completes_after_a_declined_threeds_card( string $payment_method, string $stored_charge_id, string $outcome ): void {
		$order = self::order_without_charge(
			$payment_method,
			array(
				'_pagbank_threeds_required'       => 'yes',
				'_pagbank_page_amount_difference' => 0,
			)
		);

		if ( '' !== $stored_charge_id ) {
			$order->update_meta_data( '_pagbank_charge_id', $stored_charge_id );
		}

		$charge = self::charge( 'PAID' ) + array(
			'payment_method' => array(
				'type'         => 'CREDIT_CARD',
				'installments' => 1,
			),
		);

		$this->assertSame( $outcome, WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 'completed' === $outcome, $order->paid );
	}

	/**
	 * The card of the earlier attempt left its 3DS requirement on the order, which still binds a late charge of it.
	 *
	 * @dataProvider wallet_after_threeds_card_provider
	 *
	 * @param string $payment_method   Method the order has now.
	 * @param string $stored_charge_id Charge of the order.
	 * @param array  $details          What sets the charge apart in its payment method.
	 * @param string $outcome          Expected outcome.
	 */
	public function test_only_a_wallet_completes_an_order_that_required_threeds( string $payment_method, string $stored_charge_id, array $details, string $outcome ): void {
		$GLOBALS['pagbank_test_mails'] = array();

		$order  = self::order_without_charge(
			$payment_method,
			array( '_pagbank_threeds_required' => 'yes' )
		);
		$charge = self::charge( 'PAID' ) + array( 'payment_method' => array( 'type' => 'CREDIT_CARD' ) + $details );

		if ( '' !== $stored_charge_id ) {
			$order->update_meta_data( '_pagbank_charge_id', $stored_charge_id );
		}

		$this->assertSame( $outcome, WebhookHandler::apply_charge( $order, $charge, 'CHAR_1', 'ORDE_1' ) );
		$this->assertSame( 'completed' === $outcome, $order->paid );
		$this->assertCount( 'completed' === $outcome ? 0 : 1, $GLOBALS['pagbank_test_mails'] );
	}

	public function wallet_after_threeds_card_provider(): iterable {
		$google_pay = array( 'card' => array( 'wallet' => array( 'type' => 'GOOGLE_PAY' ) ) );
		$apple_pay  = array( 'card' => array( 'wallet' => array( 'type' => 'APPLE_PAY' ) ) );
		$late_card  = array( 'authentication_method' => array( 'status' => 'NOT_AUTHENTICATED' ) );
		$refused    = 'threeds-unauthenticated-kept';

		yield 'Google Pay' => array( 'pagbank_google_pay', '', $google_pay, 'completed' );
		yield 'Apple Pay' => array( 'pagbank_apple_pay', '', $apple_pay, 'completed' );
		yield 'Google Pay, with the charge of another attempt' => array( 'pagbank_google_pay', 'CHAR_0', $google_pay, 'completed' );
		yield 'Google Pay, then a card in another tab' => array( 'pagbank_credit_card', '', $google_pay, 'completed' );
		yield 'late card, then Google Pay' => array( 'pagbank_google_pay', '', $late_card, $refused );
		yield 'late card, then Apple Pay' => array( 'pagbank_apple_pay', 'CHAR_0', $late_card, $refused );
		yield 'charge that does not tell what it is' => array( 'pagbank_google_pay', '', array(), $refused );
		yield 'unknown wallet' => array( 'pagbank_google_pay', '', array( 'card' => array( 'wallet' => array( 'type' => 'OTHER' ) ) ), $refused );
	}

	/**
	 * @dataProvider content_type_provider
	 */
	public function test_is_json( string $content_type, bool $expected ): void {
		$this->assertSame( $expected, WebhookHandler::is_json( $content_type ) );
	}

	public function content_type_provider(): array {
		return array(
			'plain'        => array( 'application/json', true ),
			'with charset' => array( 'Application/JSON; charset=utf-8', true ),
			'form'         => array( 'application/x-www-form-urlencoded', false ),
			'similar'      => array( 'application/jsonp', false ),
			'missing'      => array( '', false ),
		);
	}

	/**
	 * @dataProvider legacy_notification_provider
	 */
	public function test_parse_legacy_notification( string $input, ?array $expected ): void {
		$this->assertSame( $expected, WebhookHandler::parse_legacy_notification( $input ) );
	}

	public function legacy_notification_provider(): array {
		return array(
			'notification'  => array(
				'notificationCode=AAAAAA-BBBBBBBBBBBB-CCCCCCCCCCCC-DDDDDD&notificationType=transaction',
				array(
					'notification_type' => 'transaction',
					'notification_code' => 'AAAAAA-BBBBBBBBBBBB-CCCCCCCCCCCC-DDDDDD',
				),
			),
			'without code'  => array( 'notificationType=transaction', null ),
			'array as code' => array( 'notificationCode[]=A&notificationType=transaction', null ),
			'line break'    => array( "notificationCode=A%0AB&notificationType=transaction", null ),
			'something else' => array( 'a=b', null ),
			'empty'         => array( '', null ),
		);
	}

	/**
	 * Every outcome the source returns has its words in the logs.
	 */
	public function test_every_outcome_is_described(): void {
		$source = '';

		foreach ( array( 'WebhookHandler', 'OrderErrorAlerts', 'ChargeRefund' ) as $class ) {
			$source .= file_get_contents( dirname( __DIR__, 2 ) . "/src/core/Presentation/{$class}.php" );
		}

		preg_match_all( "/(?:return|\\?|:) '([a-z]+(?:-[a-z]+)+|completed|failed|cancelled|ignored)'/", $source, $matches );

		$outcomes = array_unique( $matches[1] );

		$this->assertGreaterThan( 20, count( $outcomes ) );

		foreach ( $outcomes as $outcome ) {
			$this->assertNotSame( $outcome, WebhookHandler::describe_outcome( $outcome ), $outcome );
		}
	}
}
